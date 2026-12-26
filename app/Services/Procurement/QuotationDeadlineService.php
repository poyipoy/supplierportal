<?php

namespace App\Services\Procurement;

use App\Exceptions\BusinessRuleException;
use App\Models\PrBiddingEvent;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\BusinessTime;
use App\Support\NotificationCategory;
use App\Support\Procurement\QuotationDeadline;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every write of a submitted requisition's deadline: the first one at submission
 * and later extensions. A deadline only ever moves later.
 */
class QuotationDeadlineService
{
    /** Statuses in which the requisition still collects quotations. */
    public const EXTENDABLE_STATUSES = ['submitted', 'bidding'];

    public function __construct(private readonly NotificationService $notifications) {}

    /** History row of the deadline a requisition was submitted with. */
    public function recordSubmitted(PurchaseRequisition $pr, User $actor): void
    {
        if ($pr->quotation_deadline_at !== null) {
            $this->record($pr, $actor, PrBiddingEvent::DEADLINE_SET, null, $pr->quotation_deadline_at);
        }
    }

    /**
     * Move the deadline later (also after it passed), or give a requisition
     * without one its first.
     *
     * @param  int|null  $seenDeadline  Timestamp the user's page showed, to refuse a stale page.
     *
     * @throws BusinessRuleException|ValidationException
     */
    public function extend(PurchaseRequisition $requisition, User $actor, DateTimeInterface $deadline, string $reason, ?int $seenDeadline): PrBiddingEvent
    {
        return DB::transaction(function () use ($requisition, $actor, $deadline, $reason, $seenDeadline): PrBiddingEvent {
            $pr = PurchaseRequisition::query()->whereKey($requisition->id)->lockForUpdate()->firstOrFail();

            if (! in_array($pr->status, self::EXTENDABLE_STATUSES, true)) {
                throw new BusinessRuleException(__('purchasing.deadline.not_open'));
            }

            // New offers after the others were read would not be sealed bidding.
            if ($pr->is_sealed && $pr->offers_opened_at !== null) {
                throw new BusinessRuleException(__('purchasing.sealed.extend_after_opening'));
            }

            $current = $pr->quotation_deadline_at;
            if ($current?->getTimestamp() !== $seenDeadline) {
                throw new BusinessRuleException(__('purchasing.deadline.changed_meanwhile'));
            }

            if (QuotationDeadline::isPassed($deadline) || ($current !== null && $deadline->getTimestamp() <= $current->getTimestamp())) {
                throw ValidationException::withMessages(['deadline_date' => __('purchasing.deadline.must_be_later')]);
            }

            $pr->update(['quotation_deadline_at' => $deadline]);
            $event = $this->record(
                $pr,
                $actor,
                $current === null ? PrBiddingEvent::DEADLINE_SET : PrBiddingEvent::DEADLINE_EXTENDED,
                $current,
                $deadline,
                $reason,
            );

            $recipients = $this->suppliersWhoMayQuote($pr);
            $ids = $recipients->pluck('id')->all();
            DB::afterCommit(static function () use ($ids): void {
                foreach ($ids as $id) {
                    Cache::forget('supplier_dashboard_widgets_'.$id);
                }
            });

            if ($recipients->isNotEmpty()) {
                $this->notifications->send(
                    $recipients,
                    'pr.deadline_extended',
                    'pr.deadline:'.$pr->id.':'.$event->id,
                    'purchasing.notify.pr_deadline_title',
                    'purchasing.notify.pr_deadline_body',
                    route('supplier.requests.show', $pr, absolute: false),
                    'clock',
                    [
                        'category' => NotificationCategory::QUOTATION,
                        'domain' => 'import',
                        'pr_id' => $pr->id,
                        'pr_hash' => $pr->hash,
                        'pr_number' => $pr->pr_number,
                    ],
                    [
                        'pr_number' => $pr->pr_number ?? '-',
                        'deadline' => BusinessTime::format($deadline, 'd/m/Y H:i'),
                    ],
                );
            }

            return $event;
        });
    }

    private function record(PurchaseRequisition $pr, User $actor, string $event, ?DateTimeInterface $previous, DateTimeInterface $deadline, ?string $reason = null): PrBiddingEvent
    {
        return PrBiddingEvent::create([
            'pr_id' => $pr->id,
            'event' => $event,
            'payload' => ['deadline' => QuotationDeadline::iso($deadline), 'previous' => QuotationDeadline::iso($previous)],
            'reason' => $reason,
            'actor_id' => $actor->id,
        ]);
    }

    /**
     * The active invited suppliers; a requisition without invitations is open
     * to every import supplier.
     *
     * @return Collection<int, User>
     */
    public function suppliersWhoMayQuote(PurchaseRequisition $pr): Collection
    {
        $query = User::importEligible();

        if ($pr->allInvitedSuppliers()->exists()) {
            $query->whereIn('id', $pr->invitedSuppliers()->pluck('users.id'));
        }

        return $query->get();
    }
}
