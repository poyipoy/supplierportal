<?php

namespace App\Support\Procurement;

use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;

/**
 * The quotation deadline of a requisition. The deadline second itself is already
 * closed: PHP (isPassed), SQL (PurchaseRequisition::quotationClosed) and the
 * browser (resources/js/quotation-deadline.js) all decide "now >= deadline".
 */
final class QuotationDeadline
{
    /** Business time used when only a date is picked. */
    public const DEFAULT_TIME = '17:00';

    /** A validated business-timezone date and time from a form, as the UTC instant to store. */
    public static function fromInput(?string $date, ?string $time): ?CarbonImmutable
    {
        if ($date === null || $date === '') {
            return null;
        }

        $time = $time === null || $time === '' ? self::DEFAULT_TIME : $time;

        return BusinessTime::toStorage(CarbonImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$time, BusinessTime::tz()));
    }

    public static function isPassed(DateTimeInterface $deadline, ?DateTimeInterface $at = null): bool
    {
        return ($at ?? now())->getTimestamp() >= $deadline->getTimestamp();
    }

    /**
     * Guard shared by every requisition submit path. A sealed requisition needs
     * a deadline to open against, whatever the flag says.
     *
     * @throws ValidationException
     */
    public static function assertSubmittable(?DateTimeInterface $deadline, bool $sealed = false): void
    {
        $error = match (true) {
            $deadline === null => $sealed || ProcurementFeatures::requireQuotationDeadline() ? 'required_on_submit' : null,
            self::isPassed($deadline) => 'must_be_future',
            default => null,
        };

        if ($error !== null) {
            throw ValidationException::withMessages(['quotation_deadline_date' => __('procurement.deadline.'.$error)]);
        }
    }

    public static function iso(?DateTimeInterface $at): ?string
    {
        return $at === null ? null : CarbonImmutable::instance($at)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** "2 days 3 hours left". Must read the same as formatRemaining() in the browser module. */
    public static function remainingLabel(DateTimeInterface $deadline, ?DateTimeInterface $now = null): string
    {
        $seconds = $deadline->getTimestamp() - ($now ?? now())->getTimestamp();
        if ($seconds <= 0) {
            return __('procurement.deadline.closed');
        }

        $minutes = (int) ceil($seconds / 60);
        $days = intdiv($minutes, 1440);
        $hours = intdiv($minutes % 1440, 60);
        $rest = $minutes % 60;

        $parts = match (true) {
            $days > 0 => ['days' => $days, 'hours' => $hours],
            $hours > 0 => ['hours' => $hours, 'minutes' => $rest],
            default => ['minutes' => $rest],
        };

        $time = collect($parts)
            ->filter()
            ->map(fn (int $count, string $unit) => trans_choice('procurement.deadline.'.$unit, $count, ['count' => $count]))
            ->implode(' ');

        return __('procurement.deadline.left', ['time' => $time]);
    }

    /**
     * Wording for the browser countdown, in the current locale.
     *
     * @return array<string, string>
     */
    public static function copy(): array
    {
        $copy = [
            'closed' => __('procurement.deadline.closed'),
            // Placeholders stay for the browser to fill.
            'left' => __('procurement.deadline.left'),
        ];
        foreach (['day' => 'days', 'hour' => 'hours', 'minute' => 'minutes'] as $name => $key) {
            $copy[$name.'_one'] = trans_choice('procurement.deadline.'.$key, 1, ['count' => ':count']);
            $copy[$name.'_other'] = trans_choice('procurement.deadline.'.$key, 2, ['count' => ':count']);
        }

        return $copy;
    }
}
