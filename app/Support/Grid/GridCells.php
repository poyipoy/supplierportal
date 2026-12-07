<?php

namespace App\Support\Grid;

use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\NumberFormat;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Typed, zero-raw-HTML cell payload builders matching Section 5.1 of the ADASI Grid protocol.
 *
 * Frontend renderers display every text/label/tooltip via DOM textContent/attributes (never innerHTML),
 * numeric/money values retain exact BCMath-safe decimal strings in `raw`, and all URLs pass GridUrl.
 */
final class GridCells
{
    /** @var list<string> */
    public const STATUS_TONES = ['neutral', 'info', 'success', 'warning', 'error', 'primary'];

    /** @var list<string> */
    public const ALLOWED_TARGETS = ['_self', '_blank'];

    /**
     * @return array<string, mixed>
     */
    public static function text(
        ?string $raw,
        ?string $formatted = null,
        ?string $tooltip = null,
        ?string $subtitle = null,
        ?string $subtitleTone = null,
    ): array {
        $cell = [
            'type' => 'text',
            'raw' => $raw,
            'formatted' => $formatted ?? ($raw !== null && $raw !== '' ? $raw : '—'),
        ];

        if ($tooltip !== null) {
            $cell['tooltip'] = $tooltip;
        }

        self::applySubtitle($cell, $subtitle, $subtitleTone);

        return $cell;
    }

    /**
     * @param  list<string|array{label: string, tone?: string, icon?: string|null, tooltip?: string|null}>  $badges
     * @return array<string, mixed>
     */
    public static function link(
        ?string $raw,
        ?string $href,
        ?string $formatted = null,
        ?string $tooltip = null,
        ?string $target = null,
        ?string $subtitle = null,
        ?string $subtitleTone = null,
        array $badges = [],
    ): array {
        $safeHref = GridUrl::assertNullableSafe($href, 'href');

        if ($target !== null && ! in_array($target, self::ALLOWED_TARGETS, true)) {
            throw new InvalidArgumentException("Unsupported grid link target [{$target}].");
        }

        $cell = [
            'type' => 'link',
            'raw' => $raw,
            'formatted' => $formatted ?? ($raw !== null && $raw !== '' ? $raw : '—'),
            'href' => $safeHref,
        ];

        if ($tooltip !== null) {
            $cell['tooltip'] = $tooltip;
        }

        if ($target !== null) {
            $cell['target'] = $target;
        }

        self::applySubtitle($cell, $subtitle, $subtitleTone);

        if ($badges !== []) {
            $normalizedBadges = self::normalizeBadges($badges)['items'];
            if ($normalizedBadges !== []) {
                $cell['badges'] = $normalizedBadges;
            }
        }

        return $cell;
    }

    /**
     * @param  list<string|array{label: string, tone?: string, icon?: string|null, tooltip?: string|null}>  $badges
     * @return array<string, mixed>
     */
    public static function status(
        ?string $raw,
        string $label,
        string $tone = 'neutral',
        ?string $icon = null,
        ?string $tooltip = null,
        array $badges = [],
        ?string $subtitle = null,
        ?string $subtitleTone = null,
    ): array {
        self::assertValidTone($tone);
        self::assertValidIcon($icon);

        $cell = [
            'type' => 'status',
            'raw' => $raw,
            'formatted' => $label,
            'label' => $label,
            'tone' => $tone,
            'icon' => $icon,
        ];

        if ($tooltip !== null) {
            $cell['tooltip'] = $tooltip;
        }

        if ($badges !== []) {
            $normalizedBadges = self::normalizeBadges($badges)['items'];
            if ($normalizedBadges !== []) {
                $cell['badges'] = $normalizedBadges;
            }
        }

        self::applySubtitle($cell, $subtitle, $subtitleTone);

        return $cell;
    }

    /**
     * Monetary cell preserving exact BCMath-normalized decimal string in `raw`.
     *
     * @return array<string, mixed>
     */
    public static function money(
        string|int|float|null $raw,
        ?string $formatted = null,
        ?string $currency = null,
        int $scale = Money::SCALE,
        bool $unavailable = false,
        ?string $unavailableLabel = null,
        ?string $subtitle = null,
        ?string $subtitleTone = null,
    ): array {
        if ($scale < 0 || $scale > 8) {
            throw new InvalidArgumentException("Invalid monetary scale [{$scale}].");
        }

        if ($unavailable || $raw === null || $raw === '') {
            $cell = [
                'type' => 'money',
                'raw' => null,
                'formatted' => $formatted ?? $unavailableLabel ?? '—',
                'currency' => $currency,
                'unavailable' => $unavailable,
            ];
            self::applySubtitle($cell, $subtitle, $subtitleTone);

            return $cell;
        }

        $normalized = Money::normalize($raw, $scale);
        if (bccomp($normalized, '0', $scale) === 0) {
            $normalized = Money::zero($scale);
        }
        $display = $formatted ?? self::formatGroupedDecimalString($normalized, $currency);

        $cell = [
            'type' => 'money',
            'raw' => $normalized,
            'formatted' => $display,
            'currency' => $currency,
            'unavailable' => false,
        ];
        self::applySubtitle($cell, $subtitle, $subtitleTone);

        return $cell;
    }

