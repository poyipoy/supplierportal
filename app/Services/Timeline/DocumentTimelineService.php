<?php

namespace App\Services\Timeline;

use App\Models\DocumentTimelineEvent;
use App\Models\LocalInvoice;
use App\Models\MaterialClaim;
use App\Models\PoItemProgressUpdate;
use App\Models\PrBiddingEvent;
use App\Models\PrItemAward;
use App\Models\PrItemAwardEvent;
use App\Models\PrSupplierInvitationEvent;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\Procurement\PurchaseOrderDeliveryMetricsService;
use App\Services\RegionalDisplayFormatter;
use App\Support\BusinessTime;
use App\Support\StatusHelper;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use InvalidArgumentException;

/**
 * One ordered history per document, merged from document_timeline_events and the
 * histories that existed before it. Everything a viewer must not know is removed
 * here, so no view or JSON response has to filter again.
 */
class DocumentTimelineService
{
    public const LIMIT = 200;

    /** Rows read from a source that folds several of them into one entry. */
    private const GROUPED_LIMIT = 1000;

    // Order of two entries with the same time.
    private const OWN = 1;

    private const INVITATION = 2;

    private const BIDDING = 3;

    private const AWARD = 4;

    private const ACKNOWLEDGEMENT = 5;

    private const PROGRESS = 6;

    /** Requisition status changes a supplier may know about; the others follow internal steps or other suppliers. */
    private const SUPPLIER_PR_STATUSES = ['submitted', 'cancelled', 'completed'];

    private bool $truncated = false;

    /**
     * The caller has already decided that the viewer may open the document.
     *
     * @return array{entries: list<array<string, mixed>>, notices: list<string>}
     */
    public function for(string $type, Model $document, User $viewer): array
    {
        $this->truncated = false;

        if (! $this->owns($type, $document, $viewer)) {
            return ['entries' => [], 'notices' => []];
        }

        $rows = match ($type) {
            DocumentTimelineEvent::SUBJECT_PR => $this->requisitionRows($document, $viewer),
            DocumentTimelineEvent::SUBJECT_PO => $this->purchaseOrderRows($document, $viewer),
            DocumentTimelineEvent::SUBJECT_SHIPMENT => $this->shipmentRows($document, $viewer),
            DocumentTimelineEvent::SUBJECT_CLAIM => $this->ownRows($viewer, [[DocumentTimelineEvent::SUBJECT_CLAIM, [$document->getKey()]]]),
            'local-invoice' => $this->invoiceRows($document),
            default => throw new InvalidArgumentException("No timeline for document type [{$type}]."),
        };

        $notices = [];
        if ($type !== 'local-invoice' && ! $this->hasCreationEvent($type, $document)) {
            // A supplier does not see the drafting of a requisition, recorded or not.
            if (! ($type === DocumentTimelineEvent::SUBJECT_PR && $viewer->role === 'supplier')) {
                $rows[] = $this->creationRow($type, $document);
            }
            $notices[] = $this->recordingNotice();
        }

        $entries = $this->entries($rows, $viewer);

        if ($this->truncated) {
            array_unshift($notices, __('timeline.notice.truncated', ['count' => self::LIMIT]));
        }

        return ['entries' => $entries, 'notices' => $notices];
    }

    private function owns(string $type, Model $document, User $viewer): bool
    {
        if ($viewer->role !== 'supplier') {
            return true;
        }

        if ($type === DocumentTimelineEvent::SUBJECT_PR) {
            return PurchaseRequisition::query()->accessibleBySupplier($viewer->id)->whereKey($document->getKey())->exists();
        }

        return (int) $document->getAttribute('supplier_id') === (int) $viewer->id;
    }

