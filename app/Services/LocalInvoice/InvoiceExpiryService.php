<?php

namespace App\Services\LocalInvoice;

use App\Enums\LocalInvoiceStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\BusinessRuleException;
use App\Models\LocalInvoice;
use App\Models\LocalInvoiceStatusHistory;
use App\Models\User;
use App\Support\BusinessCalendar;
use App\Support\BusinessTime;
use App\Support\StatusHelper;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class InvoiceExpiryService
{
    public const OUTCOME_SKIPPED = 'skipped';

    public const OUTCOME_MOVED = 'moved';

    public const OUTCOME_MISSED = 'missed';

    public const OUTCOME_EXPIRED = 'expired';

    public function __construct(
        private readonly LocalGrReservationService $reservations,
        private readonly DeliveryScheduleValidator $deliveryScheduleValidator,
        private readonly InvoiceNotificationService $notifications,
        private readonly BusinessCalendar $calendar,
    ) {}

    /**
     * Judge a delivery date that has passed. Only yesterday's date counts as a miss. An older one means
     * nobody was judging it that day (before this rule was active, or the scheduler was down), and a closed
     * office is not the supplier's fault, so both only move to the next open Wednesday.
     */
    public function processPastSchedule(LocalInvoice $invoice): string
    {
        return DB::transaction(function () use ($invoice): string {
            $locked = LocalInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $scheduled = $locked->scheduled_physical_delivery_date?->toDateString();
            $today = BusinessTime::today();

            if ($locked->status !== LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT
                || $scheduled === null || $scheduled >= $today->toDateString()) {
                return self::OUTCOME_SKIPPED;
            }

            if ($scheduled < $today->subDay()->toDateString() || $this->calendar->closureName($scheduled) !== null) {
                $next = $this->moveToNextDeliveryDate($locked);
                $this->recordEvent($locked, 'rescheduled', null, $next === null ? null : __('local_invoice.history.rescheduled', ['date' => $next]));

                return self::OUTCOME_MOVED;
            }

            return $this->recordMissedDelivery($locked)->status === LocalInvoice::STATUS_EXPIRED
                ? self::OUTCOME_EXPIRED
                : self::OUTCOME_MISSED;
        });
    }

    /**
     * The first missed delivery moves the schedule to the next open Wednesday; the second expires the
     * invoice and frees its goods receipts. No actor means the portal decided.
     */
    public function recordMissedDelivery(LocalInvoice $invoice, ?User $actor = null): LocalInvoice
    {
        return DB::transaction(function () use ($invoice, $actor) {
            $locked = LocalInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT) {
                throw new BusinessRuleException(__('local_invoice.validation.missed_status', [
                    'status' => StatusHelper::localInvoiceLabel($locked->status),
                ]));
            }

            $missed = $locked->missed_delivery_count + 1;

            if ($missed >= LocalInvoice::MAX_MISSED_DELIVERIES) {
                return app(LocalInvoiceStateEngine::class)->transition(
                    model: $locked,
                    target: LocalInvoiceStatus::EXPIRED,
                    actor: $actor,
                    reason: __('local_invoice.history.expired'),
                    metadata: [
                        'event' => 'expired',
                        'attributes' => [
                            'missed_delivery_count' => $missed,
                            'expired_at' => now(),
                        ],
                        'after_transition' => fn (LocalInvoice $expired) => $this->reservations->release($expired, $actor),
                    ]
                );
            }

            $missedDate = $locked->scheduled_physical_delivery_date?->toDateString();
            $locked->missed_delivery_count = $missed;
            $next = $this->moveToNextDeliveryDate($locked);
            $this->recordEvent($locked, 'delivery_missed', $actor, __('local_invoice.history.delivery_missed'), array_filter([
                'missed_date' => $missedDate,
                'next_date' => $next,
            ]));

            return $locked->fresh();
        });
    }

    public function rescheduleDelivery(LocalInvoice $invoice, CarbonInterface $newDate, User $actor): LocalInvoice
    {
        try {
            $this->deliveryScheduleValidator->assert($newDate);
        } catch (ValidationException $e) {
            throw new BusinessRuleArgumentException($e->validator->errors()->first());
        }

        return DB::transaction(function () use ($invoice, $newDate, $actor) {
            $locked = LocalInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT) {
                throw new BusinessRuleException(__('local_invoice.validation.reschedule_status', [
                    'status' => StatusHelper::localInvoiceLabel($locked->status),
                ]));
            }

            if ($locked->missed_delivery_count >= LocalInvoice::MAX_MISSED_DELIVERIES) {
                throw new BusinessRuleException(__('local_invoice.validation.reschedule_limit'));
            }

            Gate::forUser($actor)->authorize('reschedule', $locked);

            $date = $newDate->toDateString();
            if ($locked->scheduled_physical_delivery_date?->toDateString() === $date) {
                return $locked;
            }

            $locked->update([
                'scheduled_physical_delivery_date' => $date,
                'rescheduled_at' => now(),
                'rescheduled_by' => $actor->id,
            ]);
            $this->recordEvent($locked, 'rescheduled', $actor, __('local_invoice.history.rescheduled', ['date' => $date]));

            return $locked->fresh();
        });
    }

    private function moveToNextDeliveryDate(LocalInvoice $locked): ?string
    {
        $next = $this->calendar->nextDeliveryDate(BusinessTime::today())?->toDateString();
        $locked->fill([
            'scheduled_physical_delivery_date' => $next,
            'delivery_reminder_sent_at' => null,
            'rescheduled_at' => now(),
            'rescheduled_by' => null,
        ])->save();

        return $next;
    }

    /** @param  array<string, string>  $dates */
    private function recordEvent(LocalInvoice $locked, string $event, ?User $actor, ?string $notes, array $dates = []): void
    {
        /** @var LocalInvoiceStatusHistory $history */
        $history = $locked->statusHistories()->create([
            'from_status' => $locked->status,
            'to_status' => $locked->status,
            'actor_id' => $actor?->id,
            'event' => $event,
            'notes' => $notes,
            'created_at' => now(),
        ]);

        $this->notifications->send($locked, $history, $dates);
    }
}
