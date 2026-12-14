<?php

namespace Tests\Feature\Grid;

use App\Models\LocalInvoice;
use App\Models\PaymentBatch;
use App\Models\Supplier;
use App\Models\SupplierScope;
use App\Models\User;
use App\Services\SupplierAudit\SupplierAuditAssignmentService;
use App\Services\SupplierAudit\SupplierAuditInvoiceGate;
use App\Support\BusinessTime;
use App\Support\ServerTabsResponse;
use Database\Seeders\SupplierAuditTemplateSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * PR-6 of the Grid-First Workspace Contract: DRP family (D10), Workbench pages (D9) and the
 * local-invoices `gridMode` split. Markup is checked through the rendered DOM, behaviour through
 * the grid-data endpoints, so the tests stay valid when copy or classes change.
 */
class GridFirstPR6PagesTest extends TestCase
{
    use RefreshDatabase;

    private User $finance;

    private User $purchasing;

    protected function setUp(): void
    {
        parent::setUp();

        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function gridConfigs(DOMXPath $xpath): array
    {
        $configs = [];
        foreach ($xpath->query('//script[@data-adasi-grid-config]') as $script) {
            $decoded = json_decode($script->textContent ?: '', true);
            if (is_array($decoded)) {
                $configs[(string) ($decoded['id'] ?? count($configs))] = $decoded;
            }
        }

        return $configs;
    }

    private function assertSingleH1(DOMXPath $xpath): void
    {
        $this->assertSame(1, $xpath->query('//h1')->length, 'Expected a single <h1> per page.');
        $this->assertSame(0, $xpath->query('//*[contains(@class, "ui-page-header")]')->length, 'Expected no legacy page-header.');
    }

    private function makeLocalSupplier(string $companyName = 'PT Lokal Enam'): User
    {
        $user = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $user->supplierScopes()->delete();
        SupplierScope::create(['supplier_id' => $user->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $user->id,
            'company_name' => $companyName,
            'address' => 'Bekasi',
            'phone' => '021-5550101',
            'npwp' => '01.234.567.8-901.000',
            'category' => 'Barang',
            'vendor_category' => 'Barang',
            'is_pkp' => true,
            'payment_term_days' => 30,
        ]);

        return $user->fresh();
    }

    private function seedDrpBatches(): void
    {
        PaymentBatch::create([
            'batch_number' => 'DRP-SUP-DRAFT',
            'batch_type' => PaymentBatch::TYPE_SUPPLIER,
            'status' => PaymentBatch::STATUS_DRAFT,
            'total_subtotal' => 1000000,
            'total_bank_fee' => 0,
            'total_net_amount' => 1000000,
            'created_by' => $this->finance->id,
        ]);
        PaymentBatch::create([
            'batch_number' => 'DRP-GA-FIN',
            'batch_type' => PaymentBatch::TYPE_GA,
            'status' => PaymentBatch::STATUS_FINALIZED,
            'total_subtotal' => 2000000,
            'total_bank_fee' => 0,
            'total_net_amount' => 1995000,
            'created_by' => $this->finance->id,
            'finalized_at' => now(),
            'finalized_by' => $this->finance->id,
        ]);
        PaymentBatch::create([
            'batch_number' => 'DRP-SUP-PAID',
            'batch_type' => PaymentBatch::TYPE_SUPPLIER,
            'status' => PaymentBatch::STATUS_PAID,
            'total_subtotal' => 3000000,
            'total_bank_fee' => 0,
            'total_net_amount' => 3000000,
            'created_by' => $this->finance->id,
            'paid_at' => now(),
        ]);
    }

    /**
     * The open-refund alert only counts `status = OPEN`; the payment chain behind a real refund is
     * covered by FinanceDrpPaidTest, so foreign keys are bypassed for this single count fixture.
     */
    private function insertOpenOverpaymentRefund(): void
    {
        Schema::disableForeignKeyConstraints();
        try {
            DB::table('supplier_overpayment_refunds')->insert([
                'local_invoice_payment_id' => 990001,
                'local_invoice_id' => 990001,
                'supplier_id' => $this->finance->id,
                'overpayment_amount' => '250000.00',
                'status' => 'OPEN',
                'created_by' => $this->finance->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    public function test_finance_drp_paid_is_grid_first_with_status_tabs_and_conditional_overpayment_alert(): void
    {
        $this->seedDrpBatches();

        $html = $this->actingAs($this->finance)
            ->get(route('finance.drp.paid.index', ['tab' => 'all', 'type' => 'GA', 'date_from' => '2026-01-01', 'overpayment_status' => 'open']))
            ->assertOk()
            ->getContent();
        $xpath = $this->xpath($html);

        $this->assertSingleH1($xpath);
        $this->assertSame(0, $xpath->query('//*[contains(@class, "ui-metric-card")]')->length, 'D10 removes metric cards.');
        $this->assertSame(0, $xpath->query('//*[@data-adasi-filter-bar]')->length);
        $this->assertSame(0, $xpath->query('//select[@name="type"]')->length, 'D10 removes the All Types select.');

        // Status tabs: server nav with counts and aria-current on the active link.
        $this->assertSame(1, $xpath->query('//nav[@aria-label][@data-server-tabs-nav]')->length);
        $this->assertSame(3, $xpath->query('//nav[@data-server-tabs-nav]//a[@data-server-tab]')->length);
        $this->assertSame(1, $xpath->query('//nav[@data-server-tabs-nav]//a[@aria-current="page"][@data-tab-name="all"]')->length);
        foreach (['unpaid', 'paid', 'all'] as $tabKey) {
            $this->assertSame(1, $xpath->query('//*[@data-tab-count="'.$tabKey.'"]')->length);
        }

        $config = $this->gridConfigs($xpath)['drpPaidGrid'];
        $this->assertSame(['batch_type' => ['op' => 'eq', 'val' => 'GA']], $config['initialFilters']);
        $createdColumn = collect($config['columns'])->firstWhere('field', 'created_at');
        $this->assertNotNull($createdColumn, 'D10 adds the Created column.');
        $this->assertSame('date', $createdColumn['type']);
        $this->assertSame('date', $createdColumn['filter']);

        $grid = '//section[@id="drpPaidGrid"]';
        $this->assertSame(1, $xpath->query($grid.'//*[@data-adasi-grid-scope-chip="date_from"]')->length);
        $this->assertSame(1, $xpath->query($grid.'//*[@data-adasi-grid-scope-chip="overpayment_status"]')->length);
        $this->assertSame(1, $xpath->query($grid.'//*[@data-adasi-grid-find-input][@name="q"]')->length);
        foreach ([route('finance.dashboard'), route('finance.drp.supplier'), route('finance.drp.ga'), route('finance.overpayments.index')] as $href) {
            $this->assertSame(1, $xpath->query($grid.'//*[@data-adasi-grid-commands]//a[@href="'.$href.'"]')->length, "Missing reference [$href].");
        }
        $this->assertSame(1, $xpath->query($grid.'//*[@data-adasi-grid-bulk-bar]//*[@id="btnExportTransferPaid"]')->length);
        $this->assertSame(0, $xpath->query($grid.'//*[@id="drpPaidDynamicModals"]')->length, 'Dialogs stay outside the grid section.');
        $this->assertSame(1, $xpath->query('//*[@id="drpPaidDynamicModals"]')->length);

        // No open refund: no alert at all.
        $this->assertSame(0, $xpath->query('//*[@data-overpayment-alert]')->length);

        $this->insertOpenOverpaymentRefund();
        $alertXpath = $this->xpath($this->actingAs($this->finance)->get(route('finance.drp.paid.index'))->assertOk()->getContent());
        $alert = $alertXpath->query('//*[@data-overpayment-alert]');
        $this->assertSame(1, $alert->length);
        $this->assertSame('status', $alert->item(0)->attributes->getNamedItem('role')?->nodeValue);
        $this->assertSame(0, $alertXpath->query('//section[@data-adasi-ag-grid]//*[@data-overpayment-alert]')->length);
        $this->assertSame(1, $alertXpath->query('//*[@data-overpayment-alert]//a[contains(@href, "overpayment_status=open")]')->length);
        // The References badge is visual; its sr-only sentence carries the count once.
        $this->assertSame(1, $alertXpath->query('//*[@data-overpayment-count][@aria-hidden="true"]')->length);
    }

    public function test_drp_paid_pinned_totals_follow_qbe_batch_type_and_created_filters(): void
    {
        $this->seedDrpBatches();

        $all = $this->actingAs($this->finance)
            ->getJson(route('finance.drp.paid.grid-data', ['tab' => 'all']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 3);
        $this->assertSame('5995000.00', $all->json('totals.total_net_amount.raw'));

        $gaOnly = $this->actingAs($this->finance)
            ->getJson(route('finance.drp.paid.grid-data', [
                'tab' => 'all',
                'filters' => ['batch_type' => ['op' => 'eq', 'val' => 'GA']],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);
        $this->assertSame('1995000.00', $gaOnly->json('totals.total_net_amount.raw'));

        $supplierOnly = $this->actingAs($this->finance)
            ->getJson(route('finance.drp.paid.grid-data', [
                'tab' => 'all',
                'filters' => ['batch_type' => ['op' => 'eq', 'val' => 'SUPPLIER']],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 2);
        $this->assertSame('4000000.00', $supplierOnly->json('totals.total_net_amount.raw'));

        // The Created column filters in the business calendar; a future window empties grid and totals.
        $future = BusinessTime::today()->addYear()->toDateString();
        $this->actingAs($this->finance)
            ->getJson(route('finance.drp.paid.grid-data', [
                'tab' => 'all',
                'filters' => ['created_at' => ['op' => 'gte', 'val' => $future]],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 0)
            ->assertJsonPath('totals', []);

        // Purchasing reads the same dataset read-only.
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.drp.paid.grid-data', [
                'tab' => 'all',
                'filters' => ['batch_type' => ['op' => 'eq', 'val' => 'GA']],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('totals.total_net_amount.raw', '1995000.00');
    }

    public function test_drp_paid_rejects_array_and_unknown_query_values(): void
    {
        foreach ([
            ['tab' => ['all']],
            ['tab' => 'bogus'],
            ['type' => ['GA']],
            ['type' => 'EVERYTHING'],
            ['q' => ['x']],
            ['overpayment_status' => ['open']],
            ['overpayment_status' => 'bogus'],
            ['date_from' => ['2026-01-01']],
            ['date_from' => '2026-02-01', 'date_to' => '2026-01-01'],
        ] as $query) {
            $this->actingAs($this->finance)->getJson(route('finance.drp.paid.index', $query))->assertStatus(422);
            $this->actingAs($this->finance)->getJson(route('finance.drp.paid.grid-data', $query))->assertStatus(422);
            $this->actingAs($this->purchasing)->getJson(route('purchasing.drp.paid.index', $query))->assertStatus(422);
        }

        // Enum values match case-insensitively, like the extractor, so older links keep working.
        $legacyCase = ['tab' => 'PAID', 'type' => 'supplier', 'overpayment_status' => 'OPEN'];
        $this->actingAs($this->finance)->get(route('finance.drp.paid.index', $legacyCase))->assertOk();
        $this->actingAs($this->finance)->getJson(route('finance.drp.paid.grid-data', $legacyCase))->assertOk();
        $this->actingAs($this->purchasing)->get(route('purchasing.drp.paid.index', $legacyCase))->assertOk();

        // A server-tabs fragment carries the refreshed nav; markup in q never reaches it unescaped.
        $fragment = $this->actingAs($this->finance)
            ->withHeaders([ServerTabsResponse::HEADER => '1', 'Accept' => 'application/json'])
            ->getJson(route('finance.drp.paid.index', ['tab' => 'paid', 'q' => '<b>x</b>']))
            ->assertOk()
            ->assertJsonPath('tab', 'paid');
        $this->assertStringContainsString('data-tab-count="paid"', (string) $fragment->json('nav'));
        $this->assertStringNotContainsString('<b>x</b>', (string) $fragment->json('nav'));
        $this->assertStringNotContainsString('<b>x</b>', (string) $fragment->json('html'));
    }

    public function test_purchasing_drp_pages_are_read_only_grid_first(): void
    {
        $this->seedDrpBatches();

        $paid = $this->xpath($this->actingAs($this->purchasing)->get(route('purchasing.drp.paid.index', ['tab' => 'all']))->assertOk()->getContent());
        $this->assertSingleH1($paid);
        $this->assertSame(0, $paid->query('//*[contains(@class, "ui-metric-card")]')->length);
        $this->assertSame(1, $paid->query('//nav[@data-server-tabs-nav]//a[@aria-current="page"]')->length);
        $this->assertTrue($this->gridConfigs($paid)['purchasingDrpPaidGrid']['selectable']);
        $this->assertSame(0, $paid->query('//*[@id="btnExportTransferPaid"]')->length);
        $this->assertSame(0, $paid->query('//form[translate(@method, "post", "POST")="POST"][contains(@action, "/drp")]')->length);

        foreach ([
            ['purchasing.drp.supplier', 'purchasingDrpSupplierGrid', 'purchasing.drp.ga'],
            ['purchasing.drp.ga', 'purchasingDrpGaGrid', 'purchasing.drp.supplier'],
        ] as [$routeName, $gridId, $siblingRoute]) {
            $xpath = $this->xpath($this->actingAs($this->purchasing)->get(route($routeName))->assertOk()->getContent());
            $this->assertSingleH1($xpath);
            $grid = '//section[@id="'.$gridId.'"]';
            $this->assertSame(1, $xpath->query($grid.'[@data-grid-command-bar]')->length);
            // Read-only and alone on the page: `auto` lets the client open the records window with universal checkboxes.
            $this->assertSame(1, $xpath->query($grid.'[@data-grid-mode="auto"]')->length);
            $this->assertTrue($this->gridConfigs($xpath)[$gridId]['selectable']);
            $this->assertSame(0, $xpath->query($grid.'//*[@data-adasi-grid-create]')->length);
            foreach ([$siblingRoute, 'purchasing.drp.paid.index'] as $referenceRoute) {
                $path = (string) parse_url(route($referenceRoute), PHP_URL_PATH);
                $this->assertSame(1, $xpath->query($grid.'//*[@data-adasi-grid-commands]//a[contains(@href, "'.$path.'")]')->length, "Missing reference [$referenceRoute].");
            }
            $this->assertSame(0, $xpath->query('//form[translate(@method, "post", "POST")="POST"][contains(@action, "/drp")]')->length);
            if ($routeName === 'purchasing.drp.ga') {
                // The read-only info alert stays, above the grid.
                $readOnly = __('finance.copy_review.ga_read_only');
                $this->assertSame(1, $xpath->query('//*[contains(normalize-space(.), "'.$readOnly.'")][not(*[contains(normalize-space(.), "'.$readOnly.'")])]')->length);
                $this->assertSame(0, $xpath->query($grid.'//*[contains(normalize-space(.), "'.$readOnly.'")]')->length);
            }
        }
    }

    public function test_finance_drp_supplier_and_ga_candidate_criteria_land_in_qbe_and_chips(): void
    {
        $supplier = $this->makeLocalSupplier();

        $xpath = $this->xpath($this->actingAs($this->finance)->get(route('finance.drp.supplier', [
            'due_date_from' => '2026-11-01',
            'due_date_to' => '2026-11-30',
            'verification_date_to' => '2026-10-31',
            'supplier_id' => $supplier->hash,
        ]))->assertOk()->getContent());
        $this->assertSingleH1($xpath);
        $this->assertSame(0, $xpath->query('//*[@data-adasi-filter-bar]')->length);
        $this->assertSame([
            'due_date' => ['op' => 'between', 'val' => '2026-11-01', 'val_to' => '2026-11-30'],
            'verification_date' => ['op' => 'lte', 'val' => '2026-10-31'],
        ], $this->gridConfigs($xpath)['drpSupplierCandidateGrid']['initialFilters']);
        $this->assertSame(1, $xpath->query('//section[@id="drpSupplierCandidateGrid"]//*[@data-adasi-grid-scope-chip="supplier_id"]')->length);
        $this->assertSame(1, $xpath->query('//section[@id="drpSupplierBatchGrid"]//*[@data-adasi-grid-bulk-bar]//*[@id="btnExportTransfer"]')->length);
        $this->assertSame(1, $xpath->query('//section[@id="drpSupplierCandidateGrid"]//*[@data-adasi-grid-commands]//a[@href="'.route('finance.drp.ga').'"]')->length);

        // Hashid boundary: raw integers, garbage and out-of-scope users are 404, never a silent widen.
        $importOnly = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        foreach ([(string) $supplier->id, 'not-a-hash', $importOnly->hash, $this->finance->hash] as $bad) {
            $this->actingAs($this->finance)->get(route('finance.drp.supplier', ['supplier_id' => $bad]))->assertNotFound();
        }

        $ga = $this->xpath($this->actingAs($this->finance)->get(route('finance.drp.ga', ['claim_type' => 'Business Travel', 'q' => 'Budi']))->assertOk()->getContent());
        $this->assertSingleH1($ga);
        $gaConfig = $this->gridConfigs($ga)['drpGaCandidateGrid'];
        $this->assertSame(['claim_type' => ['op' => 'eq', 'val' => 'Business Travel']], $gaConfig['initialFilters']);
        $this->assertSame('Budi', $gaConfig['initialSearch']);
        $this->assertSame(1, $ga->query('//section[@id="drpGaCandidateGrid"]//*[@data-adasi-grid-find-input][@name="q"]')->length);
        $this->assertSame(1, $ga->query('//section[@id="drpGaBatchGrid"]//*[@data-adasi-grid-bulk-bar]//*[@id="btnExportTransferClaim"]')->length);

        $this->actingAs($this->finance)->getJson(route('finance.drp.ga', ['claim_type' => ['Business Travel']]))->assertStatus(422);
        $this->actingAs($this->finance)->getJson(route('finance.drp.ga', ['claim_type' => 'Nope']))->assertStatus(422);
        $this->actingAs($this->finance)->getJson(route('finance.drp.ga.candidates.grid-data', ['q' => ['x']]))->assertStatus(422);
    }

    public function test_consolidate_awards_workbench_moves_filters_into_the_command_bar(): void
    {
        $supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'name' => 'PT Impor Enam']);

        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.consolidate-awards', ['search' => 'REQ/12', 'supplier_id' => $supplier->hash, 'currency' => 'USD']))
            ->assertOk()
            ->getContent();
        $xpath = $this->xpath($html);

        $this->assertSingleH1($xpath);
        $this->assertSame(0, $xpath->query('//*[@data-adasi-filter-bar]')->length);
        $config = $this->gridConfigs($xpath)['consolidateAwardsGrid'];
        $this->assertSame('detail', $config['drillAction']);
        $this->assertTrue($config['demotePrimaryLink']);
        $this->assertSame('REQ/12', $config['initialSearch']);
        $this->assertNull($config['filterBarSelector']);

        $grid = '//section[@id="consolidateAwardsGrid"]';
        $this->assertSame(1, $xpath->query($grid.'//*[@data-adasi-grid-find-input][@name="search"]')->length);
        $this->assertSame(1, $xpath->query($grid.'//*[@data-adasi-grid-scope-chip="supplier_id"]')->length);
        $this->assertSame(1, $xpath->query($grid.'//*[@data-adasi-grid-scope-chip="currency"]')->length);
        $poPath = (string) parse_url(route('purchasing.purchase-orders.index'), PHP_URL_PATH);
        $this->assertSame(1, $xpath->query($grid.'//*[@data-adasi-grid-commands]//a[contains(@href, "'.$poPath.'")]')->length);
        // Workbench pieces the selection script depends on stay intact.
        $this->assertSame(1, $xpath->query($grid.'//*[@data-consolidate-selected-weight]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="mixedLogisticsWarning"]')->length);
        $this->assertSame(1, $xpath->query('//form[@id="awardConsolidationForm"]')->length);
        $this->assertSame(0, $xpath->query($grid.'//form[@id="awardConsolidationForm"]')->length);

        foreach ([(string) $supplier->id, 'not-a-hash', $this->purchasing->hash] as $bad) {
            $this->actingAs($this->purchasing)->get(route('purchasing.purchase-orders.consolidate-awards', ['supplier_id' => $bad]))->assertNotFound();
            $this->actingAs($this->purchasing)->getJson(route('purchasing.purchase-orders.consolidate-awards.grid-data', ['supplier_id' => $bad]))->assertNotFound();
        }
        foreach ([['currency' => ['USD']], ['currency' => 'XYZ'], ['search' => ['x']], ['supplier_id' => [$supplier->hash]]] as $query) {
            $this->actingAs($this->purchasing)->getJson(route('purchasing.purchase-orders.consolidate-awards', $query))->assertStatus(422);
        }
    }

    public function test_local_supplier_invoices_migrate_fully_to_grid_find_qbe_and_chips(): void
    {
        $supplier = $this->makeLocalSupplier();

        $html = $this->actingAs($supplier)
            ->get(route('local-supplier.invoices.index', [
                'q' => 'INV-6',
                'status' => LocalInvoice::STATUS_UNDER_VERIFICATION,
                'from' => '2026-10-01',
                'to' => '2026-10-31',
                'due_from' => '2026-11-01',
                'overpayment_status' => 'OPEN',
            ]))
            ->assertOk()
            ->getContent();
        $xpath = $this->xpath($html);

        $this->assertSingleH1($xpath);
        $this->assertSame(0, $xpath->query('//*[@id="invoiceFilterForm"]')->length, 'Supplier page drops the external filter bar.');
        $config = $this->gridConfigs($xpath)['localSupplierInvoicesGrid'];
        $this->assertNull($config['filterBarSelector']);
        $this->assertSame('INV-6', $config['initialSearch']);
        $this->assertSame([
            'status' => ['op' => 'eq', 'val' => LocalInvoice::STATUS_UNDER_VERIFICATION],
            'submitted_at' => ['op' => 'between', 'val' => '2026-10-01', 'val_to' => '2026-10-31'],
        ], $config['initialFilters']);

        $grid = '//section[@id="localSupplierInvoicesGrid"]';
        $this->assertSame(1, $xpath->query($grid.'//*[@data-adasi-grid-find-input][@name="q"]')->length);
        $this->assertSame(1, $xpath->query($grid.'//*[@data-adasi-grid-scope-chip="due_from"]')->length);
        $this->assertSame(1, $xpath->query($grid.'//input[@data-adasi-grid-scope-input][@name="overpayment_status"][@value="open"]')->length);
        $this->assertSame(1, $xpath->query($grid.'//*[@data-adasi-grid-commands]//a[@href="'.route('local-supplier.dashboard').'"]')->length);

        // + New: a link whose accessible name contains the visible label (WCAG 2.5.3).
        $create = $xpath->query($grid.'//*[@data-adasi-grid-commands]//a[@data-adasi-grid-create][@href="'.route('local-supplier.invoices.create').'"]');
        $this->assertSame(1, $create->length);
        $visible = trim(preg_replace('/\s+/', ' ', $create->item(0)->textContent ?? '') ?? '');
        $accessible = (string) $create->item(0)->attributes->getNamedItem('aria-label')?->nodeValue;
        $this->assertNotSame('', $visible);
        $this->assertStringContainsStringIgnoringCase($visible, $accessible);

        foreach ([['status' => ['X']], ['status' => 'NOPE'], ['q' => ['x']], ['overpayment_status' => ['open']], ['from' => '2026-13-40']] as $query) {
            $this->actingAs($supplier)->getJson(route('local-supplier.invoices.index', $query))->assertStatus(422);
            $this->actingAs($supplier)->getJson(route('local-supplier.invoices.grid-data', $query))->assertStatus(422);
        }

        // Audit block: alert in the page-title status slot, + New becomes aria-disabled with a tooltip.
        $this->seed(SupplierAuditTemplateSeeder::class);
        app(SupplierAuditAssignmentService::class)->assign($this->purchasing, [$supplier->id], '2026-Q4', BusinessTime::today()->subDays(2)->toDateString());
        app(SupplierAuditInvoiceGate::class)->forget();

        $blockedHtml = $this->actingAs($supplier)->get(route('local-supplier.invoices.index'))->assertOk()->getContent();
        $blocked = $this->xpath($blockedHtml);
        $this->assertSame(1, $blocked->query('//*[@data-supplier-audit-invoice-block]')->length);
        $this->assertSame(0, $blocked->query('//section[@data-adasi-ag-grid]//*[@data-supplier-audit-invoice-block]')->length);
        $this->assertSame(1, $blocked->query($grid.'//button[@data-adasi-grid-create][@aria-disabled="true"][@data-ui-tooltip]')->length);
        // The reason is a persistent description, not only a hover tooltip.
        $this->assertSame(1, $blocked->query($grid.'//button[@data-adasi-grid-create][@aria-describedby="supplierAuditInvoiceBlockMessage"]')->length);
        $this->assertSame(1, $blocked->query('//*[@data-supplier-audit-invoice-block]//p[@id="supplierAuditInvoiceBlockMessage"]')->length);
        $this->assertStringNotContainsString('href="'.route('local-supplier.invoices.create').'"', $blockedHtml);
    }

    public function test_staff_invoice_pages_keep_the_filter_bar_and_gain_command_bar_references(): void
    {
        $supplier = $this->makeLocalSupplier();
        LocalInvoice::create([
            'supplier_id' => $supplier->id,
            'submission_number' => 'SUB/12/2026/PR6',
            'invoice_number' => 'INV-PR6-001',
            'invoice_date' => '2026-10-14',
            'po_source' => 'MANUAL',
            'po_number' => 'PO-PR6',
            'currency' => 'IDR',
            'invoice_amount' => '1000000.00',
            'tax_amount' => '110000.00',
            'payment_term_days_snapshot' => 30,
            'status' => LocalInvoice::STATUS_PAID,
            'submitted_at' => Carbon::parse('2026-10-14 02:00:00', 'UTC'),
            'due_date' => '2026-11-13',
            'revision_number' => 1,
        ]);

        $finance = $this->xpath($this->actingAs($this->finance)->get(route('finance.invoices.index', ['overdue' => '1']))->assertOk()->getContent());
        $this->assertSingleH1($finance);
        $this->assertSame(1, $finance->query('//*[@id="invoiceFilterForm"]')->length, 'overdue has no QBE column or chip yet: the filter bar stays (Wave E).');
        $financeConfig = array_values($this->gridConfigs($finance))[0];
        $this->assertSame('#invoiceFilterForm', $financeConfig['filterBarSelector']);
        $this->assertSame(0, $finance->query('//*[@data-adasi-grid-find-input]')->length, 'One global search: the filter bar owns q.');
        foreach ([route('finance.dashboard'), route('finance.drp.supplier')] as $href) {
            $this->assertSame(1, $finance->query('//section[@data-adasi-ag-grid]//*[@data-adasi-grid-commands]//a[@href="'.$href.'"]')->length, "Missing reference [$href].");
        }

        $tab = $this->actingAs($this->finance)
            ->withHeaders([ServerTabsResponse::HEADER => '1', 'Accept' => 'application/json'])
            ->getJson(route('finance.master-invoices', ['payment_status' => 'PAID']))
            ->assertOk()
            ->assertJsonPath('tab', 'PAID');
        $fragment = $this->xpath('<div>'.(string) $tab->json('html').'</div>');
        $this->assertSame(1, $fragment->query('//section[@data-adasi-ag-grid]//*[@data-export-menu-for="finance.local-invoices"]')->length);
        $this->assertSame(1, $fragment->query('//*[@data-advanced-export][@data-export-key="finance.local-invoices"]')->length);
        $this->assertSame(0, $fragment->query('//section[@data-adasi-ag-grid]//*[@data-advanced-export]')->length, 'Export dialog stays outside the grid section.');
        $this->assertSame(1, $fragment->query('//input[@id="invoice-payment-status"][@name="payment_status"][@value="PAID"]')->length);
        $this->assertSame(['payment_status' => 'PAID'], array_values($this->gridConfigs($fragment))[0]['initialExtraParams']);

        $this->flushHeaders(); // withHeaders() persists on the test case; the full page must not ask for a fragment.
        $masterPage = $this->xpath($this->actingAs($this->finance)->get(route('finance.master-invoices'))->assertOk()->getContent());
        $this->assertSingleH1($masterPage);
        $this->assertSame(1, $masterPage->query('//*[@data-advanced-export]')->length, 'One export dialog per page, inside the swapped fragment.');

        // Callers that never opted in keep the legacy table: the supplier dashboard renders no invoice grid.
        $dashboard = $this->actingAs($supplier)->get(route('local-supplier.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="localSupplierInvoicesGrid"', $dashboard);
    }
}
