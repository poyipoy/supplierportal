<?php

namespace App\Http\Controllers\Ga;

use App\Http\Controllers\Controller;
use App\Models\FormDraft;
use App\Models\FormDraftDocument;
use App\Models\GaAdvanceSettlement;
use App\Models\GaClaim;
use App\Services\Drafts\FormDraftService;
use App\Services\Ga\GaAdvanceSettlementService;
use App\Support\BusinessTime;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Advance Payment settlement for every audience: employee and QC self-service,
 * Purchasing and Finance on behalf (employees without portal accounts), and
 * Finance verification. Route names decide the return pages.
 */
class AdvanceSettlementController extends Controller
{
    private const INPUT_KEYS = ['realization_amount', 'refund_transfer_date', 'shortfall_bank_account_id', 'shortfall_note', 'remarks', 'entertainment_items', 'entertainment', 'relations'];

    public function create(Request $request, GaClaim $claim): View
    {
        Gate::authorize('settle', $claim);
        $claim->load(['employee.activeBankAccounts', 'paymentVoucher', 'advanceSettlement.documents', 'entertainmentDetails.relations']);
        $draft = FormDraft::with('documents')->where('user_id', $request->user()->id)
            ->where('form_key', FormDraft::FORM_GA_SETTLEMENT)->where('ga_claim_id', $claim->id)->first();
        $base = $this->base($request);
        $settlement = $claim->advanceSettlement;
        abort_if($claim->status !== GaClaim::STATUS_PAID || ($settlement !== null && ! $settlement->isEditableBySubmitter()), 404);

        $existingFiles = [];
        foreach (['settlement_receipt', 'refund_proof'] as $field) {
            $existingFiles[$field] = $draft !== null
                ? $draft->documents->where('field', $field)->map(fn (FormDraftDocument $doc): array => [
                    'id' => 'd:'.$doc->id, 'name' => (string) $doc->original_filename, 'size' => (int) $doc->file_size,
                    'url' => route($this->draftDocumentRoute($base), [$draft, $doc]),
                ])->values()->all()
                : ($settlement?->documents->where('document_type', $field)->map(fn ($doc): array => [
                    'id' => 'g:'.$doc->id, 'name' => (string) $doc->original_filename, 'size' => (int) $doc->file_size,
                    'url' => route('ga-claim-documents.show', $doc),
                ])->values()->all() ?? []);
        }

        return view('ga.settlements.form', [
            'claim' => $claim,
            'settlement' => $settlement,
            'draft' => $draft,
            'prefill' => $this->prefill($claim, $settlement, $draft),
            'existingFiles' => $existingFiles,
            'bankAccounts' => $claim->employee?->activeBankAccounts ?? collect(),
            'refundAccount' => (array) config('finance.adasi_refund_account', []),
            'storeUrl' => route($base.'.settlement.store', $claim),
            'discardUrl' => $draft !== null ? route($base.'.settlement.draft.destroy', $claim) : null,
            'backUrl' => route($base.'.show', $claim),
            'voucherPrintUrl' => $this->voucherPrintUrl($request, $base, $claim),
            'relationSearchUrl' => route($this->relationSearchRoute($base)),
            'today' => BusinessTime::today()->toDateString(),
        ]);
    }

    public function store(Request $request, GaClaim $claim, GaAdvanceSettlementService $service, FormDraftService $drafts): JsonResponse|RedirectResponse
    {
        Gate::authorize('settle', $claim);
        $base = $this->base($request);
        $user = $request->user();
        $kept = array_values(array_filter((array) $request->input('kept_document_ids', []), 'is_string'));
        $draft = FormDraft::where('user_id', $user->id)->where('form_key', FormDraft::FORM_GA_SETTLEMENT)->where('ga_claim_id', $claim->id)->first();

        if ($request->input('intent') === 'draft') {
            $request->validate([
                'settlement_receipt' => ['nullable', 'array', 'max:'.(int) config('ga_claims.settlement_receipt_max_files', 10)],
                'settlement_receipt.*' => ['file', 'max:10240'],
                'refund_proof' => ['nullable', 'array', 'max:'.(int) config('ga_claims.refund_proof_max_files', 2)],
                'refund_proof.*' => ['file', 'max:10240'],
            ]);
            $drafts->save($user, FormDraft::FORM_GA_SETTLEMENT, $request->only(self::INPUT_KEYS), $request->allFiles(), $kept, $draft, $claim);

            return $this->respond($request, route($base.'.settlement.create', $claim), __('ga.drafts.saved'));
        }

        $service->submit($user, $claim, $request->only(self::INPUT_KEYS), $request->allFiles(), $draft, $kept);

        return $this->respond($request, route($base.'.show', $claim), __('ga.settlement.submitted', ['number' => $claim->claim_number]));
    }

