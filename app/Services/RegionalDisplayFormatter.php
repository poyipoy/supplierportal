<?php

namespace App\Services;

use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\NumberFormat;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Throwable;

/** Presentation only: accepts typed instants, calendar dates and trusted numeric display text. */
class RegionalDisplayFormatter
{
    private array $preferences;

    private array $registry;

    public function __construct(array $preferences)
    {
        $this->registry = config('regional_display');
        $this->preferences = [];
        foreach (['timezone' => 'timezones', 'date_format' => 'date_formats', 'time_format' => 'time_formats', 'number_format' => 'number_formats'] as $field => $registry) {
            $value = $preferences[$field] ?? null;
            $this->preferences[$field] = is_string($value) && isset($this->registry[$registry][$value])
                ? $value : config('user_preferences.defaults.'.$field);
        }
        // Only the server-resolved display zone (UserPreferenceService::displayTimezone) may name an
        // IANA zone outside the registry; a raw 'timezone' value stays registry-bound.
        $display = $preferences['display_timezone'] ?? null;
        if (is_string($display) && (isset($this->registry['timezones'][$display]) || in_array($display, DateTimeZone::listIdentifiers(), true))) {
            $this->preferences['timezone'] = $display;
        }
    }

    public function date(string|DateTimeInterface|null $value, string $profile = 'human'): ?string
    {
        if ($value === null) {
            return null;
        }

        $pattern = $this->registry['date_profiles'][$profile] ?? throw new InvalidArgumentException('Unknown calendar date presentation profile.');
        // DATE semantics preserve the source calendar day, including when given a model's Carbon date cast.
        $date = $value instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : $this->calendarDate($value);

        return $date === null ? (string) $value : $this->localizedFormat($date, $this->datePattern($pattern));
    }

    /** Localize a fixed calendar-date pattern without applying the user's regional date-format choice. */
    public function fixedDate(string|DateTimeInterface|null $value, string $pattern = 'd M Y'): ?string
    {
        if ($value === null) {
            return null;
        }

        $date = $value instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : $this->calendarDate($value);

        return $date === null ? (string) $value : $this->localizedFormat($date, $pattern);
    }

    public function timestamp(DateTimeInterface $value, string $profile = 'datetime'): string
    {
        $patterns = $this->registry['timestamp_profiles'][$profile] ?? throw new InvalidArgumentException('Unknown timestamp presentation profile.');
        $instant = $this->instant($value);
        $text = $this->localizedFormat($instant, $this->datePattern($patterns['date']));
        if ($patterns['time'] !== null) {
            $text .= $patterns['separator'].$this->localizedFormat($instant, $this->timePattern($patterns['time']));
        }

        return $text.$this->zoneLabel($instant);
    }

    /** For a time the reader acts on: without a chosen zone, business time with its name, never an unnamed UTC clock. */
    public function zonedTimestamp(DateTimeInterface $value, string $profile = 'datetime'): string
    {
        if ($this->preferences['timezone'] !== 'system') {
            return $this->timestamp($value, $profile);
        }

        return $this->timestamp(BusinessTime::toBusiness($value), $profile).' '.BusinessTime::label();
    }

    public function time(DateTimeInterface $value): string
    {
        $instant = $this->instant($value);

        return $this->localizedFormat($instant, $this->timePattern('H:i')).$this->zoneLabel($instant);
    }

    /** Full weekday-abbreviated chat timestamp with regional date, time, and explicit zone label. */
    public function chatTimestamp(DateTimeInterface|string|null $value): string
    {
        $instant = $this->zonedInstant($value);
        if ($instant === null) {
            return '';
        }

        return $this->localizedFormat($instant, 'D, '.$this->datePattern('d M Y').', '.$this->timePattern('H:i')).$this->zonedLabel($instant);
    }

    /** Compact clock-and-zone chat timestamp (e.g., 14:30 WIB or 2:30 PM WIB) matching chatTimestamp(). */
    public function chatTimeShort(DateTimeInterface|string|null $value): string
    {
        $instant = $this->zonedInstant($value);
        if ($instant === null) {
            return '';
        }

        return $this->localizedFormat($instant, $this->timePattern('H:i')).$this->zonedLabel($instant);
    }

    /** Calendar date key (Y-m-d) in the same display zone used by chatTimestamp(). */
    public function chatDateKey(DateTimeInterface|string|null $value): ?string
    {
        return $this->zonedInstant($value)?->format('Y-m-d');
    }

    /** Day divider label with full weekday and regional date, prefixed with Today/Yesterday when applicable. */
    public function chatDateLabel(DateTimeInterface|string|null $value, ?DateTimeInterface $referenceNow = null): string
    {
        $instant = $this->zonedInstant($value);
        if ($instant === null) {
            return '';
        }

        $nowInstant = $this->zonedInstant($referenceNow ?? BusinessTime::now()) ?? $this->zonedInstant(BusinessTime::now());
        $dateKey = $instant->format('Y-m-d');
        $todayKey = $nowInstant->format('Y-m-d');
        $yesterdayKey = $nowInstant->setTime(12, 0)->modify('-1 day')->format('Y-m-d');
        $fullDate = $this->localizedFormat($instant, 'l, '.$this->datePattern('d M Y'));

        if ($dateKey === $todayKey) {
            return __('negotiation_workspace.timeline.today').', '.$fullDate;
        }

        if ($dateKey === $yesterdayKey) {
            return __('negotiation_workspace.timeline.yesterday').', '.$fullDate;
        }

        return $fullDate;
    }

