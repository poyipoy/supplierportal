<?php

namespace App\Services\Auth;

use App\Events\AuthSecurityEvent;
use App\Support\RateLimitResponse;
use Closure;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Normalizer;
use Throwable;

class LoginRateLimiter
{
    public function __construct(private readonly KnownDeviceService $knownDevices) {}

    /**
     * @param  bool  $allowKnownDevice  Let a browser that has signed in to this account before pass the
     *                                  per-email limit, which anyone can fill from other addresses.
     */
    public function ensureNotLimited(Request $request, string $email, bool $allowKnownDevice = false): void
    {
        $this->enforceLimits($request, $email, $allowKnownDevice);
    }

    /**
     * Refuse the request when a limit is reached. Returns the known-device allowance the request
     * relies on, or null when every limit still has room.
     *
     * @return array{key: string, attempts: int, decay_seconds: int}|null
     */
    private function enforceLimits(Request $request, string $email, bool $allowKnownDevice): ?array
    {
        $limited = collect($this->definitions($request, $email))
            ->filter(fn (array $definition): bool => RateLimiter::tooManyAttempts($definition['key'], $definition['attempts']))
            ->map(fn (array $definition): array => [
                'attempts' => $definition['attempts'],
                'available_in' => RateLimiter::availableIn($definition['key']),
            ]);

        $spraying = $this->sprayingBlock($request);

        if ($spraying !== null) {
            $limited->put('distinct_email', $spraying);
        }

        if ($limited->isEmpty()) {
            return null;
        }

        // Only the per-email limit counts failures from other addresses, so it
        // is the only one a known device may pass.
        if ($allowKnownDevice && $limited->keys()->all() === ['email']) {
            $allowance = $this->knownDeviceAllowance($request, $email);

            if ($allowance !== null) {
                return $allowance;
            }
        }

        event(new Lockout($request));

        // Once per window, and without naming any of the accounts that were tried.
        if ($spraying !== null
            && Cache::add($this->distinctEmailKey($request).':block-audited', true, $this->distinctEmailWindow())) {
            event(new AuthSecurityEvent('password_spraying_blocked', metadata: ['count' => $spraying['emails']]));
        }

        $this->refuse($request, (int) $limited->min('attempts'), (int) $limited->max('available_in'));
    }

    private function refuse(Request $request, int $limit, int $seconds): never
    {
        throw new HttpResponseException(RateLimitResponse::forLogin($request, [
            'Retry-After' => $seconds,
            'X-RateLimit-Limit' => $limit,
            'X-RateLimit-Remaining' => 0,
            'X-RateLimit-Reset' => now()->addSeconds($seconds)->getTimestamp(),
        ]));
    }

    /**
     * Atomically verify rate-limit capacity and reserve one per-email / per-combination
     * slot before expensive password hashing so concurrent burst requests cannot race
     * past the configured lockout ceiling.
     */
    public function reserveCredentialAttempt(Request $request, string $email, bool $allowKnownDevice = false): void
    {
        $definitions = $this->definitions($request, $email);

        $reserve = function () use ($request, $email, $allowKnownDevice, $definitions): void {
            $allowance = $this->enforceLimits($request, $email, $allowKnownDevice);

            if ($allowance !== null) {
                RateLimiter::hit($allowance['key'], $allowance['decay_seconds']);
            }

            RateLimiter::hit($definitions['combination']['key'], $definitions['combination']['decay_seconds']);
            RateLimiter::hit($definitions['email']['key'], $definitions['email']['decay_seconds']);
        };

        try {
            $this->inTurn($definitions['email']['key'].':reserve-lock', $reserve);
        } catch (HttpResponseException $exception) {
            throw $exception;
        } catch (LockTimeoutException) {
            // Counting this one without the lock would let a whole burst through at once.
            event(new Lockout($request));
            $this->refuse($request, $definitions['email']['attempts'], 1);
        } catch (Throwable) {
            $reserve();
        }
    }

