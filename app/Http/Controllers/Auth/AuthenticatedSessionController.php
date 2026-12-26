<?php

namespace App\Http\Controllers\Auth;

use App\Events\AuthSecurityEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\Auth\CompleteLoginService;
use App\Services\Auth\LoginRateLimiter;
use App\Services\Auth\RememberTokenService;
use App\Services\Auth\SessionReconnectService;
use App\Services\Auth\SessionRevocationService;
use App\Services\Auth\TurnstileVerifier;
use App\Services\Auth\TwoFactorService;
use App\Services\Geo\RegistrationGeoGate;
use App\Support\PortalPath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(Request $request, TurnstileVerifier $turnstile, RegistrationGeoGate $geoGate): View
    {
        return view('auth.login', [
            'turnstileRequired' => $turnstile->configured() && $request->session()->get('auth_turnstile_required', false),
            'turnstileSiteKey' => config('auth_security.turnstile.site_key'),
            'registrationAllowed' => $geoGate->allowsRequest($request),
        ]);
    }

    public function store(
        LoginRequest $request,
        LoginRateLimiter $limiter,
        TurnstileVerifier $turnstile,
        TwoFactorService $twoFactor,
        CompleteLoginService $completeLogin,
    ): RedirectResponse|JsonResponse {
        try {
            $user = $request->authenticate($limiter, $turnstile);
        } catch (ValidationException $exception) {
            if ($request->hasHeader('X-Auth-Splash-Client')) {
                return response()->json([
                    'ok' => false,
                    'message' => $exception->getMessage(),
                    'errors' => $exception->errors(),
                    'turnstile_required' => $turnstile->configured() && (bool) $request->session()->get('auth_turnstile_required', false),
                ], 422);
            }

            throw $exception;
        }

        if ($user->hasTwoFactorAuthentication()) {
            $twoFactor->beginLoginChallenge($request, $user, $request->boolean('remember'));

            if ($request->hasHeader('X-Auth-Splash-Client')) {
                return response()->json([
                    'ok' => true,
                    'two_factor' => true,
                    'redirect_url' => PortalPath::routePath('two-factor.challenge', [], $request),
                    'splash' => false,
                ]);
            }

            return redirect()->route('two-factor.challenge');
        }

        $completeLogin->complete($request, $user, $request->boolean('remember'));

        $intended = $request->session()->pull('url.intended');
        $intendedUserId = $request->session()->pull(CompleteLoginService::INTENDED_USER_ID_KEY);
        $redirectUrl = $completeLogin->resolvePostLoginDestination(
            $request,
            $user,
            is_string($intended) ? $intended : null,
            is_numeric($intendedUserId) ? (int) $intendedUserId : null,
        );

        if ($request->hasHeader('X-Auth-Splash-Client')) {
            $clientRedirectUrl = PortalPath::httpPath($redirectUrl, $request);
            $request->attributes->set('ui.auth_splash_client_target', $clientRedirectUrl);

            return response()->json([
                'ok' => true,
                'two_factor' => false,
                'redirect_url' => $clientRedirectUrl,
                'splash' => (bool) config('ui.auth_splash.enabled', true),
            ]);
        }

        return redirect()->to($redirectUrl);
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(
        Request $request,
        SessionRevocationService $revocation,
        RememberTokenService $rememberTokens,
        SessionReconnectService $reconnect,
    ): RedirectResponse {
        $user = $request->user();
        $sessionId = $request->session()->getId();

        if ($user !== null && config('portal_session.logout_all_devices', false) && $request->boolean('logout_all')) {
            $revocation->revokeOtherSessions($user);
            event(new AuthSecurityEvent('other_device_logout', $user, metadata: [
                'guard' => 'web',
                'reason' => 'logout_checkbox',
            ]));
        }

        if ($user !== null) {
            if ($sessionId !== '') {
                $rememberTokens->revokeForSessions($user, [$sessionId]);
            }
            $rememberTokens->revokeCurrentRecallerCookie($request, $user);
        }

        $reconnect->markSessionRevoked($sessionId);
        $reconnect->forgetGrantCookie();

        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        if (config('ui.auth_splash.enabled', false)) {
            $request->session()->put('ui.auth_splash', [
                'id' => (string) Str::uuid(),
                'reason' => 'post-logout',
                'issued_at' => now()->timestamp,
                'target' => null,
            ]);
        }

        return redirect()->route('login');
    }
}
