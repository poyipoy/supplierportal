<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Auth\SsoEntryController;
use App\Services\Auth\CompleteLoginService;
use App\Services\Auth\Sso\SsoTransactionStore;
use App\Support\Auth\SessionLifecycle;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSsoSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('sso.enabled') || ! $request->user()) {
            return $next($request);
        }

        $exempt = $request->routeIs(
            'login', 'login.store', 'two-factor.*', 'passport.*', 'sso.*', 'logout',
            'password.request', 'locale.*', 'supplier.register', 'supplier.register.store', 'supplier.registration.*',
            'receipts.verify-supplier', 'receipts.verify-ga',
            'session.status', 'session.reconnect', 'session.reauth',
        );

        $forcedPasswordChangeRoute = $request->routeIs(
            'profile.security', 'password.update', 'password.confirm', 'password.confirm.store',
        );

        // Preserve forced password change before authorizing the portal session.
        // The transaction's final destination survives the detour via Security.
        if ($request->user()->must_change_password) {
            if (! $exempt && ! $forcedPasswordChangeRoute && ! $request->session()->has('sso.intended') && $request->isMethod('GET')) {
                $request->session()->put('sso.intended', app(SsoTransactionStore::class)->safeIntendedUrl($request, $request->fullUrl()));
                $request->session()->put(CompleteLoginService::SSO_INTENDED_USER_ID_KEY, (int) $request->user()->getKey());
            }

            return $next($request);
        }

        $verified = $request->session()->get('sso.verified_at');
        $now = now()->timestamp; // biz-time:ignore session proof is an instant
        if ($exempt || (is_int($verified) && $verified > 0 && $verified <= $now
            && ($verified + SessionLifecycle::absoluteTimeoutSeconds()) > $now
            && $request->session()->get('sso.client_id') === (string) config('sso.client_id'))) {
            return $next($request);
        }

        $request->session()->forget(['sso.verified_at', 'sso.client_id']);
        if ($request->expectsJson()
            || $request->routeIs('notifications.unread-count', 'conversations.unread-count', 'conversations.messages.latest', 'exports.status')) {
            return response()->json(['message' => __('auth.feedback.unauthenticated')], 401)
                ->header('Cache-Control', 'no-store, private');
        }

        $currentUserId = (int) $request->user()->getKey();
        $ssoIntended = $request->session()->get('sso.intended');
        $ssoIntendedUserId = $request->session()->get(CompleteLoginService::SSO_INTENDED_USER_ID_KEY);
        $ssoIntendedOwner = is_numeric($ssoIntendedUserId) ? (int) $ssoIntendedUserId : null;

        if (is_string($ssoIntended) && $ssoIntended !== '' && ($ssoIntendedOwner === null || $ssoIntendedOwner === $currentUserId)) {
            $request->session()->put('url.intended', $ssoIntended);
            if ($ssoIntendedOwner !== null) {
                $request->session()->put(CompleteLoginService::INTENDED_USER_ID_KEY, $ssoIntendedOwner);
            } else {
                $request->session()->forget(CompleteLoginService::INTENDED_USER_ID_KEY);
            }
        } else {
            $request->session()->forget(['sso.intended', CompleteLoginService::SSO_INTENDED_USER_ID_KEY]);
            $request->session()->put('url.intended', $request->isMethod('GET') ? $request->fullUrl() : route('dashboard', absolute: false));
            $request->session()->put(CompleteLoginService::INTENDED_USER_ID_KEY, $currentUserId);
        }

        // /login remains guest-only: begin directly to avoid a guest/dashboard loop.
        return app()->call([app(SsoEntryController::class), 'start']);
    }
}
