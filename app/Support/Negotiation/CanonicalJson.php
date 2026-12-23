<?php

namespace App\Support\Negotiation;

use InvalidArgumentException;
use JsonException;
use stdClass;

/**
 * Deterministic JSON encoder for negotiation content hashes, HMAC audit chains,
 * and idempotency request fingerprints.
 *
 * Callers must normalize decimals to fixed-scale strings, dates to Y-m-d,
 * UTC timestamps to Y-m-d\TH:i:s\Z, and pr_item_id-sorted lists beforehand.
 */
final class CanonicalJson
{
    /**
     * @throws JsonException
     */
    public static function encode(mixed $value): string
    {
        return json_encode(
            self::normalize($value),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map(self::normalize(...), $value);
            }

            return self::sortKeys($value);
        }

        if ($value instanceof stdClass) {
            return (object) self::sortKeys(get_object_vars($value));
        }

        throw new InvalidArgumentException(sprintf(
            'CanonicalJson cannot encode unnormalized value of type [%s].',
            get_debug_type($value),
        ));
    }

    /**
     * @param  array<int|string, mixed>  $map
     * @return array<int|string, mixed>
     */
    private static function sortKeys(array $map): array
    {
        $sorted = [];

        foreach ($map as $key => $item) {
            $sorted[(string) $key] = self::normalize($item);
        }

        ksort($sorted, SORT_STRING);

        return $sorted;
    }
}
