<?php

namespace App\Http\Controllers\Ga;

use App\Http\Controllers\Controller;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Services\Ga\GaApprovalEditService;
use App\Services\Ga\GaApprovalService;
use App\Services\Payment\VoucherPdfRenderer;
use App\Support\BusinessTime;
use App\Support\ServerTabsResponse;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * GA approval queue (4 Dec 2026): Entertainment Sales, Business Travel, UPD Employee and UPD
 * Sales claims, and Entertainment advance settlements, waiting for a GA decision.
 */
class GaApprovalController extends Controller
{
    /** Filter value for advances whose settlement waits for GA (not a claim type). */
    public const FILTER_SETTLEMENT = 'advance_settlement';

    public function index(Request $request, GaApprovalService $service): View|JsonResponse
    {
        Gate::authorize('viewGaApprovalQueue', GaClaim::class);

        $user = $request->user();
        $tab = $request->query('tab') === 'history' ? 'history' : 'pending';
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'type' => ['nullable', Rule::in([...GaClaim::GA_APPROVAL_CLAIM_TYPES, self::FILTER_SETTLEMENT])],
        ]);

        $pendingCount = $service->scopedQueueQuery($user, 'pending')->count();
        $historyCount = $service->scopedQueueQuery($user, 'history')->count();

        $query = $service->scopedQueueQuery($user, $tab)->with([
            'employee:id,user_id,name,department,department_id',
            'department:id,name',
            'paymentVoucher:id,ga_claim_id,voucher_number,status,net_amount',
            'advanceSettlement:id,advance_claim_id,status,outcome,realization_amount,difference_amount,submitted_at,ga_approved_by,ga_approved_at,revision_number',
            'advanceSettlement.gaApprover:id,name',
            'gaApprover:id,name',
            'gaRejector:id,name',
        ]);

        if (filled($filters['q'] ?? null)) {
            $search = '%'.addcslashes(trim((string) $filters['q']), '\\%_').'%';
            $query->where(function (Builder $sub) use ($search): void {
                $sub->where('claim_number', 'like', $search)
                    ->orWhere('description', 'like', $search)
                    ->orWhereHas('paymentVoucher', fn (Builder $pv) => $pv->where('voucher_number', 'like', $search))
                    ->orWhereHas('employee', fn (Builder $emp) => $emp->where('name', 'like', $search));
            });
        }

        $type = $filters['type'] ?? null;
        if ($type === self::FILTER_SETTLEMENT) {
            $query->advanceRequests()->where('advance_category', GaClaim::ADVANCE_ENTERTAINMENT);
        } elseif (filled($type)) {
            $query->where('claim_type', $type)->whereNull('advance_claim_id');
        }

        $claims = $tab === 'pending'
            ? $query->oldest('updated_at')->oldest('id')->paginate(20)->withQueryString()
            : $query->latest('updated_at')->latest('id')->paginate(20)->withQueryString();

        $viewData = [
            'tab' => $tab,
            'claims' => $claims,
            'filters' => $filters,
            'pendingCount' => $pendingCount,
            'historyCount' => $historyCount,
        ];

        if (ServerTabsResponse::wants($request)) {
            return ServerTabsResponse::make(
                view('ga.approvals._content', $viewData)->render(),
                $tab,
                $request,
                ['nav' => view('ga.approvals._tabs', $viewData)->render()],
            )->header('Cache-Control', 'private, no-store');
        }

        return view('ga.approvals.index', $viewData);
    }

    public function show(Request $request, GaClaim $claim, GaApprovalService $service): View
    {
        Gate::authorize('viewGaApproval', $claim);

        $claim->load([
            'employee.user:id,name,email',
            'employee.activeBankAccounts',
            'department:id,name',
            'bankAccount',
            'paymentVoucher.creator:id,name',
            'paymentVoucher.voider:id,name',
            'documents',
            'statusHistories.actor:id,name',
            'submitter:id,name',
            'gaApprover:id,name',
            'gaRejector:id,name',
            'gaEditor:id,name',
            'entertainmentDetails.relations',
            'updItems',
            'advanceSettlement.documents',
            'advanceSettlement.histories.actor',
            'advanceSettlement.gaApprover:id,name',
            'advanceSettlement.gaEditor:id,name',
            'advanceSettlement.shortfallClaim.paymentVoucher',
        ]);

        $access = $service->evaluateDecisionAccess($request->user(), $claim);
        $subject = $service->pendingSubject($claim);
        $settlement = $claim->advanceSettlement;

        return view('ga.approvals.show', [
            'claim' => $claim,
            'subject' => $subject,
            'canDecide' => $access['allowed'],
            'decisionReason' => $access['reason'],
            'editPrefill' => $this->buildEditPrefill($claim, $subject),
            'bankAccounts' => $claim->employee?->activeBankAccounts ?? collect(),
            'hasRefundProof' => $settlement !== null && $settlement->documents->where('document_type', 'refund_proof')->isNotEmpty(),
            'relationSearchUrl' => route('ga.payment-vouchers.relations.search'),
            'today' => BusinessTime::today()->toDateString(),
        ]);
    }

    public function update(
        Request $request,
        GaClaim $claim,
        GaApprovalService $service,
        GaApprovalEditService $editService
    ): JsonResponse|RedirectResponse {
        Gate::authorize('decideAsGa', $claim);

        $subject = $service->pendingSubject($claim);
        $saveAction = (string) $request->input('save_action', 'save');

        if ($subject === GaApprovalService::SUBJECT_SETTLEMENT) {
            $notes = $saveAction === 'save_and_return'
                ? $request->input('reason')
                : $request->input('notes');

            $result = $editService->updatePendingSettlement(
                advance: $claim,
                actor: $request->user(),
                data: $request->only([
                    'entertainment_items',
                    'entertainment',
                    'relations',
                    'remarks',
                    'shortfall_note',
                    'shortfall_bank_account_id',
                    'refund_transfer_date',
                ]),
                saveAction: $saveAction,
                notes: is_string($notes) ? $notes : null,
            );

            $message = match ($saveAction) {
                'save_and_approve' => __('ga.ga_approval.feedback.settlement_approved', ['claim' => $claim->claim_number]),
                'save_and_return' => __('ga.ga_approval.feedback.settlement_rejected', ['claim' => $claim->claim_number]),
                default => $result['changed']
                    ? __('ga.ga_approval.edit.saved_feedback', ['claim' => $claim->claim_number])
                    : __('ga.ga_approval.edit.no_changes'),
            };

            return $this->decisionResponse($request, $claim->fresh(), $message);
        }

        $approveAfter = $saveAction === 'save_and_approve';
        $result = $editService->updatePendingClaim(
            claim: $claim,
            actor: $request->user(),
            data: $request->only([
                'claim_date',
                'company_branch',
                'amount',
                'description',
                'entertainment_items',
                'entertainment',
                'relations',
                'upd_period',
                'upd_npk',
                'upd_items',
            ]),
            approveAfter: $approveAfter,
            approveNotes: is_string($request->input('notes')) ? $request->input('notes') : null,
        );

        $updated = $result['claim'];
        if ($result['approved']) {
            $message = $updated->isReadyToPay()
                ? __('ga.ga_approval.feedback.approved_voucher', [
                    'claim' => $updated->claim_number,
                    'voucher' => (string) ($updated->paymentVoucher?->voucher_number ?? '-'),
                ])
                : __('ga.ga_approval.feedback.approved_finance', ['claim' => $updated->claim_number]);
        } else {
            $message = $result['changed']
                ? __('ga.ga_approval.edit.saved_feedback', ['claim' => $updated->claim_number])
                : __('ga.ga_approval.edit.no_changes');
        }

        return $this->decisionResponse($request, $updated, $message);
    }

    public function approve(Request $request, GaClaim $claim, GaApprovalService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize('decideAsGa', $claim);

        $data = $request->validateWithBag('gaApprove', [
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $isSettlement = $service->pendingSubject($claim) === GaApprovalService::SUBJECT_SETTLEMENT;

        $approved = $service->approve($claim, $request->user(), $data['notes'] ?? null);

        $message = match (true) {
            $isSettlement => __('ga.ga_approval.feedback.settlement_approved', ['claim' => $approved->claim_number]),
            $approved->isReadyToPay() => __('ga.ga_approval.feedback.approved_voucher', [
                'claim' => $approved->claim_number,
                'voucher' => (string) ($approved->paymentVoucher?->voucher_number ?? '-'),
            ]),
            default => __('ga.ga_approval.feedback.approved_finance', ['claim' => $approved->claim_number]),
        };

        return $this->decisionResponse($request, $approved, $message);
    }

    public function reject(Request $request, GaClaim $claim, GaApprovalService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize('decideAsGa', $claim);

        $data = $request->validateWithBag('gaReject', [
            'reason' => ['required', 'string', 'max:1000'],
        ], [
            'reason.required' => __('ga.ga_approval.reject_reason_required'),
        ]);
        $isSettlement = $service->pendingSubject($claim) === GaApprovalService::SUBJECT_SETTLEMENT;

        $rejected = $service->reject($claim, $request->user(), (string) $data['reason']);

        $message = $isSettlement
            ? __('ga.ga_approval.feedback.settlement_rejected', ['claim' => $rejected->claim_number])
            : __('ga.ga_approval.feedback.rejected', ['claim' => $rejected->claim_number]);

        return $this->decisionResponse($request, $rejected, $message);
    }

    public function printVoucher(Request $request, GaClaim $claim): Response
    {
        Gate::authorize('viewGaApproval', $claim);

        $voucher = $claim->paymentVoucher()->first();
        abort_unless($voucher instanceof PaymentVoucher, 404);
        Gate::authorize('print', $voucher);

        return app(VoucherPdfRenderer::class)->render($voucher, $request);
    }

    private function decisionResponse(Request $request, GaClaim $claim, string $message): JsonResponse|RedirectResponse
    {
        $redirect = route('ga.approvals.show', $claim);

        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => $redirect]);
        }

        return redirect($redirect)->with('success', $message);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildEditPrefill(GaClaim $claim, ?string $subject): array
    {
        $entertainmentItems = $claim->entertainmentDetails->map(static fn ($detail): array => [
            'given_on' => $detail->given_on?->toDateString() ?? '',
            'type' => (string) ($detail->entertainment_type ?? ''),
            'type_note' => (string) ($detail->entertainment_type_note ?? ''),
            'venue_name' => (string) ($detail->venue_name ?? ''),
            'venue_address' => (string) ($detail->venue_address ?? ''),
            'amount' => $detail->amount !== null ? (string) $detail->amount : '',
            'total_person' => (string) ($detail->total_person ?? max(1, $detail->relations->count())),
            'business_purpose' => (string) ($detail->business_purpose ?? ''),
            'internal_participants' => (string) ($detail->internal_participants ?? ''),
            'relations' => $detail->relations->map(static fn ($r): array => [
                'name' => (string) $r->relation_name,
                'position' => (string) $r->position,
                'company' => (string) $r->company_name,
                'business_type' => (string) $r->business_type,
            ])->all(),
        ])->values()->all();

        if ($subject === GaApprovalService::SUBJECT_SETTLEMENT) {
            $settlement = $claim->advanceSettlement;

            return [
                'realization_amount' => (string) ($settlement?->realization_amount ?? ''),
                'refund_transfer_date' => $settlement?->refund_transfer_date?->toDateString() ?? '',
                'shortfall_bank_account_id' => $settlement?->shortfall_bank_account_id ?? $claim->employee_bank_account_id,
                'shortfall_note' => (string) ($settlement?->shortfall_note ?? ''),
                'remarks' => (string) ($settlement?->remarks ?? ''),
                'entertainment_items' => $entertainmentItems,
            ];
        }

        return [
            'claim_date' => $claim->claim_date?->toDateString() ?? '',
            'company_branch' => $claim->resolvedCompanyBranch(),
            'amount' => (string) $claim->amount,
            'description' => (string) ($claim->description ?? ''),
            'upd_period' => (string) ($claim->upd_period ?? $claim->claim_date?->format('Y-m') ?? BusinessTime::today()->format('Y-m')),
            'upd_npk' => (string) ($claim->upd_npk ?? $claim->employee?->npk ?? ''),
            'upd_items' => $claim->updItems->map(static fn ($item): array => [
                'item_date' => $item->item_date?->toDateString() ?? '',
                'claim_description' => (string) $item->claim_description,
                'destination' => (string) ($item->destination ?? ''),
                'eligibility_code' => (string) ($item->eligibility_code ?: 'E'),
                'km_over_60' => (string) ($item->km_over_60 ?? ''),
                'amount' => (string) $item->amount,
            ])->values()->all(),
            'entertainment_items' => $entertainmentItems,
        ];
    }
}
