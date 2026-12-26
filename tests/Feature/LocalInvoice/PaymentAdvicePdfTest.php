<?php

namespace Tests\Feature\LocalInvoice;

use App\Http\Middleware\LimitOperationalRequests;
use App\Models\LocalInvoice;
use App\Models\LocalInvoicePayment;
use App\Models\LocalInvoicePaymentTransfer;
use App\Models\LocalInvoiceVoucher;
use App\Models\PaymentItem;
use App\Models\SupplierScope;
use App\Models\User;
use App\Services\Payment\LocalInvoicePaymentService;
use App\Services\Payment\SupplierOverpaymentService;
use App\Services\RegionalDisplayFormatter;
use App\Support\Grid\FinanceDetailLocalGrids;
use App\Support\Money;
use App\Support\Pdf\FormDocument;
use App\Support\PortalPath;
use App\Support\WorkspaceShell;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use ReflectionMethod;
use Tests\Support\NativeFileFixtures;
use Tests\Support\SettlesLocalInvoices;
use Tests\TestCase;

class PaymentAdvicePdfTest extends TestCase
{
    use RefreshDatabase;
    use SettlesLocalInvoices;

    private const SUPPLIER_ROUTE = 'local-supplier.invoices.payment-advice.print';

    private const FINANCE_ROUTE = 'finance.invoices.payment-advice.print';

    private User $finance;

