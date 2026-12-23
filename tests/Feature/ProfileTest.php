<?php

namespace Tests\Feature;

use App\Models\AuthAuditLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Supplier;
use App\Models\SupplierChangeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get('/profile');

        $response->assertOk()
            ->assertSeeText('My Profile')
            ->assertSee('Account Information')
            ->assertDontSeeText('Change Password')
            ->assertSeeText('Two-Factor Authentication')
            ->assertDontSeeText('Active Sessions')
            ->assertDontSeeText('Log Out Other Devices')
            ->assertDontSeeText('Delete Account')
            ->assertDontSeeText('Danger Zone')
            ->assertDontSee('profile-security-title', false)
            ->assertDontSee('profile-danger-title', false)
            ->assertDontSee('confirmUserDeletionModal', false)
            ->assertDontSee('delete_account_password', false);
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();
        $email = $user->email;
        $verifiedAt = $user->email_verified_at;

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame($email, $user->email);
        $this->assertTrue($verifiedAt->equalTo($user->email_verified_at));
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_account_deletion_named_route_is_absent(): void
    {
        $this->assertNull(app('router')->getRoutes()->getByName('profile.destroy'));
    }

    public function test_obsolete_profile_delete_request_cannot_delete_the_authenticated_user(): void
    {
        $user = User::factory()->create();

        $this
            ->actingAs($user)
            ->delete('/profile', [
                'password' => 'password',
            ])->assertStatus(405);

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_obsolete_method_spoofed_profile_delete_cannot_delete_the_authenticated_user(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/profile', [
            '_method' => 'DELETE',
            'password' => 'password',
        ])->assertStatus(405);

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_administrator_cannot_delete_their_own_account_through_user_management(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->from(route('admin.users.index'))
            ->delete(route('admin.users.destroy', $admin))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('error', 'You cannot delete your own account.');

        $this->assertDatabaseHas('users', ['id' => $admin->id]);
        $this->assertAuthenticatedAs($admin);
    }

    public function test_internal_user_profile_shows_last_sign_in_employee_and_headed_departments(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);
        $department = Department::create([
            'name' => 'Procurement Operations',
            'is_active' => true,
        ]);
        $employee = Employee::create([
            'user_id' => $user->id,
            'name' => 'Rina Kartika',
            'npk' => 'EMP-9042',
            'department_id' => $department->id,
            'department' => $department->name,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'Rina Kartika',
            'is_active' => true,
        ]);
        $department->update(['head_employee_id' => $employee->id]);

        AuthAuditLog::create([
            'user_id' => $user->id,
            'event' => 'login_success',
            'ip_address' => '10.10.20.5',
            'user_agent' => 'Mozilla/5.0',
        ]);

        $response = $this->actingAs($user)->get(route('profile.edit'))->assertOk();
        $response->assertSeeText('Rina Kartika')
            ->assertSeeText('EMP-9042')
            ->assertSeeText('Procurement Operations')
            ->assertSeeText(__('profile.department_head'))
            ->assertDontSeeText(__('profile.never_signed_in'))
            ->assertDontSeeText(__('profile.supplier_profiles'));
    }

    public function test_supplier_profile_shows_only_granted_scope_master_profile_links(): void
    {
        $importOnly = User::factory()->create(['role' => 'supplier']);
        $importOnly->supplierScopes()->delete();
        $importOnly->supplierScopes()->firstOrCreate(['scope' => 'import']);
        $this->actingAs($importOnly)
            ->withSession(['supplier_context' => 'import'])
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee(route('supplier.company-profile.show'), false)
            ->assertDontSee(route('local-supplier.vendor-profile.show'), false);

        $localOnly = User::factory()->create(['role' => 'supplier']);
        $localOnly->supplierScopes()->delete();
        $localOnly->supplierScopes()->firstOrCreate(['scope' => 'local']);
        $this->actingAs($localOnly)
            ->withSession(['supplier_context' => 'local'])
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee(route('local-supplier.vendor-profile.show'), false)
            ->assertDontSee(route('supplier.company-profile.show'), false);

        $dual = User::factory()->create(['role' => 'supplier']);
        $dual->supplierScopes()->firstOrCreate(['scope' => 'import']);
        $dual->supplierScopes()->firstOrCreate(['scope' => 'local']);
        $this->actingAs($dual)
            ->withSession(['supplier_context' => 'import'])
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee(route('supplier.company-profile.show'), false)
            ->assertSee(route('local-supplier.vendor-profile.show'), false)
            ->assertSee('data-portal-switch-form', false);
    }

    public function test_profile_renders_infor_ln_ergonomics_copy_email_security_readiness_and_no_font_mono(): void
    {
        $user = User::factory()->create([
            'role' => 'purchasing',
            'two_factor_secret' => 'TESTSECRETKEY',
            'two_factor_confirmed_at' => now()->subDay(),
            'two_factor_recovery_codes' => ['CODE-1', 'CODE-2'],
        ]);

        AuthAuditLog::create([
            'user_id' => $user->id,
            'event' => 'login_success',
            'ip_address' => '10.20.30.40',
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0',
        ]);
        AuthAuditLog::create([
            'user_id' => $user->id,
            'event' => 'login_failed',
            'ip_address' => '10.20.30.99',
            'user_agent' => 'Mozilla/5.0',
        ]);

        $response = $this->actingAs($user)->get(route('profile.edit'))->assertOk();

        $response
            ->assertSee('data-copy-email-btn', false)
            ->assertDontSee('name="email"', false)
            ->assertDontSee('tw:font-mono', false)
            ->assertSee(route('profile.security').'#security-two-factor-title', false)
            ->assertSeeText(__('profile.password_status'))
            ->assertSeeText(__('profile.signed_in_devices'))
            ->assertSeeText(__('profile.recovery_codes_low', ['count' => 2]))
            ->assertSeeText(__('profile.failed_sign_ins_notice', ['count' => 1]))
            ->assertSeeText(__('profile.employee_not_linked'))
            ->assertSeeText(__('profile.workspace_preferences'))
            ->assertSeeText(__('navigation.account_nav.full_view_short'))
            ->assertSeeText('10.20.30.40');
    }

    public function test_supplier_profile_shows_readonly_master_summary_without_sensitive_tax_or_bank_fields(): void
    {
        $supplierUser = User::factory()->create(['role' => 'supplier']);
        $supplierUser->supplierScopes()->delete();
        $supplierUser->supplierScopes()->firstOrCreate(['scope' => 'local']);

        Supplier::create([
            'user_id' => $supplierUser->id,
            'company_title' => 'PT',
            'company_name' => 'Nusantara Precision',
            'vendor_category' => 'Barang',
            'is_pkp' => true,
            'pic_name' => 'Budi Santoso',
            'pic_email' => 'pic@nusantara.test',
            'npwp' => '01.234.567.8-901.000',
            'nib' => '1234567890123',
        ]);

        SupplierChangeRequest::create([
            'supplier_id' => $supplierUser->id,
            'change_type' => SupplierChangeRequest::TYPE_PROFILE,
            'current_data_snapshot' => [],
            'proposed_data' => ['pic_name' => 'Budi Updated'],
            'status' => SupplierChangeRequest::STATUS_PENDING,
            'requested_by' => $supplierUser->id,
            'requested_at' => now(),
        ]);

        $response = $this->actingAs($supplierUser)
            ->withSession(['supplier_context' => 'local'])
            ->get(route('profile.edit'))
            ->assertOk();

        $response
            ->assertSeeText('PT Nusantara Precision')
            ->assertSeeText('Budi Santoso')
            ->assertSeeText(__('profile.pending_change_requests', ['count' => 1]))
            ->assertDontSeeText('01.234.567.8-901.000')
            ->assertDontSeeText('1234567890123');
    }
}
