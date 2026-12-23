<?php

namespace Tests\Feature\PaymentVoucher;

use App\Exports\PaymentVouchersExport;
use App\Models\Department;
use App\Models\Employee;
use App\Models\ExportJob;
use App\Models\GaClaim;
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

    public function test_claim_type_column_is_available_across_audiences_and_maps_claim_label_or_blank(): void
    {
        Queue::fake();
        $finance = $this->user('finance');
        foreach (self::audiences() as [$role, $key, $route]) {
            $columns = collect(ExportDefinitions::toClientCatalog(ExportDefinitions::get($key))['columns'])
                ->pluck('key')->all();
            $this->assertContains('claim_type', $columns, "Missing claim_type export column for [{$key}]");

            $filters = collect(ExportDefinitions::toClientCatalog(ExportDefinitions::get($key))['filters'])
                ->keyBy('name');
            $this->assertTrue($filters->has('claim_type'), "Missing claim_type filter for [{$key}]");
            $this->assertSame('select', $filters->get('claim_type')['type']);
            $this->assertSame(GaClaim::CLAIM_TYPES, $filters->get('claim_type')['options']);

            $this->actingAs($this->user($role))
                ->postJson(route($route), ['options' => ['columns' => ['voucher_number', 'claim_type']]])
                ->assertAccepted();
        }
        $this->assertSame(3, ExportJob::count());

        // Manual voucher without GA claim -> null/blank; voucher with GA claim -> canonical label
        $dept = Department::create(['name' => 'General Affairs', 'is_active' => true]);
        $emp = Employee::create([
            'name' => 'Rudi Export',
            'department_id' => $dept->id,
            'department' => $dept->name,
            'bank_name' => 'BANK BCA',
            'account_number' => '1231231234',
            'account_holder_name' => 'Rudi Export',
            'is_active' => true,
        ]);
        $claim = GaClaim::create([
            'claim_number' => 'CLM-EXP-001',
            'employee_id' => $emp->id,
            'payee_user_id' => $finance->id,
            'department_id' => $dept->id,
            'claim_type' => GaClaim::TYPE_UPD_EMPLOYEE,
            'claim_date' => '2026-11-15',
            'amount' => '250000.00',
            'status' => GaClaim::STATUS_READY_TO_PAY,
            'submitted_by' => $finance->id,
            'submitted_at' => now(),
        ]);

        $this->voucher($finance, ['voucher_number' => 'PV/MAN/001']);
        $this->voucher($finance, ['voucher_number' => 'PV/CLM/002', 'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE, 'payee_employee_id' => $emp->id, 'ga_claim_id' => $claim->id]);

        $export = new PaymentVouchersExport($finance->id, []);
        $export->applyOptions(new ExportOptions(['voucher_number', 'claim_type'], 'xlsx', 'finance'));
        $this->assertEqualsCanonicalizing(['gaClaim'], array_keys($export->query()->getEagerLoads()));

        $rows = $export->query()->get()->mapWithKeys(fn (PaymentVoucher $v) => [$v->voucher_number => $export->map($v)]);
        $this->assertSame('-', $rows['PV/MAN/001'][1]);
        $this->assertSame(GaClaim::claimTypeLabel(GaClaim::TYPE_UPD_EMPLOYEE), $rows['PV/CLM/002'][1]);
    }

    public function test_claim_type_filter_filters_exports_previews_suggestions_index_and_presets(): void
    {
        $finance = $this->user('finance');
        $dept = Department::create(['name' => 'Operations', 'is_active' => true]);
        $emp = Employee::create([
            'name' => 'Dina Filter',
            'department_id' => $dept->id,
            'department' => $dept->name,
            'bank_name' => 'BANK BCA',
            'account_number' => '9876543210',
            'account_holder_name' => 'Dina Filter',
            'is_active' => true,
        ]);

        $entClaim = GaClaim::create([
            'claim_number' => 'CLM-ENT-001',
            'employee_id' => $emp->id,
            'payee_user_id' => $finance->id,
            'department_id' => $dept->id,
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
            'claim_date' => '2026-11-15',
            'amount' => '150000.00',
            'status' => GaClaim::STATUS_READY_TO_PAY,
            'submitted_by' => $finance->id,
            'submitted_at' => now(),
        ]);
        $travelClaim = GaClaim::create([
            'claim_number' => 'CLM-TRV-001',
            'employee_id' => $emp->id,
            'payee_user_id' => $finance->id,
            'department_id' => $dept->id,
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'claim_date' => '2026-11-16',
            'amount' => '450000.00',
            'status' => GaClaim::STATUS_READY_TO_PAY,
            'submitted_by' => $finance->id,
            'submitted_at' => now(),
        ]);

        $this->voucher($finance, ['voucher_number' => 'PV/NO/001']);
        $this->voucher($finance, ['voucher_number' => 'PV/ENT/001', 'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE, 'payee_employee_id' => $emp->id, 'ga_claim_id' => $entClaim->id]);
        $this->voucher($finance, ['voucher_number' => 'PV/TRV/001', 'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE, 'payee_employee_id' => $emp->id, 'ga_claim_id' => $travelClaim->id]);

        $export = new PaymentVouchersExport($finance->id, ['claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL]);
        $export->applyOptions(new ExportOptions(['voucher_number', 'claim_type'], 'xlsx', 'finance'));
        $this->assertSame(['PV/TRV/001'], $export->query()->pluck('voucher_number')->all());
        $this->assertSame(1, $export->progressTotalRows());

        $this->actingAs($finance);
        $this->postJson(route('finance.payment-vouchers.export'), ['claim_type' => 'INVALID_TYPE'])
            ->assertUnprocessable();
        $this->postJson(route('exports.preview-count'), ['export_key' => 'finance.payment-vouchers', 'claim_type' => 'INVALID_TYPE'])
            ->assertUnprocessable();

        $this->postJson(route('exports.preview-count'), ['export_key' => 'finance.payment-vouchers', 'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL])
            ->assertOk()
            ->assertJson(['total_rows' => 1]);

        $this->getJson(route('exports.search-suggestions', [
            'export_key' => 'finance.payment-vouchers',
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
        ]))
            ->assertOk()
            ->assertJsonFragment(['value' => 'PV/TRV/001'])
            ->assertJsonMissing(['value' => 'PV/ENT/001'])
            ->assertJsonMissing(['value' => 'PV/NO/001']);

        $zoom = $this->getJson(route('exports.document-lookup', [
            'export_key' => 'finance.payment-vouchers',
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
        ]))->assertOk()->assertJsonPath('pagination.total', 1);
        $this->assertSame('PV/TRV/001', $zoom->json('rows.0.value'));
        $this->assertSame([], $this->getJson(route('exports.document-lookup', ['export_key' => 'finance.payment-vouchers', 'search' => 'no such voucher']))->assertOk()->json('rows'));

        $this->postJson(route('export-presets.store'), [
            'export_key' => 'finance.payment-vouchers',
            'name' => 'Business travel vouchers',
            'columns' => ['voucher_number', 'claim_type'],
            'format' => 'xlsx',
            'filters' => ['claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL],
        ])->assertCreated();

        foreach (self::audiences() as [$role, $key, $route, $index]) {
            $page = $this->actingAs($this->user($role))
                ->get(route($index, ['claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL]))
                ->assertOk()
                ->assertSee('name="claim_type"', false)
                ->assertSee('"field":"claim_type"', false)
                ->assertSee('PV/TRV/001')
                ->assertDontSee('PV/ENT/001')
                ->assertDontSee('PV/NO/001');

            foreach (GaClaim::CLAIM_TYPES as $claimType) {
                $page->assertSee(GaClaim::claimTypeLabel($claimType));
            }
        }

        $gridAll = $this->actingAs($finance)
            ->getJson(route('finance.payment-vouchers.grid-data', ['sort' => [['col' => 'claim_type', 'dir' => 'desc']]]))
            ->assertOk();
        $this->assertSame(
            ['PV/ENT/001', 'PV/TRV/001', 'PV/NO/001'],
            array_map(static fn (array $row): ?string => $row['cells']['voucher_number']['raw'] ?? null, $gridAll->json('data')),
        );
        $gridByNumber = collect($gridAll->json('data'))->keyBy(static fn (array $row): string => (string) $row['cells']['voucher_number']['raw']);
        $this->assertSame(GaClaim::TYPE_BUSINESS_TRAVEL, $gridByNumber['PV/TRV/001']['cells']['claim_type']['raw']);
        $this->assertSame(GaClaim::claimTypeLabel(GaClaim::TYPE_BUSINESS_TRAVEL), $gridByNumber['PV/TRV/001']['cells']['claim_type']['formatted']);
        $this->assertNull($gridByNumber['PV/NO/001']['cells']['claim_type']['raw']);
        $this->assertSame('—', $gridByNumber['PV/NO/001']['cells']['claim_type']['formatted']);

        $voucherNumbersFor = function (array $criterion): array {
            $res = $this->getJson(route('finance.payment-vouchers.grid-data', ['filters' => ['claim_type' => $criterion]]))->assertOk();

            return array_map(static fn (array $row): string => (string) $row['cells']['voucher_number']['raw'], $res->json('data'));
        };

        $this->assertSame(['PV/TRV/001'], $voucherNumbersFor(['op' => 'eq', 'val' => GaClaim::TYPE_BUSINESS_TRAVEL]));
        $this->assertEqualsCanonicalizing(['PV/ENT/001', 'PV/NO/001'], $voucherNumbersFor(['op' => 'neq', 'val' => GaClaim::TYPE_BUSINESS_TRAVEL]));
        $this->assertEqualsCanonicalizing(['PV/ENT/001', 'PV/TRV/001'], $voucherNumbersFor(['op' => 'in', 'values' => [GaClaim::TYPE_ENTERTAINMENT_SALES, GaClaim::TYPE_BUSINESS_TRAVEL]]));
        $this->assertSame(['PV/NO/001'], $voucherNumbersFor(['op' => 'empty']));
        $this->assertEqualsCanonicalizing(['PV/ENT/001', 'PV/TRV/001'], $voucherNumbersFor(['op' => 'not_empty']));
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
            ->assertSee('data-export-for="'.$key.'"', false)
            ->assertSee('data-export-grid-source="#paymentVouchersGrid"', false)
            ->assertDontSee('data-pv-tab-actions', false);

        // Grid-First Workspace: the export lives in the Vouchers grid command bar, so the claims
        // fragment carries no export menu and no export designer.
        $this->get(route($index, ['tab' => 'claims']))
            ->assertOk()
            ->assertDontSee('data-export-quick', false)
            ->assertDontSee('data-export-key="'.$key.'"', false);
    }

    #[DataProvider('audiences')]
    public function test_export_route_is_owned_by_the_payment_voucher_maintenance_module(string $role, string $key, string $route): void
    {
        $classification = app(MaintenanceModuleRegistry::class)->classifyRoute(Route::getRoutes()->getByName($route));

        $this->assertSame(RouteClassification::MODULE, $classification->kind);
        $this->assertContains('staff.payment_vouchers', $classification->modules);
    }
}
