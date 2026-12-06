<?php

namespace App\Http\Controllers\Auth;

use App\Events\AuthSecurityEvent;
use App\Http\Controllers\Controller;
use App\Models\User;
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

        if ($user instanceof User) {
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
            $reconnect->forgetGrantCookie();
        }

        if ($safeIntended !== '') {
            $request->session()->put('url.intended', $safeIntended);
            SessionLifecycle::markSessionMutated($request);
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
