<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class EnsurePendingTwoFactorChallenge
{
    public function __construct(private readonly TwoFactorService $twoFactor) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->twoFactor->rejectAuthenticatedLogin($request);

        $pending = $this->twoFactor->pendingLogin($request);
        $lifetime = (int) config('auth_security.two_factor.pending_lifetime_seconds', 600);

        if ($pending === null || ! isset($pending['user_id'], $pending['started_at'])
            || ((int) $pending['started_at'] + $lifetime) < now()->timestamp) {
            return $this->rejectPendingChallenge($request);
        }

        $pendingUser = User::query()->find($pending['user_id']);
        if (! $this->twoFactor->isPendingLoginValidFor($pending, $pendingUser)) {
            return $this->rejectPendingChallenge($request);
        }

        return $next($request);
    }

    private function rejectPendingChallenge(Request $request): Response
    {
        $this->twoFactor->forgetPendingLogin($request);

        if ($request->expectsJson()) {
            throw ValidationException::withMessages(['email' => trans('auth.failed')]);
        }

        return redirect()->route('login')->withErrors(['email' => trans('auth.failed')]);
    }
}
