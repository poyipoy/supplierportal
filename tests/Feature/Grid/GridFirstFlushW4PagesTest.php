<?php

namespace Tests\Feature\Grid;

use App\Models\Department;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\GaClaim;
use App\Models\Supplier;
use App\Models\SupplierChangeRequest;
use App\Models\SupplierScope;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GridFirstFlushW4PagesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $purchasing;

    private User $finance;

    private User $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
    }

    public function test_exchange_rates_effective_grid_serves_admin_and_purchasing_without_affecting_annual_tab(): void
    {
        $usd = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => '16450.00',
            'valid_from' => '2026-11-01',
            'created_by' => $this->admin->id,
        ]);
        ExchangeRate::create([
            'currency' => 'JPY',
            'rate_to_idr' => '108.50',
            'valid_from' => '2026-11-02',
            'created_by' => $this->admin->id,
        ]);

        foreach ([
            [$this->admin, 'admin.exchange-rates'],
            [$this->purchasing, 'purchasing.master-data.exchange-rates'],
        ] as [$actor, $prefix]) {
            $html = $this->actingAs($actor)->get(route($prefix.'.index'))->assertOk()->getContent();
            $this->assertStringContainsString('data-adasi-ag-grid', $html);
            $this->assertStringContainsString('admin.exchange_rates', $html);

            $res = $this->actingAs($actor)
                ->getJson(route($prefix.'.grid-data', ['currency' => 'USD']))
                ->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private');
            $this->assertStringNotContainsString('<', (string) $res->getContent());
            $this->assertSame([(string) $usd->id], collect($res->json('data'))->pluck('id')->all());
        }

        $this->actingAs($this->finance)->getJson(route('admin.exchange-rates.grid-data'))->assertForbidden();
        $this->actingAs($this->supplier)->getJson(route('purchasing.master-data.exchange-rates.grid-data'))->assertForbidden();
    }

    public function test_vendor_change_request_queues_live_in_separate_tab_panes_so_primary_vendor_grid_stays_sole_in_pane(): void
    {
        $localSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $localSupplier->supplierScopes()->delete();
        SupplierScope::create(['supplier_id' => $localSupplier->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $localSupplier->id,
            'company_name' => 'PT W4 Vendor Jaya',
            'category' => 'Barang',
            'vendor_category' => 'Barang',
            'payment_term_days' => 30,
        ]);
        $cr = SupplierChangeRequest::create([
            'supplier_id' => $localSupplier->id,
            'change_type' => SupplierChangeRequest::TYPE_PROFILE,
            'current_data_snapshot' => ['company_name' => 'PT W4 Vendor Jaya'],
            'proposed_data' => ['company_name' => 'PT W4 Vendor Makmur'],
            'status' => SupplierChangeRequest::STATUS_PENDING,
            'requested_by' => $localSupplier->id,
            'requested_at' => now(),
        ]);

        // Contact-only request must never leak into Finance or Purchasing local vendor change-request queues.
        SupplierChangeRequest::create([
            'supplier_id' => $localSupplier->id,
            'change_type' => SupplierChangeRequest::TYPE_CONTACT,
            'current_data_snapshot' => [],
            'proposed_data' => ['pic_name' => 'Import PIC'],
            'status' => SupplierChangeRequest::STATUS_PENDING,
            'requested_by' => $localSupplier->id,
            'requested_at' => now(),
        ]);

        foreach ([
            [$this->finance, 'finance.vendor-master.index', 'finance.vendor-change-requests.grid-data', 'financeVendorMasterPane', 'financeVendorRequestsPane'],
            [$this->purchasing, 'purchasing.local-vendors.index', 'purchasing.local-vendors.change-requests.grid-data', 'purchasingLocalVendorsPane', 'purchasingVendorRequestsPane'],
        ] as [$actor, $indexRoute, $gridRoute, $masterPaneId, $reqPaneId]) {
            $html = $this->actingAs($actor)->get(route($indexRoute))->assertOk()->getContent();
            $this->assertStringContainsString('id="'.$masterPaneId.'" role="tabpanel"', $html);
            $this->assertStringContainsString('id="'.$reqPaneId.'" role="tabpanel"', $html);
            $this->assertStringContainsString('"drillAction":"detail"', $html);

            $res = $this->actingAs($actor)
                ->getJson(route($gridRoute))
                ->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private');
            $this->assertStringNotContainsString('<', (string) $res->getContent());
            $this->assertSame([(string) $cr->getRouteKey()], collect($res->json('data'))->pluck('id')->all());
        }

        $this->actingAs($this->supplier)->getJson(route('finance.vendor-change-requests.grid-data'))->assertForbidden();
        $this->actingAs($this->finance)->getJson(route('purchasing.local-vendors.change-requests.grid-data'))->assertForbidden();
    }

    public function test_vendor_change_request_grid_handles_blocked_bank_change_modal_contract_and_empty_filter(): void
    {
        $localSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $localSupplier->supplierScopes()->delete();
        SupplierScope::create(['supplier_id' => $localSupplier->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $localSupplier->id,
            'company_name' => 'PT Bank Blocked Vendor',
            'category' => 'Barang',
            'vendor_category' => 'Barang',
            'payment_term_days' => 30,
        ]);

        // Bank change request without any uploaded bank confirmation document exercises the approve_blocked branch.
        $bankCr = SupplierChangeRequest::create([
            'supplier_id' => $localSupplier->id,
            'change_type' => SupplierChangeRequest::TYPE_BANK_ACCOUNT,
            'current_data_snapshot' => ['bank_name' => 'BCA', 'account_number' => '111'],
            'proposed_data' => ['bank_name' => 'Mandiri', 'account_number' => '222'],
            'status' => SupplierChangeRequest::STATUS_PENDING,
            'requested_by' => $localSupplier->id,
            'requested_at' => now(),
        ]);

        $res = $this->actingAs($this->finance)
            ->getJson(route('finance.vendor-change-requests.grid-data'))
            ->assertOk();

        $row = collect($res->json('data'))->firstWhere('id', (string) $bankCr->getRouteKey());
        $this->assertNotNull($row);
        $actionsByKey = collect($row['actions'] ?? [])->keyBy('key');
        $this->assertTrue((bool) ($actionsByKey->get('approve_blocked')['disabled'] ?? false));
        $this->assertNotEmpty($actionsByKey->get('approve_blocked')['tooltip'] ?? '');
        $this->assertSame('POST', $actionsByKey->get('review_diff')['method'] ?? null);

        // Verify empty / not_empty filters on company_name execute cleanly.
        $notEmptyIds = collect(
            $this->actingAs($this->finance)
                ->getJson(route('finance.vendor-change-requests.grid-data', [
                    'filters' => ['company_name' => ['op' => 'not_empty']],
                ]))
                ->assertOk()
                ->json('data')
        )->pluck('id')->all();
        $this->assertContains((string) $bankCr->getRouteKey(), $notEmptyIds);

        $emptyIds = collect(
            $this->actingAs($this->finance)
                ->getJson(route('finance.vendor-change-requests.grid-data', [
                    'filters' => ['company_name' => ['op' => 'empty']],
                ]))
                ->assertOk()
                ->json('data')
        )->pluck('id')->all();
        $this->assertNotContains((string) $bankCr->getRouteKey(), $emptyIds);

        // Verify modal partial reads canonical detail.rowData and passes triggerEl for WCAG 2.4.3 focus return.
        $partial = file_get_contents(resource_path('views/partials/vendor-change-request-modals.blade.php'));
        $this->assertNotFalse($partial);
        $this->assertStringContainsString('detail.rowData', $partial);
        $this->assertStringContainsString('show(triggerEl)', $partial);
    }

    public function test_approval_settings_pending_claims_grid_paginates_and_marks_self_claim_unselectable(): void
    {
        $dept = Department::create(['name' => 'W4 Finance Dept', 'is_active' => true]);
        $empUser = User::factory()->create(['role' => 'employee', 'is_active' => true]);
        $employee = Employee::create([
            'user_id' => $empUser->id,
            'name' => 'Dedi Employee',
            'department' => $dept->name,
            'department_id' => $dept->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'Dedi Employee',
            'is_active' => true,
        ]);
        $financeEmp = Employee::create([
            'user_id' => $this->finance->id,
            'name' => 'Siti Self Finance',
            'department' => $dept->name,
            'department_id' => $dept->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '9876543210',
            'account_holder_name' => 'Siti Self Finance',
            'is_active' => true,
        ]);

        $otherClaim = GaClaim::create([
            'claim_number' => 'GA-W4-0001',
            'employee_id' => $employee->id,
            'department_id' => $dept->id,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '750000.00',
            'description' => 'Eligible for bypass',
            'status' => GaClaim::STATUS_PENDING_DEPT_HEAD,
            'submitted_at' => now()->subHour(),
            'submitted_by' => $empUser->id,
        ]);
        $ownClaim = GaClaim::create([
            'claim_number' => 'GA-W4-0002',
            'employee_id' => $financeEmp->id,
            'department_id' => $dept->id,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '300000.00',
            'description' => 'Own claim blocked by SoD',
            'status' => GaClaim::STATUS_PENDING_DEPT_HEAD,
            'submitted_at' => now(),
            'submitted_by' => $this->finance->id,
        ]);

        $html = $this->actingAs($this->finance)->get(route('finance.approval-settings.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-adasi-ag-grid', $html);
        $this->assertStringContainsString('finance.approval_settings.pending_claims', $html);

        $res = $this->actingAs($this->finance)
            ->getJson(route('finance.approval-settings.pending-claims.grid-data'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('<', (string) $res->getContent());

        $rows = collect($res->json('data'))->keyBy('id');
        $this->assertTrue((bool) ($rows->get($otherClaim->hash)['meta']['selectable'] ?? false));
        $this->assertFalse((bool) ($rows->get($ownClaim->hash)['meta']['selectable'] ?? true));

        $this->actingAs($this->purchasing)->getJson(route('finance.approval-settings.pending-claims.grid-data'))->assertForbidden();
    }
}
