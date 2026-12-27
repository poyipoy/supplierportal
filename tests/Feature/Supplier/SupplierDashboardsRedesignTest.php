<?php

namespace Tests\Feature\Supplier;

use App\Models\User;
use App\Services\UserPreferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SupplierDashboardsRedesignTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_supplier_dashboard_renders_infor_360_own_scorecard_chart_and_card_fallback(): void
    {
        $supplier = $this->supplierWithScope('import');

        config(['ui.flush_layout.enabled' => true]);
        $flush = $this->actingAs($supplier)->get(route('supplier.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-workbench-splitter', $flush);
        $this->assertStringContainsString('id="supplierImportOwnScorecardChart"', $flush);
        $this->assertStringContainsString(route('supplier.analytics.scorecard.own', ['period' => 12]), $flush);
        $this->assertStringNotContainsString('id="localSupplierBillingTrendChart"', $flush);

        config(['ui.flush_layout.enabled' => false]);
        $card = $this->actingAs($supplier)->get(route('supplier.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-workbench-splitter', $card);
        $this->assertStringContainsString('id="supplierImportOwnScorecardChart"', $card);
    }

    public function test_local_supplier_dashboard_renders_infor_figures_and_own_billing_chart_without_import_data(): void
    {
        $supplier = $this->supplierWithScope('local');

        config(['ui.flush_layout.enabled' => true]);
        $flush = $this->actingAs($supplier)->get(route('local-supplier.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('id="localSupplierBillingTrendChart"', $flush);
        $this->assertStringContainsString(route('local-supplier.analytics.own-invoices'), $flush);
        $this->assertStringNotContainsString('id="supplierImportOwnScorecardChart"', $flush);
        $this->assertStringNotContainsString('data-adasi-ag-grid', $flush);

        config(['ui.flush_layout.enabled' => false]);
        $card = $this->actingAs($supplier)->get(route('local-supplier.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('id="localSupplierBillingTrendChart"', $card);
    }

    public function test_all_eight_dashboards_render_cleanly_in_card_fallback_and_indonesian_locale(): void
    {
        $cases = [
            ['role' => 'admin', 'scope' => null, 'route' => 'admin.dashboard'],
            ['role' => 'purchasing', 'scope' => null, 'route' => 'purchasing.dashboard'],
            ['role' => 'finance', 'scope' => null, 'route' => 'finance.dashboard'],
            ['role' => 'accounting', 'scope' => null, 'route' => 'accounting.dashboard'],
            ['role' => 'qc', 'scope' => null, 'route' => 'qc.dashboard'],
            ['role' => 'ga', 'scope' => null, 'route' => 'ga.dashboard'],
            ['role' => 'supplier', 'scope' => 'import', 'route' => 'supplier.dashboard'],
            ['role' => 'supplier', 'scope' => 'local', 'route' => 'local-supplier.dashboard'],
        ];

        foreach ($cases as $case) {
            $user = $case['scope'] !== null
                ? $this->supplierWithScope($case['scope'])
                : User::factory()->create(['role' => $case['role'], 'is_active' => true, 'account_status' => 'ACTIVE']);

            // 1. Card fallback surface (UI_FLUSH_LAYOUT_ENABLED=false)
            config(['ui.flush_layout.enabled' => false]);
            $cardHtml = $this->actingAs($user)
                ->withSession(['locale' => 'en'])
                ->get(route($case['route']))
                ->assertOk()
                ->getContent();
            $this->assertStringNotContainsString('data-workbench-splitter', $cardHtml, $case['route'].' card fallback must not mount flush splitter');
            $this->assertStringNotContainsString('id="prChart"', $cardHtml);
            $this->assertStringNotContainsString('id="poStatusChart"', $cardHtml);
            $this->assertStringNotContainsString('id="trendChart"', $cardHtml);

            // 2. Indonesian locale via real user preference (flush surface) - verify <html lang="id" and zero raw keys
            config(['ui.flush_layout.enabled' => true]);
            app(UserPreferenceService::class)->saveLocale($user, 'id');
            $idHtml = $this->actingAs($user)
                ->get(route($case['route']))
                ->assertOk()
                ->getContent();
            $this->assertStringContainsString('<html lang="id"', $idHtml, $case['route'].' did not switch to Indonesian locale');
            $this->assertStringNotContainsString('dashboard.infor.', $idHtml, $case['route'].' has raw dashboard.infor key in id locale');
            $this->assertStringNotContainsString('charts.operations.', $idHtml, $case['route'].' has raw charts.operations key in id locale');
        }
    }

    private function supplierWithScope(string $scope): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => 'ACTIVE']);
        $user->supplierScopes()->delete();
        DB::table('supplier_scopes')->insert([
            'supplier_id' => $user->id,
            'scope' => $scope,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
