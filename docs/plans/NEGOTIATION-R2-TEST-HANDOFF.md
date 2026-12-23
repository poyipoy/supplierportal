# Serah terima tes awal R2

[Pembagian agen](NEGOTIATION-WORKSPACE-AGENT-ASSIGNMENTS.md) menetapkan kepemilikan task. [Rencana implementasi](IMPLEMENTATION-PLAN-NEGOTIATION-CHAT-WORKSPACE-20261217.md) menetapkan kontrak skema, state, dan hash. Draf berikut memakai data sintetik.

## Claude · NEG-05

Sesi Claude lewat Antigravity menghasilkan asersi migrasi, lalu mencapai timeout sebelum menyelesaikan kelas PHP. Draf tersebut juga menjadwalkan `migrate:fresh` sebelum dan sesudah setiap tes. Untuk serah terima, gunakan asersi di bawah dan pisahkan pengujian DDL dari transaksi tes.

| Pengujian | Bukti yang diharapkan |
|---|---|
| CHECK status | Status di luar enam nilai tersimpan dan `DRAFT` ditolak |
| CHECK giliran dan persetujuan | `SUBMITTED` dengan `NONE` ditolak. `agreed_offer_version` wajib untuk `AGREED` dan ditolak untuk status lain |
| Unik | Satu thread per quotation dan satu nomor versi per thread |
| Siklus migrasi | `up → down → up` pada tabel kosong. Periksa kelima tabel dan ulangi satu asersi CHECK setelah `up` terakhir |
| Perlindungan rollback | `down()` melempar exception ketika versi atau audit sudah tersimpan, dalam dua skenario terpisah. Data dan skema tetap tersedia |

Target tes `tests/Feature/Negotiation/NegotiationMigrationTest.php` di testsuite `Serial`. Gunakan `ProcurementFixtures` untuk PR dan quotation. Cek database aktif sebelum DDL dan jalankan pada `adasi_portal_test`. Untuk pengecekan pelanggaran CHECK, pertahankan kode driver MySQL `3819` dan MariaDB `4025`. Cocokkan nama, kolom, FK, dan indeks dengan §5.2. Nomor migrasi calon NEG-05 adalah `2026_12_17_000004` setelah migrasi impor lokal `000003`. Periksa ulang urutannya sebelum membuat file.

## Codex · NEG-07

Draf `tests/Unit/Negotiation/NegotiationStatusTest.php` memeriksa seluruh 49 pasang status, termasuk 16 transisi yang sah. Paritas SQL, giliran, dan penguncian diuji sesudah model NEG-07 tersedia.

```php
<?php

namespace Tests\Unit\Negotiation;

use App\Enums\NegotiationStatus;
use PHPUnit\Framework\TestCase;

class NegotiationStatusTest extends TestCase
{
    public function test_transition_matrix_matches_the_negotiation_plan(): void
    {
        $expectedTargets = [
            'DRAFT' => ['SUBMITTED'],
            'SUBMITTED' => ['COUNTERED', 'PENDING_APPROVAL', 'AGREED', 'REJECTED', 'EXPIRED'],
            'COUNTERED' => ['COUNTERED', 'SUBMITTED', 'REJECTED', 'EXPIRED'],
            'PENDING_APPROVAL' => ['SUBMITTED', 'AGREED', 'EXPIRED'],
            'AGREED' => [],
            'REJECTED' => [],
            'EXPIRED' => ['COUNTERED', 'SUBMITTED', 'REJECTED'],
        ];

        $statuses = NegotiationStatus::cases();
        $this->assertEqualsCanonicalizing(array_keys($expectedTargets), array_column($statuses, 'value'));

        foreach ($statuses as $from) {
            $actualTargets = $from->allowedTransitions();
            $this->assertCount(count($expectedTargets[$from->value]), $actualTargets, $from->value);

            foreach ($statuses as $to) {
                $this->assertSame(
                    in_array($to->value, $expectedTargets[$from->value], true),
                    in_array($to, $actualTargets, true),
                    "{$from->value} -> {$to->value}",
                );
            }
        }
    }
}
```

## Gemini · NEG-09

Draf `tests/Unit/Negotiation/CanonicalJsonTest.php` dari Gemini memakai JSON keluaran eksak, perubahan urutan key, urutan list, tipe skalar, dan penolakan UTF-8 invalid. Nominal memakai skala 4 sesuai §5.6. Pengurutan baris menurut `pr_item_id` ditangani pemanggil sebelum enkode.

```php
<?php

namespace Tests\Unit\Negotiation;

use App\Support\Negotiation\CanonicalJson;
use JsonException;
use PHPUnit\Framework\TestCase;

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
}
```

## Status

Kedua kelas PHP di atas adalah draf untuk gerbang RED. Jalankan suite bergantian setelah dipindahkan ke direktori tes. Integrasi audit dan idempotensi mengikuti urutan NEG-08, NEG-09, lalu NEG-10.
