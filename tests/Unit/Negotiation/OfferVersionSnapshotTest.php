<?php

namespace Tests\Unit\Negotiation;

use App\Models\ExchangeRate;
use App\Models\PrItem;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Support\Negotiation\OfferVersionSnapshot;
use Illuminate\Database\Eloquent\Collection;
use Tests\TestCase;

class OfferVersionSnapshotTest extends TestCase
{
    public function test_snapshot_preserves_original_exchange_rate_and_decimal_values(): void
    {
        $quotation = $this->quotation('USD', ['rate_to_idr' => '16000.1200']);
        $quotation->setRelation('items', new Collection([
            $this->item(20, ['amount' => '0.3001']),
            $this->item(3, ['amount' => '0.1003']),
        ]));

        $snapshot = OfferVersionSnapshot::fromQuotation($quotation);

        $this->assertSame('0.4004', $snapshot->attributes['total_amount']);
        $this->assertSame('6406.4480', $snapshot->attributes['total_amount_idr']);
        $this->assertSame('16000.1200', $snapshot->attributes['rate_to_idr']);
        $this->assertSame([3, 20], array_column($snapshot->lines, 'pr_item_id'));
        $this->assertSame('1.1250', $snapshot->lines[0]['price_per_kg']);
        $this->assertSame('2.1000', $snapshot->lines[0]['dimensions']['thickness']);
        $this->assertSame('3.0000', $snapshot->lines[0]['total_weight_kg']);
    }

    public function test_hash_is_independent_of_storage_ids_and_notes_and_sensitive_to_commercial_values(): void
    {
        $quotation = $this->quotation('IDR');
        $item = $this->item(3, ['amount' => '3.3750']);
        $quotation->setRelation('items', new Collection([$item]));
        $first = OfferVersionSnapshot::fromQuotation($quotation);

        $item->forceFill(['id' => 101, 'notes' => 'New note']);
        $identical = OfferVersionSnapshot::fromQuotation($quotation);
        $this->assertSame($first->attributes['content_hash'], $identical->attributes['content_hash']);

        $item->price_per_kg = '1.1260';
        $changed = OfferVersionSnapshot::fromQuotation($quotation);
        $this->assertNotSame($first->attributes['content_hash'], $changed->attributes['content_hash']);
        $this->assertSame('3.3750', $first->attributes['total_amount_idr']);
        $this->assertSame('1.0000', $first->attributes['rate_to_idr']);
    }

    public function test_legacy_amount_and_missing_foreign_rate_preserve_document_semantics(): void
    {
        $quotation = $this->quotation('USD');
        $quotation->setRelation('items', new Collection([
            $this->item(3, ['amount' => '0.0000', 'available_qty' => null, 'offered_weight_per_unit' => null]),
            $this->item(20, ['is_available' => false, 'amount' => '100.0000']),
        ]));

        $snapshot = OfferVersionSnapshot::fromQuotation($quotation);

        $this->assertSame('22.5000', $snapshot->attributes['total_amount']);
        $this->assertNull($snapshot->attributes['total_amount_idr']);
        $this->assertNull($snapshot->attributes['rate_to_idr']);
        $this->assertNull($snapshot->lines[0]['qty']);
        $this->assertSame('0.0000', $snapshot->lines[1]['amount']);
        $this->assertNull($snapshot->lines[1]['price_per_kg']);
    }

    private function quotation(string $currency, ?array $rate = null): Quotation
    {
        $quotation = new Quotation([
            'currency' => $currency,
            'exchange_rate_id' => $rate !== null ? 4 : null,
            'payment_terms' => 'TT',
            'estimated_delivery' => '2027-01-10',
            'validity_period' => '2027-01-08',
        ]);

        return $quotation->setRelation('exchange_rate', $rate === null ? null : new ExchangeRate($rate));
    }

    private function item(int $id, array $overrides = []): QuotationItem
    {
        $item = new QuotationItem([
            'pr_item_id' => $id,
            'is_available' => true,
            'price_per_kg' => '1.1250',
            'available_qty' => 2,
            'offered_weight_per_unit' => '1.5000',
            'available_thickness' => '2.1000',
            ...$overrides,
        ]);

        return $item->setRelation('prItem', new PrItem([
            'material_name' => 'Fixture steel',
            'shape' => PrItem::SHAPE_FLAT,
            'quantity' => 10,
            'weight_needed' => 2,
        ]));
    }
}
