<?php

namespace Tests\Feature\Auth;

use App\Models\SupplierScope;
use App\Models\User;
use App\Services\Auth\CompleteLoginService;
use App\Services\Auth\TwoFactorService;
use App\Support\Auth\SessionLifecycle;
use App\Support\PageRegistry;
use App\Support\PortalContextCodec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use phpseclib4\Crypt\RSA;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ReloadsPortalRoutes;
use Tests\TestCase;

/**
 * A stale page leaves its URL behind as the post-login destination. Whoever signs in next may
 * hold another role or supplier scope, so that URL is only honoured when the new account can open it.
 *
 * Runs with the Infor-style context URLs, path prefix, long hashids and workspace shell switched on:
 * with those flags a cross-role URL answers 404 instead of the 403 of the plain routes.
 */
class CrossRoleIntendedDestinationTest extends TestCase
{
    use RefreshDatabase;
    use ReloadsPortalRoutes;

    private const PREFIX = 'v2/ADASI_PRD';

    protected function setUp(): void
    {
        parent::setUp();

        $this->reloadPortalRoutes([
            'portal_urls.context_urls.enabled' => true,
            'portal_urls.link_projection.enabled' => true,
            'portal_urls.long_hashids.enabled' => true,
            'portal_urls.long_hashids.length' => 24,
            'portal_urls.prefix.enabled' => true,
            'portal_urls.prefix.value' => self::PREFIX,
            'ui.workspace_shell.enabled' => true,
        ]);
    }

    public function test_login_after_a_stale_page_of_another_role_opens_the_new_accounts_home(): void
    {
        $finance = User::factory()->create(['role' => 'finance']);
        $stalePage = $this->contextUrl('purchasing.purchase-orders.index');

        $this->get($stalePage)->assertRedirect(route('login'));
        $this->login($finance)->assertRedirect($this->home());

        $this->get($this->home())->assertOk();
        $this->assertNull(session('url.intended'));
    }

    public function test_the_same_role_still_returns_to_the_stale_page(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $stalePage = $this->contextUrl('purchasing.purchase-orders.index');

        $this->get($stalePage)->assertRedirect(route('login'));
        $location = (string) $this->login($purchasing)->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString('favoriteContext=', $location);
        $this->get($location)->assertOk();
    }

    public function test_idle_timeout_then_another_role_opens_the_new_accounts_home(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $qc = User::factory()->create(['role' => 'qc']);
        $stalePage = $this->contextUrl('purchasing.shipments.index');

        $this->login($purchasing);
        $this->withSession([
            SessionLifecycle::LAST_ACTIVITY_KEY => now()->timestamp - SessionLifecycle::idleTimeoutSeconds() - 1,
        ])->get($stalePage)->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNotNull(session('url.intended'));

        $this->login($qc)->assertRedirect($this->home());
        $this->assertAuthenticatedAs($qc);
    }

    public function test_sign_in_again_then_another_role_opens_the_new_accounts_home(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $finance = User::factory()->create(['role' => 'finance']);

        $this->actingAs($purchasing)
            ->post(route('session.reauth'), ['intended' => $this->contextUrl('purchasing.purchase-orders.index')])
            ->assertRedirect(route('login'));
        $this->assertNotNull(session('url.intended'));

        $this->login($finance)->assertRedirect($this->home());
    }

    public function test_splash_client_receives_the_new_accounts_home(): void
    {
        $finance = User::factory()->create(['role' => 'finance']);
        $this->get($this->contextUrl('purchasing.purchase-orders.index'))->assertRedirect(route('login'));

        $this->withHeaders(['X-Auth-Splash-Client' => '1'])
            ->postJson(route('login.store'), ['email' => $finance->email, 'password' => 'password'])
            ->assertOk()
            ->assertJson(['ok' => true, 'redirect_url' => $this->home()]);
    }