    public function destroyDraft(Request $request, GaClaim $claim, FormDraftService $drafts): RedirectResponse
    {
        Gate::authorize('settle', $claim);
        $draft = FormDraft::where('user_id', $request->user()->id)->where('form_key', FormDraft::FORM_GA_SETTLEMENT)->where('ga_claim_id', $claim->id)->firstOrFail();
        $drafts->discard($request->user(), $draft);

        return redirect()->route($this->base($request).'.show', $claim)->with('success', __('ga.drafts.discarded'));
    }

    public function verify(Request $request, GaClaim $claim, GaAdvanceSettlementService $service): RedirectResponse
    {
        Gate::authorize('verifySettlement', $claim);
        $data = $request->validateWithBag('settlementVerify', [
            'decision' => ['required', 'in:approve,revision'],
            'reason' => ['required_if:decision,revision', 'nullable', 'string', 'max:1000'],
        ]);
        $approve = $data['decision'] === 'approve';
        $service->verify($request->user(), $claim, $approve, $data['reason'] ?? null);

        return redirect()->route('finance.ga-claims.show', $claim)->with('success', $approve
            ? __('ga.settlement.verified', ['number' => $claim->claim_number])
            : __('ga.settlement.revision_sent', ['number' => $claim->claim_number]));
    }

    /**
     * @return array<string, mixed>
     */
    private function prefill(GaClaim $claim, ?GaAdvanceSettlement $settlement, ?FormDraft $draft): array
    {
        if ($draft !== null) {
            return (array) $draft->payload;
        }
        if ($settlement === null) {
            return [];
        }
        $details = $claim->entertainmentDetails;

        return [
            'realization_amount' => (string) $settlement->realization_amount,
            'refund_transfer_date' => $settlement->refund_transfer_date?->toDateString(),
            'shortfall_bank_account_id' => $settlement->shortfall_bank_account_id,
            'shortfall_note' => $settlement->shortfall_note,
            'remarks' => $settlement->remarks,
            'entertainment_items' => $details->map(fn ($detail): array => [
                'given_on' => $detail->given_on?->toDateString() ?? '',
                'type' => (string) ($detail->entertainment_type ?? ''),
                'type_note' => (string) ($detail->entertainment_type_note ?? ''),
                'venue_name' => (string) ($detail->venue_name ?? ''),
                'venue_address' => (string) ($detail->venue_address ?? ''),
                'amount' => $detail->amount !== null ? (string) $detail->amount : '',
                'total_person' => (string) ($detail->total_person ?? max(1, $detail->relations->count())),
                'business_purpose' => (string) ($detail->business_purpose ?? ''),
                'internal_participants' => (string) ($detail->internal_participants ?? ''),
                'relations' => $detail->relations->map(fn ($r): array => [
                    'name' => (string) $r->relation_name,
                    'position' => (string) $r->position,
                    'company' => (string) $r->company_name,
                    'business_type' => (string) $r->business_type,
                ])->all(),
            ])->values()->all(),
        ];
    }

    private function base(Request $request): string
    {
        return Str::beforeLast((string) $request->route()?->getName(), '.settlement.');
    }

    private function draftDocumentRoute(string $base): string
    {
        return match (true) {
            str_starts_with($base, 'finance.') => 'finance.payment-vouchers.drafts.documents.show',
            str_starts_with($base, 'purchasing.') => 'purchasing.payment-vouchers.drafts.documents.show',
            str_starts_with($base, 'ga.') => 'ga.payment-vouchers.drafts.documents.show',
            default => $base.'.drafts.documents.show',
        };
    }

    private function relationSearchRoute(string $base): string
    {
        return match (true) {
            str_starts_with($base, 'finance.') => 'finance.payment-vouchers.relations.search',
            str_starts_with($base, 'purchasing.') => 'purchasing.payment-vouchers.relations.search',
            str_starts_with($base, 'ga.') => 'ga.payment-vouchers.relations.search',
            default => $base.'.relations.search',
        };
    }

    private function voucherPrintUrl(Request $request, string $base, GaClaim $claim): ?string
    {
        $voucher = $claim->paymentVoucher;
        if ($voucher === null || ! $request->user()?->can('print', $voucher)) {
            return null;
        }

        return match (true) {
            str_starts_with($base, 'finance.') => route('finance.payment-vouchers.print', $voucher),
            str_starts_with($base, 'purchasing.') => route('purchasing.payment-vouchers.print', $voucher),
            str_starts_with($base, 'ga.') => route('ga.payment-vouchers.print', $voucher),
            default => route($base.'.voucher.print', $claim),
        };
    }

    private function respond(Request $request, string $redirect, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => $redirect]);
        }

        return redirect($redirect)->with('success', $message);
    }
}
