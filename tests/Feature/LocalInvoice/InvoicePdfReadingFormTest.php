<?php

namespace Tests\Feature\LocalInvoice;

use App\Models\LocalInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Services\LocalInvoice\InvoicePhysicalReceiptService;
use App\Services\LocalInvoice\InvoiceSubmissionService;
use App\Services\LocalInvoice\InvoiceVerificationService;
use App\Services\LocalInvoice\LocalProcurementMasterService;
use App\Support\BusinessTime;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

/** FIN-01: the invoice form only gets the PDF reading markup when the flag is on. */
class InvoicePdfReadingFormTest extends TestCase
{
    use RefreshDatabase;

    private const FIELDS = ['invoiceNumber', 'invoiceDate', 'dpp', 'vat', 'taxInvoiceNumber'];

    private const PDF_NODES = '//*[@data-invoice-pdf-reading or @data-pdf-suggestion or @data-pdf-reading-status or @data-pdf-step2-notice]';

    private User $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        Notification::fake();
        $this->supplier = User::factory()->create();
        $this->supplier->supplierScopes()->delete();
        $this->supplier->supplierScopes()->create(['scope' => 'local']);
        Supplier::create(['user_id' => $this->supplier->id, 'company_name' => 'Reading Vendor',
            'category' => 'Jasa', 'vendor_category' => 'Jasa', 'is_pkp' => false, 'payment_term_days' => 30]);
    }

    public function test_the_flag_is_off_by_default_and_the_form_carries_no_reading_markup(): void
    {
        $this->assertFalse(config('finance.invoice_pdf_reading.enabled'));

        $html = $this->actingAs($this->supplier)->get(route('local-supplier.invoices.create'))->assertOk()->getContent();

        foreach (['data-invoice-pdf', 'data-pdf-suggestion', 'data-pdf-reading-status', 'data-pdf-step2-notice', 'Read from PDF'] as $needle) {
            $this->assertStringNotContainsString($needle, $html);
        }
    }

    public static function languages(): array
    {
        return [
            'English' => ['en', 'Use', 'for Invoice Number', 'Read from PDF: :value'],
            'Indonesian' => ['id', 'Pakai', 'untuk Nomor Invoice', 'Dibaca dari PDF: :value'],
        ];
    }

    #[DataProvider('languages')]
    public function test_the_create_form_has_one_slot_per_field_and_a_status_per_read_file(string $locale, string $use, string $useFor, string $suggestion): void
    {
        config(['finance.invoice_pdf_reading.enabled' => true]);
        $this->supplier->preference()->create([...config('user_preferences.defaults'), 'locale' => $locale]);

        $html = $this->actingAs($this->supplier)->get(route('local-supplier.invoices.create'))->assertOk()->getContent();

        $this->assertReadingMarkup($html, $use, $useFor, $suggestion);
    }

    public function test_the_revision_form_has_the_same_slots(): void
    {
        $invoice = $this->invoiceWaitingForRevision();
        config(['finance.invoice_pdf_reading.enabled' => true]);

        $html = $this->actingAs($this->supplier)->get(route('local-supplier.invoices.revision', $invoice))->assertOk()->getContent();

        $this->assertReadingMarkup($html, 'Use', 'for Invoice Number', 'Read from PDF: :value');
        $this->assertSame(1, $this->xpath($html)->query('//input[@id="invoice-number"][@readonly]')->length);
    }

    public function test_switching_the_flag_on_only_adds_reading_nodes(): void
    {
        $off = $this->formWithoutReadingNodes(
            $this->actingAs($this->supplier)->get(route('local-supplier.invoices.create'))->assertOk()->getContent()
        );
        config(['finance.invoice_pdf_reading.enabled' => true]);
        $on = $this->formWithoutReadingNodes(
            $this->actingAs($this->supplier)->get(route('local-supplier.invoices.create'))->assertOk()->getContent()
        );

        $this->assertSame($off, $on);
    }

    private function assertReadingMarkup(string $html, string $use, string $useFor, string $suggestion): void
    {
        $xpath = $this->xpath($html);
        $form = '//form[@id="localInvoiceForm"]';

        $this->assertSame(1, $xpath->query($form.'//*[@data-invoice-pdf-reading]')->length);
        $this->assertSame(1, $xpath->query($form.'//*[@data-invoice-pdf-announcer][@aria-live="polite"]')->length);

        foreach (self::FIELDS as $field) {
            $slot = $form.'//*[@data-wizard-step="2"]//*[@data-pdf-suggestion="'.$field.'"][@hidden]';
            $this->assertSame(1, $xpath->query($slot)->length, $field);
        }
        foreach (['invoice', 'tax_invoice'] as $source) {
            $status = $form.'//*[@data-wizard-step="1"]//*[@data-pdf-reading-status="'.$source.'"][@hidden]';
            $this->assertSame(1, $xpath->query($status)->length, $source);
        }
        $this->assertSame(1, $xpath->query($form.'//*[@data-wizard-step="2"]//*[@data-pdf-step2-notice][@hidden]')->length);

        $buttons = $xpath->query($form.'//button[@data-pdf-suggestion-use]');
        // VAT is compared only, so it has no button.
        $this->assertSame(4, $buttons->length);
        foreach ($buttons as $button) {
            $this->assertSame('button', $button->getAttribute('type'));
            $this->assertStringStartsWith($use.' ', $this->text($button->textContent));
        }
        $number = $xpath->query($form.'//*[@data-pdf-suggestion="invoiceNumber"]//button')->item(0);
        $this->assertSame($use.' '.$useFor, $this->text($number->textContent));

        // Both numbers are tied to a file name, so both slots can warn about it.
        foreach (['invoiceNumber', 'taxInvoiceNumber'] as $field) {
            $warning = $form.'//*[@data-pdf-suggestion="'.$field.'"]//*[@data-pdf-suggestion-warning][@hidden]';
            $this->assertSame(1, $xpath->query($warning)->length, $field);
        }

        $messages = json_decode($xpath->query($form.'//script[@type="application/json"][@data-invoice-pdf-messages]')->item(0)->textContent, true, flags: JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($messages['reading']);
        $this->assertStringContainsString(':file', $messages['tax_number_file_name']);
        $this->assertStringContainsString(':number', $messages['tax_number_locked']);
        $this->assertSame($suggestion, $messages['suggestion']);
        $this->assertSame(self::FIELDS, array_keys($messages['fields']));

        foreach ($xpath->query(self::PDF_NODES.'/descendant-or-self::*/@*') as $attribute) {
            $this->assertDoesNotMatchRegularExpression('/^(on|x-)/', $attribute->nodeName);
        }
    }

    private function formWithoutReadingNodes(string $html): string
    {
        $xpath = $this->xpath($html);
        foreach (iterator_to_array($xpath->query(self::PDF_NODES)) as $node) {
            $node->parentNode->removeChild($node);
        }
        $form = $xpath->query('//form[@id="localInvoiceForm"]')->item(0);
        foreach ($xpath->query('.//input[@name="_token"]', $form) as $token) {
            $token->setAttribute('value', '');
        }

        return preg_replace(['/>\s+</', '/\s+/'], ['><', ' '], $form->ownerDocument->saveHTML($form));
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function text(string $value): string
    {
        return trim(preg_replace('/\s+/', ' ', $value));
    }

    private function invoiceWaitingForRevision(): LocalInvoice
    {
        $operator = User::factory()->create(['role' => 'finance']);
        $masters = app(LocalProcurementMasterService::class);
        $po = $masters->createPurchaseOrder($operator, ['supplier_id' => $this->supplier->id,
            'po_number' => 'PO-READING', 'po_date' => BusinessTime::today()->toDateString(), 'total_amount' => '1000.00']);
        $gr = $masters->createGoodsReceipt($operator, $po, ['gr_number' => 'GR-READING',
            'gr_date' => BusinessTime::today()->toDateString(), 'qty' => '1', 'uom' => 'pcs']);
        $invoice = app(InvoiceSubmissionService::class)->submit($this->supplier,
            ['local_purchase_order_id' => $po->id, 'goods_receipt_ids' => [$gr->id],
                'invoice_number' => 'INV-READING', 'invoice_date' => BusinessTime::today()->toDateString(),
                'invoice_amount' => '100.00', 'tax_amount' => '0.00', 'ppn_scheme' => '0%'],
            ['invoice' => NativeFileFixtures::upload('INV-READING.pdf'), ...NativeFileFixtures::invoiceReferences()]);
        app(InvoicePhysicalReceiptService::class)->recordReceipt($operator, $invoice,
            scannedReceiptQr: URL::signedRoute('receipts.verify-supplier', ['receipt' => $invoice->receipt->receipt_number, 'revision' => 1]));
        app(InvoiceVerificationService::class)->requestRevision($invoice, 'Attach the signed invoice', $operator);

        return $invoice->refresh();
    }
}
