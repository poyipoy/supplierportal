<?php

namespace App\Providers;

use App\Auth\DeviceAwareUserProvider;
use App\Events\AuthSecurityEvent;
use App\Http\Middleware\StartPortalSession;
use App\Listeners\LogAuthenticationEvent;
use App\Services\Auth\TwoFactorService;
use App\Support\RateLimitResponse;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AuthSecurityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(StartSession::class, function ($app) {
            return new StartPortalSession($app->make(SessionManager::class), function () use ($app) {
                return $app->make(CacheFactory::class);
            });
        });
    }

    public function boot(): void
    {
        Auth::provider('device-eloquent', function ($app, array $config) {
            return new DeviceAwareUserProvider($app['hash'], $config['model']);
        });
        Password::defaults(function (): Password {
            $rule = Password::min((int) config('auth_security.password.min', 12))
                ->max((int) config('auth_security.password.max', 255))
                ->mixedCase()
                ->numbers()
                ->symbols();

            if (app()->environment('production') && config('auth_security.password.uncompromised_in_production', true)) {
                $rule->uncompromised((int) config('auth_security.password.uncompromised_threshold', 3));
            }

            return $rule;
        });

        Event::listen(Login::class, [LogAuthenticationEvent::class, 'handleLogin']);
        Event::listen(Failed::class, [LogAuthenticationEvent::class, 'handleFailed']);
        Event::listen(Logout::class, [LogAuthenticationEvent::class, 'handleLogout']);
        Event::listen(Lockout::class, [LogAuthenticationEvent::class, 'handleLockout']);
        Event::listen(OtherDeviceLogout::class, [LogAuthenticationEvent::class, 'handleOtherDeviceLogout']);
        Event::listen(AuthSecurityEvent::class, [LogAuthenticationEvent::class, 'handleSecurityEvent']);

        $this->registerRateLimiters();
    }

    private function registerRateLimiters(): void
    {
        foreach (['uploads' => 15, 'exports' => 10, 'pdf' => 60, 'search' => 120] as $policy => $maximum) {
            RateLimiter::for('resources.'.$policy, function (Request $request) use ($policy, $maximum): Limit {
                $identity = $request->user()?->getAuthIdentifier();
                $key = $identity === null ? 'ip:'.($request->ip() ?: 'unknown') : 'user:'.$identity;

                return Limit::perMinute($maximum)->by('resources:'.$policy.':'.$key)
                    ->response(static fn (Request $request, array $headers) => RateLimitResponse::forNamedLimiter($request, $headers));
            });
        }

        RateLimiter::for('conversations.poll', function (Request $request): Limit {
            $identity = $request->user()?->getAuthIdentifier();
            $key = $identity === null ? 'ip:'.($request->ip() ?: 'unknown') : 'user:'.$identity;

            return Limit::perMinute(180)->by('conversations:poll:'.$key)
                ->response(static fn (Request $request, array $headers) => RateLimitResponse::forNamedLimiter($request, $headers));
        });

        RateLimiter::for('auth.credentials', function (Request $request): Limit {
            $userId = $request->user()?->getAuthIdentifier();
            if ($userId !== null && $userId !== '') {
                return $this->limit('credentials:user', 'user:'.$userId, 'credentials', 'subject');
            }

            return $this->limit('credentials:guest-ip', 'ip:'.$this->ipIdentity($request), 'credentials', 'guest_ip');
        });

        RateLimiter::for('auth.mfa-code', function (Request $request): array {
            return [
                $this->limit('mfa-code:user', $this->authenticatedIdentity($request), 'mfa_code', 'subject'),
                $this->limit('mfa-code:ip', 'ip:'.$this->ipIdentity($request), 'mfa_code', 'ip'),
            ];
        });

        RateLimiter::for('auth.security-action', function (Request $request): Limit {
            return $this->limit('security-action:user', $this->authenticatedIdentity($request), 'security_action');
        });
    }

    private function limit(string $scope, string $identity, string $policy, string $variant = 'subject'): Limit
    {
        $defaults = [
            'credentials' => [
                'subject' => ['attempts' => 5, 'decay_seconds' => 300],
                'guest_ip' => ['attempts' => 10, 'decay_seconds' => 300],
            ],
            'mfa_code' => [
                'subject' => ['attempts' => 5, 'decay_seconds' => 600],
                'ip' => ['attempts' => 20, 'decay_seconds' => 300],
            ],
            'security_action' => [
                'subject' => ['attempts' => 3, 'decay_seconds' => 900],
            ],
        ];

        $config = config("auth_security.rate_limits.{$policy}.{$variant}");
        $attempts = (int) ($config['attempts'] ?? ($defaults[$policy][$variant]['attempts'] ?? 5));
        $decaySeconds = (int) ($config['decay_seconds'] ?? ($defaults[$policy][$variant]['decay_seconds'] ?? 60));

        return Limit::perSecond($attempts, $decaySeconds)
            ->by("{$scope}:".hash('sha256', $identity))
            ->response(static fn (Request $request, array $headers) => RateLimitResponse::forNamedLimiter($request, $headers));
    }

    private function authenticatedIdentity(Request $request): string
    {
        $userId = $request->user()?->getAuthIdentifier();

        if ($userId !== null && $userId !== '') {
            return 'user:'.$userId;
        }

        $pending = $request->session()->get(TwoFactorService::PENDING_LOGIN_KEY);
        if (is_array($pending) && isset($pending['user_id']) && $pending['user_id'] !== '') {
            return 'user:'.$pending['user_id'];
        }

        return 'ip:'.$this->ipIdentity($request);
    }

    private function ipIdentity(Request $request): string
    {
        return (string) ($request->ip() ?: 'unknown');
    }
}
