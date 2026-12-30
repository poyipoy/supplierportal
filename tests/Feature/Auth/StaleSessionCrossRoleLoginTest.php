<?php

namespace Tests\Feature\Auth;

use App\Models\AuthReconnectGrant;
use App\Models\ExchangeRate;
use App\Models\Menu;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\UserMenuOverride;
use App\Services\Auth\CompleteLoginService;
use App\Services\Auth\SessionReconnectService;
use App\Services\Auth\Sso\SsoTransactionStore;
use App\Services\Auth\TwoFactorService;
use App\Services\MenuAccess\MenuAccessService;
use App\Support\Auth\SessionLifecycle;
use App\Support\PortalContext;
use App\Support\PortalContextCodec;
use App\Support\WorkspaceShell;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\ClientRepository;
use phpseclib4\Crypt\RSA;
use Tests\TestCase;

class StaleSessionCrossRoleLoginTest extends TestCase
{
    use RefreshDatabase;

    private static ?array $ssoKeys = null;

    public function test_t1_idle_timeout_get_then_different_role_login_redirects_silently_without_403(): void
    {
        config()->set('auth_security.session.idle_timeout_minutes', 30);

        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $supplierImport = User::factory()->create(['role' => 'supplier']);

        // Purchasing user's session hits idle timeout on a purchasing-only GET page.
        $this->actingAs($purchasing)
            ->withSession([
                'auth_session_version' => (int) $purchasing->auth_session_version,
                SessionLifecycle::ABSOLUTE_STARTED_KEY => now()->subMinutes(40)->timestamp,
                SessionLifecycle::LAST_ACTIVITY_KEY => now()->subMinutes(31)->timestamp,
            ])
            ->get(route('purchasing.requisitions.index'))
            ->assertRedirect(route('login'));

        $this->assertGuest();

        // Supplier logs in on that same guest session -> must NOT redirect to /purchasing/requisitions (403).
        $login = $this->post('/login', [
            'email' => $supplierImport->email,
            'password' => 'password',
        ]);

        $login->assertRedirect(route('dashboard', absolute: false));
        $login->assertSessionMissing('error')->assertSessionMissing('warning');

        $dashboard = $this->get(route('dashboard', absolute: false));
        $dashboard->assertRedirect(route('supplier.dashboard', absolute: false));
        $this->get(route('supplier.dashboard', absolute: false))->assertOk();
    }

    public function test_t1b_idle_timeout_cross_supplier_scope_redirects_to_new_scope_without_403(): void
    {
        config()->set('auth_security.session.idle_timeout_minutes', 30);

        $importSupplier = User::factory()->create(['role' => 'supplier']);
        $localSupplier = User::factory()->create(['role' => 'supplier']);
        $localSupplier->supplierScopes()->delete();
        $localSupplier->supplierScopes()->create(['scope' => PortalContext::SCOPE_LOCAL]);

        $this->actingAs($importSupplier)
            ->withSession([
                'auth_session_version' => (int) $importSupplier->auth_session_version,
                SessionLifecycle::ABSOLUTE_STARTED_KEY => now()->subMinutes(40)->timestamp,
                SessionLifecycle::LAST_ACTIVITY_KEY => now()->subMinutes(31)->timestamp,
            ])
            ->get(route('supplier.purchase-orders.index'))
            ->assertRedirect(route('login'));

        $login = $this->post('/login', [
            'email' => $localSupplier->email,
            'password' => 'password',
        ]);

        $login->assertRedirect(route('dashboard', absolute: false));
        $this->get(route('dashboard', absolute: false))
            ->assertRedirect(route('local-supplier.dashboard', absolute: false));
        $this->get(route('local-supplier.dashboard', absolute: false))->assertOk();
    }

