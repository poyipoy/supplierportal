<?php

namespace Tests\Feature\Auth;

use App\Http\Requests\Auth\LoginRequest;
use App\Models\AuthAuditLog;
use App\Models\User;
use App\Services\Auth\LoginRateLimiter;
use Carbon\CarbonInterval;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Sign-in defences that work without Turnstile: the per-address password-spraying block,
 * the global counter that only raises an alarm, the counting of parallel sign-ins, the tarpit
 * counter and the decoy field.
 */
class LoginAbuseDefenseTest extends TestCase
{
    use RefreshDatabase;

    public function test_spraying_accounts_from_one_address_is_blocked_with_the_standard_headers(): void
    {
        config()->set('auth_security.login.distinct_email.block_threshold', 4);
        Notification::fake();
        $this->freezeTime();
        $user = User::factory()->create();

        $this->sprayFrom('198.51.100.41', 4);

        $this->attemptFrom('198.51.100.41', $user->email, 'password')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', 300)
            ->assertHeader('X-RateLimit-Limit', 4)
            ->assertHeader('X-RateLimit-Remaining', 0)
            ->assertHeader('X-RateLimit-Reset', now()->addSeconds(300)->getTimestamp())
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Back to Sign In');
        $this->assertGuest();

        // Only the spraying address is refused.
        $this->attemptFrom('203.0.113.41', $user->email, 'password')
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_spraying_block_is_audited_once_without_naming_an_account(): void
    {
        config()->set('auth_security.login.distinct_email.block_threshold', 3);

        $this->sprayFrom('198.51.100.42', 3);
        $this->assertDatabaseMissing('auth_audit_logs', ['event' => 'password_spraying_blocked']);

        $this->attemptFrom('198.51.100.42', 'next-target@example.test')->assertTooManyRequests();
        $this->attemptFrom('198.51.100.42', 'other-target@example.test')->assertTooManyRequests();

        $entry = AuthAuditLog::query()->where('event', 'password_spraying_blocked')->sole();
        $this->assertNull($entry->user_id);
        $this->assertNull($entry->email_attempted);
        $this->assertSame('198.51.100.42', $entry->ip_address);
        $this->assertSame(['count' => 3], $entry->metadata);
    }

    public function test_scattered_typos_behind_one_office_address_never_add_up_to_a_block(): void
    {
        config()->set('auth_security.login.distinct_email.window_seconds', 300);
        config()->set('auth_security.login.distinct_email.block_threshold', 4);
        $this->freezeTime();

        // Never more than three different people inside any five minutes.
        for ($person = 1; $person <= 12; $person++) {
            $this->attemptFrom('198.51.100.43', "typo{$person}@example.test")->assertSessionHasErrors('email');
            $this->travel(100)->seconds();
        }
    }

    public function test_retry_after_is_the_moment_the_address_drops_below_the_threshold(): void
    {
        config()->set('auth_security.login.distinct_email.window_seconds', 300);
        config()->set('auth_security.login.distinct_email.block_threshold', 3);
        $this->freezeTime();

        foreach (['first', 'second', 'third'] as $index => $name) {
            if ($index > 0) {
                $this->travel(10)->seconds();
            }
            $this->attemptFrom('198.51.100.44', "{$name}@example.test")->assertSessionHasErrors('email');
        }

        // The first failure is 20 seconds old and leaves the window in 280 seconds.
        $this->attemptFrom('198.51.100.44', 'fourth@example.test')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', 280);

        $this->travel(279)->seconds();
        $this->attemptFrom('198.51.100.44', 'fourth@example.test')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', 1);

        $this->travel(1)->seconds();
        $this->attemptFrom('198.51.100.44', 'fourth@example.test')->assertSessionHasErrors('email');
    }

    public function test_a_zero_threshold_turns_the_spraying_block_off(): void
    {
        config()->set('auth_security.login.distinct_email.block_threshold', 0);

        $this->sprayFrom('198.51.100.45', 20);

        $this->attemptFrom('198.51.100.45', 'one-more@example.test')->assertSessionHasErrors('email');
    }

    public function test_the_registration_status_sign_in_shares_the_spraying_block(): void
    {
        config()->set('auth_security.login.distinct_email.block_threshold', 3);

        $this->sprayFrom('198.51.100.46', 3);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.46'])
            ->post(route('supplier.registration.access.credentials'), [
                'email' => 'applicant@example.test',
                'password' => 'incorrect',
            ])->assertTooManyRequests();
    }

    public function test_the_global_counter_raises_an_alarm_but_never_refuses_a_sign_in(): void
    {
        config()->set('auth_security.login.global.attempts', 3);
        Notification::fake();
        $user = User::factory()->create();

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $this->attemptFrom("198.51.{$attempt}.47", "scattered{$attempt}@example.test")
                ->assertSessionHasErrors('email');
        }

        $this->assertSame(1, AuthAuditLog::query()->where('event', 'global_login_anomaly_detected')->count());
        $this->attemptFrom('203.0.113.47', $user->email, 'password')
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_parallel_sign_in_that_gets_no_turn_is_refused_instead_of_passing_uncounted(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $user = User::factory()->create();
        $this->holdTurnFor($user->email);

        $this->attemptFrom('198.51.100.60', $user->email, 'password')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', 1)
            ->assertHeader('X-RateLimit-Remaining', 0);

        $this->assertGuest();
        $this->assertDatabaseHas('auth_audit_logs', ['event' => 'lockout', 'email_attempted' => $user->email]);
    }

    public function test_a_parallel_sign_in_waits_a_moment_for_its_turn(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $user = User::factory()->create();
        $turn = $this->holdTurnFor($user->email);
        $waited = 0;
        Sleep::whenFakingSleep(function (CarbonInterval $pause) use ($turn, &$waited): void {
            $waited += $pause->totalMilliseconds;
            if ($waited >= 100) {
                $turn->release();
            }
        });

        $this->attemptFrom('198.51.100.61', $user->email, 'password')
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
        // Laravel looks every 250 ms by default. That serves four sign-ins a second and refuses the rest of a burst.
        $this->assertLessThan(250, $waited);
    }

    public function test_the_tarpit_counter_follows_the_client_and_not_the_account(): void
    {
        $user = User::factory()->create();

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->attemptFrom('198.51.100.48', $user->email)->assertSessionHasErrors('email');
        }

        $limiter = app(LoginRateLimiter::class);
        $this->assertSame(4, $limiter->currentFailureCount($this->requestFrom('198.51.100.48'), $user->email));
        $this->assertSame(0, $limiter->currentFailureCount($this->requestFrom('203.0.113.48'), $user->email));
    }

