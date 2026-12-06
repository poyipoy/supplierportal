<?php

namespace Tests\Feature\Security;

use App\Exceptions\BusinessRuleException;
use App\Models\AuthReconnectGrant;
use App\Models\Department;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\GaClaim;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierBankAccount;
use App\Models\SupplierRegistrationAccess;
use App\Models\User;
use App\Services\Ga\EmployeeAccountService;
use App\Services\Ga\GaApprovalService;
use App\Services\Ga\GaClaimService;
use App\Services\Ga\GaDeptHeadApprovalService;
use App\Services\SupplierRegistrationService;
use App\Support\SupplierComplianceQuestionnaire;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class RegistrationAndGaSoDHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        Notification::fake();
    }

    public function test_rejected_supplier_reregistration_requires_ownership_proof_and_wipes_security_artifacts(): void
    {
        $service = app(SupplierRegistrationService::class);
        $reviewer = User::factory()->create(['role' => 'admin']);

        $initial = $service->submitInitialRegistration(
            data: $this->validRegistrationPayload(['email' => 'rejected-owner@example.test']),
            files: $this->validRegistrationFiles(),
        );
        $service->rejectRegistration($initial['attempt'], $reviewer, 'Incomplete compliance documentation.');

        $user = $initial['attempt']->user->fresh();
        $user->forceFill([
            'two_factor_secret' => 'SECRET-KEY-OLD',
            'two_factor_recovery_codes' => ['hash-1'],
            'two_factor_confirmed_at' => now(),
        ])->saveQuietly();
        DB::table('auth_known_devices')->insert([
            'user_id' => $user->id,
            'device_hash' => hash('sha256', 'old-device'),
            'last_ip_address' => '127.0.0.1',
            'last_user_agent' => 'OldBrowser/1.0',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
        AuthReconnectGrant::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', 'old-grant'),
            'session_id' => 'old-reg-session',
            'auth_session_version' => (int) $user->auth_session_version,
            'sso_authenticated' => false,
            'issued_at' => now(),
            'expires_at' => now()->addHours(2),
        ]);
        $oldVersion = (int) $user->auth_session_version;

        // 1. No ownership proof -> rejected.
        $this->post(route('supplier.register.store'), $this->validRegistrationPayload([
            'email' => 'rejected-owner@example.test',
        ]))->assertSessionHasErrors('email');

        // 2. Wrong previous_password -> rejected.
        $this->post(route('supplier.register.store'), $this->validRegistrationPayload([
            'email' => 'rejected-owner@example.test',
            'previous_password' => 'WrongPassword123!',
        ]))->assertSessionHasErrors('previous_password');

        // 3. Valid previous_access_key proof -> succeeds & wipes 2FA / known devices / grants / pending banks.
        $this->post(route('supplier.register.store'), $this->validRegistrationPayload([
            'email' => 'rejected-owner@example.test',
            'previous_access_key' => $initial['access_key'],
            'password' => 'RotatedPass!2026',
            'password_confirmation' => 'RotatedPass!2026',
            'account_number' => '9990001112223',
        ]))->assertRedirect(route('supplier.registration.success'));

        $user->refresh();
        $this->assertNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertGreaterThan($oldVersion, $user->auth_session_version);
        $this->assertDatabaseMissing('auth_known_devices', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('auth_reconnect_grants', ['user_id' => $user->id, 'revoked_at' => null]);
        $this->assertSame('9990001112223', $user->supplierBankAccounts()->where('status', SupplierBankAccount::STATUS_PENDING)->sole()->account_number);

        // 4. Active isolated registration session also works as ownership proof on a subsequent cycle.
        $secondAttempt = $user->registrationAttempts()->orderByDesc('attempt_number')->firstOrFail();
        $service->rejectRegistration($secondAttempt, $reviewer, 'Second rejection for session proof test.');

        $this->post(route('supplier.registration.access.credentials'), [
            'email' => 'rejected-owner@example.test',
            'password' => 'RotatedPass!2026',
        ])->assertRedirect(route('supplier.registration.status'));

        $this->post(route('supplier.register.store'), $this->validRegistrationPayload([
            'email' => 'rejected-owner@example.test',
            'password' => 'ThirdPass!2026',
            'password_confirmation' => 'ThirdPass!2026',
        ]))->assertRedirect(route('supplier.registration.success'));
    }

    public function test_reregistration_is_blocked_for_non_supplier_or_previously_approved_or_operational_records(): void
    {
        $service = app(SupplierRegistrationService::class);
        $reviewer = User::factory()->create(['role' => 'admin']);

        // 1. Non-supplier role even with REJECTED status is blocked.
        $staff = User::factory()->create(['role' => 'purchasing']);
        $staff->forceFill([
            'account_status' => User::ACCOUNT_STATUS_REJECTED,
            'is_active' => false,
        ])->saveQuietly();
        $this->post(route('supplier.register.store'), $this->validRegistrationPayload([
            'email' => $staff->email,
            'previous_password' => 'password',
        ]))->assertSessionHasErrors('email');

        // 2. Previously APPROVED attempt blocks re-registration even if user was later set to REJECTED.
        $approvedRes = $service->submitInitialRegistration(
            data: $this->validRegistrationPayload([
                'email' => 'was-approved@example.test',
                'nib' => '7777666655551',
                'npwp' => '02.345.678.9-412.001',
            ]),
            files: $this->validRegistrationFiles(),
        );
        $service->approveRegistration(
            attempt: $approvedRes['attempt'],
            reviewer: $reviewer,
            scopes: [Supplier::SCOPE_LOCAL],
            vendorCategory: 'Barang',
            confirmBankDeclaration: false,
        );
        $approvedUser = $approvedRes['attempt']->user->fresh();
        $approvedUser->forceFill([
            'account_status' => User::ACCOUNT_STATUS_REJECTED,
            'is_active' => false,
        ])->saveQuietly();
        $approvedUser->supplier->update(['nib_fingerprint' => null, 'tax_identity_fingerprint' => null]);

        $this->post(route('supplier.register.store'), $this->validRegistrationPayload([
            'email' => 'was-approved@example.test',
            'nib' => '7777666655551',
            'npwp' => '02.345.678.9-412.001',
            'previous_password' => 'Password123!',
        ]))->assertSessionHasErrors('email');

        // 3. Rejected supplier with operational PurchaseOrder is blocked.
        $poRes = $service->submitInitialRegistration(
            data: $this->validRegistrationPayload([
                'email' => 'has-po@example.test',
                'nib' => '8888666655551',
                'npwp' => '03.345.678.9-412.001',
            ]),
            files: $this->validRegistrationFiles(),
        );
        $service->rejectRegistration($poRes['attempt'], $reviewer, 'Rejected');
        $rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => '2026-08-01',
            'created_by' => $reviewer->id,
        ]);
        PurchaseOrder::create([
            'supplier_id' => $poRes['attempt']->user_id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/REJ/001',
            'status' => 'active',
            'created_by' => $reviewer->id,
        ]);

        $this->post(route('supplier.register.store'), $this->validRegistrationPayload([
            'email' => 'has-po@example.test',
            'nib' => '8888666655551',
            'npwp' => '03.345.678.9-412.001',
            'previous_password' => 'Password123!',
        ]))->assertSessionHasErrors('email');
    }

    public function test_reject_registration_blocks_stale_attempt_and_active_account_and_revoked_old_cycle_access(): void
    {
        $service = app(SupplierRegistrationService::class);
        $reviewer = User::factory()->create(['role' => 'admin']);

        $first = $service->submitInitialRegistration(
            data: $this->validRegistrationPayload(['email' => 'cycle@example.test']),
            files: $this->validRegistrationFiles(),
        );
        $service->requestRevision($first['attempt'], $reviewer, 'Attach updated NIB');
        $service->resubmitRevision(
            $first['attempt']->user->fresh(),
            $this->validRegistrationPayload(['email' => 'cycle@example.test']),
            $this->validRegistrationFiles(),
        );

        // Stale first attempt (now REVISION / superseded by attempt #2) must refuse rejection.
        try {
            $service->rejectRegistration($first['attempt'], $reviewer, 'Late rejection of stale attempt');
            $this->fail('Expected DomainException on stale attempt rejection.');
        } catch (\DomainException $e) {
            $this->assertSame(__('local_procurement.registration.reject_stale_attempt'), $e->getMessage());
        }

        // Reject latest attempt #2, then re-register to mint access #2.
        $latest = $first['attempt']->user->registrationAttempts()->orderByDesc('attempt_number')->firstOrFail();
        $service->rejectRegistration($latest, $reviewer, 'Reject cycle 1');

        $oldAccess = SupplierRegistrationAccess::query()->where('user_id', $first['attempt']->user_id)->firstOrFail();
        $service->submitInitialRegistration(
            data: $this->validRegistrationPayload([
                'email' => 'cycle@example.test',
                'previous_password' => 'Password123!',
            ]),
            files: $this->validRegistrationFiles(),
        );

        // Cycle 1 key/reference and stale cycle session must be rejected after cycle 2 rotation.
        $this->assertNull($service->authenticateAccess($first['reference'], $first['access_key']));
        $this->withSession([
            'registration_access_id' => $oldAccess->id,
            'registration_user_id' => $oldAccess->user_id,
            'registration_cycle_reference' => $first['reference'],
        ])->get(route('supplier.registration.status'))
            ->assertRedirect(route('supplier.registration.access-form'))
            ->assertSessionMissing('registration_access_id');

        // Rejecting an already ACTIVE user must throw DomainException.
        $pendingAttempt = $first['attempt']->user->registrationAttempts()->orderByDesc('attempt_number')->firstOrFail();
        $first['attempt']->user->forceFill(['account_status' => User::ACCOUNT_STATUS_ACTIVE, 'is_active' => true])->saveQuietly();
        try {
            $service->rejectRegistration($pendingAttempt, $reviewer, 'Reject active user');
            $this->fail('Expected DomainException on active account rejection.');
        } catch (\DomainException $e) {
            $this->assertSame(__('local_procurement.registration.reject_active_account'), $e->getMessage());
        }
    }

    public function test_ga_employee_controller_blocks_head_account_replacement_via_create_new_or_link_existing(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $headUser = User::factory()->create(['role' => 'employee']);
        $otherUser = User::factory()->create(['role' => 'employee']);
        $dept = Department::create(['name' => 'Engineering', 'is_active' => true]);

        $headEmp = Employee::create([
            'user_id' => $headUser->id,
            'name' => 'Dept Head Emp',
            'department' => $dept->name,
            'department_id' => $dept->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '1122334455',
            'account_holder_name' => 'Dept Head Emp',
            'is_active' => true,
        ]);
        $dept->update(['head_employee_id' => $headEmp->id]);

        // 1. MODE_CREATE_NEW on an active department head must be blocked.
        $this->actingAs($admin)->putJson(route('ga.employees.update', $headEmp), [
            'name' => $headEmp->name,
            'department_id' => $dept->hash,
            'is_active' => true,
            'account_mode' => EmployeeAccountService::MODE_CREATE_NEW,
            'account_email' => 'replacement-head@example.test',
            'account_password' => 'StrongPassword123!',
            'account_password_confirmation' => 'StrongPassword123!',
        ])->assertStatus(422);

        $this->assertSame($headUser->id, $headEmp->fresh()->user_id);
        $this->assertDatabaseMissing('users', ['email' => 'replacement-head@example.test']);

        // 2. MODE_LINK_EXISTING switching user on an active department head must be blocked.
        $this->actingAs($admin)->putJson(route('ga.employees.update', $headEmp), [
            'name' => $headEmp->name,
            'department_id' => $dept->hash,
            'is_active' => true,
            'account_mode' => EmployeeAccountService::MODE_LINK_EXISTING,
            'linked_user_id' => $otherUser->id,
        ])->assertStatus(422);

        $this->assertSame($headUser->id, $headEmp->fresh()->user_id);
    }

    public function test_ga_payee_user_id_sod_holds_even_after_employee_user_is_unlinked(): void
    {
        config()->set('ga_claims.ga_approval.enabled', true);
        $dept = Department::create(['name' => 'GA & Admin Dept', 'is_active' => true]);
        $otherDeptHeadUser = User::factory()->create(['role' => 'employee']);
        $otherDeptHeadEmp = Employee::create([
            'user_id' => $otherDeptHeadUser->id,
            'name' => 'Other Dept Head',
            'department' => $dept->name,
            'department_id' => $dept->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '7000100010',
            'account_holder_name' => 'Other Dept Head',
            'is_active' => true,
        ]);
        $dept->update(['head_employee_id' => $otherDeptHeadEmp->id]);

        // Case A: GA approver submits own Business Travel claim -> unlink -> still blocked in queue and approve().
        $gaApprover = User::factory()->create(['role' => 'ga']);
        $gaEmp = Employee::create([
            'user_id' => $gaApprover->id,
            'name' => 'Dina GA Payee',
            'department' => $dept->name,
            'department_id' => $dept->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '7000200020',
            'account_holder_name' => 'Dina GA Payee',
            'is_active' => true,
        ]);

        $gaClaim = app(GaClaimService::class)->submitClaim($gaApprover, [
            'employee_id' => $gaEmp->id,
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'claim_date' => '2026-12-01',
            'amount' => '350000.00',
            'description' => 'Site visit travel claim',
        ], ['supporting' => NativeFileFixtures::upload('travel.pdf', 600)]);

        $this->assertSame(GaClaim::STATUS_PENDING_GA, $gaClaim->status);
        $this->assertSame($gaApprover->id, $gaClaim->payee_user_id);

        // Unlink employee.user_id to simulate attacker/admin unlinking account before approval.
        $gaEmp->update(['user_id' => null]);

        $gaService = app(GaApprovalService::class);
        $this->assertFalse($gaService->scopedQueueQuery($gaApprover, 'pending')->whereKey($gaClaim->id)->exists());
        try {
            $gaService->approve($gaClaim->fresh(), $gaApprover);
            $this->fail('Unlinked payee must still be blocked by GA SoD via payee_user_id.');
        } catch (AuthorizationException) {
            $this->assertSame(GaClaim::STATUS_PENDING_GA, $gaClaim->fresh()->status);
        }

        // Case B: Escalation-capable Admin submits Advance Payment -> unlink -> still blocked in Dept Head queue & approve().
        $adminPayee = User::factory()->create(['role' => 'admin']);
        $adminEmp = Employee::create([
            'user_id' => $adminPayee->id,
            'name' => 'Admin Payee',
            'department' => $dept->name,
            'department_id' => $dept->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '7000300030',
            'account_holder_name' => 'Admin Payee',
            'is_active' => true,
        ]);

        $advanceClaim = app(GaClaimService::class)->submitClaim($adminPayee, [
            'employee_id' => $adminEmp->id,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-02',
            'amount' => '900000.00',
            'description' => 'Unlink SoD advance test',
        ]);

        $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, $advanceClaim->status);
        $this->assertSame($adminPayee->id, $advanceClaim->payee_user_id);

        // Simulate department losing its head so escalation applies AND employee.user_id unlinked.
        $dept->update(['head_employee_id' => null]);
        $adminEmp->update(['user_id' => null]);

        $deptHeadService = app(GaDeptHeadApprovalService::class);
        $this->assertFalse($deptHeadService->scopedQueueQuery($adminPayee, 'pending')->whereKey($advanceClaim->id)->exists());
        try {
            $deptHeadService->approve($advanceClaim->fresh(), $adminPayee);
            $this->fail('Unlinked payee must still be blocked by Dept Head SoD via payee_user_id.');
        } catch (AuthorizationException) {
            $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, $advanceClaim->fresh()->status);
        }
    }

    public function test_deactivated_approved_supplier_cannot_access_status_and_legacy_bcrypt_credentials_work(): void
    {
        $service = app(SupplierRegistrationService::class);
        $reviewer = User::factory()->create(['role' => 'admin']);

        // 1. Deactivated approved supplier is blocked from password status login, key access, and active session status view.
        $approvedRes = $service->submitInitialRegistration(
            data: $this->validRegistrationPayload([
                'email' => 'deactivated-approved@example.test',
                'nib' => '5555444433331',
                'npwp' => '05.345.678.9-412.001',
            ]),
            files: $this->validRegistrationFiles(),
        );
        $service->approveRegistration(
            attempt: $approvedRes['attempt'],
            reviewer: $reviewer,
            scopes: [Supplier::SCOPE_LOCAL],
            vendorCategory: 'Barang',
            confirmBankDeclaration: false,
        );

        $approvedUser = $approvedRes['attempt']->user->fresh();
        $access = SupplierRegistrationAccess::query()->where('user_id', $approvedUser->id)->firstOrFail();
        $access->update(['expires_at' => now()->subDay()]);
        $approvedUser->forceFill([
            'is_active' => false,
        ])->saveQuietly();

        $this->assertFalse($access->fresh(['user', 'latestAttempt'])->canViewStatus());
        $this->assertNull($service->authenticateWithCredentials('deactivated-approved@example.test', 'Password123!'));
        $this->assertTrue($access->fresh()->expires_at->isPast());

        $this->post(route('supplier.registration.access.credentials'), [
            'email' => 'deactivated-approved@example.test',
            'password' => 'Password123!',
        ])->assertRedirect()->assertSessionHasErrors('email', null, 'credentials');

        // Also blocked if is_active is true but account_status is no longer ACTIVE.
        $approvedUser->forceFill([
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_REJECTED,
        ])->saveQuietly();
        $this->assertFalse($access->fresh(['user', 'latestAttempt'])->canViewStatus());
        $this->assertNull($service->authenticateWithCredentials('deactivated-approved@example.test', 'Password123!'));

        // 2. Legacy bcrypt ($2y$) supplier password works under argon.verify => true without HTTP 500.
        $bcryptRes = $service->submitInitialRegistration(
            data: $this->validRegistrationPayload([
                'email' => 'legacy-bcrypt-supplier@example.test',
                'nib' => '5555444433332',
                'npwp' => '05.345.678.9-412.002',
            ]),
            files: $this->validRegistrationFiles(),
        );
        $bcryptUser = $bcryptRes['attempt']->user->fresh();
        DB::table('users')
            ->where('id', $bcryptUser->id)
            ->update(['password' => Hash::driver('bcrypt')->make('Password123!')]);

        $this->post(route('supplier.registration.access.credentials'), [
            'email' => 'legacy-bcrypt-supplier@example.test',
            'password' => 'Password123!',
        ])->assertRedirect(route('supplier.registration.status'));

        // Legacy bcrypt also works for rejected re-registration ownership proof.
        $service->rejectRegistration($bcryptRes['attempt'], $reviewer, 'Needs updated docs');
        $this->post(route('supplier.register.store'), $this->validRegistrationPayload([
            'email' => 'legacy-bcrypt-supplier@example.test',
            'nib' => '5555444433332',
            'npwp' => '05.345.678.9-412.002',
            'previous_password' => 'Password123!',
            'password' => 'NewArgonPass!2026',
            'password_confirmation' => 'NewArgonPass!2026',
        ]))->assertRedirect(route('supplier.registration.success'));
    }

    public function test_reject_registration_bumps_session_version_and_revokes_known_devices_and_grants(): void
    {
        $service = app(SupplierRegistrationService::class);
        $reviewer = User::factory()->create(['role' => 'admin']);

        $res = $service->submitInitialRegistration(
            data: $this->validRegistrationPayload([
                'email' => 'reject-revoke@example.test',
                'nib' => '5555444433333',
                'npwp' => '05.345.678.9-412.003',
            ]),
            files: $this->validRegistrationFiles(),
        );

        $user = $res['attempt']->user->fresh();
        $oldVersion = (int) $user->auth_session_version;
        $oldRemember = (string) $user->remember_token;

        DB::table('auth_known_devices')->insert([
            'user_id' => $user->id,
            'device_hash' => hash('sha256', 'pending-supplier-device'),
            'last_ip_address' => '127.0.0.1',
            'last_user_agent' => 'PendingBrowser/1.0',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
        AuthReconnectGrant::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', 'pending-supplier-grant'),
            'session_id' => 'pending-supplier-session',
            'device_hash' => hash('sha256', 'pending-supplier-device'),
            'auth_session_version' => $oldVersion,
            'sso_authenticated' => false,
            'issued_at' => now(),
            'expires_at' => now()->addHours(4),
        ]);

        $service->rejectRegistration($res['attempt'], $reviewer, 'Rejected with cleanup');

        $user->refresh();
        $this->assertGreaterThan($oldVersion, (int) $user->auth_session_version);
        $this->assertNotSame($oldRemember, (string) $user->remember_token);
        $this->assertDatabaseMissing('auth_known_devices', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('auth_reconnect_grants', ['user_id' => $user->id, 'revoked_at' => null]);
    }

    public function test_employee_account_service_enforces_head_admin_self_and_pending_claim_sod_guards(): void
    {
        config()->set('ga_claims.ga_approval.enabled', true);
        $accountService = app(EmployeeAccountService::class);
        $admin = User::factory()->create(['role' => 'admin']);
        $ga = User::factory()->create(['role' => 'ga']);
        $staff = User::factory()->create(['role' => 'employee']);
        $dept = Department::create(['name' => 'Operations Security', 'is_active' => true]);

        // 1. Service-level head displacement guard on MODE_CREATE_NEW and MODE_LINK_EXISTING.
        $headUser = User::factory()->create(['role' => 'employee']);
        $headEmp = Employee::create([
            'user_id' => $headUser->id,
            'name' => 'Service Head Emp',
            'department' => $dept->name,
            'department_id' => $dept->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '8000100010',
            'account_holder_name' => 'Service Head Emp',
            'is_active' => true,
        ]);
        $dept->update(['head_employee_id' => $headEmp->id]);

        try {
            $accountService->applyAccountConfiguration($headEmp, [
                'account_mode' => EmployeeAccountService::MODE_CREATE_NEW,
                'account_email' => 'service-head-replace@example.test',
                'account_password' => 'StrongPassword123!',
            ], $admin);
            $this->fail('Expected BusinessRuleException for direct service head replacement via MODE_CREATE_NEW.');
        } catch (BusinessRuleException) {
            $this->assertSame($headUser->id, $headEmp->fresh()->user_id);
        }

        try {
            $accountService->applyAccountConfiguration($headEmp, [
                'account_mode' => EmployeeAccountService::MODE_LINK_EXISTING,
                'linked_user_id' => $staff->id,
            ], $admin);
            $this->fail('Expected BusinessRuleException for direct service head replacement via MODE_LINK_EXISTING.');
        } catch (BusinessRuleException) {
            $this->assertSame($headUser->id, $headEmp->fresh()->user_id);
        }

        // 2. Non-Admin (GA) cannot unlink or displace an Employee linked to an Admin account.
        $adminEmp = Employee::create([
            'user_id' => $admin->id,
            'name' => 'Linked Admin Emp',
            'department' => $dept->name,
            'department_id' => $dept->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '8000200020',
            'account_holder_name' => 'Linked Admin Emp',
            'is_active' => true,
        ]);

        foreach ([
            ['account_mode' => EmployeeAccountService::MODE_UNLINK],
            ['account_mode' => EmployeeAccountService::MODE_LINK_EXISTING, 'linked_user_id' => $staff->id],
            ['account_mode' => EmployeeAccountService::MODE_CREATE_NEW, 'account_email' => 'displace-admin@example.test', 'account_password' => 'StrongPassword123!'],
        ] as $payload) {
            try {
                $accountService->applyAccountConfiguration($adminEmp, $payload, $ga);
                $this->fail('GA actor must not displace/unlink an Admin-linked employee.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('account_mode', $e->errors());
            }
        }
        $this->assertSame($admin->id, $adminEmp->fresh()->user_id);

        // 3. Non-Admin (GA) cannot unlink their own linked employee account.
        $gaEmp = Employee::create([
            'user_id' => $ga->id,
            'name' => 'Self GA Emp',
            'department' => $dept->name,
            'department_id' => $dept->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '8000300030',
            'account_holder_name' => 'Self GA Emp',
            'is_active' => true,
        ]);

        try {
            $accountService->applyAccountConfiguration($gaEmp, ['account_mode' => EmployeeAccountService::MODE_UNLINK], $ga);
            $this->fail('Non-Admin must not unlink their own employee account.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('account_mode', $e->errors());
        }
        $this->assertSame($ga->id, $gaEmp->fresh()->user_id);

        // 4. Unlinking an employee with a PENDING_GA claim is blocked even for Admin.
        $claimEmp = Employee::create([
            'user_id' => $staff->id,
            'name' => 'Pending Claim Emp',
            'department' => $dept->name,
            'department_id' => $dept->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '8000400040',
            'account_holder_name' => 'Pending Claim Emp',
            'is_active' => true,
        ]);

        app(GaClaimService::class)->submitClaim($staff, [
            'employee_id' => $claimEmp->id,
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'claim_date' => '2026-12-01',
            'amount' => '250000.00',
            'description' => 'Pending approval claim',
        ], ['supporting' => NativeFileFixtures::upload('travel.pdf', 600)]);

        try {
            $accountService->applyAccountConfiguration($claimEmp, ['account_mode' => EmployeeAccountService::MODE_UNLINK], $admin);
            $this->fail('Employee with pending GA claim must not be unlinked.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('account_mode', $e->errors());
        }
        $this->assertSame($staff->id, $claimEmp->fresh()->user_id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validRegistrationPayload(array $overrides = []): array
    {
        return array_merge([
            'company_title' => 'PT',
            'company_name' => 'PT Uji Keamanan Nusantara',
            'address' => 'Jl. Industri No. 10, Cikarang',
            'phone' => '021-5551234',
            'category' => 'Steel Supplier',
            'is_pkp' => '1',
            'nib' => '1234567890999',
            'npwp' => '01.234.567.8-412.999',
            'pic_name' => 'Budi Santoso',
            'pic_email' => 'budi@ujikeamanan.example.test',
            'pic_phone' => '081234567899',
            'bank_name' => 'Bank Mandiri',
            'account_number' => '1230009876999',
            'account_holder_name' => 'PT Uji Keamanan Nusantara',
            'email' => 'security-reg@example.test',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'nib_file' => NativeFileFixtures::upload('nib.pdf', 500),
            'npwp_file' => UploadedFile::fake()->image('npwp.jpg', 20, 20),
            'sknr_file' => NativeFileFixtures::upload('sknr.pdf', 600),
            'sppkp_file' => NativeFileFixtures::upload('sppkp.pdf', 600),
            'questionnaire' => array_fill_keys(SupplierComplianceQuestionnaire::keys(), SupplierComplianceQuestionnaire::NO),
        ], $overrides);
    }

    /**
     * @return array<string, UploadedFile>
     */
    private function validRegistrationFiles(): array
    {
        return [
            'nib_file' => NativeFileFixtures::upload('nib.pdf', 500),
            'npwp_file' => UploadedFile::fake()->image('npwp.jpg', 20, 20),
            'sknr_file' => NativeFileFixtures::upload('sknr.pdf', 600),
            'sppkp_file' => NativeFileFixtures::upload('sppkp.pdf', 600),
        ];
    }
}
