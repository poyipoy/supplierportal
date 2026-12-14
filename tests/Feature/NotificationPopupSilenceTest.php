<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\NotificationPreferenceService;
use App\Services\UserPreferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationPopupSilenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_dont_show_again_silences_popup_but_keeps_notification_enabled(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);
        $service = app(NotificationPreferenceService::class);
        $key = $service->keyForSourceEvent($user, 'new_device_login');
        $this->assertNotNull($key);

        $this->actingAs($user)
            ->patchJson(route('profile.notifications.silence'), ['event' => 'new_device_login'])
            ->assertOk()
            ->assertJson(['success' => true]);

        $service->forget($user);
        $this->assertSame('silent', $service->deliveryFor($user->fresh(), $key));
        $this->assertTrue($service->enabled($user->fresh(), $key));
    }

    public function test_unknown_or_ineligible_event_is_rejected_without_writing(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);

        $this->actingAs($user)
            ->patchJson(route('profile.notifications.silence'), ['event' => 'not.a.real.event'])
            ->assertStatus(422);

        $this->actingAs($user)
            ->patchJson(route('profile.notifications.silence'), [])
            ->assertStatus(422);

        $this->assertNull($user->fresh()->preference?->notification_preferences);
    }

    public function test_disabled_type_is_not_re_enabled(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);
        $service = app(NotificationPreferenceService::class);
        $key = $service->keyForSourceEvent($user, 'new_device_login');
        app(UserPreferenceService::class)->saveNotificationPreferences($user, [$key => false]);

        $this->actingAs($user)
            ->patchJson(route('profile.notifications.silence'), ['event' => 'new_device_login'])
            ->assertOk();

        $service->forget($user);
        $this->assertFalse($service->enabled($user->fresh(), $key));
    }

    public function test_guest_cannot_call_endpoint(): void
    {
        $this->patchJson(route('profile.notifications.silence'), ['event' => 'new_device_login'])
            ->assertUnauthorized();
    }
}
