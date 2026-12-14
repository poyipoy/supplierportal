<?php

namespace Tests\Feature\Grid;

use App\Models\Department;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\Period;
use App\Models\User;
use App\Support\PurchasingNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Grid-First Workspace Contract, PR-3: list pages with Export + Create (Purchasing PR, Supplier Shipments,
 * Payment Vouchers). "+ New" is the single bordered command in the grid, navigation sits under
 * References, and deep links land in filter cells or scope chips.
 */
class GridFirstCreatePagesTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
    }

    /** @return array<string, mixed> */
    private function gridConfig(string $html, string $gridId): array
    {
        $start = strpos($html, 'id="'.$gridId.'"');
        $this->assertNotFalse($start, "grid #$gridId rendered");
        $this->assertSame(1, preg_match('/<script type="application\/json" data-adasi-grid-config>(.*?)<\/script>/s', $html, $match, 0, $start));

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    /** The single "+ New" command: a link named after its entity, the visible "New" first (WCAG 2.5.3). */
    private function assertCreateCommand(string $html, string $href, string $accessibleName): void
    {
        $this->assertSame(1, preg_match_all('/<a [^>]*data-adasi-grid-create[^>]*>/', $html, $tags), 'one New command per page');
        $tag = $tags[0][0];
        $this->assertStringContainsString('href="'.e($href).'"', $tag);
        $this->assertStringContainsString('aria-label="'.e($accessibleName).'"', $tag);
        $this->assertStringContainsString('ui-ag-command--create', $tag);
        $this->assertStringStartsWith(mb_strtolower(__('table.toolbar.new')), mb_strtolower($accessibleName));
    }

    private function assertNoLegacyChrome(string $html): void
    {
        $this->assertStringNotContainsString('data-adasi-filter-bar', $html);
        $this->assertStringNotContainsString('AdasiFilterBar.bindLive', $html);
        $this->assertStringNotContainsString('ui-page-header', $html);
        $this->assertSame(1, substr_count($html, '<h1'), 'one h1 per page');
        $this->assertStringContainsString('data-grid-command-bar', $html);
    }

    public function test_requisition_list_has_new_in_the_grid_and_maps_status_and_period_links(): void
    {
        $purchasing = $this->user('purchasing');
        $period = Period::create(['name' => 'Dec <2026>', 'month' => 12, 'year' => 2026, 'status' => 'open', 'created_by' => $purchasing->id]);

        $html = $this->actingAs($purchasing)
            ->get(route('purchasing.requisitions.index', ['status' => 'bidding', 'period_id' => $period->id, 'search' => 'REQ/12']))
            ->assertOk()
            ->getContent();

        $this->assertNoLegacyChrome($html);
        $this->assertCreateCommand($html, PurchasingNavigation::toRoute('purchasing.requisitions.create'), __('purchasing.copy.new_requisition_command'));
        $this->assertMatchesRegularExpression('/data-export-quick(="data-export-quick")? data-export-for="purchasing.pr"/', $html);

        $config = $this->gridConfig($html, 'prGrid');
        $this->assertSame(['status' => ['op' => 'eq', 'val' => 'bidding']], $config['initialFilters']);
        $this->assertSame('REQ/12', $config['initialSearch']);
        $this->assertStringContainsString('<input type="hidden" name="period_id" value="'.$period->id.'" data-adasi-grid-scope-input>', $html);
        $this->assertStringNotContainsString('Dec <2026>', $html);

        // Dialogs (export designer, items preview) stay outside the grid section.
        $gridEnd = strpos($html, '</section>', strpos($html, 'id="prGrid"'));
        $this->assertGreaterThan($gridEnd, strpos($html, 'data-export-grid-source="#prGrid"'));
        $this->assertGreaterThan($gridEnd, strpos($html, 'id="prItemsPreviewDrawer"'));
    }

    public function test_requisition_list_rejects_an_unknown_status_link(): void
    {
        $this->actingAs($this->user('purchasing'))
            ->get(route('purchasing.requisitions.index', ['status' => 'bogus']))
            ->assertSessionHasErrors('status');
    }

    public function test_supplier_shipments_put_new_in_the_grid_and_locations_under_references(): void
    {
        $supplier = $this->user('supplier');

        $html = $this->actingAs($supplier)
            ->get(route('supplier.shipments.index', ['status' => 'draft', 'start_date' => '2026-12-01', 'search' => 'SHP/12']))
            ->assertOk()
            ->getContent();

        $this->assertNoLegacyChrome($html);
        $this->assertCreateCommand($html, route('supplier.shipments.create'), __('shipments.copy.new_shipment'));
        $this->assertStringContainsString('href="'.route('supplier.goods-locations.index').'" role="menuitem"', $html);
        $this->assertMatchesRegularExpression('/data-export-quick(="data-export-quick")? data-export-for="supplier.shipments"/', $html);

        $config = $this->gridConfig($html, 'supplierShipmentsGrid');
        $this->assertSame(['status' => ['op' => 'eq', 'val' => 'draft']], $config['initialFilters']);
        $this->assertSame('SHP/12', $config['initialSearch']);
        $this->assertStringContainsString('<input type="hidden" name="start_date" value="2026-12-01" data-adasi-grid-scope-input>', $html);
        $this->assertStringContainsString("'submit_draft'", $html, 'Commercial Invoice guard on Submit draft survives');
    }

    public function test_supplier_shipments_reject_an_unknown_status_link(): void
    {
        $this->actingAs($this->user('supplier'))
            ->get(route('supplier.shipments.index', ['status' => 'bogus']))
            ->assertSessionHasErrors('status');
    }

    public function test_payment_vouchers_map_links_per_tab_and_keep_the_tab_scope(): void
    {
        $finance = $this->user('finance');
        $department = Department::create(['name' => 'Sales & <Ops>', 'is_active' => true, 'created_by' => $finance->id, 'updated_by' => $finance->id]);

        $html = $this->actingAs($finance)
            ->get(route('finance.payment-vouchers.index', [
                'status' => PaymentVoucher::STATUS_FINAL,
                'department' => PaymentVoucher::DEPT_GA,
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'payee_type' => PaymentVoucher::PAYEE_MANUAL,
                'payee_department' => $department->hash,
                'date_from' => '2026-12-01',
                'q' => 'VC/12',
            ]))
            ->assertOk()
            ->getContent();

        $this->assertNoLegacyChrome($html);
        $this->assertCreateCommand($html, route('finance.payment-vouchers.create'), __('payment_voucher.actions.new_command'));
        $config = $this->gridConfig($html, 'paymentVouchersGrid');
        $this->assertSame([
            'status' => ['op' => 'eq', 'val' => PaymentVoucher::STATUS_FINAL],
            'source_department' => ['op' => 'eq', 'val' => PaymentVoucher::DEPT_GA],
            'claim_type' => ['op' => 'eq', 'val' => GaClaim::TYPE_BUSINESS_TRAVEL],
        ], $config['initialFilters']);
        $this->assertSame('VC/12', $config['initialSearch']);
        foreach (['payee_type' => PaymentVoucher::PAYEE_MANUAL, 'payee_department' => $department->hash, 'date_from' => '2026-12-01'] as $name => $value) {
            $this->assertStringContainsString('<input type="hidden" name="'.$name.'" value="'.$value.'" data-adasi-grid-scope-input>', $html);
        }
        $this->assertStringContainsString('Sales &amp; &lt;Ops&gt;', $html);
        $this->assertStringContainsString('name="tab" value="vouchers" data-filter-bar-preserve="true"', $html);

        $claims = $this->actingAs($finance)
            ->get(route('finance.payment-vouchers.index', ['tab' => 'claims', 'claim_type' => 'Business Travel', 'department' => $department->hash]))
            ->assertOk()
            ->getContent();
        $this->assertCreateCommand($claims, route('finance.payment-vouchers.create', ['payee_type' => PaymentVoucher::PAYEE_EMPLOYEE]), __('payment_voucher.actions.new_employee_claim_command'));
        $this->assertSame(['claim_type' => ['op' => 'eq', 'val' => 'Business Travel']], $this->gridConfig($claims, 'paymentVoucherClaimsGrid')['initialFilters']);
        $this->assertStringContainsString('<input type="hidden" name="department" value="'.$department->hash.'" data-adasi-grid-scope-input>', $claims);
        $this->assertStringNotContainsString('data-export-quick', $claims);
    }

    public function test_payment_voucher_department_filter_rejects_raw_ids(): void
    {
        $finance = $this->user('finance');
        $department = Department::create(['name' => 'Raw', 'is_active' => true, 'created_by' => $finance->id, 'updated_by' => $finance->id]);

        $this->actingAs($finance)
            ->get(route('finance.payment-vouchers.index', ['payee_department' => (string) $department->id]))
            ->assertNotFound();
    }
}
