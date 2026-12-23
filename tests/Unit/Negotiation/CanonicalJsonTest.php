<?php

namespace Tests\Unit\Negotiation;

use App\Support\Negotiation\CanonicalJson;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\TestCase;
use stdClass;

class CanonicalJsonTest extends TestCase
{
    public function test_sorts_nested_keys_and_produces_the_same_hash_for_equivalent_content(): void
    {
        $original = [
            'timestamp' => '2026-12-17T09:00:00Z',
            'meta' => ['round' => 2, 'currency' => 'USD'],
            'amount' => '1250.5000',
        ];
        $reordered = [
            'amount' => '1250.5000',
            'meta' => ['currency' => 'USD', 'round' => 2],
            'timestamp' => '2026-12-17T09:00:00Z',
        ];
        $expected = '{"amount":"1250.5000","meta":{"currency":"USD","round":2},"timestamp":"2026-12-17T09:00:00Z"}';

        $this->assertSame($expected, CanonicalJson::encode($original));
        $this->assertSame(hash('sha256', $expected), hash('sha256', CanonicalJson::encode($reordered)));
    }

    public function test_sorts_keys_inside_list_entries_and_preserves_list_order(): void
    {
        $lines = [
            ['pr_item_id' => 20, 'price_per_kg' => '100.0000'],
            ['price_per_kg' => '50.0000', 'pr_item_id' => 10],
        ];

        $this->assertSame(
            '{"lines":[{"pr_item_id":20,"price_per_kg":"100.0000"},{"pr_item_id":10,"price_per_kg":"50.0000"}]}',
            CanonicalJson::encode(['lines' => $lines]),
        );
    }

    public function test_preserves_scalar_types_and_unescaped_unicode_and_slashes(): void
    {
        $payload = ['flag' => true, 'number' => 1, 'string' => '1', 'empty' => null, 'note' => 'Baja/SKD11 α'];

        $this->assertSame(
            '{"empty":null,"flag":true,"note":"Baja/SKD11 α","number":1,"string":"1"}',
            CanonicalJson::encode($payload),
        );
    }

    public function test_invalid_utf8_is_rejected(): void
    {
        $this->expectException(JsonException::class);

        CanonicalJson::encode(['note' => "\xB1"]);
    }

    public function test_preserves_fixed_scale_decimal_strings_without_trimming_or_casting(): void
    {
        $fourScale = CanonicalJson::encode(['price_per_kg' => '1.8500', 'amount' => '0.0000']);
        $twoScale = CanonicalJson::encode(['price_per_kg' => '1.85', 'amount' => '0.00']);

        $this->assertSame('{"amount":"0.0000","price_per_kg":"1.8500"}', $fourScale);
        $this->assertNotSame($fourScale, $twoScale);
        $this->assertNotSame(hash('sha256', $fourScale), hash('sha256', $twoScale));
    }

    public function test_sorts_deeply_nested_objects_and_distinguishes_empty_list_from_empty_object(): void
    {
        $payload = [
            'z_list' => [
                ['b' => ['d' => 4, 'c' => 3], 'a' => []],
                new stdClass,
            ],
            'a_obj' => (object) ['y' => 2, 'x' => 1],
        ];

        $this->assertSame(
            '{"a_obj":{"x":1,"y":2},"z_list":[{"a":[],"b":{"c":3,"d":4}},{}]}',
            CanonicalJson::encode($payload),
        );
    }

    public function test_sorts_mixed_numeric_and_string_keys_deterministically(): void
    {
        $payload = [
            'a' => 'alpha',
            '2' => 'two',
            '10' => 'ten',
            '10a' => 'ten-a',
        ];

        $this->assertSame(
            '{"10":"ten","10a":"ten-a","2":"two","a":"alpha"}',
            CanonicalJson::encode($payload),
        );
    }

    public function test_keeps_unicode_and_slashes_unescaped_across_nested_urls_and_quotes(): void
    {
        $payload = [
            'url' => 'https://portal.example.com/purchasing/quotations/abc/def',
            'text' => 'Harga "khusus" Rp/kg — baja α/β',
        ];

        $this->assertSame(
            '{"text":"Harga \"khusus\" Rp/kg — baja α/β","url":"https://portal.example.com/purchasing/quotations/abc/def"}',
            CanonicalJson::encode($payload),
        );
    }

    public function test_invalid_utf8_in_object_key_is_rejected(): void
    {
        $this->expectException(JsonException::class);

        CanonicalJson::encode(["bad\xB1key" => 'value']);
    }

    public function test_rejects_unnormalized_object_instances(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CanonicalJson::encode(['occurred_at' => new DateTimeImmutable('2026-12-17T09:00:00Z')]);
    }

    public function test_commercial_and_audit_payloads_produce_order_independent_hashes(): void
    {
        $commercialA = [
            'validity_period' => '2027-01-10',
            'currency' => 'USD',
            'exchange_rate_id' => 42,
            'payment_terms' => 'TT 45 days',
            'estimated_delivery' => '2027-01-20',
            'lines' => [
                [
                    'dimensions' => ['thickness' => '12.5000', 'width' => '100.0000'],
                    'pr_item_id' => 101,
                    'is_available' => true,
                    'qty' => 20,
                    'price_per_kg' => '1.8500',
                    'weight_per_unit' => '5.0000',
                    'amount' => '185.0000',
                ],
            ],
        ];
        $commercialB = [
            'currency' => 'USD',
            'estimated_delivery' => '2027-01-20',
            'exchange_rate_id' => 42,
            'lines' => [
                [
                    'amount' => '185.0000',
                    'dimensions' => ['width' => '100.0000', 'thickness' => '12.5000'],
                    'is_available' => true,
                    'pr_item_id' => 101,
                    'price_per_kg' => '1.8500',
                    'qty' => 20,
                    'weight_per_unit' => '5.0000',
                ],
            ],
            'payment_terms' => 'TT 45 days',
            'validity_period' => '2027-01-10',
        ];

        $this->assertSame(
            hash('sha256', CanonicalJson::encode($commercialA)),
            hash('sha256', CanonicalJson::encode($commercialB)),
        );
    }
}
