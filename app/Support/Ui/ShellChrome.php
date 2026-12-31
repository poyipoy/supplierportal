<?php

namespace App\Support\Ui;

use App\Models\LocalProcurementImport;
use App\Models\User;
use App\Services\Maintenance\MaintenanceResolver;
use App\Services\MenuAccess\MenuAccessService;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\PortalContext;
use App\Support\PortalPath;
use App\Support\WorkspaceShell;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * Single source of truth for the Infor LN-style outer shell chrome:
 * Right Side Utility Rail (Slide-Over Context & Utility Apps) and Bottom Operational Status Bar.
 */
final class ShellChrome
{
    /** @var array<string, array{code: string, description: string}>|null */
    private static ?array $routeSessionMap = null;

    /** Fallback codes for authenticated top-level pages intentionally absent from portal_sessions.php. */
    private const NON_SHELL_SESSION_CODES = [
        'profile.security' => 'prosec000m000',
        'profile.two-factor.setup' => 'pro2fa000m000',
        'profile.two-factor.recovery-codes' => 'pro2fa010m000',
        'supplier-context.index' => 'supctx000m000',
        'password.confirm' => 'secpwd000m000',
    ];

    public static function enabled(): bool
    {
        return (bool) config('ui.shell_chrome.enabled', true);
    }

    public static function resetCaches(): void
    {
        self::$routeSessionMap = null;
    }

    /**
     * Resolve the current screen's Infor-style session code, module key, and localized title.
     * Only inspects the currently matched route, never enumerating unauthorized sessions to the client.
     *
     * @return array{code: string, label: string, route: string, moduleKey: string}
     */
    public static function resolveSessionMeta(?Route $route, ?string $fallbackPath = null): array
    {
        $routeName = (string) ($route?->getName() ?? '');
        $path = $fallbackPath ?? (string) ($route?->uri() ?? '');
        $moduleKey = WorkspaceShell::moduleKeyForRouteName($routeName, $path);
        $menuLabel = WorkspaceShell::menuLabelForRoute($route);

        $map = self::routeSessionMap();
        if ($routeName !== '' && isset($map[$routeName])) {
            return [
                'code' => $map[$routeName]['code'],
                'label' => $menuLabel ?? $map[$routeName]['description'],
                'route' => $routeName,
                'moduleKey' => $moduleKey,
            ];
        }

        if ($routeName !== '' && isset(self::NON_SHELL_SESSION_CODES[$routeName])) {
            return [
                'code' => self::NON_SHELL_SESSION_CODES[$routeName],
                'label' => $menuLabel ?? self::fallbackTitleForRoute($routeName),
                'route' => $routeName,
                'moduleKey' => $moduleKey,
            ];
        }

        $derivedCode = $moduleKey !== ''
            ? strtolower((string) preg_replace('/[^a-z0-9]/i', '', substr($moduleKey, 0, 10))).'000m000'
            : 'adasi000m000';

        return [
            'code' => $derivedCode,
            'label' => $menuLabel ?? self::fallbackTitleForRoute($routeName),
            'route' => $routeName,
            'moduleKey' => $moduleKey,
        ];
    }

    /**
     * Build the role-, scope-, and menu-authorized shell chrome configuration for the outer shell.
     *
     * @param  array<string, mixed>  $preferences
     * @return array<string, mixed>
     */
    public static function payloadFor(User $user, Request $request, array $preferences = []): array
    {
        $menuAccess = app(MenuAccessService::class);
        $preferenceService = app(UserPreferenceService::class);
        $activeScope = $user->isSupplier() ? PortalContext::current($user) : null;

        // 1. Chat drawer capability (Purchasing & Import Supplier with Chat menu access only; 403 for Local/Finance/GA/Employee).
        $chatRoute = $user->role.'.conversations.index';
        $canChat = ($user->isPurchasing() || PortalContext::isImport($user))
            && RouteFacade::has($chatRoute)
            && $menuAccess->canAccessRoute($user, $chatRoute);

        // 2. Async Exports monitor capability (blocked for Local-only suppliers by EnforceSupplierDomain and unused by Employee).
        $canExports = ! $user->isEmployee()
            && (! $user->isSupplier() || $user->hasSupplierScope(PortalContext::SCOPE_IMPORT))
            && RouteFacade::has('exports.index')
            && $menuAccess->canAccessRoute($user, 'exports.index');

        // 3. Local PO/GR Imports monitor capability (Finance / Purchasing / Admin with LocalProcurementImport create permission).
        $localImportPrefix = match ($user->role) {
            'finance', 'admin' => 'finance.local-procurement',
            'purchasing' => 'purchasing.local-procurement',
            default => null,
        };
        $canLocalImports = $localImportPrefix !== null
            && RouteFacade::has($localImportPrefix.'.imports.index')
            && Gate::forUser($user)->allows('create', LocalProcurementImport::class)
            && $menuAccess->canAccessRoute($user, $localImportPrefix.'.index');

        // 4. Announcements feed capability (Import Supplier, Local Supplier, and Admin only).
        [$canAnnouncements, $announcementsFeedUrl, $announcementsPageUrl] = self::resolveAnnouncementsCapability(
            $user,
            $request,
            $menuAccess,
            $activeScope,
        );

        $sessionMeta = self::resolveSessionMeta($request->route(), $request->path());
        $displayTimezone = $preferenceService->displayTimezone($user, $preferences);
        $businessTimezone = BusinessTime::tz();

        return [
            'accountId' => (int) $user->getKey(),
            'portalScope' => $activeScope ?? ($user->isLocalOperator() || $user->isGa() || $user->isEmployee() ? 'local' : 'import'),
            'role' => (string) $user->role,
            'roleLabel' => __('navigation.roles.'.$user->role),
            'companyCoreLabel' => self::companyCoreLabel($user, $activeScope),
            'session' => $sessionMeta,
            'capabilities' => [
                'chat' => $canChat,
                'exports' => $canExports,
                'localImports' => $canLocalImports,
                'jobs' => $canExports || $canLocalImports,
                'announcements' => $canAnnouncements,
            ],
            'urls' => [
                'exportsJson' => $canExports ? PortalPath::routePath('exports.index', [], $request) : null,
                'exportsPage' => $canExports ? PortalPath::routePath('exports.index', [], $request) : null,
                'localImportsJson' => $canLocalImports
                    ? PortalPath::routePath($localImportPrefix.'.imports.index', ['active' => 1, 'include_recoverable' => 1], $request)
                    : null,
                'localImportsPage' => $canLocalImports
                    ? PortalPath::routePath($localImportPrefix.'.index', [], $request)
                    : null,
                'announcementsFeed' => $announcementsFeedUrl,
                'announcementsPage' => $announcementsPageUrl,
            ],
            'clock' => [
                'serverEpochMs' => (int) round(microtime(true) * 1000),
                'businessTimezone' => $businessTimezone,
                'businessTzLabel' => BusinessTime::label(),
                'displayTimezone' => $displayTimezone,
                'timeFormat' => (string) ($preferences['regional']['time_format'] ?? 'system'),
                'dateFormat' => (string) ($preferences['regional']['date_format'] ?? 'system'),
            ],
            'maintenanceNotice' => app(MaintenanceResolver::class)->upcomingNoticeFor($user),
            'helpDescriptions' => SessionHelpCatalog::descriptions(),
        ];
    }

