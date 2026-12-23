<?php

namespace App\Http\Controllers\Auth;

use App\Events\AuthSecurityEvent;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\CompleteLoginService;
use App\Services\Auth\TwoFactorService;
use App\Support\PortalPath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TwoFactorChallengeController extends Controller
{
    public function show(): View
    {
        return view('auth.two-factor-challenge');
    }

    public function store(
        Request $request,
        TwoFactorService $twoFactor,
        CompleteLoginService $completeLogin,
    ): RedirectResponse|JsonResponse {
        $twoFactor->rejectAuthenticatedLogin($request);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
        ]);

        $pending = $twoFactor->pendingLogin($request);
        $user = User::query()->find($pending['user_id'] ?? null);

        if (! is_array($pending) || ! $twoFactor->isPendingLoginValidFor($pending, $user)) {
            $twoFactor->forgetPendingLogin($request);

            throw ValidationException::withMessages(['email' => trans('auth.failed')])
                ->redirectTo(route('login'));
        }

        try {
            $method = $twoFactor->verifyLoginCode($user, $validated['code']);
        } catch (ValidationException $exception) {
            if (array_key_exists('email', $exception->errors())) {
                $twoFactor->forgetPendingLoginFor($request, $user->getKey());
            }

            throw $exception;
        }

        if ($method === null) {
            event(new AuthSecurityEvent('mfa_challenge_failed', $user));

            throw ValidationException::withMessages(['code' => __('auth.feedback.used_code')]);
        }

        $remember = (bool) ($pending['remember'] ?? false);
        $intendedRaw = (string) ($pending['intended'] ?? '');
        $intendedUserId = isset($pending['intended_user_id']) && is_numeric($pending['intended_user_id'])
            ? (int) $pending['intended_user_id']
            : null;
        if ($method === 'recovery') {
            // Consumption is a fact even if final admission or completion later fails.
            event(new AuthSecurityEvent('mfa_recovery_code_used', $user));
        }

        $completeLogin->complete($request, $user, $remember);
        $intended = $completeLogin->resolvePostLoginDestination(
            $request,
            $user,
            $intendedRaw,
            $intendedUserId,
        );

        if ($method !== 'recovery') {
            event(new AuthSecurityEvent('mfa_challenge_succeeded', $user));
        }

        if ($request->hasHeader('X-Auth-Splash-Client')) {
            $clientRedirectUrl = PortalPath::httpPath($intended, $request);
            $request->attributes->set('ui.auth_splash_client_target', $clientRedirectUrl);

            return response()->json([
                'ok' => true,
                'two_factor' => false,
                'redirect_url' => $clientRedirectUrl,
                'splash' => (bool) config('ui.auth_splash.enabled', true),
            ]);
        }

        return redirect()->to($intended);
    }
}
