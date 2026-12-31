<?php

use App\Exceptions\BusinessRuleViolation;
use App\Http\Controllers\PortalLegacyPathController;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\ApplyUserLocale;
use App\Http\Middleware\DecodeHashids;
use App\Http\Middleware\EnforceAuthSessionSecurity;
use App\Http\Middleware\EnforceMaintenance;
use App\Http\Middleware\EnforceMenuAccess;
use App\Http\Middleware\EnforcePasswordChange;
use App\Http\Middleware\EnforceRegistrationGeoAccess;
use App\Http\Middleware\EnforceSupplierDomain;
use App\Http\Middleware\EnsurePasswordConfirmation;
use App\Http\Middleware\EnsurePendingTwoFactorChallenge;
use App\Http\Middleware\EnsureRegistrationSession;
use App\Http\Middleware\EnsureSsoSession;
use App\Http\Middleware\LimitOperationalRequests;
use App\Http\Middleware\MarkWorkspacePreload;
use App\Http\Middleware\NoStoreResponse;
use App\Http\Middleware\ProjectPortalLinks;
use App\Http\Middleware\RememberPurchasingListUrl;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\ServePreparedPortalPage;
use App\Http\Middleware\ShareAuthSplashState;
use App\Http\Middleware\SupplierScopeMiddleware;
use App\Http\Middleware\TrustProxies as AppTrustProxies;
use App\Http\Middleware\WrapWorkspaceShell;
use App\Services\MenuAccess\MenuAccessService;
use App\Support\RateLimitResponse;
use App\Support\WorkspaceShell;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\TrustProxies as FrameworkTrustProxies;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Exceptions\OAuthServerException;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withEvents(discover: false)
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function (): void {
            // OAuth token requests are stateless; never attach the web group here.
            Route::post('/oauth/token', function () {
                if (! config('sso.enabled')) {
                    $response = response()->json(['error' => 'not_found'], 404);
                } else {
                    try {
                        $response = app()->call([app(AccessTokenController::class), 'issueToken']);
                    } catch (OAuthServerException $exception) {
                        $response = $exception->getResponse();
                    } catch (Throwable) {
                        // Never render/report raw protocol exceptions with request secrets.
                        $response = response()->json(['error' => 'server_error'], 503);
                    }
                }
                $response->headers->set('Cache-Control', 'no-store, private');
                $response->headers->set('Pragma', 'no-cache');
                $response->headers->set('X-Content-Type-Options', 'nosniff');
                $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
                if (app()->isProduction() && request()->isSecure()) {
                    $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
                }

                return $response;
            })->middleware('throttle:60,1')->name('passport.token');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->replace(FrameworkTrustProxies::class, AppTrustProxies::class);

        $middleware->trustHosts(at: static function (): array {
            $rawHosts = [
                parse_url((string) config('app.url'), PHP_URL_HOST) ?: '',
                ...explode(',', (string) config('app.trusted_hosts', '')),
            ];

            $normalized = [];
            foreach ($rawHosts as $entry) {
                $candidate = trim((string) $entry);
                if ($candidate === '') {
                    continue;
                }

                if (str_contains($candidate, '://')) {
                    $parsed = parse_url($candidate, PHP_URL_HOST);
                    $candidate = is_string($parsed) ? $parsed : '';
                } else {
                    $candidate = explode('/', $candidate, 2)[0];
                    $candidate = explode(':', $candidate, 2)[0];
                }

                $candidate = strtolower(rtrim(trim($candidate), '.'));
                if ($candidate !== '' && preg_match('/\A[a-z0-9.-]+\z/', $candidate) === 1) {
                    $normalized[] = $candidate;
                }
            }

            return array_map(
                static fn (string $host): string => '^'.preg_quote($host).'$',
                array_values(array_unique($normalized)),
            );
        }, subdomains: false);

        $middleware->authenticateSessions();

        // Global outermost security headers so all responses (web routes, 419 CSRF,
        // fallback 404/OPTIONS/405, and geo-blocked 404s) carry identical headers & CSP nonces.
        $middleware->append(AddSecurityHeaders::class);

        $middleware->web(prepend: [MarkWorkspacePreload::class], append: [
            ApplyUserLocale::class,
            ShareAuthSplashState::class,
            DecodeHashids::class,
            EnforceAuthSessionSecurity::class,
            EnsureSsoSession::class,
            EnforcePasswordChange::class,
            EnforceSupplierDomain::class,
            EnforceMaintenance::class,
            EnforceMenuAccess::class,
            LimitOperationalRequests::class,
            ServePreparedPortalPage::class,
            ProjectPortalLinks::class,
            WrapWorkspaceShell::class,
        ]);
        $middleware->appendToPriorityList(StartSession::class, ApplyUserLocale::class);
        $middleware->appendToPriorityList(ApplyUserLocale::class, ShareAuthSplashState::class);
        $middleware->prependToPriorityList(EncryptCookies::class, EnforceRegistrationGeoAccess::class);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'supplier.scope' => SupplierScopeMiddleware::class,
            'password.confirm' => EnsurePasswordConfirmation::class,
            'purchasing.navigation' => RememberPurchasingListUrl::class,
            'mfa.pending' => EnsurePendingTwoFactorChallenge::class,
            'no-store' => NoStoreResponse::class,
            'registration.session' => EnsureRegistrationSession::class,
            'registration.geo' => EnforceRegistrationGeoAccess::class,
            'menu.access' => EnforceMenuAccess::class,
        ]);

        $middleware->redirectUsersTo(function () {
            if (auth()->check()) {
                if ($shortcutsHome = WorkspaceShell::shortcutsHomeUrl(auth()->user())) {
                    return $shortcutsHome;
                }

                return app(MenuAccessService::class)
                    ->resolveLandingUrl(auth()->user(), absolute: false)
                    ?? route('dashboard', absolute: false);
            }

            return route('login', absolute: false);
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $sensitiveFlashFields = [
            'current_password',
            'password',
            'password_confirmation',
            'previous_password',
            'previous_access_key',
            'access_key',
            'code',
            'recovery_code',
            'one_time_password',
            'cf-turnstile-response',
        ];
        $exceptions->dontFlash($sensitiveFlashFields);

        // A GET fallback must not turn unknown mutating paths into 405 responses.
        $exceptions->map(function (MethodNotAllowedHttpException $exception) {
            $request = request();
            $allowed = PortalLegacyPathController::allowedMethods($request);
            if ($allowed === []) {
                return new NotFoundHttpException(sprintf('The route %s could not be found.', $request->path()));
            }

            return new MethodNotAllowedHttpException($allowed, sprintf(
                'The %s method is not supported for route %s. Supported methods: %s.',
                $request->method(), $request->path(), implode(', ', $allowed),
            ));
        });

        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if ($request->expectsJson()
                || $request->routeIs('notifications.unread-count', 'conversations.unread-count', 'conversations.messages.latest', 'exports.status')) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
        });

        // A business-rule refusal carries a translated, user-safe message, so it
        // is feedback rather than a server error. Only this marker is mapped;
        // every other exception (database, filesystem, bugs) stays generic.
        $exceptions->dontReport(BusinessRuleViolation::class);
        $exceptions->render(function (BusinessRuleViolation $exception, Request $request) use ($sensitiveFlashFields) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
            }

            return back()
                ->withInput($request->except($sensitiveFlashFields))
                ->with('error', $exception->getMessage());
        });

        $exceptions->render(function (ThrottleRequestsException $exception, Request $request) {
            if ($request->expectsJson()) {
                return null;
            }

            return RateLimitResponse::warningRedirect($request, $exception->getHeaders());
        });
    })->create();
