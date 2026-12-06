<?php

namespace App\Support\Grid;

use App\Support\BusinessTime;
use Carbon\CarbonImmutable;

/**
 * Pure, stateless validator and normalizer for typed column QBE filter criteria.
 *
 * Parses strict decimals (BCMath-safe strings without float conversion), pure calendar dates
 * (`Y-m-d`), business-timezone or explicit-offset ISO-8601 timestamps via BusinessTime,
 * enum allowlists, and strict booleans.
 */
final class GridCriterionNormalizer
{
    private const MAX_DECIMAL_SIGNIFICANT_DIGITS = 30;

    public static function normalize(GridColumn $column, GridFilterCriterion $criterion): ?GridFilterCriterion
    {
        $op = $criterion->op;

        if ($op === GridFilterCriterion::OP_EMPTY || $op === GridFilterCriterion::OP_NOT_EMPTY) {
            return new GridFilterCriterion(col: $column->key, op: $op);
        }

        return match ($column->type) {
            GridColumn::TYPE_TEXT => self::normalizeText($column, $criterion),
            GridColumn::TYPE_NUMBER => self::normalizeNumber($column, $criterion),
            GridColumn::TYPE_DATE => self::normalizeDate($column, $criterion),
            GridColumn::TYPE_DATETIME => self::normalizeDateTime($column, $criterion),
            GridColumn::TYPE_ENUM => self::normalizeEnum($column, $criterion),
            GridColumn::TYPE_BOOLEAN => self::normalizeBoolean($column, $criterion),
            default => null,
        };
    }

    public static function parseStrictDecimal(string $value): ?string
    {
        $trimmed = trim($value);
        if (preg_match('/\A[+-]?\d+(?:\.\d+)?\z/', $trimmed) !== 1) {
            return null;
        }

        $digitsOnly = ltrim(str_replace(['+', '-', '.'], '', $trimmed), '0');
        if (strlen($digitsOnly) > self::MAX_DECIMAL_SIGNIFICANT_DIGITS) {
            return null;
        }

        if (str_starts_with($trimmed, '+')) {
            $trimmed = substr($trimmed, 1);
        }

        return $trimmed;
    }

