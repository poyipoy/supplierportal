<?php

namespace Tests\Feature\Qc;

use App\Enums\GaClaimStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Models\Department;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\GaClaimDocument;
use App\Models\Menu;
use App\Models\RoleMenuPermission;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Services\Ga\GaClaimService;
use App\Services\MenuAccess\MenuAccessService;
use App\Services\NotificationUrlResolver;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The QC role has no self-service Claim Voucher any more (15 Dec 2026). GA, Finance or
 * Purchasing file a claim on behalf of QC staff; the employee role keeps its own pages.
 */
class QcClaimVoucherRemovalTest extends TestCase
{
    use RefreshDatabase;

    private User $qc;

    private Employee $qcEmployee;

    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();

        // The menu rows come from a migration, and a test that truncates the tables leaves them empty.
        $this->artisan('menu:sync')->assertExitCode(0);
        $this->department = Department::create(['name' => 'Quality Assurance', 'is_active' => true]);
        $this->qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->qcEmployee = $this->employeeFor($this->qc, 'QC Staff');
    }

    public function test_no_route_or_registry_still_points_to_a_qc_claim_page(): void
    {
        $names = array_keys(Route::getRoutes()->getRoutesByName());
        $this->assertSame([], array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'qc.claims'))));

        foreach (['menu_registry', 'page_registry', 'portal_sessions', 'portal_resources', 'quick_access', 'notification_preferences'] as $file) {
            $this->assertStringNotContainsString('qc.claims', (string) json_encode(config($file)), "config/{$file}.php still names a QC claim route.");
        }

        foreach (['ga_advance_disbursed', 'ga_advance_settlement_reminder'] as $key) {
            $this->assertNotContains('qc', config("notification_preferences.{$key}.roles"), "{$key} is offered to QC.");
            $this->assertContains('employee', config("notification_preferences.{$key}.roles"));
        }

        $this->assertNull(Menu::query()->where('slug', 'qc.claims')->first());
        $this->actingAs($this->qc)->get('/qc/claims')->assertNotFound();
        $this->actingAs($this->qc)->get('/qc/claims/create')->assertNotFound();
        $this->actingAs($this->qc)->get(route('employee.claims.index'))->assertForbidden();
    }

    /** A deploy updates code before `menu:sync` runs, so the old active row must not break every QC page. */
    public function test_the_sidebar_skips_a_stored_menu_row_whose_route_no_longer_exists(): void
    {
        $menu = Menu::query()->create([
            'profile_key' => 'qc',
            'slug' => 'qc.claims',
            'node_type' => Menu::TYPE_ITEM,
            'label_key' => 'navigation.claim_vouchers',
            'icon' => 'receipt',
            'route_name' => 'qc.claims.index',
            'route_patterns' => ['qc.claims.*'],
            'active_patterns' => ['qc.claims.*'],
            'sort_order' => 40,
            'is_active' => true,
        ]);
        RoleMenuPermission::query()->create(['profile_key' => 'qc', 'menu_id' => $menu->id, 'can_access' => true]);
        MenuAccessService::bumpGlobalCacheVersion();

        $html = $this->actingAs($this->qc)->get(route('qc.inspections.index'))->assertOk()->getContent();

        $this->assertStringContainsString(route('qc.dashboard'), $html);
        $this->assertStringContainsString(route('qc.inspections.index'), $html);
        $this->assertStringNotContainsString('/qc/claims', $html);
        $this->assertNotContains(
            'qc.claims',
            array_column(app(MenuAccessService::class)->sidebarTreeFor($this->qc), 'slug'),
        );

        $this->artisan('menu:sync')->assertExitCode(0);
        $this->assertFalse((bool) $menu->fresh()->is_active);
    }

    public function test_qc_staff_cannot_open_file_revise_or_settle_their_own_claim(): void
    {
        $claim = $this->claimFor($this->qcEmployee, $this->qc, ['status' => GaClaimStatus::NEED_REVISION->value]);
        $document = GaClaimDocument::create([
            'ga_claim_id' => $claim->id,
            'document_type' => 'supporting',
            'file_path' => 'ga/nota.pdf',
            'original_filename' => 'nota.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 10,
            'uploaded_by' => $this->qc->id,
        ]);
        $advance = $this->claimFor($this->qcEmployee, $this->qc, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'status' => GaClaimStatus::PAID->value,
        ]);

        $this->assertFalse($this->qc->can('create', GaClaim::class));
        $this->assertFalse($this->qc->can('view', $claim));
        $this->assertFalse($this->qc->can('resubmit', $claim));
        $this->assertFalse($this->qc->can('settle', $advance));
        $this->assertFalse($this->qc->can('view', $document));
        $this->actingAs($this->qc)->get(route('ga-claim-documents.show', $document))->assertForbidden();

        try {
            app(GaClaimService::class)->submitClaim($this->qc, [
                'employee_id' => $this->qcEmployee->id,
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => BusinessTime::today()->toDateString(),
                'amount' => '100000.00',
                'description' => 'Transport audit',
            ]);
            $this->fail('QC staff must not be able to file a claim.');
        } catch (BusinessRuleArgumentException $exception) {
            $this->assertSame(__('ga.validation.submit_role'), $exception->getMessage());
        }
        $this->assertSame(2, GaClaim::query()->count());

        $employee = User::factory()->create(['role' => 'employee', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $own = $this->claimFor($this->employeeFor($employee, 'Regular Employee'), $employee);
        $this->assertTrue($employee->can('create', GaClaim::class));
        $this->assertTrue($employee->can('view', $own));
        $this->assertTrue($employee->can('resubmit', $own));
    }

    public function test_old_claim_notifications_lead_to_the_qc_dashboard_and_new_ones_skip_qc(): void
    {
        $claim = $this->claimFor($this->qcEmployee, $this->qc);
        $stored = new DatabaseNotification;
        $stored->forceFill([
            'id' => (string) Str::uuid(),
            'type' => SystemNotification::class,
            'notifiable_type' => User::class,
            'notifiable_id' => $this->qc->id,
            'data' => [
                'event' => 'ga_claim.approved',
                'domain' => 'global',
                'url' => '/qc/claims/'.$claim->getRouteKey(),
                'claim_id' => $claim->id,
                'category' => 'ga_claim',
            ],
        ])->save();

        $this->assertSame(
            route('qc.dashboard', absolute: false),
            app(NotificationUrlResolver::class)->resolve($stored->fresh(), $this->qc),
        );

        $ga = User::factory()->create(['role' => 'ga', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $onBehalf = $this->claimFor($this->qcEmployee, $ga);
        app(GaClaimService::class)->notifyClaimantApproved($onBehalf, 'VCH-1');

        $this->assertSame(1, $this->qc->notifications()->count());
        $this->assertSame(1, $ga->notifications()->count());
    }

    /** Heading a department is a separate duty from filing claims, so the approval queue stays. */
    public function test_a_qc_department_head_keeps_the_approval_queue(): void
    {
        $this->department->update(['head_employee_id' => $this->qcEmployee->id]);
        $staff = User::factory()->create(['role' => 'employee', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $advance = $this->claimFor($this->employeeFor($staff, 'Staff Member'), $staff, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'status' => GaClaimStatus::PENDING_DEPT_HEAD->value,
        ]);
        $head = $this->qc->fresh();

        $this->assertTrue($head->can('viewAsDeptHead', $advance));
        $this->actingAs($head)->get(route('dept-head.approvals.index'))->assertOk();
        $this->assertContains(
            'qc.dept-head-approvals',
            array_column(app(MenuAccessService::class)->sidebarTreeFor($head), 'slug'),
        );
    }

    private function employeeFor(User $user, string $name): Employee
    {
        return Employee::create([
            'user_id' => $user->id,
            'name' => $name,
            'department' => $this->department->name,
            'department_id' => $this->department->id,
            'bank_name' => 'BCA',
            'account_number' => (string) (1000000000 + $user->id),
            'account_holder_name' => $name,
            'is_active' => true,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function claimFor(Employee $employee, User $submitter, array $attributes = []): GaClaim
    {
        return GaClaim::create([
            'claim_number' => 'CLM-'.Str::upper(Str::random(10)),
            'employee_id' => $employee->id,
            'department_id' => $employee->department_id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-12-01',
            'amount' => '125000.00',
            'description' => 'Transport audit',
            'status' => GaClaimStatus::SUBMITTED->value,
            'submitted_by' => $submitter->id,
            'submitted_at' => now(),
            ...$attributes,
        ]);
    }
}
