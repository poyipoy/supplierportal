<?php

namespace App\Services\Auth;

use App\Events\AuthSecurityEvent;
use App\Models\AuthRememberToken;
use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use SensitiveParameter;

class RememberTokenService
{
    /** Bounds for auth_security.remember.lifetime_minutes: one hour, and Laravel's own default of 400 days. */
    private const MIN_LIFETIME_MINUTES = 60;

    private const MAX_LIFETIME_MINUTES = 576000;

    public const RECALLED_TOKEN_ATTR = 'auth_security.recalled_token_id';

    public const ISSUED_COOKIE_ATTR = 'auth_security.issued_per_device_remember';

    /** Whether accounts with this role may stay signed in at all. */
    public function isAllowedFor(User $user): bool
    {
        return ! in_array(
            $user->role,
            (array) config('auth_security.remember.disallowed_roles', ['admin', 'finance']),
            true,
        );
    }

    public function issueForSession(
        Request $request,
        User $user,
        string $sessionId,
        ?string $deviceHash = null,
    ): void {
        $guard = Auth::guard('web');

        if (! $guard instanceof SessionGuard || ! $this->isAllowedFor($user)) {
            return;
        }

        $plainToken = Str::random(60);
        $now = now();

        // Remove any prior token bound to the exact same session ID before issuing a fresh one.
        AuthRememberToken::query()
            ->where('user_id', $user->getKey())
            ->where('session_id', $sessionId)
            ->delete();

        AuthRememberToken::query()->create([
            'user_id' => $user->getKey(),
            'token_hash' => hash('sha256', $plainToken),
            'session_id' => $sessionId,
            'device_hash' => $deviceHash,
            'ip_address' => $request->ip() ?: null,
            'user_agent' => Str::limit((string) $request->userAgent(), 512, '') ?: null,
            'last_used_at' => $now,
            'expires_at' => $now->copy()->addMinutes($this->lifetimeMinutes()),
        ]);

        $this->queueRecallerCookie($guard, $user, $plainToken);
        $request->attributes->set(self::ISSUED_COOKIE_ATTR, true);
    }

    public function resolveUserByToken(
        int|string $identifier,
        #[SensitiveParameter] string $plainToken,
    ): ?User {
        if ($plainToken === '') {
            return null;
        }

        $tokenHash = hash('sha256', $plainToken);

        $record = AuthRememberToken::query()
            ->where('user_id', $identifier)
            ->where('token_hash', $tokenHash)
            ->where('expires_at', '>', now())
            // Also ends tokens that were issued while the lifetime was longer.
            ->where('created_at', '>', now()->subMinutes($this->lifetimeMinutes()))
            ->first();

        if (! $record instanceof AuthRememberToken) {
            return null;
        }

        $user = User::query()->find($identifier);

        if (! $user instanceof User || ! $user->isAuthenticationEligible()) {
            return null;
        }

        if (! $this->isAllowedFor($user)) {
            // The role changed after the sign-in: end it in every browser, not only in this one.
            $this->revokeOtherTokens($user);
            $this->refuseRecall($record, $user, 'role_not_allowed');

            return null;
        }

        $request = app()->bound('request') ? request() : null;
        $deviceHash = $request instanceof Request
            ? app(KnownDeviceService::class)->cookieDeviceHash($request)
            : null;

        if ($deviceHash === null || ! hash_equals((string) $record->device_hash, $deviceHash)) {
            // Keep the token: a copy used elsewhere must not sign the owner out of their own browser.
            $this->refuseRecall($record, $user, 'device_mismatch');

            return null;
        }

        $record->forceFill([
            'last_used_at' => now(),
            'ip_address' => $request->ip() ?: $record->ip_address,
        ])->saveQuietly();

        $request->attributes->set(self::RECALLED_TOKEN_ATTR, $record->getKey());

        return $user;
    }

    public function bindToCurrentSession(Request $request, User $user): void
    {
        $tokenId = $request->attributes->get(self::RECALLED_TOKEN_ATTR);

        if (! is_int($tokenId) && ! is_string($tokenId)) {
            return;
        }

        $sessionId = $request->session()->getId();

        if ($sessionId === '') {
            return;
        }

        AuthRememberToken::query()
            ->whereKey($tokenId)
            ->where('user_id', $user->getKey())
            ->update([
                'session_id' => $sessionId,
                'last_used_at' => now(),
                'ip_address' => $request->ip() ?: null,
            ]);
    }

    public function rebindSession(User $user, string $oldSessionId, string $newSessionId): int
    {
        if ($oldSessionId === '' || $newSessionId === '' || hash_equals($oldSessionId, $newSessionId)) {
            return 0;
        }

        return AuthRememberToken::query()
            ->where('user_id', $user->getKey())
            ->where('session_id', $oldSessionId)
            ->update([
                'session_id' => $newSessionId,
                'last_used_at' => now(),
            ]);
    }

