<?php

namespace Tests\Feature\PaymentVoucher;

use App\Exports\PaymentVouchersExport;
use App\Models\ExportJob;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Support\Export\ExportDefinitions;
use App\Support\Export\ExportOptions;
use App\Support\Maintenance\MaintenanceModuleRegistry;
use App\Support\Maintenance\RouteClassification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PaymentVoucherExportTest extends TestCase
{
    use RefreshDatabase;

    public static function audiences(): array
    {
        return [
            'finance' => ['finance', 'finance.payment-vouchers', 'finance.payment-vouchers.export', 'finance.payment-vouchers.index'],
            'purchasing' => ['purchasing', 'purchasing.payment-vouchers', 'purchasing.payment-vouchers.export', 'purchasing.payment-vouchers.index'],
            'ga' => ['ga', 'ga.payment-vouchers', 'ga.payment-vouchers.export', 'ga.payment-vouchers.index'],
        ];
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function voucher(User $creator, array $overrides = []): PaymentVoucher
    {
        static $sequence = 0;
        $sequence++;

        return PaymentVoucher::create(array_merge([
            'voucher_number' => 'PV/TEST/'.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT),
            'voucher_date' => '2026-11-15',
            'source_department' => PaymentVoucher::DEPT_FINANCE,
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_MANUAL,
            'payee_name_snapshot' => 'PT Contoh '.$sequence,
            'bank_name_snapshot' => 'BANK BCA',
            'bank_account_snapshot' => '8881234567',
            'reference_number' => 'REF-'.$sequence,
            'description' => 'Pembayaran contoh '.$sequence,
            'dpp_amount' => '1500000.00',
            'ppn_amount' => '165000.00',
            'pph_amount' => '30000.00',
            'bank_fee' => '0.00',
            'net_amount' => '1635000.00',
            'terbilang_snapshot' => 'satu juta enam ratus tiga puluh lima ribu rupiah',
            'created_by' => $creator->id,
            'issued_at' => now(),
        ], $overrides));
    }

    #[DataProvider('audiences')]
    public function test_each_audience_gets_catalog_and_dispatches_with_its_own_key(string $role, string $key, string $route): void
    {
        Queue::fake();
        $actor = $this->user($role);
        $this->voucher($actor);
        $this->actingAs($actor);

        $this->getJson(route('exports.definitions.show', $key))
            ->assertOk()
            ->assertJsonPath('supports_columns', true)
            ->assertJsonFragment(['key' => 'voucher_number', 'required' => true]);

        $this->postJson(route($route), ['options' => ['columns' => ['voucher_number', 'net_amount'], 'format' => 'csv']])
            ->assertAccepted();

        $record = ExportJob::sole();
        $this->assertSame(PaymentVouchersExport::class, $record->export_class);
        $this->assertSame($role, $record->export_options['audience']);
        $this->assertSame(['voucher_number', 'net_amount'], $record->export_options['columns']);
        $this->assertSame($actor->id, $record->export_args[0]);
    }

    #[DataProvider('audiences')]
    public function test_quick_export_without_options_uses_default_columns(string $role, string $key, string $route): void
    {
        Queue::fake();
        $this->actingAs($this->user($role));

        $this->postJson(route($route))->assertAccepted();

        $record = ExportJob::sole();
        $this->assertSame(ExportDefinitions::defaultKeys(ExportDefinitions::get($key)), $record->export_options['columns']);
        $this->assertSame('xlsx', $record->export_options['format']);
    }

    public function test_bank_and_tax_identity_columns_are_opt_in(): void
    {
        $defaults = ExportDefinitions::defaultKeys(ExportDefinitions::get('finance.payment-vouchers'));

        foreach (['bank_name', 'bank_account', 'bank_account_holder', 'npwp'] as $sensitive) {
            $this->assertNotContains($sensitive, $defaults);
        }
        $this->assertContains('voucher_number', $defaults);
        $this->assertContains('net_amount', $defaults);
    }

    public function test_role_and_audience_boundaries(): void
    {
        Queue::fake();

        // A role cannot reach another audience's endpoint, and cannot borrow its catalog.
        $this->actingAs($this->user('purchasing'));
        $this->postJson(route('finance.payment-vouchers.export'))->assertForbidden();
        // Unauthorised keys answer 404, so a key's existence is not disclosed.
        $this->getJson(route('exports.definitions.show', 'finance.payment-vouchers'))->assertNotFound();

        $this->actingAs($this->user('supplier'));
        $this->postJson(route('finance.payment-vouchers.export'))->assertForbidden();

        // Admin has no automatic access to the Purchasing audience.
        $this->actingAs($this->user('admin'));
        $this->getJson(route('exports.definitions.show', 'purchasing.payment-vouchers'))->assertNotFound();
        $this->postJson(route('finance.payment-vouchers.export'))->assertAccepted();

        $this->assertSame(1, ExportJob::count());
    }

    public function test_unknown_or_forged_columns_and_filters_are_rejected(): void
    {
        Queue::fake();
        $this->actingAs($this->user('finance'));

        $this->postJson(route('finance.payment-vouchers.export'), ['options' => ['columns' => ['voucher_number', 'internal_margin']]])->assertUnprocessable();
        $this->postJson(route('finance.payment-vouchers.export'), ['options' => ['columns' => ['net_amount']]])->assertUnprocessable();
        $this->postJson(route('finance.payment-vouchers.export'), ['status' => 'DRAFT'])->assertUnprocessable();
        $this->postJson(route('finance.payment-vouchers.export'), ['date_from' => '2026-12-01', 'date_to' => '2026-11-01'])->assertUnprocessable();

        $this->assertSame(0, ExportJob::count());
    }

    public function test_get_only_confirms_and_never_dispatches(): void
    {
        Queue::fake();
        $this->actingAs($this->user('finance'));

        $this->get(route('finance.payment-vouchers.export', ['status' => 'FINAL']))->assertOk();

        $this->assertSame(0, ExportJob::count());
    }

    public function test_export_rows_match_the_filtered_list(): void
    {
        $finance = $this->user('finance');
        $kept = $this->voucher($finance, ['voucher_number' => 'PV/KEEP/001', 'source_department' => PaymentVoucher::DEPT_GA, 'voucher_date' => '2026-11-10']);
        $this->voucher($finance, ['voucher_number' => 'PV/DROP/001', 'source_department' => PaymentVoucher::DEPT_FINANCE, 'voucher_date' => '2026-11-10']);
        $this->voucher($finance, ['voucher_number' => 'PV/DROP/002', 'source_department' => PaymentVoucher::DEPT_GA, 'voucher_date' => '2026-10-01']);
        $this->voucher($finance, ['voucher_number' => 'PV/DROP/003', 'source_department' => PaymentVoucher::DEPT_GA, 'voucher_date' => '2026-11-10', 'status' => PaymentVoucher::STATUS_CANCELLED]);

        $filters = ['department' => 'GA', 'status' => 'FINAL', 'date_from' => '2026-11-01', 'date_to' => '2026-11-30'];

        $export = new PaymentVouchersExport($finance->id, $filters);
        $export->applyOptions(new ExportOptions(['voucher_number'], 'xlsx', 'finance'));
        $this->assertSame([$kept->voucher_number], $export->query()->pluck('voucher_number')->all());
        $this->assertSame(1, $export->progressTotalRows());

        $this->actingAs($finance);
        $this->get(route('finance.payment-vouchers.index', $filters))
            ->assertOk()
            ->assertSee('PV/KEEP/001')
            ->assertDontSee('PV/DROP/001')
            ->assertDontSee('PV/DROP/002')
            ->assertDontSee('PV/DROP/003');

        $this->postJson(route('exports.preview-count'), ['export_key' => 'finance.payment-vouchers', ...$filters])
            ->assertOk()
            ->assertJson(['total_rows' => 1, 'is_empty' => false, 'exceeds_limit' => false]);
    }

    public function test_csv_export_runs_end_to_end_with_filters_and_sanitised_cells(): void
    {
        config(['queue.default' => 'sync']);
        Storage::fake('private');
        $finance = $this->user('finance');
        $this->voucher($finance, ['voucher_number' => 'PV/E2E/001', 'description' => '=SUM(A1:A9)', 'payee_name_snapshot' => 'PT Uji, "Quote"']);
        $this->voucher($finance, ['voucher_number' => 'PV/E2E/002', 'status' => PaymentVoucher::STATUS_CANCELLED]);
        $this->actingAs($finance);

        $this->postJson(route('finance.payment-vouchers.export'), [
            'status' => 'FINAL',
            'options' => ['columns' => ['voucher_number', 'payee_name', 'description', 'net_amount'], 'format' => 'csv', 'csv_delimiter' => ','],
        ])->assertAccepted();

        $job = ExportJob::sole()->refresh();
        $this->assertSame(ExportJob::STATUS_COMPLETED, $job->status);
        $this->assertStringEndsWith('.csv', $job->file_name);

        $contents = Storage::disk('private')->get($job->file_path);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $contents);
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, substr($contents, 3));
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        $this->assertCount(2, $rows, 'Header plus only the FINAL voucher.');
        $this->assertSame(['Voucher Number', 'Payee', 'Description', 'Net Amount'], $rows[0]);
        $this->assertSame('PV/E2E/001', $rows[1][0]);
        $this->assertSame('PT Uji, "Quote"', $rows[1][1]);
        $this->assertSame("'=SUM(A1:A9)", $rows[1][2]);
        $this->assertEquals(1635000, (float) $rows[1][3]);
    }

    public function test_quick_export_builds_an_xlsx_with_default_columns_and_numeric_money(): void
    {
        config(['queue.default' => 'sync']);
        Storage::fake('private');
        $finance = $this->user('finance');
        $this->voucher($finance, ['voucher_number' => 'PV/E2E/101']);
        $this->actingAs($finance);

        $this->postJson(route('finance.payment-vouchers.export'))->assertAccepted();

        $job = ExportJob::sole()->refresh();
        $this->assertSame(ExportJob::STATUS_COMPLETED, $job->status);
        $this->assertStringEndsWith('.xlsx', $job->file_name);

        $sheet = IOFactory::load(Storage::disk('private')->path($job->file_path))->getActiveSheet();
        $headers = array_map(fn ($cell) => (string) $cell, $sheet->rangeToArray('A1:'.$sheet->getHighestColumn().'1')[0]);

        $this->assertContains('Voucher Number', $headers);
        $this->assertNotContains('Bank Account Number', $headers, 'Bank identity is opt-in.');
        $this->assertNotContains('NPWP', $headers);
        $this->assertSame(2, $sheet->getHighestRow());
        $this->assertSame('PV/E2E/101', $sheet->getCell('A2')->getValue());

        $net = array_search('Net Amount', $headers, true);
        $this->assertNotFalse($net);
        $value = $sheet->getCell([$net + 1, 2])->getValue();
        $this->assertIsNumeric($value);
        $this->assertEquals(1635000, $value);
    }

    public function test_a_single_date_bound_with_a_blank_other_bound_is_accepted_on_every_path(): void
    {
        Queue::fake();
        $this->actingAs($this->user('finance'));

        // The modal sends blank strings for untouched fields.
        $blankStart = ['date_from' => '', 'date_to' => '2026-11-30'];

        $this->postJson(route('finance.payment-vouchers.export'), $blankStart)->assertAccepted();
        $this->postJson(route('exports.preview-count'), ['export_key' => 'finance.payment-vouchers', ...$blankStart])->assertOk();
        $this->postJson(route('export-presets.store'), [
            'export_key' => 'finance.payment-vouchers',
            'name' => 'Until month end',
            'columns' => ['voucher_number'],
            'format' => 'xlsx',
            'filters' => $blankStart,
        ])->assertCreated();
        $this->getJson(route('exports.search-suggestions', ['export_key' => 'finance.payment-vouchers', ...$blankStart]))->assertOk();
    }

    public function test_modal_shows_voucher_specific_date_labels_and_status_options(): void
    {
        $this->actingAs($this->user('finance'));

        $this->get(route('finance.payment-vouchers.index'))
            ->assertOk()
            ->assertSee('Voucher Date From')
            ->assertSee('Voucher Date To')
            ->assertDontSee('From Month');
    }

    public function test_search_filter_escapes_wildcards(): void
    {
        $finance = $this->user('finance');
        $this->voucher($finance, ['voucher_number' => 'PV/PCT/001', 'description' => '100% lunas']);
        $this->voucher($finance, ['voucher_number' => 'PV/PCT/002', 'description' => 'lunas biasa']);

        $export = new PaymentVouchersExport($finance->id, ['q' => '100%']);
        $export->applyOptions(new ExportOptions(['voucher_number'], 'xlsx', 'finance'));

        $this->assertSame(['PV/PCT/001'], $export->query()->pluck('voucher_number')->all());
    }

    public function test_mapping_keeps_money_numeric_and_neutralises_formulas(): void
    {
        $finance = $this->user('finance');
        $this->voucher($finance, ['description' => '=SUM(A1:A9)', 'payee_name_snapshot' => '+cmd|calc']);

        $export = new PaymentVouchersExport($finance->id, []);
        $export->applyOptions(new ExportOptions(['voucher_number', 'payee_name', 'description', 'dpp_amount', 'net_amount', 'voucher_date'], 'xlsx', 'finance'));
        $row = $export->map($export->query()->first());

        $this->assertSame("'+cmd|calc", $row[1]);
        $this->assertSame("'=SUM(A1:A9)", $row[2]);
        $this->assertSame(1500000.0, $row[3]);
        $this->assertSame(1635000.0, $row[4]);
        $this->assertSame('2026-11-15', $row[5]);
        $this->assertCount(6, $export->headings());
    }

    public function test_subset_does_not_load_unselected_relations(): void
    {
        $finance = $this->user('finance');
        $export = new PaymentVouchersExport($finance->id, []);

        $export->applyOptions(new ExportOptions(['voucher_number'], 'xlsx', 'finance'));
        $this->assertSame([], array_keys($export->query()->getEagerLoads()));

        $export->applyOptions(new ExportOptions(['voucher_number', 'created_by', 'ga_claim_number'], 'xlsx', 'finance'));
        $this->assertEqualsCanonicalizing(['creator', 'gaClaim'], array_keys($export->query()->getEagerLoads()));
    }

    public function test_actor_without_voucher_access_cannot_run_the_export_in_the_worker(): void
    {
        $supplier = $this->user('supplier');
        $export = new PaymentVouchersExport($supplier->id, []);
        $export->applyOptions(new ExportOptions(['voucher_number'], 'xlsx', 'finance'));

        $this->expectException(HttpException::class);
        $export->query();
    }

    #[DataProvider('audiences')]
    public function test_every_role_can_follow_and_see_its_own_voucher_export_job(string $role, string $key, string $route): void
    {
        Queue::fake();
        $this->actingAs($this->user($role));
        $this->postJson(route($route))->assertAccepted();
        $job = ExportJob::sole();

        $this->getJson(route('exports.status', $job))->assertOk()->assertJsonPath('id', $job->getRouteKey());
        $this->getJson(route('exports.index'))->assertOk()->assertJsonFragment(['id' => $job->getRouteKey()]);
    }

    public function test_preset_stores_voucher_filters_and_rejects_foreign_ones(): void
    {
        $this->actingAs($this->user('finance'));

        $this->postJson(route('export-presets.store'), [
            'export_key' => 'finance.payment-vouchers',
            'name' => 'GA final',
            'columns' => ['voucher_number', 'net_amount'],
            'format' => 'xlsx',
            'filters' => ['department' => 'GA', 'status' => 'FINAL'],
        ])->assertCreated();

        $this->postJson(route('export-presets.store'), [
            'export_key' => 'finance.payment-vouchers',
            'name' => 'Forged',
            'columns' => ['voucher_number'],
            'format' => 'xlsx',
            'filters' => ['supplier_id' => 1],
        ])->assertUnprocessable();
    }

    #[DataProvider('audiences')]
    public function test_vouchers_tab_renders_quick_and_advanced_export_and_claims_tab_does_not(string $role, string $key, string $route, string $index): void
    {
        $this->actingAs($this->user($role));

        $vouchersPage = $this->get(route($index))
            ->assertOk()
            ->assertSee('data-advanced-export', false)
            ->assertSee('data-export-key="'.$key.'"', false)
            ->assertSee('data-export-quick', false)
            ->assertSee('#pv-filter-date-from', false)
            ->assertSee('id="pv-filter-date-from"', false);
        $this->assertMatchesRegularExpression('/data-pv-tab-actions="claims"\s+hidden/', $vouchersPage->getContent());

        // Server tabs keep both header action groups in the DOM; on the claims tab the export group is hidden.
        $claimsPage = $this->get(route($index, ['tab' => 'claims']))
            ->assertOk()
            ->assertSeeInOrder(['data-pv-tab-actions="vouchers"', 'data-export-key="'.$key.'"', 'data-pv-tab-actions="claims"'], false)
            ->assertDontSee('id="pv-filter-date-from"', false);
        $this->assertMatchesRegularExpression('/data-pv-tab-actions="vouchers"\s+hidden/', $claimsPage->getContent());
    }

    #[DataProvider('audiences')]
    public function test_export_route_is_owned_by_the_payment_voucher_maintenance_module(string $role, string $key, string $route): void
    {
        $classification = app(MaintenanceModuleRegistry::class)->classifyRoute(Route::getRoutes()->getByName($route));

        $this->assertSame(RouteClassification::MODULE, $classification->kind);
        $this->assertContains('staff.payment_vouchers', $classification->modules);
    }
}