    public static function parseStrictDate(string $value): ?string
    {
        $trimmed = trim($value);
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $trimmed, $matches) !== 1) {
            return null;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];

        if ($year < 1000 || $year > 9999 || ! checkdate($month, $day, $year)) {
            return null;
        }

        return $trimmed;
    }

    /**
     * Parse either:
     * - a calendar date `Y-m-d` (interpreted as a business-timezone calendar day `[dayStartUtc, nextDayStartUtc)`),
     * - a naive business-timezone timestamp `Y-m-d H:i(:s)` / `Y-m-d\TH:i(:s)` converted to UTC via BusinessTime, or
     * - an explicit ISO-8601 instant with `Z` or `±HH:MM` offset (round-tripping `GridCells::datetime()['raw']`).
     *
     * @return array{is_day: bool, normalized: string, start_utc: string, next_start_utc: string|null}|null
     */
    public static function parseDateTimeInput(string $value): ?array
    {
        $date = self::parseStrictDate($value);
        if ($date !== null) {
            $dayStartBusiness = BusinessTime::parseDate($date);
            $startUtc = BusinessTime::toStorage($dayStartBusiness)->format('Y-m-d H:i:s');
            $nextStartUtc = BusinessTime::toStorage($dayStartBusiness->addDay())->format('Y-m-d H:i:s');

            return [
                'is_day' => true,
                'normalized' => $date,
                'start_utc' => $startUtc,
                'next_start_utc' => $nextStartUtc,
            ];
        }

        $trimmed = trim($value);
        if (preg_match(
            '/\A(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?(?:\.\d{1,6})?(Z|[+-](?:0\d|1[0-4]):[0-5]\d)?\z/i',
            $trimmed,
            $matches
        ) !== 1) {
            return null;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
        $hour = (int) $matches[4];
        $minute = (int) $matches[5];
        $second = isset($matches[6]) && $matches[6] !== '' ? (int) $matches[6] : 0;
        $tzToken = $matches[7] ?? '';

        if (
            $year < 1000
            || $year > 9999
            || ! checkdate($month, $day, $year)
            || $hour > 23
            || $minute > 59
            || $second > 59
        ) {
            return null;
        }

        if ($tzToken !== '') {
            if (strtoupper($tzToken) === 'Z') {
                $tz = 'UTC';
            } else {
                $offsetSign = $tzToken[0];
                $offsetHours = (int) substr($tzToken, 1, 2);
                $offsetMinutes = (int) substr($tzToken, 4, 2);
                if (
                    ($offsetSign === '+' && $offsetHours === 14 && $offsetMinutes > 0)
                    || ($offsetSign === '-' && ($offsetHours > 12 || ($offsetHours === 12 && $offsetMinutes > 0)))
                ) {
                    return null;
                }
                $tz = $tzToken;
            }

            $instant = CarbonImmutable::create($year, $month, $day, $hour, $minute, $second, $tz);
            $utcCarbon = BusinessTime::toStorage($instant);

            return [
                'is_day' => false,
                'normalized' => $utcCarbon->toIso8601ZuluString(),
                'start_utc' => $utcCarbon->format('Y-m-d H:i:s'),
                'next_start_utc' => null,
            ];
        }

        $businessInstant = CarbonImmutable::create($year, $month, $day, $hour, $minute, $second, BusinessTime::tz());
        $utc = BusinessTime::toStorage($businessInstant)->format('Y-m-d H:i:s');

        return [
            'is_day' => false,
            'normalized' => $businessInstant->format('Y-m-d H:i:s'),
            'start_utc' => $utc,
            'next_start_utc' => null,
        ];
    }

    public static function parseStrictBoolean(string $value): ?bool
    {
        return match (strtolower(trim($value))) {
            '1', 'true' => true,
            '0', 'false' => false,
            default => null,
        };
    }

    private static function normalizeText(GridColumn $column, GridFilterCriterion $criterion): ?GridFilterCriterion
    {
        if ($criterion->op === GridFilterCriterion::OP_IN) {
            return $criterion->values === [] ? null : new GridFilterCriterion(
                col: $column->key,
                op: $criterion->op,
                values: $criterion->values,
            );
        }

        if ($criterion->op === GridFilterCriterion::OP_BETWEEN) {
            $from = $criterion->val !== null && $criterion->val !== '' ? $criterion->val : null;
            $to = $criterion->valTo !== null && $criterion->valTo !== '' ? $criterion->valTo : null;

            if ($from === null && $to === null) {
                return null;
            }

            return new GridFilterCriterion(col: $column->key, op: $criterion->op, val: $from, valTo: $to);
        }

        if ($criterion->val === null || $criterion->val === '') {
            return null;
        }

        return new GridFilterCriterion(col: $column->key, op: $criterion->op, val: $criterion->val);
    }

    private static function normalizeNumber(GridColumn $column, GridFilterCriterion $criterion): ?GridFilterCriterion
    {
        if ($criterion->op === GridFilterCriterion::OP_IN) {
            $valid = [];
            foreach ($criterion->values as $raw) {
                $parsed = self::parseStrictDecimal($raw);
                if ($parsed !== null) {
                    $valid[] = $parsed;
                }
            }
            $valid = array_values(array_unique($valid));

            return $valid === [] ? null : new GridFilterCriterion(col: $column->key, op: $criterion->op, values: $valid);
        }

        if ($criterion->op === GridFilterCriterion::OP_BETWEEN) {
            $from = $criterion->val !== null ? self::parseStrictDecimal($criterion->val) : null;
            $to = $criterion->valTo !== null ? self::parseStrictDecimal($criterion->valTo) : null;

            if ($criterion->val !== null && $from === null) {
                return null;
            }
            if ($criterion->valTo !== null && $to === null) {
                return null;
            }
            if ($from === null && $to === null) {
                return null;
            }

            return new GridFilterCriterion(col: $column->key, op: $criterion->op, val: $from, valTo: $to);
        }

        if ($criterion->val === null) {
            return null;
        }

        $parsed = self::parseStrictDecimal($criterion->val);

        return $parsed === null ? null : new GridFilterCriterion(col: $column->key, op: $criterion->op, val: $parsed);
    }

    private static function normalizeDate(GridColumn $column, GridFilterCriterion $criterion): ?GridFilterCriterion
    {
        if ($criterion->op === GridFilterCriterion::OP_IN) {
            $valid = [];
            foreach ($criterion->values as $raw) {
                $parsed = self::parseStrictDate($raw);
                if ($parsed !== null) {
                    $valid[] = $parsed;
                }
            }
            $valid = array_values(array_unique($valid));

            return $valid === [] ? null : new GridFilterCriterion(col: $column->key, op: $criterion->op, values: $valid);
        }

        if ($criterion->op === GridFilterCriterion::OP_BETWEEN) {
            $from = $criterion->val !== null ? self::parseStrictDate($criterion->val) : null;
            $to = $criterion->valTo !== null ? self::parseStrictDate($criterion->valTo) : null;

            if ($criterion->val !== null && $from === null) {
                return null;
            }
            if ($criterion->valTo !== null && $to === null) {
                return null;
            }
            if ($from === null && $to === null) {
                return null;
            }

            return new GridFilterCriterion(col: $column->key, op: $criterion->op, val: $from, valTo: $to);
        }

        if ($criterion->val === null) {
            return null;
        }

        $parsed = self::parseStrictDate($criterion->val);

        return $parsed === null ? null : new GridFilterCriterion(col: $column->key, op: $criterion->op, val: $parsed);
    }

    private static function normalizeDateTime(GridColumn $column, GridFilterCriterion $criterion): ?GridFilterCriterion
    {
        if ($criterion->op === GridFilterCriterion::OP_IN) {
            $valid = [];
            foreach ($criterion->values as $raw) {
                $parsed = self::parseDateTimeInput($raw);
                if ($parsed !== null) {
                    $valid[] = $parsed['normalized'];
                }
            }
            $valid = array_values(array_unique($valid));

            return $valid === [] ? null : new GridFilterCriterion(col: $column->key, op: $criterion->op, values: $valid);
        }

        if ($criterion->op === GridFilterCriterion::OP_BETWEEN) {
            $from = $criterion->val !== null ? self::parseDateTimeInput($criterion->val) : null;
            $to = $criterion->valTo !== null ? self::parseDateTimeInput($criterion->valTo) : null;

            if ($criterion->val !== null && $from === null) {
                return null;
            }
            if ($criterion->valTo !== null && $to === null) {
                return null;
            }
            if ($from === null && $to === null) {
                return null;
            }

            return new GridFilterCriterion(
                col: $column->key,
                op: $criterion->op,
                val: $from['normalized'] ?? null,
                valTo: $to['normalized'] ?? null,
            );
        }

        if ($criterion->val === null) {
            return null;
        }

        $parsed = self::parseDateTimeInput($criterion->val);

        return $parsed === null
            ? null
            : new GridFilterCriterion(col: $column->key, op: $criterion->op, val: $parsed['normalized']);
    }

    private static function normalizeEnum(GridColumn $column, GridFilterCriterion $criterion): ?GridFilterCriterion
    {
        $enforceAllowlist = $column->allowedValues !== [];

        if ($criterion->op === GridFilterCriterion::OP_IN) {
            $allowed = [];
            foreach ($criterion->values as $value) {
                if (! $enforceAllowlist || $column->allowsValue($value)) {
                    $allowed[] = $value;
                }
            }
            $allowed = array_values(array_unique($allowed));

            return $allowed === [] ? null : new GridFilterCriterion(col: $column->key, op: $criterion->op, values: $allowed);
        }

        if ($criterion->op === GridFilterCriterion::OP_BETWEEN) {
            $from = $criterion->val !== null && $criterion->val !== '' ? $criterion->val : null;
            $to = $criterion->valTo !== null && $criterion->valTo !== '' ? $criterion->valTo : null;

            if ($from !== null && $enforceAllowlist && ! $column->allowsValue($from)) {
                return null;
            }
            if ($to !== null && $enforceAllowlist && ! $column->allowsValue($to)) {
                return null;
            }
            if ($from === null && $to === null) {
                return null;
            }

            return new GridFilterCriterion(col: $column->key, op: $criterion->op, val: $from, valTo: $to);
        }

        if ($criterion->val === null || $criterion->val === '') {
            return null;
        }

        $isPatternOp = in_array($criterion->op, [
            GridFilterCriterion::OP_CONTAINS,
            GridFilterCriterion::OP_NOT_CONTAINS,
            GridFilterCriterion::OP_STARTS,
            GridFilterCriterion::OP_ENDS,
        ], true);

        if ($enforceAllowlist && ! ($isPatternOp && $column->filterUsing !== null) && ! $column->allowsValue($criterion->val)) {
            return null;
        }

        return new GridFilterCriterion(col: $column->key, op: $criterion->op, val: $criterion->val);
    }

    private static function normalizeBoolean(GridColumn $column, GridFilterCriterion $criterion): ?GridFilterCriterion
    {
        if ($criterion->op === GridFilterCriterion::OP_IN) {
            $valid = [];
            foreach ($criterion->values as $raw) {
                $parsed = self::parseStrictBoolean($raw);
                if ($parsed !== null) {
                    $valid[] = $parsed ? 'true' : 'false';
                }
            }
            $valid = array_values(array_unique($valid));

            return $valid === [] ? null : new GridFilterCriterion(col: $column->key, op: $criterion->op, values: $valid);
        }

        if ($criterion->val === null) {
            return null;
        }

        $parsed = self::parseStrictBoolean($criterion->val);

        return $parsed === null
            ? null
            : new GridFilterCriterion(col: $column->key, op: $criterion->op, val: $parsed ? 'true' : 'false');
    }
}
