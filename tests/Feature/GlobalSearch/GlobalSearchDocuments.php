<?php

namespace Tests\Feature\GlobalSearch;

use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\LocalInvoiceVoucher;
use App\Models\LocalPurchaseOrder;
use App\Models\MaterialClaim;
use App\Models\PaymentBatch;
use App\Models\PaymentGroup;
use App\Models\PaymentItem;
use App\Models\PaymentVoucher;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\Shipment;
use App\Models\Supplier;
use App\Models\SupplierScope;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Database\Eloquent\Model;

/**
 * One document of every search type for two suppliers and two employees. Every number carries
 * "ZQX", so a single term reaches all of them and only the access rules separate the roles.
 */
trait GlobalSearchDocuments
{
    protected User $admin;

    protected User $purchasing;

    protected User $finance;

    protected User $accounting;

    protected User $ga;

    protected User $qc;

    protected User $employeeUser;

    protected User $otherEmployeeUser;

    protected User $owner;

    protected User $other;

    protected ExchangeRate $rate;

    protected Period $period;

    /** @var array<string, Model> */
    protected array $docs = [];

    protected function createActors(): void
    {
        $this->admin = $this->staffUser('admin');
        $this->purchasing = $this->staffUser('purchasing');
        $this->finance = $this->staffUser('finance');
        $this->accounting = $this->staffUser('accounting');
        $this->ga = $this->staffUser('ga');
        $this->qc = $this->staffUser('qc');
        $this->employeeUser = $this->staffUser('employee');
        $this->otherEmployeeUser = $this->staffUser('employee');
        $this->owner = $this->supplierUser('PT Zqx Owner Steel', ['import', 'local']);
        $this->other = $this->supplierUser('PT Zqx Other Metals', ['import', 'local']);
        $this->rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => now()->subDay()->toDateString(),
            'created_by' => $this->purchasing->id,
        ]);
        $this->period = Period::create([
            'name' => 'Search Period', 'month' => 10, 'year' => 2026, 'status' => 'open', 'created_by' => $this->admin->id,
        ]);
    }

    protected function staffUser(string $role): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
    }

    /** @param list<string> $scopes */
    protected function supplierUser(string $company, array $scopes): User
    {
        $user = $this->staffUser('supplier');
        SupplierScope::query()->where('supplier_id', $user->id)->whereNotIn('scope', $scopes)->delete();
        foreach ($scopes as $scope) {
            SupplierScope::query()->firstOrCreate(['supplier_id' => $user->id, 'scope' => $scope]);
        }
        Supplier::create(['user_id' => $user->id, 'company_name' => $company]);

        return $user->fresh();
    }

    protected function createDocuments(): void
    {
        foreach (['001' => $this->owner, '002' => $this->other] as $suffix => $supplier) {
            $this->createSupplierChain((string) $suffix, $supplier);
        }

        $draft = $this->requisition('REQ/ZQX/DRAFT', PurchaseRequisition::STATUS_DRAFT, $this->owner);
        $this->docs['pr.draft'] = $draft;

        $this->createVouchersAndBatches();
        $this->createClaims();
    }

    protected function requisition(string $number, string $status, ?User $invited = null): PurchaseRequisition
    {
        $pr = PurchaseRequisition::create([
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => $number,
            'status' => $status,
        ]);
        PrItem::create([
            'pr_id' => $pr->id, 'hs_code' => '7209.16.00', 'material_name' => 'Search Material', 'quantity' => 1,
            'shape' => 'Flat', 'thickness' => 2, 'width' => 100, 'length' => 200, 'weight_needed' => 3,
        ]);
        if ($invited !== null) {
            $pr->allInvitedSuppliers()->attach($invited->id, ['invited_at' => now()]);
        }

        return $pr;
    }

    protected function purchaseOrder(string $number, User $supplier, string $status = 'active'): PurchaseOrder
    {
        return PurchaseOrder::create([
            'po_number' => $number,
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->rate->id,
            'status' => $status,
            'created_by' => $this->purchasing->id,
        ]);
    }

    protected function localPo(string $number, User $supplier, ?\DateTimeInterface $createdAt = null): LocalPurchaseOrder
    {
        $po = LocalPurchaseOrder::create([
            'po_number' => $number,
            'supplier_id' => $supplier->id,
            'total_amount' => 5000000,
            'currency' => 'IDR',
            'status' => 'OPEN',
            'po_date' => BusinessTime::today()->toDateString(),
            'source' => 'MANUAL',
            'created_by' => $this->finance->id,
        ]);
        if ($createdAt !== null) {
            $po->forceFill(['created_at' => $createdAt])->saveQuietly();
        }

        return $po;
    }

    private function createSupplierChain(string $suffix, User $supplier): void
    {
        $key = $supplier->is($this->owner) ? 'owner' : 'other';

        $this->docs["pr.$key"] = $this->requisition("REQ/ZQX/$suffix", PurchaseRequisition::STATUS_BIDDING, $supplier);
        $po = $this->docs["po.$key"] = $this->purchaseOrder("PO/ZQX/$suffix", $supplier);
        $this->docs["shipment.$key"] = Shipment::create([
            'shipment_number' => "SHP/ZQX/$suffix",
            'supplier_id' => $supplier->id,
            'status' => Shipment::STATUS_SUBMITTED,
            'created_by' => $supplier->id,
        ]);
        $inspection = QcInspection::create([
            'po_id' => $po->id, 'inspected_by' => $this->qc->id, 'status' => 'ng', 'inspected_at' => now(),
        ]);
        $this->docs["inspection.$key"] = $inspection;
        $this->docs["claim.$key"] = MaterialClaim::create([
            'inspection_id' => $inspection->id,
            'po_id' => $po->id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $supplier->id,
            'status' => 'pending',
            'description' => 'Damaged coil',
            'deadline' => now()->addWeek()->toDateString(),
        ]);
        $this->docs["lpo.$key"] = $this->localPo("LPO/ZQX/$suffix", $supplier);
        $this->docs["invoice.$key"] = LocalInvoice::create([
            'supplier_id' => $supplier->id,
            'local_purchase_order_id' => $this->docs["lpo.$key"]->id,
            'submission_number' => "SUB/ZQX/$suffix",
            'invoice_number' => "INV-ZQX-$suffix",
            'invoice_date' => BusinessTime::today()->toDateString(),
            'po_number' => "LPO/ZQX/$suffix",
            'invoice_amount' => 750000,
            'tax_amount' => 0,
            'payment_term_days_snapshot' => 30,
            'status' => 'WAITING_PHYSICAL_DOCUMENT',
            'submitted_at' => now(),
            'revision_number' => 1,
        ]);
    }

    private function createVouchersAndBatches(): void
    {
        foreach ([
            'finance' => ['PV/ZQX/001', PaymentVoucher::DEPT_FINANCE],
            'purchasing' => ['PV/ZQX/002', PaymentVoucher::DEPT_PURCHASING],
            'ga' => ['PV/ZQX/003', PaymentVoucher::DEPT_GA],
        ] as $key => [$number, $department]) {
            $this->docs["voucher.$key"] = PaymentVoucher::create([
                'voucher_number' => $number,
                'voucher_date' => BusinessTime::today()->toDateString(),
                'source_department' => $department,
                'status' => PaymentVoucher::STATUS_FINAL,
                'payment_method' => PaymentVoucher::METHOD_BANK,
                'payee_type' => PaymentVoucher::PAYEE_MANUAL,
                'payee_name_snapshot' => 'CV Penerima',
                'bank_name_snapshot' => 'BANK BCA',
                'bank_account_snapshot' => '9990001112',
                'description' => 'Pembayaran contoh',
                'dpp_amount' => '1500000.00',
                'net_amount' => '1500000.00',
                'terbilang_snapshot' => 'satu juta lima ratus ribu rupiah',
                'created_by' => $this->finance->id,
                'issued_at' => now(),
            ]);
        }

        $batch = PaymentBatch::create([
            'batch_number' => 'DRP/ZQX/001', 'batch_type' => PaymentBatch::TYPE_SUPPLIER,
            'status' => PaymentBatch::STATUS_FINALIZED, 'created_by' => $this->finance->id,
        ]);
        $this->docs['batch.supplier'] = $batch;
        $this->docs['batch.ga'] = PaymentBatch::create([
            'batch_number' => 'DRP/ZQX/002', 'batch_type' => PaymentBatch::TYPE_GA,
            'status' => PaymentBatch::STATUS_DRAFT, 'created_by' => $this->finance->id,
        ]);
        $group = PaymentGroup::create([
            'payment_batch_id' => $batch->id, 'payee_type' => 'supplier', 'payee_id' => $this->owner->id,
            'payee_name' => 'PT Zqx Owner Steel', 'bank_name' => 'BCA', 'account_number' => '1111111111',
            'account_holder_name' => 'PT Zqx Owner Steel', 'subtotal_amount' => '750000.00', 'net_payment_amount' => '750000.00',
        ]);
        $invoice = $this->docs['invoice.owner'];
        $item = PaymentItem::create([
            'payment_group_id' => $group->id, 'payable_type' => LocalInvoice::class,
            'payable_id' => $invoice->id, 'amount' => '750000.00',
        ]);
        $this->docs['invoiceVoucher'] = LocalInvoiceVoucher::create([
            'local_invoice_id' => $invoice->id, 'payment_batch_id' => $batch->id, 'payment_group_id' => $group->id,
            'payment_item_id' => $item->id, 'voucher_number' => 'VB/ZQX/001',
            'voucher_date' => BusinessTime::today()->toDateString(), 'payment_method' => 'BANK',
            'supplier_name_snapshot' => 'PT Zqx Owner Steel', 'bank_name_snapshot' => 'BCA',
            'bank_account_snapshot' => '1111111111', 'bank_account_holder_snapshot' => 'PT Zqx Owner Steel',
            'invoice_number_snapshot' => $invoice->invoice_number, 'po_number_snapshot' => 'LPO/ZQX/001',
            'gr_references_snapshot' => 'GR-001', 'dpp_snapshot' => '750000.00', 'ppn_snapshot' => '0.00',
            'pph_snapshot' => '0.00', 'net_payable_snapshot' => '750000.00', 'amount' => '750000.00',
            'terbilang_snapshot' => 'Tujuh Ratus Lima Puluh Ribu Rupiah', 'finalized_by' => $this->finance->id,
            'finalized_at' => now(),
        ]);
    }

    private function createClaims(): void
    {
        foreach ([
            'own' => ['GAC/ZQX/001', $this->employeeUser, 'Zqx Karyawan Satu', GaClaim::STATUS_SUBMITTED],
            'other' => ['GAC/ZQX/002', $this->otherEmployeeUser, 'Zqx Karyawan Dua', GaClaim::STATUS_SUBMITTED],
            'pending_ga' => ['GAC/ZQX/003', $this->otherEmployeeUser, 'Zqx Karyawan Dua', GaClaim::STATUS_PENDING_GA],
        ] as $key => [$number, $user, $name, $status]) {
            $employee = Employee::query()->firstOrCreate(['user_id' => $user->id], [
                'name' => $name, 'department' => 'QA', 'bank_name' => 'BANK BCA',
                'account_number' => '52700000'.$user->id, 'account_holder_name' => $name, 'is_active' => true,
            ]);
            $this->docs["gaClaim.$key"] = GaClaim::create([
                'claim_number' => $number,
                'employee_id' => $employee->id,
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => BusinessTime::today()->toDateString(),
                'amount' => 125000,
                'status' => $status,
                'submitted_by' => $user->id,
                'submitted_at' => now(),
            ]);
        }
    }
}
