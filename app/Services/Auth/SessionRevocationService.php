<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Support\Auth\SessionLifecycle;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SessionRevocationService
{
    public function __construct(private readonly RememberTokenService $rememberTokens) {}

    public function revokeOtherSessions(User $user, ?Request $request = null, bool $rotateRememberToken = true): int
    {
        $user->forceFill([
            'auth_session_version' => ((int) $user->auth_session_version) + 1,
            'remember_token' => $rotateRememberToken ? Str::random(60) : $user->getRememberToken(),
        ])->saveQuietly();

        $isCurrentSessionOwner = $request?->user()?->is($user) && $request->hasSession();
        $oldSessionId = $isCurrentSessionOwner ? $request->session()->getId() : null;
        $keepSessionId = $oldSessionId;

        if ($isCurrentSessionOwner) {
            $request->session()->regenerate(true);
            $request->session()->regenerateToken();
            $keepSessionId = $request->session()->getId();

            if (is_string($oldSessionId) && $oldSessionId !== '' && $keepSessionId !== '') {
                $this->rememberTokens->rebindSession($user, $oldSessionId, $keepSessionId);
            }
        }

        $this->rememberTokens->revokeOtherTokens($user, $keepSessionId);
        app(SessionInventoryService::class)->revokeOtherSessions($user, $keepSessionId);

        if ($isCurrentSessionOwner) {
            $request->session()->put('auth_session_version', (int) $user->auth_session_version);
            SessionLifecycle::markSessionMutated($request);

            $reconnect = app(SessionReconnectService::class);
            $reconnect->refreshCurrentSessionGrant($request, $user, $oldSessionId);
            $reconnect->revokeOtherGrants($user, $keepSessionId, 'other_sessions_revoked');

            $deviceHash = app(KnownDeviceService::class)->currentDeviceHash($request);
            if (is_string($deviceHash) && $deviceHash !== '' && is_string($keepSessionId) && $keepSessionId !== '') {
                app(SessionInventoryService::class)->bindDeviceHash($keepSessionId, (int) $user->getKey(), $deviceHash);
            }

            if ($rotateRememberToken) {
                $this->rememberTokens->requeueCurrentSessionCookie($request, $user);
            }
        } else {
            app(SessionReconnectService::class)->revokeOtherGrants($user, null, 'other_sessions_revoked');
        }

        return (int) $user->auth_session_version;
    }

    /**
     * Revoke remember tokens for specific evicted or manually signed-out
     * sessions. Falls back to rotating the legacy single users.remember_token
     * only when none of those sessions held a per-device token row.
     *
     * @param  list<string>  $sessionIds
     */
    public function revokeSessionRememberTokens(User $user, array $sessionIds, ?Request $request = null): void
    {
        $revokedPerDevice = $this->rememberTokens->revokeForSessions($user, $sessionIds);

        if ($revokedPerDevice === 0 && $user->getRememberToken() !== null) {
            $this->invalidateRememberTokens($user, $request);
        }
    }

    /**
     * Legacy shared remember-token rotation (kept for pre-migration sessions
     * and full logout-other-devices invalidation).
     */
    public function invalidateRememberTokens(User $user, ?Request $request = null): void
    {
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        if (! $request instanceof Request) {
            return;
        }

        if ($request->attributes->get(RememberTokenService::ISSUED_COOKIE_ATTR) === true) {
            return;
        }

        $this->rememberTokens->requeueCurrentSessionCookie($request, $user);
    }
}
