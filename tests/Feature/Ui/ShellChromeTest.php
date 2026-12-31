<?php

namespace Tests\Feature\Ui;

use App\Models\MaintenanceRecord;
use App\Models\MaintenanceRecordModule;
use App\Models\User;
use App\Services\Maintenance\MaintenanceResolver;
use App\Support\PortalContext;
use App\Support\Ui\ShellChrome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ShellChromeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        ShellChrome::resetCaches();
        MaintenanceResolver::forgetCache();
    }

    public function test_flag_off_preserves_legacy_shell_without_right_rail_or_status_bar(): void
    {
        config()->set('ui.shell_chrome.enabled', false);
        config()->set('ui.environment_tag.enabled', true);
        config()->set('app.env', 'staging');

        $user = User::factory()->create(['role' => 'purchasing']);

        $this->actingAs($user)
            ->get(route('purchasing.shipments.index'))
            ->assertOk()
            ->assertDontSee('id="shellRightRail"', false)
            ->assertDontSee('id="shellStatusBar"', false)
            ->assertDontSee('id="shellUtilityDrawer"', false)
            ->assertDontSee('data-shell-mobile-tools-open', false)
            ->assertSee('ui-environment-tag--navbar', false)
            ->assertDontSee('ui-environment-tag--statusbar', false)
            ->assertSee('data-chat-drawer', false);
    }

    public function test_flag_on_renders_right_rail_status_bar_drawer_and_consolidates_topbar(): void
    {
        config()->set('ui.shell_chrome.enabled', true);
        config()->set('ui.environment_tag.enabled', true);
        config()->set('app.env', 'staging');

        $user = User::factory()->create(['role' => 'purchasing']);

        $response = $this->actingAs($user)
            ->get(route('purchasing.shipments.index'));

        $response->assertOk()
            ->assertSee('data-shell-chrome="true"', false)
            ->assertSee('id="shellRightRail"', false)
            ->assertDontSee('shell-right-rail__footer', false)
            ->assertSee('role="toolbar"', false)
            ->assertSee('aria-orientation="vertical"', false)
            ->assertSee('focusgroup="toolbar wrap block"', false)
            ->assertSee('id="shellStatusBar"', false)
            ->assertSee('id="shellUtilityDrawer"', false)
            ->assertSee('shell-rail-topbar-toggle', false)
            ->assertSee('data-shell-rail-collapse', false)
            ->assertSee('data-shell-mobile-tools-open', false)
            ->assertSee('ui-environment-tag--statusbar', false)
            ->assertDontSee('ui-environment-tag--navbar', false)
            ->assertSee('name="adasi-session-code"', false)
            ->assertSee('data-shell-tool="context"', false)
            ->assertSee('data-shell-tool="chat"', false)
            ->assertSee('data-shell-tool="shortcuts"', false)
            ->assertSee('data-shell-tool="jobs"', false)
            ->assertDontSee('data-shell-tool="announcements"', false)
            ->assertSee('data-shell-tool="help"', false);

        // Toggle button sits in Topbar immediately after the user account dropdown trigger
        $html = $response->getContent();
        $userMenuPos = strpos($html, 'id="topbarUserMenuPopover"');
        $togglePos = strpos($html, 'shell-rail-topbar-toggle');
        $navEndPos = strpos($html, '</nav>', (int) $userMenuPos);
        $this->assertNotFalse($userMenuPos);
        $this->assertNotFalse($togglePos);
        $this->assertNotFalse($navEndPos);
        $this->assertGreaterThan($userMenuPos, $togglePos);
        $this->assertLessThan($navEndPos, $togglePos);

        // Workspace Shell aligns #shellRightRail beside .shell-workspace-main (starting at workspace tab bar)
        config()->set('ui.workspace_shell.enabled', true);
        $shellHtml = $this->actingAs($user)
            ->get(route('purchasing.shipments.index'))
            ->assertOk()
            ->getContent();

        $bodyPos = strpos($shellHtml, 'data-shell-workspace-body');
        $mainPos = strpos($shellHtml, 'data-shell-workspace-main');
        $sessionBarPos = strpos($shellHtml, 'workspace-sessionbar');
        $railPos = strpos($shellHtml, 'id="shellRightRail"');
        $this->assertNotFalse($bodyPos);
        $this->assertNotFalse($mainPos);
        $this->assertNotFalse($sessionBarPos);
        $this->assertNotFalse($railPos);
        $this->assertLessThan($mainPos, $bodyPos);
        $this->assertLessThan($sessionBarPos, $mainPos);
        $this->assertLessThan($railPos, $sessionBarPos);
    }

    public function test_environment_tag_remains_fail_closed_in_production_inside_status_bar(): void
    {
        config()->set('ui.shell_chrome.enabled', true);
        config()->set('ui.environment_tag.enabled', true);
        config()->set('ui.environment_tag.label', 'LEAKED');
        config()->set('app.env', 'production');

        $user = User::factory()->create(['role' => 'purchasing']);

        $this->actingAs($user)
            ->get(route('purchasing.shipments.index'))
            ->assertOk()
            ->assertSee('id="shellStatusBar"', false)
            ->assertDontSee('data-environment-tag=', false)
            ->assertDontSee('LEAKED', false);
    }

    public function test_workspace_embed_never_renders_outer_shell_chrome_but_retains_session_meta(): void
    {
        config()->set('ui.workspace_shell.enabled', true);
        config()->set('ui.shell_chrome.enabled', true);

        $user = User::factory()->create(['role' => 'purchasing']);

        $this->actingAs($user)
            ->get(route('purchasing.shipments.index', ['_embed' => 1]))
            ->assertOk()
            ->assertSee('data-workspace-embed="true"', false)
            ->assertSee('name="adasi-session-code"', false)
            ->assertDontSee('id="shellRightRail"', false)
            ->assertDontSee('id="shellStatusBar"', false)
            ->assertDontSee('id="shellUtilityDrawer"', false);
    }

    public function test_non_shell_authenticated_page_renders_shell_chrome_and_guest_login_never_does(): void
    {
        config()->set('ui.shell_chrome.enabled', true);

        $this->get(route('login'))
            ->assertOk()
            ->assertDontSee('id="shellRightRail"', false)
            ->assertDontSee('id="shellStatusBar"', false)
            ->assertDontSee('id="shellUtilityDrawer"', false);

        $user = User::factory()->create(['role' => 'purchasing']);

        $this->actingAs($user)
            ->get(route('profile.security'))
            ->assertOk()
            ->assertSee('id="shellRightRail"', false)
            ->assertSee('id="shellStatusBar"', false)
            ->assertSee('prosec000m000', false);
    }

    public function test_capabilities_enforce_role_and_supplier_scope_boundaries(): void
    {
        config()->set('ui.shell_chrome.enabled', true);

        $makeRequest = function (string $routeName): Request {
            $request = Request::create('/test-shell-chrome', 'GET');
            $route = Route::getRoutes()->getByName($routeName);
            $request->setRouteResolver(static fn () => $route);

            return $request;
        };

        // 1. Purchasing: chat + exports + local imports, no announcements
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $pPayload = ShellChrome::payloadFor($purchasing, $makeRequest('purchasing.dashboard'));
        $this->assertTrue($pPayload['capabilities']['chat']);
        $this->assertTrue($pPayload['capabilities']['exports']);
        $this->assertTrue($pPayload['capabilities']['localImports']);
        $this->assertTrue($pPayload['capabilities']['jobs']);
        $this->assertFalse($pPayload['capabilities']['announcements']);

        // 2. Import-only Supplier: chat + exports + import announcements, no local imports
        $importSupplier = User::factory()->create(['role' => 'supplier']);
        $importSupplier->supplierScopes()->delete();
        $importSupplier->supplierScopes()->create(['scope' => PortalContext::SCOPE_IMPORT]);
        session(['supplier_context' => PortalContext::SCOPE_IMPORT]);
        $isPayload = ShellChrome::payloadFor($importSupplier, $makeRequest('supplier.dashboard'));
        $this->assertTrue($isPayload['capabilities']['chat']);
        $this->assertTrue($isPayload['capabilities']['exports']);
        $this->assertFalse($isPayload['capabilities']['localImports']);
        $this->assertTrue($isPayload['capabilities']['jobs']);
        $this->assertTrue($isPayload['capabilities']['announcements']);
        $this->assertStringContainsString('/supplier/announcements/grid-data', (string) $isPayload['urls']['announcementsFeed']);

        // 3. Local-only Supplier: NO chat, NO exports (EnforceSupplierDomain), NO local imports, YES local announcements
        $localSupplier = User::factory()->create(['role' => 'supplier']);
        $localSupplier->supplierScopes()->delete();
        $localSupplier->supplierScopes()->create(['scope' => PortalContext::SCOPE_LOCAL]);
        session(['supplier_context' => PortalContext::SCOPE_LOCAL]);
        $lsPayload = ShellChrome::payloadFor($localSupplier, $makeRequest('local-supplier.dashboard'));
        $this->assertFalse($lsPayload['capabilities']['chat']);
        $this->assertFalse($lsPayload['capabilities']['exports']);
        $this->assertFalse($lsPayload['capabilities']['localImports']);
        $this->assertFalse($lsPayload['capabilities']['jobs']);
        $this->assertTrue($lsPayload['capabilities']['announcements']);
        $this->assertStringContainsString('/local-supplier/information/grid-data', (string) $lsPayload['urls']['announcementsFeed']);

        // 4. Dual-scope Supplier in local context: NO chat, local announcements feed
        $dualSupplier = User::factory()->create(['role' => 'supplier']);
        $dualSupplier->supplierScopes()->firstOrCreate(['scope' => PortalContext::SCOPE_IMPORT]);
        $dualSupplier->supplierScopes()->firstOrCreate(['scope' => PortalContext::SCOPE_LOCAL]);
        session(['supplier_context' => PortalContext::SCOPE_LOCAL]);
        $dualLocal = ShellChrome::payloadFor($dualSupplier, $makeRequest('local-supplier.dashboard'));
        $this->assertFalse($dualLocal['capabilities']['chat']);
        $this->assertTrue($dualLocal['capabilities']['announcements']);
        $this->assertStringContainsString('/local-supplier/information/grid-data', (string) $dualLocal['urls']['announcementsFeed']);
        $this->assertSame('local', $dualLocal['portalScope']);

        // 5. Finance: NO chat, YES exports + local imports, NO announcements
        $finance = User::factory()->create(['role' => 'finance']);
        $fPayload = ShellChrome::payloadFor($finance, $makeRequest('finance.dashboard'));
        $this->assertFalse($fPayload['capabilities']['chat']);
        $this->assertTrue($fPayload['capabilities']['exports']);
        $this->assertTrue($fPayload['capabilities']['localImports']);
        $this->assertTrue($fPayload['capabilities']['jobs']);
        $this->assertFalse($fPayload['capabilities']['announcements']);

        // 6. GA: NO chat, YES exports, NO local imports, NO announcements
        $ga = User::factory()->create(['role' => 'ga']);
        $gaPayload = ShellChrome::payloadFor($ga, $makeRequest('ga.dashboard'));
        $this->assertFalse($gaPayload['capabilities']['chat']);
        $this->assertTrue($gaPayload['capabilities']['exports']);
        $this->assertFalse($gaPayload['capabilities']['localImports']);
        $this->assertTrue($gaPayload['capabilities']['jobs']);
        $this->assertFalse($gaPayload['capabilities']['announcements']);

        // 7. QC: NO chat, YES exports, NO local imports, NO announcements
        $qc = User::factory()->create(['role' => 'qc']);
        $qcPayload = ShellChrome::payloadFor($qc, $makeRequest('qc.dashboard'));
        $this->assertFalse($qcPayload['capabilities']['chat']);
        $this->assertTrue($qcPayload['capabilities']['exports']);
        $this->assertFalse($qcPayload['capabilities']['localImports']);
        $this->assertFalse($qcPayload['capabilities']['announcements']);

        // 8. Employee: NO chat, NO exports, NO local imports, NO announcements
        $employee = User::factory()->create(['role' => 'employee']);
        $empPayload = ShellChrome::payloadFor($employee, $makeRequest('employee.claims.index'));
        $this->assertFalse($empPayload['capabilities']['chat']);
        $this->assertFalse($empPayload['capabilities']['exports']);
        $this->assertFalse($empPayload['capabilities']['localImports']);
        $this->assertFalse($empPayload['capabilities']['jobs']);
        $this->assertFalse($empPayload['capabilities']['announcements']);

        // 9. Admin: NO chat, YES exports + local imports + admin announcements
        $admin = User::factory()->create(['role' => 'admin']);
        $adminPayload = ShellChrome::payloadFor($admin, $makeRequest('admin.dashboard'));
        $this->assertFalse($adminPayload['capabilities']['chat']);
        $this->assertTrue($adminPayload['capabilities']['exports']);
        $this->assertTrue($adminPayload['capabilities']['localImports']);
        $this->assertTrue($adminPayload['capabilities']['jobs']);
        $this->assertTrue($adminPayload['capabilities']['announcements']);
        $this->assertStringContainsString('/admin/announcements/grid-data', (string) $adminPayload['urls']['announcementsFeed']);
    }

    public function test_upcoming_maintenance_notice_is_scoped_by_user_role_and_supplier_domain(): void
    {
        config()->set('ui.shell_chrome.enabled', true);

        $admin = User::factory()->create(['role' => 'admin']);
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $finance = User::factory()->create(['role' => 'finance']);

        $importSupplier = User::factory()->create(['role' => 'supplier']);
        $importSupplier->supplierScopes()->delete();
        $importSupplier->supplierScopes()->create(['scope' => PortalContext::SCOPE_IMPORT]);

        $localSupplier = User::factory()->create(['role' => 'supplier']);
        $localSupplier->supplierScopes()->delete();
        $localSupplier->supplierScopes()->create(['scope' => PortalContext::SCOPE_LOCAL]);

        // Scheduled import-module maintenance within 7 days
        $importMaint = MaintenanceRecord::create([
            'type' => MaintenanceRecord::TYPE_MODULE,
            'status' => MaintenanceRecord::STATUS_SCHEDULED,
            'title' => 'Import PO Sync Maintenance',
            'description' => 'Database indexing window.',
            'starts_at' => now()->addDays(2),
            'estimated_end_at' => now()->addDays(2)->addHours(2),
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
        MaintenanceRecordModule::create([
            'maintenance_record_id' => $importMaint->id,
            'module_key' => 'import.purchase_orders',
        ]);

        // Draft and > 7 days scheduled records must never appear
        MaintenanceRecord::create([
            'type' => MaintenanceRecord::TYPE_GLOBAL,
            'status' => MaintenanceRecord::STATUS_DRAFT,
            'title' => 'Draft Should Hide',
            'description' => 'Internal draft note.',
            'starts_at' => now()->addDay(),
            'estimated_end_at' => now()->addDay()->addHours(2),
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
        MaintenanceRecord::create([
            'type' => MaintenanceRecord::TYPE_GLOBAL,
            'status' => MaintenanceRecord::STATUS_SCHEDULED,
            'title' => 'Far Future Maintenance',
            'description' => 'Beyond 7-day notice window.',
            'starts_at' => now()->addDays(14),
            'estimated_end_at' => now()->addDays(14)->addHours(2),
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        MaintenanceResolver::forgetCache();
        $resolver = app(MaintenanceResolver::class);

        $this->assertSame('Import PO Sync Maintenance', $resolver->upcomingNoticeFor($purchasing)['title'] ?? null);
        $this->assertSame('Import PO Sync Maintenance', $resolver->upcomingNoticeFor($importSupplier)['title'] ?? null);
        $this->assertNull($resolver->upcomingNoticeFor($localSupplier));
        $this->assertNull($resolver->upcomingNoticeFor($finance));

        // Status bar renders the popover when an applicable scheduled notice exists
        $this->actingAs($purchasing)
            ->get(route('purchasing.shipments.index'))
            ->assertOk()
            ->assertSee('data-statusbar-maintenance', false)
            ->assertSee('id="shellMaintenancePopover"', false)
            ->assertSee('Import PO Sync Maintenance');

        // Finance must not see the import-only maintenance pill
        $this->actingAs($finance)
            ->get(route('finance.dashboard'))
            ->assertOk()
            ->assertDontSee('data-statusbar-maintenance', false)
            ->assertDontSee('Import PO Sync Maintenance');
    }
}
