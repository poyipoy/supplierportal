<?php

namespace Tests\Feature\Telemetry;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class FrontendTelemetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_post_frontend_telemetry(): void
    {
        $this->postJson(route('telemetry.frontend.store'), [
            'events' => [
                ['event' => 'dashboard_view', 'props' => ['audience' => 'admin']],
            ],
        ])->assertUnauthorized();
    }

    public function test_disabled_telemetry_returns_204_without_writing_logs(): void
    {
        config(['observability.frontend_telemetry_enabled' => false]);
        Log::shouldReceive('channel')->never();

        $user = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => 'ACTIVE']);

        $this->actingAs($user)
            ->postJson(route('telemetry.frontend.store'), [
                'events' => [
                    ['event' => 'dashboard_view', 'props' => ['audience' => 'admin', 'surface' => 'flush']],
                ],
            ])
            ->assertNoContent();
    }

    public function test_enabled_telemetry_logs_sanitized_events_and_strips_unknown_props(): void
    {
        config(['observability.frontend_telemetry_enabled' => true]);

        $logger = \Mockery::mock();
        $logger->shouldReceive('info')
            ->once()
            ->with('frontend_telemetry', \Mockery::on(function (array $context): bool {
                return $context['event'] === 'web_vital'
                    && $context['role'] === 'purchasing'
                    && ($context['props']['metric'] ?? null) === 'LCP'
                    && ($context['props']['value'] ?? null) === 1420
                    && ! array_key_exists('email', $context['props']);
            }));
        Log::shouldReceive('channel')->with('frontend_vitals')->andReturn($logger);

        $user = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => 'ACTIVE']);

        $this->actingAs($user)
            ->postJson(route('telemetry.frontend.store'), [
                'events' => [
                    [
                        'event' => 'web_vital',
                        'ts' => 1766770000000,
                        'props' => [
                            'audience' => 'purchasing',
                            'surface' => 'flush',
                            'metric' => 'LCP',
                            'value' => 1420,
                            'rating' => 'good',
                            'email' => 'hidden@example.com',
                        ],
                    ],
                ],
            ])
            ->assertNoContent();
    }

    public function test_invalid_event_names_and_oversized_batches_are_rejected(): void
    {
        config(['observability.frontend_telemetry_enabled' => true]);
        $user = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => 'ACTIVE']);

        $this->actingAs($user)
            ->postJson(route('telemetry.frontend.store'), [
                'events' => [
                    ['event' => 'arbitrary_unapproved_event', 'props' => []],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['events.0.event']);

        $tooMany = array_fill(0, 51, ['event' => 'dashboard_view', 'props' => ['audience' => 'finance']]);
        $this->actingAs($user)
            ->postJson(route('telemetry.frontend.store'), ['events' => $tooMany])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['events']);
    }
}
