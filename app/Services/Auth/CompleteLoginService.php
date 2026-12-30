<?php

namespace App\Services\Auth;

use App\Events\AuthSecurityEvent;
use App\Models\User;
use App\Services\MenuAccess\MenuAccessService;
use App\Services\NotificationService;
use App\Support\Auth\SessionLifecycle;
use App\Support\NotificationDomain;
use App\Support\PortalContextCodec;
use App\Support\PortalPath;
use App\Support\PortalSessionAuthorizer;
use App\Support\WorkspaceShell;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class CompleteLoginService
{
    public const INTENDED_USER_ID_KEY = 'url.intended_user_id';

    public const SSO_INTENDED_USER_ID_KEY = 'sso.intended_user_id';

    /** @var list<string> */
    private const NON_PAGE_ROUTE_PATTERNS = [
        'session.*',
        'sso.*',
        '*.grid-data',
        '*.satellite',
        '*.status',
        '*.unread-count',
        '*.search',
        '*.items-preview',
        '*.mark-paid-modal',
        '*.eligible-prs',
        '*.po-suggestions',
        '*.pr-suggestions',
        '*.records',
        '*.history',
        '*.summary',
        '*.errors',
        '*.errors.download',
        '*.materials',
        'ui.lookups.*',
        'table-views.*',
        'context-panel.*',
        'profile.print-defaults.*',
        'export-presets.*',
        'finance.invoices.summary',
        'supplier.goods-locations.options',
        'supplier.quotations.availability',
        'admin.menu-access.roles.*',
        'admin.menu-access.users.*',
        'admin.menu-access.audit-logs.*',
        'exports.definitions.*',
        'exports.search-suggestions',
        'exports.document-lookup',
        'notifications.summary',
        'conversations.drawer.*',
        'conversations.messages.*',
    ];

    public function __construct(
        private readonly KnownDeviceService $knownDevices,
        private readonly SessionInventoryService $sessions,
        private readonly SessionRevocationService $revocation,
        private readonly NotificationService $notifications,
        private readonly TwoFactorService $twoFactor,
        private readonly RememberTokenService $rememberTokens,
        private readonly SessionReconnectService $reconnect,
    ) {}

    public function complete(Request $request, User $user, bool $remember): void
    {
        $this->twoFactor->rejectAuthenticatedLogin($request);

        $freshUser = User::query()->find($user->getKey());

        if (! $freshUser?->isAuthenticationEligible()
            || ! $freshUser->hasSameAuthenticationConfigurationAs($user)) {
            $this->twoFactor->forgetPendingLoginFor($request, $user->getKey());

            throw ValidationException::withMessages(['email' => trans('auth.failed')])
                ->redirectTo(route('login'));
        }

        $user = $freshUser;
        // Password and two-factor sign-ins both end here, so a posted remember=1 cannot bypass the role rule.
        $remember = $remember && $this->rememberTokens->isAllowedFor($user);
        // Supersession: later failures must not restore obsolete pending proof.
        $this->twoFactor->forgetPendingLogin($request);
        // The audit listener reads request(), and a LoginRequest carries its own copy of the attributes.
        request()->attributes->set('auth_security.login_completed', true);

        $now = now()->timestamp;

        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate(true);
        $request->session()->forget([
            'supplier_context',
            'purchasing.last_list_url',
            'purchasing.index_urls',
            'purchasing.record_windows',
            'purchasing.record_window_recent',
            'sso.verified_at',
            'sso.client_id',
            'auth.password_confirmation_action',
            'benchmark_import_id',
            'registration_access_id',
            'registration_user_id',
            'registration_cycle_reference',
        ]);
        $ssoIntendedUserId = $request->session()->get(self::SSO_INTENDED_USER_ID_KEY);
        if (is_numeric($ssoIntendedUserId) && (int) $ssoIntendedUserId !== (int) $user->getKey()) {
            $request->session()->forget(['sso.intended', self::SSO_INTENDED_USER_ID_KEY]);
        }
        $request->session()->put([
            'auth_session_version' => (int) $user->auth_session_version,
            SessionLifecycle::ABSOLUTE_STARTED_KEY => $now,
            SessionLifecycle::LAST_ACTIVITY_KEY => $now,
        ]);

        $isNewDevice = $this->knownDevices->registerOrTouch($request, $user);
        $deviceHash = $this->knownDevices->currentDeviceHash($request);
        $this->reconnect->issueGrantCookie($request, $user, $now, $request->session()->getId());

        if ($remember) {
            $this->rememberTokens->issueForSession(
                $request,
                $user,
                $request->session()->getId(),
                $deviceHash,
            );
        }

        $evicted = $this->sessions->enforceConcurrentLimit(
            $user,
            $request->session()->getId(),
        );

        if ($evicted > 0) {
            if ($this->sessions->lastEvictionRevokedPerDeviceCount() === 0 && $user->getRememberToken() !== null) {
                $this->revocation->invalidateRememberTokens($user, $request);
            }
            event(new AuthSecurityEvent('concurrent_session_limit_enforced', $user, metadata: ['count' => $evicted]));
        }

        if ($isNewDevice) {
            event(new AuthSecurityEvent('new_device_login', $user));

            $this->notifications->send(
                $user,
                'new_device_login',
                'auth:new-device-login:'.Str::uuid(),
                'notifications.security.new_device.title',
                'notifications.security.new_device.message',
                route('profile.security', absolute: false).'#active-sessions',
                'monitor',
                ['domain' => NotificationDomain::GLOBAL],
            );

        }

        if (config('ui.auth_splash.enabled', false) && (! $request->expectsJson() || $request->hasHeader('X-Auth-Splash-Client'))) {
            $request->session()->put('ui.auth_splash', [
                'id' => (string) Str::uuid(),
                'reason' => 'post-login',
                'issued_at' => now()->timestamp,
                'target' => null,
            ]);
        }
    }

    /**
     * Resolve post-login destination directly to the role dashboard when the splash
     * handshake requests an immediate single-hop navigation, ensuring cross-role
     * or cross-user stale intended URLs fall back silently to an authorized landing.
     */
    public function resolvePostLoginDestination(
        Request $request,
        User $user,
        ?string $intended,
        ?int $intendedUserId = null,
    ): string {
        if ($intendedUserId !== null && $intendedUserId !== (int) $user->getKey()) {
            $intended = null;
        }

        $defaultDashboard = route('dashboard', absolute: false);
        $redirectUrl = TwoFactorService::safeIntendedUrl($request, $intended, $defaultDashboard);

        $dashboardPath = rtrim((string) parse_url($defaultDashboard, PHP_URL_PATH), '/');
        $redirectPath = rtrim((string) parse_url($redirectUrl, PHP_URL_PATH), '/');

        if ($redirectPath !== $dashboardPath && ! $this->isIntendedUrlAuthorizedForUser($request, $user, $redirectUrl)) {
            $redirectUrl = $defaultDashboard;
            $redirectPath = $dashboardPath;
        }

        if ($redirectPath === $dashboardPath && ! $user->must_change_password) {
            $shortcutsHome = WorkspaceShell::shortcutsHomeUrl($user, absolute: false);
            if ($shortcutsHome !== null) {
                return $shortcutsHome;
            }
        }

        if (! $request->hasHeader('X-Auth-Splash-Client')) {
            return $redirectUrl;
        }

        if ($user->must_change_password) {
            return route('profile.security', absolute: false);
        }

        if ($redirectPath !== $dashboardPath) {
            return $redirectUrl;
        }

        return app(MenuAccessService::class)->resolveLandingUrl($user, absolute: false)
            ?? $defaultDashboard;
    }

    private function isIntendedUrlAuthorizedForUser(Request $request, User $user, string $targetUrl): bool
    {
        $probe = $this->buildProbeRequest($request, $targetUrl);
        if (! $probe instanceof Request) {
            return false;
        }

        $matched = $this->matchProbeRoute($probe);
        if (! $matched instanceof Route || $matched->isFallback) {
            $strippedPath = PortalPath::strip($probe->getPathInfo());
            $canonicalPath = PortalPath::enabled()
                ? PortalPath::path($strippedPath)
                : $strippedPath;

            if ($canonicalPath !== $probe->getPathInfo()) {
                $query = $probe->getQueryString();
                $canonicalTarget = $canonicalPath.($query !== null && $query !== '' ? '?'.$query : '');
                $canonicalProbe = $this->buildProbeRequest($request, $canonicalTarget);
                if ($canonicalProbe instanceof Request) {
                    $matched = $this->matchProbeRoute($canonicalProbe);
                    $probe = $canonicalProbe;
                }
            }
        }

        if (! $matched instanceof Route || $matched->isFallback || ! in_array('GET', $matched->methods(), true)) {
            return false;
        }

        $routeName = (string) ($matched->getName() ?? '');
        if ($routeName === '') {
            return false;
        }

        if ($routeName === 'dashboard') {
            return true;
        }

        if ($routeName === 'passport.authorizations.authorize') {
            return (bool) config('sso.enabled');
        }

        if ($routeName === 'supplier-context.index') {
            return $user->isSupplier() && $user->isAuthenticationEligible();
        }

        if ($routeName === 'portal.page') {
            return $this->authorizePortalPageTarget($probe, $matched, $user);
        }

        $middlewares = $matched->gatherMiddleware();
        if (! in_array('auth', $middlewares, true) || in_array('registration.session', $middlewares, true)) {
            return false;
        }

        if (Str::is(self::NON_PAGE_ROUTE_PATTERNS, $routeName)) {
            return false;
        }

        return PortalSessionAuthorizer::canAccessResource($user, $routeName);
    }

    private function matchProbeRoute(Request $probe): ?Route
    {
        try {
            return app('router')->getRoutes()->match($probe);
        } catch (Throwable) {
            return null;
        }
    }

    private function authorizePortalPageTarget(Request $probe, Route $matched, User $user): bool
    {
        $pageUuid = strtolower((string) $matched->parameter('pageUuid', ''));
        if ($pageUuid === '') {
            return false;
        }

        $contextAppUuid = strtolower((string) config('portal_urls.context_urls.app_uuid', ''));
        if ($contextAppUuid !== '' && $pageUuid === $contextAppUuid) {
            if (! config('portal_urls.context_urls.enabled', false)) {
                return false;
            }

            if (! $probe->query->has('favoriteContext') && ! $probe->query->has('LogicalId')) {
                return $probe->query() === [] && $user->isAuthenticationEligible();
            }

            $rawFavoriteContext = $probe->query('favoriteContext');
            if (! is_string($rawFavoriteContext) || $rawFavoriteContext === '') {
                return false;
            }

            try {
                $decoded = PortalContextCodec::decodeScv2Payload($rawFavoriteContext, allowResource: true);
                if ($decoded['type'] === PortalContextCodec::TYPE_RESOURCE) {
                    PortalContextCodec::resolveResource($probe, $user);
                } else {
                    PortalContextCodec::resolve($probe, $user);
                }

                return true;
            } catch (Throwable) {
                return false;
            }
        }

        $mappedRoute = config('page_registry.'.$pageUuid);

        return is_string($mappedRoute) && PortalSessionAuthorizer::canAccess($user, $mappedRoute);
    }

    private function buildProbeRequest(Request $request, string $targetUrl): ?Request
    {
        if ($targetUrl === '' || str_starts_with($targetUrl, '//')) {
            return null;
        }

        $baseUrl = PortalPath::baseUrl($request);
        $server = [];

        if ($baseUrl !== '') {
            foreach (['SCRIPT_NAME', 'SCRIPT_FILENAME', 'PHP_SELF', 'HTTP_HOST', 'SERVER_NAME', 'SERVER_PORT', 'REQUEST_SCHEME', 'HTTPS'] as $key) {
                if ($request->server->has($key)) {
                    $server[$key] = $request->server->get($key);
                }
            }
            if (! isset($server['SCRIPT_NAME'])) {
                $server['SCRIPT_NAME'] = $baseUrl.'/index.php';
                $server['PHP_SELF'] = $baseUrl.'/index.php';
            }
        }

        $absoluteTarget = PortalPath::httpUrl($targetUrl, $request);

        return Request::create($absoluteTarget, 'GET', [], [], [], $server);
    }
}
