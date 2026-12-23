<?php

namespace Tests\Feature;

use App\Models\AuthAuditLog;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Js;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class ProfileSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_view_security(): void
    {
        $this->get('/profile/security')->assertRedirect(route('login'));
    }

    public function test_all_account_roles_can_view_security_without_creating_preferences(): void
    {
        foreach (['admin', 'purchasing', 'supplier', 'qc', 'accounting', 'finance', 'ga'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->get(route('profile.security'))
                ->assertOk()
                ->assertViewIs('profile.security')
                ->assertViewHas('user', fn (User $current) => $current->is($user));

            $this->assertDatabaseMissing('user_preferences', ['user_id' => $user->id]);
        }
    }

    public function test_security_route_is_current_user_only_and_not_stored(): void
    {
        $route = app('router')->getRoutes()->getByName('profile.security');
        $this->assertNotNull($route);
        $this->assertSame('profile/security', $route->uri());
        $this->assertContains('auth', $route->gatherMiddleware());
        $this->assertContains('no-store', $route->gatherMiddleware());
        $this->assertSame([], $route->parameterNames());

        $response = $this->actingAs(User::factory()->create())->get(route('profile.security'))->assertOk();
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_security_renders_existing_controls_without_identity_or_deletion_forms(): void
    {
        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('profile.security'))->assertOk();
        $xpath = $this->xpath($response->getContent());
        $this->assertCount(1, $xpath->query('//h1'));
        $this->assertSame('Security', trim($xpath->query('//h1')->item(0)->textContent));

        foreach (['password.update', 'profile.two-factor.start', 'profile.logout-other-devices'] as $routeName) {
            $this->assertCount(1, $xpath->query('//form[@action="'.route($routeName).'"]'));
        }
        $this->assertCount(0, $xpath->query('//form[@action="'.route('profile.update').'"]'));
        $this->assertCount(0, $xpath->query('//*[@id="profile-security-title" or @id="profile-danger-title" or @id="confirmUserDeletionModal"]'));
        $response->assertDontSeeText('Delete Account')->assertDontSeeText('Danger Zone');

        $destination = $xpath->query('//*[@id="active-sessions"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $destination);
        $this->assertSame('-1', $destination->getAttribute('tabindex'));
        $label = $destination->getAttribute('aria-labelledby');
        $this->assertNotSame('', $label);
        $this->assertCount(1, $xpath->query('//*[@id="'.$label.'"]'));
    }

    public function test_password_fields_have_labels_autocomplete_and_no_values(): void
    {
        $response = $this->actingAs(User::factory()->create())->get(route('profile.security'))->assertOk();
        $xpath = $this->xpath($response->getContent());
        foreach (['current_password' => 'current-password', 'password' => 'new-password', 'password_confirmation' => 'new-password'] as $name => $autocomplete) {
            $field = $xpath->query('//form[@action="'.route('password.update').'"]//input[@name="'.$name.'"]')->item(0);
            $this->assertInstanceOf(DOMElement::class, $field);
            $this->assertSame('password', $field->getAttribute('type'));
            $this->assertSame($autocomplete, $field->getAttribute('autocomplete'));
            $this->assertSame('', $field->getAttribute('value'));
            $this->assertCount(1, $xpath->query('//label[@for="'.$field->getAttribute('id').'"]'));
            foreach (preg_split('/\s+/', trim($field->getAttribute('aria-describedby'))) as $id) {
                if ($id !== '') {
                    $this->assertCount(1, $xpath->query('//*[@id="'.$id.'"]'));
                }
            }
        }
    }

    public function test_security_does_not_change_existing_preferences(): void
    {
        $user = User::factory()->create();
        $preference = $user->preference()->create([
            'theme' => 'dark',
            'density' => 'compact',
            'sidebar_state' => 'expanded',
            'page_size' => 50,
            'quick_access' => [],
        ]);
        $before = $preference->fresh()->getRawOriginal();

        $this->actingAs($user)->get(route('profile.security'))->assertOk();

        $this->assertSame($before, $preference->fresh()->getRawOriginal());
    }

    public function test_profile_exposes_only_fixed_legacy_active_sessions_bridge_and_security_link(): void
    {
        $response = $this->actingAs(User::factory()->create())->get(route('profile.edit'))->assertOk();
        $response->assertSee((string) Js::from(route('profile.security').'#active-sessions'), false)
            ->assertDontSee('profile-security-title', false);
        $xpath = $this->xpath($response->getContent());
        $this->assertGreaterThanOrEqual(1, $xpath->query('//a[@href="'.route('profile.security').'"]')->count());
        $this->assertCount(0, $xpath->query('//*[@id="active-sessions"]'));
    }

    public function test_security_validation_errors_are_associated_with_fields_and_secrets_are_not_repopulated(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_recovery_codes' => ['PRIVATE-RECOVERY-CODE'],
            'two_factor_confirmed_at' => now(),
        ])->saveQuietly();
        $errors = (new ViewErrorBag)
            ->put('updatePassword', new MessageBag(['current_password' => 'Current password is incorrect.', 'password' => 'Password confirmation does not match.']))
            ->put('logoutOtherDevices', new MessageBag(['password' => 'Password is incorrect.']))
            ->put('regenerateRecoveryCodes', new MessageBag(['code' => 'The regeneration code is invalid.']))
            ->put('disableTwoFactor', new MessageBag(['code' => 'The authentication code is invalid.']));
        $response = $this->actingAs($user)->withSession([
            'errors' => $errors,
            '_old_input' => ['current_password' => 'PRIVATE-OLD-PASSWORD', 'password' => 'PRIVATE-NEW-PASSWORD', 'password_confirmation' => 'PRIVATE-NEW-PASSWORD', 'code' => 'PRIVATE-CODE'],
        ])->get(route('profile.security'))->assertOk();
        $response->assertDontSee('PRIVATE-OLD-PASSWORD', false)->assertDontSee('PRIVATE-NEW-PASSWORD', false)
            ->assertDontSee('PRIVATE-CODE', false)->assertDontSee('PRIVATE-RECOVERY-CODE', false)
            ->assertDontSee('JBSWY3DPEHPK3PXP', false);
        $xpath = $this->xpath($response->getContent());
        foreach ([
            'update_password_current_password' => 'update_password_current_password_error',
            'update_password_password' => 'update_password_password_error',
            'update_password_password_confirmation' => 'update_password_password_error',
            'regenerate_recovery_codes_code' => 'regenerate_recovery_codes_code_error',
            'disable_two_factor_code' => 'disable_two_factor_code_error',
            'logout_other_devices_password' => 'logout_other_devices_password_error',
        ] as $fieldId => $errorId) {
            $field = $xpath->query('//input[@id="'.$fieldId.'"]')->item(0);
            $this->assertInstanceOf(DOMElement::class, $field);
            $this->assertSame('true', $field->getAttribute('aria-invalid'));
            $this->assertSame('', $field->getAttribute('value'));
            $this->assertCount(1, $xpath->query('//label[@for="'.$fieldId.'"]'));
            $descriptionIds = preg_split('/\s+/', trim($field->getAttribute('aria-describedby')));
            $this->assertContains($errorId, $descriptionIds);
            foreach ($descriptionIds as $id) {
                $this->assertCount(1, $xpath->query('//*[@id="'.$id.'"]'));
            }
            $this->assertCount(1, $xpath->query('//*[@id="'.$errorId.'" and @role="alert"]'));
        }
    }

    public function test_two_factor_error_bags_are_isolated_and_device_revoked_status_is_mapped(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_recovery_codes' => ['ABCD-EFGH-IJKL'],
            'two_factor_confirmed_at' => now(),
        ])->saveQuietly();

        $onlyDisableError = (new ViewErrorBag)
            ->put('disableTwoFactor', new MessageBag(['code' => 'Disable code invalid.']));

        $response = $this->actingAs($user)
            ->withSession(['errors' => $onlyDisableError, 'status' => 'device-revoked'])
            ->get(route('profile.security'))
            ->assertOk();

        $xpath = $this->xpath($response->getContent());
        $this->assertSame('false', $xpath->query('//input[@id="regenerate_recovery_codes_code"]')->item(0)->getAttribute('aria-invalid'));
        $this->assertSame('true', $xpath->query('//input[@id="disable_two_factor_code"]')->item(0)->getAttribute('aria-invalid'));
        $response->assertSee(__('security.device_revoked'), false);
        $response->assertDontSee('data-message="device-revoked"', false);
    }

    public function test_security_renders_posture_recovery_count_and_strictly_scoped_recent_activity(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);
        $user->forceFill([
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_recovery_codes' => ['CODE-1111', 'CODE-2222', 'CODE-3333'],
            'two_factor_confirmed_at' => now(),
        ])->saveQuietly();
        $otherUser = User::factory()->create(['role' => 'purchasing']);

        AuthAuditLog::create([
            'user_id' => $user->id,
            'event' => 'login_success',
            'ip_address' => '198.51.100.11',
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/126.0',
            'email_attempted' => 'SECRET-EMAIL-ATTEMPT@example.test',
            'metadata' => ['internal_flag' => 'DO-NOT-EXPOSE-META'],
        ]);
        AuthAuditLog::create([
            'user_id' => $user->id,
            'event' => 'password_changed',
            'ip_address' => '198.51.100.12',
            'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X) Safari/17.0',
        ]);
        // Admin-only event must never leak to self-service Security Activity
        AuthAuditLog::create([
            'user_id' => $user->id,
            'event' => 'global_login_anomaly_detected',
            'ip_address' => '198.51.100.99',
            'user_agent' => 'AnomalyBot/1.0',
        ]);
        // Another user's event must never appear
        AuthAuditLog::create([
            'user_id' => $otherUser->id,
            'event' => 'login_success',
            'ip_address' => '203.0.113.77',
            'user_agent' => 'OtherUserBrowser/1.0',
        ]);

        $response = $this->actingAs($user)->get(route('profile.security'))->assertOk();
        $response->assertSee('aria-label="'.__('security.posture_label').'"', false)
            ->assertSeeText(__('security.recovery_codes_remaining', ['count' => 3]))
            ->assertSeeText(__('security.audit_events.login_success'))
            ->assertSeeText(__('security.audit_events.password_changed'))
            ->assertSeeText('198.51.100.11')
            ->assertSeeText('198.51.100.12')
            ->assertDontSee('198.51.100.99', false)
            ->assertDontSee('203.0.113.77', false)
            ->assertDontSee('global_login_anomaly_detected', false)
            ->assertDontSee('SECRET-EMAIL-ATTEMPT@example.test', false)
            ->assertDontSee('DO-NOT-EXPOSE-META', false);

        $xpath = $this->xpath($response->getContent());
        $this->assertCount(1, $xpath->query('//*[@id="security-activity"]'));
        $this->assertCount(1, $xpath->query('//*[@data-security-password-form]'));
        $this->assertCount(1, $xpath->query('//*[@data-password-checklist]'));
    }

    public function test_recovery_codes_view_includes_copy_and_download_actions(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $html = view('profile.two-factor-recovery-codes', [
            'codes' => ['AAAA-BBBB-CCCC', 'DDDD-EEEE-FFFF'],
            'errors' => new ViewErrorBag,
        ])->render();

        $this->assertStringContainsString('id="copyRecoveryCodes"', $html);
        $this->assertStringContainsString('id="downloadRecoveryCodes"', $html);
        $this->assertStringContainsString('adasi-recovery-codes.txt', $html);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }
}
