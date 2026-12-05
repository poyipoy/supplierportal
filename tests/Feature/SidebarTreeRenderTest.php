<?php

namespace Tests\Feature;

use App\Models\SupplierScope;
use App\Models\User;
use App\Support\PageRegistry;
use App\Support\PortalContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SidebarTreeRenderTest extends TestCase
{
    use RefreshDatabase;

    private function assertTriggerExpanded(string $html, string $groupId, bool $expected): void
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query(sprintf('//*[@data-sidebar-group-trigger="%s"]', $groupId));
        $this->assertGreaterThan(0, $nodes->length, "Expected sidebar group trigger [{$groupId}] to exist.");

        /** @var \DOMElement $trigger */
        $trigger = $nodes->item(0);
        $this->assertSame(
            $expected ? 'true' : 'false',
            $trigger->getAttribute('aria-expanded'),
            "Expected sidebar group [{$groupId}] aria-expanded to be ".($expected ? 'true' : 'false').'.'
        );
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);

        return new \DOMXPath($dom);
    }

    /** A leaf link rendered directly in the role tree (not nested in any group). */
    private function assertTopLevelLeaf(string $html, string $routeName): void
    {
        $nodes = $this->xpath($html)->query(sprintf(
            '//nav[contains(@class,"sidebar-menu")]//a[@data-sidebar-level="1" and @href="%s" and not(ancestor::*[@data-sidebar-group])]',
            PageRegistry::url($routeName),
        ));
        $this->assertGreaterThan(0, $nodes->length, "Expected [{$routeName}] to render as a top-level sidebar leaf.");
    }

    private function assertLinkInsideGroup(string $html, string $groupId, string $routeName): void
    {
        $nodes = $this->xpath($html)->query(sprintf(
            '//*[@id="sidebar-panel-%s"]//a[@href="%s"]',
            $groupId,
            PageRegistry::url($routeName),
        ));
        $this->assertGreaterThan(0, $nodes->length, "Expected [{$routeName}] inside sidebar group [{$groupId}].");
    }

    /** Expanded tree triggers are plain disclosures; aria-haspopup is only added by JS in rail mode. */
    private function assertNoSsrHaspopupOnGroupTriggers(string $html): void
    {
        $nodes = $this->xpath($html)->query('//button[@data-sidebar-group-trigger and @aria-haspopup]');
        $this->assertSame(0, $nodes->length, 'Sidebar group triggers must not render aria-haspopup server-side.');
    }

    public function test_purchasing_sidebar_renders_hierarchical_l1_l2_tree_with_ssr_active_branch_expanded(): void
    {
        $user = User::factory()->create([
            'role' => 'purchasing',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $response = $this->actingAs($user)->get(route('purchasing.requisitions.index'));

        $response->assertOk();
        $response->assertSee('id="sidebarRailFlyoutHost"', false);
        $response->assertSee('data-sidebar-group="purchasing-procurement"', false);
        $response->assertSee('data-sidebar-group="purchasing-sourcing"', false);
        $response->assertSee('data-sidebar-group="purchasing-logistics"', false);
        $response->assertSee('data-sidebar-group="purchasing-local"', false);
        $response->assertSee('data-sidebar-group="purchasing-drp"', false);
        $response->assertSee('data-sidebar-group="purchasing-master"', false);
        $response->assertSee('data-sidebar-group="purchasing-suppliers"', false);
        $response->assertSee('data-sidebar-group="purchasing-reporting"', false);

        // Active route (purchasing.requisitions.index) opens its L1 and L2 ancestors in SSR HTML
        $html = $response->getContent();
        $this->assertTriggerExpanded($html, 'purchasing-procurement', true);
        $this->assertTriggerExpanded($html, 'purchasing-sourcing', true);
        $this->assertTriggerExpanded($html, 'purchasing-master', false);

        $this->assertStringNotContainsString('data-sidebar-group="purchasing-overview"', $html);
        $this->assertStringNotContainsString('data-sidebar-group="purchasing-collaboration"', $html);
        $this->assertTopLevelLeaf($html, 'purchasing.dashboard');
        $this->assertLinkInsideGroup($html, 'purchasing-logistics', 'purchasing.claims.index');
        $this->assertLinkInsideGroup($html, 'purchasing-suppliers', 'purchasing.import-suppliers.index');
        $this->assertLinkInsideGroup($html, 'purchasing-suppliers', 'purchasing.local-vendors.index');
        $this->assertLinkInsideGroup($html, 'purchasing-suppliers', 'supplier-registrations.index');
        $this->assertLinkInsideGroup($html, 'purchasing-local', 'purchasing.local-procurement.index');
        $this->assertNoSsrHaspopupOnGroupTriggers($html);
    }

    public function test_approval_queues_render_directly_below_dashboard_before_role_groups(): void
    {
        $user = User::factory()->create([
            'role' => 'finance',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $html = $this->actingAs($user)->get(route('finance.dashboard'))->assertOk()->getContent();

        $approval = strpos($html, 'data-sidebar-approval="dept-head"');
        $this->assertNotFalse($approval, 'Finance sees the Dept Head escalation queue.');
        $this->assertLessThan(strpos($html, 'data-sidebar-group="finance-ap"'), $approval);
        $this->assertTopLevelLeaf($html, 'finance.dashboard');
        $this->assertTopLevelLeaf($html, 'finance.approval-settings.index');
        $this->assertLinkInsideGroup($html, 'finance-master', 'supplier-registrations.index');
    }

    public function test_finance_sidebar_renders_direct_dashboard_and_nested_drp_branch(): void
    {
        $user = User::factory()->create([
            'role' => 'finance',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $response = $this->actingAs($user)->get(route('finance.drp.supplier'));

        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString('data-sidebar-group="finance-ap"', $html);
        $this->assertStringContainsString('data-sidebar-group="finance-drp"', $html);
        $this->assertStringContainsString('data-sidebar-group="finance-master"', $html);
        $this->assertTriggerExpanded($html, 'finance-ap', true);
        $this->assertTriggerExpanded($html, 'finance-drp', true);
    }

    public function test_finance_master_data_children_do_not_repeat_the_master_data_label(): void
    {
        $user = User::factory()->create([
            'role' => 'finance',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $html = $this->actingAs($user)->get(route('finance.vendor-master.index'))->assertOk()->getContent();

        $start = strpos($html, 'id="sidebar-panel-finance-master"');
        $this->assertNotFalse($start, 'Finance Master Data panel must render.');
        $panel = substr($html, $start, strpos($html, '</ul>', $start) - $start);

        $this->assertStringNotContainsString(__('navigation.master_data'), $panel);

        // The L1 rail icon carries the collapsed-only name tooltip (gated by data-sidebar-tooltip).
        $this->assertMatchesRegularExpression(
            '/data-sidebar-group-trigger="finance-master"[^>]*data-sidebar-tooltip[^>]*data-ui-tooltip="'.preg_quote(e(__('navigation.master_data')), '/').'"/s',
            $html,
        );
        foreach (['master_po_gr', 'master_invoices', 'master_vendor', 'master_employees'] as $key) {
            $this->assertStringContainsString(e(__('navigation.sidebar_tree.'.$key)).'</span>', $panel);
        }
    }

    public function test_supplier_import_and_local_scopes_render_distinct_scoped_trees(): void
    {
        $supplier = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        SupplierScope::firstOrCreate(['supplier_id' => $supplier->id, 'scope' => PortalContext::SCOPE_IMPORT]);
        SupplierScope::firstOrCreate(['supplier_id' => $supplier->id, 'scope' => PortalContext::SCOPE_LOCAL]);

        $importResponse = $this->actingAs($supplier)
            ->withSession(['supplier_context' => PortalContext::SCOPE_IMPORT])
            ->get(route('supplier.purchase-orders.index'));

        $importResponse->assertOk();
        $importHtml = $importResponse->getContent();
        $this->assertStringContainsString('data-sidebar-scope="import"', $importHtml);
        $this->assertStringContainsString('data-sidebar-group="supplier-import-business"', $importHtml);
        $this->assertStringContainsString('data-sidebar-group="supplier-import-orders"', $importHtml);
        $this->assertTriggerExpanded($importHtml, 'supplier-import-business', true);
        $this->assertStringNotContainsString('data-sidebar-group="supplier-import-overview"', $importHtml);
        $this->assertTopLevelLeaf($importHtml, 'supplier.dashboard');
        $this->assertLinkInsideGroup($importHtml, 'supplier-import-orders', 'supplier.outstanding-materials.index');

        $localResponse = $this->actingAs($supplier)
            ->withSession(['supplier_context' => PortalContext::SCOPE_LOCAL])
            ->get(route('local-supplier.invoices.index'));

        $localResponse->assertOk();
        $localHtml = $localResponse->getContent();
        $this->assertStringContainsString('data-sidebar-scope="local"', $localHtml);
        $this->assertStringContainsString('data-sidebar-group="supplier-local-invoice"', $localHtml);
        $this->assertStringContainsString('data-sidebar-group="supplier-local-info"', $localHtml);
        $this->assertTriggerExpanded($localHtml, 'supplier-local-invoice', true);
        $this->assertLinkInsideGroup($localHtml, 'supplier-local-invoice', 'local-supplier.purchase-orders.index');
        $this->assertTopLevelLeaf($localHtml, 'local-supplier.information');
        $this->assertMatchesRegularExpression(
            '/href="'.preg_quote(e(PageRegistry::url('local-supplier.information')), '/').'".*?'.preg_quote(e(__('navigation.adasi_information')), '/').'<\/span>/s',
            $localHtml,
        );
    }

    public function test_admin_and_compact_roles_render_expected_tree_or_direct_links(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $adminResponse = $this->actingAs($admin)->get(route('admin.users.index'));
        $adminResponse->assertOk();
        $this->assertStringContainsString('data-sidebar-group="admin-administration"', $adminResponse->getContent());
        $this->assertStringContainsString('data-sidebar-group="admin-users-system"', $adminResponse->getContent());
        $this->assertStringContainsString('data-sidebar-group="admin-master-data"', $adminResponse->getContent());
        $this->assertTopLevelLeaf($adminResponse->getContent(), 'exports.index');
        $this->assertNoSsrHaspopupOnGroupTriggers($adminResponse->getContent());

        $qc = User::factory()->create([
            'role' => 'qc',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $qcResponse = $this->actingAs($qc)->get(route('qc.dashboard'));
        $qcResponse->assertOk();
        $this->assertStringContainsString('sidebar-link--l1', $qcResponse->getContent());
        $this->assertStringNotContainsString('data-sidebar-level="2"', $qcResponse->getContent());
    }
}
