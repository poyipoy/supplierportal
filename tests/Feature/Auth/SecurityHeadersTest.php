<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\ValidateCsrfToken;
use App\Models\User;
use App\Support\Security\CspNonce;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_csrf_token_mismatch_response_still_has_security_headers(): void
    {
        // Laravel skips CSRF verification under PHPUnit; re-enable it to get a real 419.
        $this->app->instance(
            \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
            new class($this->app, $this->app['encrypter']) extends ValidateCsrfToken
            {
                protected function runningUnitTests()
                {
                    return false;
                }
            },
        );

        $response = $this->post('/login', ['_token' => 'stale-token', 'email' => '', 'password' => '']);

        $response->assertStatus(419)
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString("default-src 'self'", (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_coop_is_only_sent_where_browsers_honour_it(): void
    {
        // HTTPS: potentially trustworthy, COOP applies.
        $this->get('https://adasi_portal_supplier.test/login')->assertOk()
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin-allow-popups');

        // Plain HTTP on a non-loopback host: browsers ignore COOP and log an error, so omit it.
        $this->get('http://adasi_portal_supplier.test/login')->assertOk()
            ->assertHeaderMissing('Cross-Origin-Opener-Policy')
            ->assertHeader('X-Frame-Options', 'DENY');

        // Plain HTTP on loopback is still a secure context.
        $this->get('http://localhost/login')->assertOk()
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin-allow-popups');
        $this->get('http://127.0.0.1/login')->assertOk()
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin-allow-popups');
    }

    public function test_html_auth_response_has_security_headers_and_no_store(): void
    {
        $response = $this->get('/login');

        $response->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin')
            ->assertHeaderMissing('Reporting-Endpoints');
        $response->assertHeaderMissing('Content-Security-Policy-Report-Only');
        $policy = $response->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('report-uri', $policy);
        $this->assertStringNotContainsString('report-to', $policy);
        $this->assertStringContainsString("default-src 'self'", $policy);
        $this->assertStringContainsString("'unsafe-inline'", $policy);
        $this->assertStringNotContainsString("script-src 'self' 'unsafe-inline'", $policy);
        $this->assertStringNotContainsString("'unsafe-eval'", $policy);
        $this->assertStringContainsString("script-src 'self' 'nonce-", $policy);
        $this->assertStringContainsString("script-src-attr 'none'", $policy);
        $this->assertStringNotContainsString("script-src-attr 'unsafe-inline'", $policy);
        $this->assertStringContainsString("'nonce-", $policy);
        $this->assertStringContainsString('https://cdn.jsdelivr.net', $policy);
        $this->assertStringNotContainsString('cdn.datatables.net', $policy);
        $this->assertStringNotContainsString('https://code.jquery.com', $policy);
        $this->assertStringNotContainsString('https://fonts.googleapis.com', $policy);
        $this->assertStringNotContainsString('https://fonts.gstatic.com', $policy);
        $this->assertStringNotContainsString('https://fonts.bunny.net', $policy);
        $this->assertStringContainsString("connect-src 'self' ws: wss: https://challenges.cloudflare.com https://*.pusher.com wss://*.pusher.com https://cdn.jsdelivr.net", $policy);
        $this->assertStringContainsString("frame-src 'self' https://challenges.cloudflare.com", $policy);
        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $response->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_csp_nonce_is_bound_to_vite_and_included_in_header(): void
    {
        $response = $this->get('/login');
        $response->assertOk();

        $policy = $response->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/'nonce-[A-Za-z0-9+\/]+=*'/", $policy);
        $this->assertStringContainsString("script-src-attr 'none'", $policy);
        $this->assertStringNotContainsString("script-src-attr 'unsafe-inline'", $policy);

        $nonce = app(CspNonce::class)->get();
        $this->assertStringContainsString("'nonce-{$nonce}'", $policy);
        $this->assertSame($nonce, Vite::cspNonce());

        $html = $response->getContent();
        $this->assertStringContainsString('<script nonce="'.e($nonce).'"', $html);

        preg_match_all('/<script\b([^>]*)>/i', $html, $matches);
        $this->assertNotEmpty($matches[1]);
        $inlineAndViteCount = 0;
        foreach ($matches[1] as $attributes) {
            if (preg_match('/\bsrc\s*=/i', $attributes) && ! str_contains($attributes, '/build/')) {
                continue;
            }
            if (preg_match('/\btype\s*=\s*["\'](?:application\/(?:ld\+)?json|text\/template)["\']/i', $attributes)) {
                continue;
            }
            $this->assertStringContainsString('nonce="'.e($nonce).'"', $attributes);
            $inlineAndViteCount++;
        }
        $this->assertGreaterThanOrEqual(2, $inlineAndViteCount);
    }

    public function test_csp_can_be_actively_enforced(): void
    {
        config()->set('auth_security.headers.csp_enforce', true);

        $response = $this->get('/login');

        $response->assertOk()
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
        $this->assertStringContainsString("default-src 'self'", $response->headers->get('Content-Security-Policy'));
    }

    public function test_csp_report_only_can_be_explicitly_selected_during_rollout(): void
    {
        config()->set('auth_security.headers.csp_enforce', false);
        $response = $this->get('/login')->assertOk()->assertHeaderMissing('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $response->headers->get('Content-Security-Policy-Report-Only'));
    }

    public function test_hsts_is_only_added_for_production_https(): void
    {
        config()->set('app.env', 'production');

        $this->get('http://adasi-portal.test/login')->assertHeaderMissing('Strict-Transport-Security');
        $this->get('https://adasi-portal.test/login')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_mfa_setup_and_recovery_pages_are_not_cacheable(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('profile.two-factor.start'));

        $response = $this->get(route('profile.two-factor.setup'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_json_response_is_not_given_html_only_headers(): void
    {
        $user = User::factory()->create(['role' => 'admin']);

        $this->actingAs($user)->getJson(route('notifications.unread-count'))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin')
            ->assertHeaderMissing('Cross-Origin-Opener-Policy')
            ->assertHeaderMissing('Reporting-Endpoints')
            ->assertHeaderMissing('X-Frame-Options')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only')
            ->assertHeaderMissing('Content-Security-Policy');
    }

    public function test_reporting_endpoints_and_csp_report_to_are_emitted_only_for_valid_csp_report_uri(): void
    {
        config()->set('auth_security.headers.csp_report_uri', 'https://csp-report.example.test/collect');

        $response = $this->get('/login')->assertOk();
        $response->assertHeader('Reporting-Endpoints', 'csp-endpoint="https://csp-report.example.test/collect"');
        $policy = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('report-uri https://csp-report.example.test/collect', $policy);
        $this->assertStringContainsString('report-to csp-endpoint', $policy);

        config()->set('auth_security.headers.csp_report_uri', 'https://csp-report.example.test/"injected');

        $invalidResponse = $this->get('/login')->assertOk();
        $invalidResponse->assertHeaderMissing('Reporting-Endpoints');
        $invalidPolicy = (string) $invalidResponse->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('report-uri', $invalidPolicy);
        $this->assertStringNotContainsString('report-to', $invalidPolicy);
    }

    public function test_authenticated_and_json_responses_prevent_public_and_cdn_caching(): void
    {
        $user = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($user)->getJson(route('notifications.unread-count'));
        $response->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('no-cache', $response->headers->get('Pragma'));
    }
}
