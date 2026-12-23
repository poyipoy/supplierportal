<?php

namespace Tests\Feature\LocalInvoice;

use App\Models\LocalInvoice;
use App\Models\LocalInvoiceReceipt;
use App\Models\Supplier;
use App\Models\SupplierScope;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocalInvoiceReceiptNavigationTest extends TestCase
{
    use RefreshDatabase;

    private User $supplierUser;

    private LocalInvoice $invoice;

    private LocalInvoiceReceipt $receipt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->supplierUser = User::factory()->create([
            'role' => 'supplier',
            'name' => 'PT Baja Utama',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        SupplierScope::create([
            'supplier_id' => $this->supplierUser->id,
            'scope' => 'local',
        ]);
        Supplier::create([
            'user_id' => $this->supplierUser->id,
            'company_name' => 'PT Baja Utama',
            'address' => 'Jl. Industri No. 12',
            'phone' => '021-555555',
            'npwp' => '01.234.567.8-111.000',
            'category' => 'Local Material',
            'payment_term_days' => 30,
        ]);

        $this->invoice = LocalInvoice::create([
            'supplier_id' => $this->supplierUser->id,
            'created_by' => $this->supplierUser->id,
            'invoice_number' => 'INV-TEST-001',
            'submission_number' => 'SUB-TEST-001',
            'po_number' => 'PO-LOC-001',
            'invoice_date' => '2026-09-01',
            'due_date' => '2026-10-01',
            'status' => LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT,
            'invoice_amount' => '1000000.00',
            'tax_amount' => '110000.00',
            'submitted_at' => now(),
        ]);

        $this->receipt = LocalInvoiceReceipt::create([
            'local_invoice_id' => $this->invoice->id,
            'receipt_number' => 'TT-2026-00001',
            'issued_at' => now(),
            'received_by' => 'Kasir Finance',
        ]);
    }

    public function test_finance_can_view_receipt_and_sees_finance_back_links_without_403(): void
    {
        $finance = User::factory()->create([
            'role' => 'finance',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $this->actingAs($finance);
        $this->assertReceiptNavigation(
            'finance.invoices.receipt',
            route('finance.invoices.show', $this->invoice),
            route('finance.invoices.index'),
        );

        // Verifikasi tautan kembali dapat diakses oleh finance tanpa 403 Forbidden
        $backResponse = $this->actingAs($finance)->get(route('finance.invoices.show', $this->invoice));
        $backResponse->assertOk();
    }

    public function test_supplier_can_view_receipt_and_sees_supplier_back_links(): void
    {
        $this->actingAs($this->supplierUser)->withSession(['supplier_context' => 'local']);
        $this->assertReceiptNavigation(
            'local-supplier.invoices.receipt',
            route('local-supplier.invoices.show', $this->invoice),
            route('local-supplier.invoices.index'),
        );

        // Verifikasi tautan kembali dapat diakses oleh supplier
        $backResponse = $this->actingAs($this->supplierUser)
            ->withSession(['supplier_context' => 'local'])
            ->get(route('local-supplier.invoices.show', $this->invoice));
        $backResponse->assertOk();
    }

    public function test_accounting_can_view_receipt_and_sees_accounting_back_links(): void
    {
        $accounting = User::factory()->create([
            'role' => 'accounting',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $this->actingAs($accounting);
        $this->assertReceiptNavigation(
            'accounting.invoices.receipt',
            route('accounting.invoices.show', $this->invoice),
            route('accounting.invoices.index'),
        );

        $backResponse = $this->actingAs($accounting)->get(route('accounting.invoices.show', $this->invoice));
        $backResponse->assertOk();
    }

    public function test_purchasing_can_view_receipt_and_sees_purchasing_back_links(): void
    {
        $purchasing = User::factory()->create([
            'role' => 'purchasing',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $this->actingAs($purchasing);
        $this->assertReceiptNavigation(
            'finance.invoices.receipt',
            route('purchasing.local-invoices.show', $this->invoice),
            route('purchasing.local-vendors.index'),
        );

        $backResponse = $this->actingAs($purchasing)->get(route('purchasing.local-invoices.show', $this->invoice));
        $backResponse->assertOk();
    }

    public function test_receipt_renders_one_workspace_with_a_dedicated_qr_frame_in_dark_mode(): void
    {
        config(['ui.flush_layout.enabled' => true]);
        $this->supplierUser->preference()->create([...config('user_preferences.defaults'), 'theme' => 'dark']);

        $response = $this->actingAs($this->supplierUser)
            ->withSession(['supplier_context' => 'local', 'success' => 'Invoice saved.'])
            ->get(route('local-supplier.invoices.receipt', $this->invoice));

        $response->assertOk()->assertSeeText($this->receipt->receipt_number)->assertSeeText('Invoice saved.');
        $xpath = $this->document($response->getContent());
        $root = '//*[@id="invoice-receipt-ws" and @data-record-workspace and @data-record-variant="single"]';
        $this->assertCount(1, $xpath->query($root.'[contains(@class, "local-invoice-receipt")]'));
        $this->assertCount(1, $xpath->query($root.'/header[@data-record-toolbar]'));
        $this->assertCount(1, $xpath->query($root.'/aside[@class="ui-record-line-context"]'));
        $this->assertCount(1, $xpath->query($root.'//*[@role="tab" and @aria-selected="true"]'));
        $this->assertCount(1, $xpath->query($root.'//*[@role="status" and contains(@class, "ui-receipt-status-alert")]'));
        $this->assertCount(8, $xpath->query($root.'//dl/div/dt'));
        $this->assertCount(1, $xpath->query($root.'//dd//strong[@class="tw:text-primary-text"]'));
        $this->assertCount(1, $xpath->query($root.'//*[@class="ui-receipt-qr__frame"]/img[@width="160" and @height="160" and @alt]'));
        $this->assertCount(1, $xpath->query($root.'//*[@class="ui-receipt-qr__frame"]/following-sibling::p[@class="ui-receipt-qr__caption"]'));
        $this->assertCount(1, $xpath->query($root.'//*[@class="ui-receipt-notes"]'));
        $this->assertCount(0, $xpath->query($root.'//*[contains(concat(" ", normalize-space(@class), " "), " ui-card ") or contains(@class, "tw:max-w-2xl")]'));

        $actions = $root.'//*[@data-command-group="process"]';
        $this->assertCount(3, $xpath->query($actions.'/a'));
        $this->assertCount(1, $xpath->query($root.'//a[@data-download-pdf and @data-no-loader]'));
        $this->assertCount(1, $xpath->query($root.'//a[@data-pdf-preview and not(@target)]'));
    }

    public function test_receipt_without_pdf_url_keeps_browser_print_action(): void
    {
        $this->actingAs($this->supplierUser)->withSession(['supplier_context' => 'local']);
        $html = view('local-supplier.invoices.receipt', [
            'invoice' => $this->invoice->load(['receipt', 'supplier.supplier']),
        ])->render();

        $xpath = $this->document($html);
        $this->assertCount(1, $xpath->query('//*[@id="invoice-receipt-ws"]//button[@type="button" and @data-print-receipt]'));
        $this->assertCount(0, $xpath->query('//*[@id="invoice-receipt-ws"]//*[@data-download-pdf or @data-pdf-preview]'));
    }

    private function assertReceiptNavigation(string $receiptRoute, string $detailUrl, string $indexUrl): void
    {
        foreach (['flush' => true, 'card' => false] as $surface => $flush) {
            config(['ui.flush_layout.enabled' => $flush]);
            $response = $this->get(route($receiptRoute, $this->invoice));
            $response->assertOk()->assertSee('data-surface="'.$surface.'"', false);

            $xpath = $this->document($response->getContent());
            $navigation = $flush
                ? '//*[@id="invoice-receipt-menu-references"]'
                : '//*[@id="invoice-receipt-ws"]/header//nav';
            $this->assertCount(1, $xpath->query($navigation."//a[@href='{$detailUrl}']"));
            $this->assertCount(1, $xpath->query($navigation."//a[@href='{$indexUrl}']"));

            if ($receiptRoute !== 'local-supplier.invoices.receipt') {
                $response->assertDontSee(route('local-supplier.invoices.show', $this->invoice));
            }
        }
    }

    private function document(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }
}
