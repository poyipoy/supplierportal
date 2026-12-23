<?php

namespace App\Services\Auth;

use App\Events\AuthSecurityEvent;
use App\Models\AuthReconnectGrant;
use App\Models\User;
use App\Support\Auth\SessionLifecycle;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Manages server-side in-place session reconnection without full-page reload.
 *
 * A server-persisted grant record (`auth_reconnect_grants`) paired with an
 * encrypted, signed HttpOnly cookie (`adasi_reconnect_grant`) binds each grant
 * to user ID, `auth_session_version`, `auth_absolute_started_at`, active
 * `session_id`, device hash, and SSO authentication state. Reconnection consumes
 * and rotates the server grant atomically so replayed or revoked grants fail.
 */
class SessionReconnectService
{
    public const COOKIE_NAME = 'adasi_reconnect_grant';

    private const REVOKED_SESSION_CACHE_PREFIX = 'auth:revoked-sid:';

    public function __construct(
        private readonly KnownDeviceService $knownDevices,
    ) {}

    public function issueGrantCookie(
        Request $request,
        User $user,
        ?int $startedAt = null,
        ?string $sessionId = null,
        ?bool $ssoAuthenticated = null,
        ?AuthReconnectGrant $rotateFrom = null,
    ): void {
        $now = now();
        $nowTs = $now->timestamp;
        $abs = $startedAt ?? ($rotateFrom !== null
            ? max($nowTs - SessionLifecycle::absoluteTimeoutSeconds(), $rotateFrom->expires_at->timestamp - SessionLifecycle::absoluteTimeoutSeconds())
            : (int) ($request->hasSession()
                ? ($request->session()->get(SessionLifecycle::ABSOLUTE_STARTED_KEY) ?? $nowTs)
                : $nowTs));
        $sid = (string) ($sessionId ?? ($request->hasSession() ? $request->session()->getId() : ''));

        if ($sid === '') {
            return;
        }

        $deviceHash = $this->knownDevices->currentDeviceHash($request) ?? $rotateFrom?->device_hash;
        if (! is_string($deviceHash) || preg_match('/\A[a-f0-9]{64}\z/D', $deviceHash) !== 1) {
            return;
        }

        $ssoVerified = $ssoAuthenticated ?? ($rotateFrom?->sso_authenticated ?? $this->hasVerifiedSsoSession($request));
        $expiresAtTs = $abs + SessionLifecycle::absoluteTimeoutSeconds();
        $expiresAt = Carbon::createFromTimestamp($expiresAtTs);

        $plainToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $plainToken);

        DB::transaction(function () use ($user, $sid, $rotateFrom, $tokenHash, $deviceHash, $ssoVerified, $now, $expiresAt): void {
            if ($rotateFrom instanceof AuthReconnectGrant) {
                AuthReconnectGrant::query()
                    ->whereKey($rotateFrom->getKey())
                    ->whereNull('revoked_at')
                    ->update([
                        'revoked_at' => $now,
                        'revoked_reason' => 'rotated',
                        'last_used_at' => $now,
                    ]);
            }

            AuthReconnectGrant::query()
                ->where('user_id', $user->getKey())
                ->where('session_id', $sid)
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => $now,
                    'revoked_reason' => 'superseded',
                ]);

