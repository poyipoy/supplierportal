<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Auth\SessionReconnectService;
use App\Support\Auth\SessionLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * POST /session/reconnect has no CSRF token, so the request itself has to prove that it
 * comes from a portal page. Missing proof counts as a refusal.
 */
class SessionReconnectOriginGuardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, ?string>  $headers
     */
    #[DataProvider('refusedRequests')]
    public function test_a_request_without_proof_of_the_same_origin_is_refused(array $headers): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);
        $login = $this->signIn($user);

        $this->reconnect($login, $headers)
            ->assertForbidden()
            ->assertJson(['ok' => false, 'authenticated' => false])
            ->assertHeader('Cache-Control', 'no-store, private');

        // Refused before the grant is touched, so the real page can still use it.
        $this->assertDatabaseHas('auth_reconnect_grants', ['user_id' => $user->id, 'revoked_at' => null]);
        $this->reconnect($login, ['Sec-Fetch-Site' => 'same-origin'])->assertOk();
    }

    /** @return array<string, array{array<string, ?string>}> */
    public static function refusedRequests(): array
    {
        return [
            'no origin information at all' => [[]],
            'opened directly by the user' => [['Sec-Fetch-Site' => 'none']],
            'none next to a matching origin' => [['Sec-Fetch-Site' => 'none', 'Origin' => '{origin}']],
            'sibling subdomain' => [['Sec-Fetch-Site' => 'same-site', 'Origin' => '{origin}']],
            'another site' => [['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example']],
            'unknown fetch metadata' => [['Sec-Fetch-Site' => 'same-origin, cross-site']],
            'foreign origin with same-origin metadata' => [['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://evil.example']],
            'foreign referer with same-origin metadata' => [['Sec-Fetch-Site' => 'same-origin', 'Referer' => 'https://evil.example/a']],
            'opaque origin' => [['Origin' => 'null']],
            'another port' => [['Origin' => '{origin}:8443']],
            'portal host as a prefix' => [['Origin' => '{origin}.evil.example']],
            'referer without a host' => [['Referer' => '/profile']],
            'no portal header' => [['Sec-Fetch-Site' => 'same-origin', SessionLifecycle::RECONNECT_HEADER => null]],
            'not an ajax request' => [['Sec-Fetch-Site' => 'same-origin', 'X-Requested-With' => null]],
        ];
    }

    /**
     * @param  array<string, ?string>  $headers
     */
    #[DataProvider('acceptedRequests')]
    public function test_a_same_origin_request_still_reconnects(array $headers): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);

        $this->reconnect($this->signIn($user), $headers)
            ->assertOk()
            ->assertJson(['ok' => true, 'authenticated' => true, 'user_id' => $user->id]);
    }

    /** @return array<string, array{array<string, ?string>}> */
    public static function acceptedRequests(): array
    {
        return [
            'a browser on https' => [['Sec-Fetch-Site' => 'same-origin', 'Origin' => '{origin}', 'Referer' => '{origin}/profile']],
            // Browsers send Sec-Fetch-* only to trustworthy addresses, not to a plain http host.
            'a browser on plain http' => [['Origin' => '{origin}', 'Referer' => '{origin}/profile']],
            'fetch metadata only' => [['Sec-Fetch-Site' => 'same-origin']],
            'referer only' => [['Referer' => '{origin}/profile/security?tab=devices']],
        ];
    }

    private function signIn(User $user): TestResponse
    {
        Notification::fake();

        return $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    }

    /**
     * @param  array<string, ?string>  $headers  null drops a default header
     */
    private function reconnect(TestResponse $login, array $headers): TestResponse
    {
        Auth::forgetGuards();
        $this->flushSession();
        $this->withCredentials();
        foreach ([SessionReconnectService::COOKIE_NAME, (string) config('auth_security.known_device.cookie_name')] as $name) {
            $this->withCookie($name, (string) $login->getCookie($name)->getValue());
        }

        $sent = array_filter([
            'X-Requested-With' => 'XMLHttpRequest',
            SessionLifecycle::RECONNECT_HEADER => '1',
            ...$headers,
        ], static fn (?string $value): bool => $value !== null);

        return $this->postJson(
            route('session.reconnect'),
            [],
            str_replace('{origin}', rtrim(url('/'), '/'), $sent),
        );
    }
}
