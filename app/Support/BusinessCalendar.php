<?php

namespace App\Support;

use App\Models\BusinessHoliday;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Working days of the office: every day except weekends and closed business holidays.
 *
 * Registered as a scoped binding; each year's holidays are read at most once per request.
 *
 * Methods taking a calendar date use the value's own Y-m-d and never convert its timezone. A
 * caller holding an instant converts it with BusinessTime::toBusiness() first. Methods taking an
 * instant (subtractWorkingHours, slaCutoff, isWithinOfficeHours) do that conversion themselves.
 */
final class BusinessCalendar
{
    /** How far ahead nextDeliveryDate() looks. */
    private const DELIVERY_SEARCH_WEEKS = 26;

    /** @var array<int, array<string, string>> year => [Y-m-d => holiday name] */
    private array $years = [];

    /** Drop the years already read, after business_holidays has been written. */
    public function forget(): void
    {
        $this->years = [];
    }

    /** Name of the closed holiday on this date, or null. A plain weekend has no name. */
    public function closureName(DateTimeInterface|string $date): ?string
    {
        $day = $this->calendarDate($date);

        return $this->closedInYear($day->year)[$day->toDateString()] ?? null;
    }

    public function isWorkingDay(DateTimeInterface|string $date): bool
    {
        $day = $this->calendarDate($date);

        return ! in_array($day->isoWeekday(), config('business_calendar.weekend'), true)
            && $this->closureName($day) === null;
    }

    /**
     * Walk back a number of working hours. Every working day counts as 24 hours and non-working
     * days are skipped entirely. Starting on a non-working day, the count begins at the end of the
     * previous working day.
     *
     * The result is in the business timezone: pass it through BusinessTime::toStorage() before
     * comparing it with a timestamp column.
     */
    public function subtractWorkingHours(DateTimeInterface $from, int $hours): CarbonImmutable
    {
        if ($hours < 0) {
            throw new InvalidArgumentException('Working hours to subtract cannot be negative.');
        }

        // The cursor is the end of the time still to be counted.
        $cursor = BusinessTime::toBusiness($from);
        if (! $this->isWorkingDay($cursor)) {
            $cursor = $cursor->startOfDay();
        }
        $remaining = $hours * 3600;

        while ($remaining > 0) {
            // Midnight belongs to the day that ends there.
            $dayStart = $cursor->equalTo($cursor->startOfDay()) ? $cursor->subDay() : $cursor->startOfDay();

            if ($this->isWorkingDay($dayStart)) {
                $available = $cursor->getTimestamp() - $dayStart->getTimestamp();
                if ($remaining <= $available) {
                    return $cursor->subSeconds($remaining);
                }
                $remaining -= $available;
            }

            $cursor = $dayStart;
        }

        return $cursor;
    }

    /**
     * The latest start that has waited this many SLA hours at $now. With the SLA flag on these are
     * working hours, so 48 means 2 working days. Business timezone, as subtractWorkingHours().
     */
    public function slaCutoff(DateTimeInterface $now, int $hours): CarbonImmutable
    {
        return config('business_calendar.sla_enabled')
            ? $this->subtractWorkingHours($now, $hours)
            : BusinessTime::toBusiness($now)->subHours($hours);
    }

    /** First Wednesday strictly after the given date on which the office is not closed. */
    public function nextDeliveryDate(DateTimeInterface|string $after): ?CarbonImmutable
    {
        $wednesday = $this->calendarDate($after)->next(CarbonImmutable::WEDNESDAY);

        for ($week = 0; $week < self::DELIVERY_SEARCH_WEEKS; $week++, $wednesday = $wednesday->addWeek()) {
            if ($this->closureName($wednesday) === null) {
                return $wednesday;
            }
        }

        return null;
    }

    /**
     * Closed holidays from one date to another, both included.
     *
     * @return array<string, string> Y-m-d => holiday name, in date order
     */
    public function closedDatesBetween(DateTimeInterface|string $from, DateTimeInterface|string $to): array
    {
        $start = $this->calendarDate($from);
        $end = $this->calendarDate($to);
        $closed = [];

        for ($year = $start->year; $year <= $end->year; $year++) {
            foreach ($this->closedInYear($year) as $date => $name) {
                if ($date >= $start->toDateString() && $date <= $end->toDateString()) {
                    $closed[$date] = $name;
                }
            }
        }

        return $closed;
    }

    public function isWithinOfficeHours(?DateTimeInterface $at = null): bool
    {
        $moment = $at === null ? BusinessTime::now() : BusinessTime::toBusiness($at);
        $time = $moment->format('H:i');

        return $this->isWorkingDay($moment)
            && $time >= config('business_calendar.office_hours.start')
            && $time < config('business_calendar.office_hours.end');
    }

    private function calendarDate(DateTimeInterface|string $date): CarbonImmutable
    {
        return BusinessTime::parseDate($date instanceof DateTimeInterface ? $date->format('Y-m-d') : $date);
    }

    /** @return array<string, string> */
    private function closedInYear(int $year): array
    {
        return $this->years[$year] ??= BusinessHoliday::query()
            ->where('is_closed', true)
            ->whereBetween('date', ["{$year}-01-01", "{$year}-12-31"])
            ->orderBy('date')
            ->get(['date', 'name'])
            ->mapWithKeys(fn (BusinessHoliday $holiday) => [$holiday->date->toDateString() => $holiday->name])
            ->all();
    }
}
