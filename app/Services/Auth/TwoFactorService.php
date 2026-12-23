<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Support\PortalPath;
use App\Support\WorkspaceShell;
use chillerlan\QRCode\QRCode;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorService
{
    public const PENDING_LOGIN_KEY = 'auth.two_factor_pending';

    public const PENDING_SETUP_KEY = 'auth.two_factor_setup_secret';

    public const PENDING_SETUP_ISSUED_AT_KEY = 'auth.two_factor_setup_issued_at';

    public function __construct(private readonly SessionRevocationService $revocation) {}

    public function authenticator(): Google2FA
    {
        $authenticator = new Google2FA;
        $authenticator->setKeyRegeneration(30);
        $authenticator->setWindow((int) config('auth_security.two_factor.window', 1));

        return $authenticator;
    }

    public function beginLoginChallenge(
        Request $request,
        User $user,
        bool $remember,
        ?string $intended = null,
        bool $rotateRememberCookie = false,
        ?int $intendedUserId = null,
    ): void {
        $sessionIntendedUserId = $request->session()->pull(CompleteLoginService::INTENDED_USER_ID_KEY);
        $ownerId = $intendedUserId ?? (is_numeric($sessionIntendedUserId) ? (int) $sessionIntendedUserId : null);

        $intended ??= $request->session()->get('url.intended', route('dashboard', absolute: false));
        $intended = $this->safeIntendedUrl($request, $intended);
        $request->session()->forget('url.intended');

        if ($ownerId !== null && $ownerId !== (int) $user->getKey()) {
            $intended = route('dashboard', absolute: false);
            $ownerId = null;
        }

        if ($rotateRememberCookie) {
            $request->attributes->set('auth_security.suppress_logout_audit', true);
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        } else {
            Auth::guard('web')->forgetUser();
            $request->session()->regenerate(true);
        }

        $supplierScopes = [];
        if ($user->isSupplier()) {
            $supplierScopes = $user->forgetSupplierScopes()->supplierScopeValues();
            sort($supplierScopes);
        }

        $request->session()->put(self::PENDING_LOGIN_KEY, [
            'user_id' => $user->getKey(),
            'remember' => $remember,
            'intended' => $intended,
            'intended_user_id' => $ownerId,
            'started_at' => now()->timestamp,
            'auth_session_version' => (int) $user->auth_session_version,
            'password_hash' => hash('sha256', (string) $user->password),
            'role' => (string) $user->role,
            'two_factor_secret_hash' => hash('sha256', (string) $user->two_factor_secret),
            'supplier_scopes' => $supplierScopes,
        ]);
    }

    public function isPendingLoginValidFor(array $pending, ?User $user): bool
    {
        if (! $user instanceof User
            || ! $user->isAuthenticationEligible()
            || ! $user->hasTwoFactorAuthentication()) {
            return false;
        }

        if (isset($pending['auth_session_version'])
            && (int) $pending['auth_session_version'] !== (int) $user->auth_session_version) {
            return false;
        }

        if (isset($pending['role'])
            && is_string($pending['role'])
            && ! hash_equals($pending['role'], (string) $user->role)) {
            return false;
        }

        if (isset($pending['supplier_scopes']) && is_array($pending['supplier_scopes'])) {
            $expectedScopes = array_values(array_map('strval', $pending['supplier_scopes']));
            sort($expectedScopes);
            $actualScopes = $user->isSupplier()
                ? $user->forgetSupplierScopes()->supplierScopeValues()
                : [];
            sort($actualScopes);
            if ($expectedScopes !== $actualScopes) {
                return false;
            }
        }

        if (isset($pending['two_factor_secret_hash'])
            && is_string($pending['two_factor_secret_hash'])
            && ! hash_equals($pending['two_factor_secret_hash'], hash('sha256', (string) $user->two_factor_secret))) {
            return false;
        }

        if (isset($pending['password_hash']) && is_string($pending['password_hash'])) {
            return hash_equals($pending['password_hash'], hash('sha256', (string) $user->password));
        }

        return true;
    }

    public function pendingLogin(Request $request): ?array
    {
        $pending = $request->session()->get(self::PENDING_LOGIN_KEY);

        return is_array($pending) ? $pending : null;
    }

    public function forgetPendingLogin(Request $request): void
    {
        $request->session()->forget(self::PENDING_LOGIN_KEY);
    }

    public function rejectAuthenticatedLogin(Request $request): void
    {
        if (! Auth::guard('web')->check()) {
            return;
        }

        $this->forgetPendingLogin($request);

        throw new HttpResponseException($request->expectsJson()
            ? response()->json(['message' => __('auth.feedback.stale_challenge')], 409)
            : redirect()->route('dashboard'));
    }

    public function forgetPendingLoginFor(Request $request, int|string $userId): void
    {
        if ((string) ($this->pendingLogin($request)['user_id'] ?? '') === (string) $userId) {
            $this->forgetPendingLogin($request);
        }
    }

    public function startSetup(Request $request): string
    {
        $secret = $this->authenticator()->generateSecretKey(
            (int) config('auth_security.two_factor.secret_length', 32)
        );

        $request->session()->put([
            self::PENDING_SETUP_KEY => Crypt::encryptString($secret),
            self::PENDING_SETUP_ISSUED_AT_KEY => now()->timestamp,
        ]);

        return $secret;
    }

    public function pendingSetupSecret(Request $request): ?string
    {
        $encrypted = $request->session()->get(self::PENDING_SETUP_KEY);

        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }

        $issuedAt = $request->session()->get(self::PENDING_SETUP_ISSUED_AT_KEY);
        $lifetime = max(60, (int) config('auth_security.two_factor.pending_lifetime_seconds', 600));

        if ($issuedAt !== null && (! is_numeric($issuedAt) || (now()->timestamp - (int) $issuedAt) > $lifetime)) {
            $request->session()->forget([self::PENDING_SETUP_KEY, self::PENDING_SETUP_ISSUED_AT_KEY]);

            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            $request->session()->forget([self::PENDING_SETUP_KEY, self::PENDING_SETUP_ISSUED_AT_KEY]);

            return null;
        }
    }

    public function confirmSetup(Request $request, User $user, string $code): ?array
    {
        $secret = $this->pendingSetupSecret($request);

        if ($secret === null) {
            return null;
        }

        $step = $this->authenticator()->verifyKeyNewer(
            $secret,
            $this->normalizeTotp($code),
            0,
            (int) config('auth_security.two_factor.window', 1)
        );

        if ($step === false) {
            return null;
        }

        $codes = $this->generateRecoveryCodes();

        $confirmed = DB::transaction(function () use ($request, $user, $secret, $step, $codes): bool {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());

            if ($lockedUser->hasTwoFactorAuthentication()) {
                return false;
            }

            $lockedUser->forceFill([
                'two_factor_secret' => $secret,
                'two_factor_recovery_codes' => array_map(fn (string $code): string => $this->hashRecoveryCode($code), $codes),
                'two_factor_confirmed_at' => now(),
                'two_factor_last_used_step' => (int) $step,
            ])->saveQuietly();
            $this->revocation->revokeOtherSessions($lockedUser, $request);
            $user->setRawAttributes($lockedUser->getAttributes(), true);

            return true;
        });

        $request->session()->forget([self::PENDING_SETUP_KEY, self::PENDING_SETUP_ISSUED_AT_KEY]);

        if (! $confirmed) {
            return null;
        }

        $request->session()->put('auth_session_version', (int) $user->auth_session_version);

        return $codes;
    }

    public function verifyTotpCode(User $user, string $code): bool
    {
        $normalized = $this->normalizeTotp($code);
        if (preg_match('/^\d{6}$/', $normalized) !== 1) {
            return false;
        }

        return DB::transaction(function () use ($user, $normalized): bool {
            $lockedUser = User::query()->lockForUpdate()->find($user->getKey());

            if (! $lockedUser instanceof User || ! $lockedUser->hasTwoFactorAuthentication()) {
                return false;
            }

            $step = $this->authenticator()->verifyKeyNewer(
                $lockedUser->two_factor_secret,
                $normalized,
                $lockedUser->two_factor_last_used_step ?? 0,
                (int) config('auth_security.two_factor.window', 1)
            );

            if ($step === false) {
                return false;
            }

            $lockedUser->forceFill(['two_factor_last_used_step' => (int) $step])->saveQuietly();
            $user->setRawAttributes($lockedUser->getAttributes(), true);

            return true;
        });
    }

    public function verifyUserCode(User $user, string $code): ?string
    {
        return $this->verifyCode($user, $code);
    }

    public function verifyLoginCode(User $user, string $code): ?string
    {
        // Keep the request's verified snapshot immutable for final admission.
        return $this->verifyCode(clone $user, $code, forLogin: true);
    }

    private function verifyCode(User $user, string $code, bool $forLogin = false): ?string
    {
        $normalized = $this->normalizeCode($code);

        return DB::transaction(function () use ($user, $normalized, $forLogin): ?string {
            $lockedUser = User::query()->lockForUpdate()->find($user->getKey());

            if ($forLogin && (! $lockedUser?->isAuthenticationEligible()
                || ! $lockedUser->hasTwoFactorAuthentication()
                || ! $lockedUser->hasSameAuthenticationConfigurationAs($user))) {
                throw ValidationException::withMessages(['email' => trans('auth.failed')])
                    ->redirectTo(route('login'));
            }

            if (! $lockedUser?->hasTwoFactorAuthentication()) {
                return null;
            }

            if (preg_match('/^\d{6}$/', $normalized) === 1) {
                $step = $this->authenticator()->verifyKeyNewer(
                    $lockedUser->two_factor_secret,
                    $normalized,
                    $lockedUser->two_factor_last_used_step ?? 0,
                    (int) config('auth_security.two_factor.window', 1)
                );

                if ($step !== false) {
                    $lockedUser->forceFill(['two_factor_last_used_step' => (int) $step])->saveQuietly();
                    $user->setRawAttributes($lockedUser->getAttributes(), true);

                    return 'totp';
                }
            }

            $candidateHashes = $this->recoveryCodeCandidateHashes($normalized);
            $recoveryCodes = array_values($lockedUser->two_factor_recovery_codes ?? []);

            foreach ($recoveryCodes as $index => $storedHash) {
                if (! is_string($storedHash)) {
                    continue;
                }

                foreach ($candidateHashes as $candidateHash) {
                    if (hash_equals($storedHash, $candidateHash)) {
                        unset($recoveryCodes[$index]);
                        $lockedUser->forceFill(['two_factor_recovery_codes' => array_values($recoveryCodes)])->saveQuietly();
                        $user->setRawAttributes($lockedUser->getAttributes(), true);

                        return 'recovery';
                    }
                }
            }

            return null;
        });
    }

    public function regenerateRecoveryCodes(Request $request, User $user): array
    {
        $codes = $this->generateRecoveryCodes();

        DB::transaction(function () use ($user, $codes, $request): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $lockedUser->forceFill([
                'two_factor_recovery_codes' => array_map(fn (string $code): string => $this->hashRecoveryCode($code), $codes),
            ])->saveQuietly();
            $this->revocation->revokeOtherSessions($lockedUser, $request);
            $user->setRawAttributes($lockedUser->getAttributes(), true);
        });

        $request->session()->put('auth_session_version', (int) $user->auth_session_version);

        return $codes;
    }

    public function disable(Request $request, User $user): void
    {
        DB::transaction(function () use ($user, $request): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $lockedUser->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'two_factor_last_used_step' => null,
            ])->saveQuietly();
            $this->revocation->revokeOtherSessions($lockedUser, $request);
            $user->setRawAttributes($lockedUser->getAttributes(), true);
        });

        $request->session()->put('auth_session_version', (int) $user->auth_session_version);
    }

    public function resetByAdmin(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $lockedUser->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'two_factor_last_used_step' => null,
            ])->saveQuietly();
            $this->revocation->revokeOtherSessions($lockedUser);
            $user->setRawAttributes($lockedUser->getAttributes(), true);
        });
    }

    public function qrCodeDataUri(User $user, string $secret): string
    {
        $uri = $this->authenticator()->getQRCodeUrl(
            (string) config('app.name', 'ADASI Supplier Portal'),
            $user->email,
            $secret
        );

        return (new QRCode([
            'outputBase64' => true,
            'scale' => 6,
        ]))->render($uri);
    }

    private function generateRecoveryCodes(): array
    {
        return collect(range(1, (int) config('auth_security.two_factor.recovery_code_count', 8)))
            ->map(fn (): string => implode('-', str_split($this->randomCharacters(12), 4)))
            ->all();
    }

    private function randomCharacters(int $length): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $result = '';

        for ($index = 0; $index < $length; $index++) {
            $result .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $result;
    }

    private function normalizeTotp(string $code): string
    {
        return preg_replace('/\D+/', '', $code) ?? '';
    }

    private function normalizeCode(string $code): string
    {
        return Str::upper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    private function hashRecoveryCode(string $code, ?string $key = null): string
    {
        $appKey = $key ?? (string) config('app.key');

        return hash_hmac('sha256', $this->normalizeCode($code), hash('sha256', $appKey));
    }

    /**
     * @return list<string>
     */
    private function recoveryCodeCandidateHashes(string $normalizedCode): array
    {
        $keys = array_merge(
            [(string) config('app.key')],
            array_filter((array) config('app.previous_keys', []), static fn (mixed $key): bool => is_string($key) && $key !== ''),
        );

        return array_values(array_unique(array_map(
            fn (string $key): string => $this->hashRecoveryCode($normalizedCode, $key),
            $keys,
        )));
    }

    public static function safeIntendedUrl(Request $request, ?string $intended, ?string $default = null): string
    {
        $defaultUrl = $default ?? route('dashboard', absolute: false);

        if ($intended === null || trim($intended) === '' || strlen($intended) > 4096) {
            return $defaultUrl;
        }

        $decoded = $intended;
        for ($index = 0; $index < 3; $index++) {
            $decoded = rawurldecode($decoded);
            if (preg_match('/[\x00-\x1F\x7F\\\\]/', $decoded) === 1) {
                return $defaultUrl;
            }
        }

        if (str_starts_with($decoded, '//')) {
            return $defaultUrl;
        }

        $decodedParts = parse_url($decoded);
        $originalParts = parse_url($intended);
        if (! is_array($decodedParts)
            || ! is_array($originalParts)
            || isset($decodedParts['user'])
            || isset($decodedParts['pass'])
            || isset($originalParts['user'])
            || isset($originalParts['pass'])) {
            return $defaultUrl;
        }

        $path = $intended;
        $baseUrl = PortalPath::baseUrl($request);

        if (! str_starts_with($intended, '/') || str_starts_with($intended, '//')) {
            if (! isset($decodedParts['scheme'], $decodedParts['host'], $originalParts['scheme'], $originalParts['host'])
                || ! in_array(strtolower($decodedParts['scheme']), ['http', 'https'], true)
                || strcasecmp($decodedParts['host'], $request->getHost()) !== 0
                || strcasecmp($decodedParts['scheme'], $request->getScheme()) !== 0
                || strcasecmp($originalParts['host'], $request->getHost()) !== 0
                || strcasecmp($originalParts['scheme'], $request->getScheme()) !== 0
                || (isset($decodedParts['port']) && (int) $decodedParts['port'] !== (int) $request->getPort())
                || (isset($originalParts['port']) && (int) $originalParts['port'] !== (int) $request->getPort())) {
                return $defaultUrl;
            }

            $decodedPath = $decodedParts['path'] ?? '/';
            $rawPath = $originalParts['path'] ?? '/';
            if (str_starts_with($decodedPath, '//')
                || ($baseUrl !== '' && $rawPath !== $baseUrl && ! str_starts_with($rawPath, $baseUrl.'/'))
                || ($baseUrl !== '' && $decodedPath !== $baseUrl && ! str_starts_with($decodedPath, $baseUrl.'/'))) {
                return $defaultUrl;
            }

            $path = $rawPath;
            if (isset($originalParts['query'])) {
                $path .= '?'.$originalParts['query'];
            }
        }

        $path = PortalPath::stripBaseUrl($path, $request);
        $decodedAfterStrip = $path;
        for ($index = 0; $index < 3; $index++) {
            $decodedAfterStrip = rawurldecode($decodedAfterStrip);
        }

        if (! str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, '\\')
            || str_starts_with($decodedAfterStrip, '//')
            || str_contains($decodedAfterStrip, '\\')) {
            return $defaultUrl;
        }

        $path = self::stripQueryParam($path, WorkspaceShell::EMBED_QUERY_PARAM);

        $normalizedPath = self::normalizePathForMatch((string) parse_url($decodedAfterStrip, PHP_URL_PATH));
        if ($normalizedPath === '') {
            $normalizedPath = self::normalizePathForMatch((string) parse_url($path, PHP_URL_PATH));
        }

        $trimmedPath = strtolower(ltrim(PortalPath::strip($normalizedPath), '/'));
        $disallowedPatterns = [
            'notifications/*',
            'conversations/*',
            'exports/*',
            'attachments/*',
            'api/*',
            '*/unread-count',
            '*/status',
            'login',
            'login/*',
            'logout',
            'two-factor-challenge',
            'two-factor-challenge/*',
            'confirm-password',
            'password/*',
            'forgot-password',
            'session/*',
            'sso/*',
            'broadcasting/*',
            'locale/*',
            'up',
            'verify-receipt/*',
            'supplier/register',
            'supplier/register/*',
            'supplier/registration/*',
            'profile/print-defaults/*',
            'export-presets',
            '*/materials',
            '*/grid-data',
            '*/satellite',
            '*/items-preview',
            '*/mark-paid-modal',
            '*/search',
            '*/eligible-prs',
            '*/po-suggestions',
            '*/pr-suggestions',
            '*/records',
            '*/history',
            '*/summary',
            '*/errors',
            '*/errors/download',
            'ui/lookups/*',
            'table-views/*',
            'context-panel/*',
            'supplier/quotations/availability',
            'supplier/goods-locations/options',
        ];

        foreach ($disallowedPatterns as $pattern) {
            if (fnmatch($pattern, $trimmedPath)) {
                return $defaultUrl;
            }
        }

        return $path;
    }

    private static function normalizePathForMatch(string $rawPath): string
    {
        if ($rawPath === '') {
            return '';
        }

        $segments = [];
        foreach (explode('/', $rawPath) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return '/'.implode('/', $segments);
    }

    private static function stripQueryParam(string $url, string $paramName): string
    {
        [$beforeFragment, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$pathPart, $queryPart] = array_pad(explode('?', $beforeFragment, 2), 2, '');

        if ($queryPart === '') {
            return $url;
        }

        $keptPairs = [];
        foreach (explode('&', $queryPart) as $pair) {
            if ($pair === '') {
                continue;
            }
            $rawKey = explode('=', $pair, 2)[0];
            if (rawurldecode($rawKey) === $paramName) {
                continue;
            }
            $keptPairs[] = $pair;
        }

        $rebuilt = $keptPairs !== [] ? $pathPart.'?'.implode('&', $keptPairs) : $pathPart;

        return $fragment !== null && $fragment !== '' ? $rebuilt.'#'.$fragment : $rebuilt;
    }
}
