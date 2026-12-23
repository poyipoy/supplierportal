<?php

namespace Tests\Feature\Security;

use App\Models\AuthReconnectGrant;
use App\Models\AuthRememberToken;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TwoFactorAndAdminStepUpHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_recovery_codes_regeneration_requires_valid_totp_and_rejects_recovery_or_missing_code(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);

        $start = $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('profile.two-factor.start'))
            ->assertRedirect(route('profile.two-factor.setup'));

        $secret = Crypt::decryptString($start->getSession()->get(TwoFactorService::PENDING_SETUP_KEY));
        $totp = app(TwoFactorService::class)->authenticator()->getCurrentOtp($secret);

        $confirm = $this->post(route('profile.two-factor.confirm'), ['code' => $totp])
            ->assertOk();
        $initialCodes = $confirm->viewData('codes');
        $this->assertCount(8, $initialCodes);

        // Missing code fails validation.
        $this->post(route('profile.two-factor.recovery-codes'), [])
            ->assertSessionHasErrors('code', null, 'regenerateRecoveryCodes');

        // Using a recovery code instead of 6-digit TOTP must be rejected.
        $this->post(route('profile.two-factor.recovery-codes'), ['code' => $initialCodes[0]])
            ->assertSessionHasErrors('code', null, 'regenerateRecoveryCodes');

        // Valid 6-digit TOTP (tested on a fresh subject within auth.security-action's 3-hit budget)
        // succeeds and rotates all 8 recovery codes.
        config()->set('auth_security.two_factor.window', 1);
        $this->flushSession();
        $user2 = User::factory()->create(['role' => 'purchasing']);
        $start2 = $this->actingAs($user2)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('profile.two-factor.start'))
            ->assertRedirect(route('profile.two-factor.setup'));

        $authenticator = app(TwoFactorService::class)->authenticator();
        $baseStep = $authenticator->getTimestamp();
        $secret2 = Crypt::decryptString($start2->getSession()->get(TwoFactorService::PENDING_SETUP_KEY));
        $totp2 = $authenticator->oathTotp($secret2, $baseStep - 1);
        $confirm2 = $this->post(route('profile.two-factor.confirm'), ['code' => $totp2])->assertOk();
        $codes2 = $confirm2->viewData('codes');

        $nextTotp2 = $authenticator->oathTotp($secret2, $baseStep);
        $regen = $this->post(route('profile.two-factor.recovery-codes'), ['code' => $nextTotp2])
            ->assertOk()
            ->assertViewIs('profile.two-factor-recovery-codes');

        $newCodes = $regen->viewData('codes');
        $this->assertCount(8, $newCodes);
        $this->assertNotSame($codes2, $newCodes);
    }

    public function test_critical_mfa_and_admin_destroy_routes_enforce_900_second_password_confirmation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create(['role' => 'purchasing']);
        $secret = app(TwoFactorService::class)->authenticator()->generateSecretKey(32);
        $admin->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
        ])->saveQuietly();

        // Stale password confirmation (> 900s ago) must fail step-up.
        $staleSession = ['auth.password_confirmed_at' => time() - 901];

        $this->actingAs($admin)->withSession($staleSession)
            ->postJson(route('profile.two-factor.start'))->assertStatus(423);
        $this->actingAs($admin)->withSession($staleSession)
            ->get(route('profile.two-factor.setup'))->assertRedirect(route('password.confirm'));
        $this->actingAs($admin)->withSession($staleSession)
            ->postJson(route('profile.two-factor.confirm'), ['code' => '123456'])->assertStatus(423);
        $this->actingAs($admin)->withSession($staleSession)
            ->postJson(route('profile.two-factor.recovery-codes'), ['code' => '123456'])->assertStatus(423);
        $this->actingAs($admin)->withSession($staleSession)
            ->deleteJson(route('profile.two-factor.destroy'), ['code' => '123456'])->assertStatus(423);
        $this->actingAs($admin)->withSession($staleSession)
            ->deleteJson(route('admin.users.destroy', $target))->assertStatus(423);

        $this->assertDatabaseHas('users', ['id' => $target->id]);
    }

    public function test_pending_mfa_challenge_is_invalidated_when_session_version_or_password_changes(): void
    {
        $service = app(TwoFactorService::class);
        $secret = $service->authenticator()->generateSecretKey(32);
        $user = User::factory()->create(['role' => 'purchasing']);
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
        ])->saveQuietly();

        // 1. Auth session version bump mid-challenge invalidates pending MFA login.
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.challenge'));
        $user->forceFill(['auth_session_version' => $user->auth_session_version + 1])->saveQuietly();

        $code = $service->authenticator()->getCurrentOtp($secret);
        $this->post(route('two-factor.challenge.store'), ['code' => $code])
            ->assertRedirect(route('login'))
            ->assertSessionMissing(TwoFactorService::PENDING_LOGIN_KEY);
        $this->assertGuest();

        // 2. Password change mid-challenge invalidates pending MFA login.
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.challenge'));
        $user->forceFill(['password' => Hash::make('RotatedStrongPass!2026')])->saveQuietly();

        $this->travel(35)->seconds();
        $nextCode = $service->authenticator()->getCurrentOtp($secret);
        $this->post(route('two-factor.challenge.store'), ['code' => $nextCode])
            ->assertRedirect(route('login'))
            ->assertSessionMissing(TwoFactorService::PENDING_LOGIN_KEY);
        $this->assertGuest();
    }

    public function test_recovery_code_verification_supports_app_previous_keys_fallback(): void
    {
        $oldKey = 'base64:'.base64_encode(random_bytes(32));
        $newKey = 'base64:'.base64_encode(random_bytes(32));

        config()->set('app.key', $oldKey);
        config()->set('app.previous_keys', []);
        $this->app->forgetInstance('encrypter');

        $user = User::factory()->create(['role' => 'purchasing']);
        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('profile.two-factor.start'))
            ->assertRedirect(route('profile.two-factor.setup'));

        $secret = Crypt::decryptString(session(TwoFactorService::PENDING_SETUP_KEY));
        $totp = app(TwoFactorService::class)->authenticator()->getCurrentOtp($secret);
        $confirm = $this->post(route('profile.two-factor.confirm'), ['code' => $totp])->assertOk();
        $codes = $confirm->viewData('codes');

        // Rotate app.key with oldKey preserved in app.previous_keys.
        config()->set('app.key', $newKey);
        config()->set('app.previous_keys', [$oldKey]);
        $this->app->forgetInstance('encrypter');

        $this->post('/logout');
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.challenge'));

        $this->post(route('two-factor.challenge.store'), ['code' => $codes[0]])
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    public function test_admin_self_guards_and_deactivation_wipe_sessions_grants_and_devices(): void
    {
        config()->set('session.driver', 'database');

        $admin = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create(['role' => 'purchasing']);
        $confirmed = ['auth.password_confirmed_at' => time()];

        // Self-deactivation blocked.
        $this->actingAs($admin)->withSession($confirmed)
            ->from(route('admin.users.edit', $admin))
            ->put(route('admin.users.update', $admin), [
                'name' => $admin->name,
                'role' => 'admin',
                'is_active' => '0',
            ])
            ->assertRedirect(route('admin.users.edit', $admin))
            ->assertSessionHas('error', __('admin.copy.you_cannot_deactivate_your_own_account'));
        $this->assertTrue((bool) $admin->fresh()->is_active);

        // Self-demotion blocked.
        $this->actingAs($admin)->withSession($confirmed)
            ->from(route('admin.users.edit', $admin))
            ->put(route('admin.users.update', $admin), [
                'name' => $admin->name,
                'role' => 'purchasing',
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.users.edit', $admin))
            ->assertSessionHas('error', __('admin.copy.you_cannot_demote_your_own_account'));
        $this->assertSame('admin', $admin->fresh()->role);

        // Populate sessions, known devices, remember tokens, and reconnect grants for target.
        DB::table('sessions')->insert([
            'id' => 'target-session-1',
            'user_id' => $target->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'TargetUA/1.0',
            'payload' => base64_encode(serialize(['_token' => 't'])),
            'last_activity' => time(),
        ]);
        DB::table('auth_known_devices')->insert([
            'user_id' => $target->id,
            'device_hash' => hash('sha256', 'target-device'),
            'last_ip_address' => '127.0.0.1',
            'last_user_agent' => 'TargetUA/1.0',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
        AuthRememberToken::query()->create([
            'user_id' => $target->id,
            'token_hash' => hash('sha256', 'target-remember'),
            'session_id' => 'target-session-1',
            'expires_at' => now()->addDays(10),
        ]);
        AuthReconnectGrant::query()->create([
            'user_id' => $target->id,
            'token_hash' => hash('sha256', 'target-grant'),
            'session_id' => 'target-session-1',
            'auth_session_version' => (int) $target->auth_session_version,
            'sso_authenticated' => false,
            'issued_at' => now(),
            'expires_at' => now()->addHours(4),
        ]);

        // Deactivate target via is_active = 0.
        $this->actingAs($admin)->withSession($confirmed)
            ->put(route('admin.users.update', $target), [
                'name' => $target->name,
                'role' => 'purchasing',
                'is_active' => '0',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $this->assertFalse((bool) $target->fresh()->is_active);
        $this->assertDatabaseMissing('sessions', ['user_id' => $target->id]);
        $this->assertDatabaseMissing('auth_known_devices', ['user_id' => $target->id]);
        $this->assertDatabaseMissing('auth_remember_tokens', ['user_id' => $target->id]);
        $this->assertDatabaseMissing('auth_reconnect_grants', ['user_id' => $target->id, 'revoked_at' => null]);
    }

    public function test_two_factor_setup_expires_after_ttl_and_cannot_overwrite_active_two_factor(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['role' => 'purchasing']);

        $start = $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->post(route('profile.two-factor.start'))
            ->assertRedirect(route('profile.two-factor.setup'));

        $secret = Crypt::decryptString($start->getSession()->get(TwoFactorService::PENDING_SETUP_KEY));
        $lifetime = (int) config('auth_security.two_factor.pending_lifetime_seconds', 600);

        // Travel past setup TTL -> setup secret expires and confirmation fails.
        $this->travel($lifetime + 5)->seconds();
        $code = app(TwoFactorService::class)->authenticator()->getCurrentOtp($secret);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->post(route('profile.two-factor.confirm'), ['code' => $code])
            ->assertSessionHasErrors('code');

        $this->assertFalse($user->fresh()->hasTwoFactorAuthentication());
        $this->assertNull(session(TwoFactorService::PENDING_SETUP_KEY));

        // Already-enabled user cannot have active 2FA silently overwritten via confirmSetup.
        $user2 = User::factory()->create(['role' => 'purchasing']);
        $start2 = $this->actingAs($user2)
            ->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->post(route('profile.two-factor.start'))
            ->assertRedirect(route('profile.two-factor.setup'));

        $pendingSecret2 = Crypt::decryptString($start2->getSession()->get(TwoFactorService::PENDING_SETUP_KEY));
        $existingSecret = app(TwoFactorService::class)->authenticator()->generateSecretKey(32);
        $user2->forceFill([
            'two_factor_secret' => $existingSecret,
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
        ])->saveQuietly();

        $code2 = app(TwoFactorService::class)->authenticator()->getCurrentOtp($pendingSecret2);
        $this->actingAs($user2)
            ->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->post(route('profile.two-factor.confirm'), ['code' => $code2])
            ->assertSessionHasErrors('code');

        $this->assertSame($existingSecret, $user2->fresh()->two_factor_secret);
    }

    public function test_pending_mfa_challenge_is_invalidated_when_role_or_two_factor_secret_changes(): void
    {
        $service = app(TwoFactorService::class);
        $secret = $service->authenticator()->generateSecretKey(32);
        $user = User::factory()->create(['role' => 'purchasing']);
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
        ])->saveQuietly();

        // 1. Role change mid-challenge invalidates pending MFA login.
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.challenge'));
        $user->forceFill(['role' => 'admin'])->saveQuietly();

        $code = $service->authenticator()->getCurrentOtp($secret);
        $this->post(route('two-factor.challenge.store'), ['code' => $code])
            ->assertRedirect(route('login'))
            ->assertSessionMissing(TwoFactorService::PENDING_LOGIN_KEY);
        $this->assertGuest();

        // 2. Two-factor secret rotation mid-challenge invalidates pending MFA login.
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.challenge'));
        $newSecret = $service->authenticator()->generateSecretKey(32);
        $user->forceFill(['two_factor_secret' => $newSecret])->saveQuietly();

        $newCode = $service->authenticator()->getCurrentOtp($newSecret);
        $this->post(route('two-factor.challenge.store'), ['code' => $newCode])
            ->assertRedirect(route('login'))
            ->assertSessionMissing(TwoFactorService::PENDING_LOGIN_KEY);
        $this->assertGuest();
    }

    public function test_admin_user_destroy_logs_target_user_id_and_has_step_up_and_throttle_middleware(): void
    {
        $route = app('router')->getRoutes()->getByName('admin.users.destroy');
        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        $this->assertContains('password.confirm:password.confirm,900', $middleware);
        $this->assertContains('throttle:auth.security-action', $middleware);

        $admin = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create(['role' => 'purchasing']);
        $targetId = $target->id;

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('admin.users.destroy', $target))
            ->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseMissing('users', ['id' => $targetId]);
        $audit = DB::table('auth_audit_logs')
            ->where('event', 'account_deactivated')
            ->where('email_attempted', $target->email)
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $meta = json_decode((string) $audit->metadata, true);
        $this->assertSame($targetId, $meta['target_user_id'] ?? null);
        $this->assertSame($admin->id, $meta['actor_user_id'] ?? null);
        $this->assertSame('admin_deleted', $meta['reason'] ?? null);
    }

    public function test_session_status_rejects_and_forgets_invalidated_pending_mfa_and_supplier_scope_changes_invalidate_mfa(): void
    {
        $service = app(TwoFactorService::class);
        $secret = $service->authenticator()->generateSecretKey(32);

        $supplier = User::factory()->create(['role' => 'supplier']);
        $supplier->supplierScopes()->firstOrCreate(['scope' => Supplier::SCOPE_IMPORT]);
        $supplier->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
        ])->saveQuietly();

        // Direct model invariant: role mutation invalidates hasSameAuthenticationConfigurationAs().
        $snapshot = clone $supplier;
        $supplier->role = 'admin';
        $this->assertFalse($supplier->hasSameAuthenticationConfigurationAs($snapshot));
        $supplier->role = 'supplier';

        // Start pending MFA challenge with `import` scope, then change scopes to `local`.
        $this->post('/login', ['email' => $supplier->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.challenge'));
        $this->assertNotNull(session(TwoFactorService::PENDING_LOGIN_KEY));

        $supplier->supplierScopes()->delete();
        $supplier->supplierScopes()->create(['scope' => Supplier::SCOPE_LOCAL]);

        // GET /session/status must NOT offer two_factor_url or mutate intended; it must forget stale pending login.
        $this->getJson(route('session.status', ['return' => '/dashboard']))
            ->assertUnauthorized()
            ->assertExactJson(['authenticated' => false, 'reason' => 'session_ended']);
        $this->assertNull(session(TwoFactorService::PENDING_LOGIN_KEY));

        // Repeat with direct challenge submission after scope change.
        $this->post('/login', ['email' => $supplier->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.challenge'));
        $supplier->supplierScopes()->create(['scope' => Supplier::SCOPE_IMPORT]);

        $code = $service->authenticator()->getCurrentOtp($secret);
        $this->post(route('two-factor.challenge.store'), ['code' => $code])
            ->assertRedirect(route('login'))
            ->assertSessionMissing(TwoFactorService::PENDING_LOGIN_KEY);
        $this->assertGuest();
    }

    public function test_admin_cannot_demote_or_delete_user_linked_to_department_head(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $headUser = User::factory()->create(['role' => 'purchasing']);

        $department = Department::create([
            'name' => 'Engineering Guard Dept',
            'is_active' => true,
        ]);
        $employee = Employee::create([
            'user_id' => $headUser->id,
            'name' => 'Department Head Person',
            'department_id' => $department->id,
            'department' => $department->name,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'Department Head Person',
            'is_active' => true,
        ]);
        $department->update(['head_employee_id' => $employee->id]);

        $confirmed = ['auth.password_confirmed_at' => time()];

        // 1. Demoting role to non-linkable supplier is blocked and leaves link + role intact.
        $this->actingAs($admin)
            ->withSession($confirmed)
            ->put(route('admin.users.update', $headUser), [
                'name' => $headUser->name,
                'role' => 'supplier',
                'is_active' => '1',
                'company_name' => 'PT Blocked Head',
                'address' => 'Jl. Test 1',
                'phone' => '08123456789',
                'npwp' => '01.234.567.8-901.000',
                'category' => 'Trading',
                'supplier_scopes' => ['local'],
                'payment_term_days' => 30,
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame('purchasing', $headUser->fresh()->role);
        $this->assertSame($headUser->id, $employee->fresh()->user_id);

        // 2. Deleting a user linked to a Department Head is also blocked.
        $this->actingAs($admin)
            ->withSession($confirmed)
            ->delete(route('admin.users.destroy', $headUser))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('users', ['id' => $headUser->id]);
        $this->assertSame($headUser->id, $employee->fresh()->user_id);
    }
}