    /**
     * Run a counter update while no other request runs one for the same key.
     *
     * @throws LockTimeoutException when the request does not get its turn within three seconds
     */
    private function inTurn(string $lockKey, Closure $update): void
    {
        $lock = Cache::lock($lockKey, 2);

        // Laravel looks every 250 ms, which serves only a few requests of a parallel burst before the rest time out.
        if ($lock instanceof Lock) {
            $lock->betweenBlockedAttemptsSleepFor(50);
        }

        $lock->block(3, $update);
    }

    /**
     * Record IP, subnet, distinct-email, and global failure telemetry after an already
     * reserved credential attempt fails (avoiding double-counting combination/email).
     */
    public function recordNetworkAndGlobalFailure(Request $request, string $email): void
    {
        $definitions = $this->definitions($request, $email);

        RateLimiter::hit($definitions['ip']['key'], $definitions['ip']['decay_seconds']);
        RateLimiter::hit($definitions['subnet']['key'], $definitions['subnet']['decay_seconds']);

        $this->recordDistinctFailedEmail($request, $email);
        $this->recordGlobalFailure();
    }

    public function hit(Request $request, string $email): void
    {
        foreach ($this->definitions($request, $email) as $definition) {
            RateLimiter::hit($definition['key'], $definition['decay_seconds']);
        }

        $this->recordDistinctFailedEmail($request, $email);
        $this->recordGlobalFailure();
    }

    private function recordGlobalFailure(): void
    {
        $global = $this->globalDefinition();
        $count = RateLimiter::hit($global['key'], $global['decay_seconds']);
        $remainingWindow = max(1, RateLimiter::availableIn($global['key']));

        if ($count >= $global['attempts'] && Cache::add(
            $this->globalAnomalyMarkerKey(),
            true,
            $remainingWindow,
        )) {
            event(new AuthSecurityEvent('global_login_anomaly_detected', metadata: ['count' => $count]));
        }
    }

    public function clearAfterSuccess(Request $request, string $email): void
    {
        $definitions = $this->definitions($request, $email);

        // Only the credential-specific counters are forgiven. The IP and
        // subnet counters keep running so one correct guess inside a spray
        // does not reset the network-level defences.
        RateLimiter::clear($definitions['combination']['key']);
        RateLimiter::clear($definitions['email']['key']);

        $knownDevice = $this->knownDeviceDefinition($request, $email);

        if ($knownDevice !== null) {
            RateLimiter::clear($knownDevice['key']);
        }
    }

    /**
     * Number of failures recorded so far for this exact email + IP pair.
     *
     * Drives the progressive tarpit delay, which escalates per attempt from
     * one client rather than per account (an account-wide counter would let a
     * distributed pool inflict the delay on the legitimate owner).
     */
    public function currentFailureCount(Request $request, string $email): int
    {
        $definitions = $this->definitions($request, $email);

        return (int) RateLimiter::attempts($definitions['combination']['key']);
    }

    public function requiresTurnstile(Request $request, string $email): bool
    {
        $threshold = (int) config('auth_security.turnstile.failure_threshold', 3);
        $definitions = $this->definitions($request, $email);

        return RateLimiter::attempts($definitions['email']['key']) >= $threshold
            || RateLimiter::attempts($definitions['ip']['key']) >= $threshold
            || RateLimiter::attempts($definitions['subnet']['key']) >= $threshold
            || $this->distinctEmailThresholdExceeded($request)
            || $this->globalThresholdExceeded();
    }

    /**
     * Record that this IP just attempted to sign in with the given email.
     *
     * The per-identity limiters above catch an attacker hammering ONE
     * account, but not the "wide" credential-stuffing pattern of trying many
     * different accounts from a single IP, each only once or twice. This
     * tracks the set of distinct emails seen per IP in a rolling window so
     * that pattern can trip requiresTurnstile() too and, further on,
     * sprayingBlock().
     */
    private function recordDistinctFailedEmail(Request $request, string $email): void
    {
        $window = $this->distinctEmailWindow();
        $threshold = (int) config('auth_security.login.distinct_email.threshold', 5);
        $maxTracked = max(20, $threshold * 2, $this->sprayingBlockThreshold());
        $key = $this->distinctEmailKey($request);
        $emailHash = hash('sha256', $this->bucketEmail($email));

        $update = function () use ($request, $key, $emailHash, $window, $maxTracked): void {
            $emails = $this->recentDistinctEmails($request);

            if (! array_key_exists($emailHash, $emails) && count($emails) >= $maxTracked) {
                return;
            }

            $emails[$emailHash] = now()->getTimestamp();

            Cache::put($key, $emails, $window);
        };

        try {
            $this->inTurn($key.':lock', $update);
        } catch (Throwable) {
            $update();
        }
    }

