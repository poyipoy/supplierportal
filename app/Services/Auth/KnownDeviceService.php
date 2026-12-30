<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class KnownDeviceService
{
    public function registerOrTouch(Request $request, User $user): bool
    {
        $token = $this->validToken($request->cookie($this->cookieName()))
            ?? bin2hex(random_bytes(32));

        $this->queueCookie($token);

        $deviceHash = hash('sha256', $token);
        $request->attributes->set('auth_security.device_hash', $deviceHash);
        if ($request->hasSession()) {
            $request->session()->put('auth_security.device_hash', $deviceHash);
        }
        $seenAt = now();
        $metadata = [
            'last_ip_address' => $request->ip() ?: null,
            'last_user_agent' => $this->userAgent($request),
            'last_seen_at' => $seenAt,
        ];

        try {
            $inserted = DB::table('auth_known_devices')->insertOrIgnore([
                'user_id' => $user->getKey(),
                'device_hash' => $deviceHash,
                'first_seen_at' => $seenAt,
                ...$metadata,
            ]);

            if ($inserted === 0) {
                DB::table('auth_known_devices')
                    ->where('user_id', $user->getKey())
                    ->where('device_hash', $deviceHash)
                    ->update($metadata);
            }

            return $inserted === 1;
        } catch (Throwable $exception) {
            Log::warning('Known-device registration failed.', [
                'user_id' => $user->getKey(),
                'exception_class' => $exception::class,
            ]);

            return false;
        }
    }

    public function currentDeviceHash(Request $request): ?string
    {
        $attr = $request->attributes->get('auth_security.device_hash');
        if (is_string($attr) && preg_match('/\A[a-f0-9]{64}\z/D', $attr) === 1) {
            return $attr;
        }

        $cookieHash = $this->cookieDeviceHash($request);
        if ($cookieHash !== null) {
            return $cookieHash;
        }

        if ($request->hasSession()) {
            $sessionHash = $request->session()->get('auth_security.device_hash');
            if (is_string($sessionHash) && preg_match('/\A[a-f0-9]{64}\z/D', $sessionHash) === 1) {
                return $sessionHash;
            }
        }

        return null;
    }

    /**
     * The device this browser proves with its own HttpOnly cookie. Unlike currentDeviceHash() it never
     * falls back to the session, so use it where a missing cookie must count as an unknown device.
     */
    public function cookieDeviceHash(Request $request): ?string
    {
        $token = $this->validToken($request->cookie($this->cookieName()));

        return $token === null ? null : hash('sha256', $token);
    }

    /**
     * Whether this browser has signed in before to the account with this email, and that account may
     * sign in now. One query answers it, so an unknown email takes no longer than a known one.
     */
    public function isKnownForEligibleAccount(Request $request, string $email): bool
    {
        $deviceHash = $this->cookieDeviceHash($request);

        if ($deviceHash === null) {
            return false;
        }

        $user = User::query()
            ->where('email', $email)
            ->whereExists(fn (Builder $devices) => $devices
                ->from('auth_known_devices')
                ->whereColumn('auth_known_devices.user_id', 'users.id')
                ->where('auth_known_devices.device_hash', $deviceHash))
            ->first();

        // The database also matches emails that differ only in accents or case.
        return $user instanceof User
            && hash_equals(Str::lower(trim((string) $user->email)), $email)
            && $user->isAuthenticationEligible();
    }

    public function devicesFor(User $user, ?string $currentDeviceHash): Collection
    {
        return DB::table('auth_known_devices')
            ->where('user_id', $user->getKey())
            ->orderByDesc('last_seen_at')
            ->limit(25)
            ->get(['device_hash', 'last_ip_address', 'last_user_agent', 'first_seen_at', 'last_seen_at'])
            ->map(function (object $device) use ($currentDeviceHash): object {
                $isCurrent = $currentDeviceHash !== null
                    && hash_equals($currentDeviceHash, (string) $device->device_hash);

                return (object) [
                    'revocation_token' => $isCurrent ? null : Crypt::encryptString((string) $device->device_hash),
                    'is_current' => $isCurrent,
                    'device_label' => self::deviceLabel($device->last_user_agent),
                    'last_ip_address' => $device->last_ip_address,
                    'last_user_agent' => (string) $device->last_user_agent,
                    'first_seen_at' => Carbon::parse($device->first_seen_at),
                    'last_seen_at' => Carbon::parse($device->last_seen_at),
                ];
            });
    }

    public function revoke(User $user, string $deviceHash): bool
    {
        return DB::transaction(function () use ($user, $deviceHash): bool {
            $deleted = DB::table('auth_known_devices')
                ->where('user_id', $user->getKey())
                ->where('device_hash', $deviceHash)
                ->delete() > 0;

            if (! $deleted) {
                return false;
            }

            $rememberSessionIds = app(RememberTokenService::class)->revokeForDevice($user, $deviceHash);
            $activeSessionIds = app(SessionInventoryService::class)->revokeForDevice($user, $deviceHash);
            $grantSessionIds = app(SessionReconnectService::class)->revokeForDevice($user, $deviceHash, 'known_device_revoked');

            $sessionIds = array_values(array_unique(array_merge(
                $rememberSessionIds,
                $activeSessionIds,
                $grantSessionIds,
            )));

            if ($sessionIds !== []) {
                app(SessionInventoryService::class)->revokeMany($user, $sessionIds);
                app(SessionReconnectService::class)->markSessionsRevoked($sessionIds, 'known_device_revoked');
            }

            return true;
        });
    }

    public function revokeAllForUser(User $user): void
    {
        DB::transaction(function () use ($user): void {
            DB::table('auth_known_devices')
                ->where('user_id', $user->getKey())
                ->delete();

            app(RememberTokenService::class)->revokeOtherTokens($user, null);
            app(SessionInventoryService::class)->revokeOtherSessions($user, null);
            app(SessionReconnectService::class)->revokeOtherGrants($user, null, 'account_revoked');
        });
    }

    public static function deviceLabel(?string $userAgent): string
    {
        $ua = trim((string) $userAgent);
        if ($ua === '') {
            return __('security.unknown_device');
        }

        $browser = match (true) {
            str_contains($ua, 'Edg/') || str_contains($ua, 'Edge/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS/') => 'Chrome',
            str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS/') => 'Firefox',
            str_contains($ua, 'Safari/') && ! str_contains($ua, 'Chrome/') => 'Safari',
            default => null,
        };

        $os = match (true) {
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Macintosh') || str_contains($ua, 'Mac OS X') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => null,
        };

        if ($browser !== null && $os !== null) {
            return "{$browser} on {$os}";
        }

        return $browser ?? $os ?? Str::limit($ua, 60);
    }

    private function validToken(mixed $token): ?string
    {
        return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/D', $token) === 1
            ? $token
            : null;
    }

    private function queueCookie(string $token): void
    {
        Cookie::queue(Cookie::make(
            $this->cookieName(),
            $token,
            (int) config('auth_security.known_device.lifetime_days', 400) * 24 * 60,
            (string) config('session.path', '/'),
            config('session.domain'),
            (bool) config('session.secure'),
            true,
            false,
            config('session.same_site', 'lax'),
        ));
    }

    private function cookieName(): string
    {
        return (string) config('auth_security.known_device.cookie_name', 'adasi_known_device');
    }

    private function userAgent(Request $request): ?string
    {
        $userAgent = Str::limit((string) $request->userAgent(), 512, '');

        return $userAgent === '' ? null : $userAgent;
    }
}