    public function revokeRecalledToken(Request $request, User $user): void
    {
        $tokenId = $request->attributes->get(self::RECALLED_TOKEN_ATTR);

        if (! is_int($tokenId) && ! is_string($tokenId)) {
            return;
        }

        AuthRememberToken::query()
            ->whereKey($tokenId)
            ->where('user_id', $user->getKey())
            ->delete();
    }

    public function revokeCurrentRecallerCookie(Request $request, User $user): void
    {
        $this->revokeRecalledToken($request, $user);

        $guard = Auth::guard('web');

        if (! $guard instanceof SessionGuard) {
            return;
        }

        $rawCookie = $request->cookie($guard->getRecallerName());

        if (! is_string($rawCookie) || $rawCookie === '') {
            return;
        }

        $parts = explode('|', $rawCookie, 3);

        if (count($parts) !== 3 || (string) $parts[0] !== (string) $user->getAuthIdentifier() || $parts[1] === '') {
            return;
        }

        AuthRememberToken::query()
            ->where('user_id', $user->getKey())
            ->where('token_hash', hash('sha256', $parts[1]))
            ->delete();
    }

    /**
     * @param  list<string>  $sessionIds
     */
    public function revokeForSessions(User $user, array $sessionIds): int
    {
        $ids = array_values(array_filter($sessionIds, fn ($id): bool => is_string($id) && $id !== ''));

        if ($ids === []) {
            return 0;
        }

        return AuthRememberToken::query()
            ->where('user_id', $user->getKey())
            ->whereIn('session_id', $ids)
            ->delete();
    }

    /**
     * @return list<string> session IDs associated with the revoked device tokens
     */
    public function revokeForDevice(User $user, string $deviceHash): array
    {
        $query = AuthRememberToken::query()
            ->where('user_id', $user->getKey())
            ->where('device_hash', $deviceHash);

        $sessionIds = $query->pluck('session_id')
            ->filter(fn ($id): bool => is_string($id) && $id !== '')
            ->values()
            ->all();

        $query->delete();

        return $sessionIds;
    }

    public function revokeOtherTokens(User $user, ?string $keepSessionId = null): int
    {
        $query = AuthRememberToken::query()->where('user_id', $user->getKey());

        if (is_string($keepSessionId) && $keepSessionId !== '') {
            $query->where(function ($builder) use ($keepSessionId): void {
                $builder->whereNull('session_id')
                    ->orWhere('session_id', '!=', $keepSessionId);
            });
        }

        return $query->delete();
    }

    public function requeueCurrentSessionCookie(Request $request, User $user): void
    {
        $guard = Auth::guard('web');

        if (! $guard instanceof SessionGuard) {
            return;
        }

        $recallerName = $guard->getRecallerName();

        if (! $request->cookies->has($recallerName) && ! $guard->getCookieJar()->hasQueued($recallerName)) {
            return;
        }

        if ($request->attributes->get(self::ISSUED_COOKIE_ATTR) === true) {
            return;
        }

        if (! $this->isAllowedFor($user)) {
            $this->revokeOtherTokens($user);
            $this->forgetRecallerCookie($guard);

            return;
        }

        $sessionId = $request->session()->getId();
        $hasPerDeviceToken = $sessionId !== '' && AuthRememberToken::query()
            ->where('user_id', $user->getKey())
            ->where('session_id', $sessionId)
            ->where('expires_at', '>', now())
            ->exists();

        if ($hasPerDeviceToken) {
            // Re-issue a fresh per-device token for the current session so any
            // password update refreshes the recaller hash segment too.
            $deviceHash = app(KnownDeviceService::class)->currentDeviceHash($request);
            $this->issueForSession($request, $user, $sessionId, $deviceHash);

            return;
        }

        $this->forgetRecallerCookie($guard);
    }

    private function queueRecallerCookie(SessionGuard $guard, User $user, string $plainToken): void
    {
        $cookies = $guard->getCookieJar();
        $cookies->queue($cookies->make(
            $guard->getRecallerName(),
            $user->getAuthIdentifier().'|'.$plainToken.'|'.$guard->hashPasswordForCookie($user->getAuthPassword()),
            $this->lifetimeMinutes(),
        ));
    }

    private function forgetRecallerCookie(SessionGuard $guard): void
    {
        $guard->getCookieJar()->queue($guard->getCookieJar()->forget($guard->getRecallerName()));
    }

    /**
     * Drop the cookie and audit why it was refused. A page sends several requests at once, so one
     * entry per token and hour is enough.
     */
    private function refuseRecall(AuthRememberToken $token, User $user, string $reason): void
    {
        $guard = Auth::guard('web');

        if ($guard instanceof SessionGuard) {
            $this->forgetRecallerCookie($guard);
        }

        if (Cache::add('auth-remember:refused:'.$token->getKey(), true, 3600)) {
            event(new AuthSecurityEvent('remember_token_rejected', $user, metadata: ['reason' => $reason]));
        }
    }

    private function lifetimeMinutes(): int
    {
        return min(self::MAX_LIFETIME_MINUTES, max(
            self::MIN_LIFETIME_MINUTES,
            (int) config('auth_security.remember.lifetime_minutes', 43200),
        ));
    }
}
