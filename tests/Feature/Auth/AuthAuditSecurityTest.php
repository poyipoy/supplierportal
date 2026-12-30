<?php

namespace Tests\Feature\Auth;

use App\Events\AuthSecurityEvent;
use App\Models\AuthAuditLog;
use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

class AuthAuditSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_success_and_failure_are_audited_without_credentials(): void
    {
        $user = User::factory()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'NeverStore!ThisPassword']);
        $this->post('/login', ['email' => $user->email, 'password' => 'password']);

        $this->assertDatabaseHas('auth_audit_logs', ['user_id' => $user->id, 'event' => 'login_success']);
        $this->assertDatabaseHas('auth_audit_logs', ['email_attempted' => $user->email, 'event' => 'login_failed']);
        $serialized = AuthAuditLog::query()->get()->toJson();
        $this->assertStringNotContainsString('NeverStore!ThisPassword', $serialized);
        $this->assertStringNotContainsString('password', strtolower($serialized));
    }

    public function test_login_success_is_not_written_until_mfa_challenge_completes(): void
    {
        $twoFactor = app(TwoFactorService::class);
        $secret = $twoFactor->authenticator()->generateSecretKey(32);
        $user = User::factory()->create();
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
        ])->saveQuietly();

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->assertDatabaseMissing('auth_audit_logs', ['user_id' => $user->id, 'event' => 'login_success']);

        $this->post('/two-factor-challenge', ['code' => $twoFactor->authenticator()->getCurrentOtp($secret)]);
        $this->assertSame(1, AuthAuditLog::query()->where('user_id', $user->id)->where('event', 'login_success')->count());
    }

    public function test_security_event_metadata_is_strictly_whitelisted(): void
    {
        $user = User::factory()->create();

        event(new AuthSecurityEvent('mfa_enabled', $user, metadata: [
            'reason' => 'user_setup',
            'secret' => 'DO-NOT-STORE',
            'otp' => '123456',
            'turnstile_token' => 'token-value',
        ]));

        $log = AuthAuditLog::query()->where('event', 'mfa_enabled')->firstOrFail();
        $this->assertSame(['reason' => 'user_setup'], $log->metadata);
        $this->assertStringNotContainsString('DO-NOT-STORE', $log->toJson());
        $this->assertStringNotContainsString('123456', $log->toJson());
        $this->assertStringNotContainsString('token-value', $log->toJson());
    }

    public function test_auth_audit_pages_are_admin_only(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('admin.auth-audit-logs.index'))->assertOk();
        $this->actingAs($admin)->getJson(route('admin.auth-audit-logs.grid-data'))->assertOk();

        foreach (['purchasing', 'supplier', 'qc'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->get(route('admin.auth-audit-logs.index'))->assertForbidden();
            $this->actingAs($user)->getJson(route('admin.auth-audit-logs.grid-data'))->assertForbidden();
        }
    }

    public function test_admin_data_endpoint_escapes_untrusted_output(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        AuthAuditLog::query()->create([
            'user_id' => $admin->id,
            'email_attempted' => $admin->email,
            'event' => 'login_success',
            'user_agent' => '<script>alert(1)</script>',
            'metadata' => ['reason' => '<img src=x onerror=alert(1)>'],
        ]);

        $response = $this->actingAs($admin)->getJson(route('admin.auth-audit-logs.grid-data', [
            'page' => 1,
            'per_page' => 10,
        ]));

        $response->assertOk();
        $encoded = $response->getContent();
        $this->assertStringNotContainsString('<script>', $encoded);
        $this->assertStringNotContainsString('<img', $encoded);
        $this->assertSame('text', $response->json('data.0.cells.user_agent.type'));
        $this->assertSame('text', $response->json('data.0.cells.metadata.type'));
    }

    public function test_literal_auth_event_names_are_in_the_admin_catalog(): void
    {
        $names = [];
        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            $source = $file->getContents();
            if (! str_contains($source, 'AuthSecurityEvent')) {
                continue;
            }

            $pattern = $file->getFilename() === 'LogAuthenticationEvent.php'
                ? '/->logger->write\(\s*[\'"]([a-z0-9_]+)[\'"]/'
                : '/new\s+AuthSecurityEvent\(\s*(?:event:\s*)?[\'"]([a-z0-9_]+)[\'"]/';
            preg_match_all($pattern, $source, $matches);
            foreach ($matches[1] as $name) {
                $names[$name] = $file->getRelativePathname();
            }
        }

        $this->assertArrayHasKey('login_success', $names);
        $this->assertArrayHasKey('session_reconnected', $names);
        $this->assertSame([], array_diff_key($names, array_flip(AuthAuditLog::EVENTS)));
    }

    public function test_admin_can_filter_events_emitted_for_registration_sessions_and_supplier_scopes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $events = [
            'registration_access_failed',
            'registration_access_succeeded',
            'registration_reapply_proof_failed',
            'session_reconnected',
            'supplier_scopes_changed',
        ];

        foreach ($events as $event) {
            event(new AuthSecurityEvent($event));
        }

        $this->actingAs($admin);
        foreach ($events as $event) {
            $this->getJson(route('admin.auth-audit-logs.grid-data', ['event' => $event]))
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.cells.event.raw', $event)
                ->assertJsonPath('data.0.cells.event.label', __("security.audit_events.{$event}"));
        }
    }

    public function test_audit_event_codes_render_localized_labels_without_changing_machine_values(): void
    {
        foreach (['en', 'id'] as $locale) {
            $admin = User::factory()->create(['role' => 'admin']);
            $admin->preference()->create(array_replace(config('user_preferences.defaults'), ['locale' => $locale]));

            $events = [...AuthAuditLog::EVENTS, 'unknown_legacy_event'];
            foreach ($events as $event) {
                AuthAuditLog::query()->create([
                    'user_id' => $admin->id,
                    'event' => $event,
                ]);
            }

            $page = $this->actingAs($admin)->get(route('admin.auth-audit-logs.index'));
            $page->assertOk();

            preg_match('/<script[^>]*data-adasi-grid-config[^>]*>(.*?)<\/script>/s', $page->getContent(), $configMatch);
            $gridConfig = json_decode(html_entity_decode($configMatch[1] ?? '', ENT_QUOTES | ENT_HTML5), true);
            $this->assertIsArray($gridConfig);
            $eventCol = collect($gridConfig['columns'] ?? [])->firstWhere('field', 'event');
            $this->assertIsArray($eventCol);
            $eventOptions = collect($eventCol['filterOptions'] ?? [])->pluck('label', 'value')->all();

            foreach (AuthAuditLog::EVENTS as $event) {
                $this->assertTrue(app('translator')->hasForLocale("security.audit_events.{$event}", $locale), "{$locale}: {$event}");
                $this->assertArrayHasKey($event, $eventOptions);
                $this->assertSame(__("security.audit_events.{$event}", [], $locale), $eventOptions[$event]);
            }

            $response = $this->getJson(route('admin.auth-audit-logs.grid-data', [
                'page' => 1,
                'per_page' => 50,
            ]));

            $response->assertOk();
            $rows = collect($response->json('data'))->keyBy(fn (array $row): string => (string) ($row['cells']['event']['raw'] ?? ''));
            foreach ($events as $event) {
                $this->assertSame($event, $rows[$event]['cells']['event']['raw']);
                $translationKey = in_array($event, AuthAuditLog::EVENTS, true)
                    ? "security.audit_events.{$event}"
                    : 'security.audit_events.unknown';
                $this->assertSame(__($translationKey, [], $locale), $rows[$event]['cells']['event']['label']);
            }
        }
    }

    public function test_logs_older_than_180_days_are_prunable_but_boundary_is_retained(): void
    {
        $this->travelTo(now()->startOfSecond());
        DB::table('auth_audit_logs')->insert([
            [
                'event' => 'login_success',
                'created_at' => now()->subDays(181),
            ],
            [
                'event' => 'login_failed',
                'created_at' => now()->subDays(180),
            ],
            [
                'event' => 'logout',
                'created_at' => now(),
            ],
        ]);

        (new AuthAuditLog)->prunable()->delete();

        $this->assertDatabaseMissing('auth_audit_logs', ['event' => 'login_success']);
        $this->assertDatabaseHas('auth_audit_logs', ['event' => 'login_failed']);
        $this->assertDatabaseHas('auth_audit_logs', ['event' => 'logout']);
    }
}
