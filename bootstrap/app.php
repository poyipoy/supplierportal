<?php

use App\Exceptions\BusinessRuleViolation;
use App\Http\Controllers\PortalLegacyPathController;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\ApplyUserLocale;
use App\Http\Middleware\DecodeHashids;
use App\Http\Middleware\EnforceAuthSessionSecurity;
use App\Http\Middleware\EnforceMaintenance;
use App\Http\Middleware\EnforcePasswordChange;
use App\Http\Middleware\EnforceSupplierDomain;
use App\Http\Middleware\EnsurePasswordConfirmation;
use App\Http\Middleware\EnsurePendingTwoFactorChallenge;
use App\Http\Middleware\EnsureRegistrationSession;
use App\Http\Middleware\EnsureSsoSession;
use App\Http\Middleware\LimitOperationalRequests;
use App\Http\Middleware\NoStoreResponse;
use App\Http\Middleware\ProjectPortalLinks;
use App\Http\Middleware\RememberPurchasingListUrl;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\ShareAuthSplashState;
use App\Http\Middleware\SupplierScopeMiddleware;
use App\Http\Middleware\TrustProxies as AppTrustProxies;
use App\Http\Middleware\WrapWorkspaceShell;
use App\Support\PortalContext;
use App\Support\RateLimitResponse;
use App\Support\WorkspaceShell;
use Illuminate\Auth\AuthenticationException;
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
                abort_unless(config('sso.enabled'), 404);

                try {
                    $response = app()->call([app(AccessTokenController::class), 'issueToken']);
                } catch (OAuthServerException $exception) {
                    $response = $exception->getResponse();
                } catch (Throwable) {
                    // Never render/report raw protocol exceptions with request secrets.
                    $response = response()->json(['error' => 'server_error'], 503);
                }
                $response->headers->set('Cache-Control', 'no-store, private');
                $response->headers->set('Pragma', 'no-cache');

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

        // Outermost in the web group so responses rendered from exceptions thrown by inner
        // middleware (e.g. the 419 from ValidateCsrfToken) still get the security headers.
        $middleware->web(prepend: [
            AddSecurityHeaders::class,
        ], append: [
            ApplyUserLocale::class,
            ShareAuthSplashState::class,
            DecodeHashids::class,
            EnforceAuthSessionSecurity::class,
            EnsureSsoSession::class,
            EnforcePasswordChange::class,
            EnforceSupplierDomain::class,
            EnforceMaintenance::class,
            LimitOperationalRequests::class,
            ProjectPortalLinks::class,
            WrapWorkspaceShell::class,
        ]);
        $middleware->appendToPriorityList(StartSession::class, ApplyUserLocale::class);
        $middleware->appendToPriorityList(ApplyUserLocale::class, ShareAuthSplashState::class);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'supplier.scope' => SupplierScopeMiddleware::class,
            'password.confirm' => EnsurePasswordConfirmation::class,
            'purchasing.navigation' => RememberPurchasingListUrl::class,
            'mfa.pending' => EnsurePendingTwoFactorChallenge::class,
            'no-store' => NoStoreResponse::class,
            'registration.session' => EnsureRegistrationSession::class,
        ]);

        $middleware->redirectUsersTo(function () {
            if (auth()->check()) {
                if ($shortcutsHome = WorkspaceShell::shortcutsHomeUrl(auth()->user())) {
                    return $shortcutsHome;
                }

                return match (auth()->user()->role) {
                    'admin' => route('admin.dashboard', absolute: false),
                    'purchasing' => route('purchasing.dashboard', absolute: false),
                    'supplier', 'accounting', 'finance' => PortalContext::dashboard(auth()->user()),
                    'qc' => route('qc.dashboard', absolute: false),
                    'ga' => route('ga.dashboard', absolute: false),
                    'employee' => route('employee.claims.index', absolute: false),
                    default => route('login', absolute: false),
                };
            }

            return route('login', absolute: false);
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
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
        $exceptions->render(function (BusinessRuleViolation $exception, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
            }

            return back()
                ->withInput($request->except(['password', 'password_confirmation', 'current_password']))
                ->with('error', $exception->getMessage());
        });

        $exceptions->render(function (ThrottleRequestsException $exception, Request $request) {
            if ($request->expectsJson()) {
                return null;
            }

            return RateLimitResponse::warningRedirect($request, $exception->getHeaders());
        });
    })->create();