    /**
     * @return array{0: bool, 1: ?string, 2: ?string}
     */
    private static function resolveAnnouncementsCapability(
        User $user,
        Request $request,
        MenuAccessService $menuAccess,
        ?string $activeScope,
    ): array {
        if ($user->isAdmin()) {
            $feed = RouteFacade::has('admin.announcements.grid-data')
                ? PortalPath::routePath('admin.announcements.grid-data', ['per_page' => 10, 'page' => 1], $request)
                : null;
            $page = RouteFacade::has('admin.announcements.index')
                ? PortalPath::routePath('admin.announcements.index', [], $request)
                : null;

            return [$feed !== null && $page !== null, $feed, $page];
        }

        if ($user->isSupplier()) {
            if ($activeScope === PortalContext::SCOPE_LOCAL && $user->hasSupplierScope(PortalContext::SCOPE_LOCAL)) {
                $allowed = RouteFacade::has('local-supplier.information.grid-data')
                    && $menuAccess->canAccessRoute($user, 'local-supplier.information', PortalContext::SCOPE_LOCAL);

                return $allowed
                    ? [
                        true,
                        PortalPath::routePath('local-supplier.information.grid-data', ['per_page' => 10, 'page' => 1], $request),
                        PortalPath::routePath('local-supplier.information', [], $request),
                    ]
                    : [false, null, null];
            }

            if ($user->hasSupplierScope(PortalContext::SCOPE_IMPORT) && $activeScope !== PortalContext::SCOPE_LOCAL) {
                $allowed = RouteFacade::has('supplier.announcements.grid-data')
                    && $menuAccess->canAccessRoute($user, 'supplier.announcements.index', PortalContext::SCOPE_IMPORT);

                return $allowed
                    ? [
                        true,
                        PortalPath::routePath('supplier.announcements.grid-data', ['per_page' => 10, 'page' => 1], $request),
                        PortalPath::routePath('supplier.announcements.index', [], $request),
                    ]
                    : [false, null, null];
            }
        }

        return [false, null, null];
    }

    private static function companyCoreLabel(User $user, ?string $activeScope): string
    {
        $companyShort = 'PT ADASI';

        if ($user->isSupplier()) {
            $scopeName = match ($activeScope) {
                PortalContext::SCOPE_IMPORT => __('shell_chrome.core.import'),
                PortalContext::SCOPE_LOCAL => __('shell_chrome.core.local'),
                default => null,
            };

            return $scopeName !== null ? $companyShort.' · '.$scopeName : $companyShort;
        }

        $core = match ($user->role) {
            'purchasing' => __('shell_chrome.core.import_local'),
            'qc' => __('shell_chrome.core.import'),
            'finance', 'accounting', 'ga', 'employee' => __('shell_chrome.core.local'),
            'admin' => __('shell_chrome.core.portal'),
            default => null,
        };

        return $core !== null ? $companyShort.' · '.$core : $companyShort;
    }

    private static function fallbackTitleForRoute(string $routeName): string
    {
        return match ($routeName) {
            'profile.security', 'profile.two-factor.setup', 'profile.two-factor.recovery-codes' => __('navigation.security'),
            'supplier-context.index' => __('navigation.choose_portal'),
            'password.confirm' => __('auth.confirm.heading'),
            default => __('navigation.dashboard'),
        };
    }

    /**
     * @return array<string, array{code: string, description: string}>
     */
    private static function routeSessionMap(): array
    {
        if (self::$routeSessionMap !== null) {
            return self::$routeSessionMap;
        }

        $sessions = config('portal_sessions', []);
        $map = [];

        if (is_array($sessions)) {
            foreach ($sessions as $action => $spec) {
                if (! is_string($action) || ! is_array($spec) || ! is_string($spec['route'] ?? null)) {
                    continue;
                }
                $routeName = $spec['route'];
                if (! isset($map[$routeName])) {
                    $map[$routeName] = [
                        'code' => $action,
                        'description' => (string) ($spec['description'] ?? $action),
                    ];
                }
            }
        }

        return self::$routeSessionMap = $map;
    }
}
