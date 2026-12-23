<?php

namespace App\Http\Controllers\Auth;

use App\Events\AuthSecurityEvent;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\CompleteLoginService;
use App\Services\Auth\RememberTokenService;
use App\Services\Auth\SessionReconnectService;
use App\Services\Auth\TwoFactorService;
use App\Support\Auth\SessionLifecycle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Terminates the active session via CSRF-protected POST and preserves a validated
 * local intended destination for explicit Sign-In-Again flows (`POST /session/reauth`).
 */
class SessionReauthController extends Controller
{
    public function __invoke(
        Request $request,
        RememberTokenService $rememberTokens,
        SessionReconnectService $reconnect,
    ): JsonResponse|RedirectResponse {
        $intended = $request->input('intended');
        $safeIntended = TwoFactorService::safeIntendedUrl(
            $request,
            is_string($intended) ? $intended : null,
            '',
        );

        $user = $request->user();
        $sessionId = $request->hasSession() ? $request->session()->getId() : '';
        $previousUserId = null;

        if ($user instanceof User) {
            $previousUserId = (int) $user->getKey();
            if ($sessionId !== '') {
                $rememberTokens->revokeForSessions($user, [$sessionId]);
            }
            $rememberTokens->revokeCurrentRecallerCookie($request, $user);

            $reconnect->markSessionRevoked($sessionId, 'reauth_requested');
            $reconnect->forgetGrantCookie();

            SessionLifecycle::markSessionMutated($request);
            event(new AuthSecurityEvent('session_timeout', $user, metadata: ['reason' => 'reauth_requested']));
            $request->attributes->set('auth_security.suppress_logout_audit', true);
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        } else {
            $previousUserId = $reconnect->revokeGrantFromCookie($request, 'reauth_requested');
            if ($request->hasSession()) {
                $request->session()->forget([
                    TwoFactorService::PENDING_LOGIN_KEY,
                    'supplier_context',
                    'purchasing.last_list_url',
                    'purchasing.index_urls',
                    'purchasing.record_windows',
                    'purchasing.record_window_recent',
                    'sso.verified_at',
                    'sso.client_id',
                    'sso.intended',
                    CompleteLoginService::SSO_INTENDED_USER_ID_KEY,
                    'auth.password_confirmed_at',
                    'auth.password_confirmation_action',
                    'auth.two_factor_setup_secret',
                    'auth.two_factor_setup_issued_at',
                    'benchmark_import_id',
                    'registration_access_id',
                    'registration_user_id',
                    'registration_cycle_reference',
                ]);
                SessionLifecycle::markSessionMutated($request);
            }
        }

        if ($safeIntended !== '') {
            $request->session()->put('url.intended', $safeIntended);
            if ($previousUserId !== null) {
                $request->session()->put(CompleteLoginService::INTENDED_USER_ID_KEY, $previousUserId);
            } else {
                $request->session()->forget(CompleteLoginService::INTENDED_USER_ID_KEY);
            }
            SessionLifecycle::markSessionMutated($request);
        } else {
            $request->session()->forget(['url.intended', CompleteLoginService::INTENDED_USER_ID_KEY]);
        }

        $loginUrl = route('login');

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'redirect' => $loginUrl,
            ])->header('Cache-Control', 'no-store, private');
        }

        return redirect()->to($loginUrl);
    }
}
