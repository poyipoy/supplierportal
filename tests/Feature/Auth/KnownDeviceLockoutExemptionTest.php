<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Auth\LoginRateLimiter;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Anyone can fill the per-email limiter by failing from many addresses. The owner of the
 * account still gets in from a browser that has signed in to it before; nobody else does.
 */
class KnownDeviceLockoutExemptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_the_owner_signs_in_from_a_known_device_while_the_address_is_locked(): void
    {
        $owner = User::factory()->create();
        $device = $this->registerDevice($owner);
        $this->lockEmail($owner->email);

        $this->signIn($owner->email, 'password', '203.0.113.10')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Limit', 5);
        $this->assertGuest();
        $lockouts = DB::table('auth_audit_logs')->where('event', 'lockout')->count();

        $this->signIn($owner->email, 'password', '203.0.113.11', $device)
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($owner);

        // The sign-in clears the counters as before, and is not reported as another lockout.
        $attempts = app(LoginRateLimiter::class)
            ->attempts(Request::create('/login', 'POST', server: ['REMOTE_ADDR' => '203.0.113.11']), $owner->email);
        $this->assertSame(0, $attempts['email']);
        $this->assertSame(0, $attempts['combination']);
        $this->assertSame($lockouts, DB::table('auth_audit_logs')->where('event', 'lockout')->count());
    }

    public function test_a_wrong_password_on_a_known_device_keeps_the_email_counter_full(): void
    {
        $owner = User::factory()->create();
        $device = $this->registerDevice($owner);
        $this->lockEmail($owner->email);

        $this->signIn($owner->email, 'incorrect', '203.0.113.12', $device)
            ->assertSessionHasErrors(['email' => __('auth.failed')]);
        $this->assertGuest();

        $this->signIn($owner->email, 'password', '203.0.113.13')->assertTooManyRequests();
    }

    public function test_foreign_revoked_and_malformed_devices_stay_blocked(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $revoked = $this->registerDevice($owner);
        DB::table('auth_known_devices')->where('device_hash', hash('sha256', $revoked))->delete();
        $registered = $this->registerDevice($owner);
        $this->lockEmail($owner->email);

        foreach ([
            'another account' => $this->registerDevice($stranger),
            'revoked' => $revoked,
            'never registered' => bin2hex(random_bytes(32)),
            'the stored hash instead of the token' => hash('sha256', $registered),
            'upper case' => strtoupper($registered),
            'one character short' => substr($registered, 1),
            'trailing newline' => $registered."\n",
        ] as $case => $token) {
            $response = $this->signIn($owner->email, 'password', '203.0.113.14', $token);
            $this->assertSame(429, $response->getStatusCode(), $case);
            $this->assertGuest();
        }
    }

    public function test_an_account_that_may_not_sign_in_gets_no_exemption(): void
    {
        foreach ([
            ['is_active' => false],
            ['account_status' => User::ACCOUNT_STATUS_PENDING],
        ] as $state) {
            $owner = User::factory()->create($state);
            $device = $this->registerDevice($owner);
            $this->lockEmail($owner->email);

            $this->signIn($owner->email, 'password', '203.0.113.15', $device)->assertTooManyRequests();
            $this->assertGuest();
        }
    }

    public function test_the_email_and_ip_limiter_still_blocks_a_known_device(): void
    {
        $owner = User::factory()->create();
        $device = $this->registerDevice($owner);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->signIn($owner->email, 'incorrect', '203.0.113.16', $device)->assertSessionHasErrors('email');
        }

        $this->signIn($owner->email, 'password', '203.0.113.16', $device)->assertTooManyRequests();
        $this->assertGuest();
    }

    public function test_network_limits_still_block_a_known_device(): void
    {
        $limits = [
            'ip' => ['203.0.113.17', ['auth_security.login.ip.attempts' => 3]],
            'subnet' => ['203.0.114.17', ['auth_security.login.subnet.attempts' => 3]],
            'spraying' => ['203.0.115.17', ['auth_security.login.distinct_email.block_threshold' => 3]],
        ];

        foreach ($limits as $limit => [$ip, $settings]) {
            config()->set([
                'auth_security.login.ip.attempts' => 30,
                'auth_security.login.subnet.attempts' => 50,
                'auth_security.login.distinct_email.block_threshold' => 15,
                ...$settings,
            ]);
            $owner = User::factory()->create();
            $device = $this->registerDevice($owner);
            $this->lockEmail($owner->email);

            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $this->signIn("{$limit}{$attempt}@example.test", 'incorrect', $ip)->assertSessionHasErrors('email');
            }

            $response = $this->signIn($owner->email, 'password', $ip, $device);
            $this->assertSame(429, $response->getStatusCode(), $limit);
            $this->assertGuest();
        }
    }

    public function test_a_stolen_device_cookie_runs_out_of_guesses_even_across_addresses(): void
    {
        $owner = User::factory()->create();
        $device = $this->registerDevice($owner);
        $this->lockEmail($owner->email);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->signIn($owner->email, 'incorrect', "203.0.{$attempt}.18", $device)
                ->assertSessionHasErrors('email');
        }

        $this->signIn($owner->email, 'password', '203.0.113.18', $device)
            ->assertTooManyRequests()
            ->assertHeader('X-RateLimit-Limit', 5);
        $this->assertGuest();
    }

    public function test_a_successful_sign_in_gives_the_device_its_guesses_back(): void
    {
        $owner = User::factory()->create();
        $device = $this->registerDevice($owner);

        // Three exempt attempts per round: without a reset the second round would hit the limit.
        for ($round = 1; $round <= 2; $round++) {
            $this->lockEmail($owner->email);
            $this->signIn($owner->email, 'incorrect', "203.0.{$round}.19", $device)->assertSessionHasErrors('email');
            $this->signIn($owner->email, 'incorrect', "203.0.{$round}.19", $device)->assertSessionHasErrors('email');
            $this->signIn($owner->email, 'password', "203.0.{$round}.19", $device)
                ->assertRedirect(route('dashboard', absolute: false));
        }
    }

    public function test_the_device_token_is_read_only_from_its_encrypted_cookie(): void
    {
        $owner = User::factory()->create();
        $device = $this->registerDevice($owner);
        $name = $this->deviceCookieName();
        $this->lockEmail($owner->email);

        $this->asFreshBrowser()
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
            ->withHeaders([$name => $device, 'X-Known-Device' => $device])
            ->post("/login?{$name}={$device}", [
                'email' => $owner->email,
                'password' => 'password',
                $name => $device,
                'device_hash' => hash('sha256', $device),
            ])->assertTooManyRequests();
        $this->flushHeaders();

        $this->asFreshBrowser()
            ->withUnencryptedCookie($name, $device)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
            ->post('/login', ['email' => $owner->email, 'password' => 'password'])
            ->assertTooManyRequests();
        $this->assertGuest();
    }

    public function test_a_locked_address_answers_the_same_for_every_account_and_foreign_device(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $strangerDevice = $this->registerDevice(User::factory()->create());
        $this->lockEmail($owner->email);
        $this->lockEmail('nobody@example.test');

        $answers = [];
        foreach ([$owner->email, 'nobody@example.test'] as $email) {
            foreach ([null, $strangerDevice, 'malformed'] as $token) {
                $response = $this->signIn($email, 'password', '203.0.113.21', $token, json: true);
                $this->assertSame(429, $response->getStatusCode());
                $answers[] = json_encode([
                    $response->getContent(),
                    $response->headers->get('Retry-After'),
                    $response->headers->get('X-RateLimit-Limit'),
                    $response->headers->get('X-RateLimit-Remaining'),
                    $response->headers->get('X-RateLimit-Reset'),
                ]);
            }
        }

        $this->assertCount(6, $answers);
        $this->assertCount(1, array_unique($answers), implode("\n", $answers));
    }

    public function test_two_factor_is_still_required_after_the_exemption(): void
    {
        $owner = User::factory()->create();
        $owner->forceFill([
            'two_factor_secret' => app(TwoFactorService::class)->authenticator()->generateSecretKey(32),
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
            'two_factor_last_used_step' => null,
        ])->saveQuietly();
        $device = $this->registerDevice($owner);
        $this->lockEmail($owner->email);

        $this->signIn($owner->email, 'password', '203.0.113.22', $device)
            ->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();
    }

    public function test_the_registration_status_sign_in_has_no_exemption(): void
    {
        $owner = User::factory()->create();
        $device = $this->registerDevice($owner);
        $this->lockEmail($owner->email);

        $this->asFreshBrowser()
            ->withCookie($this->deviceCookieName(), $device)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.23'])
            ->post(route('supplier.registration.access.credentials'), [
                'email' => $owner->email,
                'password' => 'password',
            ])->assertTooManyRequests();
    }

    /** Fail five times, each from a different network and without any cookie. */
    private function lockEmail(string $email): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->signIn($email, 'incorrect', "198.51.{$attempt}.10")->assertSessionHasErrors('email');
        }
    }

    private function signIn(
        string $email,
        string $password,
        string $ip,
        ?string $deviceToken = null,
        bool $json = false,
    ): TestResponse {
        $this->asFreshBrowser()->withServerVariables(['REMOTE_ADDR' => $ip]);

        if ($deviceToken !== null) {
            $this->withCookie($this->deviceCookieName(), $deviceToken);
        }

        $credentials = ['email' => $email, 'password' => $password];

        return $json
            ? $this->withCredentials()->postJson('/login', $credentials)
            : $this->post('/login', $credentials);
    }

    /** Store a device the way a past sign-in does and return the cookie token. */
    private function registerDevice(User $user): string
    {
        $token = bin2hex(random_bytes(32));
        DB::table('auth_known_devices')->insert([
            'user_id' => $user->id,
            'device_hash' => hash('sha256', $token),
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        return $token;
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