            AuthReconnectGrant::query()->create([
                'user_id' => $user->getKey(),
                'token_hash' => $tokenHash,
                'session_id' => $sid,
                'device_hash' => $deviceHash,
                'auth_session_version' => (int) $user->auth_session_version,
                'sso_authenticated' => (bool) $ssoVerified,
                'issued_at' => $now,
                'expires_at' => $expiresAt,
            ]);
        });

        $payload = [
            'tok' => $plainToken,
            'uid' => (int) $user->getKey(),
            'ver' => (int) $user->auth_session_version,
            'sid' => $sid,
            'dev' => $deviceHash,
            'abs' => $abs,
            'iat' => $nowTs,
        ];

        $encrypted = Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR));
        $lifetimeMinutes = max(1, (int) ceil(max(60, $expiresAtTs - $nowTs) / 60));

        Cookie::queue(Cookie::make(
            self::COOKIE_NAME,
            $encrypted,
            $lifetimeMinutes,
            (string) config('session.path', '/'),
            config('session.domain'),
            (bool) config('session.secure'),
            true,
            false,
            config('session.same_site', 'lax'),
        ));
    }

    public function ensureGrantForIdleTermination(
        Request $request,
        User $user,
        int $startedAt,
        string $sessionId,
    ): void {
        if ($sessionId === '') {
            return;
        }

        $decoded = $this->decodeGrantCookie($request);
        if ($decoded !== null) {
            $grant = $this->findActiveGrantForDecodedPayload($decoded, $user, $sessionId);

            if ($grant instanceof AuthReconnectGrant) {
                if ($this->hasVerifiedSsoSession($request) && ! $grant->sso_authenticated) {
                    $grant->forceFill(['sso_authenticated' => true])->save();
                }

                return;
            }
        }

        $this->issueGrantCookie($request, $user, $startedAt, $sessionId);
    }

    public function markGrantSsoAuthenticated(Request $request, User $user): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $sessionId = $request->session()->getId();
        if ($sessionId === '') {
            return;
        }

        AuthReconnectGrant::query()
            ->where('user_id', $user->getKey())
            ->where('session_id', $sessionId)
            ->whereNull('revoked_at')
            ->update(['sso_authenticated' => true]);
    }

    public function refreshCurrentSessionGrant(Request $request, User $user, ?string $previousSessionId = null): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $sessionId = $request->session()->getId();
        if ($sessionId === '') {
            return;
        }

        $lookupSessionIds = array_values(array_unique(array_filter(
            [$previousSessionId, $sessionId],
            static fn (mixed $id): bool => is_string($id) && $id !== '',
        )));

        $existing = AuthReconnectGrant::query()
            ->where('user_id', $user->getKey())
            ->whereIn('session_id', $lookupSessionIds)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if (! $existing instanceof AuthReconnectGrant) {
            return;
        }

        $startedAt = $request->session()->get(SessionLifecycle::ABSOLUTE_STARTED_KEY);
        $resolvedStart = is_numeric($startedAt)
            ? (int) $startedAt
            : ($existing->expires_at->timestamp - SessionLifecycle::absoluteTimeoutSeconds());

        $this->issueGrantCookie(
            $request,
            $user,
            $resolvedStart,
            $sessionId,
            $existing->sso_authenticated,
            $existing,
        );
    }

    public function forgetGrantCookie(): void
    {
        Cookie::queue(Cookie::forget(
            self::COOKIE_NAME,
            (string) config('session.path', '/'),
            config('session.domain'),
        ));
    }

    public function revokeGrantFromCookie(Request $request, string $reason = 'reauth_requested'): ?int
    {
        $this->forgetGrantCookie();

        $decoded = $this->decodeGrantCookie($request);
        if ($decoded === null) {
            return null;
        }

        $grant = AuthReconnectGrant::query()
            ->where('user_id', $decoded['uid'])
            ->where('token_hash', hash('sha256', $decoded['tok']))
            ->first();

        if (! $grant instanceof AuthReconnectGrant) {
            return null;
        }

        if ($grant->revoked_at === null) {
            $grant->forceFill([
                'revoked_at' => now(),
                'revoked_reason' => $reason,
            ])->save();
        }

        $sessionId = $decoded['sid'] !== '' ? $decoded['sid'] : (string) $grant->session_id;
        if ($sessionId !== '') {
            $this->markSessionRevoked($sessionId, $reason);
        }

        return (int) $grant->user_id;
    }

    public function markSessionRevoked(?string $sessionId, string $reason = 'session_revoked'): void
    {
        if (! is_string($sessionId) || $sessionId === '') {
            return;
        }

        Cache::put(
            self::REVOKED_SESSION_CACHE_PREFIX.hash('sha256', $sessionId),
            true,
            SessionLifecycle::absoluteTimeoutSeconds(),
        );

        AuthReconnectGrant::query()
            ->where('session_id', $sessionId)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => now(),
                'revoked_reason' => $reason,
            ]);
    }

    /**
     * @param  list<string>  $sessionIds
     */
    public function markSessionsRevoked(array $sessionIds, string $reason = 'session_revoked'): void
    {
        $ids = array_values(array_filter(
            $sessionIds,
            static fn (mixed $id): bool => is_string($id) && $id !== '',
        ));

        if ($ids === []) {
            return;
        }

        foreach ($ids as $sessionId) {
            Cache::put(
                self::REVOKED_SESSION_CACHE_PREFIX.hash('sha256', $sessionId),
                true,
                SessionLifecycle::absoluteTimeoutSeconds(),
            );
        }

        AuthReconnectGrant::query()
            ->whereIn('session_id', $ids)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => now(),
                'revoked_reason' => $reason,
            ]);
    }

    public function revokeOtherGrants(User $user, ?string $keepSessionId = null, string $reason = 'other_sessions_revoked'): int
    {
        $query = AuthReconnectGrant::query()
            ->where('user_id', $user->getKey())
            ->whereNull('revoked_at');

        if (is_string($keepSessionId) && $keepSessionId !== '') {
            $query->where('session_id', '!=', $keepSessionId);
        }

        return $query->update([
            'revoked_at' => now(),
            'revoked_reason' => $reason,
        ]);
    }

    /**
     * @return list<string> session IDs associated with the revoked device grants
     */
    public function revokeForDevice(User $user, string $deviceHash, string $reason = 'known_device_revoked'): array
    {
        if ($deviceHash === '') {
            return [];
        }

        $query = AuthReconnectGrant::query()
            ->where('user_id', $user->getKey())
            ->where('device_hash', $deviceHash)
            ->whereNull('revoked_at');

        $sessionIds = $query->pluck('session_id')
            ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
            ->unique()
            ->values()
            ->all();

        $query->update([
            'revoked_at' => now(),
            'revoked_reason' => $reason,
        ]);

        return $sessionIds;
    }

    public function isSessionRevoked(?string $sessionId): bool
    {
        if (! is_string($sessionId) || $sessionId === '') {
            return false;
        }

        if (Cache::get(self::REVOKED_SESSION_CACHE_PREFIX.hash('sha256', $sessionId)) === true) {
            return true;
        }

        return AuthReconnectGrant::query()
            ->where('session_id', $sessionId)
            ->whereNull('revoked_at')
            ->doesntExist()
            && AuthReconnectGrant::query()
                ->where('session_id', $sessionId)
                ->whereNotNull('revoked_at')
                ->where('revoked_reason', '!=', 'superseded')
                ->exists();
    }

    /**
     * Inspect whether the current request holds a live session or a valid reconnect
     * grant cookie within the absolute timeout window.
     *
     * @return array{valid: bool, reason: string, user: ?User, started_at: ?int}
     */
    public function inspectGrant(Request $request): array
    {
        $result = $this->inspectGrantWithModel($request);

        return [
            'valid' => $result['valid'],
            'reason' => $result['reason'],
            'user' => $result['user'],
            'started_at' => $result['started_at'],
        ];
    }

    /**
     * Re-establish or refresh the user's session in place without page reload.
     *
     * @return array{ok: bool, user: ?User, reason: string}
     */
    public function attemptReconnect(Request $request): array
    {
        $recalledUser = $request->user();
        $recalledViaRemember = $recalledUser instanceof User && Auth::guard('web')->viaRemember();
        if ($recalledViaRemember) {
            app(RememberTokenService::class)->revokeCurrentRecallerCookie($request, $recalledUser);
        }

        $inspection = $this->inspectGrantWithModel($request);

        if (! $inspection['valid'] || ! $inspection['user'] instanceof User) {
            $this->rejectReconnect($request);

            return [
                'ok' => false,
                'user' => null,
                'reason' => $inspection['reason'],
            ];
        }

        $user = $inspection['user'];
        $grant = $inspection['grant'];
        $startedAt = $inspection['started_at'] ?? now()->timestamp;
        $now = now();
        $nowTs = $now->timestamp;

        $ssoAuthenticated = $grant instanceof AuthReconnectGrant
            ? (bool) $grant->sso_authenticated
            : $this->hasVerifiedSsoSession($request);

        $consumed = true;
        $lockedGrant = null;

        if ($grant instanceof AuthReconnectGrant) {
            $consumed = DB::transaction(function () use ($grant, $user, $now, $nowTs, &$lockedGrant): bool {
                $row = AuthReconnectGrant::query()
                    ->whereKey($grant->getKey())
                    ->where('user_id', $user->getKey())
                    ->lockForUpdate()
                    ->first();

                if (! $row instanceof AuthReconnectGrant
                    || $row->revoked_at !== null
                    || $row->expires_at->timestamp <= $nowTs
                    || (int) $row->auth_session_version !== (int) $user->auth_session_version) {
                    return false;
                }

                $updated = AuthReconnectGrant::query()
                    ->whereKey($row->getKey())
                    ->whereNull('revoked_at')
                    ->update([
                        'revoked_at' => $now,
                        'revoked_reason' => 'rotated',
                        'last_used_at' => $now,
                    ]);

                $lockedGrant = $row;

                return $updated === 1;
            });
        }

        if (! $consumed) {
            $this->rejectReconnect($request);

            return [
                'ok' => false,
                'user' => null,
                'reason' => 'session_revoked',
            ];
        }

        $oldSessionId = $request->hasSession() ? $request->session()->getId() : '';
        $previousGrantSessionId = $lockedGrant instanceof AuthReconnectGrant ? (string) $lockedGrant->session_id : '';

        $request->attributes->set('auth_security.suppress_login_audit', true);

        if ($recalledViaRemember || ! $request->user() instanceof User || ! $request->user()->is($user)) {
            Auth::guard('web')->login($user);
        }

        if ($recalledViaRemember) {
            $guard = Auth::guard('web');
            if ($guard instanceof SessionGuard) {
                $guard->getCookieJar()->queue($guard->getCookieJar()->forget($guard->getRecallerName()));
            }
        }

        $request->session()->regenerate(true);
        $request->session()->regenerateToken();

        $deviceHash = $this->knownDevices->currentDeviceHash($request) ?? $lockedGrant?->device_hash;
        $newSessionId = $request->session()->getId();

        $rememberTokens = app(RememberTokenService::class);
        foreach (array_unique(array_filter([$oldSessionId, $previousGrantSessionId])) as $priorSessionId) {
            if ($priorSessionId !== $newSessionId) {
                $rememberTokens->rebindSession($user, $priorSessionId, $newSessionId);
            }
        }
        $sessionPayload = [
            'auth_session_version' => (int) $user->auth_session_version,
            SessionLifecycle::ABSOLUTE_STARTED_KEY => $startedAt,
            SessionLifecycle::LAST_ACTIVITY_KEY => $nowTs,
        ];

        if (is_string($deviceHash) && $deviceHash !== '') {
            $sessionPayload['auth_security.device_hash'] = $deviceHash;
            $request->attributes->set('auth_security.device_hash', $deviceHash);
        }

        if (config('sso.enabled') && $ssoAuthenticated) {
            $sessionPayload['sso.verified_at'] = $nowTs;
            $sessionPayload['sso.client_id'] = (string) config('sso.client_id');
        }

        $request->session()->put($sessionPayload);

        SessionLifecycle::markSessionMutated($request);
        $this->issueGrantCookie(
            $request,
            $user,
            $startedAt,
            $newSessionId,
            $ssoAuthenticated,
        );

        $sessions = app(SessionInventoryService::class);
        if (is_string($deviceHash) && $deviceHash !== '') {
            $sessions->bindDeviceHash($newSessionId, (int) $user->getKey(), $deviceHash);
        }

        $evicted = $sessions->enforceConcurrentLimit($user, $newSessionId);
        if ($evicted > 0) {
            event(new AuthSecurityEvent('concurrent_session_limit_enforced', $user, metadata: [
                'count' => $evicted,
                'reason' => 'session_reconnect',
            ]));
        }

        event(new AuthSecurityEvent('session_reconnected', $user, metadata: [
            'reason' => 'idle_reconnect',
        ]));

        return [
            'ok' => true,
            'user' => $user,
            'reason' => 'reconnected',
        ];
    }

    /**
     * @return array{valid: bool, reason: string, user: ?User, started_at: ?int, grant: ?AuthReconnectGrant}
     */
    private function inspectGrantWithModel(Request $request): array
    {
        $now = now()->timestamp;
        $absoluteSeconds = SessionLifecycle::absoluteTimeoutSeconds();

        $liveUser = $request->user();
        $viaRemember = $liveUser instanceof User && Auth::guard('web')->viaRemember();

        if ($liveUser instanceof User && ! $viaRemember) {
            if (! $liveUser->isAuthenticationEligible()) {
                return ['valid' => false, 'reason' => 'account_deactivated', 'user' => null, 'started_at' => null, 'grant' => null];
            }

            $sessionId = $request->hasSession() ? $request->session()->getId() : '';
            $sessionVersion = $request->hasSession()
                ? $request->session()->get('auth_session_version')
                : null;

            if ($this->isSessionRevoked($sessionId)
                || $sessionVersion === null
                || (int) $sessionVersion !== (int) $liveUser->auth_session_version) {
                return ['valid' => false, 'reason' => 'session_revoked', 'user' => null, 'started_at' => null, 'grant' => null];
            }

            $startedAtRaw = $request->hasSession()
                ? $request->session()->get(SessionLifecycle::ABSOLUTE_STARTED_KEY)
                : null;

            if (! is_numeric($startedAtRaw)) {
                return ['valid' => false, 'reason' => 'session_revoked', 'user' => null, 'started_at' => null, 'grant' => null];
            }

            $startedAt = (int) $startedAtRaw;

            if (($startedAt + $absoluteSeconds) <= $now) {
                return ['valid' => false, 'reason' => 'absolute_timeout', 'user' => null, 'started_at' => null, 'grant' => null];
            }

            $grant = null;
            $decoded = $this->decodeGrantCookie($request);
            if ($decoded !== null) {
                $grant = $this->findActiveGrantForDecodedPayload($decoded, $liveUser, $sessionId);
            }

            return [
                'valid' => true,
                'reason' => 'idle_timeout',
                'user' => $liveUser,
                'started_at' => $startedAt,
                'grant' => $grant,
            ];
        }

        $decoded = $this->decodeGrantCookie($request);
        if ($decoded === null) {
            return [
                'valid' => false,
                'reason' => $viaRemember ? 'idle_timeout' : 'session_ended',
                'user' => null,
                'started_at' => null,
                'grant' => null,
            ];
        }

        $plainToken = $decoded['tok'];
        $userId = (int) $decoded['uid'];
        $version = (int) $decoded['ver'];
        $startedAt = (int) $decoded['abs'];
        $sessionId = $decoded['sid'];
        $deviceHash = $decoded['dev'];

        if ($this->isSessionRevoked($sessionId)) {
            return ['valid' => false, 'reason' => 'session_revoked', 'user' => null, 'started_at' => null, 'grant' => null];
        }

        $user = User::query()->find($userId);
        if (! $user instanceof User || ! $user->isAuthenticationEligible()) {
            return ['valid' => false, 'reason' => 'account_deactivated', 'user' => null, 'started_at' => null, 'grant' => null];
        }

        if ($version !== (int) $user->auth_session_version) {
            return ['valid' => false, 'reason' => 'session_revoked', 'user' => null, 'started_at' => null, 'grant' => null];
        }

        $grant = AuthReconnectGrant::query()
            ->where('user_id', $user->getKey())
            ->where('token_hash', hash('sha256', $plainToken))
            ->first();

        if (! $grant instanceof AuthReconnectGrant
            || $grant->revoked_at !== null
            || (int) $grant->auth_session_version !== (int) $user->auth_session_version
            || ! hash_equals((string) $grant->session_id, $sessionId)) {
            return ['valid' => false, 'reason' => 'session_revoked', 'user' => null, 'started_at' => null, 'grant' => null];
        }

        if ($grant->expires_at->timestamp <= $now || ($startedAt + $absoluteSeconds) <= $now) {
            return ['valid' => false, 'reason' => 'absolute_timeout', 'user' => null, 'started_at' => null, 'grant' => null];
        }

        $expectedDeviceHash = is_string($grant->device_hash) && preg_match('/\A[a-f0-9]{64}\z/D', $grant->device_hash) === 1
            ? $grant->device_hash
            : null;

        if ($expectedDeviceHash === null) {
            return ['valid' => false, 'reason' => 'session_revoked', 'user' => null, 'started_at' => null, 'grant' => null];
        }

        if ($deviceHash !== '' && ! hash_equals($expectedDeviceHash, $deviceHash)) {
            return ['valid' => false, 'reason' => 'session_revoked', 'user' => null, 'started_at' => null, 'grant' => null];
        }

        $currentDeviceHash = $this->knownDevices->currentDeviceHash($request);
        if ($currentDeviceHash === null || ! hash_equals($expectedDeviceHash, $currentDeviceHash)) {
            return ['valid' => false, 'reason' => 'session_revoked', 'user' => null, 'started_at' => null, 'grant' => null];
        }

        $deviceExists = DB::table('auth_known_devices')
            ->where('user_id', $user->getKey())
            ->where('device_hash', $expectedDeviceHash)
            ->exists();

        if (! $deviceExists) {
            return ['valid' => false, 'reason' => 'session_revoked', 'user' => null, 'started_at' => null, 'grant' => null];
        }

        return [
            'valid' => true,
            'reason' => 'idle_timeout',
            'user' => $user,
            'started_at' => $startedAt,
            'grant' => $grant,
        ];
    }

    /**
     * @return array{tok: string, uid: int, ver: int, abs: int, sid: string, dev: string}|null
     */
    private function decodeGrantCookie(Request $request): ?array
    {
        $rawCookie = $request->cookie(self::COOKIE_NAME);
        if (! is_string($rawCookie) || $rawCookie === '') {
            return null;
        }

        try {
            $decoded = json_decode(Crypt::decryptString($rawCookie), true, 16, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        if (! is_array($decoded)
            || ! isset($decoded['tok'], $decoded['uid'], $decoded['ver'], $decoded['abs'])
            || ! is_string($decoded['tok'])
            || $decoded['tok'] === ''
            || ! is_numeric($decoded['uid'])
            || ! is_numeric($decoded['ver'])
            || ! is_numeric($decoded['abs'])) {
            return null;
        }

        return [
            'tok' => $decoded['tok'],
            'uid' => (int) $decoded['uid'],
            'ver' => (int) $decoded['ver'],
            'abs' => (int) $decoded['abs'],
            'sid' => is_string($decoded['sid'] ?? null) ? $decoded['sid'] : '',
            'dev' => is_string($decoded['dev'] ?? null) ? $decoded['dev'] : '',
        ];
    }

    /**
     * @param  array{tok: string, uid: int, ver: int, abs: int, sid: string, dev: string}  $decoded
     */
    private function findActiveGrantForDecodedPayload(array $decoded, User $user, string $sessionId): ?AuthReconnectGrant
    {
        if ($decoded['uid'] !== (int) $user->getKey()
            || $decoded['ver'] !== (int) $user->auth_session_version
            || ! hash_equals($decoded['sid'], $sessionId)) {
            return null;
        }

        return AuthReconnectGrant::query()
            ->where('user_id', $user->getKey())
            ->where('session_id', $sessionId)
            ->where('token_hash', hash('sha256', $decoded['tok']))
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first();
    }

    private function hasVerifiedSsoSession(Request $request): bool
    {
        if (! config('sso.enabled') || ! $request->hasSession()) {
            return false;
        }

        $verified = $request->session()->get('sso.verified_at');
        $now = now()->timestamp; // biz-time:ignore session verification is an instant

        return is_int($verified)
            && $verified > 0
            && $verified <= $now
            && ($verified + SessionLifecycle::absoluteTimeoutSeconds()) > $now
            && $request->session()->get('sso.client_id') === (string) config('sso.client_id');
    }

    private function rejectReconnect(Request $request): void
    {
        $this->forgetGrantCookie();

        $user = $request->user();
        if ($user instanceof User) {
            app(RememberTokenService::class)->revokeCurrentRecallerCookie($request, $user);
            $request->attributes->set('auth_security.suppress_logout_audit', true);
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        SessionLifecycle::markSessionMutated($request);
    }
}
