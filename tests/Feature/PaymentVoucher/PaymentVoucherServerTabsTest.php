<?php

namespace Tests\Feature\PaymentVoucher;

use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\RegionalDisplayFormatter;
use App\Support\ServerTabsResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The payment voucher register uses the AdasiServerTabs contract: the tab nav and the table region are
 * swapped from a JSON fragment instead of reloading the page.
 */
class PaymentVoucherServerTabsTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
    }

    private function fragmentHeaders(): array
    {
        return [ServerTabsResponse::HEADER => '1', 'Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'];
    }

    public function test_full_page_renders_the_server_tabs_shell_with_both_header_action_groups(): void
    {
        $response = $this->actingAs($this->staff('finance'))
            ->get(route('finance.payment-vouchers.index'))
            ->assertOk();

        $html = $response->getContent();
        $this->assertStringContainsString('id="paymentVoucherTabsContainer"', $html);
        $this->assertStringContainsString('data-server-tabs-nav', $html);
        $this->assertStringContainsString('data-server-tabs-content', $html);
        $this->assertSame(2, preg_match_all('/data-server-tab\s+data-tab-name="(?:vouchers|claims)"/', $html));
        $this->assertMatchesRegularExpression('/data-tab-name="vouchers"\s+aria-current="page"/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-tab-name="claims"\s+aria-current="page"/', $html);

        // Grid-First Workspace: each tab's grid carries its own New command; no header action groups.
        $this->assertStringNotContainsString('data-pv-tab-actions', $html);
        $this->assertStringNotContainsString('data-adasi-filter-bar', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('href="'.route('finance.payment-vouchers.create').'"', $html);

        // The grid keeps its dataset through a preserved scope input that Clear filters never resets.
        $this->assertStringContainsString('name="tab" value="vouchers" data-filter-bar-preserve="true"', $html);
    }

    public function test_fragment_request_returns_only_the_claims_region_and_fresh_nav(): void
    {
        $response = $this->actingAs($this->staff('finance'))
            ->get(route('finance.payment-vouchers.index', ['tab' => 'claims']), $this->fragmentHeaders())
            ->assertOk()
            ->assertJsonStructure(['html', 'nav', 'tab', 'url'])
            ->assertJsonPath('tab', 'claims');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));

        $fragment = (string) $response->json('html');
        $this->assertStringContainsString('id="paymentVoucherClaimsGrid"', $fragment);
        $this->assertStringContainsString('name="tab" value="claims" data-filter-bar-preserve="true"', $fragment);
        $this->assertStringNotContainsString('id="paymentVouchersGrid"', $fragment);
        $this->assertStringContainsString(e(route('finance.payment-vouchers.create', ['payee_type' => PaymentVoucher::PAYEE_EMPLOYEE])), $fragment);
        $this->assertStringNotContainsString('<html', $fragment);
        $this->assertStringNotContainsString(__('payment_voucher.list.heading'), $fragment);

        $nav = (string) $response->json('nav');
        $this->assertMatchesRegularExpression('/data-tab-name="claims"\s+aria-current="page"/', $nav);
        $this->assertStringContainsString(__('payment_voucher.tabs.count_total', ['count' => 0]), $nav);
    }

    public function test_fragment_request_defaults_to_the_voucher_region(): void
    {
        $response = $this->actingAs($this->staff('purchasing'))
            ->get(route('purchasing.payment-vouchers.index'), $this->fragmentHeaders())
            ->assertOk()
            ->assertJsonPath('tab', 'vouchers');

        $fragment = (string) $response->json('html');
        $this->assertStringContainsString('id="paymentVouchersGrid"', $fragment);
        $this->assertStringNotContainsString('id="paymentVoucherClaimsGrid"', $fragment);
        // The export designer travels with the swapped region so it re-binds to the new grid.
        $this->assertStringContainsString('data-export-grid-source="#paymentVouchersGrid"', $fragment);
    }

    /**
     * Regression: the fragment renders `_content` directly, so it does not inherit view-composer data from the
     * full page. Rows format money and dates through $regionalFormatter; an empty table never touched it.
     */
    public function test_fragment_with_rows_renders_regional_formatting(): void
    {
        $finance = $this->staff('finance');
        $voucher = PaymentVoucher::create([
            'voucher_number' => 'PV/TABS/001',
            'voucher_date' => '2026-11-15',
            'source_department' => PaymentVoucher::DEPT_FINANCE,
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_MANUAL,
            'payee_name_snapshot' => 'PT Server Tabs',
            'bank_name_snapshot' => 'BANK BCA',
            'bank_account_snapshot' => '8881234567',
            'description' => 'Pembayaran fragmen',
            'dpp_amount' => '1500000.00',
            'ppn_amount' => '165000.00',
            'pph_amount' => '30000.00',
            'bank_fee' => '0.00',
            'net_amount' => '1635000.00',
            'terbilang_snapshot' => 'satu juta enam ratus tiga puluh lima ribu rupiah',
            'created_by' => $finance->id,
            'issued_at' => now(),
        ]);

        $response = $this->actingAs($finance)
            ->get(route('finance.payment-vouchers.index', ['tab' => 'vouchers']), $this->fragmentHeaders())
            ->assertOk();

        $fragment = (string) $response->json('html');
        $this->assertStringContainsString($voucher->voucher_number, $fragment);
        $this->assertStringContainsString(
            'Rp '.app(RegionalDisplayFormatter::class)->money($voucher->net_amount, 2),
            $fragment
        );
    }

    public function test_fragment_requests_keep_authorization_and_filter_validation(): void
    {
        $this->actingAs($this->staff('qc'))
            ->get(route('finance.payment-vouchers.index', ['tab' => 'claims']), $this->fragmentHeaders())
            ->assertForbidden();

        $this->actingAs($this->staff('ga'))
            ->get(route('finance.payment-vouchers.index'), $this->fragmentHeaders())
            ->assertForbidden();

        $this->actingAs($this->staff('finance'))
            ->get(route('finance.payment-vouchers.index', ['tab' => 'claims', 'status' => 'NOT_A_STATUS']), $this->fragmentHeaders())
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }
}
