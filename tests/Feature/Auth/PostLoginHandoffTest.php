<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\ServePreparedPortalPage;
use App\Models\User;
use App\Support\Auth\PostLoginHandoff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * After a correct password the login page asks for the portal page in the background and then opens it, so the
 * browser shows its own loading sign for one short page load only.
 */
class PostLoginHandoffTest extends TestCase
{
    use RefreshDatabase;

    private int $renders = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ui.auth_splash.enabled' => true, 'ui.auth_splash.prepare_enabled' => true]);
        View::composer('layouts.app', function (): void {
            $this->renders++;
        });
    }

    public function test_the_page_is_rendered_once_and_given_to_the_navigation_that_follows(): void
    {
        $address = $this->signIn(User::factory()->create(['role' => 'admin']));
        $this->assertSame('/admin/dashboard', $address);

        $this->prepare($address)->assertOk()
            ->assertExactJson(['ok' => true, 'redirect_url' => '/admin/dashboard'])
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSessionHas('ui.auth_splash.target', '/admin/dashboard');
        $this->assertSame(1, $this->renders);

        $page = $this->open($address)->assertOk()
            ->assertSee('data-splash-reason="post-login"', false)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertSessionMissing('ui.auth_splash');
        $this->assertSame(1, $this->renders, 'The navigation must use the prepared page.');

        preg_match("/'nonce-([^']+)'/", (string) $page->headers->get('Content-Security-Policy'), $header);
        preg_match_all('/\bnonce="([^"]*)"/', (string) $page->getContent(), $used);
        $this->assertSame([$header[1]], array_values(array_unique($used[1])), 'Every script needs the nonce of this answer.');

        $this->open($address)->assertOk()->assertDontSee('data-auth-splash', false);
        $this->assertSame(2, $this->renders, 'A prepared page is used once.');
    }

    public function test_a_prepared_page_is_bound_to_its_session_sign_in_user_and_address(): void
    {
        $visit = ['session' => str_repeat('a', 40), 'signIn' => 'sign-in-1', 'user' => User::factory()->create(['role' => 'admin']), 'uri' => '/admin/dashboard'];
        $others = ['session' => str_repeat('b', 40), 'signIn' => 'sign-in-2', 'user' => User::factory()->create(['role' => 'admin']), 'uri' => '/admin/dashboard?tab=2'];

        foreach ($others as $what => $other) {
            $this->assertSame('rendered', $this->throughMiddleware($visit, prepare: true));
            $this->assertSame('other', $this->throughMiddleware([$what => $other] + $visit, 'other'), $what);
            $this->assertSame('rendered', $this->throughMiddleware($visit, 'other'));
            $this->assertSame('other', $this->throughMiddleware($visit, 'other'));
        }

        $this->throughMiddleware($visit, prepare: true);
        $this->travel(31)->seconds();
        $this->assertSame('other', $this->throughMiddleware($visit, 'other'), 'A prepared page is kept for 30 seconds.');
    }

    public function test_the_navigation_still_passes_the_account_checks(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $address = $this->signIn($user);
        $this->prepare($address)->assertOk();

        User::whereKey($user->getKey())->update(['is_active' => false]);
        Auth::forgetGuards();

        $this->open($address)->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_page_outside_the_workspace_is_left_to_the_browser_with_its_message(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'must_change_password' => true]);
        $response = $this->prepare($this->signIn($user));
        $address = $response->isRedirect() ? (string) $response->headers->get('Location') : (string) $response->json('redirect_url');
        $this->assertSame('/profile/security', parse_url($address, PHP_URL_PATH));

        $this->prepare($address)->assertOk()->assertExactJson(['ok' => true, 'redirect_url' => '/profile/security']);
        $this->assertSame(0, $this->renders, 'Only the browser may open this page.');

        $this->open($address)->assertOk()->assertSee('data-splash-reason="post-login"', false)
            ->assertSee(__('finance_controls.password_required'));
        $this->assertSame(1, $this->renders);
    }

    public function test_a_supplier_with_two_portals_still_chooses_one(): void
    {
        $supplier = User::factory()->create(['role' => 'supplier']);
        $supplier->supplierScopes()->delete();
        $supplier->supplierScopes()->createMany([['scope' => 'import'], ['scope' => 'local']]);

        $address = $this->signIn($supplier);
        $this->prepare($address)->assertOk()->assertExactJson(['ok' => true, 'redirect_url' => '/supplier-context']);
        $this->assertSame(0, $this->renders);
        $this->open('/supplier-context')->assertOk()->assertSee('data-splash-reason="post-login"', false);
    }

    public function test_the_header_does_nothing_without_a_fresh_sign_in(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))->withSession(['warning' => 'Keep this message']);
        $this->prepare('/admin/dashboard')->assertOk()->assertExactJson(['ok' => true, 'redirect_url' => '/admin/dashboard']);
        $this->assertSame(0, $this->renders);
        $this->assertSame('Keep this message', session('warning'));
    }

    public function test_switched_off_the_portal_page_is_opened_as_before(): void
    {
        $this->get('/login')->assertOk()->assertSee('data-login-splash-template', false)
            ->assertSee('logo-adasi-frames.webp', false)->assertDontSee('data-auth-splash', false);

        config(['ui.auth_splash.prepare_enabled' => false]);
        $this->get('/login')->assertOk()->assertDontSee('data-login-splash-template', false);
        $address = $this->signIn(User::factory()->create(['role' => 'admin']));
        $this->assertStringContainsString('text/html', (string) $this->prepare($address)->headers->get('Content-Type'));
        $this->open($address)->assertOk()->assertSee('data-splash-reason="post-login"', false);
        $this->assertSame(2, $this->renders);
    }

    public function test_after_sign_in_the_first_workspace_page_waits_for_the_portal_to_load(): void
    {
        config(['ui.workspace_shell.enabled' => true]);
        $this->withSession(['url.intended' => '/purchasing/requisitions']);
        $address = $this->signIn(User::factory()->create(['role' => 'purchasing']));
        $this->assertSame('/purchasing/requisitions', $address);

        $this->prepare($address)->assertOk();
        $frame = '/<iframe\b[^>]*\s%s="[^"]*purchasing\/requisitions[^"]*"/';
        $this->assertMatchesRegularExpression(sprintf($frame, 'data-workspace-deferred-src'), (string) $this->open($address)->assertOk()->getContent());
        $this->assertMatchesRegularExpression(sprintf($frame, 'src'), (string) $this->open($address)->assertOk()->getContent());
    }

    public function test_the_login_page_lists_every_file_the_portal_needs(): void
    {
        $public = storage_path('framework/testing/post-login-handoff');
        File::ensureDirectoryExists($public.'/build');
        $original = public_path();
        $this->app->usePublicPath($public);

        try {
            $this->assertSame([], PostLoginHandoff::portalAssets(), 'Without a build there is nothing to download.');

            File::put($public.'/build/manifest.json', json_encode([
                'resources/css/app.css' => ['file' => 'assets/a.css'],
                'resources/js/app.js' => ['file' => 'assets/b.js', 'css' => ['assets/c.css'], 'imports' => ['_shared.js'], 'dynamicImports' => ['resources/js/calendar.js']],
                '_shared.js' => ['file' => 'assets/d.js', 'imports' => ['resources/js/app.js']],
                'resources/js/calendar.js' => ['file' => 'assets/e.js'],
            ]));
            $this->assertSame(
                ['a.css', 'b.js', 'c.css', 'd.js'],
                array_map(static fn (string $url): string => basename($url), PostLoginHandoff::portalAssets()),
            );
        } finally {
            $this->app->usePublicPath($original);
            File::deleteDirectory($public);
        }
    }

    /** Signs in like the login page does and returns the address it is told to open. */
    private function signIn(User $user): string
    {
        $response = $this->postJson('/login', ['email' => $user->email, 'password' => 'password'], [PostLoginHandoff::HEADER => '1'])
            ->assertOk()->assertJson(['ok' => true, 'splash' => true]);
        $this->withCookie((string) config('session.cookie'), (string) $response->getCookie((string) config('session.cookie'))->getValue());

        return (string) $response->json('redirect_url');
    }

    private function prepare(string $address): TestResponse
    {
        return $this->visit($address, [PostLoginHandoff::HEADER => PostLoginHandoff::PREPARE, 'Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'cors']);
    }

    private function open(string $address): TestResponse
    {
        return $this->visit($address, ['Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Mode' => 'navigate']);
    }

    private function visit(string $address, array $headers): TestResponse
    {
        $this->app->forgetScopedInstances();

        return $this->get($address, $headers);
    }

    /** @param array{session: string, signIn: string, user: User, uri: string} $visit */
    private function throughMiddleware(array $visit, string $page = 'rendered', bool $prepare = false): string
    {
        $request = Request::create('http://localhost'.$visit['uri']);
        if ($prepare) {
            $request->headers->set(PostLoginHandoff::HEADER, PostLoginHandoff::PREPARE);
        }
        $session = new Store('post-login-handoff-test', new ArraySessionHandler(120), $visit['session']);
        $session->put('ui.auth_splash', ['id' => $visit['signIn'], 'reason' => 'post-login']);
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $visit['user']);
        $request->setRouteResolver(fn () => new Route(['GET'], 'admin/dashboard', fn () => null));
        $request->attributes->set('ui.auth_splash', ['reason' => 'post-login']);

        return (string) app(ServePreparedPortalPage::class)->handle($request, function (Request $request) use ($page) {
            $request->attributes->set('ui.auth_splash_rendered', true);

            return response($page, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        })->getContent();
    }
}
