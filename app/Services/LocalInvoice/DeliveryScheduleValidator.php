<?php

namespace App\Services\LocalInvoice;

use App\Services\RegionalDisplayFormatter;
use App\Support\BusinessCalendar;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;

final class DeliveryScheduleValidator
{
    public function __construct(private BusinessCalendar $calendar) {}

    /**
     * Assert that physical document delivery date is valid: not in the past, a Wednesday and, while
     * business_calendar.delivery_enabled is on, not a closed holiday.
     *
     * @throws ValidationException
     */
    public function assert(DateTimeInterface|string $date, string $field = 'scheduled_physical_delivery_date'): void
    {
        $sched = $date instanceof DateTimeInterface
            ? BusinessTime::toBusiness($date)->startOfDay()
            : BusinessTime::parseDate($date);

        if ($sched->isBefore(BusinessTime::today())) {
            throw ValidationException::withMessages([
                $field => __('local_invoice.validation.delivery_past'),
            ]);
        }

        if ($sched->dayOfWeek !== CarbonImmutable::WEDNESDAY) {
            throw ValidationException::withMessages([
                $field => __('local_invoice.validation.delivery_wednesday'),
            ]);
        }

        if (config('business_calendar.delivery_enabled') && ($holiday = $this->calendar->closureName($sched)) !== null) {
            throw ValidationException::withMessages([
                $field => $this->holidayMessage($sched, $holiday),
            ]);
        }
    }

    private function holidayMessage(CarbonImmutable $date, string $holiday): string
    {
        $formatter = app(RegionalDisplayFormatter::class);
        $next = $this->calendar->nextDeliveryDate($date);
        $replace = ['date' => $formatter->date($date->toDateString()), 'holiday' => $holiday];

        return $next === null
            ? __('local_invoice.validation.delivery_holiday_no_next', $replace)
            : __('local_invoice.validation.delivery_holiday', $replace + ['next' => $formatter->date($next->toDateString())]);
    }
}