    private function distinctEmailThresholdExceeded(Request $request): bool
    {
        $threshold = (int) config('auth_security.login.distinct_email.threshold', 5);

        return count($this->recentDistinctEmails($request)) >= $threshold;
    }

    /**
     * Emails that failed to sign in from this IP within the window, each with the time of its last
     * failure. Every email leaves on its own, so typos scattered over a day at one office never add up.
     *
     * @return array<string, int>
     */
    private function recentDistinctEmails(Request $request): array
    {
        $emails = Cache::get($this->distinctEmailKey($request), []);
        $windowStart = now()->getTimestamp() - $this->distinctEmailWindow();

        return is_array($emails)
            ? array_filter($emails, fn (mixed $failedAt): bool => is_int($failedAt) && $failedAt > $windowStart)
            : [];
    }

    /**
     * The limit an IP reached by failing on too many different accounts, or null while it has not.
     *
     * @return array{attempts: int, available_in: int, emails: int}|null
     */
    private function sprayingBlock(Request $request): ?array
    {
        $threshold = $this->sprayingBlockThreshold();

        if ($threshold < 1) {
            return null;
        }

        $failedAt = array_values($this->recentDistinctEmails($request));
        $count = count($failedAt);

        if ($count < $threshold) {
            return null;
        }

        sort($failedAt);

        return [
            'attempts' => $threshold,
            // Once this failure leaves the window, fewer than `threshold` emails are left in it.
            'available_in' => max(1, $failedAt[$count - $threshold] + $this->distinctEmailWindow() - now()->getTimestamp()),
            'emails' => $count,
        ];
    }

    private function sprayingBlockThreshold(): int
    {
        return (int) config('auth_security.login.distinct_email.block_threshold', 15);
    }

    private function distinctEmailWindow(): int
    {
        return (int) config('auth_security.login.distinct_email.window_seconds', 300);
    }

    /**
     * The extra attempts of a device that is registered for this account, or null when the browser has
     * none: no valid device cookie, someone else's device, an account that may not sign in, or all used.
     *
     * @return array{key: string, attempts: int, decay_seconds: int}|null
     */
    private function knownDeviceAllowance(Request $request, string $email): ?array
    {
        $allowance = $this->knownDeviceDefinition($request, $email);

        if ($allowance === null
            || RateLimiter::tooManyAttempts($allowance['key'], $allowance['attempts'])
            || ! $this->knownDevices->isKnownForEligibleAccount($request, $email)) {
            return null;
        }

        return $allowance;
    }

    /**
     * As many attempts as the per-email limit gives everyone else, counted per account and device: a
     * stolen device cookie runs out of guesses no matter how many addresses it is used from.
     *
     * @return array{key: string, attempts: int, decay_seconds: int}|null
     */
    private function knownDeviceDefinition(Request $request, string $email): ?array
    {
        $deviceHash = $this->knownDevices->cookieDeviceHash($request);

        if ($deviceHash === null) {
            return null;
        }

        $bucketEmail = $this->bucketEmail($email);

        return [
            ...$this->definition('email', $bucketEmail),
            'key' => 'auth-login:known-device:'.hash('sha256', $bucketEmail.'|'.$deviceHash),
        ];
    }

    private function distinctEmailKey(Request $request): string
    {
        return 'auth-login:distinct-emails:'.hash('sha256', (string) ($request->ip() ?: 'unknown'));
    }

    private function globalThresholdExceeded(): bool
    {
        $definition = $this->globalDefinition();

        return RateLimiter::attempts($definition['key']) >= $definition['attempts'];
    }

    private function globalAnomalyMarkerKey(): string
    {
        return 'auth-login:global-anomaly-audited';
    }

