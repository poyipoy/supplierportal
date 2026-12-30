<?php

namespace Tests\Feature\Security;

use App\Models\AuthReconnectGrant;
use App\Models\AuthRememberToken;
use App\Models\User;
use App\Services\Auth\SessionReconnectService;
use App\Services\Auth\SessionRevocationService;
use App\Services\Auth\TwoFactorService;
use App\Support\Auth\SessionLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SessionReconnectHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_consumed_reconnect_grant_cookie_cannot_be_replayed(): void
    {
        config()->set('session.driver', 'database');
        config()->set('session.lifetime', 120);
        config()->set('auth_security.session.idle_timeout_minutes', 1);
        config()->set('auth_security.session.absolute_timeout_minutes', 480);
        Notification::fake();

        $this->freezeTime();
        $user = User::factory()->create(['role' => 'purchasing']);

        $login = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect();

        $sessionCookieName = config('session.cookie');
        $knownDeviceCookieName = (string) config('auth_security.known_device.cookie_name', 'adasi_known_device');
        $sessionId = $login->getCookie($sessionCookieName)?->getValue();
        $grantCookie = $login->getCookie(SessionReconnectService::COOKIE_NAME)?->getValue();
        $knownDeviceCookie = $login->getCookie($knownDeviceCookieName)?->getValue();

        $this->assertNotNull($grantCookie);
        $this->assertNotNull($knownDeviceCookie);

        $this->travel(5)->minutes();

        Auth::forgetGuards();
        $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->withCookie(SessionReconnectService::COOKIE_NAME, $grantCookie)
            ->withCookie($knownDeviceCookieName, $knownDeviceCookie)
            ->withHeader(SessionLifecycle::PASSIVE_CHECK_HEADER, 'passive')
            ->getJson(route('session.status', ['passive' => 1]))
            ->assertUnauthorized()
            ->assertJson(['reconnectable' => true, 'reason' => 'idle_timeout']);

        Auth::forgetGuards();
        $this->withCredentials()
            ->withCookie(SessionReconnectService::COOKIE_NAME, $grantCookie)
            ->withCookie($knownDeviceCookieName, $knownDeviceCookie)
            ->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest',
                SessionLifecycle::RECONNECT_HEADER => '1',
                'Sec-Fetch-Site' => 'same-origin',
            ])
            ->postJson(route('session.reconnect'))
            ->assertOk()
            ->assertJson(['ok' => true, 'user_id' => $user->id]);

        Auth::forgetGuards();
        $this->flushSession();
        $this->withCredentials()
            ->withCookie(SessionReconnectService::COOKIE_NAME, $grantCookie)
            ->withCookie($knownDeviceCookieName, $knownDeviceCookie)
            ->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest',
                SessionLifecycle::RECONNECT_HEADER => '1',
                'Sec-Fetch-Site' => 'same-origin',
            ])
            ->postJson(route('session.reconnect'))
            ->assertUnauthorized()
            ->assertJson([
                'ok' => false,
                'authenticated' => false,
                'reconnectable' => false,
                'reason' => 'session_revoked',
            ]);
    }

    public function test_revoked_session_still_rejects_reconnect_after_cache_flush(): void
    {
        config()->set('session.driver', 'database');
        config()->set('session.lifetime', 120);
        config()->set('auth_security.session.idle_timeout_minutes', 1);
        config()->set('auth_security.session.absolute_timeout_minutes', 480);
        Notification::fake();

        $this->freezeTime();
        $user = User::factory()->create(['role' => 'purchasing']);

        $login = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect();

        $knownDeviceCookieName = (string) config('auth_security.known_device.cookie_name', 'adasi_known_device');
        $grantCookie = $login->getCookie(SessionReconnectService::COOKIE_NAME)?->getValue();
        $knownDeviceCookie = $login->getCookie($knownDeviceCookieName)?->getValue();

        app(SessionRevocationService::class)->revokeOtherSessions($user);
        Cache::flush();

        Auth::forgetGuards();
        $this->flushSession();
        $this->withCredentials()
            ->withCookie(SessionReconnectService::COOKIE_NAME, $grantCookie)
            ->withCookie($knownDeviceCookieName, $knownDeviceCookie)
            ->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest',
                SessionLifecycle::RECONNECT_HEADER => '1',
                'Sec-Fetch-Site' => 'same-origin',
            ])
            ->postJson(route('session.reconnect'))
            ->assertUnauthorized()
            ->assertJson([
                'ok' => false,
                'reconnectable' => false,
                'reason' => 'session_revoked',
            ]);
    }

    public function test_non_sso_password_login_reconnect_never_forges_sso_session_proof(): void
    {
        config()->set('session.driver', 'database');
        config()->set('session.lifetime', 120);
        config()->set('auth_security.session.idle_timeout_minutes', 1);
        config()->set('auth_security.session.absolute_timeout_minutes', 480);
        config()->set('sso.enabled', true);
        config()->set('sso.client_id', '01a15707-14f7-7198-8f93-9f05479b1f49');
        Notification::fake();

        $this->freezeTime();
        $user = User::factory()->create(['role' => 'purchasing']);

        $login = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect();

        $sessionCookieName = config('session.cookie');
        $knownDeviceCookieName = (string) config('auth_security.known_device.cookie_name', 'adasi_known_device');
        $sessionId = $login->getCookie($sessionCookieName)?->getValue();
        $grantCookie = $login->getCookie(SessionReconnectService::COOKIE_NAME)?->getValue();
        $knownDeviceCookie = $login->getCookie($knownDeviceCookieName)?->getValue();

        $this->assertDatabaseHas('auth_reconnect_grants', [
            'user_id' => $user->id,
            'sso_authenticated' => false,
        ]);

        $this->travel(5)->minutes();

        Auth::forgetGuards();
        $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->withCookie(SessionReconnectService::COOKIE_NAME, $grantCookie)
            ->withCookie($knownDeviceCookieName, $knownDeviceCookie)
            ->withHeader(SessionLifecycle::PASSIVE_CHECK_HEADER, 'passive')
            ->getJson(route('session.status', ['passive' => 1]))
            ->assertUnauthorized()
            ->assertJson(['reconnectable' => true]);

        Auth::forgetGuards();
        $reconnect = $this->withCredentials()
            ->withCookie(SessionReconnectService::COOKIE_NAME, $grantCookie)
            ->withCookie($knownDeviceCookieName, $knownDeviceCookie)
            ->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest',
                SessionLifecycle::RECONNECT_HEADER => '1',
                'Sec-Fetch-Site' => 'same-origin',
            ])
            ->postJson(route('session.reconnect'))
            ->assertOk();

        $newSessionId = $reconnect->getCookie($sessionCookieName)?->getValue();
        $this->assertNotNull($newSessionId);
        $this->assertFalse(
            (bool) AuthReconnectGrant::query()
                ->where('user_id', $user->id)
                ->whereNull('revoked_at')
                ->value('sso_authenticated'),
        );

        Auth::forgetGuards();
        $this->withCredentials()
            ->withCookie($sessionCookieName, $newSessionId)
            ->withHeader(SessionLifecycle::PASSIVE_CHECK_HEADER, 'passive')
            ->getJson(route('notifications.unread-count'))
            ->assertUnauthorized();
    }

    public function test_concurrent_session_limit_is_enforced_on_reconnect(): void
    {
        config()->set('session.driver', 'database');
        config()->set('session.lifetime', 120);
        config()->set('auth_security.session.idle_timeout_minutes', 1);
        config()->set('auth_security.session.absolute_timeout_minutes', 480);
        config()->set('auth_security.session.max_concurrent_sessions', 1);
        Notification::fake();

        $this->freezeTime();
        $user = User::factory()->create(['role' => 'purchasing']);

        $login = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect();

        $sessionCookieName = config('session.cookie');
        $knownDeviceCookieName = (string) config('auth_security.known_device.cookie_name', 'adasi_known_device');
        $sessionId = $login->getCookie($sessionCookieName)?->getValue();
        $grantCookie = $login->getCookie(SessionReconnectService::COOKIE_NAME)?->getValue();
        $knownDeviceCookie = $login->getCookie($knownDeviceCookieName)?->getValue();

        $this->travel(5)->minutes();

        Auth::forgetGuards();
        $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->withCookie(SessionReconnectService::COOKIE_NAME, $grantCookie)
            ->withCookie($knownDeviceCookieName, $knownDeviceCookie)
            ->withHeader(SessionLifecycle::PASSIVE_CHECK_HEADER, 'passive')
            ->getJson(route('session.status', ['passive' => 1]))
            ->assertUnauthorized()
            ->assertJson(['reconnectable' => true]);

        DB::table('sessions')->insert([
            'id' => 'extra-concurrent-session',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'ConcurrentBrowser/1.0',
            'payload' => base64_encode(serialize(['_token' => 'test'])),
            'last_activity' => now()->timestamp,
        ]);

        Auth::forgetGuards();
        $this->flushSession();
        $this->withCredentials()
            ->withCookie(SessionReconnectService::COOKIE_NAME, $grantCookie)
            ->withCookie($knownDeviceCookieName, $knownDeviceCookie)
            ->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest',
                SessionLifecycle::RECONNECT_HEADER => '1',
                'Sec-Fetch-Site' => 'same-origin',
            ])
            ->postJson(route('session.reconnect'))
            ->assertOk();

        $this->assertDatabaseMissing('sessions', ['id' => 'extra-concurrent-session']);
        $this->assertSame(1, DB::table('sessions')->where('user_id', $user->id)->count());
    }

    public function test_reconnect_grant_cookie_uses_configured_path_and_same_site(): void
    {
        config()->set('session.path', '/v2/ADASI_PRD');
        config()->set('session.same_site', 'strict');
        Notification::fake();

        $user = User::factory()->create(['role' => 'purchasing']);

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect();

        $cookie = $response->getCookie(SessionReconnectService::COOKIE_NAME, decrypt: false);
        $this->assertNotNull($cookie);
        $this->assertSame('/v2/ADASI_PRD', $cookie->getPath());
        $this->assertSame('strict', strtolower((string) $cookie->getSameSite()));
    }

    public function test_remember_me_cookie_cannot_bypass_2fa_or_reset_cap_via_session_reconnect(): void
    {
        config()->set('session.driver', 'database');
        Notification::fake();

        $user = User::factory()->create(['role' => 'purchasing']);
        $secret = app(TwoFactorService::class)->authenticator()->generateSecretKey(32);
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
        ])->saveQuietly();

        $plainRemember = 'remember-reconnect-bypass-attempt-token';
        $deviceToken = bin2hex(random_bytes(32));
        AuthRememberToken::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plainRemember),
            'session_id' => 'old-remember-session',
            'device_hash' => hash('sha256', $deviceToken),
            'last_used_at' => now(),
            'expires_at' => now()->addDays(30),
        ]);

        $guard = Auth::guard('web');
        $recaller = $user->getAuthIdentifier().'|'.$plainRemember.'|'.$guard->hashPasswordForCookie($user->getAuthPassword());

        Auth::forgetGuards();
        $this->flushSession();

        $this->withCredentials()
            ->withCookie($guard->getRecallerName(), $recaller)
            ->withCookie((string) config('auth_security.known_device.cookie_name'), $deviceToken)
            ->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest',
                SessionLifecycle::RECONNECT_HEADER => '1',
                'Sec-Fetch-Site' => 'same-origin',
            ])
            ->postJson(route('session.reconnect'))
            ->assertUnauthorized()
            ->assertJson([
                'ok' => false,
                'authenticated' => false,
                'reconnectable' => false,
                'reason' => 'idle_timeout',
            ]);

        $this->assertGuest();
        $this->assertDatabaseMissing('auth_remember_tokens', [
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plainRemember),
        ]);
        $this->assertDatabaseMissing('auth_audit_logs', [
            'user_id' => $user->id,
            'event' => 'session_reconnected',
        ]);
    }

    public function test_reconnect_fails_closed_for_device_less_grant_and_cross_origin_referer(): void
    {
        config()->set('session.driver', 'database');
        Notification::fake();

        $user = User::factory()->create(['role' => 'purchasing']);

        // Cross-origin Referer (when Origin header is absent) is rejected with 403.
        $this->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            SessionLifecycle::RECONNECT_HEADER => '1',
            'Referer' => 'https://evil.example.test/steal',
        ])->postJson(route('session.reconnect'))->assertForbidden();
        $this->withoutHeader('Referer');

        // Legacy or forged grant record without device_hash fails closed.
        $plainGrantToken = bin2hex(random_bytes(32));
        AuthReconnectGrant::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plainGrantToken),
            'session_id' => 'device-less-session',
            'device_hash' => null,
            'auth_session_version' => (int) $user->auth_session_version,
            'sso_authenticated' => false,
            'issued_at' => now(),
            'expires_at' => now()->addHours(4),
        ]);

        $encryptedCookie = Crypt::encryptString(json_encode([
            'tok' => $plainGrantToken,
            'uid' => (int) $user->id,
            'ver' => (int) $user->auth_session_version,
            'sid' => 'device-less-session',
            'dev' => '',
            'abs' => now()->timestamp,
            'iat' => now()->timestamp,
        ], JSON_THROW_ON_ERROR));

        Auth::forgetGuards();
        $this->flushSession();

        $this->withCredentials()
            ->withCookie(SessionReconnectService::COOKIE_NAME, $encryptedCookie)
            ->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest',
                SessionLifecycle::RECONNECT_HEADER => '1',
                'Sec-Fetch-Site' => 'same-origin',
            ])
            ->postJson(route('session.reconnect'))
            ->assertUnauthorized()
            ->assertJson(['reason' => 'session_revoked']);

        $this->assertGuest();
    }

    public function test_reconnect_destroys_old_session_row_rebinds_remember_token_and_logout_revokes_recaller_cookie(): void
    {
        config()->set('session.driver', 'database');
        config()->set('session.lifetime', 120);
        config()->set('auth_security.session.idle_timeout_minutes', 30);
        config()->set('auth_security.session.absolute_timeout_minutes', 480);
        Notification::fake();

        $this->freezeTime();
        $user = User::factory()->create(['role' => 'purchasing']);

        $login = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            'remember' => '1',
        ])->assertRedirect();

        $sessionCookieName = config('session.cookie');
        $knownDeviceCookieName = (string) config('auth_security.known_device.cookie_name', 'adasi_known_device');
        $recallerName = Auth::guard('web')->getRecallerName();

        $oldSessionId = (string) $login->getCookie($sessionCookieName)?->getValue();
        $grantCookie = (string) $login->getCookie(SessionReconnectService::COOKIE_NAME)?->getValue();
        $knownDeviceCookie = (string) $login->getCookie($knownDeviceCookieName)?->getValue();
        $recallerCookie = (string) $login->getCookie($recallerName)?->getValue();

        $this->assertDatabaseHas('sessions', ['id' => $oldSessionId]);
        $this->assertDatabaseHas('auth_remember_tokens', [
            'user_id' => $user->id,
            'session_id' => $oldSessionId,
        ]);

        // Reconnect while live session exists -> old session row is destroyed & remember token is rebound.
        Auth::forgetGuards();
        $reconnect = $this->withCredentials()
            ->withCookie($sessionCookieName, $oldSessionId)
            ->withCookie(SessionReconnectService::COOKIE_NAME, $grantCookie)
            ->withCookie($knownDeviceCookieName, $knownDeviceCookie)
            ->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest',
                SessionLifecycle::RECONNECT_HEADER => '1',
                'Sec-Fetch-Site' => 'same-origin',
            ])
            ->postJson(route('session.reconnect'))
            ->assertOk();

        $newSessionId = (string) $reconnect->getCookie($sessionCookieName)?->getValue();
        $this->assertNotSame('', $newSessionId);
        $this->assertNotSame($oldSessionId, $newSessionId);
        $this->assertDatabaseMissing('sessions', ['id' => $oldSessionId]);
        $this->assertDatabaseHas('sessions', ['id' => $newSessionId]);
        $this->assertDatabaseHas('auth_remember_tokens', [
            'user_id' => $user->id,
            'session_id' => $newSessionId,
        ]);

        // Even if the remember token's session_id had drifted, logout revokes it via the incoming recaller cookie hash.
        AuthRememberToken::query()
            ->where('user_id', $user->id)
            ->update(['session_id' => 'drifted-session-id']);

        Auth::forgetGuards();
        $this->withCredentials()
            ->withCookie($sessionCookieName, $newSessionId)
            ->withCookie($recallerName, $recallerCookie)
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertDatabaseMissing('auth_remember_tokens', ['user_id' => $user->id]);
    }

    public function test_ensure_sso_session_enforces_absolute_ttl_and_restricts_profile_security_exemption_to_forced_password_change(): void
    {
        config()->set('sso.enabled', true);
        config()->set('sso.client_id', '01a15707-14f7-7198-8f93-9f05479b1f49');
        config()->set('auth_security.session.absolute_timeout_minutes', 60);

        $this->freezeTime();
        $user = User::factory()->create(['role' => 'purchasing', 'must_change_password' => false]);

        // 1. Unverified SSO session cannot bypass EnsureSsoSession on profile.security when must_change_password is false.
        $response = $this->actingAs($user)
            ->get(route('profile.security'))
            ->assertRedirect();
        $this->assertSame('/oauth/authorize', parse_url((string) $response->headers->get('Location'), PHP_URL_PATH));

        $this->actingAs($user)
            ->getJson(route('profile.security'))
            ->assertUnauthorized();

        // 2. Stale sso.verified_at older than absolute_timeout_minutes is rejected and forgotten.
        $staleVerifiedAt = now()->subMinutes(61)->timestamp;
        $staleResponse = $this->actingAs($user)
            ->withSession([
                'auth_session_version' => (int) $user->auth_session_version,
                SessionLifecycle::ABSOLUTE_STARTED_KEY => now()->timestamp,
                SessionLifecycle::LAST_ACTIVITY_KEY => now()->timestamp,
                'sso.verified_at' => $staleVerifiedAt,
                'sso.client_id' => '01a15707-14f7-7198-8f93-9f05479b1f49',
            ])
            ->get(route('profile.edit'))
            ->assertRedirect();
        $this->assertSame('/oauth/authorize', parse_url((string) $staleResponse->headers->get('Location'), PHP_URL_PATH));
        $this->assertNull(session('sso.verified_at'));

        // 3. Forced password change still reaches profile.security without SSO verification.
        $forcedUser = User::factory()->create(['role' => 'purchasing', 'must_change_password' => true]);
        $this->actingAs($forcedUser)
            ->get(route('profile.security'))
            ->assertOk();
    }
}
