<?php

namespace Tests\Feature;

use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UserDashboardRenderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_dashboard_hides_optional_panels_but_keeps_required_workflow_and_navigation(): void
    {
        $preferenceLookups = 0;
        DB::listen(function ($query) use (&$preferenceLookups): void {
            if (str_contains(strtolower($query->sql), 'user_preferences')) {
                $preferenceLookups++;
            }
        });
        $cases = [
            ['admin', 'admin', 'admin.dashboard', 'summary', 'rates', 'Effective Exchange Rates', 'Manage Users'],
            ['purchasing', 'purchasing', 'purchasing.dashboard', 'metrics', 'exceptions', 'Action Required', 'Create Requisition'],
            ['finance', 'finance', 'finance.dashboard', 'ops_charts', 'forecast', 'Payment Forecast', 'Finance AP Dashboard'],
            ['accounting', 'accounting', 'accounting.dashboard', 'lifecycle', 'invoices', 'Recent Submissions', 'Invoice Register'],
            ['qc', 'qc', 'qc.dashboard', 'charts', 'waiting', 'Recent Inspection Activity', 'View Full History'],
            ['ga', 'ga', 'ga.dashboard', 'employees', 'statuses', __('dashboard.infor.ga.group_employees', [], 'en'), __('payment_voucher.actions.new', [], 'en')],
            ['supplier', 'supplier.import', 'supplier.dashboard', 'analytics', 'metrics', 'Latest Purchase Orders', 'Supplier Dashboard'],
            ['supplier', 'supplier.local', 'local-supplier.dashboard', 'company', 'invoices', __('finance.labels.invoices_recent', [], 'en'), __('local_invoice.actions.submit', [], 'en')],
        ];
        foreach ($cases as [$role, $audience, $route, $hidden, $required, $requiredTitle, $action]) {
            $user = User::factory()->create(['role' => $role]);
            if ($role === 'supplier') {
                $user->supplierScopes()->delete();
                $scope = str_ends_with($audience, '.local') ? 'local' : 'import';
                DB::table('supplier_scopes')->insert(['supplier_id' => $user->id, 'scope' => $scope, 'created_at' => now(), 'updated_at' => now()]);
            }
            $user->preference()->create([
                ...array_diff_key(config('user_preferences.defaults'), ['sidebar_revision' => true]),
                'dashboard_preferences' => [$audience => ['hidden' => [$audience.'.'.$hidden, $audience.'.'.$required], 'order' => []]],
            ]);
            $preferenceLookups = 0;
            $response = $this->actingAs($user)->get(route($route))->assertOk();
            $this->assertSame(1, $preferenceLookups, 'One preference query for '.$audience);
            $response->assertDontSee('data-dashboard-widget="'.$audience.'.'.$hidden.'"', false);
            $response->assertSee('data-dashboard-widget="'.$audience.'.'.$required.'"', false);
            $response->assertSee($requiredTitle)->assertSee($action);
            $response->assertSee('id="sidebar"', false);
        }
    }

    public function test_saved_order_renders_on_dashboard_with_one_preference_lookup(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->preference()->create([
            ...array_diff_key(config('user_preferences.defaults'), ['sidebar_revision' => true]),
            'dashboard_preferences' => ['admin' => ['hidden' => [], 'order' => ['admin.summary', 'admin.rates']]],
        ]);
        $lookups = 0;
        DB::listen(function ($query) use (&$lookups): void {
            if (str_contains(strtolower($query->sql), 'user_preferences')) {
                $lookups++;
            }
        });
        $response = $this->actingAs($user)->get(route('admin.dashboard'))->assertOk();
        $this->assertSame(1, $lookups);
        $html = $response->getContent();
        $this->assertLessThan(strpos($html, 'data-dashboard-widget="admin.rates"'), strpos($html, 'data-dashboard-widget="admin.summary"'));
    }

    public function test_default_dashboards_keep_the_column_widths_they_had_before_smart_span(): void
    {
        $cases = [
            ['admin', 'admin', 'admin.dashboard', ['admin.summary' => 12, 'admin.rates' => 8, 'admin.shortcuts' => 4, 'admin.notifications' => 12]],
            ['purchasing', 'purchasing', 'purchasing.dashboard', ['purchasing.exceptions' => 6, 'purchasing.metrics' => 6, 'purchasing.analytics' => 12]],
            ['supplier', 'supplier.import', 'supplier.dashboard', ['supplier.import.metrics' => 6, 'supplier.import.analytics' => 6]],
        ];

        foreach ($cases as [$role, $audience, $route, $widths]) {
            $response = $this->actingAs($this->dashboardUser($role, $audience))->get(route($route))->assertOk();
            foreach ($widths as $key => $span) {
                $response->assertSee('class="tw:min-w-0 tw:lg:col-span-'.$span.'" data-dashboard-widget="'.$key.'"', false);
            }
        }
    }

    public function test_hiding_or_moving_a_card_never_leaves_its_row_short(): void
    {
        $admin = $this->dashboardUser('admin', 'admin', ['admin' => ['hidden' => ['admin.shortcuts'], 'order' => []]]);
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
            ->assertDontSee('data-dashboard-widget="admin.shortcuts"', false)
            ->assertSee('class="tw:min-w-0 tw:lg:col-span-12" data-dashboard-widget="admin.rates"', false);

        $purchasing = $this->dashboardUser('purchasing', 'purchasing', ['purchasing' => [
            'hidden' => ['purchasing.metrics'],
            'order' => ['purchasing.exceptions', 'purchasing.metrics', 'purchasing.analytics'],
        ]]);
        $this->actingAs($purchasing)->get(route('purchasing.dashboard'))->assertOk()
            ->assertSee('class="tw:min-w-0 tw:lg:col-span-12" data-dashboard-widget="purchasing.exceptions"', false)
            ->assertDontSee('data-dashboard-widget="purchasing.metrics"', false);
    }

    public function test_purchasing_worklist_opens_the_pane_of_its_selected_tab(): void
    {
        $purchasing = $this->dashboardUser('purchasing', 'purchasing');
        $this->assertSelectedWorklistPane('purchasingQueueArrivals', $purchasing);

        PurchaseOrder::create([
            'supplier_id' => User::factory()->create(['role' => 'supplier'])->id,
            'currency' => 'USD',
            'po_number' => 'PO/TAB/001',
            'status' => 'active',
            'created_by' => $purchasing->id,
        ]);
        $this->assertSelectedWorklistPane('purchasingQueueAcknowledgements', $purchasing);
    }

    private function assertSelectedWorklistPane(string $expectedPane, User $user): void
    {
        $html = $this->actingAs($user)->get(route('purchasing.dashboard'))->assertOk()->getContent();
        foreach (['purchasingQueueArrivals', 'purchasingQueueAcknowledgements', 'purchasingQueueRequisitions'] as $pane) {
            $this->assertSame(1, preg_match('/<div[^>]*\bid="'.$pane.'"[^>]*>/', $html, $paneTag), $pane.' is rendered once');
            $this->assertSame($pane !== $expectedPane, (bool) preg_match('/\shidden(\s|>)/', $paneTag[0]), $pane.' visibility');
            $this->assertSame(1, preg_match('/<button[^>]*\bid="'.$pane.'-tab"[^>]*>/', $html, $tabTag), $pane.' tab is rendered once');
            $this->assertStringContainsString('aria-selected="'.($pane === $expectedPane ? 'true' : 'false').'"', $tabTag[0]);
        }
    }

    private function dashboardUser(string $role, string $audience, ?array $layouts = null): User
    {
        $user = User::factory()->create(['role' => $role]);
        if ($role === 'supplier') {
            $user->supplierScopes()->delete();
            DB::table('supplier_scopes')->insert([
                'supplier_id' => $user->id,
                'scope' => str_ends_with($audience, '.local') ? 'local' : 'import',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        if ($layouts !== null) {
            $user->preference()->create([
                ...array_diff_key(config('user_preferences.defaults'), ['sidebar_revision' => true]),
                'dashboard_preferences' => $layouts,
            ]);
        }

        return $user;
    }
}