    public function attempts(Request $request, string $email): array
    {
        return collect($this->definitions($request, $email))
            ->map(fn (array $definition): int => RateLimiter::attempts($definition['key']))
            ->all();
    }

    /**
     * Canonicalize an email before it is hashed into a limiter key.
     *
     * Zero-width and invisible codepoints, or a decomposed Unicode form, all
     * render as the same address but hash differently — which would hand an
     * attacker a fresh attempt budget per variant. Stripping the invisibles
     * and forcing NFC collapses every variant onto one key.
     */
    public function normalizedEmail(string $email): string
    {
        $cleaned = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $email) ?? $email;

        if (class_exists(Normalizer::class) && Normalizer::isNormalized($cleaned, Normalizer::FORM_C) === false) {
            $cleaned = Normalizer::normalize($cleaned, Normalizer::FORM_C) ?: $cleaned;
        }

        return Str::lower(trim($cleaned));
    }

    /**
     * Collapse diacritic/combining-mark variants (e.g. "àdmin@…" vs "admin@…") onto
     * one rate-limit bucket so MySQL collation-equivalent email variants cannot multiply
     * login attempt budgets.
     */
    public function bucketEmail(string $email): string
    {
        $normalized = $this->normalizedEmail($email);

        if (class_exists(Normalizer::class)) {
            $decomposed = Normalizer::normalize($normalized, Normalizer::FORM_D);
            if (is_string($decomposed) && $decomposed !== '') {
                $stripped = preg_replace('/\p{Mn}+/u', '', $decomposed);
                if (is_string($stripped) && $stripped !== '') {
                    $recomposed = Normalizer::normalize($stripped, Normalizer::FORM_C);
                    $normalized = is_string($recomposed) && $recomposed !== '' ? $recomposed : $stripped;
                }
            }
        }

        return Str::lower(trim($normalized));
    }

    /**
     * Collapse a client IP onto its network block: /24 for IPv4, /64 for IPv6.
     *
     * Loopback is left intact so local and test traffic is not bucketed with
     * anything else.
     */
    public function extractSubnet(string $ip): string
    {
        if ($ip === '' || $ip === 'unknown' || $ip === '127.0.0.1' || $ip === '::1') {
            return $ip;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return preg_replace('/\.\d+$/', '.0/24', $ip) ?? $ip;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = inet_pton($ip);

            if ($packed !== false) {
                $masked = inet_ntop($packed & inet_pton('ffff:ffff:ffff:ffff::'));

                if ($masked !== false) {
                    return $masked.'/64';
                }
            }
        }

        return $ip;
    }

    private function definitions(Request $request, string $email): array
    {
        $bucketEmail = $this->bucketEmail($email);
        $ip = (string) ($request->ip() ?: 'unknown');

        return [
            'combination' => $this->definition('combination', $bucketEmail.'|'.$ip),
            'email' => $this->definition('email', $bucketEmail),
            'ip' => $this->definition('ip', $ip),
            'subnet' => $this->definition('subnet', $this->extractSubnet($ip)),
        ];
    }

    private function definition(string $scope, string $identity): array
    {
        $defaults = match ($scope) {
            'combination' => ['attempts' => 5, 'decay_seconds' => 60],
            'email' => ['attempts' => 5, 'decay_seconds' => 900],
            'ip' => ['attempts' => 30, 'decay_seconds' => 300],
            'subnet' => ['attempts' => 50, 'decay_seconds' => 300],
            default => ['attempts' => 5, 'decay_seconds' => 60],
        };

        $config = config("auth_security.login.{$scope}");

        return [
            'key' => "auth-login:{$scope}:".hash('sha256', $identity),
            'attempts' => (int) ($config['attempts'] ?? $defaults['attempts']),
            'decay_seconds' => (int) ($config['decay_seconds'] ?? $defaults['decay_seconds']),
        ];
    }

    private function globalDefinition(): array
    {
        $config = config('auth_security.login.global');

        return [
            'key' => 'auth-login:global-failures',
            'attempts' => (int) ($config['attempts'] ?? 200),
            'decay_seconds' => (int) ($config['decay_seconds'] ?? 300),
        ];
    }
}