    public function test_t1c_idle_timeout_admin_to_finance_redirects_without_403(): void
    {
        config()->set('auth_security.session.idle_timeout_minutes', 30);

        $admin = User::factory()->create(['role' => 'admin']);
        $finance = User::factory()->create(['role' => 'finance']);

        $this->actingAs($admin)
            ->withSession([
                'auth_session_version' => (int) $admin->auth_session_version,
                SessionLifecycle::ABSOLUTE_STARTED_KEY => now()->subMinutes(40)->timestamp,
                SessionLifecycle::LAST_ACTIVITY_KEY => now()->subMinutes(31)->timestamp,
            ])
            ->get(route('admin.users.index'))
            ->assertRedirect(route('login'));

        $this->post('/login', [
            'email' => $finance->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->get(route('dashboard', absolute: false))
            ->assertRedirect(route('finance.dashboard', absolute: false));
        $this->get(route('finance.dashboard', absolute: false))->assertOk();
    }

    public function test_t2_idle_timeout_same_role_different_user_on_owned_detail_page_discards_intended_url(): void
    {
        config()->set('auth_security.session.idle_timeout_minutes', 30);

        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $supplierA = User::factory()->create(['role' => 'supplier']);
        $supplierB = User::factory()->create(['role' => 'supplier']);

        $rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 15000,
            'valid_from' => now()->toDateString(),
            'created_by' => $purchasing->id,
        ]);

        $po = PurchaseOrder::create([
            'supplier_id' => $supplierA->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/05/2026/901',
            'status' => 'active',
            'created_by' => $purchasing->id,
        ]);

        $poShowUrl = route('supplier.purchase-orders.show', ['id' => $po->hash], absolute: false);

        $this->actingAs($supplierA)
            ->withSession([
                'auth_session_version' => (int) $supplierA->auth_session_version,
                SessionLifecycle::ABSOLUTE_STARTED_KEY => now()->subMinutes(40)->timestamp,
                SessionLifecycle::LAST_ACTIVITY_KEY => now()->subMinutes(31)->timestamp,
            ])
            ->get($poShowUrl)
            ->assertRedirect(route('login'));

        $login = $this->post('/login', [
            'email' => $supplierB->email,
            'password' => 'password',
        ]);

        $login->assertRedirect(route('dashboard', absolute: false));
        $this->get(route('dashboard', absolute: false))
            ->assertRedirect(route('supplier.dashboard', absolute: false));
        $this->get(route('supplier.dashboard', absolute: false))->assertOk();
    }

    public function test_t3_idle_timeout_same_user_relogin_preserves_authorized_intended_page(): void
    {
        config()->set('auth_security.session.idle_timeout_minutes', 30);

        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $target = route('purchasing.requisitions.index', absolute: false);

        $this->actingAs($purchasing)
            ->withSession([
                'auth_session_version' => (int) $purchasing->auth_session_version,
                SessionLifecycle::ABSOLUTE_STARTED_KEY => now()->subMinutes(40)->timestamp,
                SessionLifecycle::LAST_ACTIVITY_KEY => now()->subMinutes(31)->timestamp,
            ])
            ->get($target)
            ->assertRedirect(route('login'));

        $this->post('/login', [
            'email' => $purchasing->email,
            'password' => 'password',
        ])->assertRedirect(url($target));

        $this->get($target)->assertOk();
    }

