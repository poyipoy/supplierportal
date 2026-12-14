<?php

namespace Tests\Feature\Grid;

use App\Models\AuthAuditLog;
use App\Models\HsCodeRule;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\RegionalDisplayFormatter;
use App\Support\Grid\FinanceDetailLocalGrids;
use App\Support\Grid\GridColumn;
use App\Support\Grid\MmtSatelliteLocalGrids;
use App\Support\Grid\ProcurementDetailLocalGrids;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class MissingQbeFilterColumnsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $purchasing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
    }

    public function test_period_month_qbe_filter_matches_numeric_and_annual_periods(): void
    {
        Period::create(['name' => 'Annual 2026', 'month' => null, 'year' => 2026, 'status' => 'open', 'created_by' => $this->purchasing->id]);
        Period::create(['name' => 'March 2026', 'month' => 3, 'year' => 2026, 'status' => 'open', 'created_by' => $this->purchasing->id]);

        $annualResp = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.periods.grid-data', [
                'filters' => ['month' => ['op' => 'eq', 'val' => 'annual']],
            ]))
            ->assertOk();
        $this->assertSame(1, $annualResp->json('pagination.total'));

        $marchResp = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.periods.grid-data', [
                'filters' => ['month' => ['op' => 'eq', 'val' => '3']],
            ]))
            ->assertOk();
        $this->assertSame(1, $marchResp->json('pagination.total'));
    }

    public function test_material_master_and_hs_code_rule_new_qbe_columns_filter_and_escape_wildcards(): void
    {
        MaterialMaster::create([
            'material_code' => 'SKD11-TEST',
            'normalized_code' => 'skd11test',
            'raw_category' => 'Tool Steel',
            'hs_category' => 'alloy_tool_steel',
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'source_sheet' => 'ManualUploadSheet',
            'source_row' => 12,
            'is_active' => true,
        ]);
        MaterialMaster::create([
            'material_code' => 'S50C-SEED',
            'normalized_code' => 's50cseed',
            'raw_category' => 'Carbon Steel',
            'hs_category' => 'carbon_steel',
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'source_sheet' => 'SeedWorkbook',
            'source_row' => 4,
            'is_active' => true,
        ]);

        $matResp = $this->actingAs($this->admin)
            ->getJson(route('admin.material-masters.grid-data', [
                'filters' => ['source_display' => ['op' => 'contains', 'val' => 'ManualUpload']],
            ]))
            ->assertOk();
        $this->assertSame(1, $matResp->json('pagination.total'));

        HsCodeRule::create([
            'rule_key' => 'test_rule_daido_plate_1',
            'hs_code' => '7228.50.90',
            'material_category' => 'alloy_tool_steel',
            'shape' => 'Plate',
            'conditions' => ['thickness' => ['min' => 10, 'max' => 50]],
            'source_refs' => [['file' => 'daido_tariff_2026.xlsx', 'entries' => [14]]],
            'priority' => 10,
            'status' => HsCodeRule::STATUS_ACTIVE,
        ]);
        HsCodeRule::create([
            'rule_key' => 'test_rule_legacy_round_2',
            'hs_code' => '7228.30.10',
            'material_category' => 'carbon_steel',
            'shape' => 'Round',
            'conditions' => ['d_outer' => ['min' => 20]],
            'source_refs' => [['file' => 'legacy_seed.xlsx', 'entries' => [2]]],
            'priority' => 20,
            'status' => HsCodeRule::STATUS_ACTIVE,
        ]);

        $ruleSourceResp = $this->actingAs($this->admin)
            ->getJson(route('admin.hs-code-rules.grid-data', [
                'filters' => ['source_display' => ['op' => 'contains', 'val' => 'daido_tariff_2026']],
            ]))
            ->assertOk();
        $this->assertSame(1, $ruleSourceResp->json('pagination.total'));

        $ruleCondResp = $this->actingAs($this->admin)
            ->getJson(route('admin.hs-code-rules.grid-data', [
                'filters' => ['conditions' => ['op' => 'contains', 'val' => 'thickness']],
            ]))
            ->assertOk();
        $this->assertSame(1, $ruleCondResp->json('pagination.total'));

        // Wildcard metacharacters (%, _, !) must be escaped literally and return 0 false matches.
        $wildcardResp = $this->actingAs($this->admin)
            ->getJson(route('admin.hs-code-rules.grid-data', [
                'filters' => ['conditions' => ['op' => 'contains', 'val' => '%_!']],
            ]))
            ->assertOk();
        $this->assertSame(0, $wildcardResp->json('pagination.total'));
    }

    public function test_auth_audit_logs_user_agent_and_safe_metadata_qbe_filters_work(): void
    {
        AuthAuditLog::create([
            'event' => 'login_failed',
            'user_id' => $this->admin->id,
            'email' => 'admin@example.test',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'AdasiTestBrowser/99.0',
            'metadata' => ['reason' => 'invalid_credentials', 'guard' => 'web'],
        ]);
        AuthAuditLog::create([
            'event' => 'login_succeeded',
            'user_id' => $this->admin->id,
            'email' => 'admin@example.test',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'OtherAgent/1.0',
            'metadata' => ['reason' => 'verified_login', 'guard' => 'web'],
        ]);

        $uaResp = $this->actingAs($this->admin)
            ->getJson(route('admin.auth-audit-logs.grid-data', [
                'filters' => ['user_agent' => ['op' => 'contains', 'val' => 'AdasiTestBrowser']],
            ]))
            ->assertOk();
        $this->assertSame(1, $uaResp->json('pagination.total'));

        $metaResp = $this->actingAs($this->admin)
            ->getJson(route('admin.auth-audit-logs.grid-data', [
                'filters' => ['metadata' => ['op' => 'contains', 'val' => 'invalid_credentials']],
            ]))
            ->assertOk();
        $this->assertSame(1, $metaResp->json('pagination.total'));
    }

    public function test_local_detail_grids_expose_filter_rows_on_line_numbers_and_gr_documents(): void
    {
        $formatter = app(RegionalDisplayFormatter::class);
        $po = new PurchaseOrder(['currency' => 'USD']);

        $mmtGrCols = collect(MmtSatelliteLocalGrids::localGoodsReceipts([], 'finance.invoices.show', $formatter)['columns'])->keyBy('field');
        $this->assertSame('text', $mmtGrCols['gr_document']['filter'] ?? null);

        $mmtPoItemCols = collect(MmtSatelliteLocalGrids::poItems($po, [], $formatter)['columns'])->keyBy('field');
        $this->assertSame('number', $mmtPoItemCols['line_no']['filter'] ?? null);

        $prItemsCols = collect(ProcurementDetailLocalGrids::prItems([], $formatter)['columns'])->keyBy('field');
        $this->assertSame('number', $prItemsCols['line_no']['filter'] ?? null);

        $transfersCols = collect(FinanceDetailLocalGrids::invoicePaymentTransfers([], $formatter)['columns'])->keyBy('field');
        $this->assertSame('number', $transfersCols['sequence_no']['filter'] ?? null);
    }

    public function test_sensitive_columns_remain_strictly_blocked_from_filterable_grid_definitions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        GridColumn::text('password', 'users.password', filterable: true);
    }
}