    public function test_two_factor_login_of_another_role_opens_the_new_accounts_home(): void
    {
        $twoFactor = app(TwoFactorService::class);
        $secret = $twoFactor->authenticator()->generateSecretKey(32);
        $finance = User::factory()->create(['role' => 'finance']);
        $finance->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
            'two_factor_last_used_step' => null,
        ])->saveQuietly();

        $this->get($this->contextUrl('purchasing.purchase-orders.index'))->assertRedirect(route('login'));
        $this->login($finance)->assertRedirect(route('two-factor.challenge'));

        $this->post('/two-factor-challenge', ['code' => $twoFactor->authenticator()->getCurrentOtp($secret)])
            ->assertRedirect($this->home());
    }

    public function test_internal_and_published_uuid_urls_of_another_role_are_not_reopened(): void
    {
        $legacyUuid = array_search('purchasing.purchase-orders.index', config('page_registry'), true);
        $this->assertIsString($legacyUuid);

        foreach ([
            route('purchasing.purchase-orders.index'),
            url('/'.self::PREFIX.'/'.$legacyUuid),
        ] as $stalePage) {
            $finance = User::factory()->create(['role' => 'finance']);
            $this->withSession(['url.intended' => $stalePage]);

            $this->login($finance)->assertRedirect($this->home());
            $this->post('/logout');
        }
    }

    public function test_a_supplier_without_the_scope_of_the_stale_page_opens_its_own_home(): void
    {
        $local = User::factory()->create(['role' => 'supplier']);
        $local->supplierScopes()->delete();
        SupplierScope::create(['supplier_id' => $local->id, 'scope' => 'local']);

        $this->get($this->contextUrl('supplier.purchase-orders.index'))->assertRedirect(route('login'));
        $this->login($local)->assertRedirect($this->home());
    }

    public function test_sso_callback_after_a_stale_page_of_another_role_opens_the_new_accounts_home(): void
    {
        $this->enableSso();
        $finance = User::factory()->create(['role' => 'finance']);
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $stalePage = $this->contextUrl('purchasing.purchase-orders.index');

        $this->get($stalePage)->assertRedirect(route('login'));
        $this->assertSame($this->home(), $this->signInThroughSso($finance));
        $this->get($this->home())->assertOk();

        $this->post('/logout');

        $this->get($stalePage)->assertRedirect(route('login'));
        $destination = $this->signInThroughSso($purchasing);
        $this->assertStringContainsString('favoriteContext=', $destination);
        $this->get($destination)->assertOk();
    }

    public function test_forced_password_change_does_not_hand_the_stale_page_of_one_supplier_to_another(): void
    {
        $this->enableSso();
        $owner = User::factory()->create(['role' => 'supplier']);
        $other = User::factory()->create(['role' => 'supplier', 'must_change_password' => true]);
        $stalePage = $this->contextUrl('supplier.purchase-orders.index');

        $this->withSession([
            'url.intended' => $stalePage,
            CompleteLoginService::INTENDED_USER_ID_KEY => $owner->id,
        ]);
        $authorize = (string) $this->get('/login')->assertRedirect()->headers->get('Location');
        $this->get($authorize)->assertOk();
        $this->login($other)->assertRedirect();
        $this->get($authorize)->assertRedirect(route('profile.security'));
        $this->get(route('profile.security'))->assertOk();
        $this->from(route('profile.security'))->put('/password', [
            'current_password' => 'password',
            'password' => 'Updated!Password246',
            'password_confirmation' => 'Updated!Password246',
        ])->assertSessionHasNoErrors();

        $authorize = (string) $this->get(route('dashboard'))->assertRedirect()->headers->get('Location');
        $callback = (string) $this->get($authorize)->assertRedirect()->headers->get('Location');
        $this->get($callback)->assertRedirect($this->home());
    }

    #[DataProvider('destinations')]
    public function test_destination_follows_the_role_of_the_account(string $role, string $intended, bool $kept): void
    {
        $user = User::factory()->create(['role' => $role]);

        $this->assertSame($kept ? $intended : $this->home(), $this->destination($user, $intended));
    }

    public static function destinations(): array
    {
        $prefix = '/'.self::PREFIX;

        return [
            'own page' => ['purchasing', $prefix.'/purchasing/purchase-orders?status=active', true],
            'own page behind a legacy path' => ['purchasing', '/purchasing/purchase-orders', true],
            'page of another role' => ['finance', $prefix.'/purchasing/purchase-orders', false],
            'page of another role behind a legacy path' => ['finance', '/purchasing/purchase-orders', false],
            'shared page' => ['finance', $prefix.'/profile', true],
            'page that confirms the password itself' => ['admin', $prefix.'/admin/users/create', true],
            'guest-only page' => ['finance', '/login', false],
            'unknown page' => ['finance', $prefix.'/missing/page', false],
            'action without a GET page' => ['finance', '/logout', false],
        ];
    }

    public function test_destination_covers_resources_and_broken_context_urls(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $adminResource = PortalContextCodec::projectResource(route('admin.users.create', absolute: false), $admin);
        $this->assertNotNull($adminResource);

        $this->assertSame($adminResource, $this->destination($admin, $adminResource));
        $this->assertSame($this->home(), $this->destination($purchasing, $adminResource));

        foreach (['?favoriteContext=broken', '?favoriteContext[]=x', '?LogicalId=x', '?search=x'] as $query) {
            $this->assertSame($this->home(), $this->destination($purchasing, $this->home().$query), $query);
        }
    }

    private function destination(User $user, string $intended): string
    {
        return app(CompleteLoginService::class)
            ->resolvePostLoginDestination(Request::create(url('/login')), $user, $intended);
    }

    private function signInThroughSso(User $user): string
    {
        $authorize = (string) $this->get('/login')->assertRedirect()->headers->get('Location');
        $this->get($authorize)->assertOk();
        $this->login($user)->assertRedirect();
        $callback = (string) $this->get($authorize)->assertRedirect()->headers->get('Location');
        $destination = (string) $this->get($callback)->assertRedirect()->headers->get('Location');

        return str_starts_with($destination, url('/')) ? substr($destination, strlen(url('/'))) : $destination;
    }

    private function enableSso(): void
    {
        RSA::forceEngine('PHP');
        try {
            $key = RSA::createKey(2048);
        } finally {
            RSA::forceEngine();
        }

        config([
            'passport.private_key' => $key->toString('PKCS8'),
            'passport.public_key' => $key->getPublicKey()->toString('PKCS8'),
            'sso.enabled' => true,
            'ui.auth_splash.enabled' => false,
        ]);
        $client = app(ClientRepository::class)
            ->createAuthorizationCodeGrantClient('ADASI Portal', [route('sso.callback')], confidential: false);
        config(['sso.client_id' => (string) $client->getKey()]);
    }

    private function login(User $user): TestResponse
    {
        return $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    }

    private function contextUrl(string $routeName): string
    {
        $url = PageRegistry::contextUrl($routeName);
        $this->assertNotNull($url);

        return $url;
    }

    private function home(): string
    {
        return '/'.self::PREFIX.'/'.config('portal_urls.context_urls.app_uuid');
    }
}