    public function test_the_login_form_has_a_decoy_field_that_people_and_password_managers_skip(): void
    {
        $xpath = $this->xpath((string) $this->get('/login')->assertOk()->getContent());
        $fields = $xpath->query('//form[.//input[@name="password"]]//input[@name="'.LoginRequest::HONEYPOT_FIELD.'"]');
        $this->assertCount(1, $fields);

        $field = $fields->item(0);
        $this->assertInstanceOf(DOMElement::class, $field);
        $this->assertSame('text', $field->getAttribute('type'));
        $this->assertSame('-1', $field->getAttribute('tabindex'));
        $this->assertSame('off', $field->getAttribute('autocomplete'));
        $this->assertSame('', $field->getAttribute('value'));
        $this->assertFalse($field->hasAttribute('required'));
        foreach (['data-lpignore', 'data-1p-ignore', 'data-bwignore', 'data-form-type'] as $attribute) {
            $this->assertTrue($field->hasAttribute($attribute), "{$attribute} is missing.");
        }

        $this->assertCount(1, $xpath->query('ancestor::*[@aria-hidden="true"]', $field));
        $this->assertCount(1, $xpath->query('//label[@for="'.$field->getAttribute('id').'"]'));
        // Password managers take the text field before the password as the username.
        $this->assertCount(1, $xpath->query('preceding::input[@name="password"]', $field));
        // Names a browser would try to autofill.
        $this->assertDoesNotMatchRegularExpression(
            '/name|mail|phone|tel|address|company|user|login|url|web|city|zip|card/i',
            LoginRequest::HONEYPOT_FIELD,
        );
    }

