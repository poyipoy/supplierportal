<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\UserPreferenceService;
use App\Support\Auth\SessionLifecycle;
use App\Support\WorkspaceShell;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApplyUserLocale
{
    public function __construct(private readonly UserPreferenceService $preferences) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Establish English before resolving the account, including early errors.
        app()->setLocale('en');
        $user = $request->user();
        if ($user instanceof User) {
            app()->setLocale($this->preferences->for($user)['locale']);
        } elseif ($request->hasSession() && $request->session()->has('locale')) {
            $locale = UserPreferenceService::normalizeLocale($request->session()->get('locale'));
            app()->setLocale($locale);
        }

        $previewablePage = $request->isMethod('GET') && ($request->routeIs('supplier.register')
            || ($user instanceof User && WorkspaceShell::isShellEligibleRoute($request->route())
                && ! $request->routeIs('*.conversations.show')));
        $request->attributes->set('locale.previewable_page', $previewablePage);

        $preview = $request->header('X-Adasi-Locale-Preview');
        if ($request->isMethod('GET') && in_array($preview, ['en', 'id'], true)
            && ($previewablePage || ($request->routeIs('locale.switch') && $request->expectsJson()))) {
            $request->attributes->set('locale.preview', true);
            $request->attributes->set(SessionLifecycle::PRELOAD_ATTR, true);
            $request->headers->set('X-Adasi-Prefetch', '1');
            app()->setLocale($preview);

            $response = $next($request);
            $response->headers->set('X-Adasi-Locale-Preview', $preview);
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }

        return $next($request);
    }
}
