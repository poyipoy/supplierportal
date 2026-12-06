<?php

namespace Tests\Feature\Security;

use App\Enums\TurnstileStatus;
use App\Models\AuthReconnectGrant;
use App\Models\AuthRememberToken;
use App\Models\Passport\Client as PortalPassportClient;
use App\Models\User;
use App\Services\Auth\LoginRateLimiter;
use App\Services\Auth\Sso\SsoTransactionStore;
use App\Services\Auth\TurnstileVerifier;
use App\Services\Auth\TwoFactorService;
use App\Support\Auth\PasswordHashVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;

class LoginThrottleHashingRedirectHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_turnstile_provider_error_fails_closed_on_login_and_records_audit(): void
    {
        config()->set('auth_security.login.global.attempts', 1);
        config()->set('auth_security.turnstile.site_key', 'site-key');
        config()->set('auth_security.turnstile.secret_key', 'secret-key');

        $user = User::factory()->create(['role' => 'purchasing']);

        // Trigger global brake so next login requires Turnstile.
        $this->post('/login', ['email' => 'wrong@example.test', 'password' => 'wrong-password'])
            ->assertSessionHasErrors('email');

        $mock = Mockery::mock(TurnstileVerifier::class);
        $mock->shouldReceive('configured')->andReturn(true);
        $mock->shouldReceive('verify')->once()->andReturn(TurnstileStatus::ProviderError);
        $this->app->instance(TurnstileVerifier::class, $mock);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            'cf-turnstile-response' => 'any-token',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseHas('auth_audit_logs', [
            'event' => 'captcha_provider_error',
            'email_attempted' => strtolower($user->email),
        ]);
    }

    public function test_turnstile_provider_error_fails_closed_on_supplier_credential_access(): void
    {
        config()->set('auth_security.login.global.attempts', 1);
        config()->set('auth_security.turnstile.site_key', 'site-key');
        config()->set('auth_security.turnstile.secret_key', 'secret-key');

        $supplier = User::factory()->create([
            'role' => 'supplier',
            'email' => 'reg-turnstile@example.test',
        ]);

        // Trigger global brake so credential access requires Turnstile.
        $this->post('/login', ['email' => 'wrong@example.test', 'password' => 'wrong-password']);

        $mock = Mockery::mock(TurnstileVerifier::class);
        $mock->shouldReceive('configured')->andReturn(true);
        $mock->shouldReceive('verify')->once()->andReturn(TurnstileStatus::ProviderError);
        $this->app->instance(TurnstileVerifier::class, $mock);

        $response = $this->post(route('supplier.registration.access.credentials'), [
            'email' => $supplier->email,
            'password' => 'password',
            'cf-turnstile-response' => 'any-token',
        ]);

        $response->assertRedirect();
        $this->assertNull(session('registration_access_id'));
        $this->assertDatabaseHas('auth_audit_logs', [
            'event' => 'captcha_provider_error',
            'email_attempted' => strtolower($supplier->email),
        ]);
    }

    public function test_hashing_config_forces_argon_verify_true(): void
    {
        $this->assertTrue((bool) config('hashing.argon.verify'));
        $this->assertTrue((bool) config('hashing.bcrypt.verify'));
        $this->assertSame('argon2id', config('hashing.driver'));

        $this->expectException(\RuntimeException::class);
        Hash::check('password', '$1$salt$invalidmd5crypt');
    }

    public function test_open_redirect_payloads_are_neutralized_across_intended_locale_and_sso(): void
    {
        $payloads = [
            '//evil.test',
            '/\evil.test',
            '/%2f%2fevil.test',
            '/%5cevil.test',
            'https://evil.test/phish',
            "https://evil.test\n",
        ];

        $request = Request::create('http://localhost/login', 'GET');
        $ssoStore = app(SsoTransactionStore::class);

        foreach ($payloads as $payload) {
            $this->assertSame(
                route('dashboard', absolute: false),
                TwoFactorService::safeIntendedUrl($request, $payload),
                "TwoFactorService::safeIntendedUrl failed to block [$payload]",
            );
            $this->assertSame(
                '/dashboard',
                $ssoStore->safeIntendedUrl($request, $payload),
                "SsoTransactionStore::safeIntendedUrl failed to block [$payload]",
            );

            $user = User::factory()->create(['role' => 'purchasing']);
            $response = $this->actingAs($user)
                ->post(route('locale.switch'), ['locale' => 'id', 'return_to' => $payload]);
            $location = (string) $response->headers->get('Location');
            $this->assertStringNotContainsString('evil.test', $location, "LocaleController leaked [$payload]");
        }
    }

    public function test_reset_legacy_dummy_passwords_command_refuses_production_even_with_force(): void
    {
        $user = User::factory()->create();
        $originalBcrypt = Hash::driver('bcrypt')->make('OriginalSecret!2026');
        DB::table('users')->where('id', $user->id)->update(['password' => $originalBcrypt]);

        try {
            $this->app->detectEnvironment(fn () => 'production');
            $this->artisan('auth:reset-legacy-dummy-passwords', ['--force' => true, '--all' => true])
                ->assertExitCode(1);
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }

        $this->assertSame($originalBcrypt, $user->fresh()->password);
    }

    public function test_passport_client_only_appends_dynamic_localhost_uris_in_local_or_testing(): void
    {
        config()->set('sso.client_id', '01a15707-14f7-7198-8f93-9f05479b1f49');
        $client = new PortalPassportClient;
        $client->forceFill([
            'id' => '01a15707-14f7-7198-8f93-9f05479b1f49',
            'name' => 'ADASI Portal',
            'redirect_uris' => ['https://portal.adasi.co.id/sso/callback'],
        ]);

        $testingUris = $client->redirect_uris;
        $this->assertContains('https://portal.adasi.co.id/sso/callback', $testingUris);
        $this->assertContains('http://localhost:8000/sso/callback', $testingUris);

        try {
            $this->app->detectEnvironment(fn () => 'staging');
            $stagingUris = $client->redirect_uris;
            $this->assertSame(['https://portal.adasi.co.id/sso/callback'], $stagingUris);
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }

    public function test_trust_hosts_closure_returns_anchored_regexes_from_app_url_and_trusted_hosts(): void
    {
        config()->set('app.url', 'https://portal.adasi.co.id');
        config()->set('app.trusted_hosts', 'erp.adasi.co.id, portal.adasi.co.id');

        $hosts = app(TrustHosts::class)->hosts();

        $this->assertSame([
            '^portal\.adasi\.co\.id$',
            '^erp\.adasi\.co\.id$',
        ], $hosts);
    }

    public function test_user_create_ignores_privileged_mass_assignment_attributes(): void
    {
        $user = User::create([
            'name' => 'Mass Assignment Test',
            'email' => 'mass-test@example.test',
            'password' => 'StrongPass123!',
            'role' => 'admin',
            'is_active' => false,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'must_change_password' => true,
        ])->fresh();

        $this->assertNotSame('admin', $user->role);
        $this->assertTrue((bool) $user->is_active);
        $this->assertSame(User::ACCOUNT_STATUS_PENDING, $user->account_status);
        $this->assertFalse((bool) $user->must_change_password);
    }

    public function test_diacritic_email_variants_share_rate_limit_bucket_and_cannot_authenticate_canonical_account(): void
    {
        config()->set('auth_security.login.combination.attempts', 5);
        config()->set('auth_security.login.email.attempts', 5);

        $user = User::factory()->create([
            'email' => 'admin.diacritic@example.test',
            'role' => 'purchasing',
        ]);

        // Even with the right password, an accented collation-equivalent email must NOT authenticate the canonical account.
        $this->post('/login', [
            'email' => 'àdmin.diacritic@example.test',
            'password' => 'password',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Mixing canonical and diacritic variants shares the exact same rate-limit bucket (5 attempts total -> 6th gets 429).
        $variants = [
            'admin.diacritic@example.test',
            'ádmin.diacritic@example.test',
            'âdmin.diacritic@example.test',
            'ädmin.diacritic@example.test',
        ];
        foreach ($variants as $variant) {
            $this->post('/login', [
                'email' => $variant,
                'password' => 'wrong-password',
            ])->assertSessionHasErrors('email');
        }

        // 6th attempt (after 1 + 4 = 5 failures across variants) hits 429 lockout immediately.
        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertStatus(429);
        $this->assertGuest();
    }

    public function test_login_reserves_attempt_budget_before_hashing_without_double_counting_failures(): void
    {
        config()->set('auth_security.login.combination.attempts', 2);
        config()->set('auth_security.login.email.attempts', 2);

        $limiter = app(LoginRateLimiter::class);
        $request = Request::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => '198.51.100.77']);

        // Pre-hash reservation atomically consumes combination & email slots and blocks at ceiling.
        $limiter->reserveCredentialAttempt($request, 'burst@example.test');
        $this->assertSame(
            ['combination' => 1, 'email' => 1, 'ip' => 0, 'subnet' => 0],
            $limiter->attempts($request, 'burst@example.test'),
        );

        $limiter->reserveCredentialAttempt($request, 'burst@example.test');
        $this->assertSame(
            ['combination' => 2, 'email' => 2, 'ip' => 0, 'subnet' => 0],
            $limiter->attempts($request, 'burst@example.test'),
        );

        try {
            $limiter->reserveCredentialAttempt($request, 'burst@example.test');
            $this->fail('Expected 429 HttpResponseException on 3rd reserved attempt.');
        } catch (HttpResponseException $exception) {
            $this->assertSame(429, $exception->getResponse()->getStatusCode());
        }

        // End-to-end failed login increments every bucket exactly once (no double count between reservation and failure telemetry).
        $httpIp = '198.51.100.88';
        $this->withServerVariables(['REMOTE_ADDR' => $httpIp])
            ->post('/login', [
                'email' => 'single-count@example.test',
                'password' => 'wrong-password',
            ])
            ->assertSessionHasErrors('email');

        $probe = Request::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => $httpIp]);
        $this->assertSame(
            ['combination' => 1, 'email' => 1, 'ip' => 1, 'subnet' => 1],
            $limiter->attempts($probe, 'single-count@example.test'),
        );
    }

    public function test_legacy_bcrypt_passwords_and_history_work_across_confirm_password_update_and_logout_other_devices(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['role' => 'purchasing']);
        $legacyCurrent = 'LegacyBcrypt!2025';
        $legacyHistorical = 'OldHistoryBcrypt!2024';
        $legacyCurrentHash = Hash::driver('bcrypt')->make($legacyCurrent);
        $legacyHistoricalHash = Hash::driver('bcrypt')->make($legacyHistorical);

        DB::table('users')->where('id', $user->id)->update(['password' => $legacyCurrentHash]);
        DB::table('auth_password_histories')->insert([
            'user_id' => $user->id,
            'password_hash' => $legacyHistoricalHash,
            'created_at' => now()->subDays(10),
        ]);
        $user->refresh();

        // 1. ConfirmablePasswordController verifies legacy bcrypt via DeviceAwareUserProvider and records Date::now()->unix().
        $this->travel(5)->minutes();
        $this->actingAs($user)
            ->post(route('password.confirm.store'), ['password' => $legacyCurrent])
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        $this->assertSame(Date::now()->unix(), session('auth.password_confirmed_at'));

        // 2. LogoutOtherDevicesController verifies legacy bcrypt without HTTP 500 and migrates hash to Argon2id.
        $this->actingAs($user)
            ->post(route('profile.logout-other-devices'), ['password' => $legacyCurrent])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'other-devices-logged-out');
        $this->assertStringStartsWith('$argon2id$', (string) $user->fresh()->password);

        // 3. PasswordController + PasswordHistoryService reject reuse of legacy bcrypt history without HTTP 500,
        //    and succeed with a new password while migrating a legacy current hash to Argon2id.
        $historyUser = User::factory()->create(['role' => 'purchasing']);
        DB::table('users')->where('id', $historyUser->id)->update(['password' => $legacyCurrentHash]);
        DB::table('auth_password_histories')->insert([
            'user_id' => $historyUser->id,
            'password_hash' => $legacyHistoricalHash,
            'created_at' => now()->subDays(10),
        ]);
        $historyUser->refresh();
        $this->flushSession();

        $this->actingAs($historyUser)
            ->put(route('password.update'), [
                'current_password' => $legacyCurrent,
                'password' => $legacyHistorical,
                'password_confirmation' => $legacyHistorical,
            ])
            ->assertSessionHasErrors('password', null, 'updatePassword');

        $newPassword = 'FreshArgon2id!2026';
        $this->actingAs($historyUser)
            ->put(route('password.update'), [
                'current_password' => $legacyCurrent,
                'password' => $newPassword,
                'password_confirmation' => $newPassword,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'password-updated');

        $freshHash = (string) $historyUser->fresh()->password;
        $this->assertStringStartsWith('$argon2id$', $freshHash);
        $this->assertTrue(PasswordHashVerifier::check($newPassword, $freshHash));

        // Weak non-bcrypt/non-argon hashes still fail closed.
        $this->expectException(\RuntimeException::class);
        PasswordHashVerifier::check('password', '$1$salt$invalidmd5crypt');
    }

    public function test_locale_switch_blocks_subfolder_encoded_open_redirects(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);
        $subBase = '/v2/ADASI_PRD';
        $serverVars = [
            'SCRIPT_NAME' => $subBase.'/index.php',
            'SCRIPT_FILENAME' => public_path('index.php'),
            'PHP_SELF' => $subBase.'/index.php',
            'HTTP_HOST' => 'localhost',
        ];
        $localeUrl = 'http://localhost'.$subBase.'/locale';

        $payloads = [
            $subBase.'/%2f%2fevil.test',
            $subBase.'/%252f%252fevil.test',
            $subBase.'/%5cevil.test',
            $subBase.'//evil.test',
        ];

        foreach ($payloads as $payload) {
            $response = $this->actingAs($user)
                ->call('POST', $localeUrl, [
                    'locale' => 'id',
                    'return_to' => $payload,
                ], [], [], $serverVars);
            $response->assertRedirect();
            $location = (string) $response->headers->get('Location');
            $this->assertStringNotContainsString('evil.test', $location, "Subfolder LocaleController leaked [$payload]");
            $this->assertStringNotContainsString('%2f', strtolower($location), "Subfolder LocaleController kept encoded slash [$payload]");
        }

        // Legitimate subfolder return path still redirects inside the portal.
        $ok = $this->actingAs($user)
            ->call('POST', $localeUrl, [
                'locale' => 'en',
                'return_to' => $subBase.'/profile',
            ], [], [], $serverVars);
        $ok->assertRedirect();
        $this->assertStringEndsWith('/profile', (string) $ok->headers->get('Location'));
    }

    public function test_supplier_credential_access_reserves_rate_limit_budget_before_hashing_and_avoids_double_counting(): void
    {
        config()->set('auth_security.login.combination.attempts', 2);
        config()->set('auth_security.login.email.attempts', 2);

        $limiter = app(LoginRateLimiter::class);
        $ip = '198.51.100.91';
        $email = 'supplier-reserve@example.test';

        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post(route('supplier.registration.access.credentials'), [
                'email' => $email,
                'password' => 'wrong-password',
            ])
            ->assertRedirect();

        $probe = Request::create('/supplier/registration/access/credentials', 'POST', [], [], [], ['REMOTE_ADDR' => $ip]);
        $this->assertSame(
            ['combination' => 1, 'email' => 1, 'ip' => 1, 'subnet' => 1],
            $limiter->attempts($probe, $email),
        );

        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post(route('supplier.registration.access.credentials'), [
                'email' => $email,
                'password' => 'wrong-password',
            ])
            ->assertRedirect();

        // 3rd attempt hits the 2-attempt ceiling immediately with 429.
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post(route('supplier.registration.access.credentials'), [
                'email' => $email,
                'password' => 'wrong-password',
            ])
            ->assertStatus(429);
    }

    public function test_reset_legacy_dummy_passwords_command_revokes_active_sessions_and_logs_audit(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);
        $oldVersion = (int) $user->auth_session_version;
        DB::table('users')
            ->where('id', $user->id)
            ->update(['password' => Hash::driver('bcrypt')->make('OldDummy!2025')]);

        DB::table('sessions')->insert([
            'id' => 'legacy-reset-session',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'LegacyUA/1.0',
            'payload' => base64_encode(serialize(['_token' => 't'])),
            'last_activity' => time(),
        ]);
        AuthRememberToken::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', 'legacy-reset-remember'),
            'session_id' => 'legacy-reset-session',
            'expires_at' => now()->addDays(10),
        ]);
        AuthReconnectGrant::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', 'legacy-reset-grant'),
            'session_id' => 'legacy-reset-session',
            'auth_session_version' => $oldVersion,
            'sso_authenticated' => false,
            'issued_at' => now(),
            'expires_at' => now()->addHours(4),
        ]);

        $this->artisan('auth:reset-legacy-dummy-passwords')
            ->assertExitCode(0);

        $user->refresh();
        $this->assertGreaterThan($oldVersion, (int) $user->auth_session_version);
        $this->assertDatabaseMissing('sessions', ['id' => 'legacy-reset-session']);
        $this->assertDatabaseMissing('auth_remember_tokens', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('auth_reconnect_grants', ['user_id' => $user->id, 'revoked_at' => null]);
        $this->assertDatabaseHas('auth_audit_logs', [
            'user_id' => $user->id,
            'event' => 'password_changed',
        ]);
    }

    public function test_trust_hosts_normalizes_scheme_port_case_and_ignores_invalid_entries(): void
    {
        config()->set('app.url', 'https://Portal.Adasi.Co.Id:443/v2');
        config()->set('app.trusted_hosts', 'HTTPS://ERP.ADASI.CO.ID:8443/path, invalid host!, portal.adasi.co.id.');

        $hosts = app(TrustHosts::class)->hosts();

        $this->assertSame([
            '^portal\.adasi\.co\.id$',
            '^erp\.adasi\.co\.id$',
        ], $hosts);
    }
}