    public function test_a_filled_decoy_field_fails_like_a_wrong_password_even_with_valid_credentials(): void
    {
        $user = User::factory()->create();

        $this->from('/login')->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            LoginRequest::HONEYPOT_FIELD => 'https://spam.example/offer',
        ])->assertRedirect('/login')->assertSessionHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest();
        $this->assertNull(session()->getOldInput(LoginRequest::HONEYPOT_FIELD));

        // Still a failed sign-in of this account, so its owner's profile counts it like any other.
        $entry = AuthAuditLog::query()->where('email_attempted', $user->email)->sole();
        $this->assertSame('login_failed', $entry->event);
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame(['guard' => 'web', 'reason' => 'honeypot'], $entry->metadata);
    }

    public function test_the_splash_client_gets_the_same_answer_for_a_decoy_failure_and_a_wrong_password(): void
    {
        $user = User::factory()->create();
        $headers = ['X-Auth-Splash-Client' => '1'];

        $wrongPassword = $this->postJson('/login', [
            'email' => $user->email,
            'password' => 'incorrect',
        ], $headers)->assertUnprocessable();
        $decoy = $this->postJson('/login', [
            'email' => $user->email,
            'password' => 'password',
            LoginRequest::HONEYPOT_FIELD => 'filled',
        ], $headers)->assertUnprocessable();

        $this->assertSame(['ok', 'message', 'errors', 'turnstile_required'], array_keys($decoy->json()));
        $this->assertSame($wrongPassword->json(), $decoy->json());
        $this->assertGuest();
    }

    public function test_a_decoy_failure_still_checks_a_hash_and_uses_up_the_same_attempts(): void
    {
        // Production-cost dummy hash, as in LoginSecurityTest: the elapsed floor proves that the
        // password check ran instead of the request returning early.
        config()->set('auth_security.dummy_hash', '$2y$12$e8p2xPjG.oQZkGgJ7K7Ie.4gPZ9Z7V1X2Y3Z4A5B6C7D8E9F0G1H2');

        $startedAt = microtime(true);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.49'])->post('/login', [
            'email' => 'nobody@example.test',
            'password' => 'arbitrary_password',
            LoginRequest::HONEYPOT_FIELD => ['nested' => 'value'],
        ])->assertSessionHasErrors('email');
        $elapsedMs = (microtime(true) - $startedAt) * 1000;

        $this->assertGreaterThan(100, $elapsedMs);
        $this->assertSame(
            ['combination' => 1, 'email' => 1, 'ip' => 1, 'subnet' => 1],
            app(LoginRateLimiter::class)->attempts($this->requestFrom('198.51.100.49'), 'nobody@example.test'),
        );
    }

    public function test_an_untouched_decoy_field_does_not_get_in_the_way(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            LoginRequest::HONEYPOT_FIELD => '',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
    }

    private function sprayFrom(string $ip, int $accounts): void
    {
        for ($account = 1; $account <= $accounts; $account++) {
            $this->attemptFrom($ip, "spray{$account}@example.test")->assertSessionHasErrors('email');
        }
    }

    private function attemptFrom(string $ip, string $email, string $password = 'incorrect'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['email' => $email, 'password' => $password]);
    }

    /** Another sign-in for this email that is being counted right now. */
    private function holdTurnFor(string $email): Lock
    {
        $limiter = app(LoginRateLimiter::class);
        $definitions = (new ReflectionMethod($limiter, 'definitions'))
            ->invoke($limiter, $this->requestFrom('198.51.100.1'), $email);
        $turn = Cache::lock($definitions['email']['key'].':reserve-lock', 60);
        $this->assertTrue($turn->get());

        return $turn;
    }

    private function requestFrom(string $ip): Request
    {
        return Request::create('/login', 'POST', server: ['REMOTE_ADDR' => $ip]);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($document);
    }
}
