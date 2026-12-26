<?php

namespace App\Services\Procurement;

use App\Enums\PurchaseRequisitionStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\DocumentTimelineEvent;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Services\Materials\MaterialResolver;
use App\Services\Materials\PurchaseRequisitionItemSynchronizer;
use App\Services\NotificationService;
use App\Services\Timeline\DocumentTimelineRecorder;
use App\Support\NotificationCategory;
use App\Support\Procurement\ProcurementFeatures;
use App\Support\Procurement\QuotationDeadline;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseRequisitionSubmissionService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly PurchaseRequisitionItemSynchronizer $itemSynchronizer,
        private readonly QuotationDeadlineService $deadlines,
    ) {}

    public function submitDraft(PurchaseRequisition $pr, User $actor): void
    {
        DB::transaction(function () use ($pr, $actor) {
            $stored = PurchaseRequisition::query()->whereKey($pr->id)->lockForUpdate()->firstOrFail(['id', 'quotation_deadline_at', 'is_sealed']);
            $pr->quotation_deadline_at = $stored->quotation_deadline_at;
            $pr->is_sealed = $stored->is_sealed;
            $pr->syncOriginalAttributes(['quotation_deadline_at', 'is_sealed']);
            QuotationDeadline::assertSubmittable($pr->quotation_deadline_at, $pr->is_sealed);
            $this->itemSynchronizer->reprocessForSubmission($pr, $actor->id);
            app(PurchaseRequisitionStateEngine::class)->transition(
                model: $pr,
                target: PurchaseRequisitionStatus::SUBMITTED,
                actor: $actor,
                metadata: [
                    'attributes' => [
                        'pr_number' => $pr->pr_number ?: PurchaseRequisition::generatePrNumber(),
                        'submitted_at' => $pr->submitted_at ?? now(),
                    ],
                ]
            );
            $this->deadlines->recordSubmitted($pr, $actor);
        });

        $this->notifyAdminsOfSubmission($pr, $actor);
    }

    public function create(array $validated, User $actor): PurchaseRequisition
    {
        $pr = DB::transaction(function () use ($validated, $actor) {
            $deadline = $this->deadlineFrom($validated);
            $sealed = $this->sealFrom($validated, false, false);
            if ($validated['action'] === 'submitted') {
                QuotationDeadline::assertSubmittable($deadline, $sealed);
            }

            $pr = PurchaseRequisition::create([
                'period_id' => $validated['period_id'],
                'created_by' => $actor->id,
                'pr_number' => $validated['action'] === 'submitted' ? PurchaseRequisition::generatePrNumber() : null,
                'notes' => $validated['notes'] ?? null,
                'port_of_discharge' => $validated['port_of_discharge'] ?? null,
                'incoterm' => $validated['incoterm'] ?? null,
                'quotation_deadline_at' => $deadline,
                'is_sealed' => $sealed,
                'status' => $validated['action'],
                'submitted_at' => $validated['action'] === 'submitted' ? now() : null,
            ]);
            app(DocumentTimelineRecorder::class)->created(DocumentTimelineEvent::SUBJECT_PR, $pr, $actor);

            $this->itemSynchronizer->sync(
                $pr,
                $validated['items'],
                $validated['action'] === 'submitted',
                $actor->id,
            );
            $this->syncInvitedSuppliers($pr, $this->supplierIdsFromValidated($validated));
            if ($validated['action'] === 'submitted') {
                $this->deadlines->recordSubmitted($pr, $actor);
            }

            return $pr;
        });

        if ($validated['action'] === 'submitted') {
            $this->notifyAdminsOfSubmission($pr, $actor);
        }

        return $pr;
    }

    public function update(PurchaseRequisition $pr, array $validated, Request $request, User $actor): void
    {
        DB::transaction(function () use ($pr, $validated, $request, $actor) {
            // The page may be older than a submission made in another tab.
            $stored = PurchaseRequisition::query()->whereKey($pr->id)->lockForUpdate()->firstOrFail(['id', 'status', 'pr_number', 'is_sealed']);
            if (! in_array($stored->status, ['draft', 'rejected'], true)) {
                throw new BusinessRuleException(__('purchasing.copy.you_cannot_edit_this_requisition'));
            }
            $sealed = $this->sealFrom($validated, $stored->is_sealed, $stored->pr_number !== null);

            $this->itemSynchronizer->sync(
                $pr,
                $validated['items'],
                $validated['action'] === 'submitted',
                $actor->id,
            );

            $prAttributes = [
                'period_id' => $validated['period_id'],
                'pr_number' => ($validated['action'] === 'submitted' && ! $pr->pr_number)
                    ? PurchaseRequisition::generatePrNumber()
                    : $pr->pr_number,
                'notes' => $validated['notes'] ?? null,
                'port_of_discharge' => $validated['port_of_discharge'] ?? null,
                'incoterm' => $validated['incoterm'] ?? null,
            ];
            // The form sets the deadline only here, while no offers are collected;
            // afterwards only QuotationDeadlineService moves it.
            $prAttributes['quotation_deadline_at'] = $this->deadlineFrom($validated);
            $prAttributes['is_sealed'] = $sealed;
            if ($validated['action'] === 'submitted') {
                QuotationDeadline::assertSubmittable($prAttributes['quotation_deadline_at'], $sealed);
                $prAttributes['submitted_at'] = $pr->submitted_at ?? now();
            }
            $targetPrStatus = PurchaseRequisitionStatus::tryFromWithLegacy($validated['action']);
            if ($pr->statusEnum() !== $targetPrStatus) {
                app(PurchaseRequisitionStateEngine::class)->transition(
                    model: $pr,
                    target: $targetPrStatus,
                    actor: $actor,
                    metadata: ['attributes' => $prAttributes]
                );
            } else {
                $pr->update($prAttributes);
            }

            if ($request->boolean('supplier_selection_present') || $request->has('supplier_id') || $request->has('supplier_ids')) {
                $this->syncInvitedSuppliers($pr, $this->supplierIdsFromValidated($validated));
            }
            if ($validated['action'] === 'submitted') {
                $this->deadlines->recordSubmitted($pr->refresh(), $actor);
            }
        });

        if ($validated['action'] === 'submitted') {
            $this->notifyAdminsOfSubmission($pr, $actor);
        }
    }

    /**
     * K8: the seal is chosen while the requisition has never been submitted and
     * stays fixed afterwards, through rejection and resubmission. A form that
     * does not carry the choice (flag off) keeps what is stored.
     *
     * @throws BusinessRuleException|ValidationException
     */
    private function sealFrom(array $validated, bool $stored, bool $everSubmitted): bool
    {
        $wanted = array_key_exists('is_sealed', $validated) ? (bool) $validated['is_sealed'] : $stored;
        if ($wanted === $stored) {
            return $stored;
        }
        if ($everSubmitted) {
            throw new BusinessRuleException(__('purchasing.sealed.locked'));
        }
        if ($wanted && ! ProcurementFeatures::sealedBiddingEnabled()) {
            throw ValidationException::withMessages(['is_sealed' => __('purchasing.sealed.disabled')]);
        }

        return $wanted;
    }

    private function deadlineFrom(array $validated): ?CarbonImmutable
    {
        return QuotationDeadline::fromInput(
            $validated['quotation_deadline_date'] ?? null,
            $validated['quotation_deadline_time'] ?? null,
        );
    }

    public function resolveUnlinkedMaterials(PurchaseRequisition $pr): void
    {
        $resolver = app(MaterialResolver::class);
        $materialIndex = $resolver->activeIndex();
        foreach ($pr->items as $item) {
            if ($item->material_master_id === null && ! empty($item->material_name)) {
                $matched = $resolver->resolveExact($item->material_name, $materialIndex);
                if (! $matched) {
                    $stripped = preg_replace('/[\s\-_]+(F|R|H|FLAT|ROUND|HOLLOW)$/i', '', trim($item->material_name));
                    $matched = $resolver->resolveExact($stripped, $materialIndex);
                    if (! $matched) {
                        $nospace = str_replace(' ', '', $stripped);
                        $matched = $resolver->resolveExact($nospace, $materialIndex);
                    }
                }
                if ($matched) {
                    $item->material_master_id = $matched->id;
                    $item->setRelation('materialMaster', $matched);
                }
            }
        }
    }

    public function supplierIdsFromValidated(array $validated): array
    {
        if (! empty($validated['supplier_id'])) {
            return [(int) $validated['supplier_id']];
        }

        return collect($validated['supplier_ids'] ?? [])
            ->filter()
            ->map(fn ($supplierId) => (int) $supplierId)
            ->all();
    }

    public function syncInvitedSuppliers(PurchaseRequisition $pr, array $supplierIds): void
    {
        $syncData = collect($supplierIds)
            ->filter()
            ->unique()
            ->mapWithKeys(fn ($supplierId) => [
                (int) $supplierId => ['invited_at' => now()],
            ])
            ->all();

        $pr->invitedSuppliers()->sync($syncData);
    }

    public function notifyAdminsOfSubmission(PurchaseRequisition $pr, User $actor): void
    {
        $admins = User::where('role', 'admin')->where('is_active', true)->get();

        $this->notifications->send(
            $admins,
            'pr.submitted',
            'pr.submitted:'.$pr->id.':'.($pr->updated_at?->format('YmdHis.u') ?? 'initial'),
            'purchasing.copy.new_purchase_requisition',
            'purchasing.notify.pr_submitted_body',
            route('admin.requisitions.show', $pr, absolute: false),
            'clipboard-plus text-primary',
            [
                'category' => NotificationCategory::QUOTATION,
                'pr_id' => $pr->id,
                'pr_number' => $pr->pr_number,
            ],
            [
                'pr_number' => $pr->pr_number ?? '-',
                'name' => $actor->name,
            ],
        );
    }
}
