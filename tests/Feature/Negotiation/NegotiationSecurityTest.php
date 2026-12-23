<?php

namespace Tests\Feature\Negotiation;

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class NegotiationSecurityTest extends TestCase
{
    use OpensNegotiationThreads, ProcurementFixtures, RefreshDatabase;

    private const ROUTES = [
        'conversations.drawer.index' => 'list',
        'conversations.unread-count' => 'list',
        'conversations.drawer.show' => 'read',
        'conversations.messages.latest' => 'read',
        'conversations.messages.older' => 'read',
        'conversations.messages.search' => 'read',
        'conversations.attachments.index' => 'read',
        'conversations.read' => 'read',
        'conversations.mute' => 'read',
        'conversations.unmute' => 'read',
        'conversations.unmute.post' => 'read',
        'conversations.messages.store' => 'message',
        'conversations.quick-action' => 'decide',
        'conversations.participants.store' => 'join',
        'conversations.participants.destroy' => 'manageParticipants',
        'negotiations.state' => 'read',
        'negotiations.versions.index' => 'read',
        'negotiations.versions.compare' => 'read',
        'negotiations.decisions.store' => 'decide',
        'negotiations.revision-requests.store' => 'decide',
        'negotiations.counter-offers.store' => 'decide',
        'negotiations.counter-responses.store' => 'respond',
        'negotiations.approvals.store' => 'approve',
        'negotiations.evidence.store' => 'evidence',
    ];

    public function test_registered_routes_have_explicit_expectations_and_csrf(): void
    {
        app(Kernel::class);
        $names = [];
        foreach (Route::getRoutes() as $route) {
            if (! Str::is(['negotiations.*', 'conversations.*'], $route->getName() ?? '')) {
                continue;
            }
            $names[] = $route->getName();
            $this->assertContains('auth', $route->gatherMiddleware());
            $middleware = collect(app('router')->gatherRouteMiddleware($route))
                ->first(fn ($class) => is_string($class) && is_a($class, VerifyCsrfToken::class, true));
            $this->assertNotNull($middleware, $route->getName());
            $path = preg_replace('/\{[^}]+\}/', 'SAMPLEHASH123', $route->uri());
            foreach (app($middleware)->getExcludedPaths() as $excluded) {
                $this->assertFalse(Str::is(trim($excluded, '/'), $path), $route->getName());
                $this->assertFalse(Str::is($excluded, url($path)), $route->getName());
            }
        }
        $this->assertEqualsCanonicalizing(array_keys(self::ROUTES), $names);
    }

    public function test_non_members_cannot_read_the_thread_or_write_a_message(): void
    {
        config(['negotiation.workspace_enabled' => true, 'negotiation.counter_offer_enabled' => true]);
        ['thread' => $thread, 'conversation' => $chat] = $this->openThread();
        $chat->messages()->create(['sender_id' => $this->purchasing->id, 'body' => 'private-marker', 'visibility' => 'internal']);
        foreach (array_keys(self::ROUTES) as $name) {
            $this->requestRoute($name, $thread, $chat)->assertUnauthorized();
        }
        $actors = collect(['supplier', 'finance', 'accounting', 'ga', 'qc', 'employee', 'purchasing', 'admin'])
            ->map(fn ($role) => User::factory()->create(['role' => $role]));
        $local = User::factory()->create(['role' => 'supplier']);
        $local->supplierScopes()->delete();
        $local->supplierScopes()->create(['scope' => 'local']);
        $actors->push($local->fresh());
        $removed = User::factory()->create(['role' => 'purchasing']);
        $chat->participants()->create(['user_id' => $removed->id, 'side' => 'BUYER', 'role' => 'COLLABORATOR', 'removed_at' => now()]);
        $actors->push($removed);

        foreach ($actors as $actor) {
            $this->actingAs($actor);
            foreach (self::ROUTES as $name => $ability) {
                // Joining is an intentional self-service capability for new buyers.
                if ($ability === 'join' && $actor->isPurchasing() && $actor->id !== $removed->id) {
                    continue;
                }
                if ($ability === 'evidence' && $actor->isAdmin()) {
                    continue;
                }
                $response = $this->requestRoute($name, $thread, $chat);
                if ($ability === 'list' && ($actor->isPurchasing() || $actor->isImportEligible())) {
                    $response->assertOk()->assertDontSee('private-marker');
                    if ($name === 'conversations.unread-count') {
                        $response->assertJsonPath('count', 0);
                    } else {
                        $response->assertJsonCount(0, 'conversations');
                    }
                } else {
                    $response->assertForbidden()->assertDontSee('private-marker');
                }
            }
        }
        $this->assertDatabaseCount('messages', 1);
    }

    private function requestRoute(string $name, $thread, $chat)
    {
        $route = Route::getRoutes()->getByName($name);
        $parameters = array_intersect_key([
            'negotiation' => $thread,
            'id' => $chat,
            'participant' => $chat->participants()->firstOrFail(),
        ], array_flip($route->parameterNames()));
        $payload = [
            'expected_offer_version' => 1, 'decision' => str_contains($name, '.approvals.') ? 'approve' : 'accept',
            'response' => 'hold_offer', 'action' => 'accept_quotation', 'body' => 'attempt', 'note' => 'attempt',
            'terms' => ['payment_terms' => 'Net 30'], 'q' => 'private', 'before_id' => 999999, 'from' => 1, 'to' => 1,
        ];
        if ($name === 'conversations.attachments.index') {
            $payload['from'] = '2026-01-01';
            $payload['to'] = '2026-12-31';
        }
        $method = $route->methods()[0];

        return $this->json($method, route($name, $method === 'GET' ? $parameters + $payload : $parameters),
            $method === 'GET' ? [] : $payload, ['Idempotency-Key' => (string) Str::uuid()]);
    }

    public function test_supplier_input_cannot_override_a_message_or_read_internal_text(): void
    {
        ['conversation' => $chat] = $this->openThread();
        $body = '<img src=x onerror=alert(1)>';
        $this->actingAs($this->supplier)->postJson(route('conversations.messages.store', $chat), [
            'body' => $body, 'party' => 'BUYER', 'type' => 'decision', 'supplier_id' => 88, 'total_amount' => '9999', 'offer_version' => 9,
        ])->assertOk();
        $message = $chat->messages()->sole();
        $this->assertSame('text', $message->type);
        $this->assertSame($this->supplier->id, $message->sender_id);
        $this->assertNull($message->payload);
        $this->actingAs($this->purchasing)->get(route('purchasing.conversations.show', $chat))->assertOk()->assertDontSee($body, false)->assertSee($body);
    }

    public function test_auditor_can_read_but_cannot_write_commercial_actions(): void
    {
        config(['negotiation.workspace_enabled' => true, 'negotiation.counter_offer_enabled' => true]);
        ['thread' => $thread, 'conversation' => $chat] = $this->openThread();
        $auditor = User::factory()->create(['role' => 'purchasing']);
        $chat->participants()->create(['user_id' => $auditor->id, 'side' => 'BUYER', 'role' => 'AUDITOR']);
        $this->actingAs($auditor);
        foreach (self::ROUTES as $name => $ability) {
            if (in_array($ability, ['message', 'decide', 'respond', 'approve', 'manageParticipants'], true)) {
                $this->requestRoute($name, $thread, $chat)->assertForbidden();
            } elseif (in_array($name, ['conversations.drawer.show', 'conversations.messages.latest', 'conversations.messages.older', 'conversations.messages.search', 'conversations.attachments.index', 'negotiations.state', 'negotiations.versions.index', 'negotiations.versions.compare'], true)) {
                $this->requestRoute($name, $thread, $chat)->assertOk();
            }
        }
    }

    public function test_stored_note_file_name_and_terms_are_text_and_internal_note_is_hidden(): void
    {
        config(['negotiation.workspace_enabled' => true]);
        $term = '<img src=term onerror=alert(1)>';
        $note = '<img src=private onerror=alert(1)>';
        $filename = 'test-<img onerror=alert(1)>.png';
        ['thread' => $thread, 'conversation' => $chat] = $this->openThread(beforeBaseline: fn ($quotation) => $quotation->update(['payment_terms' => $term]));
        Storage::fake('private');
        $this->actingAs($this->purchasing)->postJson(route('conversations.messages.store', $chat), [
            'body' => $note, 'visibility' => 'internal',
        ])->assertOk();
        $this->postJson(route('conversations.messages.store', $chat), [
            'body' => 'Public attachment', 'attachments' => [UploadedFile::fake()->image($filename)],
        ])->assertOk();
        $this->get(route('purchasing.conversations.show', $chat))->assertOk()->assertDontSee($note, false)->assertSee($note)
            ->assertDontSee($filename, false)->assertSee($filename)->assertDontSee($term, false)->assertSee($term);
        $this->actingAs($this->supplier)->get(route('supplier.conversations.show', $chat))->assertOk()->assertDontSee($note)->assertDontSee($note, false)
            ->assertDontSee($filename, false)->assertSee($filename)->assertDontSee($term, false)->assertSee($term);
        $this->getJson(route('negotiations.versions.index', $thread))->assertOk()->assertJsonPath('versions.0.payment_terms', $term);
        $this->postJson(route('conversations.messages.store', $chat), ['body' => 'Blocked', 'visibility' => 'internal'])->assertForbidden();
    }

    public function test_counter_ignores_browser_totals_party_and_supplier_identity(): void
    {
        config(['negotiation.workspace_enabled' => true, 'negotiation.counter_offer_enabled' => true]);
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
        $itemId = $quotation->items()->orderBy('pr_item_id')->value('pr_item_id');
        $this->actingAs($this->purchasing)->postJson(route('negotiations.counter-offers.store', $thread), [
            'expected_offer_version' => 1, 'offer_version' => 99, 'party' => 'SUPPLIER', 'supplier_id' => 9999,
            'total_amount' => '9999.0000', 'total_amount_idr' => '1.0000',
            'lines' => [['pr_item_id' => $itemId, 'price_per_kg' => '2.2500', 'qty' => 8, 'amount' => '9999.0000']],
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->assertJsonPath('negotiation.offer_version', 2);
        $version = $thread->versions()->where('offer_version', 2)->sole();
        $this->assertSame('BUYER', $version->party);
        $this->assertSame($this->supplier->id, $thread->fresh()->supplier_id);
        $this->assertSame('54.0000', $version->lines()->where('pr_item_id', $itemId)->sole()->amount);
        $total = $version->lines->reduce(fn ($sum, $line) => bcadd($sum, $line->amount ?? '0', 4), '0.0000');
        $this->assertSame($total, $version->total_amount);
    }
}