    /** @return list<array<string, mixed>> */
    private function requisitionRows(PurchaseRequisition $pr, User $viewer): array
    {
        $forSupplier = $viewer->role === 'supplier';
        $removed = $forSupplier && $pr->hasCancelledInvitationFor($viewer->id);
        // The sealed rule: until the offers are opened, Purchasing learns who answered and nothing else.
        $sealed = ! $forSupplier && $pr->hasSealedOffers();

        $quotations = Quotation::withTrashed()
            ->where('pr_id', $pr->id)
            ->when($forSupplier, fn ($query) => $query->where('supplier_id', $viewer->id))
            ->pluck('supplier_id', 'id');

        $events = DocumentTimelineEvent::query()->where(function (Builder $any) use ($pr, $quotations, $forSupplier, $removed, $sealed): void {
            $any->where(function (Builder $own) use ($pr, $forSupplier, $removed): void {
                $own->where('subject_type', DocumentTimelineEvent::SUBJECT_PR)->where('subject_id', $pr->id)
                    ->when($forSupplier, fn ($query) => $query->whereIn('to_status', $removed ? [] : self::SUPPLIER_PR_STATUSES));
            })->orWhere(function (Builder $offers) use ($quotations, $sealed): void {
                $offers->where('subject_type', DocumentTimelineEvent::SUBJECT_QUOTATION)->whereIn('subject_id', $quotations->keys())
                    ->where('to_status', '!=', 'draft');
                if ($sealed) {
                    $offers->whereIn('to_status', ['submitted', 'all_unavailable'])
                        ->where(fn (Builder $answer) => $answer->where('event', DocumentTimelineEvent::CREATED)
                            ->orWhereIn('from_status', ['draft', 'revision_requested']));
                }
            });
        });

        $rows = [];
        foreach ($this->latest($events, 'occurred_at') as $event) {
            $row = $this->eventRow($event, $forSupplier);
            if ($event->subject_type === DocumentTimelineEvent::SUBJECT_QUOTATION) {
                $row['reference_user_id'] = $forSupplier ? null : $quotations->get($event->subject_id);
                if ($sealed) {
                    // The same words whether or not the supplier drafted the offer first.
                    $row['title'] = __('timeline.title.created', ['document' => __('timeline.document.quotation')]);
                    $row['status_text'] = $this->statusIs(DocumentTimelineEvent::SUBJECT_QUOTATION, 'submitted');
                    $row['tone'] = StatusHelper::quotationTone('submitted');
                    $row['reason'] = null;
                }
            }
            $rows[] = $row;
        }

        $invitations = PrSupplierInvitationEvent::query()
            ->where('pr_id', $pr->id)
            ->when($forSupplier, fn ($query) => $query->where('supplier_id', $viewer->id));
        foreach ($this->latest($invitations, 'created_at') as $invitation) {
            $rows[] = $this->row(self::INVITATION, $invitation->id, $invitation->created_at, DocumentTimelineEvent::SUBJECT_PR, [
                'title' => __($invitation->event === PrSupplierInvitationEvent::ADDED ? 'timeline.title.invited' : 'timeline.title.uninvited'),
                'actor_id' => $invitation->actor_id,
                'reference_user_id' => $forSupplier ? null : $invitation->supplier_id,
                'reason' => $forSupplier ? null : $invitation->reason,
            ]);
        }

        if ($removed) {
            return $rows;
        }

        $bidding = PrBiddingEvent::query()
            ->where('pr_id', $pr->id)
            ->when($forSupplier, fn ($query) => $query->whereIn('event', [PrBiddingEvent::DEADLINE_SET, PrBiddingEvent::DEADLINE_EXTENDED]));
        $formatter = app(RegionalDisplayFormatter::class);
        foreach ($this->latest($bidding, 'created_at') as $event) {
            $payload = is_array($event->payload) ? $event->payload : [];
            $targetAt = $this->parsePayloadTime($payload['deadline'] ?? null);
            $previousAt = $this->parsePayloadTime($payload['previous'] ?? null);
            $statusText = null;
            if ($targetAt !== null) {
                $statusText = ($previousAt !== null
                    ? __('purchasing.deadline.previous').': '.$formatter->zonedTimestamp($previousAt, 'datetime_comma').'. '
                    : '').__('purchasing.deadline.new').': '.$formatter->zonedTimestamp($targetAt, 'datetime_comma');
            }
            $rows[] = $this->row(self::BIDDING, $event->id, $event->created_at, DocumentTimelineEvent::SUBJECT_PR, [
                'title' => __('timeline.title.'.$event->event),
                'status_text' => $statusText,
                'target_at' => $targetAt,
                'previous_at' => $previousAt,
                'actor_id' => $event->actor_id,
                'reason' => $forSupplier ? null : $event->reason,
            ]);
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function purchaseOrderRows(PurchaseOrder $po, User $viewer): array
    {
        $forSupplier = $viewer->role === 'supplier';
        $shipmentNumbers = Shipment::withTrashed()
            ->whereIn('id', ShipmentItem::query()->where('purchase_order_id', $po->id)->select('shipment_id'))
            ->when($forSupplier, fn ($query) => $query->where('supplier_id', $viewer->id))
            ->pluck('shipment_number', 'id');

        $rows = $this->ownRows($viewer, [
            [DocumentTimelineEvent::SUBJECT_PO, [$po->id]],
            [DocumentTimelineEvent::SUBJECT_SHIPMENT, $shipmentNumbers->keys()->all()],
            [DocumentTimelineEvent::SUBJECT_QC, QcInspection::withTrashed()->where('po_id', $po->id)->select('id')],
            [DocumentTimelineEvent::SUBJECT_CLAIM, MaterialClaim::withTrashed()->where('po_id', $po->id)->select('id')],
        ], $shipmentNumbers);

        if ($po->acknowledged_at !== null) {
            // The notes and status columns are overwritten by Purchasing's answer to a proposed date,
            // so they are the supplier's own words only in these two states.
            $asAnswered = in_array($po->acknowledgementStatusEnum()->value, ['ACKNOWLEDGED', 'CHANGE_REQUESTED'], true);
            $rows[] = $this->row(self::ACKNOWLEDGEMENT, $po->id, $po->acknowledged_at, DocumentTimelineEvent::SUBJECT_PO, [
                'title' => __('timeline.title.acknowledged'),
                'status_text' => $asAnswered
                    ? __('timeline.status.is', ['status' => StatusHelper::poAcknowledgementLabel($po->acknowledgement_status)])
                    : null,
                'actor_id' => $po->acknowledged_by,
                'reason' => $asAnswered ? $po->acknowledgement_notes : null,
            ]);
        }

        $awards = PrItemAward::query()->where('purchase_order_id', $po->id)->select('id');

        return [...$rows, ...$this->awardRows($po, $awards, $forSupplier), ...$this->progressRows($awards, $viewer)];
    }

    /** @return list<array<string, mixed>> */
    private function awardRows(PurchaseOrder $po, Builder $awards, bool $forSupplier): array
    {
        // Earlier selections of an award may belong to another supplier.
        $query = PrItemAwardEvent::query()->when(
            $forSupplier,
            fn (Builder $own) => $own->where('purchase_order_id', $po->id)->where('event', PrItemAwardEvent::ORDERED_VALUES_FROZEN),
            fn (Builder $all) => $all->where(fn (Builder $any) => $any->where('purchase_order_id', $po->id)->orWhereIn('pr_item_award_id', $awards)),
        );

        return $this->latest($query, 'created_at', self::GROUPED_LIMIT)
            ->groupBy(fn (PrItemAwardEvent $event) => implode('|', [$event->event, $event->actor_id, $event->created_at?->getTimestamp()]))
            ->map(fn (Collection $group) => $this->row(self::AWARD, $group->min('id'), $group->first()->created_at, DocumentTimelineEvent::SUBJECT_PO, [
                'title' => __(Lang::has('timeline.award.'.$group->first()->event) ? 'timeline.award.'.$group->first()->event : 'timeline.award.other'),
                'reference' => trans_choice('timeline.items', $group->count()),
                'actor_id' => $group->first()->actor_id,
            ]))
            ->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function progressRows(Builder $awards, User $viewer): array
    {
        $query = PoItemProgressUpdate::query()
            ->whereIn('pr_item_award_id', $awards)
            ->when($viewer->role === 'supplier', fn ($own) => $own->where('updated_by', $viewer->id));

        return $this->latest($query, 'created_at', self::GROUPED_LIMIT)
            ->groupBy(fn (PoItemProgressUpdate $update) => implode('|', [$update->status, $update->updated_by, $update->created_at?->getTimestamp(), $update->note]))
            ->map(fn (Collection $group) => $this->row(self::PROGRESS, $group->min('id'), $group->first()->created_at, DocumentTimelineEvent::SUBJECT_PO, [
                'title' => __('timeline.title.material_progress'),
                'reference' => trans_choice('timeline.items', $group->count()),
                'status_text' => __('timeline.status.is', ['status' => StatusHelper::materialProgressLabel($group->first()->status)]),
                'tone' => StatusHelper::materialProgressTone($group->first()->status),
                'actor_id' => $group->first()->updated_by,
                'reason' => $group->first()->note,
            ]))
            ->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function shipmentRows(Shipment $shipment, User $viewer): array
    {
        $inspections = QcInspection::withTrashed()->where('shipment_id', $shipment->id)->select('id');

        return $this->ownRows($viewer, [
            [DocumentTimelineEvent::SUBJECT_SHIPMENT, [$shipment->id]],
            [DocumentTimelineEvent::SUBJECT_QC, $inspections],
            [DocumentTimelineEvent::SUBJECT_CLAIM, MaterialClaim::withTrashed()->whereIn('inspection_id', $inspections)->select('id')],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function invoiceRows(LocalInvoice $invoice): array
    {
        $histories = $this->latest($invoice->statusHistories(), 'created_at');

        return $histories->map(fn ($history) => $this->row(self::OWN, $history->id, $history->created_at, 'local-invoice', [
            'title' => LocalInvoice::eventLabel((string) $history->event),
            'status_text' => $this->statusText('local-invoice', $history->from_status, $history->to_status),
            'tone' => $history->to_status ? StatusHelper::localInvoiceTone($history->to_status) : 'neutral',
            'actor_id' => $history->actor_id,
            'reason' => $history->notes,
        ]))->all();
    }

    /**
     * @param  list<array{0: string, 1: array<int, int>|Builder}>  $subjects
     * @return list<array<string, mixed>>
     */
    private function ownRows(User $viewer, array $subjects, ?Collection $references = null): array
    {
        $forSupplier = $viewer->role === 'supplier';
        $query = DocumentTimelineEvent::query()->where(function (Builder $any) use ($subjects): void {
            foreach ($subjects as [$type, $ids]) {
                $any->orWhere(fn (Builder $one) => $one->where('subject_type', $type)->whereIn('subject_id', $ids));
            }
        });

        return $this->latest($query, 'occurred_at')->map(function (DocumentTimelineEvent $event) use ($forSupplier, $references): array {
            $row = $this->eventRow($event, $forSupplier);
            if ($event->subject_type === DocumentTimelineEvent::SUBJECT_SHIPMENT) {
                $row['reference'] = $references?->get($event->subject_id);
            }

            return $row;
        })->all();
    }

    /** @return array<string, mixed> */
    private function eventRow(DocumentTimelineEvent $event, bool $forSupplier): array
    {
        $context = $event->context ?? [];
        $reason = $forSupplier && ! ($context['reason_for_supplier'] ?? false) ? null : $event->reason;

        // The previous status of a requisition can tell a supplier what others did, e.g. that someone answered.
        $from = $forSupplier && $event->subject_type === DocumentTimelineEvent::SUBJECT_PR ? null : $event->from_status;

        return $this->row(self::OWN, $event->id, $event->occurred_at, $event->subject_type, [
            'title' => __($event->event === DocumentTimelineEvent::CREATED ? 'timeline.title.created' : 'timeline.title.status_changed', [
                'document' => __('timeline.document.'.$event->subject_type),
            ]),
            'status_text' => $this->statusText($event->subject_type, $from, $event->to_status),
            'tone' => $this->tone($event->subject_type, $event->to_status),
            'actor_id' => $event->actor_id,
            'actor_role' => $context['actor_role'] ?? null,
            'reason' => $reason === PurchaseOrderDeliveryMetricsService::RECONCILE_REASON ? __('timeline.reason.automatic') : $reason,
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function row(int $source, int $id, ?CarbonInterface $at, string $subject, array $values): array
    {
        return [
            'source' => $source, 'id' => $id, 'subject' => $subject, 'occurred_at' => $at ?? now(),
            'title' => '', 'reference' => null, 'reference_user_id' => null, 'status_text' => null,
            'target_at' => null, 'previous_at' => null,
            'actor_id' => null, 'actor_role' => null, 'reason' => null, 'tone' => 'neutral',
            ...$values,
        ];
    }

    private function hasCreationEvent(string $type, Model $document): bool
    {
        return DocumentTimelineEvent::query()
            ->where('subject_type', $type)
            ->where('subject_id', $document->getKey())
            ->where('event', DocumentTimelineEvent::CREATED)
            ->exists();
    }

    /**
     * A document older than the history still says when it was created; no status is made up for it.
     *
     * @return array<string, mixed>
     */
    private function creationRow(string $type, Model $document): array
    {
        return $this->row(0, $document->getKey(), $document->getAttribute('created_at'), $type, [
            'title' => __('timeline.title.created', ['document' => __('timeline.document.'.$type)]),
            'actor_id' => $document->getAttribute($type === DocumentTimelineEvent::SUBJECT_CLAIM ? 'submitted_by' : 'created_by'),
        ]);
    }

    private function recordingNotice(): string
    {
        $first = DocumentTimelineEvent::query()->orderBy('id')->first(['id', 'occurred_at']);

        return $first === null
            ? __('timeline.notice.not_recorded')
            : __('timeline.notice.recorded_from', [
                'date' => app(RegionalDisplayFormatter::class)->date(BusinessTime::toBusiness($first->occurred_at)->toDateString()),
            ]);
    }

    private function latest(Builder|Relation $query, string $time, int $limit = self::LIMIT): Collection
    {
        $rows = $query->orderByDesc($time)->orderByDesc('id')->limit($limit + 1)->get();

        if ($rows->count() > $limit) {
            $this->truncated = true;

            return $rows->take($limit)->toBase();
        }

        return $rows->toBase();
    }

    /**
     * Orders, cuts and names the merged rows.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function entries(array $rows, User $viewer): array
    {
        // Whole seconds: the older histories store no fraction and would sort ahead of their own cause.
        usort($rows, fn (array $a, array $b): int => [$a['occurred_at']->format('Y-m-d H:i:s'), $a['source'], $a['id']]
            <=> [$b['occurred_at']->format('Y-m-d H:i:s'), $b['source'], $b['id']]);

        if (count($rows) > self::LIMIT) {
            $this->truncated = true;
            $rows = array_slice($rows, -self::LIMIT);
        }

        $ids = array_filter([...array_column($rows, 'actor_id'), ...array_column($rows, 'reference_user_id')]);
        $users = User::query()->with('supplier')->whereIn('id', array_unique($ids))->get()->keyBy('id');

        $entries = [];
        foreach ($rows as $row) {
            $actor = $this->actor($row, $users, $viewer);
            if ($actor === null) {
                continue;
            }

            $reference = $row['reference_user_id'] !== null ? $users->get($row['reference_user_id']) : null;
            $entries[] = [
                'subject' => $row['subject'],
                'title' => $row['title'],
                'reference' => $reference !== null ? $this->name($reference) : $row['reference'],
                'status_text' => $row['status_text'],
                'target_at' => $row['target_at'],
                'previous_at' => $row['previous_at'],
                'actor' => $actor,
                'occurred_at' => $row['occurred_at'],
                'reason' => filled($row['reason']) ? (string) $row['reason'] : null,
                'tone' => $row['tone'],
            ];
        }

        return $entries;
    }

    /**
     * Who the viewer may be told acted. A supplier reads ADASI roles only, and
     * null drops the entry: it was another supplier's action.
     *
     * @param  array<string, mixed>  $row
     * @param  Collection<int, User>  $users
     */
    private function actor(array $row, Collection $users, User $viewer): ?string
    {
        $user = $row['actor_id'] !== null ? $users->get($row['actor_id']) : null;
        $role = $user?->role ?? $row['actor_role'];

        if ($viewer->role === 'supplier') {
            if ($role === 'supplier') {
                return (int) $row['actor_id'] === (int) $viewer->id ? $this->name($user ?? $viewer) : null;
            }

            return $this->roleLabel($role);
        }

        return $user !== null ? $this->name($user) : $this->roleLabel($role);
    }

    private function name(User $user): string
    {
        return ($user->role === 'supplier' ? $user->supplier?->company_name : null) ?: $user->name;
    }

    private function roleLabel(?string $role): string
    {
        return __('timeline.actor.'.match ($role) {
            null => 'system',
            'purchasing', 'qc', 'admin', 'supplier' => $role,
            'finance', 'accounting' => 'finance',
            default => 'other',
        });
    }

    private function statusText(string $subject, ?string $from, ?string $to): ?string
    {
        if (blank($to)) {
            return null;
        }

        if (blank($from) || $from === $to) {
            return $this->statusIs($subject, $to);
        }

        return __('timeline.status.from_to', ['from' => $this->statusLabel($subject, $from), 'to' => $this->statusLabel($subject, $to)]);
    }

    private function statusIs(string $subject, string $status): string
    {
        return __('timeline.status.is', ['status' => $this->statusLabel($subject, $status)]);
    }

    private function statusLabel(string $subject, string $status): string
    {
        return match ($subject) {
            DocumentTimelineEvent::SUBJECT_PR => StatusHelper::prLabel($status),
            DocumentTimelineEvent::SUBJECT_QUOTATION => StatusHelper::quotationLabel($status),
            DocumentTimelineEvent::SUBJECT_PO => StatusHelper::poLabel($status),
            DocumentTimelineEvent::SUBJECT_SHIPMENT => StatusHelper::shipmentLabel($status),
            DocumentTimelineEvent::SUBJECT_QC => StatusHelper::qcLabel($status),
            DocumentTimelineEvent::SUBJECT_CLAIM => StatusHelper::claimLabel($status),
            default => StatusHelper::localInvoiceLabel($status),
        };
    }

    private function parsePayloadTime(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($trimmed);
        } catch (\Throwable) {
            return null;
        }
    }

    private function tone(string $subject, ?string $status): string
    {
        if (blank($status)) {
            return 'neutral';
        }

        return match ($subject) {
            DocumentTimelineEvent::SUBJECT_PR => StatusHelper::prTone($status),
            DocumentTimelineEvent::SUBJECT_QUOTATION => StatusHelper::quotationTone($status),
            DocumentTimelineEvent::SUBJECT_PO => StatusHelper::poTone($status),
            DocumentTimelineEvent::SUBJECT_SHIPMENT => StatusHelper::shipmentTone($status),
            DocumentTimelineEvent::SUBJECT_QC => StatusHelper::toneFromBadge(StatusHelper::qcBadge($status)),
            DocumentTimelineEvent::SUBJECT_CLAIM => StatusHelper::claimTone($status),
            default => 'neutral',
        };
    }
}
