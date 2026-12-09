<?php

namespace Tests\Feature\Ga;

use App\Models\Department;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\User;
use App\Services\Ga\GaClaimService;
use App\Services\Ga\GaDeptHeadApprovalService;
use App\Services\RegionalDisplayFormatter;
use App\Support\ServerTabsResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The Department Head Approval queue uses the AdasiServerTabs contract: switching between
 * Awaiting Approval and Decision History swaps only the nav and table fragment without reloading the page.
 */
class DeptHeadApprovalServerTabsTest extends TestCase
{
    use RefreshDatabase;

    private User $finance;

    private User $salesHeadUser;

    private User $salesEmployeeUser;

    private User $otherUser;

    private Department $salesDept;

    private Department $opsDept;

    private Employee $salesHead;

    private Employee $salesEmployee;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        User::resetSupplierScopeMemos();

        $this->finance = $this->makeUser('finance', 'Siti Finance');
        $this->salesHeadUser = $this->makeUser('employee', 'Hendra Dept Head');
        $this->salesEmployeeUser = $this->makeUser('employee', 'Rina Sales');
        $this->otherUser = $this->makeUser('employee', 'Budi Staff');

        $this->salesDept = Department::create(['name' => 'Sales', 'is_active' => true]);
        $this->opsDept = Department::create(['name' => 'Operations', 'is_active' => true]);

        $this->salesHead = $this->makeEmployee($this->salesHeadUser, 'Hendra Dept Head', $this->salesDept, '5270001001');
        $this->salesEmployee = $this->makeEmployee($this->salesEmployeeUser, 'Rina Sales', $this->salesDept, '5270002001');
        $this->makeEmployee($this->otherUser, 'Budi Staff', $this->opsDept, '5270002002');

