<?php

namespace App\Support\Negotiation;

use App\Models\NegotiationOfferVersion;
use App\Models\NegotiationOfferVersionLine;
use App\Support\Money;
use Carbon\CarbonInterface;

/**
 * Builds the canonical commercial representation and SHA-256 content_hash
 * shared by offer version recording, acceptance verification, and audit checks.
 */
final class CanonicalOfferPayload
{
    public static function forVersion(NegotiationOfferVersion $version): string
    {
        $lines = $version->relationLoaded('lines')
            ? $version->lines
            : $version->lines()->get();

        $normalizedLines = $lines
            ->sortBy(static fn (NegotiationOfferVersionLine $line): int => (int) $line->pr_item_id)
            ->values()
            ->map(static fn (NegotiationOfferVersionLine $line): array => [
                'pr_item_id' => (int) $line->pr_item_id,
                'is_available' => (bool) $line->is_available,
                'qty' => $line->qty !== null ? (int) $line->qty : null,
                'price_per_kg' => $line->price_per_kg !== null ? Money::normalize($line->price_per_kg, 4) : null,
                'weight_per_unit' => $line->weight_per_unit !== null ? Money::normalize($line->weight_per_unit, 4) : null,
                'amount' => Money::normalize($line->amount ?? '0', 4),
                'dimensions' => self::normalizeDimensions($line->dimensions),
            ])
            ->all();

        return self::hashArray([
            'currency' => strtoupper((string) $version->currency),
            'exchange_rate_id' => $version->exchange_rate_id !== null ? (int) $version->exchange_rate_id : null,
            'payment_terms' => $version->payment_terms !== null ? (string) $version->payment_terms : null,
            'estimated_delivery' => self::formatDate($version->estimated_delivery),
            'validity_period' => self::formatDate($version->validity_period),
            'lines' => $normalizedLines,
        ]);
    }

    /**
     * @param  array{
     *     currency: string,
     *     exchange_rate_id: int|string|null,
     *     payment_terms: ?string,
     *     estimated_delivery: CarbonInterface|string|null,
     *     validity_period: CarbonInterface|string|null,
     *     lines: list<array{
     *         pr_item_id: int|string,
     *         is_available: bool,
     *         qty: int|string|null,
     *         price_per_kg: string|int|float|null,
     *         weight_per_unit: string|int|float|null,
     *         amount: string|int|float|null,
     *         dimensions?: array<string, mixed>|null
     *     }>
     * }  $commercial
     */
    public static function hashArray(array $commercial): string
    {
        $lines = collect($commercial['lines'])
            ->sortBy(static fn (array $line): int => (int) $line['pr_item_id'])
            ->values()
            ->map(static fn (array $line): array => [
                'pr_item_id' => (int) $line['pr_item_id'],
                'is_available' => (bool) $line['is_available'],
                'qty' => $line['qty'] !== null ? (int) $line['qty'] : null,
                'price_per_kg' => $line['price_per_kg'] !== null ? Money::normalize($line['price_per_kg'], 4) : null,
                'weight_per_unit' => $line['weight_per_unit'] !== null ? Money::normalize($line['weight_per_unit'], 4) : null,
                'amount' => Money::normalize($line['amount'] ?? '0', 4),
                'dimensions' => self::normalizeDimensions($line['dimensions'] ?? []),
            ])
            ->all();

        $normalized = [
            'currency' => strtoupper((string) $commercial['currency']),
            'exchange_rate_id' => $commercial['exchange_rate_id'] !== null ? (int) $commercial['exchange_rate_id'] : null,
            'payment_terms' => $commercial['payment_terms'] !== null ? (string) $commercial['payment_terms'] : null,
            'estimated_delivery' => self::formatDate($commercial['estimated_delivery']),
            'validity_period' => self::formatDate($commercial['validity_period']),
            'lines' => $lines,
        ];

        return hash('sha256', CanonicalJson::encode($normalized));
    }

    /**
     * @param  array<string, mixed>|null  $dimensions
     * @return array<string, mixed>
     */
    private static function normalizeDimensions(?array $dimensions): array
    {
        if ($dimensions === null || $dimensions === []) {
            return [];
        }

        return $dimensions;
    }

    private static function formatDate(CarbonInterface|string|null $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        if ($date instanceof CarbonInterface) {
            return $date->format('Y-m-d');
        }

        return (string) $date;
    }
}