    private User $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        $this->finance = User::factory()->create(['role' => 'finance']);
        $this->supplier = $this->localSupplier('PT Penerima Utama');
    }

    // ── Access ──────────────────────────────────────────────────────────

    public function test_owner_and_the_receipt_roles_may_download_and_every_other_actor_is_refused(): void
    {
        $invoice = $this->paidInvoice('INV-AUTH-1');
        $other = $this->localSupplier('PT Lain');

        $this->actingAs($this->supplier)->get(route(self::SUPPLIER_ROUTE, $invoice))->assertOk();
        $this->actingAs($other)->get(route(self::SUPPLIER_ROUTE, $invoice))->assertForbidden();
        $this->actingAs($this->supplier)->get(route(self::FINANCE_ROUTE, $invoice))->assertForbidden();
        $this->actingAs($this->finance)->get(route(self::SUPPLIER_ROUTE, $invoice))->assertForbidden();

        foreach (['finance' => 200, 'admin' => 200, 'purchasing' => 200, 'accounting' => 403, 'ga' => 403, 'qc' => 403, 'employee' => 403] as $role => $status) {
            $actor = User::factory()->create(['role' => $role]);
            $this->actingAs($actor)->get(route(self::FINANCE_ROUTE, $invoice))->assertStatus($status);
            $this->actingAs($actor)->get(route(self::SUPPLIER_ROUTE, $invoice))->assertForbidden();
        }

        SupplierScope::where('supplier_id', $this->supplier->id)->delete();
        SupplierScope::create(['supplier_id' => $this->supplier->id, 'scope' => 'import']);
        $this->actingAs($this->supplier->fresh())->get(route(self::SUPPLIER_ROUTE, $invoice))->assertForbidden();

        auth()->logout();
        $this->get(route(self::SUPPLIER_ROUTE, $invoice))->assertRedirect(route('login'));
        $this->get(route(self::FINANCE_ROUTE, $invoice))->assertRedirect(route('login'));
    }

    public function test_there_is_no_advice_without_a_recorded_transfer(): void
    {
        $voucherOnly = $this->readyInvoice($this->supplier, $this->finance, '1000000.00', 'INV-NOPAY-1');
        $this->vouchersFor([$voucherOnly], $this->finance);
        $legacyPaid = $this->legacyPaidInvoice('INV-LEGACY-1');
        $other = $this->localSupplier('PT Lain');

        foreach ([$voucherOnly, $legacyPaid] as $invoice) {
            $this->actingAs($this->supplier)->get(route(self::SUPPLIER_ROUTE, $invoice))->assertNotFound();
            $this->actingAs($this->finance)->get(route(self::FINANCE_ROUTE, $invoice))->assertNotFound();
            // Authorization comes first: a stranger cannot learn whether an invoice was paid.
            $this->actingAs($other)->get(route(self::SUPPLIER_ROUTE, $invoice))->assertForbidden();
        }
    }

    public function test_the_response_is_a_private_pdf_that_can_be_previewed_or_downloaded(): void
    {
        $invoice = $this->paidInvoice('INV-PDF/09-1');
        $voucher = $invoice->voucher;

        $inline = $this->actingAs($this->supplier)->get(route(self::SUPPLIER_ROUTE, $invoice))->assertOk();
        $this->assertSame('application/pdf', $inline->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $inline->getContent());
        $this->assertStringContainsString('no-store', $inline->headers->get('Cache-Control'));
        $this->assertStringContainsString('inline', $inline->headers->get('Content-Disposition'));
        $this->assertSame('SAMEORIGIN', $inline->headers->get('X-Frame-Options'));

        $download = $this->get(route(self::SUPPLIER_ROUTE, $invoice).'?download=1')->assertOk();
        $disposition = $download->headers->get('Content-Disposition');
        $this->assertStringContainsString('attachment', $disposition);
        $this->assertStringContainsString('Payment_Advice_'.str_replace('/', '-', $voucher->voucher_number).'.pdf', $disposition);
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
    }

    public function test_the_routes_share_the_pdf_budget_and_stay_outside_the_workspace_frame(): void
    {
        $policy = new ReflectionMethod(LimitOperationalRequests::class, 'policy');

        foreach ([self::SUPPLIER_ROUTE, self::FINANCE_ROUTE] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name.' must be registered.');
            $this->assertContains('no-store', $route->gatherMiddleware());

            $request = Request::create('/probe', 'GET');
            $request->setRouteResolver(fn () => $route);
            $this->assertSame('pdf', $policy->invoke(new LimitOperationalRequests, $request));
            $this->assertFalse(WorkspaceShell::isShellEligibleRoute($route));
            $this->assertContains($name, array_column(config('portal_resources'), 'route'));
        }

        $patterns = json_encode(config('menu_registry'));
        foreach ([self::SUPPLIER_ROUTE, self::FINANCE_ROUTE] as $name) {
            $this->assertStringContainsString('"'.$name.'"', $patterns, $name.' must belong to a menu.');
        }
    }

    // ── Content ─────────────────────────────────────────────────────────

    public function test_an_exactly_paid_invoice_states_its_snapshots_and_is_settled_in_full(): void
    {
        $invoice = $this->paidInvoice('INV-EXACT-1', '1000000.00', 'TRF-EXACT-1');
        $voucher = $invoice->voucher;
        // Later master data changes must not reach the advice.
        $this->supplier->supplier->update(['company_name' => 'PT Nama Baru']);
        $this->supplier->activeSupplierBankAccount->update(['bank_name' => 'Bank Baru', 'account_number' => '1111111111', 'account_holder_name' => 'Holder Baru']);

        $text = $this->text($this->adviceHtml($this->supplier, $invoice));

        foreach (['PAYMENT ADVICE', 'VOUCHER NO.', $voucher->voucher_number, 'PT Penerima Utama', 'Mandiri', 'INV-EXACT-1', 'PO-INV-EXACT-1', 'GR-INV-EXACT-1'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->assertStringContainsString('Invoice Amount (DPP) Rp 1.000.000,00', $text);
        $this->assertStringContainsString('VAT (PPN) Rp 0,00', $text);
        $this->assertStringContainsString('Withholding Tax (PPh) (Rp 0,00)', $text);
        $this->assertStringContainsString('Net Payable Rp 1.000.000,00', $text);
        $this->assertStringContainsString('Primary 15 Sep 2026 TRF-EXACT-1 Rp 1.000.000,00', $text);
        $this->assertStringContainsString('Total Transferred Rp 1.000.000,00', $text);
        $this->assertStringContainsString('Settled in full', $text);
        foreach (['PARTIAL', 'Remaining Amount', 'Overpaid Amount', 'Refund', 'Other invoices', 'Bank Baru', 'PT Nama Baru', 'Holder Baru'] as $absent) {
            $this->assertStringNotContainsString($absent, $text);
        }
    }

    public function test_a_short_payment_is_partial_until_the_correction_completes_it(): void
    {
        $invoice = $this->paidInvoice('INV-PART-1', '1000000.00', 'TRF-SHORT', '400000.00');

        $partial = $this->text($this->adviceHtml($this->supplier, $invoice));
        $this->assertStringContainsString('PARTIAL PAYMENT ADVICE', $partial);
        $this->assertStringContainsString('Total Transferred Rp 400.000,00', $partial);
        $this->assertStringContainsString('Remaining Amount Rp 600.000,00', $partial);
        $this->assertStringNotContainsString('Settled in full', $partial);

        app(LocalInvoicePaymentService::class)->recordCorrection($invoice->payment, [
            'amount' => '600000.00', 'transfer_reference' => '', 'transfer_date' => '2026-09-16', 'correction_reason' => 'Sisa dibayar',
        ], $this->finance);

        $settled = $this->text($this->adviceHtml($this->supplier, $invoice->fresh()));
        $this->assertStringNotContainsString('PARTIAL', $settled);
        $this->assertStringContainsString('Primary 15 Sep 2026 TRF-SHORT Rp 400.000,00 Correction 16 Sep 2026 - Rp 600.000,00', $settled);
        $this->assertStringContainsString('Total Transferred Rp 1.000.000,00', $settled);
        $this->assertStringContainsString('Settled in full', $settled);
        $this->assertStringNotContainsString('Remaining Amount', $settled);
    }

    public function test_an_overpayment_states_whether_the_refund_was_received(): void
    {
        $invoice = $this->paidInvoice('INV-OVER-1', '1000000.00', 'TRF-OVER', '1000050.25');

        $open = $this->text($this->adviceHtml($this->supplier, $invoice));
        $this->assertStringContainsString('Overpaid Amount Rp 50,25', $open);
        $this->assertStringContainsString('Refund not yet received', $open);
        $this->assertStringNotContainsString('Settled in full', $open);
        $this->assertStringNotContainsString('PARTIAL', $open);

        app(SupplierOverpaymentService::class)->settle($invoice->payment->overpayment, [
            'refund_amount' => '50.25', 'refund_date' => '2026-09-20',
        ], NativeFileFixtures::upload('proof.pdf', 20), $this->finance);

        $refunded = $this->text($this->adviceHtml($this->finance, $invoice->fresh(), self::FINANCE_ROUTE));
        $this->assertStringContainsString('Overpaid Amount Rp 50,25', $refunded);
        $this->assertStringContainsString('Refund received on 20 Sep 2026', $refunded);
        $this->assertStringNotContainsString('Refund not yet received', $refunded);
    }

    public function test_only_the_same_suppliers_invoices_from_the_same_transfer_are_listed(): void
    {
        $invoices = [];
        foreach (['INV-GRP-1' => '1000000.00', 'INV-GRP-2' => '2000000.00', 'INV-GRP-3' => '3000000.00'] as $number => $amount) {
            $invoices[] = $this->readyInvoice($this->supplier, $this->finance, $amount, $number);
        }
        $vouchers = $this->vouchersFor($invoices, $this->finance);
        foreach ($vouchers as $voucher) {
            $this->pay($voucher, (string) $voucher->amount);
        }
        // Grouping never mixes suppliers today; the advice must not rely on that.
        $stranger = $this->localSupplier('PT Asing');
        $strangerInvoice = $this->readyInvoice($stranger, $this->finance, '7000000.00', 'INV-ASING-1');
        PaymentItem::create([
            'payment_group_id' => $vouchers[0]->payment_group_id, 'payable_type' => LocalInvoice::class,
            'payable_id' => $strangerInvoice->id, 'amount' => '7000000.00', 'status' => PaymentItem::STATUS_ACTIVE,
        ]);

        $text = $this->text($this->adviceHtml($this->supplier, $invoices[0]->fresh()));

        $this->assertStringContainsString('Other invoices in the same transfer Invoice No. Net Payable INV-GRP-2 Rp 2.000.000,00 INV-GRP-3 Rp 3.000.000,00', $text);
        $this->assertStringNotContainsString('INV-ASING-1', $text);
        $this->assertStringNotContainsString('7.000.000', $text);
    }

    public function test_an_invoice_without_a_recorded_transfer_is_not_listed_as_paid_with_it(): void
    {
        $invoices = [
            $this->readyInvoice($this->supplier, $this->finance, '1000000.00', 'INV-REC-1'),
            $this->readyInvoice($this->supplier, $this->finance, '2000000.00', 'INV-REC-2'),
        ];
        $vouchers = $this->vouchersFor($invoices, $this->finance);
        $this->pay($vouchers[0], '1000000.00');

        $before = $this->text($this->adviceHtml($this->supplier, $invoices[0]->fresh()));
        $this->assertStringNotContainsString('Other invoices', $before);
        $this->assertStringNotContainsString('INV-REC-2', $before);

        $this->pay($vouchers[1], '2000000.00');
        $this->assertStringContainsString('INV-REC-2 Rp 2.000.000,00', $this->text($this->adviceHtml($this->supplier, $invoices[0]->fresh())));
    }

    public function test_a_removed_item_is_not_listed_as_part_of_the_transfer(): void
    {
        $invoices = [
            $this->readyInvoice($this->supplier, $this->finance, '1000000.00', 'INV-REM-1'),
            $this->readyInvoice($this->supplier, $this->finance, '2000000.00', 'INV-REM-2'),
        ];
        $vouchers = $this->vouchersFor($invoices, $this->finance);
        foreach ($vouchers as $voucher) {
            $this->pay($voucher, (string) $voucher->amount);
        }
        PaymentItem::whereKey($vouchers[1]->payment_item_id)->update(['status' => PaymentItem::STATUS_REMOVED]);

        $text = $this->text($this->adviceHtml($this->supplier, $invoices[0]->fresh()));

        $this->assertStringNotContainsString('Other invoices', $text);
        $this->assertStringNotContainsString('INV-REM-2', $text);
    }

    public function test_the_account_number_is_masked_and_the_full_number_appears_nowhere(): void
    {
        $invoice = $this->paidInvoice('INV-MASK-1');

        $html = $this->adviceHtml($this->supplier, $invoice);

        $this->assertStringContainsString('*********0123', $this->text($html));
        $this->assertStringNotContainsString('9876543210123', $html);
        $this->assertStringNotContainsString('987654321', $html);
    }

    public function test_bank_fee_shares_add_up_to_the_group_fee_and_are_not_taken_from_the_transfers(): void
    {
        $invoices = [];
        foreach (['INV-SPLIT-1', 'INV-SPLIT-2', 'INV-SPLIT-3'] as $number) {
            $invoices[] = $this->readyInvoice($this->supplier, $this->finance, '1000000.00', $number);
        }
        $vouchers = $this->vouchersFor($invoices, $this->finance);
        $this->assertSame('2500.00', (string) $vouchers[0]->group->bank_fee);

        $shares = [];
        foreach ($vouchers as $index => $voucher) {
            $this->pay($voucher, (string) $voucher->amount);
            $text = $this->text($this->adviceHtml($this->supplier, $invoices[$index]->fresh()));

            $this->assertSame(1, preg_match('/Bank fee share \(information only\) : Rp ([0-9.]+),([0-9]{2})/', $text, $match));
            $shares[] = str_replace('.', '', $match[1]).'.'.$match[2];
            $this->assertStringContainsString('Do not deduct it from them.', $text);
            $this->assertStringContainsString('Total Transferred Rp 1.000.000,00', $text);
            $this->assertStringContainsString('Settled in full', $text);
        }

        sort($shares);
        $this->assertSame(['833.33', '833.33', '833.34'], $shares);
        $this->assertSame('2500.00', Money::sum($shares));
    }

    public function test_a_transfer_without_a_fee_prints_a_zero_share_like_the_voucher(): void
    {
        $bca = $this->localSupplier('PT Nasabah BCA', 'BCA', '5550001112');
        $invoice = $this->readyInvoice($bca, $this->finance, '1000000.00', 'INV-NOFEE-1');
        [$voucher] = $this->vouchersFor([$invoice], $this->finance);
        $this->pay($voucher, '1000000.00');

        $text = $this->text($this->adviceHtml($bca, $invoice->fresh()));

        $this->assertStringContainsString('Bank fee share (information only) : Rp 0,00', $text);
    }

    public function test_the_form_is_fixed_english_for_every_locale_and_regional_preference(): void
    {
        $invoice = $this->paidInvoice('INV-LANG-1');
        app()->setLocale('en');
        $english = $this->adviceHtml($this->supplier, $invoice);

        $this->supplier->preference()->create([
            ...config('user_preferences.defaults'),
            'locale' => 'id', 'timezone' => 'Asia/Tokyo', 'date_format' => 'iso', 'time_format' => '12h', 'number_format' => 'international',
        ]);
        $indonesian = $this->adviceHtml($this->supplier->fresh(), $invoice->fresh());

        $this->assertSame('id', app()->getLocale(), 'The request must have applied the Indonesian locale.');
        $this->assertSame($english, $indonesian);
        $this->assertStringContainsString('15 Sep 2026', $english);
        $this->assertStringNotContainsString('border-radius', $english);
        $this->assertStringNotContainsString('generated automatically', $english);
        $this->assertStringNotContainsString('head-rule', $english);
    }

    public function test_long_values_are_broken_into_lines_that_fit_their_cells(): void
    {
        $long = 'PTSUPPLIERDENGANNAMAYANGSANGATPANJANGSEKALITANPASPASISAMASEKALIUNTUKMENGUJIPEMBUNGKUSAN';
        $this->supplier = $this->localSupplier($long, 'Mandiri', '1230004567');
        $number = str_repeat('INVOICEPANJANG', 6);
        $reference = str_repeat('REFERENSI', 11);
        $invoice = $this->paidInvoice($number, '1000000.00', $reference);

        $html = $this->adviceHtml($this->supplier, $invoice);

        foreach ([$long, $number, $reference] as $value) {
            $this->assertStringNotContainsString($value, $html, 'An unbroken value would overflow its cell.');
            $this->assertStringContainsString($value, preg_replace('/\s+/', '', strip_tags($html)));
        }
    }

    public function test_the_header_counts_the_pages_when_the_advice_needs_more_than_one(): void
    {
        $invoice = $this->paidInvoice('INV-PAGES-1', '31000000.00', 'TRF-0', '1000000.00');
        $this->assertArrayNotHasKey('totalPages', $this->adviceData($this->supplier, $invoice));

        for ($i = 1; $i <= 30; $i++) {
            app(LocalInvoicePaymentService::class)->recordCorrection($invoice->payment->fresh(), [
                'amount' => '1000000.00', 'transfer_reference' => 'TRF-'.$i, 'transfer_date' => '2026-09-16', 'correction_reason' => 'Cicilan',
            ], $this->finance);
        }

        $data = $this->adviceData($this->supplier, $invoice->fresh());

        $this->assertSame(2, $data['totalPages']);
        $this->assertStringContainsString('Page 1 of 2', $this->text(view('pdf.payment-advice', $data)->render()));
    }

    /** The HTML can wrap correctly while dompdf still ignores the column widths, so measure the laid out cells. */
    public function test_the_laid_out_columns_are_as_wide_as_the_text_wrapped_for_them(): void
    {
        $invoices = [
            $this->readyInvoice($this->supplier, $this->finance, '1000000.00', 'INV-WIDE-1'),
            $this->readyInvoice($this->supplier, $this->finance, '2000000.00', 'INV-WIDE-2'),
        ];
        $vouchers = $this->vouchersFor($invoices, $this->finance);
        $this->pay($vouchers[0], '1000000.00', str_repeat('REFERENSI', 11));
        $this->pay($vouchers[1], '2000000.00');
        $data = $this->adviceData($this->supplier, $invoices[0]->fresh());

        $widths = [];
        $pdf = Pdf::loadView('pdf.payment-advice', $data)->setPaper('a4', 'portrait');
        $pdf->getDomPDF()->setCallbacks([['event' => 'end_frame', 'f' => function ($frame) use (&$widths) {
            if ($frame->get_node()->nodeName === 'td') {
                $widths[trim(preg_replace('/\s+/', '', $frame->get_node()->textContent))] = $frame->get_border_box()['w'] / FormDocument::MM;
            }
        }]]);
        $pdf->render();

        $this->assertGreaterThan(78.0, $widths[str_repeat('REFERENSI', 11)], 'The reference is wrapped for a 78 mm column.');
        $this->assertGreaterThan(130.0, $widths['INV-WIDE-2'], 'The other invoice number is wrapped for a 130 mm column.');
    }

    public function test_an_inactive_supplier_account_and_a_cancelled_group_still_render(): void
    {
        $invoice = $this->paidInvoice('INV-OLD-1');
        $this->supplier->update(['is_active' => false]);
        DB::table('payment_groups')->where('id', $invoice->voucher->payment_group_id)->update(['status' => 'CANCELLED', 'bank_fee' => 0]);

        $text = $this->text($this->adviceHtml($this->finance, $invoice->fresh(), self::FINANCE_ROUTE));

        $this->assertStringContainsString('PT Penerima Utama', $text);
        $this->assertStringContainsString('Settled in full', $text);
    }

    public function test_reading_the_advice_writes_nothing(): void
    {
        $invoice = $this->paidInvoice('INV-RO-1', '1000000.00', 'TRF-RO', '1000050.00');
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $this->actingAs($this->supplier)->get(route(self::SUPPLIER_ROUTE, $invoice))->assertOk();
        $this->actingAs($this->finance)->get(route(self::FINANCE_ROUTE, $invoice))->assertOk();

        $this->assertSame([], $writes);
    }

    public function test_the_number_of_queries_does_not_grow_with_the_invoices_in_the_transfer(): void
    {
        $count = function (int $size, string $prefix): int {
            $supplier = $this->localSupplier('PT '.$prefix);
            $invoices = [];
            for ($i = 1; $i <= $size; $i++) {
                $invoices[] = $this->readyInvoice($supplier, $this->finance, '1000000.00', $prefix.'-'.$i);
            }
            $vouchers = $this->vouchersFor($invoices, $this->finance);
            $this->pay($vouchers[0], '1000000.00');

            $this->actingAs($supplier->fresh());
            // One request first: per-process lookups (maintenance state) must not count for either size.
            $this->get(route(self::SUPPLIER_ROUTE, $invoices[0]->fresh()))->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route(self::SUPPLIER_ROUTE, $invoices[0]->fresh()))->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->assertSame($count(2, 'INV-Q2'), $count(8, 'INV-Q8'));
    }

    // ── Buttons ─────────────────────────────────────────────────────────

    public function test_invoice_pages_offer_the_advice_only_when_it_exists_and_the_reader_has_a_route(): void
    {
        $paid = $this->paidInvoice('INV-BTN-1');
        $unpaid = $this->readyInvoice($this->supplier, $this->finance, '1000000.00', 'INV-BTN-2');
        $this->vouchersFor([$unpaid], $this->finance);
        $legacy = $this->legacyPaidInvoice('INV-BTN-3');
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $accounting = User::factory()->create(['role' => 'accounting']);

        $pages = [
            [$this->supplier, 'local-supplier.invoices.show', self::SUPPLIER_ROUTE, 'local-supplier.invoices.index'],
            [$this->finance, 'finance.invoices.show', self::FINANCE_ROUTE, 'finance.invoices.index'],
            [$purchasing, 'purchasing.local-invoices.show', self::FINANCE_ROUTE, 'purchasing.local-vendors.index'],
        ];
        foreach ($pages as [$actor, $page, $advice, $backRoute]) {
            $html = $this->actingAs($actor)->get(route($page, $paid))->assertOk()
                ->assertSee('href="'.route($advice, $paid).'"', false)
                ->assertSee('Payment Advice')
                ->getContent();
            $toolbarStart = strpos($html, 'data-command-group="process"');
            $this->assertNotFalse($toolbarStart, "Process toolbar group missing on {$page}.");
            $toolbarSlice = substr($html, $toolbarStart, 4000);
            $backPos = strpos($toolbarSlice, 'href="'.route($backRoute).'"');
            $advicePos = strpos($toolbarSlice, 'href="'.route($advice, $paid).'"');
            $this->assertNotFalse($backPos, "Inline Back missing on {$page}.");
            $this->assertNotFalse($advicePos, "Inline Payment Advice missing on {$page}.");
            $this->assertLessThan($advicePos, $backPos, "Back must precede inline Payment Advice on {$page}.");
            foreach ([$unpaid, $legacy] as $without) {
                $this->actingAs($actor)->get(route($page, $without))->assertOk()->assertDontSee('payment-advice');
            }
        }

        $this->actingAs($accounting)->get(route('accounting.invoices.show', $paid))->assertOk()->assertDontSee('payment-advice');
    }

    public function test_the_finance_transfer_page_offers_the_advice(): void
    {
        $invoice = $this->paidInvoice('INV-TRF-1');
        $transfer = $invoice->payment->transfers->first();

        $this->actingAs($this->finance)->get(route('finance.invoices.transfers.show', [$invoice, $transfer]))->assertOk()
            ->assertSee('href="'.PortalPath::routePath(self::FINANCE_ROUTE, $invoice).'"', false);
        $this->actingAs($this->supplier)->get(route('local-supplier.invoices.transfers.show', [$invoice, $transfer]))->assertOk()
            ->assertDontSee('payment-advice');
    }

    // ── Transfer type label (finding 3) ─────────────────────────────────

    public function test_a_primary_transfer_is_not_labelled_as_a_correction(): void
    {
        $invoice = $this->paidInvoice('INV-TYPE-1', '1000000.00', 'TRF-TYPE', '400000.00');
        app(LocalInvoicePaymentService::class)->recordCorrection($invoice->payment, [
            'amount' => '600000.00', 'transfer_reference' => 'TRF-FIX', 'transfer_date' => '2026-09-16', 'correction_reason' => 'Sisa',
        ], $this->finance);
        $transfers = $invoice->payment->transfers()->orderBy('sequence_no')->get();

        $grid = FinanceDetailLocalGrids::invoicePaymentTransfers($transfers, app(RegionalDisplayFormatter::class));
        $this->assertSame(
            [__('local_invoice.labels.primary_transfer'), __('local_invoice.labels.correction_transfer')],
            array_map(fn (array $row) => $row['cells']['transfer_type']['label'], $grid['rows'])
        );
        $this->assertSame(['info', 'warning'], array_map(fn (array $row) => $row['cells']['transfer_type']['tone'], $grid['rows']));

        $primary = $transfers->firstWhere('transfer_type', LocalInvoicePaymentTransfer::TYPE_PRIMARY);
        $this->actingAs($this->finance)->get(route('finance.invoices.transfers.show', [$invoice, $primary]))->assertOk()
            ->assertSee(__('local_invoice.labels.primary_transfer'))
            ->assertDontSee(__('local_invoice.labels.correction_transfer'));
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    private function paidInvoice(string $number, string $amount = '1000000.00', ?string $reference = null, ?string $transferred = null): LocalInvoice
    {
        $invoice = $this->readyInvoice($this->supplier, $this->finance, $amount, $number);
        [$voucher] = $this->vouchersFor([$invoice], $this->finance);
        $this->pay($voucher, $transferred ?? $amount, $reference);

        return $invoice->fresh();
    }

    private function pay(LocalInvoiceVoucher $voucher, string $amount, ?string $reference = null): LocalInvoicePayment
    {
        return app(LocalInvoicePaymentService::class)->recordPrimary($voucher, [
            'amount' => $amount,
            'transfer_reference' => $reference ?? 'TRF-'.$voucher->id,
            'transfer_date' => '2026-09-15',
            'correction_reason' => 'Dibayar sebagian',
        ], $this->finance);
    }

    /** Paid through the pre-settlement DRP path: no voucher and no settlement row. */
    private function legacyPaidInvoice(string $number): LocalInvoice
    {
        $invoice = $this->readyInvoice($this->supplier, $this->finance, '1000000.00', $number);
        $invoice->update(['status' => LocalInvoice::STATUS_PAID, 'paid_at' => now()]);

        return $invoice->fresh();
    }

    /** The HTML handed to dompdf, rendered from the data the route really passed. */
    private function adviceHtml(User $actor, LocalInvoice $invoice, string $route = self::SUPPLIER_ROUTE): string
    {
        return view('pdf.payment-advice', $this->adviceData($actor, $invoice, $route))->render();
    }

    private function adviceData(User $actor, LocalInvoice $invoice, string $route = self::SUPPLIER_ROUTE): array
    {
        $data = null;
        View::composer('pdf.payment-advice', function ($view) use (&$data) {
            $data = $view->getData();
        });
        $this->actingAs($actor)->get(route($route, $invoice))->assertOk();
        $this->assertNotNull($data, 'The route must render pdf.payment-advice.');

        return $data;
    }

    private function text(string $html): string
    {
        $body = preg_replace('/<style\b.*?<\/style>/s', '', $html);

        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($body))));
    }
}
