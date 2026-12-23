<?php

namespace Tests\Feature\MenuAccess;

use App\Exports\PurchaseOrdersExport;
use App\Models\ExchangeRate;
use App\Models\ExportJob;
use App\Models\Menu;
use App\Models\PaymentBatch;
use App\Models\PurchaseOrder;
use App\Models\SupplierAudit;
use App\Models\SupplierAuditTemplate;
use App\Models\SupplierScope;
use App\Models\User;
use App\Models\UserMenuOverride;
use App\Services\MenuAccess\MenuAccessService;
use App\Support\BusinessTime;
use App\Support\HashidCodec;
use App\Support\PortalContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MenuAccessEnforcementTest extends TestCase
{
    use RefreshDatabase;

    public function test_direct_url_returns_403_when_role_menu_is_revoked_and_recovers_on_user_allow(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $reqMenu = Menu::query()->where('slug', 'purchasing.requisitions')->firstOrFail();

        // Allowed by baseline
        $this->actingAs($purchasing)
            ->get(route('purchasing.requisitions.index'))
            ->assertOk();

        // Revoke at role level -> immediate 403 on HTML & AJAX/JSON endpoints
        app(MenuAccessService::class)->updateRolePermissions('purchasing', [$reqMenu->id => false], $admin);

        $this->actingAs($purchasing)
            ->get(route('purchasing.requisitions.index'))
            ->assertForbidden();

        $this->actingAs($purchasing)
            ->getJson(route('purchasing.requisitions.grid-data'))
            ->assertForbidden()
            ->assertJson(['success' => false]);

        // Allow override for this specific user -> immediate 200 again (cache invalidated)
        app(MenuAccessService::class)->updateUserOverrides($purchasing, [
            $reqMenu->id => UserMenuOverride::EFFECT_ALLOW,
        ], $admin);

        $this->actingAs($purchasing)
            ->get(route('purchasing.requisitions.index'))
            ->assertOk();
    }

    public function test_user_deny_override_blocks_direct_url_while_other_same_role_user_keeps_access(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qcBlocked = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qcAllowed = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $qcInspections = Menu::query()->where('slug', 'qc.inspections')->firstOrFail();

        app(MenuAccessService::class)->updateUserOverrides($qcBlocked, [
            $qcInspections->id => UserMenuOverride::EFFECT_DENY,
        ], $admin);

        $this->actingAs($qcBlocked)->get(route('qc.inspections.index'))->assertForbidden();
        $this->actingAs($qcAllowed)->get(route('qc.inspections.index'))->assertOk();
    }

    public function test_core_account_routes_stay_accessible_even_when_all_role_menus_are_denied(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $qcLeaves = Menu::query()->forProfile('qc')->where('node_type', Menu::TYPE_ITEM)->pluck('id')->all();
        app(MenuAccessService::class)->updateRolePermissions('qc', array_fill_keys($qcLeaves, false), $admin);

        $this->actingAs($qc)->get(route('qc.dashboard'))->assertForbidden();
        $this->actingAs($qc)->get(route('profile.edit'))->assertOk();
        $this->actingAs($qc)->get(route('profile.security'))->assertOk();
        $this->actingAs($qc)->get(route('profile.customization'))->assertOk();
        $this->actingAs($qc)->get(route('profile.notifications'))->assertOk();
        $this->actingAs($qc)->get(route('notifications.summary'))->assertOk();
    }

    public function test_feature_flag_disables_enforcement_for_emergency_rollback(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qcInspections = Menu::query()->where('slug', 'qc.inspections')->firstOrFail();

        app(MenuAccessService::class)->updateRolePermissions('qc', [$qcInspections->id => false], $admin);
        $this->actingAs($qc)->get(route('qc.inspections.index'))->assertForbidden();

        config(['menu_access.enforcement_enabled' => false]);
        $this->actingAs($qc)->get(route('qc.inspections.index'))->assertOk();
    }

    public function test_dual_scope_supplier_route_enforcement_respects_target_scope(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        SupplierScope::firstOrCreate(['supplier_id' => $supplier->id, 'scope' => PortalContext::SCOPE_IMPORT]);
        SupplierScope::firstOrCreate(['supplier_id' => $supplier->id, 'scope' => PortalContext::SCOPE_LOCAL]);

        $localInfo = Menu::query()->where('slug', 'supplier-local.information')->firstOrFail();
        app(MenuAccessService::class)->updateUserOverrides($supplier, [
            $localInfo->id => UserMenuOverride::EFFECT_DENY,
        ], $admin);

        $this->actingAs($supplier)
            ->withSession(['supplier_context' => PortalContext::SCOPE_IMPORT])
            ->get(route('local-supplier.information'))
            ->assertForbidden();

        $this->actingAs($supplier)
            ->withSession(['supplier_context' => PortalContext::SCOPE_IMPORT])
            ->get(route('supplier.announcements.index'))
            ->assertOk();
    }

    public function test_dual_scope_supplier_cannot_bypass_revoked_import_exports_or_conversations_by_switching_to_local_context(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        SupplierScope::firstOrCreate(['supplier_id' => $supplier->id, 'scope' => PortalContext::SCOPE_IMPORT]);
        SupplierScope::firstOrCreate(['supplier_id' => $supplier->id, 'scope' => PortalContext::SCOPE_LOCAL]);

        $exportsMenu = Menu::query()->where('slug', 'supplier-import.exports')->firstOrFail();
        $chatMenu = Menu::query()->where('slug', 'supplier-import.conversations')->firstOrFail();

        app(MenuAccessService::class)->updateUserOverrides($supplier, [
            $exportsMenu->id => UserMenuOverride::EFFECT_DENY,
            $chatMenu->id => UserMenuOverride::EFFECT_DENY,
        ], $admin);

        // Switching active context to local or unset must still block Import-scoped exports & conversations
        $this->actingAs($supplier)
            ->withSession(['supplier_context' => PortalContext::SCOPE_LOCAL])
            ->get(route('exports.index'))
            ->assertForbidden();

        $this->actingAs($supplier)
            ->get(route('exports.index'))
            ->assertForbidden();

        $this->actingAs($supplier)
            ->withSession(['supplier_context' => PortalContext::SCOPE_LOCAL])
            ->getJson(route('conversations.drawer.index'))
            ->assertForbidden();

        $this->actingAs($supplier)
            ->withSession(['supplier_context' => PortalContext::SCOPE_LOCAL])
            ->postJson(route('conversations.unmute.post', ['id' => HashidCodec::encode(1)]))
            ->assertForbidden();
    }

    public function test_revoked_module_blocks_lookup_endpoints_and_suppresses_zoom_source_urls(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $comparisonMenu = Menu::query()->where('slug', 'purchasing.comparison')->firstOrFail();
        $auditMenu = Menu::query()->where('slug', 'purchasing.supplier-audits')->firstOrFail();
        $periodsMenu = Menu::query()->where('slug', 'purchasing.periods')->firstOrFail();

        // Allowed by baseline
        $this->actingAs($purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'comparison_prs']))
            ->assertOk();
        $this->actingAs($purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'audit_suppliers']))
            ->assertOk();

        // Revoke comparison, supplier-audits, and periods for this purchasing account
        app(MenuAccessService::class)->updateUserOverrides($purchasing, [
            $comparisonMenu->id => UserMenuOverride::EFFECT_DENY,
            $auditMenu->id => UserMenuOverride::EFFECT_DENY,
            $periodsMenu->id => UserMenuOverride::EFFECT_DENY,
        ], $admin);

        // Module-specific lookups are immediately blocked
        $this->actingAs($purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'comparison_prs']))
            ->assertForbidden();
        $this->actingAs($purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'audit_suppliers']))
            ->assertForbidden();

        // Shared periods lookup still works for other active menus, but zoom source_url to revoked periods page is withheld
        $periodsColumns = $this->actingAs($purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'periods']))
            ->assertOk()
            ->json('columns');
        $nameCol = collect($periodsColumns)->firstWhere('key', 'name');
        $this->assertIsArray($nameCol);
        $this->assertArrayHasKey('source_url', $nameCol);
        $this->assertNull($nameCol['source_url']);

        // Revoking ALL menus for QC also blocks generic suppliers lookup
        $qcLeaves = Menu::query()->forProfile('qc')->where('node_type', Menu::TYPE_ITEM)->pluck('id')->all();
        app(MenuAccessService::class)->updateRolePermissions('qc', array_fill_keys($qcLeaves, false), $admin);
        $this->actingAs($qc)
            ->getJson(route('ui.lookups.index', ['entity' => 'suppliers']))
            ->assertForbidden();
    }

    public function test_revoked_module_blocks_context_panel_document_chain_endpoints(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        SupplierScope::firstOrCreate(['supplier_id' => $supplier->id, 'scope' => PortalContext::SCOPE_IMPORT]);

        $rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => BusinessTime::today()->toDateString(),
            'created_by' => $purchasing->id,
        ]);

        $po = PurchaseOrder::create([
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/MENU/001',
            'status' => 'active',
            'created_by' => $purchasing->id,
            'estimated_arrival' => BusinessTime::today()->addDays(7)->toDateString(),
        ]);

        $this->actingAs($purchasing)
            ->getJson(route('context-panel.show', ['entityType' => 'import-po', 'hash' => $po->hashid]))
            ->assertOk();

        // Revoke purchasing.purchase-orders -> context panel must return 403
        $poMenu = Menu::query()->where('slug', 'purchasing.purchase-orders')->firstOrFail();
        app(MenuAccessService::class)->updateUserOverrides($purchasing, [
            $poMenu->id => UserMenuOverride::EFFECT_DENY,
        ], $admin);

        $this->actingAs($purchasing)
            ->getJson(route('context-panel.show', ['entityType' => 'import-po', 'hash' => $po->hashid]))
            ->assertForbidden();

        // Owner supplier still allowed until their import PO/logistics menus are revoked
        $this->actingAs($supplier)
            ->getJson(route('context-panel.show', ['entityType' => 'import-po', 'hash' => $po->hashid]))
            ->assertOk();

        $supplierPoMenus = Menu::query()
            ->whereIn('slug', ['supplier-import.purchase-orders', 'supplier-import.shipments', 'supplier-import.claims'])
            ->pluck('id')
            ->all();
        app(MenuAccessService::class)->updateUserOverrides(
            $supplier,
            array_fill_keys($supplierPoMenus, UserMenuOverride::EFFECT_DENY),
            $admin,
        );

        $this->actingAs($supplier)
            ->getJson(route('context-panel.show', ['entityType' => 'import-po', 'hash' => $po->hashid]))
            ->assertForbidden();
    }

    public function test_revoked_module_blocks_export_helpers_definitions_presets_download_and_rerun(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $poMenu = Menu::query()->where('slug', 'purchasing.purchase-orders')->firstOrFail();

        $exportJob = ExportJob::create([
            'user_id' => $purchasing->id,
            'label' => 'Purchase Orders Export',
            'export_class' => PurchaseOrdersExport::class,
            'export_args' => [],
            'file_name' => 'po.xlsx',
            'format' => 'xlsx',
            'status' => ExportJob::STATUS_COMPLETED,
            'disk' => 'local',
            'file_path' => 'exports/nonexistent.xlsx',
        ]);

        // Revoke purchasing.purchase-orders (keep purchasing.exports active)
        app(MenuAccessService::class)->updateUserOverrides($purchasing, [
            $poMenu->id => UserMenuOverride::EFFECT_DENY,
        ], $admin);

        $this->actingAs($purchasing)
            ->postJson(route('exports.preview-count'), ['export_key' => 'purchasing.po'])
            ->assertForbidden();

        $this->actingAs($purchasing)
            ->getJson(route('exports.search-suggestions', ['export_key' => 'purchasing.po']))
            ->assertForbidden();

        $this->actingAs($purchasing)
            ->getJson(route('exports.document-lookup', ['export_key' => 'purchasing.po']))
            ->assertForbidden();

        $this->actingAs($purchasing)
            ->getJson(route('exports.definitions.show', ['exportKey' => 'purchasing.po']))
            ->assertNotFound();

        $this->actingAs($purchasing)
            ->getJson(route('export-presets.index', ['export_key' => 'purchasing.po']))
            ->assertNotFound();

        $this->actingAs($purchasing)
            ->get(route('exports.download', $exportJob))
            ->assertForbidden();

        $this->actingAs($purchasing)
            ->postJson(route('exports.rerun', $exportJob))
            ->assertForbidden();
    }

    public function test_sibling_drp_category_revocation_blocks_shared_batch_routes(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $draftSupplierBatch = PaymentBatch::create([
            'batch_number' => 'DRP-SUP-DRAFT-001',
            'batch_type' => PaymentBatch::TYPE_SUPPLIER,
            'status' => PaymentBatch::STATUS_DRAFT,
            'total_subtotal' => 1000000,
            'total_bank_fee' => 0,
            'total_net_amount' => 1000000,
            'created_by' => $finance->id,
        ]);

        $finalizedSupplierBatch = PaymentBatch::create([
            'batch_number' => 'DRP-SUP-FIN-001',
            'batch_type' => PaymentBatch::TYPE_SUPPLIER,
            'status' => PaymentBatch::STATUS_FINALIZED,
            'total_subtotal' => 1000000,
            'total_bank_fee' => 0,
            'total_net_amount' => 1000000,
            'created_by' => $finance->id,
            'finalized_by' => $finance->id,
            'finalized_at' => now(),
        ]);

        $draftGaBatch = PaymentBatch::create([
            'batch_number' => 'DRP-GA-DRAFT-001',
            'batch_type' => PaymentBatch::TYPE_GA,
            'status' => PaymentBatch::STATUS_DRAFT,
            'total_subtotal' => 500000,
            'total_bank_fee' => 0,
            'total_net_amount' => 500000,
            'created_by' => $finance->id,
        ]);

        // Revoke ONLY finance.drp-supplier (keep finance.drp-ga & finance.drp-paid active)
        $drpSupplierMenu = Menu::query()->where('slug', 'finance.drp-supplier')->firstOrFail();
        app(MenuAccessService::class)->updateUserOverrides($finance, [
            $drpSupplierMenu->id => UserMenuOverride::EFFECT_DENY,
        ], $admin);

        // Draft Supplier DRP batch MUST return 403 on view & finalize (no sibling bypass via drp-ga / drp-paid)
        $this->actingAs($finance)->get(route('finance.drp.show', $draftSupplierBatch))->assertForbidden();
        $this->actingAs($finance)->post(route('finance.drp.finalize', $draftSupplierBatch))->assertForbidden();

        // Draft GA DRP batch remains accessible
        $this->actingAs($finance)->get(route('finance.drp.show', $draftGaBatch))->assertOk();

        // Finalized Supplier DRP batch stays viewable via finance.drp-paid, but cannot be cancelled without drp-supplier
        $this->actingAs($finance)->get(route('finance.drp.show', $finalizedSupplierBatch))->assertOk();
        $this->actingAs($finance)
            ->post(route('finance.drp.cancel', $finalizedSupplierBatch), ['reason' => 'Unauthorized cancel'])
            ->assertForbidden();
    }

    public function test_blocked_local_supplier_smart_landing_fallback_skips_audit_blocked_submit_invoice(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $localSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        SupplierScope::query()->where('supplier_id', $localSupplier->id)->delete();
        SupplierScope::create(['supplier_id' => $localSupplier->id, 'scope' => PortalContext::SCOPE_LOCAL]);

        $template = SupplierAuditTemplate::firstOrCreate(
            ['code' => SupplierAuditTemplate::CODE_ISO, 'version' => 1],
            [
                'title' => 'ISO Audit Template',
                'scoring_scheme' => SupplierAuditTemplate::SCHEME_YES_NO,
                'is_active' => true,
            ],
        );

        SupplierAudit::create([
            'supplier_id' => $localSupplier->id,
            'supplier_audit_template_id' => $template->id,
            'period_label' => '2026-Q1',
            'due_date' => BusinessTime::today()->subDays(5)->toDateString(),
            'status' => SupplierAudit::STATUS_ASSIGNED,
            'assigned_by' => $admin->id,
            'assigned_at' => BusinessTime::now()->subDays(15),
        ]);

        // Deny dashboard so Smart Landing Fallback runs; submit-invoice is audit-blocked so it must skip to invoices.index
        $dashMenu = Menu::query()->where('slug', 'supplier-local.dashboard')->firstOrFail();
        app(MenuAccessService::class)->updateUserOverrides($localSupplier, [
            $dashMenu->id => UserMenuOverride::EFFECT_DENY,
        ], $admin);

        $this->actingAs($localSupplier)
            ->get(route('dashboard'))
            ->assertRedirect(route('local-supplier.invoices.index'));
    }
}
