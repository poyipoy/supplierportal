<?php

namespace App\Support\Grid;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Optimistic concurrency token generator and constant-time verifier for
 * AG Grid quick inline editing.
 *
 * Hashes both the model's microsecond `updated_at` timestamp and a canonical
 * snapshot of its current editable values so concurrent updates within the
 * same second cannot cause silent lost updates.
 */
final class GridInlineVersion
{
    /**
     * @param  array<string, mixed>  $editableSnapshot
     */
    public static function token(Model $model, array $editableSnapshot): string
    {
        $updatedAt = $model->getAttribute('updated_at');
        $stamp = '';

        if ($updatedAt instanceof CarbonInterface) {
            $stamp = $updatedAt->utc()->format('Y-m-d H:i:s.u');
        } elseif ($updatedAt instanceof DateTimeInterface) {
            $stamp = $updatedAt->format('Y-m-d H:i:s.u');
        } elseif (is_scalar($updatedAt)) {
            $stamp = (string) $updatedAt;
        }

        ksort($editableSnapshot);
        $canonical = json_encode([$stamp, $editableSnapshot], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return substr(hash('sha256', (string) $canonical), 0, 24);
    }

    /**
     * @param  array<string, mixed>  $editableSnapshot
     */
    public static function matches(string $expected, Model $model, array $editableSnapshot): bool
    {
        $trimmed = trim($expected);
        if ($trimmed === '') {
            return false;
        }

        return hash_equals(self::token($model, $editableSnapshot), $trimmed);
    }
}

