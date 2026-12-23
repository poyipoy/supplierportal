<?php

namespace App\Support\Negotiation;

use App\Models\ExchangeRate;
use App\Models\PrItem;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Support\Money;

final readonly class OfferVersionSnapshot
{
    private const SCALE = 4;

    private function __construct(public array $attributes, public array $lines) {}

    public static function fromQuotation(Quotation $quotation): self
    {
        $quotation->loadMissing(['items.prItem', 'exchange_rate']);
        $lines = $quotation->items
            ->sortBy('pr_item_id')
            ->map(self::line(...))
            ->values()
            ->all();
        $attributes = [
            'currency' => $quotation->currency,
            'exchange_rate_id' => $quotation->exchange_rate_id === null ? null : (int) $quotation->exchange_rate_id,
            'payment_terms' => $quotation->payment_terms,
            'estimated_delivery' => $quotation->estimated_delivery?->toDateString(),
            'validity_period' => $quotation->validity_period?->toDateString(),
        ];

        $contentHash = CanonicalOfferPayload::hashArray([...$attributes, 'lines' => $lines]);
        $rate = $quotation->currency === ExchangeRate::CURRENCY_IDR
            ? '1.0000'
            : $quotation->exchange_rate?->rate_to_idr;
        $rate = $rate !== null && Money::compare($rate, '0', self::SCALE) > 0
            ? Money::normalize($rate, self::SCALE)
            : null;
        $total = Money::sum(array_column($lines, 'amount'), self::SCALE);

        return new self([
            ...$attributes,
            'rate_to_idr' => $rate,
            'total_amount' => $total,
            'total_amount_idr' => $rate === null ? null : Money::multiply($total, $rate, self::SCALE),
            'content_hash' => $contentHash,
        ], $lines);
    }

    private static function line(QuotationItem $item): array
    {
        $available = $item->isAvailable();
        $price = $available ? $item->price_per_kg : null;
        $weight = $available ? $item->offered_weight_per_unit : null;
        $prItem = $item->prItem;
        $dimensions = [];

        foreach (PrItem::relevantDimensionFields($prItem?->shape) as $field) {
            $dimensions[$field] = self::decimal($available ? $item->{'available_'.$field} : null);
            if ($field === 'length') {
                $dimensions['length_min'] = self::decimal($available ? $item->available_length_min : null);
                $dimensions['length_max'] = self::decimal($available ? $item->available_length_max : null);
            }
        }

        $amount = match (true) {
            ! $available => Money::zero(self::SCALE),
            Money::compare($item->amount, '0', self::SCALE) > 0 => Money::normalize($item->amount, self::SCALE),
            default => Money::normalize($item->resolved_amount, self::SCALE),
        };
        $totalWeight = $weight !== null && $item->available_qty !== null
            ? Money::multiply($item->available_qty, $weight, self::SCALE)
            : self::decimal($item->offered_total_weight);

        return [
            'pr_item_id' => (int) $item->pr_item_id,
            'material_name' => $prItem?->material_name,
            'shape' => $prItem?->shape,
            'requested_qty' => $item->requested_quantity,
            'is_available' => $available,
            'qty' => $item->offered_quantity,
            'price_per_kg' => self::decimal($price),
            'weight_per_unit' => self::decimal($weight),
            'total_weight_kg' => $totalWeight,
            'amount' => $amount,
            'dimensions' => $dimensions,
            'notes' => $item->notes,
        ];
    }

    private static function decimal(string|float|null $value): ?string
    {
        return $value === null ? null : Money::normalize($value, self::SCALE);
    }
}
