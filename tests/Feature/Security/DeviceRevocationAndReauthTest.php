<?php

namespace Tests\Feature\Security;

use App\Models\AuthReconnectGrant;
use App\Models\AuthRememberToken;
use App\Models\User;
use App\Services\Auth\KnownDeviceService;
use App\Services\Auth\SessionReconnectService;
use App\Support\Auth\SessionLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class DeviceRevocationAndReauthTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_login_populates_session_device_hash_and_known_device_revoke_kills_session_and_grant_without_remember_me(): void
    {
        config()->set('session.driver', 'database');
        Notification::fake();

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

        $this->assertNotNull($sessionId);
        $this->assertNotNull($grantCookie);
        $this->assertNotNull($knownDeviceCookie);
        $this->assertSame(0, AuthRememberToken::query()->where('user_id', $user->id)->count());

        $sessionRow = DB::table('sessions')->where('id', $sessionId)->first();
        $this->assertNotNull($sessionRow);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', (string) $sessionRow->device_hash);

        $grant = AuthReconnectGrant::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($grant);
        $this->assertSame($sessionRow->device_hash, $grant->device_hash);
        $this->assertNull($grant->revoked_at);

        $this->assertTrue(app(KnownDeviceService::class)->revoke($user, (string) $sessionRow->device_hash));

        $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);
        $grant->refresh();
        $this->assertNotNull($grant->revoked_at);
        $this->assertSame('known_device_revoked', $grant->revoked_reason);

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
            ->assertJson(['reason' => 'session_revoked']);
    }

    public function test_legacy_users_remember_token_cookie_without_per_device_record_is_rejected(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);
        $user->forceFill(['remember_token' => 'legacy-plain-remember-token'])->saveQuietly();

        $guard = Auth::guard('web');
        $recaller = $user->id.'|legacy-plain-remember-token|'.$guard->hashPasswordForCookie($user->getAuthPassword());

        $this->withCookie($guard->getRecallerName(), $recaller)
            ->get('/dashboard')
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_get_reauth_query_param_does_not_log_out_user(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);

        $this->actingAs($user)
            ->get(route('profile.edit', ['reauth' => 1]))
            ->assertOk();

        $this->assertAuthenticatedAs($user);
    }

    public function test_post_session_reauth_is_csrf_protected_revokes_grant_and_remember_token_and_sanitizes_intended(): void
    {
        config()->set('session.driver', 'database');
        Notification::fake();

        $route = app('router')->getRoutes()->getByName('session.reauth');
        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
        $this->assertContains('web', $route->gatherMiddleware());
        $this->assertSame([], $route->excludedMiddleware());

        $user = User::factory()->create(['role' => 'purchasing']);
        $login = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            'remember' => '1',
        ])->assertRedirect();

        $sessionCookieName = config('session.cookie');
        $sessionId = $login->getCookie($sessionCookieName)?->getValue();
        $grantCookie = $login->getCookie(SessionReconnectService::COOKIE_NAME)?->getValue();
        $knownDeviceCookieName = (string) config('auth_security.known_device.cookie_name', 'adasi_known_device');
        $knownDeviceCookie = $login->getCookie($knownDeviceCookieName)?->getValue();

        $this->assertSame(1, AuthRememberToken::query()->where('user_id', $user->id)->count());

        $this->withCookie($sessionCookieName, $sessionId)
            ->post(route('session.reauth'), ['intended' => '//evil.test/phish'])
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertNull(session('url.intended'));
        $this->assertSame(0, AuthRememberToken::query()->where('user_id', $user->id)->count());
        $this->assertDatabaseMissing('auth_reconnect_grants', [
            'user_id' => $user->id,
            'revoked_at' => null,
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
            ->assertUnauthorized()
            ->assertJson(['reason' => 'session_revoked']);

        // Safe local intended destination IS preserved.
        $login2 = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect();
        $sessionId2 = $login2->getCookie($sessionCookieName)?->getValue();

        $this->withCookie($sessionCookieName, $sessionId2)
            ->post(route('session.reauth'), ['intended' => route('profile.edit', absolute: false)])
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertSame(route('profile.edit', absolute: false), session('url.intended'));
    }

    public function test_logout_other_devices_rotates_current_session_id_csrf_token_and_rebinds_remember_and_grant(): void
    {
        config()->set('session.driver', 'database');
        Notification::fake();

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
        $knownDeviceCookie = (string) $login->getCookie($knownDeviceCookieName)?->getValue();
        $recallerCookie = (string) $login->getCookie($recallerName)?->getValue();
        $oldCsrf = (string) session()->token();
        $oldGrantId = (int) AuthReconnectGrant::query()->where('user_id', $user->id)->value('id');

        // Seed another device's session, remember token, and reconnect grant.
        DB::table('sessions')->insert([
            'id' => 'other-browser-session',
            'user_id' => $user->id,
            'ip_address' => '10.0.0.99',
            'user_agent' => 'OtherBrowser/1.0',
            'payload' => base64_encode(serialize(['_token' => 'other'])),
            'last_activity' => now()->timestamp,
        ]);
        AuthRememberToken::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', 'other-browser-remember'),
            'session_id' => 'other-browser-session',
            'last_used_at' => now(),
            'expires_at' => now()->addDays(10),
        ]);
        AuthReconnectGrant::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', 'other-browser-grant'),
            'session_id' => 'other-browser-session',
            'device_hash' => hash('sha256', 'other-device'),
            'auth_session_version' => (int) $user->auth_session_version,
            'sso_authenticated' => false,
            'issued_at' => now(),
            'expires_at' => now()->addHours(4),
        ]);

        $response = $this->withCookie($sessionCookieName, $oldSessionId)
            ->withCookie($knownDeviceCookieName, $knownDeviceCookie)
            ->withCookie($recallerName, $recallerCookie)
            ->post(route('profile.logout-other-devices'), ['password' => 'password'])
            ->assertRedirect();

        $newSessionId = (string) $response->getCookie($sessionCookieName)?->getValue();
        $newCsrf = (string) session()->token();

        $this->assertNotSame('', $newSessionId);
        $this->assertNotSame($oldSessionId, $newSessionId);
        $this->assertNotSame($oldCsrf, $newCsrf);
        $this->assertDatabaseMissing('sessions', ['id' => $oldSessionId]);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-browser-session']);
        $this->assertDatabaseHas('sessions', ['id' => $newSessionId]);

        $this->assertDatabaseMissing('auth_remember_tokens', ['session_id' => 'other-browser-session']);
        $this->assertDatabaseHas('auth_remember_tokens', [
            'user_id' => $user->id,
            'session_id' => $newSessionId,
        ]);

        $this->assertNotNull(AuthReconnectGrant::query()->whereKey($oldGrantId)->value('revoked_at'));
        $this->assertDatabaseHas('auth_reconnect_grants', [
            'user_id' => $user->id,
            'session_id' => $newSessionId,
            'auth_session_version' => (int) $user->fresh()->auth_session_version,
            'revoked_at' => null,
        ]);
        $this->assertDatabaseMissing('auth_reconnect_grants', [
            'user_id' => $user->id,
            'session_id' => 'other-browser-session',
            'revoked_at' => null,
        ]);
    }
}
