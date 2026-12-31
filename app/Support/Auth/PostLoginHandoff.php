<?php

namespace App\Support\Auth;

use App\Support\WorkspaceShell;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;

/**
 * After a correct password the login page shows the logo and asks for the portal page in the background
 * (resources/js/auth-login-splash.js), so the browser itself only has one short page load left to show.
 *
 * Those background requests carry `X-Auth-Splash-Client: prepare` and pass every check of an ordinary page
 * request. ShareAuthSplashState answers them with the address to open, never with the page, and
 * ServePreparedPortalPage keeps the finished page for the navigation that follows.
 */
final class PostLoginHandoff
{
    public const HEADER = 'X-Auth-Splash-Client';

    public const PREPARE = 'prepare';

    /** The portal's own files, including the parts every workspace page loads by itself. */
    private const PORTAL_SOURCES = [
        'resources/css/app.css',
        'resources/js/app.js',
        'resources/js/workspace-shell.js',
        'resources/js/shell-chrome/index.js',
    ];

    public static function enabled(): bool
    {
        return (bool) config('ui.auth_splash.enabled', false)
            && (bool) config('ui.auth_splash.prepare_enabled', false);
    }

    public static function isPrepareRequest(Request $request): bool
    {
        return $request->isMethod('GET')
            && $request->headers->get(self::HEADER) === self::PREPARE
            && self::enabled();
    }

    /** The two OAuth steps between the password and the portal. Their addresses carry a one-time code. */
    public static function isSsoStep(Request $request): bool
    {
        return $request->routeIs('passport.authorizations.authorize', 'sso.callback');
    }

    /** Other pages (account security, supplier context, documents) are left to the browser. */
    public static function canPrepare(Request $request): bool
    {
        return $request->routeIs('dashboard', 'portal.page')
            || WorkspaceShell::isShellEligibleRoute($request->route());
    }

    /**
     * Built files the login page may download while the logo is showing.
     *
     * @return list<string>
     */
    public static function portalAssets(): array
    {
        $path = public_path('build/manifest.json');
        if (Vite::isRunningHot() || ! is_file($path)) {
            return [];
        }

        $manifest = json_decode((string) file_get_contents($path), true);
        if (! is_array($manifest)) {
            return [];
        }

        $files = [];
        $seen = [];
        $queue = self::PORTAL_SOURCES;
        while (($source = array_shift($queue)) !== null) {
            if (isset($seen[$source]) || ! is_string($manifest[$source]['file'] ?? null)) {
                continue;
            }
            $seen[$source] = true;
            array_push($files, $manifest[$source]['file'], ...($manifest[$source]['css'] ?? []));
            array_push($queue, ...($manifest[$source]['imports'] ?? []));
        }

        return array_map(static fn (string $file): string => asset('build/'.$file), array_values(array_unique($files)));
    }
}