    /**
     * Numeric cell preserving exact BCMath-safe decimal string in `raw`.
     *
     * @return array<string, mixed>
     */
    public static function number(
        string|int|float|null $raw,
        ?string $formatted = null,
        int $maxDecimals = 2,
        ?string $unit = null,
        ?string $subtitle = null,
        ?string $subtitleTone = null,
    ): array {
        if ($maxDecimals < 0 || $maxDecimals > 12) {
            throw new InvalidArgumentException("Invalid numeric maxDecimals [{$maxDecimals}].");
        }

        $normalized = self::normalizeExactNumber($raw, $maxDecimals);

        if ($normalized === null) {
            $display = $formatted ?? '—';
        } else {
            $display = $formatted ?? (
                NumberFormat::grouped($normalized, $maxDecimals)
                .($unit !== null && $unit !== '' ? ' '.$unit : '')
            );
        }

        $cell = [
            'type' => 'number',
            'raw' => $normalized,
            'formatted' => $display,
        ];

        if ($unit !== null) {
            $cell['unit'] = $unit;
        }

        self::applySubtitle($cell, $subtitle, $subtitleTone);

        return $cell;
    }

    /**
     * Pure calendar-date cell (`Y-m-d`) with zero timezone drift (Business Time Invariant #11).
     *
     * @return array<string, mixed>
     */
    public static function date(
        DateTimeInterface|string|null $raw,
        ?string $formatted = null,
        ?string $tooltip = null,
        ?string $subtitle = null,
        ?string $subtitleTone = null,
    ): array {
        $isoDate = self::normalizeCalendarDate($raw);

        $cell = [
            'type' => 'date',
            'raw' => $isoDate,
            'formatted' => $formatted ?? ($isoDate ?? '—'),
        ];

        if ($tooltip !== null) {
            $cell['tooltip'] = $tooltip;
        }

        self::applySubtitle($cell, $subtitle, $subtitleTone);

        return $cell;
    }

    /**
     * Timestamp cell storing UTC ISO-8601 instant in `raw` and BusinessTime formatted string + zone label.
     *
     * @return array<string, mixed>
     */
    public static function datetime(
        DateTimeInterface|string|null $raw,
        ?string $formatted = null,
        ?string $tz = null,
        ?string $tooltip = null,
        ?string $subtitle = null,
        ?string $subtitleTone = null,
    ): array {
        if ($raw === null || $raw === '') {
            $cell = [
                'type' => 'datetime',
                'raw' => null,
                'formatted' => $formatted ?? '—',
                'tz' => $tz,
            ];
        } else {
            $business = BusinessTime::toBusiness($raw);
            $utcIso = BusinessTime::toStorage($business)->toIso8601ZuluString();

            $cell = [
                'type' => 'datetime',
                'raw' => $utcIso,
                'formatted' => $formatted ?? BusinessTime::format($raw),
                'tz' => $tz ?? BusinessTime::label(),
            ];
        }

        if ($tooltip !== null) {
            $cell['tooltip'] = $tooltip;
        }

        self::applySubtitle($cell, $subtitle, $subtitleTone);

        return $cell;
    }

