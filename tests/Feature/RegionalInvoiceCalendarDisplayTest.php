<?php

namespace Tests\Feature;

use App\Models\LocalInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Services\LocalInvoice\LocalProcurementMasterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class RegionalInvoiceCalendarDisplayTest extends TestCase
{
    use RefreshDatabase;

    private User $supplier;

    private User $finance;

    private User $systemFinance;

    private User $accounting;

    private LocalInvoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        Notification::fake();
        $this->supplier = User::factory()->create(['role' => 'supplier']);
        $this->supplier->supplierScopes()->create(['scope' => 'local']);
        Supplier::create(['user_id' => $this->supplier->id, 'company_name' => 'Regional Local Supplier', 'address' => 'Jakarta', 'phone' => '123', 'npwp' => '1234567890123456', 'category' => 'Parts', 'payment_term_days' => 30, 'is_pkp' => true]);
        $this->finance = User::factory()->create(['role' => 'finance']);
        $this->systemFinance = User::factory()->create(['role' => 'finance']);
        $this->accounting = User::factory()->create(['role' => 'accounting']);

        $masters = app(LocalProcurementMasterService::class);
        $po = $masters->createPurchaseOrder($this->finance, ['supplier_id' => $this->supplier->id, 'po_number' => 'PO-REGIONAL-001',
            'po_date' => '2026-09-01', 'total_amount' => '100000.25']);
        $gr = $masters->createGoodsReceipt($this->finance, $po, ['gr_number' => 'GR-REGIONAL-001',
            'gr_date' => '2026-09-02', 'qty' => '1', 'uom' => 'pcs']);

        $pdf = NativeFileFixtures::pdf();
        $payload = [...NativeFileFixtures::invoiceReferences(),
            'invoice_number' => 'INV-REGIONAL-001',
            'invoice_date' => '2026-09-28',
            'local_purchase_order_id' => $po->id,
            'goods_receipt_ids' => [$gr->id],
            'ppn_scheme' => '11%',
            'invoice_amount' => '100000.25',
            'tax_amount' => '11000.03',
            'tax_invoice_number' => '010.000-26.12345678',
            'invoice' => UploadedFile::fake()->createWithContent('invoice.pdf', $pdf),
            'tax_invoice' => NativeFileFixtures::upload('tax.pdf'),
        ];
        $this->actingAs($this->supplier)->post(route('local-supplier.invoices.store'), $payload)->assertSessionHasNoErrors();
        $this->invoice = LocalInvoice::sole();
        $this->invoice->forceFill(['status' => 'PAYMENT_SCHEDULED', 'due_date' => '2026-10-05', 'scheduled_payment_date' => '2026-10-08'])->save();
    }

    public function test_finance_due_and_scheduled_calendar_dates_follow_preference_while_amounts_and_submitted_time_stay_fixed(): void
    {
        $baseline = $this->actingAs($this->systemFinance)->get(route('finance.invoices.index'))->assertOk()->getContent();
        $baselineRow = $this->gridRow($baseline, $this->invoice->getRouteKey());
        $this->assertNotNull($baselineRow);
        $legacySubmittedRaw = (string) ($baselineRow['cells']['submitted_at']['raw'] ?? '');
        $this->assertNotSame('', $legacySubmittedRaw);
        $legacyAmountCell = $baselineRow['cells']['invoice_amount'] ?? null;
        $this->assertSame('Rp 100.000', $legacyAmountCell['formatted'] ?? null);
        $this->assertSame('PPN: Rp 11.000', $legacyAmountCell['subtitle'] ?? null);

        $this->preference($this->finance, 'indonesian', 'dmy');
        app()->forgetScopedInstances(); // Simulate the next request boundary after changing accounts.
        $lookups = $this->watchPreferences();
        $after = $this->actingAs($this->finance)->get(route('finance.invoices.index'))->assertOk()->getContent();
        $afterRow = $this->gridRow($after, $this->invoice->getRouteKey());
        $this->assertNotNull($afterRow);
        $this->assertSame('05/10/2026', $afterRow['cells']['due_date']['formatted'] ?? null, 'Finance due date should use DMY display.');
        $this->assertSame($legacyAmountCell, $afterRow['cells']['invoice_amount'] ?? null, 'Invoice amount and PPN remain fixed across Regional settings.');
        $this->assertSame($legacySubmittedRaw, $afterRow['cells']['submitted_at']['raw'] ?? null, 'Submitted UTC instant remains byte-identical across Regional settings.');
        $this->assertSame(1, $lookups->count);
        $this->assertSame('2026-10-05', $this->invoice->fresh()->due_date->toDateString());
        $this->assertSame('2026-10-08', $this->invoice->fresh()->scheduled_payment_date->toDateString());
    }

    public function test_accounting_and_local_supplier_shared_table_only_change_the_due_date_label(): void
    {
        $this->preference($this->accounting, 'indonesian', 'iso');
        $this->preference($this->supplier, 'indonesian', 'human');
        $accountingQueries = $this->watchPreferences();
        $accounting = $this->actingAs($this->accounting)->get(route('accounting.payment-schedule'))->assertOk()->getContent();
        $this->assertSame(1, $accountingQueries->count);
        $accountingRow = $this->gridRow($accounting, $this->invoice->getRouteKey());
        $this->assertNotNull($accountingRow);
        $this->assertSame('2026-10-05', $accountingRow['cells']['due_date']['formatted'] ?? null, 'Accounting due date should use ISO display.');
        $this->assertSame('2026-10-08', $accountingRow['cells']['scheduled_payment_date']['formatted'] ?? null, 'Scheduled date should use ISO display.');
        $this->assertSame('Rp 100.000', $accountingRow['cells']['invoice_amount']['formatted'] ?? null, 'Accounting amount remains fixed.');
        $supplierQueries = $this->watchPreferences();
        $supplier = $this->actingAs($this->supplier)->get(route('local-supplier.invoices.index'))->assertOk()->getContent();
        $this->assertSame(1, $supplierQueries->count);
        $supplierRow = $this->gridRow($supplier, $this->invoice->getRouteKey());
        $this->assertNotNull($supplierRow);
        $this->assertArrayNotHasKey('due_date', $supplierRow['cells']);
        $this->assertStringNotContainsString('05/10/2026', $supplier);
        $this->assertSame('Rp 100.000', $supplierRow['cells']['invoice_amount']['formatted'] ?? null, 'Supplier amount remains fixed.');
        $this->assertStringContainsString($this->invoice->hash, $supplier);
    }

    private function preference(User $user, string $number, string $date): void
    {
        $defaults = config('user_preferences.defaults');
        unset($defaults['sidebar_revision']);
        $user->preference()->create([...$defaults, 'timezone' => 'Asia/Jakarta', 'date_format' => $date, 'time_format' => '12h', 'number_format' => $number]);
    }

    private function watchPreferences(): object
    {
        $counter = (object) ['count' => 0];
        DB::listen(function ($query) use ($counter): void {
            if (str_contains(strtolower($query->sql), 'user_preferences')) {
                $counter->count++;
            }
        });

        return $counter;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function gridRow(string $html, string $rowId): ?array
    {
        if (! preg_match('/<script\s+type="application\/json"\s+data-adasi-grid-config>(.*?)<\/script>/s', $html, $match)) {
            return null;
        }
        $config = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);

        return collect($config['initialRows'] ?? [])->firstWhere('id', $rowId);
    }
}
