<?php

namespace App\Support\Grid;

/**
 * Allow-listed shape of the per-grid print dialog defaults (Infor LN "Save Defaults").
 * Stored inside user_preferences.dashboard_preferences under STORAGE_KEY.
 */
final class PrintDefaults
{
    public const STORAGE_KEY = '_print_defaults';

    public const KEY_PATTERN = '/^[A-Za-z0-9._-]{1,80}$/';

    public const MAX_KEYS = 100;

    public const DEVICES = ['preview', 'download'];

    public const PRINT_AS = ['document', 'list'];

    public const PAPERS = ['a4', 'letter'];

    public const ORIENTATIONS = ['portrait', 'landscape'];

    public const DIRECTIONS = ['asc', 'desc'];

    public const COLUMN_SETS = ['visible', 'all'];

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'device' => ['required', 'string', 'in:'.implode(',', self::DEVICES)],
            'print_as' => ['required', 'string', 'in:'.implode(',', self::PRINT_AS)],
            'paper' => ['required', 'string', 'in:'.implode(',', self::PAPERS)],
            'orientation' => ['required', 'string', 'in:'.implode(',', self::ORIENTATIONS)],
            'sort_by' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.-]*$/'],
            'sort_direction' => ['required', 'string', 'in:'.implode(',', self::DIRECTIONS)],
            'columns' => ['required', 'string', 'in:'.implode(',', self::COLUMN_SETS)],
            'header_text' => ['required', 'boolean'],
            'lines' => ['required', 'boolean'],
        ];
    }

    /**
     * Normalizes stored or submitted values; unknown keys are dropped, invalid values fall back.
     *
     * @return array<string, string|bool>
     */
    public static function sanitize(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $pick = static fn (string $key, array $allowed) => in_array($raw[$key] ?? null, $allowed, true) ? $raw[$key] : $allowed[0];
        $sortBy = is_string($raw['sort_by'] ?? null) && preg_match('/^[A-Za-z0-9_.-]{0,64}$/', $raw['sort_by']) === 1
            ? $raw['sort_by']
            : '';

        return [
            'device' => $pick('device', self::DEVICES),
            'print_as' => $pick('print_as', self::PRINT_AS),
            'paper' => $pick('paper', self::PAPERS),
            'orientation' => $pick('orientation', self::ORIENTATIONS),
            'sort_by' => $sortBy,
            'sort_direction' => $pick('sort_direction', self::DIRECTIONS),
            'columns' => $pick('columns', self::COLUMN_SETS),
            'header_text' => filter_var($raw['header_text'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'lines' => filter_var($raw['lines'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * @return array<string, array<string, string|bool>>
     */
    public static function sanitizeAll(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $key => $value) {
            if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1 || ! is_array($value)) {
                continue;
            }
            $result[$key] = self::sanitize($value);
            if (count($result) >= self::MAX_KEYS) {
                break;
            }
        }

        return $result;
    }
}
