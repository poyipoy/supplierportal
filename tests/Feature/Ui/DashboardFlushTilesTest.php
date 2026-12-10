<?php

namespace Tests\Feature\Ui;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Verifies P1.5: flat flush dashboard tiles with 1px inner dividers, preserving
 * card layout when UI_FLUSH_LAYOUT_ENABLED=false and keeping dashboards free of AG Grid.
 */
class DashboardFlushTilesTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_layout_adds_flush_classes_when_enabled_and_preserves_legacy_when_disabled(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'account_status' => 'ACTIVE',
        ]);

        config(['ui.flush_layout.enabled' => true]);
        $flushResponse = $this->actingAs($admin)->get(route('admin.dashboard'));
        $flushResponse->assertOk()
            ->assertSee('ui-dashboard-layout--flush', false)
            ->assertSee('ui-flush-edge', false)
            ->assertDontSee('data-adasi-ag-grid', false);

        config(['ui.flush_layout.enabled' => false]);
        $cardResponse = $this->actingAs($admin)->get(route('admin.dashboard'));
        $cardResponse->assertOk()
            ->assertDontSee('ui-dashboard-layout--flush', false)
            ->assertDontSee('data-adasi-ag-grid', false);
    }
}
