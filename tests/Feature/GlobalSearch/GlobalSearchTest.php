<?php

namespace Tests\Feature\GlobalSearch;

use App\Models\MaintenanceRecord;
use App\Models\Menu;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\User;
use App\Models\UserMenuOverride;
use App\Services\GlobalSearch\GlobalSearchService;
use App\Services\MenuAccess\MenuAccessService;
use App\Support\PortalPath;
use App\Support\StatusHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Maintenance\MaintenanceFixtures;
use Tests\TestCase;

class GlobalSearchTest extends TestCase
{
    use GlobalSearchDocuments;
    use MaintenanceFixtures {
        MaintenanceFixtures::admin as maintenanceAdmin;
    }
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createActors();
        $this->createDocuments();
    }

    public function test_each_role_finds_only_its_own_types_and_every_url_opens(): void
    {
        $ownClaim = $this->docs['claim.owner']->claim_number;
        $otherClaim = $this->docs['claim.other']->claim_number;
        $vendors = ['PT Zqx Other Metals', 'PT Zqx Owner Steel'];
        $claims = ['GAC/ZQX/001', 'GAC/ZQX/002', 'GAC/ZQX/003'];
        $local = [
            'local_po' => ['LPO/ZQX/001', 'LPO/ZQX/002'],
            'local_invoice' => ['INV-ZQX-001', 'INV-ZQX-002'],
        ];
        $batches = ['DRP/ZQX/001', 'DRP/ZQX/002'];

        $matrix = [
            'admin' => [$this->admin, ['import_pr' => ['REQ/ZQX/001', 'REQ/ZQX/002', 'REQ/ZQX/DRAFT'], 'ga_claim' => ['GAC/ZQX/003']]],
            'purchasing' => [$this->purchasing, [
                'import_pr' => ['REQ/ZQX/001', 'REQ/ZQX/002', 'REQ/ZQX/DRAFT'],
                'import_po' => ['PO/ZQX/001', 'PO/ZQX/002'],
                'shipment' => ['SHP/ZQX/001', 'SHP/ZQX/002'],
                'material_claim' => [$ownClaim, $otherClaim],
                ...$local,
                'payment_voucher' => ['PV/ZQX/002'],
                'drp_batch' => $batches,
                'ga_claim' => $claims,
                'import_supplier' => $vendors,
                'local_vendor' => $vendors,
            ]],
            'finance' => [$this->finance, [
                ...$local,
                'payment_voucher' => ['PV/ZQX/001', 'PV/ZQX/002', 'PV/ZQX/003'],
                'invoice_voucher' => ['VB/ZQX/001'],
                'drp_batch' => $batches,
                'ga_claim' => $claims,
                'local_vendor' => $vendors,
            ]],
            'accounting' => [$this->accounting, ['local_invoice' => $local['local_invoice']]],
            'ga' => [$this->ga, ['payment_voucher' => ['PV/ZQX/003'], 'ga_claim' => $claims]],
            'qc' => [$this->qc, ['import_po' => ['PO/ZQX/001', 'PO/ZQX/002']]],
            'employee' => [$this->employeeUser, ['ga_claim' => ['GAC/ZQX/001']]],
            'supplier' => [$this->owner, [
                'import_pr' => ['REQ/ZQX/001'],
                'import_po' => ['PO/ZQX/001'],
                'shipment' => ['SHP/ZQX/001'],
                'material_claim' => [$ownClaim],
                'local_po' => ['LPO/ZQX/001'],
                'local_invoice' => ['INV-ZQX-001'],
            ]],
        ];

        foreach ($matrix as $role => [$user, $expected]) {
            $response = $this->search($user, 'ZQX')->assertOk();
            $this->assertEquals($this->sorted($expected), $this->numbers($response), "Results for $role");
            $this->assertEveryUrlOpens($user, $response, $role);
        }
    }

    public function test_a_supplier_never_reaches_another_suppliers_documents_by_number_or_name(): void
    {
        $terms = [
            'REQ/ZQX/002', 'PO/ZQX/002', 'SHP/ZQX/002', 'LPO/ZQX/002', 'INV-ZQX-002', 'SUB/ZQX/002',
            $this->docs['claim.other']->claim_number, 'PT Zqx Other', 'PV/ZQX', 'VB/ZQX', 'DRP/ZQX', 'GAC/ZQX', 'Zqx Karyawan',
        ];

        foreach ($terms as $term) {
            $this->assertSame([], $this->numbers($this->search($this->owner, $term)->assertOk()), "Term $term");
        }

        $own = $this->docs['claim.owner']->claim_number;
        $this->assertSame(['material_claim' => [$own]], $this->numbers($this->search($this->owner, $own)));
        $this->assertSame(['local_invoice' => ['INV-ZQX-001']], $this->numbers($this->search($this->owner, 'SUB/ZQX/001')));
    }

    public function test_a_name_finds_only_the_documents_of_that_name(): void
    {
        $other = $this->docs['claim.other']->claim_number;

        $this->assertEquals([
            'import_po' => ['PO/ZQX/002'],
            'import_supplier' => ['PT Zqx Other Metals'],
            'local_invoice' => ['INV-ZQX-002'],
            'local_po' => ['LPO/ZQX/002'],
            'local_vendor' => ['PT Zqx Other Metals'],
            'material_claim' => [$other],
            'shipment' => ['SHP/ZQX/002'],
        ], $this->numbers($this->search($this->purchasing, 'Other Metals')));
        $this->assertSame(['ga_claim' => ['GAC/ZQX/001']], $this->numbers($this->search($this->ga, 'Karyawan Satu')));
        $this->assertSame(
            ['payment_voucher' => ['PV/ZQX/001', 'PV/ZQX/002', 'PV/ZQX/003']],
            $this->numbers($this->search($this->finance, 'Penerima')),
        );
    }

    public function test_supplier_scope_decides_which_core_is_searched(): void
    {
        $import = $this->supplierUser('PT Import Only', ['import']);
        $local = $this->supplierUser('PT Local Only', ['local']);
        foreach ([$import, $local] as $index => $supplier) {
            $this->requisition("REQ/SCOPE/$index", PurchaseRequisition::STATUS_BIDDING, $supplier);
            $this->purchaseOrder("PO/SCOPE/$index", $supplier);
            $this->localPo("LPO/SCOPE/$index", $supplier);
        }

        $this->assertEquals(
            ['import_po' => ['PO/SCOPE/0'], 'import_pr' => ['REQ/SCOPE/0']],
            $this->numbers($this->search($import, 'SCOPE')),
        );
        $this->assertSame(['local_po' => ['LPO/SCOPE/1']], $this->numbers($this->search($local, 'SCOPE')));
    }

    public function test_hidden_draft_and_deleted_documents_stay_hidden(): void
    {
        $this->assertSame([], $this->numbers($this->search($this->owner, 'REQ/ZQX/DRAFT')));

        $this->docs['po.owner']->delete();
        $this->docs['shipment.owner']->delete();

        foreach (['PO/ZQX/001', 'SHP/ZQX/001'] as $term) {
            foreach ([$this->purchasing, $this->owner] as $user) {
                $found = $this->numbers($this->search($user, $term));
                $this->assertArrayNotHasKey('import_po', $found, $term);
                $this->assertArrayNotHasKey('shipment', $found, $term);
            }
        }
    }

    public function test_quality_control_reaches_a_waiting_order_through_its_entry_form(): void
    {
        $this->purchaseOrder('PO/QC/WAIT', $this->owner, 'waiting_qc');
        $this->purchaseOrder('PO/QC/NOTYET', $this->owner, 'active');

        $response = $this->search($this->qc, 'PO/QC')->assertOk();

        $this->assertSame(['import_po' => ['PO/QC/WAIT']], $this->numbers($response));
        $this->assertStringEndsWith('/create', $response->json('groups.0.items.0.url'));
        $this->assertEveryUrlOpens($this->qc, $response, 'qc');
    }

    public function test_a_supplier_voucher_follows_the_department_rule_of_its_page(): void
    {
        $this->docs['voucher.finance']->forceFill(['created_by' => $this->purchasing->id])->save();

        $this->assertSame(
            ['payment_voucher' => ['PV/ZQX/001', 'PV/ZQX/002']],
            $this->numbers($this->search($this->purchasing, 'PV/ZQX')),
        );
    }

    public function test_a_revoked_menu_removes_the_type_and_a_user_allow_brings_it_back(): void
    {
        $menu = Menu::query()->where('slug', 'purchasing.requisitions')->firstOrFail();
        $access = app(MenuAccessService::class);
        $access->updateRolePermissions('purchasing', [$menu->id => false], $this->admin);

        $this->assertSame([], $this->numbers($this->search($this->purchasing, 'REQ/ZQX')));

        config(['menu_access.enforcement_enabled' => false]);
        $this->assertCount(3, $this->numbers($this->search($this->purchasing, 'REQ/ZQX'))['import_pr']);
        config(['menu_access.enforcement_enabled' => true]);

        $access->updateUserOverrides($this->purchasing, [$menu->id => UserMenuOverride::EFFECT_ALLOW], $this->admin);
        $this->assertCount(3, $this->numbers($this->search($this->purchasing, 'REQ/ZQX'))['import_pr']);
    }

    public function test_a_supplier_menu_revoked_for_one_user_hides_only_that_type_for_them(): void
    {
        $menu = Menu::query()->where('slug', 'supplier-import.purchase-orders')->firstOrFail();
        app(MenuAccessService::class)->updateUserOverrides($this->owner, [$menu->id => UserMenuOverride::EFFECT_DENY], $this->admin);

        $found = $this->numbers($this->search($this->owner, 'ZQX')->assertOk());
        $this->assertArrayNotHasKey('import_po', $found);
        $this->assertArrayHasKey('local_po', $found);
        $this->assertArrayHasKey('import_po', $this->numbers($this->search($this->other, 'ZQX')));
    }

    public function test_a_cancelled_invitation_is_shown_as_cancelled_to_that_supplier_only(): void
    {
        $this->docs['pr.owner']->allInvitedSuppliers()->updateExistingPivot($this->owner->id, ['cancelled_at' => now()]);

        $response = $this->search($this->owner, 'REQ/ZQX/001')->assertOk();

        $response->assertJsonPath('groups.0.items.0.status.label', __('status.pr.cancelled'));
        $this->assertEveryUrlOpens($this->owner, $response, 'supplier');
        $this->assertNotSame(
            __('status.pr.cancelled'),
            $this->search($this->purchasing, 'REQ/ZQX/001')->json('groups.0.items.0.status.label'),
        );
    }

    public function test_a_supplier_is_not_told_that_someone_else_already_answered_a_request(): void
    {
        $this->requisition('REQ/ANSWERED/1', PurchaseRequisition::STATUS_BIDDING, $this->owner);
        $pr = PurchaseRequisition::query()->where('pr_number', 'REQ/ANSWERED/1')->firstOrFail();

        $this->search($this->owner, 'REQ/ANSWERED')->assertOk()
            ->assertJsonPath('groups.0.items.0.status.label', __('supplier_requests.not_responded'));
        $this->search($this->purchasing, 'REQ/ANSWERED')->assertOk()
            ->assertJsonPath('groups.0.items.0.status.label', __('status.pr.bidding'));

        $panel = fn (User $user): string => (string) $this->actingAs($user)
            ->getJson(route('context-panel.show', ['entityType' => 'import-pr', 'hash' => $pr->hash]))->assertOk()->getContent();
        $this->assertStringNotContainsStringIgnoringCase('bidding', $panel($this->owner));
        $this->assertStringContainsString(StatusHelper::prLabel(PurchaseRequisition::STATUS_BIDDING), $panel($this->purchasing));
    }

    public function test_a_supplier_reads_the_state_of_their_own_quotation_as_on_their_list(): void
    {
        $this->requisition('REQ/STATE/1', PurchaseRequisition::STATUS_BIDDING, $this->owner);
        $pr = PurchaseRequisition::query()->where('pr_number', 'REQ/STATE/1')->firstOrFail();
        Quotation::create(['pr_id' => $pr->id, 'supplier_id' => $this->other->id, 'currency' => 'USD', 'status' => 'submitted']);
        $label = fn (): string => $this->search($this->owner, 'REQ/STATE')->assertOk()->json('groups.0.items.0.status.label');

        $this->assertSame(__('supplier_requests.not_responded'), $label());

        Quotation::create(['pr_id' => $pr->id, 'supplier_id' => $this->owner->id, 'currency' => 'USD', 'status' => 'revision_requested']);
        $this->assertSame(StatusHelper::quotationLabel('revision_requested'), $label());
    }

    public function test_an_invoice_shows_the_submission_number_it_can_be_found_by(): void
    {
        $this->search($this->owner, 'SUB/ZQX/001')->assertOk()->assertJsonPath('groups.0.items.0.name', 'SUB/ZQX/001');
        $this->search($this->finance, 'SUB/ZQX/001')->assertOk()
            ->assertJsonPath('groups.0.items.0.name', 'SUB/ZQX/001 · PT Zqx Owner Steel');
    }

    public function test_a_claim_prefix_alone_does_not_read_the_claims(): void
    {
        foreach (['CL', 'CLM', 'CLM-', 'clm-a'] as $term) {
            $this->assertArrayNotHasKey('material_claim', $this->numbers($this->search($this->purchasing, $term)), $term);
        }

        $own = $this->docs['claim.owner']->claim_number;
        $this->assertSame([$own], $this->numbers($this->search($this->purchasing, strtolower($own)))['material_claim']);
    }

    public function test_searching_does_not_use_up_the_limit_of_other_actions(): void
    {
        $route = app('router')->getRoutes()->getByName('global-search.index');

        $this->assertContains('throttle:60,1,global-search', $route->gatherMiddleware());
    }

    public function test_drp_batches_follow_the_menu_of_their_type_and_status(): void
    {
        $access = app(MenuAccessService::class);
        $menus = Menu::query()->whereIn('slug', ['finance.drp-supplier', 'finance.drp-paid'])->pluck('id')->all();
        $access->updateRolePermissions('finance', array_fill_keys($menus, false), $this->admin);

        $response = $this->search($this->finance, 'ZQX');

        $this->assertSame(['DRP/ZQX/002'], $this->numbers($response)['drp_batch']);
        $this->assertArrayNotHasKey('invoice_voucher', $this->numbers($response));
        $this->assertEveryUrlOpens($this->finance, $response, 'finance without supplier DRP');
    }

    public function test_module_maintenance_removes_only_that_module(): void
    {
        $this->activeMaintenance($this->admin, ['import.purchase_orders']);

        $staff = $this->numbers($this->search($this->purchasing, 'ZQX')->assertOk());
        $supplier = $this->numbers($this->search($this->owner, 'ZQX')->assertOk());

        foreach ([$staff, $supplier] as $results) {
            $this->assertArrayNotHasKey('import_po', $results);
            $this->assertArrayHasKey('import_pr', $results);
            $this->assertArrayHasKey('local_po', $results);
        }
    }

    public function test_global_maintenance_closes_the_endpoint_except_for_admin(): void
    {
        $record = $this->activeMaintenance($this->admin);
        $this->assertSame(MaintenanceRecord::TYPE_GLOBAL, $record->type);

        $this->search($this->purchasing, 'ZQX')->assertStatus(503);
        $this->search($this->admin, 'ZQX')->assertOk();
    }

    public function test_an_unknown_role_or_inactive_account_gets_nothing(): void
    {
        $service = app(GlobalSearchService::class);
        $stranger = (new User)->forceFill(['id' => 999999, 'role' => 'auditor', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $inactive = (clone $this->purchasing)->forceFill(['is_active' => false]);

        foreach ([$stranger, $inactive] as $user) {
            DB::enableQueryLog();
            $result = $service->search($user, 'ZQX');
            $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
            DB::disableQueryLog();
            DB::flushQueryLog();

            $this->assertSame([], $result['groups']);
            $this->assertSame([], $result['searched']);
            $this->assertStringNotContainsString('ZQX', $queries);
            $this->assertStringNotContainsString('purchase_orders', $queries);
        }
    }

    public function test_like_wildcards_and_special_characters_are_matched_literally(): void
    {
        $this->localPo('LPO/A_B%C!D"E\'F\\G', $this->owner);

        foreach (['A_B', 'B%C', 'C!D', 'D"E', "E'F", 'F\\G'] as $term) {
            $this->assertSame(['local_po' => ['LPO/A_B%C!D"E\'F\\G']], $this->numbers($this->search($this->finance, $term)), $term);
        }
        foreach (['%%', '__', '!!', 'ZQX_', '%ZQX', "' OR 1=1 --", '😀😀'] as $term) {
            $this->assertSame([], $this->numbers($this->search($this->finance, $term)->assertOk()), $term);
        }
    }

    public function test_exact_number_comes_first_then_prefix_then_newest_and_five_is_the_limit(): void
    {
        $this->localPo('ORD-7', $this->owner, now()->subDays(9));
        $this->localPo('ORD-70', $this->owner, now()->subDays(5));
        $this->localPo('X-ORD-7', $this->owner, now());
        $this->localPo('ORD-71', $this->owner, now()->subDays(6));

        $response = $this->search($this->finance, 'ORD-7');
        $this->assertSame(['ORD-7', 'ORD-70', 'ORD-71', 'X-ORD-7'], array_column($response->json('groups.0.items'), 'number'));
        $this->assertFalse($response->json('groups.0.has_more'));

        $this->localPo('ORD-72', $this->owner);
        $this->localPo('ORD-73', $this->owner);

        $response = $this->search($this->finance, 'ORD-7');
        $this->assertCount(5, $response->json('groups.0.items'));
        $this->assertSame('ORD-7', $response->json('groups.0.items.0.number'));
        $this->assertTrue($response->json('groups.0.has_more'));
    }

    public function test_the_response_carries_names_and_states_but_no_amounts_contacts_or_ids(): void
    {
        $response = $this->search($this->finance, 'ZQX')->assertOk();
        $response->assertHeader('Cache-Control');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->assertSame(['groups', 'searched'], array_keys($response->json()));
        foreach ($response->json('groups') as $group) {
            $this->assertSame(['type', 'label', 'has_more', 'items'], array_keys($group));
            foreach ($group['items'] as $item) {
                $this->assertSame(['number', 'name', 'status', 'url'], array_keys($item));
                $this->assertStringStartsWith('/', $item['url']);
                $this->assertStringStartsNotWith('//', $item['url']);
                if ($item['status'] !== null) {
                    $this->assertSame(['label', 'tone'], array_keys($item['status']));
                }
            }
        }

        $body = (string) $response->getContent();
        foreach ([$this->owner->email, '750000', '1500000', '5000000', '125000', '9990001112', '1111111111', '52700000'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
    }

    public function test_guests_and_invalid_terms_are_refused(): void
    {
        $this->getJson(route('global-search.index', ['q' => 'ZQX']))->assertUnauthorized();
        $this->get(route('global-search.index', ['q' => 'ZQX']))->assertRedirect();

        foreach ([[], ['q' => 'a'], ['q' => '   a   '], ['q' => '     '], ['q' => str_repeat('a', 101)], ['q' => ['ZQX']], ['q' => "\xB1\x31"]] as $query) {
            $this->actingAs($this->purchasing)
                ->get(route('global-search.index', $query))
                ->assertStatus(422)
                ->assertJsonValidationErrors('q');
        }

        $this->search($this->purchasing, '  PO/ZQX/001  ')->assertOk()->assertJsonPath('groups.0.items.0.number', 'PO/ZQX/001');
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_rows(): void
    {
        foreach ([$this->purchasing, $this->finance, $this->owner, $this->qc] as $user) {
            $this->search($user, 'ZQX')->assertOk();
        }
        $before = [];
        foreach (['purchasing' => $this->purchasing, 'finance' => $this->finance, 'owner' => $this->owner, 'qc' => $this->qc] as $key => $user) {
            $before[$key] = $this->queryCount($user);
        }

        for ($i = 0; $i < 10; $i++) {
            $this->requisition("REQ/ZQX/MANY$i", PurchaseRequisition::STATUS_BIDDING, $this->owner);
            $po = $this->purchaseOrder("PO/ZQX/MANY$i", $this->owner);
            $this->localPo("LPO/ZQX/MANY$i", $this->owner);
            $this->inspection($po->id);
            Shipment::create(['shipment_number' => "SHP/ZQX/MANY$i", 'supplier_id' => $this->owner->id, 'status' => Shipment::STATUS_SUBMITTED, 'created_by' => $this->owner->id]);
        }

        foreach (['purchasing' => $this->purchasing, 'finance' => $this->finance, 'owner' => $this->owner, 'qc' => $this->qc] as $key => $user) {
            $this->assertSame($before[$key], $this->queryCount($user), "Queries for $key");
        }
    }

    public function test_labels_follow_the_language_of_the_user(): void
    {
        $english = $this->search($this->owner, 'PO/ZQX/001');
        $this->owner->preference()->create([...config('user_preferences.defaults'), 'locale' => 'id']);
        $this->app->forgetScopedInstances();
        $indonesian = $this->search($this->owner->fresh(), 'PO/ZQX/001');

        $this->assertSame(__('global_search.types.import_po', [], 'en'), $english->json('groups.0.label'));
        $this->assertSame(__('global_search.types.import_po', [], 'id'), $indonesian->json('groups.0.label'));
        $this->assertSame('Active - Not Yet Shipped', $english->json('groups.0.items.0.status.label'));
        $this->assertNotSame($english->json('groups.0.items.0.status.label'), $indonesian->json('groups.0.items.0.status.label'));
    }

    public function test_the_navbar_offers_the_search_once_and_not_to_guests_or_on_a_maintenance_page(): void
    {
        $this->assertStringNotContainsString('data-global-search', $this->get(route('login'))->assertOk()->getContent());

        $page = $this->actingAs($this->purchasing)->get(route('purchasing.dashboard'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($page, 'data-global-search-open='));
        $this->assertSame(1, substr_count($page, 'id="global-search-dialog"'));
        $this->assertStringContainsString('data-global-search-endpoint="'.PortalPath::routePath('global-search.index').'"', $page);

        $this->activeMaintenance($this->admin, ['import.purchase_orders']);
        $notice = $this->actingAs($this->purchasing)->get(route('purchasing.purchase-orders.index'))->assertStatus(503)->getContent();
        $this->assertStringContainsString('data-maintenance="module"', $notice);
        $this->assertStringNotContainsString('data-global-search', $notice);
    }

    public function test_the_workspace_shell_holds_the_only_dialog_and_its_frames_none(): void
    {
        config()->set('ui.workspace_shell.enabled', true);

        $shell = $this->actingAs($this->purchasing)->get(route('purchasing.shipments.index'))->assertOk()->getContent();
        $frame = $this->actingAs($this->purchasing)->get(route('purchasing.shipments.index', ['_embed' => 1]))->assertOk()->getContent();

        $this->assertStringContainsString('data-workspace-shell="true"', $shell);
        $this->assertSame(1, substr_count($shell, 'id="global-search-dialog"'));
        $this->assertStringContainsString('data-workspace-embed="true"', $frame);
        $this->assertStringNotContainsString('data-global-search', $frame);
    }

    private function inspection(int $poId): void
    {
        DB::table('qc_inspections')->insert([
            'po_id' => $poId, 'inspected_by' => $this->qc->id, 'status' => 'ok', 'inspected_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function queryCount(User $user): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->search($user, 'ZQX')->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function search(User $user, string $term): TestResponse
    {
        return $this->actingAs($user)->getJson(route('global-search.index', ['q' => $term]));
    }

    /** @return array<string, list<string>> */
    private function numbers(TestResponse $response): array
    {
        return $this->sorted(collect($response->json('groups'))
            ->mapWithKeys(fn (array $group): array => [$group['type'] => array_column($group['items'], 'number')])
            ->all());
    }

    /**
     * @param  array<string, list<string>>  $groups
     * @return array<string, list<string>>
     */
    private function sorted(array $groups): array
    {
        ksort($groups);

        return array_map(function (array $numbers): array {
            sort($numbers);

            return $numbers;
        }, $groups);
    }

    private function assertEveryUrlOpens(User $user, TestResponse $response, string $role): void
    {
        foreach ($response->json('groups') as $group) {
            foreach ($group['items'] as $item) {
                $page = $this->actingAs($user)->get($item['url']);
                $this->assertSame(200, $page->getStatusCode(), "$role {$group['type']} {$item['url']}");
            }
        }
    }
}
