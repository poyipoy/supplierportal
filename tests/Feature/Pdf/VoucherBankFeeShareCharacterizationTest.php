<?php

namespace Tests\Feature\Pdf;

use App\Models\LocalInvoiceVoucher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SettlesLocalInvoices;
use Tests\TestCase;

/** Locks what the Payment Voucher prints when one transfer fee is split over several invoices. */
class VoucherBankFeeShareCharacterizationTest extends TestCase
{
    use RefreshDatabase;
    use SettlesLocalInvoices;

    public function test_one_fee_over_three_vouchers_prints_shares_that_add_up_to_the_cent(): void
    {
        $finance = User::factory()->create(['role' => 'finance']);
        $supplier = $this->localSupplier('PT Voucher Fee');
        $vouchers = $this->vouchersFor([
            $this->readyInvoice($supplier, $finance, '1000000.00', 'INV-FEE-1'),
            $this->readyInvoice($supplier, $finance, '1000000.00', 'INV-FEE-2'),
            $this->readyInvoice($supplier, $finance, '1000000.00', 'INV-FEE-3'),
        ], $finance);

        // 2.500,00 / 3: the leftover cent goes to the lowest payment item id.
        $expected = [
            'INV-FEE-1' => ['fee' => '833,34', 'total' => '999.166,66'],
            'INV-FEE-2' => ['fee' => '833,33', 'total' => '999.166,67'],
            'INV-FEE-3' => ['fee' => '833,33', 'total' => '999.166,67'],
        ];
        $byItem = collect($vouchers)->sortBy('payment_item_id')->values();
        $lowestInvoice = $byItem->first()->invoice_number_snapshot;
        if ($lowestInvoice !== 'INV-FEE-1') {
            [$expected['INV-FEE-1'], $expected[$lowestInvoice]] = [$expected[$lowestInvoice], $expected['INV-FEE-1']];
        }

        foreach ($vouchers as $voucher) {
            $html = $this->voucherHtml($voucher);
            $want = $expected[$voucher->invoice_number_snapshot];

            $this->assertMatchesRegularExpression('/Bank Fee<\/td><td class="right">\('.preg_quote($want['fee'], '/').'\)/', $html);
            $this->assertStringContainsString('Rp '.$want['total'], $html);
            // The printed words follow the net total, not the stored snapshot.
            $this->assertStringNotContainsString($voucher->terbilang_snapshot, $html);
            $this->assertStringContainsString('Rupiah', $html);
        }
    }

    public function test_a_zero_fee_prints_the_row_and_keeps_the_stored_words(): void
    {
        $finance = User::factory()->create(['role' => 'finance']);
        $supplier = $this->localSupplier('PT Voucher BCA', 'BCA');
        [$voucher] = $this->vouchersFor([$this->readyInvoice($supplier, $finance, '1000000.00', 'INV-BCA-1')], $finance);

        $html = $this->voucherHtml($voucher);

        $this->assertMatchesRegularExpression('/Bank Fee<\/td><td class="right">\(0,00\)/', $html);
        $this->assertStringContainsString('Rp 1.000.000,00', $html);
        $this->assertStringContainsString('Satu Juta Rupiah', $html);
    }

    private function voucherHtml(LocalInvoiceVoucher $voucher): string
    {
        $voucher = LocalInvoiceVoucher::with(['batch', 'group.activeItems.payable'])->findOrFail($voucher->id);

        return view('finance.vouchers.print', compact('voucher'))->render();
    }
}