    public function test_t4_guest_expired_url_intended_without_owner_id_blocks_unauthorized_role_and_falls_back(): void
    {
        $supplier = User::factory()->create(['role' => 'supplier']);

        // Simulates a browser whose DB session already expired before reload: guest auth middleware captures url.intended without an owner ID.
        $this->get(route('purchasing.requisitions.index'))->assertRedirect(route('login'));

        $this->post('/login', [
            'email' => $supplier->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->get(route('dashboard', absolute: false))
            ->assertRedirect(route('supplier.dashboard', absolute: false));
    }

    public function test_t5_same_role_user_with_revoked_menu_access_falls_back_instead_of_hitting_403(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $userB = User::factory()->create(['role' => 'purchasing']);
        $reqMenu = Menu::query()->where('slug', 'purchasing.requisitions')->firstOrFail();

        app(MenuAccessService::class)->updateUserOverrides($userB, [
            $reqMenu->id => UserMenuOverride::EFFECT_DENY,
        ], $admin);

        $login = $this->withSession([
            'url.intended' => route('purchasing.requisitions.index', absolute: false),
        ])->post('/login', [
            'email' => $userB->email,
            'password' => 'password',
        ]);

        $login->assertRedirect(route('dashboard', absolute: false));
        $this->get(route('dashboard', absolute: false))
            ->assertRedirect(route('purchasing.dashboard', absolute: false));
        $this->get(route('purchasing.dashboard', absolute: false))->assertOk();
    }

    public function test_t6_auth_splash_json_login_returns_authorized_role_landing_instead_of_stale_role_a_url(): void
    {
        config(['ui.auth_splash.enabled' => true]);
        $supplier = User::factory()->create(['role' => 'supplier']);

        $response = $this->withSession([
            'url.intended' => route('purchasing.requisitions.index', absolute: false),
        ])->withHeaders([
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
            'X-Auth-Splash-Client' => '1',
        ])->post('/login', [
            'email' => $supplier->email,
            'password' => 'password',
        ]);

        $response->assertOk()
            ->assertJson([
                'ok' => true,
                'two_factor' => false,
                'redirect_url' => route('supplier.dashboard', absolute: false),
            ]);
    }

    public function test_t7_two_factor_challenge_completion_does_not_redirect_to_unauthorized_intended_url(): void
    {
        $secret = app(TwoFactorService::class)->authenticator()->generateSecretKey(32);
        $supplier = User::factory()->create(['role' => 'supplier']);
        $supplier->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
        ])->saveQuietly();

        $purchasing = User::factory()->create(['role' => 'purchasing']);

        // Variant A: with owner mismatch in session.
        $this->withSession([
            'url.intended' => route('purchasing.requisitions.index', absolute: false),
            'url.intended_user_id' => $purchasing->id,
        ])->post('/login', [
            'email' => $supplier->email,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.challenge'));

        $code = app(TwoFactorService::class)->authenticator()->getCurrentOtp($secret);
        $this->post('/two-factor-challenge', ['code' => $code])
            ->assertRedirect(route('dashboard', absolute: false));

        $this->post('/logout');

        // Variant B: without owner ID (guest capture), still blocked by route authorization on 2FA completion.
        $secret2 = app(TwoFactorService::class)->authenticator()->generateSecretKey(32);
        $supplier2 = User::factory()->create(['role' => 'supplier']);
        $supplier2->forceFill([
            'two_factor_secret' => $secret2,
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
        ])->saveQuietly();

        $this->withSession([
            'url.intended' => route('purchasing.requisitions.index', absolute: false),
        ])->post('/login', [
            'email' => $supplier2->email,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.challenge'));

        $code2 = app(TwoFactorService::class)->authenticator()->getCurrentOtp($secret2);
        $this->post('/two-factor-challenge', ['code' => $code2])
            ->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_t8_sso_callback_rejects_unauthorized_intended_url_while_preserving_authorized_deep_links(): void
    {
        $this->enableSso();

        $supplier = User::factory()->create(['role' => 'supplier']);
        $admin = User::factory()->create(['role' => 'admin']);

        // 1. Unauthorized intended URL (purchasing route when supplier logs in via SSO).
        $this->withSession([
            'url.intended' => route('purchasing.requisitions.index', absolute: false),
        ]);
        $loginResponse = $this->get('/login')->assertRedirect();
        $authorizeUrl = Request::create($loginResponse->headers->get('Location'))->fullUrl();
        parse_str((string) parse_url($authorizeUrl, PHP_URL_QUERY), $query);

        $this->get($authorizeUrl)->assertOk();
        $this->post('/login', ['email' => $supplier->email, 'password' => 'password'])
            ->assertRedirect($authorizeUrl);

        $callbackUrl = $this->get($authorizeUrl)->assertRedirect()->headers->get('Location');
        $this->get($callbackUrl)->assertRedirect(route('dashboard', absolute: false));

        $this->post('/logout');

        // 2. Authorized deep link still works cleanly.
        $this->withSession(['url.intended' => '/profile']);
        $loginResponse2 = $this->get('/login')->assertRedirect();
        $authorizeUrl2 = Request::create($loginResponse2->headers->get('Location'))->fullUrl();
        $this->get($authorizeUrl2)->assertOk();
        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect($authorizeUrl2);
        $callbackUrl2 = $this->get($authorizeUrl2)->assertRedirect()->headers->get('Location');
        $this->get($callbackUrl2)->assertRedirect('/profile');
    }

    public function test_t9_infor_context_url_and_embed_param_are_handled_safely_on_post_login_redirect(): void
    {
        config([
            'portal_urls.context_urls.enabled' => true,
            'ui.workspace_shell.enabled' => true,
        ]);

        $supplier = User::factory()->create(['role' => 'supplier']);
        $purchasing = User::factory()->create(['role' => 'purchasing']);

        $appUuid = strtolower((string) config('portal_urls.context_urls.app_uuid'));
        $token = PortalContextCodec::encodeScv2Payload('Purchase Requisitions', 'purreqs000m000', '');
        $purchasingContextUrl = route('portal.page', ['pageUuid' => $appUuid], absolute: false)
            .'?favoriteContext='.urlencode($token)
            .'&LogicalId='.urlencode('lid://adasi.portal.purchasing');

        // Role A context URL -> Role B must NOT land on purchasing favoriteContext (404); falls back to Supplier Shortcuts Home.
        $expectedLanding = WorkspaceShell::shortcutsHomeUrl($supplier, absolute: false);
        $this->withSession(['url.intended' => $purchasingContextUrl])
            ->post('/login', [
                'email' => $supplier->email,
                'password' => 'password',
            ])
            ->assertRedirect($expectedLanding);
        $this->get($expectedLanding)->assertOk();

        $this->post('/logout');

        // Stale ?_embed=1 param must be stripped when same/authorized user logs back in.
        $this->withSession(['url.intended' => '/profile?_embed=1&tab=general'])
            ->post('/login', [
                'email' => $purchasing->email,
                'password' => 'password',
            ])
            ->assertRedirect('/profile?tab=general');
    }

    public function test_t10_post_session_reauth_after_idle_timeout_revokes_db_grant_and_binds_owner(): void
    {
        config()->set('session.driver', 'database');
        config()->set('session.lifetime', 120);
        config()->set('auth_security.session.idle_timeout_minutes', 30);
        config()->set('auth_security.session.absolute_timeout_minutes', 480);
        Notification::fake();

        $this->freezeTime();
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $finance = User::factory()->create(['role' => 'finance']);

        $login = $this->post('/login', [
            'email' => $purchasing->email,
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

        // Travel past idle timeout and hit passive status check -> session invalidated ($user becomes null), grant kept.
        $this->travel(31)->minutes();
        Auth::forgetGuards();
        $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->withCookie(SessionReconnectService::COOKIE_NAME, $grantCookie)
            ->withCookie($knownDeviceCookieName, $knownDeviceCookie)
            ->withHeader(SessionLifecycle::PASSIVE_CHECK_HEADER, 'passive')
            ->getJson(route('session.status', ['passive' => 1]))
            ->assertUnauthorized()
            ->assertJson(['reconnectable' => true, 'reason' => 'idle_timeout']);

        // User then clicks Sign In Again (POST /session/reauth) while $user is null on the server.
        Auth::forgetGuards();
        $reauth = $this->withCredentials()
            ->withCookie(SessionReconnectService::COOKIE_NAME, $grantCookie)
            ->withCookie($knownDeviceCookieName, $knownDeviceCookie)
            ->postJson(route('session.reauth'), [
                'intended' => route('purchasing.requisitions.index', absolute: false),
            ]);

        $reauth->assertOk()->assertJson([
            'ok' => true,
            'redirect' => route('login'),
        ]);

        // The DB AuthReconnectGrant row must now be revoked.
        $this->assertDatabaseMissing('auth_reconnect_grants', [
            'user_id' => $purchasing->id,
            'revoked_at' => null,
        ]);
        $grant = AuthReconnectGrant::query()->where('user_id', $purchasing->id)->first();
        $this->assertNotNull($grant);
        $this->assertNotNull($grant->revoked_at);

        // Old grant cookie cannot be used to reconnect after reauth.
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
            ->assertUnauthorized()
            ->assertJson(['reason' => 'session_revoked']);

        // Different role (Finance) logging in after reauth lands on Finance dashboard, never Purchasing requisitions.
        $this->post('/login', [
            'email' => $finance->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->get(route('dashboard', absolute: false))
            ->assertRedirect(route('finance.dashboard', absolute: false));
    }

    public function test_t11_safe_intended_url_blocks_dot_traversal_case_auth_loops_and_json_endpoints_without_breaking_oauth(): void
    {
        $request = Request::create('http://localhost/login');

        $blocked = [
            '/foo/../notifications/unread-count',
            '/foo/../notifications/summary',
            '/v2/ADASI_PRD/foo/../Notifications/summary',
            '/Notifications/unread-count',
            '/Notifications/summary',
            '/logout',
            '/login',
            '/session/reconnect',
            '/session/reauth',
            '/purchasing/purchase-orders/grid-data',
            '/ui/lookups/suppliers',
            '/sso/callback',
            '/profile/print-defaults/po',
            '/export-presets',
            '/supplier/price-history/materials',
        ];

        foreach ($blocked as $candidate) {
            $this->assertSame(
                '/dashboard',
                TwoFactorService::safeIntendedUrl($request, $candidate, '/dashboard'),
                "Expected [$candidate] to be rejected by safeIntendedUrl",
            );
        }

        // OAuth authorize path must remain allowed for SSO handoff.
        $this->assertSame(
            '/oauth/authorize?client_id=test',
            TwoFactorService::safeIntendedUrl($request, '/oauth/authorize?client_id=test&_embed=1', '/dashboard'),
        );
        $this->assertSame(
            '/supplier/outstanding-materials',
            TwoFactorService::safeIntendedUrl($request, '/supplier/outstanding-materials', '/dashboard'),
        );
    }

    public function test_t12_login_clears_stale_role_and_portal_context_session_keys_while_preserving_locale(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->withSession([
            'supplier_context' => 'local',
            'purchasing.last_list_url' => '/purchasing/requisitions',
            'purchasing.index_urls' => ['purchasing.requisitions.index' => '/purchasing/requisitions'],
            'sso.verified_at' => now()->timestamp,
            'sso.client_id' => 'old-client',
            'auth.password_confirmation_action' => 'two_factor_disable',
            'benchmark_import_id' => 999,
            'registration_access_id' => 888,
            'locale' => 'id',
        ])->post('/login', [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertFalse(session()->has('supplier_context'));
        $this->assertFalse(session()->has('purchasing.last_list_url'));
        $this->assertFalse(session()->has('purchasing.index_urls'));
        $this->assertFalse(session()->has('sso.verified_at'));
        $this->assertFalse(session()->has('sso.client_id'));
        $this->assertFalse(session()->has('auth.password_confirmation_action'));
        $this->assertFalse(session()->has('benchmark_import_id'));
        $this->assertFalse(session()->has('registration_access_id'));
        $this->assertSame('id', session('locale'));
    }

    public function test_t13_legacy_prefixed_intended_url_canonicalizes_past_fallback_route(): void
    {
        config()->set('portal_urls.prefix.enabled', false);
        config()->set('portal_urls.prefix.value', 'v2/ADASI_PRD');
        config()->set('portal_urls.prefix.legacy_values', ['v2/ADASI_PRD']);

        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $supplier = User::factory()->create(['role' => 'supplier']);
        $legacyPrefixedTarget = '/v2/ADASI_PRD/purchasing/requisitions';

        // Authorized user with a legacy prefixed bookmark canonicalizes past Route::fallback.
        $this->withSession([
            'url.intended' => $legacyPrefixedTarget,
            CompleteLoginService::INTENDED_USER_ID_KEY => $purchasing->id,
        ])->post('/login', [
            'email' => $purchasing->email,
            'password' => 'password',
        ])->assertRedirect(url($legacyPrefixedTarget));

        $this->get($legacyPrefixedTarget)
            ->assertRedirect(route('purchasing.requisitions.index'));

        $this->post('/logout');

        // Unauthorized role falls back silently even after legacy prefix canonicalization.
        $this->withSession([
            'url.intended' => $legacyPrefixedTarget,
        ])->post('/login', [
            'email' => $supplier->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_t14_sso_forced_password_change_does_not_launder_previous_users_sso_intended(): void
    {
        Notification::fake();
        $this->enableSso();

        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $supplierA = User::factory()->create(['role' => 'supplier']);
        $supplierB = User::factory()->create([
            'role' => 'supplier',
            'must_change_password' => true,
        ]);

        $rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 15000,
            'valid_from' => now()->toDateString(),
            'created_by' => $purchasing->id,
        ]);

        $poA = PurchaseOrder::create([
            'supplier_id' => $supplierA->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/05/2026/914',
            'status' => 'active',
            'created_by' => $purchasing->id,
        ]);
        $poAUrl = route('supplier.purchase-orders.show', ['id' => $poA->hash], absolute: false);

        // Verify SsoTransactionStore::begin() binds SSO_INTENDED_USER_ID_KEY alongside sso.intended.
        $ssoStartRequest = Request::create('http://localhost/sso/start');
        $ssoStartRequest->setLaravelSession(app('session')->driver());
        app(SsoTransactionStore::class)->begin($ssoStartRequest, $poAUrl, (int) $supplierA->id);
        $this->assertSame($poAUrl, $ssoStartRequest->session()->get('sso.intended'));
        $this->assertSame((int) $supplierA->id, $ssoStartRequest->session()->get(CompleteLoginService::SSO_INTENDED_USER_ID_KEY));

        // Same-role Supplier B logs in with forced password change -> stale cross-user sso.intended must be forgotten.
        $this->withSession([
            'sso.intended' => $poAUrl,
            CompleteLoginService::SSO_INTENDED_USER_ID_KEY => (int) $supplierA->id,
        ])->post('/login', [
            'email' => $supplierB->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertFalse(session()->has('sso.intended'));
        $this->assertFalse(session()->has(CompleteLoginService::SSO_INTENDED_USER_ID_KEY));

        // While forced password change is still active, EnsureSsoSession captures Supplier B's own destination.
        $this->get(route('supplier.purchase-orders.index'))
            ->assertRedirect(route('profile.security', absolute: false));

        $this->assertSame(route('supplier.purchase-orders.index', absolute: false), session('sso.intended'));
        $this->assertSame((int) $supplierB->id, session(CompleteLoginService::SSO_INTENDED_USER_ID_KEY));

        // After clearing forced password change, hitting a protected route triggers SSO start without laundering poAUrl.
        $supplierB->forceFill(['must_change_password' => false])->save();
        Auth::setUser($supplierB->fresh());

        $ssoStartRedirect = $this->get(route('supplier.purchase-orders.index'))
            ->assertRedirect();

        $authorizeUrl = (string) $ssoStartRedirect->headers->get('Location');
        $this->assertStringContainsString('/oauth/authorize', $authorizeUrl);
        $this->assertNotSame($poAUrl, session('sso.intended'));
        $this->assertSame(route('supplier.purchase-orders.index', absolute: false), session('sso.intended'));
        $this->assertSame((int) $supplierB->id, session(CompleteLoginService::SSO_INTENDED_USER_ID_KEY));
        $this->assertNull(session('url.intended'));

        $callbackUrl = (string) $this->get($authorizeUrl)->assertRedirect()->headers->get('Location');
        $this->get($callbackUrl)->assertRedirect(route('supplier.purchase-orders.index', absolute: false));
    }

    private function enableSso(): void
    {
        if (self::$ssoKeys === null) {
            RSA::forceEngine('PHP');
            try {
                $privateKey = RSA::createKey(2048);
            } finally {
                RSA::forceEngine();
            }
            self::$ssoKeys = [
                'private' => $privateKey->toString('PKCS8'),
                'public' => $privateKey->getPublicKey()->toString('PKCS8'),
            ];
        }

        config([
            'passport.private_key' => self::$ssoKeys['private'],
            'passport.public_key' => self::$ssoKeys['public'],
            'sso.enabled' => true,
            'sso.state_prefix' => 'ADASI',
            'sso.transaction_ttl_seconds' => 600,
            'sso.max_pending_transactions' => 5,
            'sso.scope' => 'openid',
            'ui.auth_splash.enabled' => false,
        ]);

        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
            'ADASI Portal',
            [route('sso.callback')],
            confidential: false,
        );
        config(['sso.client_id' => (string) $client->getKey()]);
    }
}
