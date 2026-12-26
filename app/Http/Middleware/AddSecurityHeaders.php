<?php

namespace App\Http\Middleware;

use App\Support\Security\CspNonce;
use App\Support\WorkspaceShell;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class AddSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = app(CspNonce::class)->get();
        if (class_exists(Vite::class)) {
            Vite::useCspNonce($nonce);
        }

        $response = $next($request);

        // Headers applicable to all response classes (HTML, JSON, binary streams)
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        if ($request->routeIs('passport.*', 'sso.*')) {
            $response->headers->set('Referrer-Policy', 'no-referrer');
        }

        // Explicitly prevent CDN, proxy, and browser storage of dynamic responses unless marked public.
        // Avatar streams use private, no-cache + ETag so every request still revalidates auth & anti-IDOR policy
        // while avoiding repeated full-image downloads across chat timelines.
        $isPublicResponse = $response->headers->hasCacheControlDirective('public');
        $isRevalidatedPrivateAvatar = $request->routeIs('profile.avatar.show', 'users.avatar.show')
            && $response->headers->hasCacheControlDirective('private')
            && $response->headers->hasCacheControlDirective('no-cache');
        if (! $isPublicResponse && ! $isRevalidatedPrivateAvatar) {
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Pragma', 'no-cache');
        }

        $contentType = (string) $response->headers->get('Content-Type');
        $lowerContentType = strtolower($contentType);
        $isStaticAssetResponse = str_starts_with($lowerContentType, 'text/css')
            || str_starts_with($lowerContentType, 'application/javascript')
            || str_starts_with($lowerContentType, 'text/javascript')
            || str_starts_with($lowerContentType, 'font/');

        if (! $isPublicResponse && ! $isStaticAssetResponse) {
            $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
        }

        if (config('app.env') === 'production' && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // Document-specific security headers for HTML responses
        if (! str_contains($lowerContentType, 'text/html')) {
            return $response;
        }

        $allowSameOriginFrame = WorkspaceShell::isAllowedEmbedRequest($request);
        $reportUri = $this->validCspReportUri();

        // Browsers ignore COOP on untrustworthy origins (plain HTTP other than loopback) and log a
        // console error for it, so only send it where it actually takes effect.
        if ($this->isPotentiallyTrustworthyOrigin($request)) {
            $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin-allow-popups');
        }
        $response->headers->set('X-Frame-Options', $allowSameOriginFrame ? 'SAMEORIGIN' : 'DENY');
        $response->headers->set('Referrer-Policy', $this->documentReferrerPolicy($request));
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        if ($reportUri !== null) {
            $response->headers->set('Reporting-Endpoints', 'csp-endpoint="'.$reportUri.'"');
        }

        $cspHeader = config('auth_security.headers.csp_enforce', true)
            ? 'Content-Security-Policy'
            : 'Content-Security-Policy-Report-Only';

        $response->headers->set($cspHeader, $this->contentSecurityPolicy($nonce, $allowSameOriginFrame, $reportUri, $request));

        return $response;
    }

    /**
     * The SSO authorize page renders the login form, which POSTs back to this origin.
     * `no-referrer` makes browsers send `Origin: null` on that same-origin POST, and some
     * browsers may treat that opaque initiator as cross-site for the SameSite session
     * cookie. `same-origin` keeps a real Origin on same-origin POSTs and keeps the full
     * Referer there, which Laravel's validation redirect (`url()->previous()`) reads,
     * while cross-origin requests get no Referer, so the OAuth query is not leaked.
     * Other SSO/Passport documents keep `no-referrer`.
     */
    private function documentReferrerPolicy(Request $request): string
    {
        if ($request->routeIs('passport.authorizations.authorize')) {
            return 'same-origin';
        }

        return $request->routeIs('passport.*', 'sso.*')
            ? 'no-referrer'
            : 'strict-origin-when-cross-origin';
    }

    /**
     * "Potentially trustworthy" origin per the Secure Contexts spec: HTTPS (also behind a
     * trusted proxy, via isSecure()) or a loopback host.
     */
    private function isPotentiallyTrustworthyOrigin(Request $request): bool
    {
        if ($request->isSecure()) {
            return true;
        }

        $host = strtolower(trim($request->getHost(), '[]'));

        return $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_starts_with($host, '127.')
            || $host === '::1';
    }

    private function validCspReportUri(): ?string
    {
        $reportUri = trim((string) config('auth_security.headers.csp_report_uri'));
        if ($reportUri === '' || preg_match('/[\r\n;"\\\\]/', $reportUri)) {
            return null;
        }
        if (filter_var($reportUri, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $scheme = strtolower((string) parse_url($reportUri, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) ? $reportUri : null;
    }

    private function contentSecurityPolicy(?string $nonce = null, bool $allowSameOriginFrame = false, ?string $reportUri = null, ?Request $request = null): string
    {
        $nonce ??= app(CspNonce::class)->get();

        $directives = [
            "default-src 'self'",
            "base-uri 'self'",
            "object-src 'none'",
            'frame-ancestors '.($allowSameOriginFrame ? "'self'" : "'none'"),
            "form-action 'self'",
            "img-src 'self' data: blob:",
            "font-src 'self' data: https://cdn.jsdelivr.net",
            "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net",
            "script-src 'self' 'nonce-{$nonce}' https://cdn.jsdelivr.net https://challenges.cloudflare.com",
            "script-src-attr 'none'",
            "connect-src 'self' ws: wss: https://challenges.cloudflare.com https://*.pusher.com wss://*.pusher.com https://cdn.jsdelivr.net",
            "frame-src 'self' https://challenges.cloudflare.com blob:",
        ];

        if (app()->isProduction() && $request?->isSecure()) {
            $directives[] = 'upgrade-insecure-requests';
        }

        $reportUri ??= $this->validCspReportUri();

        if ($reportUri !== null) {
            $directives[] = 'report-uri '.$reportUri;
            $directives[] = 'report-to csp-endpoint';
        }

        return implode('; ', $directives);
    }
}
