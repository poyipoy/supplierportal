<?php

namespace App\Http\Middleware;

use App\Support\Auth\PostLoginHandoff;
use App\Support\Security\CspNonce;
use App\Support\WorkspaceShell;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response as LaravelResponse;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the portal page that the login page prepared in the background and hands it to the navigation that
 * follows. It runs after the session, SSO, password-change, maintenance and menu checks, so the navigation
 * still passes all of them, and only while ShareAuthSplashState accepts this sign-in's marker.
 */
class ServePreparedPortalPage
{
    private const KEEP_SECONDS = 30;

    public function handle(Request $request, Closure $next): Response
    {
        $key = $this->cacheKey($request);
        if ($key === null) {
            return $next($request);
        }

        if (! PostLoginHandoff::isPrepareRequest($request)) {
            $page = rescue(fn () => Cache::pull($key));
            $html = is_array($page) ? @gzinflate((string) base64_decode((string) ($page['html'] ?? ''), true)) : false;

            return is_string($html) && $html !== ''
                ? $this->serve($request, $html, (string) ($page['nonce'] ?? ''))
                : $next($request);
        }

        $response = $next($request);
        // Opening a page can choose the supplier scope, which is part of the key.
        $key = $this->cacheKey($request);
        if ($key !== null
            && $response instanceof LaravelResponse
            && $response->getStatusCode() === 200
            && str_contains(strtolower((string) $response->headers->get('Content-Type')), 'text/html')
            && $request->attributes->get('ui.auth_splash_rendered') === true) {
            // Without the cache the navigation renders the page itself, so a failure must not end the sign-in.
            // Compressed: antivirus software scans a new plain HTML cache file before its first read, which took
            // seconds on Windows. Base64 keeps it valid text for the database cache store.
            rescue(fn () => Cache::put($key, [
                'html' => base64_encode((string) gzdeflate((string) $response->getContent(), 1)),
                'nonce' => app(CspNonce::class)->get(),
            ], self::KEEP_SECONDS));
        }

        return $response;
    }

    private function serve(Request $request, string $html, string $nonce): Response
    {
        $request->attributes->set('ui.auth_splash_rendered', true);
        // Same as a rendered shell: a flash message belongs to the page inside it.
        $request->session()->reflash();

        return response(
            str_replace('nonce="'.$nonce.'"', 'nonce="'.app(CspNonce::class)->get().'"', $html),
            200,
            ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store, private'],
        );
    }

    private function cacheKey(Request $request): ?string
    {
        $marker = $request->attributes->get('ui.auth_splash');
        if (! $request->isMethod('GET') || ! PostLoginHandoff::enabled()
            || ! is_array($marker) || ($marker['reason'] ?? null) !== 'post-login') {
            return null;
        }

        $signIn = $request->session()->get('ui.auth_splash.id');
        // User, role, session version, scope, menu access, session and language.
        $viewer = WorkspaceShell::prerenderCacheKey($request);

        return is_string($signIn) && $signIn !== '' && $viewer !== null
            ? 'auth_splash.prepared.'.hash('sha256', implode('|', [$signIn, $viewer, $request->fullUrl()]))
            : null;
    }
}
