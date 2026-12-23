<?php

namespace Tests\Feature\Grid;

use App\Models\User;
use App\Support\Grid\PrintDefaults;
use App\Support\WorkspaceShell;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class GridPrintDialogTest extends TestCase
{
    use RefreshDatabase;

    private function listPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Purchase Requisitions',
            'paper' => 'a4',
            'orientation' => 'portrait',
            'header_text' => 'Weekly review',
            'lines' => true,
            'columns' => [
                ['label' => 'PR Number', 'align' => 'left'],
                ['label' => 'Amount', 'align' => 'right'],
            ],
            'rows' => [
                ['REQ/05/2026/001', '1,250.00'],
                ['<script>alert(1)</script>', "2,500.00\nIDR"],
            ],
        ], $overrides);
    }

    public function test_list_report_returns_a_private_pdf_for_any_signed_in_role(): void
    {
        foreach (['purchasing', 'finance', 'supplier'] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $response = $this->actingAs($user)->postJson(route('print-preview.list-report'), $this->listPayload());

            $response->assertOk();
            $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringStartsWith('%PDF-', $response->getContent());
        }
    }

    public function test_list_report_rejects_guests_and_invalid_payloads(): void
    {
        $this->postJson(route('print-preview.list-report'), $this->listPayload())->assertUnauthorized();

        $user = User::factory()->create(['role' => 'purchasing']);
        $this->actingAs($user)->postJson(route('print-preview.list-report'), $this->listPayload(['paper' => 'a0']))
            ->assertUnprocessable()->assertJsonValidationErrors('paper');
        $this->actingAs($user)->postJson(route('print-preview.list-report'), $this->listPayload(['rows' => []]))
            ->assertUnprocessable()->assertJsonValidationErrors('rows');
        $this->actingAs($user)->postJson(route('print-preview.list-report'), $this->listPayload([
            'rows' => array_fill(0, 501, ['a', 'b']),
        ]))->assertUnprocessable()->assertJsonValidationErrors('rows');
    }

    public function test_preview_page_renders_the_hand_off_marker_and_rejects_malformed_jobs(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);
        $job = str_repeat('ab12', 8);

        $this->actingAs($user)->get(route('print-preview.show', ['printJob' => $job, 'title' => '<b>PR</b> list']))
            ->assertOk()
            ->assertSee('data-print-preview', false)
            ->assertSee('data-print-job="'.$job.'"', false)
            ->assertSee('data-print-preview-print', false)
            ->assertSee('data-print-preview-download', false)
            ->assertDontSee('<b>PR</b>', false);

        $this->actingAs($user)->get(route('print-preview.show', ['printJob' => 'NOT-A-JOB']))->assertNotFound();
    }

    public function test_routes_are_classified_for_the_workspace_shell(): void
    {
        $this->assertSame(WorkspaceShell::CLASS_SHELL_PAGE, WorkspaceShell::classifyRoute(Route::getRoutes()->getByName('print-preview.show')));
        $this->assertSame(WorkspaceShell::CLASS_NON_SHELL_DIRECT, WorkspaceShell::classifyRoute(Route::getRoutes()->getByName('profile.print-defaults.show')));
    }

    public function test_print_defaults_round_trip_and_are_sanitized_per_user(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);
        $other = User::factory()->create(['role' => 'purchasing']);
        $key = 'purchasing.requisitions';

        $this->actingAs($user)->getJson(route('profile.print-defaults.show', ['printKey' => $key]))
            ->assertOk()->assertJson(['defaults' => null]);

        $values = [
            'device' => 'download', 'print_as' => 'document', 'paper' => 'letter', 'orientation' => 'landscape',
            'sort_by' => 'pr_number', 'sort_direction' => 'desc', 'columns' => 'all', 'header_text' => true, 'lines' => false,
        ];
        $this->actingAs($user)->putJson(route('profile.print-defaults.update', ['printKey' => $key]), $values)
            ->assertOk()->assertJson(['defaults' => $values]);
        $this->actingAs($user)->putJson(route('profile.print-defaults.update', ['printKey' => $key]), [...$values, 'device' => 'printer'])
            ->assertUnprocessable()->assertJsonValidationErrors('device');

        $this->actingAs($user)->getJson(route('profile.print-defaults.show', ['printKey' => $key]))->assertJson(['defaults' => $values]);
        $this->actingAs($other)->getJson(route('profile.print-defaults.show', ['printKey' => $key]))->assertJson(['defaults' => null]);

        $this->actingAs($user)->deleteJson(route('profile.print-defaults.destroy', ['printKey' => $key]))->assertOk();
        $this->actingAs($user)->getJson(route('profile.print-defaults.show', ['printKey' => $key]))->assertJson(['defaults' => null]);
    }

    public function test_dashboard_layout_writes_keep_saved_print_defaults(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->putJson(route('profile.print-defaults.update', ['printKey' => 'admin.users']), PrintDefaults::sanitize([]))->assertOk();

        $this->actingAs($admin)->patchJson(route('profile.dashboard-layout.update'), [
            'dashboard' => ['order' => ['admin.notifications', 'admin.summary', 'admin.rates', 'admin.shortcuts'], 'hidden' => []],
        ])->assertOk();

        $stored = $admin->preference()->first()->dashboard_preferences;
        $this->assertEquals(PrintDefaults::sanitize([]), $stored[PrintDefaults::STORAGE_KEY]['admin.users'] ?? null);
    }

    public function test_csp_allows_the_preview_tab_to_frame_blob_pdfs(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);
        $policy = (string) $this->actingAs($user)->get(route('print-preview.show', ['printJob' => str_repeat('a', 32)]))
            ->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("frame-src 'self' https://challenges.cloudflare.com blob:", $policy);
        $this->assertStringContainsString("object-src 'none'", $policy);
    }
}
