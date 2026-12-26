<?php

namespace Tests\Feature;

use App\Http\Middleware\MarkWorkspacePreload;
use App\Models\Conversation;
use App\Models\User;
use App\Support\Auth\SessionLifecycle;
use App\Support\WorkspaceShell;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Pages loaded in a hidden panel before the click (`_embed=preload`). */
class WorkspaceMenuPreloadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('ui.workspace_shell.enabled', true);
    }

    public function test_a_page_loaded_ahead_is_an_ordinary_embedded_page_that_is_not_remembered_as_visited(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $visited = route('purchasing.shipments.index');
        $this->actingAs($purchasing)->get($visited)->assertOk();
        $this->assertSame($visited, session('purchasing.last_list_url'));

        $this->get(route('purchasing.purchase-orders.index', ['_embed' => MarkWorkspacePreload::MARKER]))
            ->assertOk()
            ->assertSee('data-workspace-embed="true"', false)
            ->assertDontSee('_embed='.MarkWorkspacePreload::MARKER, false);
        $this->assertSame($visited, session('purchasing.last_list_url'));

        $this->get(route('purchasing.purchase-orders.index', ['_embed' => 1]))->assertOk();
        $this->assertSame(route('purchasing.purchase-orders.index'), session('purchasing.last_list_url'));
    }

    public function test_a_page_loaded_ahead_neither_writes_nor_prolongs_the_session_and_still_respects_its_end(): void
    {
        config()->set('session.driver', 'database');
        config()->set('auth_security.session.idle_timeout_minutes', 30);
        $this->freezeTime();
        $user = User::factory()->create(['role' => 'purchasing']);
        $cookie = config('session.cookie');
        $sessionId = $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect()->getCookie($cookie)?->getValue();
        $row = fn (): array => (array) DB::table('sessions')->where('id', $sessionId)->first(['payload', 'last_activity']);
        $loadAhead = function () use ($cookie, $sessionId) {
            Auth::forgetGuards();

            return $this->withCredentials()->withCookie($cookie, (string) $sessionId)
                ->get(route('purchasing.purchase-orders.index', ['_embed' => MarkWorkspacePreload::MARKER]));
        };
        $before = $row();
        $this->assertNotEmpty($before);

        $this->travel(15)->minutes();
        $loadAhead()->assertOk();
        $this->assertSame($before, $row());

        $this->travel(15)->minutes();
        $this->assertNotSame(200, $loadAhead()->getStatusCode());
        $this->assertGuest();
    }

    public function test_the_marker_gives_no_access_and_is_ignored_on_writes(): void
    {
        $this->get(route('purchasing.purchase-orders.index', ['_embed' => MarkWorkspacePreload::MARKER]))->assertRedirect();
        $this->actingAs(User::factory()->create(['role' => 'qc']))
            ->get(route('purchasing.purchase-orders.index', ['_embed' => MarkWorkspacePreload::MARKER]))
            ->assertForbidden();

        $write = Request::create('/orders?_embed=preload', 'POST');
        (new MarkWorkspacePreload)->handle($write, static fn (): Response => new Response);
        $this->assertSame('preload', $write->query(WorkspaceShell::EMBED_QUERY_PARAM));
        $this->assertFalse($write->headers->has('X-Adasi-Prefetch'));
        $this->assertFalse(SessionLifecycle::shouldSkipSessionTouch($write));
    }

    public function test_a_conversation_never_loads_ahead_because_opening_it_marks_messages_as_read(): void
    {
        $id = (new Conversation)->forceFill(['id' => 1])->getRouteKey();

        foreach (['purchasing', 'supplier'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            $page = fn (string $marker): string => route("{$role}.conversations.show", ['id' => $id, '_embed' => $marker]);

            $this->assertSame('', $this->get($page(MarkWorkspacePreload::MARKER))->assertOk()->assertHeaderMissing('X-Frame-Options')->getContent());
            $this->get($page('1'))->assertNotFound();
        }
    }

    public function test_the_request_keeps_its_other_parameters(): void
    {
        $request = Request::create('/orders?tab=a%20b&_embed=preload&f%5Bx%5D=1', 'GET');
        (new MarkWorkspacePreload)->handle($request, static fn (): Response => new Response);

        $this->assertSame(['tab' => 'a b', '_embed' => '1', 'f' => ['x' => '1']], $request->query());
        $this->assertSame('tab=a%20b&_embed=1&f%5Bx%5D=1', $request->server('QUERY_STRING'));
        $this->assertStringNotContainsString('preload', $request->fullUrl());
        $this->assertTrue(SessionLifecycle::shouldSkipSessionTouch($request));
    }

    public function test_loading_ahead_is_off_until_it_is_switched_on(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $setting = function () use ($purchasing): array {
            $html = $this->actingAs($purchasing)->get(route('purchasing.shipments.index'))->assertOk()->getContent();
            $this->assertSame(1, preg_match('/window\.AdasiWorkspaceShellConfig\s*=\s*JSON\.parse\(\'(.*?)\'\);/s', $html, $match));
            $json = json_decode('"'.str_replace('"', '\\"', $match[1]).'"', true, flags: JSON_THROW_ON_ERROR);

            return json_decode($json, true, flags: JSON_THROW_ON_ERROR)['menuPreload'];
        };

        $this->assertSame(['enabled' => false, 'dwellMs' => 65, 'ttlMs' => 10000], $setting());
        config()->set('ui.navigation.menu_preload', ['enabled' => true, 'dwell_ms' => 90, 'ttl_ms' => 5000]);
        $this->assertSame(['enabled' => true, 'dwellMs' => 90, 'ttlMs' => 5000], $setting());
    }
}
