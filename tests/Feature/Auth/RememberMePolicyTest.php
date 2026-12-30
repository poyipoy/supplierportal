<?php

namespace Tests\Feature\Auth;

use App\Models\AuthAuditLog;
use App\Models\AuthRememberToken;
use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Remember Me lasts 30 days, works only in the browser that signed in, and is never given
 * to admin or finance accounts.
 */
class RememberMePolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_a_supplier_is_remembered_for_thirty_days_in_the_browser_that_signed_in(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $login = $this->signIn($user);
        $expiry = now()->addDays(30)->getTimestamp();

        $this->assertSame($expiry, $login->getCookie($this->recallerName())->getExpiresTime());
        $token = AuthRememberToken::query()->where('user_id', $user->id)->sole();
        $this->assertSame($expiry, $token->expires_at->getTimestamp());

        $this->travel(29)->days();
        $this->browser($login)->get(route('profile.edit'))->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_tokens_issued_under_the_old_lifetime_also_stop_after_thirty_days(): void
    {
        $user = User::factory()->create();
        $login = $this->signIn($user);
        AuthRememberToken::query()->where('user_id', $user->id)->update(['expires_at' => now()->addDays(400)]);

        $this->travel(31)->days();

        $this->browser($login)->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    #[DataProvider('lifetimes')]
    public function test_the_lifetime_stays_within_sane_bounds(int $configured, int $expectedMinutes): void
    {
        config()->set('auth_security.remember.lifetime_minutes', $configured);
        $this->freezeTime();

        $login = $this->signIn(User::factory()->create());

        $this->assertSame(
            now()->addMinutes($expectedMinutes)->getTimestamp(),
            $login->getCookie($this->recallerName())->getExpiresTime(),
        );
    }

    /** @return array<string, array{int, int}> */
    public static function lifetimes(): array
    {
        return [
            'a normal value' => [1440, 1440],
            'zero' => [0, 60],
            'negative' => [-10, 60],
            'longer than the old 400 days' => [5_000_000, 576_000],
        ];
    }

    public function test_recall_needs_the_device_that_received_the_token(): void
    {
        $user = User::factory()->create();
        $login = $this->signIn($user, '198.51.100.61');
        $otherDevice = (string) $this->signIn($user, '198.51.100.62')->getCookie($this->deviceCookieName())->getValue();

        foreach ([
            'no device cookie' => null,
            'another registered device of the same user' => $otherDevice,
            'malformed device cookie' => 'not-a-device-token',
        ] as $case => $device) {
            $this->asFreshBrowser()->withCookie($this->recallerName(), $this->recaller($login));
            if ($device !== null) {
                $this->withCookie($this->deviceCookieName(), $device);
            }

            $response = $this->get(route('profile.edit'));
            $this->assertTrue($response->isRedirect(route('login')), $case);
            $response->assertCookieExpired($this->recallerName());
            $this->assertGuest();
        }

        $entry = AuthAuditLog::query()->where('event', 'remember_token_rejected')->sole();
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame('device_mismatch', $entry->metadata['reason']);
        $this->assertStringNotContainsString(
            explode('|', $this->recaller($login))[1],
            (string) json_encode($entry->getAttributes()),
        );

        // The token row is kept, so a replay elsewhere does not sign the real owner out.
        $this->browser($login)->get(route('profile.edit'))->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_token_without_a_device_is_refused(): void
    {
        $user = User::factory()->create();
        $login = $this->signIn($user);
        AuthRememberToken::query()->where('user_id', $user->id)->update(['device_hash' => null]);

        $this->browser($login)->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_device_hash_in_the_session_does_not_replace_the_missing_cookie(): void
    {
        $user = User::factory()->create();
        $login = $this->signIn($user);
        $deviceHash = AuthRememberToken::query()->where('user_id', $user->id)->sole()->device_hash;

        $this->asFreshBrowser()
            ->withSession(['auth_security.device_hash' => $deviceHash])
            ->withCookie($this->recallerName(), $this->recaller($login))
            ->get(route('profile.edit'))
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /** @param array<string, string> $headers */
    #[DataProvider('waysToSubmitTheLoginForm')]
    public function test_a_remembered_sign_in_is_audited_once(array $headers): void
    {
        $user = User::factory()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => '1'], $headers)
            ->assertCookie($this->recallerName());

        $entry = AuthAuditLog::query()->where('user_id', $user->id)->where('event', 'login_success')->sole();
        $this->assertTrue($entry->metadata['remember']);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function waysToSubmitTheLoginForm(): array
    {
        return [
            'without JavaScript' => [[]],
            'with the login page script' => [[
                'Accept' => 'application/json',
                'X-Requested-With' => 'XMLHttpRequest',
                'X-Auth-Splash-Client' => '1',
            ]],
        ];
    }

    #[DataProvider('rolesWithoutRememberMe')]
    public function test_admin_and_finance_sign_in_without_being_remembered(string $role): void
    {
        $user = User::factory()->create(['role' => $role]);

        $this->signIn($user)->assertCookieMissing($this->recallerName());

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseMissing('auth_remember_tokens', ['user_id' => $user->id]);
        $entry = AuthAuditLog::query()->where('user_id', $user->id)->where('event', 'login_success')->sole();
        $this->assertFalse($entry->metadata['remember']);
    }

    #[DataProvider('rolesWithoutRememberMe')]
    public function test_the_two_factor_step_does_not_remember_them_either(string $role): void
    {
        $secret = app(TwoFactorService::class)->authenticator()->generateSecretKey(32);
        $user = User::factory()->create(['role' => $role]);
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
            'two_factor_last_used_step' => null,
        ])->saveQuietly();

        $this->signIn($user)->assertRedirect(route('two-factor.challenge'));
        $this->post(route('two-factor.challenge.store'), [
            'code' => app(TwoFactorService::class)->authenticator()->getCurrentOtp($secret),
        ])->assertRedirect()->assertCookieMissing($this->recallerName());

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseMissing('auth_remember_tokens', ['user_id' => $user->id]);
    }

    /** @return array<string, array{string}> */
    public static function rolesWithoutRememberMe(): array
    {
        return ['admin' => ['admin'], 'finance' => ['finance']];
    }

    public function test_a_promotion_to_finance_ends_every_remembered_sign_in(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);
        $first = $this->signIn($user, '198.51.100.63');
        $second = $this->signIn($user, '198.51.100.64');
        // Straight to the table, like a data migration: the admin screen already revokes sessions.
        User::query()->whereKey($user->id)->update(['role' => 'finance']);

        $this->browser($first)->get(route('profile.edit'))
            ->assertRedirect(route('login'))
            ->assertCookieExpired($this->recallerName());
        $this->assertGuest();
        $this->assertDatabaseMissing('auth_remember_tokens', ['user_id' => $user->id]);
        $entry = AuthAuditLog::query()->where('event', 'remember_token_rejected')->sole();
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame('role_not_allowed', $entry->metadata['reason']);

        // Moving back later does not bring the old tokens back to life.
        User::query()->whereKey($user->id)->update(['role' => 'purchasing']);
        foreach ([$first, $second] as $login) {
            $this->browser($login)->get(route('profile.edit'))->assertRedirect(route('login'));
            $this->assertGuest();
        }
    }

    #[DataProvider('rolesOnPasswordChange')]
    public function test_a_password_change_renews_the_token_only_for_allowed_roles(string $role, bool $remembered): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);
        $login = $this->signIn($user);
        User::query()->whereKey($user->id)->update(['role' => $role]);

        Auth::forgetGuards();
        $sessionCookie = (string) config('session.cookie');
        $response = $this
            ->withCookie($sessionCookie, (string) $login->getCookie($sessionCookie)->getValue())
            ->withCookie($this->recallerName(), $this->recaller($login))
            ->withCookie($this->deviceCookieName(), (string) $login->getCookie($this->deviceCookieName())->getValue())
            ->from('/profile/security')
            ->put('/password', [
                'current_password' => 'password',
                'password' => 'An0ther!StrongPassword',
                'password_confirmation' => 'An0ther!StrongPassword',
            ])->assertSessionHasNoErrors();

        $this->assertSame(
            $remembered ? 1 : 0,
            AuthRememberToken::query()->where('user_id', $user->id)->count(),
        );
        $remembered
            ? $response->assertCookieNotExpired($this->recallerName())
            : $response->assertCookieExpired($this->recallerName());
    }

    /** @return array<string, array{string, bool}> */
    public static function rolesOnPasswordChange(): array
    {
        return [
            'purchasing keeps it' => ['purchasing', true],
            'finance loses it' => ['finance', false],
        ];
    }

    private function signIn(User $user, string $ip = '198.51.100.60'): TestResponse
    {
        return $this->asFreshBrowser()
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => '1'])
            ->assertRedirect();
    }

    /** The same browser some time later: no session any more, only its long-lived cookies. */
    private function browser(TestResponse $login): static
    {
        return $this->asFreshBrowser()
            ->withCookie($this->recallerName(), $this->recaller($login))
            ->withCookie($this->deviceCookieName(), (string) $login->getCookie($this->deviceCookieName())->getValue());
    }

    private function recaller(TestResponse $login): string
    {
        return (string) $login->getCookie($this->recallerName())->getValue();
    }

    private function recallerName(): string
    {
        return Auth::guard('web')->getRecallerName();
    }

    private function deviceCookieName(): string
    {
        return (string) config('auth_security.known_device.cookie_name');
    }

    private function asFreshBrowser(): static
    {
        Auth::forgetGuards();
        $this->flushSession();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];

        return $this;
    }
}