    /** Localize month names while retaining the established month/year chart pattern. */
    public function monthYear(DateTimeInterface $value): string
    {
        return $this->localizedFormat(DateTimeImmutable::createFromInterface($value), 'M Y');
    }

    /** Translate textual date parts after the unchanged business-time conversion. */
    public function businessTime(DateTimeInterface $value, string $pattern = 'd M Y H:i'): string
    {
        $businessTime = BusinessTime::toBusiness($value);

        return $this->localizedFormat(DateTimeImmutable::createFromInterface($businessTime), $pattern);
    }

    /** Group exact decimal money before applying the user's numeric separators. */
    public function money(string|int|null $amount, int $scale = 2, string $profile = 'indonesian'): string
    {
        $source = $this->registry['number_profiles'][$profile] ?? throw new InvalidArgumentException('Unknown numeric presentation profile.');
        $parts = explode('.', Money::normalize($amount, $scale));
        $integer = preg_replace('/\B(?=(?:[0-9]{3})+(?![0-9]))/', $source['group'], $parts[0]);
        $text = $integer.(isset($parts[1]) ? $source['decimal'].$parts[1] : '');

        return $this->number($text, $profile);
    }

    /**
     * Price/amount display with NumberFormat::maxDecimals precision (trailing zeros trimmed) plus
     * thousands grouping. 'system' keeps the surface's native profile; explicit presets transcode.
     */
    public function groupedDecimal(mixed $value, int $maxDecimals = 2, string $profile = 'international'): string
    {
        $source = $this->registry['number_profiles'][$profile] ?? null;
        if (! in_array($profile, ['international', 'indonesian'], true) || $source === null) {
            throw new InvalidArgumentException('Unknown numeric presentation profile.');
        }
        $grouped = NumberFormat::grouped($value, $maxDecimals);
        if ($grouped === '-') {
            return '-';
        }

        return $this->number(strtr($grouped, [',' => $source['group'], '.' => $source['decimal']]), $profile);
    }

    /** Transcode separators only; no float conversion, rounding or fractional digit changes. */
    public function number(string $text, string $profile = 'international'): string
    {
        $target = $this->preferences['number_format'];
        if ($target === 'system') {
            return $text;
        }

        $source = $this->registry['number_profiles'][$profile] ?? throw new InvalidArgumentException('Unknown numeric presentation profile.');
        $destination = $this->registry['number_profiles'][$target];
        $decimal = preg_quote($source['decimal'], '/');
        $group = preg_quote($source['group'], '/');
        $integerPattern = $source['group'] === '' ? '[0-9]+' : '(?:[0-9]+|[0-9]{1,3}(?:'.$group.'[0-9]{3})+)';
        if (! preg_match('/^(\s*)([+-]?)('.$integerPattern.')(?:'.$decimal.'([0-9]+))?(\s*)$/D', $text, $parts)) {
            return $text;
        }
        $integer = $source['group'] === '' ? $parts[3] : str_replace($source['group'], '', $parts[3]);
        $grouped = preg_replace('/\B(?=(?:[0-9]{3})+(?![0-9]))/', $destination['group'], $integer);
        $fraction = isset($parts[4]) && $parts[4] !== '' ? $destination['decimal'].$parts[4] : '';

        return $parts[1].$parts[2].$grouped.$fraction.($parts[5] ?? '');
    }

    private function calendarDate(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if (! $date || $date->format('Y-m-d') !== $value) {
            return null;
        }

        return $date;
    }

    private function instant(DateTimeInterface $value): DateTimeImmutable
    {
        $instant = DateTimeImmutable::createFromInterface($value);

        return $this->preferences['timezone'] === 'system'
            ? $instant : $instant->setTimezone(new DateTimeZone($this->preferences['timezone']));
    }

    private function zonedInstant(DateTimeInterface|string|null $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            $instant = DateTimeImmutable::createFromInterface($value);
        } else {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            try {
                $instant = DateTimeImmutable::createFromInterface(CarbonImmutable::parse($trimmed, config('app.timezone')));
            } catch (Throwable) {
                return null;
            }
        }

        $timezone = $this->preferences['timezone'] === 'system'
            ? BusinessTime::tz()
            : $this->preferences['timezone'];

        return $instant->setTimezone(new DateTimeZone($timezone));
    }

    private function zonedLabel(DateTimeImmutable $instant): string
    {
        if ($this->preferences['timezone'] === 'system') {
            return ' '.BusinessTime::label();
        }

        return $this->zoneLabel($instant);
    }

    private function datePattern(string $legacy): string
    {
        return $this->registry['date_formats'][$this->preferences['date_format']]['format'] ?? $legacy;
    }

    private function timePattern(string $legacy): string
    {
        return $this->registry['time_formats'][$this->preferences['time_format']]['format'] ?? $legacy;
    }

    private function localizedFormat(DateTimeImmutable $value, string $pattern): string
    {
        return Carbon::instance($value)
            ->locale(app()->getLocale())
            ->translatedFormat($pattern);
    }

    private function zoneLabel(DateTimeImmutable $instant): string
    {
        $timezone = $this->preferences['timezone'];
        if ($timezone === 'system') {
            return '';
        }
        // Registry zones keep their established label (WIB); other zones show the offset in effect at this instant.
        $label = $this->registry['timezones'][$timezone]['zone_label'] ?? 'UTC'.$instant->format('P');

        return $label === '' ? '' : ' '.$label;
    }
}
