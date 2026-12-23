<?php

namespace Tests\Unit\Negotiation;

use App\Models\NegotiationOfferVersion;
use App\Models\NegotiationOfferVersionLine;
use App\Support\Negotiation\OfferVersionComparator;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\TestCase;

class OfferVersionComparatorTest extends TestCase
{
    public function test_comparison_retains_removed_added_and_unchanged_rows_and_exact_decimals(): void
    {
        $from = $this->version(1, [1 => '1.0000', 2 => '5.0000', 3 => '0.0000', 4 => '2.0000']);
        $to = $this->version(2, [1 => '1.5000', 3 => '3.0000', 4 => '2.0000', 5 => '8.0000']);
        $result = (new OfferVersionComparator)->compare($from, $to);
        $this->assertSame(['updated', 'removed', 'updated', 'same', 'added'], array_column($result['lines'], 'change'));
        $this->assertSame('0.5000', $result['lines'][0]['fields']['price_per_kg']['delta']);
        $this->assertSame('50.0000', $result['lines'][0]['fields']['price_per_kg']['delta_percent']);
        $this->assertNull($result['lines'][2]['fields']['price_per_kg']['delta_percent']);
        $this->assertNull($result['lines'][1]['fields']['price_per_kg']['to']);
    }

    private function version(int $number, array $prices): NegotiationOfferVersion
    {
        $version = new NegotiationOfferVersion(['offer_version' => $number, 'currency' => 'USD']);
        $lines = [];
        foreach ($prices as $id => $price) {
            $lines[] = new NegotiationOfferVersionLine(['pr_item_id' => $id, 'material_name' => 'Material', 'price_per_kg' => $price]);
        }

        return $version->setRelation('lines', new Collection($lines));
    }
}
