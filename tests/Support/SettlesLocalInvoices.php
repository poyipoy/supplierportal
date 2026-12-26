<?php

namespace Tests\Support;

use App\Models\LocalGoodsReceipt;
use App\Models\LocalInvoice;
use App\Models\LocalInvoiceGoodsReceipt;
use App\Models\LocalInvoiceVerification;
use App\Models\LocalInvoiceVoucher;
use App\Models\LocalPurchaseOrder;
use App\Models\PaymentBatch;
use App\Models\Supplier;
use App\Models\SupplierBankAccount;
use App\Models\SupplierScope;
use App\Models\User;
use App\Services\Payment\LocalInvoiceVoucherService;
use App\Services\Payment\PaymentBatchService;

/** Ready-to-pay local invoices taken through the real DRP and voucher services. */
trait SettlesLocalInvoices
{
    private function localSupplier(string $company, string $bank = 'Mandiri', string $account = '9876543210123'): User
    {
        $supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $supplier->supplierScopes()->delete();
        SupplierScope::create(['supplier_id' => $supplier->id, 'scope' => 'local']);
        Supplier::create(['user_id' => $supplier->id, 'company_name' => $company, 'category' => 'Barang', 'vendor_category' => 'Barang', 'is_pkp' => true, 'payment_term_days' => 30]);
        SupplierBankAccount::create([
            'supplier_id' => $supplier->id, 'bank_name' => $bank, 'account_number' => $account,
            'account_holder_name' => $company, 'status' => SupplierBankAccount::STATUS_VERIFIED,
        ]);

        return $supplier;
    }

    private function readyInvoice(User $supplier, User $finance, string $amount, string $number): LocalInvoice
    {
        $po = LocalPurchaseOrder::create([
            'supplier_id' => $supplier->id, 'po_number' => 'PO-'.$number, 'status' => LocalPurchaseOrder::STATUS_OPEN,
            'currency' => 'IDR', 'total_amount' => $amount, 'po_date' => '2026-09-01',
        ]);
        $gr = LocalGoodsReceipt::create([
            'local_purchase_order_id' => $po->id, 'gr_number' => 'GR-'.$number, 'gr_date' => '2026-09-02',
            'qty' => 1.0, 'status' => LocalGoodsReceipt::STATUS_INVOICED,
        ]);
        $invoice = LocalInvoice::create([
            'supplier_id' => $supplier->id, 'submission_number' => 'SUB-'.$number, 'invoice_number' => $number,
            'invoice_date' => '2026-09-03', 'submitted_at' => now(), 'invoice_amount' => $amount, 'tax_amount' => 0,
            'ppn_scheme' => '0%', 'status' => LocalInvoice::STATUS_READY_TO_PAY, 'po_source' => 'INTERNAL',
            'po_number' => $po->po_number, 'local_purchase_order_id' => $po->id, 'due_date' => '2026-10-30',
            'ready_to_pay_at' => now(),
        ]);
        $gr->update(['current_invoice_id' => $invoice->id]);
        LocalInvoiceGoodsReceipt::create([
            'local_invoice_id' => $invoice->id, 'local_purchase_order_id' => $po->id, 'local_goods_receipt_id' => $gr->id,
            'gr_number_snapshot' => $gr->gr_number, 'gr_qty_snapshot' => 1.0,
            'state' => LocalInvoiceGoodsReceipt::STATE_CONSUMED, 'consumed_by' => $finance->id, 'consumed_at' => now(),
        ]);
        LocalInvoiceVerification::create([
            'local_invoice_id' => $invoice->id, 'revision_number' => 0, 'verified_by' => $finance->id,
            'is_section_a_passed' => true, 'is_section_b_passed' => true, 'is_locked' => true, 'verified_ppn' => '0.00',
            'pph_23_applicable' => false, 'pph_4_2_applicable' => false, 'pph_21_applicable' => false,
        ]);

        return $invoice;
    }

    /**
     * One finalized supplier DRP with a FINAL voucher per invoice, in the order given.
     *
     * @param  list<LocalInvoice>  $invoices
     * @return list<LocalInvoiceVoucher>
     */
    private function vouchersFor(array $invoices, User $finance): array
    {
        $batches = app(PaymentBatchService::class);
        $batch = $batches->createSupplierBatch($finance, array_map(fn (LocalInvoice $invoice) => $invoice->id, $invoices));
        $batches->finalizeBatch($batch, $finance);
        $items = PaymentBatch::findOrFail($batch->id)->groups()->with('items')->get()->flatMap->items->keyBy('payable_id');

        return array_map(fn (LocalInvoice $invoice) => app(LocalInvoiceVoucherService::class)->finalize(
            $items[$invoice->id], ['voucher_date' => '2026-09-14', 'payment_method' => 'BANK'], $finance
        ), $invoices);
    }
}
