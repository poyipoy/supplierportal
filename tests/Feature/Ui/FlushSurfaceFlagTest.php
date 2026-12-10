<?php

namespace Tests\Feature\Ui;

use App\Models\User;
use App\Support\Ui\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Infor LN flush session surface: one flag, set on <html data-surface> by layouts.app only.
 * Auth, guest, error and public-document layouts never carry it, so they keep the card surface.
 */
class FlushSurfaceFlagTest extends TestCase
{
    use RefreshDatabase;

    public function test_surface_helper_follows_the_flag(): void
    {
        config(['ui.flush_layout.enabled' => true]);
        $this->assertTrue(Surface::flush());
        $this->assertSame('flush', Surface::attribute());

        config(['ui.flush_layout.enabled' => false]);
        $this->assertFalse(Surface::flush());
        $this->assertSame('card', Surface::attribute());
    }

    public function test_app_layout_sets_the_surface_attribute_per_flag(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => 'ACTIVE']);

        config(['ui.flush_layout.enabled' => true]);
        $this->actingAs($user)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('data-surface="flush"', false);

        config(['ui.flush_layout.enabled' => false]);
        $this->actingAs($user)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('data-surface="card"', false)
            ->assertDontSee('data-surface="flush"', false);
    }

    public function test_auth_and_error_pages_never_get_the_surface_attribute(): void
    {
        config(['ui.flush_layout.enabled' => true]);

        $this->get('/login')->assertOk()->assertDontSee('data-surface=', false);
        $this->get('/this-page-does-not-exist-'.uniqid())->assertNotFound()->assertDontSee('data-surface=', false);
    }
}