    /**
     * Structured list of status/tag badges (zero raw HTML).
     *
     * @param  list<string|array{label: string, tone?: string, icon?: string|null, tooltip?: string|null}>  $items
     * @return array<string, mixed>
     */
    public static function badgeList(array $items, string $emptyLabel = '—'): array
    {
        $parsed = self::normalizeBadges($items);

        return [
            'type' => 'badge_list',
            'raw' => $parsed['labels'],
            'formatted' => $parsed['labels'] === [] ? $emptyLabel : implode(', ', $parsed['labels']),
            'items' => $parsed['items'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function boolean(
        ?bool $raw,
        ?string $trueLabel = null,
        ?string $falseLabel = null,
        string $nullLabel = '—',
    ): array {
        return [
            'type' => 'boolean',
            'raw' => $raw,
            'formatted' => match ($raw) {
                true => $trueLabel ?? 'Yes',
                false => $falseLabel ?? 'No',
                null => $nullLabel,
            },
            'tone' => $raw === true ? 'success' : 'neutral',
        ];
    }

    private static function normalizeExactNumber(string|int|float|null $raw, int $scale): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_int($raw)) {
            return (string) $raw;
        }

        if (is_float($raw)) {
            if (! is_finite($raw)) {
                throw new InvalidArgumentException('Grid numeric cell value must be finite.');
            }

            return Money::normalize($raw, $scale);
        }

        $trimmed = trim($raw);
        if (preg_match('/\A[+-]?\d+(?:\.\d+)?\z/', $trimmed) !== 1) {
            throw new InvalidArgumentException("Grid numeric cell value [{$raw}] is not a plain decimal string.");
        }

        return str_starts_with($trimmed, '+') ? substr($trimmed, 1) : $trimmed;
    }

    private static function formatGroupedDecimalString(string $normalized, ?string $currency): string
    {
        $negative = str_starts_with($normalized, '-');
        $unsigned = $negative ? substr($normalized, 1) : $normalized;
        $parts = explode('.', $unsigned, 2);
        $groupedInt = preg_replace('/\B(?=(?:[0-9]{3})+(?![0-9]))/', ',', $parts[0]);
        $numberText = ($negative ? '-' : '').$groupedInt.(isset($parts[1]) ? '.'.$parts[1] : '');

        return $currency !== null && $currency !== ''
            ? $currency.' '.$numberText
            : $numberText;
    }

    private static function normalizeCalendarDate(DateTimeInterface|string|null $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if ($raw instanceof DateTimeInterface) {
            return $raw->format('Y-m-d');
        }

        $trimmed = trim($raw);
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $trimmed, $matches) !== 1) {
            throw new InvalidArgumentException("Grid date cell value [{$raw}] must be an exact Y-m-d calendar date.");
        }

        if (! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            throw new InvalidArgumentException("Grid date cell value [{$raw}] is not a valid calendar date.");
        }

        return $trimmed;
    }

    /**
     * @param  array<string, mixed>  $cell
     */
    private static function applySubtitle(array &$cell, ?string $subtitle, ?string $subtitleTone): void
    {
        if ($subtitle !== null && $subtitle !== '') {
            $cell['subtitle'] = $subtitle;
            if ($subtitleTone !== null) {
                self::assertValidTone($subtitleTone);
                $cell['subtitle_tone'] = $subtitleTone;
            }
        }
    }

    /**
     * @param  list<string|array{label: string, tone?: string, icon?: string|null, tooltip?: string|null}>  $items
     * @return array{items: list<array<string, mixed>>, labels: list<string>}
     */
    private static function normalizeBadges(array $items): array
    {
        $normalized = [];
        $labels = [];

        foreach ($items as $item) {
            if (is_string($item)) {
                $label = trim($item);
                if ($label === '') {
                    continue;
                }
                $normalized[] = [
                    'label' => $label,
                    'tone' => 'neutral',
                    'icon' => null,
                ];
                $labels[] = $label;

                continue;
            }

            if (! is_array($item) || ! isset($item['label']) || ! is_string($item['label'])) {
                throw new InvalidArgumentException('Each badgeList item must be a string or an array with a string [label].');
            }

            $label = trim($item['label']);
            if ($label === '') {
                continue;
            }

            if (array_key_exists('tone', $item) && $item['tone'] !== null && ! is_string($item['tone'])) {
                throw new InvalidArgumentException('BadgeList item [tone] must be a string or null.');
            }
            if (array_key_exists('icon', $item) && $item['icon'] !== null && ! is_string($item['icon'])) {
                throw new InvalidArgumentException('BadgeList item [icon] must be a string or null.');
            }
            if (array_key_exists('tooltip', $item) && $item['tooltip'] !== null && ! is_string($item['tooltip'])) {
                throw new InvalidArgumentException('BadgeList item [tooltip] must be a string or null.');
            }

            $tone = isset($item['tone']) ? $item['tone'] : 'neutral';
            $icon = $item['icon'] ?? null;
            $tooltip = $item['tooltip'] ?? null;

            self::assertValidTone($tone);
            self::assertValidIcon($icon);

            $entry = [
                'label' => $label,
                'tone' => $tone,
                'icon' => $icon,
            ];

            if ($tooltip !== null) {
                $entry['tooltip'] = $tooltip;
            }

            $normalized[] = $entry;
            $labels[] = $label;
        }

        return [
            'items' => $normalized,
            'labels' => $labels,
        ];
    }

    private static function assertValidTone(string $tone): void
    {
        if (! in_array($tone, self::STATUS_TONES, true)) {
            throw new InvalidArgumentException("Unsupported grid status tone [{$tone}].");
        }
    }

    private static function assertValidIcon(?string $icon): void
    {
        if ($icon !== null && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $icon) !== 1) {
            throw new InvalidArgumentException("Invalid grid icon name [{$icon}].");
        }
    }
}