        $this->salesDept->update(['head_employee_id' => $this->salesHead->id]);
        User::resetSupplierScopeMemos();
    }

    private function makeUser(string $role, string $name): User
    {
        return User::factory()->create([
            'name' => $name,
            'role' => $role,
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'must_change_password' => false,
        ]);
    }

    private function makeEmployee(User $user, string $name, Department $department, string $accountNumber): Employee
    {
        return Employee::create([
            'user_id' => $user->id,
            'name' => $name,
            'department' => $department->name,
            'department_id' => $department->id,
            'bank_name' => 'BANK BCA',
            'account_number' => $accountNumber,
            'account_holder_name' => $name,
            'is_active' => true,
        ]);
    }

    private function fragmentHeaders(): array
    {
        return [
            ServerTabsResponse::HEADER => '1',
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
        ];
    }

    public function test_full_page_renders_the_server_tabs_shell_and_segmented_pill_navigation(): void
    {
        $response = $this->actingAs($this->salesHeadUser)
            ->get(route('dept-head.approvals.index'))
            ->assertOk();

        $html = $response->getContent();
        $this->assertStringContainsString('id="deptHeadApprovalsTabsContainer"', $html);
        $this->assertStringContainsString('data-server-tabs-nav', $html);
        $this->assertStringContainsString('data-server-tabs-content', $html);
        $this->assertSame(2, preg_match_all('/data-server-tab\s+data-tab-name="(?:pending|history)"/', $html));
        $this->assertMatchesRegularExpression('/data-tab-name="pending"\s+aria-current="page"/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-tab-name="history"\s+aria-current="page"/', $html);
        $this->assertStringContainsString('data-grid-command-bar', $html);
        $this->assertStringContainsString('name="tab" value="pending"', $html);
        $this->assertStringContainsString("const containerSelector = '#deptHeadApprovalsTabsContainer';", $html);
        $this->assertStringContainsString('AdasiServerTabs.init(containerSelector, options)', $html);
        $this->assertStringContainsString('cacheTtlMs: 30000', $html);
    }

    public function test_fragment_request_returns_only_swappable_table_region_and_fresh_nav(): void
    {
        $secondEmployeeUser = $this->makeUser('employee', 'Dewi Sales');
        $this->makeEmployee($secondEmployeeUser, 'Dewi Sales', $this->salesDept, '5270002003');

        $pendingClaim = app(GaClaimService::class)->submitClaim($this->salesEmployeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '1500000.00',
            'description' => 'Pending trip Surabaya',
        ]);

        $historyClaim = app(GaClaimService::class)->submitClaim($secondEmployeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_ENTERTAINMENT,
            'claim_date' => '2026-12-01',
            'amount' => '2250000.00',
            'description' => 'Approved client dinner Jakarta',
        ]);
        app(GaDeptHeadApprovalService::class)->approve($historyClaim, $this->salesHeadUser, 'Approved');

        $response = $this->actingAs($this->salesHeadUser)
            ->get(route('dept-head.approvals.index', ['tab' => 'history']), $this->fragmentHeaders())
            ->assertOk()
            ->assertJsonStructure(['html', 'nav', 'tab', 'url'])
            ->assertJsonPath('tab', 'history');

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);

        $fragment = (string) $response->json('html');
        $this->assertStringContainsString('id="deptHeadApprovalsGrid"', $fragment);
        $this->assertStringContainsString('data-grid-command-bar', $fragment);
        $this->assertStringContainsString('name="tab" value="history"', $fragment);
        $this->assertStringContainsString($historyClaim->claim_number, $fragment);
        $this->assertStringNotContainsString($pendingClaim->claim_number, $fragment);
        $this->assertStringNotContainsString('<html', $fragment);
        $this->assertStringNotContainsString('<h1', $fragment);
        $this->assertStringNotContainsString(__('ga.dept_head.heading'), $fragment);

        $expectedMoney = 'Rp '.app(RegionalDisplayFormatter::class)->money($historyClaim->amount, 2);
        $this->assertStringContainsString($expectedMoney, $fragment);

        $nav = (string) $response->json('nav');
        $this->assertMatchesRegularExpression('/data-tab-name="history"\s+aria-current="page"/', $nav);
        $this->assertDoesNotMatchRegularExpression('/data-tab-name="pending"\s+aria-current="page"/', $nav);
        $this->assertStringContainsString(__('ga.dept_head.tabs.count_pending', ['count' => '1']), $nav);
        $this->assertStringContainsString(__('ga.dept_head.tabs.count_history', ['count' => '1']), $nav);
    }

    public function test_nav_links_preserve_validated_filters_and_drop_page_parameter_across_tabs(): void
    {
        $response = $this->actingAs($this->finance)
            ->get(route('dept-head.approvals.index', [
                'tab' => 'pending',
                'q' => 'Surabaya',
                'department' => $this->salesDept->hash,
                'category' => GaClaim::ADVANCE_PERSONAL,
                'page' => 2,
                'unknown_param' => 'ignore_me',
            ]), $this->fragmentHeaders())
            ->assertOk()
            ->assertJsonPath('tab', 'pending');

        $nav = (string) $response->json('nav');
        $expectedHistoryUrl = route('dept-head.approvals.index', [
            'tab' => 'history',
            'q' => 'Surabaya',
            'department' => $this->salesDept->hash,
            'category' => GaClaim::ADVANCE_PERSONAL,
        ]);

        $this->assertStringContainsString(e($expectedHistoryUrl), $nav);
        $this->assertStringNotContainsString('page=2', $nav);
        $this->assertStringNotContainsString('unknown_param', $nav);

        $fragment = (string) $response->json('html');
        $this->assertStringContainsString('data-adasi-grid-scope-chip="department"', $fragment);
        $this->assertStringContainsString('data-adasi-grid-scope-chip="category"', $fragment);
        $this->assertStringContainsString('data-adasi-grid-clear-all', $fragment);
    }

    public function test_fragment_request_enforces_authorization_validation_and_hashid_safety(): void
    {
        $this->actingAs($this->otherUser)
            ->get(route('dept-head.approvals.index', ['tab' => 'pending']), $this->fragmentHeaders())
            ->assertForbidden();

        $supplier = $this->makeUser('supplier', 'PT Vendor Lokal');
        $this->actingAs($supplier)
            ->get(route('dept-head.approvals.index', ['tab' => 'pending']), $this->fragmentHeaders())
            ->assertForbidden();

        $this->actingAs($this->salesHeadUser)
            ->get(route('dept-head.approvals.index', ['tab' => 'pending', 'category' => 'INVALID']), $this->fragmentHeaders())
            ->assertStatus(422)
            ->assertJsonValidationErrors('category');

        $this->actingAs($this->salesHeadUser)
            ->get(route('dept-head.approvals.index', ['tab' => 'pending', 'department' => (string) $this->salesDept->id]), $this->fragmentHeaders())
            ->assertNotFound();
    }
}
