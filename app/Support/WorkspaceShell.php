<?php

namespace App\Support;

use App\Models\User;
use App\Services\MenuAccess\MenuAccessService;
use App\Services\QuickAccessService;
use App\Services\UserPreferenceService;
use Illuminate\Http\Request;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;

class WorkspaceShell
{
    public const EMBED_QUERY_PARAM = '_embed';

    /** @var array<string, array{uuidMap: array<string, array{key: string, url: string}>, pathMap: array<string, array{key: string, url: string}>, menuPathTitles: array<string, string>}> */
    private static array $moduleMapsCache = [];

    /** @var array<string, list<string>> */
    private static array $staticIndexPathsCache = [];

    /** @var array<string, array<string, string>> */
    private static array $menuRouteLabelMapCache = [];

    public const CLASS_SHELL_PAGE = 'shell_page';

    public const CLASS_TOP_LEVEL_SECURITY = 'top_level_security';

    public const CLASS_NON_SHELL_DIRECT = 'non_shell_direct';

    /** @var list<string> */
    private const TOP_LEVEL_SECURITY_PATTERNS = [
        'login',
        'logout',
        'password.*',
        'two-factor.*',
        'passport.*',
        'sso.*',
        'supplier.register',
        'supplier.register.*',
        'supplier.registration.*',
        'receipts.*',
        'profile.security',
        'profile.two-factor.*',
        'supplier-context.*',
        'locale.*',
    ];

    /** @var list<string> */
    private const NON_SHELL_DIRECT_PATTERNS = [
        'dashboard',
        'portal.page',
        'purchasing.comparison.show',
        'session.status',
        'session.reconnect',
        'session.reauth',
        'profile.workspace-shortcuts.update',
        'profile.theme.update',
        'profile.print-defaults.*',
        'profile.avatar.*',
        'users.avatar.show',
        'context-panel.*',
        'conversations.drawer.*',
        'conversations.unread-count',
        'conversations.messages.*',
        'conversations.participants.*',
        'conversations.attachments.*',
        'supplier.conversations.start',
        'negotiations.*',
        'notifications.summary',
        'notifications.unread-count',
        'export-presets.*',
        'exports.definitions.*',
        'exports.download',
        'exports.status',
        'exports.search-suggestions',
        'exports.document-lookup',
        'attachments.*',
        'local-invoice-documents.*',
        'ga-claim-documents.*',
        'supplier-master-documents.*',
        'supplier-registrations.document',
        'shared.pdf.*',
        '*.print',
        '*.documents.show',
        '*.export',
        '*.export.*',
        'purchasing.export.*',
        'supplier.export.*',
        'qc.export.*',
        '*.import-template',
        '*.import.*.template',
        '*.benchmark.template',
        '*.grid-data',
        '*.items-preview',
        '*.mark-paid-modal',
        'table-views.*',
        '*.materials',
        '*.search',
        // JSON endpoints that are not pages (they return data, never HTML).
        '*.analytics.*',
        'ui.lookups.*',
        'global-search.*',
        'finance.invoices.summary',
        '*.eligible-prs',
        '*.po-suggestions',
        '*.pr-suggestions',
        '*.status',
        '*.errors',
        '*.errors.download',
        '*.records',
        '*.history',
        '*.satellite',
        'supplier.goods-locations.options',
        'supplier.quotations.availability',
        'admin.menu-access.roles.*',
        'admin.menu-access.users.*',
        'admin.menu-access.audit-logs.*',
    ];

    public static function enabled(): bool
    {
        return (bool) config('ui.workspace_shell.enabled', false);
    }

    public static function maxSessions(): int
    {
        return max(2, min(20, (int) config('ui.workspace_shell.max_sessions', config('ui.workspace_shell.max_tabs', 36))));
    }

    public static function maxTabs(): int
    {
        return self::maxSessions();
    }

    public static function maxLiveFrames(): int
    {
        return max(2, min(12, (int) config('ui.workspace_shell.max_live_frames', 18)));
    }

    public static function maxPinnedSessions(): int
    {
        return max(1, min(8, intdiv(self::maxSessions(), 2)));
    }

    public static function staleAfterSeconds(): int
    {
        return max(15, (int) config('ui.workspace_shell.stale_after_seconds', 120));
    }

    public static function slotTimeoutMs(): int
    {
        return max(5000, min(120000, (int) config('ui.workspace_shell.slot_timeout_ms', 30000)));
    }

    public static function dataReadyTimeoutMs(): int
    {
        return max(3000, min(60000, (int) config('ui.workspace_shell.data_ready_timeout_ms', 12000)));
    }

    public static function queueWaitTimeoutMs(): int
    {
        return max(10000, min(180000, (int) config('ui.workspace_shell.queue_wait_timeout_ms', 60000)));
    }

    public static function serverTabsTimeoutMs(): int
    {
        return max(5000, min(120000, (int) config('ui.workspace_shell.server_tabs_timeout_ms', 30000)));
    }

    public static function classifyRoute(?Route $route): string
    {
        if (! $route) {
            return self::CLASS_NON_SHELL_DIRECT;
        }

        if (! in_array('GET', $route->methods(), true)) {
            return self::CLASS_NON_SHELL_DIRECT;
        }

        $name = (string) ($route->getName() ?? '');
        $middlewares = $route->gatherMiddleware();

        if (
            self::hasPasswordConfirmMiddleware($middlewares)
            || in_array('guest', $middlewares, true)
            || in_array('mfa.pending', $middlewares, true)
            || self::matchesAnyPattern($name, self::TOP_LEVEL_SECURITY_PATTERNS)
        ) {
            return self::CLASS_TOP_LEVEL_SECURITY;
        }

        if ($name === '' || self::matchesAnyPattern($name, self::NON_SHELL_DIRECT_PATTERNS)) {
            return self::CLASS_NON_SHELL_DIRECT;
        }

        if (! in_array('auth', $middlewares, true)) {
            return self::CLASS_TOP_LEVEL_SECURITY;
        }

        return self::CLASS_SHELL_PAGE;
    }

    /**
     * @param  array<int, mixed>  $middlewares
     */
    private static function hasPasswordConfirmMiddleware(array $middlewares): bool
    {
        foreach ($middlewares as $middleware) {
            if (is_string($middleware)
                && ($middleware === 'password.confirm' || str_starts_with($middleware, 'password.confirm:'))) {
                return true;
            }
        }

        return false;
    }

    public static function isShellEligibleRoute(?Route $route): bool
    {
        return self::classifyRoute($route) === self::CLASS_SHELL_PAGE;
    }

    public static function isFrameableRoute(?Route $route): bool
    {
        return self::classifyRoute($route) === self::CLASS_SHELL_PAGE;
    }

    public static function isEmbedQueryPresent(Request $request): bool
    {
        return $request->query(self::EMBED_QUERY_PARAM) === '1'
            || $request->query(self::EMBED_QUERY_PARAM) === 'true'
            || $request->input(self::EMBED_QUERY_PARAM) === '1';
    }

    public static function isEmbedRequest(Request $request): bool
    {
        if (self::isEmbedQueryPresent($request)) {
            return true;
        }

        return strtolower((string) $request->headers->get('Sec-Fetch-Dest')) === 'iframe';
    }

    public static function isAllowedEmbedRequest(Request $request): bool
    {
        if (! self::enabled() || ! $request->user()) {
            return false;
        }

        if (! self::isEmbedRequest($request)) {
            return false;
        }

        return self::isFrameableRoute($request->route());
    }

    public static function originatedFromEmbed(Request $request): bool
    {
        if (self::isEmbedRequest($request)) {
            return true;
        }

        $referer = (string) $request->headers->get('referer', '');
        if ($referer === '') {
            return false;
        }

        $query = parse_url($referer, PHP_URL_QUERY);
        if (! is_string($query) || $query === '') {
            return false;
        }

        parse_str($query, $params);

        return ($params[self::EMBED_QUERY_PARAM] ?? null) === '1';
    }

    private static function probeRequestForTarget(Request $request, string $targetUrl): ?Request
    {
        if ($targetUrl === '' || str_starts_with($targetUrl, '//') || str_contains($targetUrl, 'signature=')) {
            return null;
        }

        $targetHost = parse_url($targetUrl, PHP_URL_HOST);
        if (is_string($targetHost) && $targetHost !== '' && strcasecmp($targetHost, $request->getHost()) !== 0) {
            return null;
        }

        $absoluteTarget = str_starts_with($targetUrl, '/')
            ? $request->getSchemeAndHttpHost().$targetUrl
            : $targetUrl;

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

        $probe = Request::create($absoluteTarget, 'GET', [], [], [], $server);

        if ($baseUrl !== '' && PortalPath::baseUrl($probe) !== $baseUrl) {
            return null;
        }

        return $probe;
    }

    public static function isEligibleRedirectTarget(Request $request, string $targetUrl): bool
    {
        $probe = self::probeRequestForTarget($request, $targetUrl);
        if (! $probe instanceof Request) {
            return false;
        }

        try {
            $matched = app('router')->getRoutes()->match($probe);
        } catch (\Throwable) {
            return false;
        }

        return self::isShellEligibleRoute($matched);
    }

    /**
     * Resolve a redirect target emitted during an embedded iframe request into a frame-safe
     * `_embed=1` URL. Never rewrites top-level security targets (/login, /confirm-password, etc.).
     */
    public static function resolveEmbeddedRedirectTarget(Request $request, string $targetUrl): ?string
    {
        $probe = self::probeRequestForTarget($request, $targetUrl);
        if (! $probe instanceof Request) {
            return null;
        }

        try {
            $matched = app('router')->getRoutes()->match($probe);
        } catch (\Throwable) {
            return null;
        }

        $classification = self::classifyRoute($matched);
        if ($classification === self::CLASS_SHELL_PAGE) {
            return self::appendEmbedParam($targetUrl);
        }

        if ($classification === self::CLASS_TOP_LEVEL_SECURITY) {
            return null;
        }

        $user = $request->user();
        if (! $user instanceof User) {
            return null;
        }

        $routeName = (string) ($matched->getName() ?? '');

        if ($routeName === 'portal.page') {
            if ($probe->query->has('favoriteContext')) {
                $rawCtx = $probe->query('favoriteContext');
                if (is_string($rawCtx) && $rawCtx !== '') {
                    try {
                        $decodedCtx = PortalContextCodec::decodeScv2Payload($rawCtx, allowResource: true);
                        if ($decodedCtx['type'] === PortalContextCodec::TYPE_RESOURCE) {
                            $resolvedResource = PortalContextCodec::resolveResource($probe, $user);

                            return (string) $resolvedResource['internalUrl'];
                        }
                    } catch (\Throwable) {
                        return null;
                    }
                }
                try {
                    $resolved = PortalContextCodec::resolve($probe, $user);

                    return (string) $resolved['internalEmbedUrl'];
                } catch (\Throwable) {
                    // Fall through to safe authenticated dashboard fallback when context is invalid.
                }
            }

            $pageUuid = strtolower((string) $matched->parameter('pageUuid', ''));
            $mappedRoute = $pageUuid !== '' ? config('page_registry.'.$pageUuid) : null;
            if (is_string($mappedRoute) && $mappedRoute !== 'dashboard' && PortalSessionAuthorizer::canAccess($user, $mappedRoute)) {
                $mappedObj = RouteFacade::getRoutes()->getByName($mappedRoute);
                if ($mappedObj instanceof Route && self::isShellEligibleRoute($mappedObj)) {
                    try {
                        return self::appendEmbedParam(PortalPath::httpUrl(route($mappedRoute, absolute: false), $request));
                    } catch (\Throwable) {
                        // Fall through to safe dashboard fallback.
                    }
                }
            }

            $fallback = PortalPath::httpUrl(PortalContext::dashboard($user), $request);

            return self::isEligibleRedirectTarget($request, $fallback)
                ? self::appendEmbedParam($fallback)
                : null;
        }

        if ($routeName === 'dashboard') {
            $fallback = PortalPath::httpUrl(PortalContext::dashboard($user), $request);

            return self::isEligibleRedirectTarget($request, $fallback)
                ? self::appendEmbedParam($fallback)
                : null;
        }

        return null;
    }

    public static function appendEmbedParam(string $url): string
    {
        if ($url === '') {
            return $url;
        }

        [$beforeFragment, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$pathPart, $queryPart] = array_pad(explode('?', $beforeFragment, 2), 2, '');

        $params = [];
        if ($queryPart !== '') {
            parse_str($queryPart, $params);
        }

        $params[self::EMBED_QUERY_PARAM] = '1';
        $rebuilt = $pathPart.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return $fragment !== null && $fragment !== '' ? $rebuilt.'#'.$fragment : $rebuilt;
    }

    /**
     * @param  list<string>  $extraKeys
     */
    public static function stripEmbedParam(string $url, array $extraKeys = []): string
    {
        if ($url === '' || ! str_contains($url, '?')) {
            return $url;
        }

        [$beforeFragment, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$pathPart, $queryPart] = array_pad(explode('?', $beforeFragment, 2), 2, '');

        if ($queryPart === '') {
            return $url;
        }

        parse_str($queryPart, $params);
        unset($params[self::EMBED_QUERY_PARAM]);
        foreach ($extraKeys as $extraKey) {
            unset($params[$extraKey]);
        }

        $rebuilt = $params === []
            ? $pathPart
            : $pathPart.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return $fragment !== null && $fragment !== '' ? $rebuilt.'#'.$fragment : $rebuilt;
    }

    public static function extractPageTitle(string $html, string $fallback = 'ADASI Portal'): string
    {
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $matches)) {
            $raw = html_entity_decode(trim(strip_tags($matches[1])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $clean = preg_replace('/\s+-\s+ADASI(?:\s+Supplier)?\s+Portal$/i', '', $raw);
            if (is_string($clean) && trim($clean) !== '') {
                return trim($clean);
            }
        }

        return $fallback;
    }

    public static function moduleKeyForRoute(?Route $route, string $path = ''): string
    {
        $name = (string) ($route?->getName() ?? '');

        return self::moduleKeyForRouteName($name, $path);
    }

    public static function moduleKeyForRouteName(string $name, string $path = ''): string
    {
        if ($name !== '') {
            if (str_contains($name, 'dashboard')) {
                return 'dashboard';
            }

            foreach ([
                'drp.ga' => 'drp-ga',
                'drp.supplier' => 'drp-supplier',
                'drp.paid' => 'drp-paid',
                'drp-ga' => 'drp-ga',
                'drp-supplier' => 'drp-supplier',
                'drp-paid' => 'drp-paid',
                'master-data.material-hs-code' => 'master-data-hs-code',
                'master-data.reference-prices' => 'master-data-reference-prices',
                'master-data.exchange-rates' => 'master-data-exchange-rates',
                'master-data.departments' => 'master-data-departments',
                'master-data.master-data-quality' => 'master-data-quality',
                'supplier-registrations' => 'supplier-registrations',
                'import-suppliers' => 'import-suppliers',
                'purchase-orders' => 'purchase-orders',
                'payment-vouchers' => 'payment-vouchers',
                'payment-schedule' => 'payment-schedule',
                'physical-verification' => 'physical-verification',
                'local-procurement' => 'local-procurement',
                'local-vendors' => 'local-vendors',
                'local-invoices' => 'local-vendors',
                'master-invoices' => 'master-invoices',
                'master-data-quality' => 'master-data-quality',
                'material-hs-code' => 'material-hs-code',
                'reference-prices' => 'reference-prices',
                'exchange-rates' => 'exchange-rates',
                'auth-audit-logs' => 'auth-audit-logs',
                'vendor-master' => 'vendor-master',
                'vendor-profile' => 'vendor-profile',
                'company-profile' => 'company-profile',
                'price-history' => 'price-history',
                'supplier-audits' => 'supplier-audits',
                'ga-claims' => 'ga-claims',
                'requisitions' => 'requisitions',
                'quotations' => 'quotations',
                'comparison' => 'comparison',
                'goods-locations' => 'shipments',
                'shipments' => 'shipments',
                'periods' => 'periods',
                'claims' => 'claims',
                'reports' => 'reports',
                'announcements' => 'announcements',
                'menu-access' => 'menu-access',
                'maintenance' => 'maintenance',
                'users' => 'users',
                'invoices' => 'invoices',
                'forecast' => 'forecast',
                'overpayments' => 'overpayments',
                'employees' => 'employees',
                'departments' => 'departments',
                'business-holidays' => 'business-holidays',
                'inspections' => 'inspections',
                'requests' => 'requests',
                'conversations' => 'conversations',
                'information' => 'information',
                'notifications' => 'notifications',
                'profile' => 'profile',
                'exports' => 'exports',
                'vouchers' => 'vouchers',
                'drp' => 'drp',
            ] as $needle => $moduleKey) {
                if (str_contains($name, $needle)) {
                    return $moduleKey;
                }
            }
        }

        $trimmed = trim($path, '/');
        if ($trimmed === '') {
            return 'dashboard';
        }

        return Str::slug(str_replace('/', '-', $trimmed));
    }

    /**
     * Authoritative sidebar & account route-name -> localized label map so parent workspace tabs
     * keep the exact menu title shown in navigation regardless of verbose page <title> copy.
     *
     * @return array<string, string>
     */
    public static function menuRouteLabelMap(): array
    {
        $locale = app()->getLocale();
        if (isset(self::$menuRouteLabelMapCache[$locale])) {
            return self::$menuRouteLabelMapCache[$locale];
        }

        return self::$menuRouteLabelMapCache[$locale] = [
            'dashboard' => __('navigation.dashboard'),
            'accounting.dashboard' => __('navigation.dashboard'),
            'accounting.invoices.index' => __('navigation.invoice_register'),
            'accounting.physical-verification' => __('navigation.physical_verification'),
            'accounting.payment-schedule' => __('navigation.payment_schedule'),
            'accounting.reports' => __('navigation.reports'),
            'admin.dashboard' => __('navigation.dashboard'),
            'admin.users.index' => __('navigation.users'),
            'admin.exchange-rates.index' => __('navigation.exchange_rates'),
            'admin.departments.index' => __('navigation.departments'),
            'admin.departments.show' => __('navigation.departments'),
            'admin.business-holidays.index' => __('navigation.business_holidays'),
            'admin.reference-prices.index' => __('materials.reference_prices.nav'),
            'admin.material-hs-code.index' => __('navigation.materials'),
            'admin.material-masters.index' => __('navigation.materials'),
            'admin.hs-code-rules.index' => __('navigation.materials'),
            'admin.master-data-quality.index' => __('navigation.materials'),
            'admin.auth-audit-logs.index' => __('navigation.auth_audit'),
            'admin.menu-access.index' => __('navigation.menu_access'),
            'admin.maintenance.index' => __('navigation.maintenance'),
            'admin.announcements.index' => __('navigation.announcements'),
            'supplier-registrations.index' => __('navigation.supplier_registrations'),
            'exports.index' => __('navigation.export_history'),
            'finance.dashboard' => __('navigation.dashboard'),
            'finance.invoices.index' => __('navigation.invoice_register'),
            'finance.ga-claims.index' => __('navigation.ga_claims'),
            'finance.drp.supplier' => __('navigation.drp_supplier'),
            'finance.drp.ga' => __('navigation.drp_ga'),
            'finance.drp.paid.index' => __('navigation.drp_paid'),
            'finance.payment-vouchers.index' => __('navigation.payment_vouchers'),
            'finance.ga-claims.advances.index' => __('navigation.advance_monitoring'),
            'finance.overpayments.index' => __('navigation.supplier_overpayment'),
            'finance.local-procurement.index' => __('navigation.master_po_gr'),
            'finance.master-invoices' => __('navigation.master_invoices'),
            'finance.vendor-master.index' => __('navigation.master_vendor'),
            'finance.employees.index' => __('navigation.employee_master'),
            'finance.employees.show' => __('navigation.employee_bank_accounts'),
            'finance.departments.index' => __('navigation.departments'),
            'finance.departments.show' => __('navigation.departments'),
            'finance.business-holidays.index' => __('navigation.business_holidays'),
            'ga.dashboard' => __('navigation.dashboard'),
            'ga.employees.index' => __('navigation.employee_master'),
            'ga.employees.show' => __('navigation.employee_bank_accounts'),
            'ga.payment-vouchers.index' => __('navigation.payment_vouchers'),
            'employee.claims.index' => __('navigation.claim_vouchers'),
            'employee.claims.create' => __('navigation.submit_claim_voucher'),
            'dept-head.approvals.index' => __('navigation.dept_head_approvals'),
            'dept-head.approvals.show' => __('navigation.dept_head_approvals'),
            'ga.approvals.index' => __('navigation.ga_approvals'),
            'ga.approvals.show' => __('navigation.ga_approvals'),
            'local-supplier.dashboard' => __('navigation.dashboard'),
            'local-supplier.invoices.create' => __('navigation.submit_invoice'),
            'local-supplier.invoices.index' => __('navigation.invoice_register'),
            'local-supplier.purchase-orders.index' => __('navigation.purchase_orders'),
            'local-supplier.vendor-profile.show' => __('navigation.vendor_profile'),
            'local-supplier.supplier-audits.index' => __('navigation.supplier_audit'),
            'local-supplier.information' => __('navigation.announcements'),
            'purchasing.dashboard' => __('navigation.dashboard'),
            'purchasing.outstanding-materials.index' => __('navigation.outstanding_materials'),
            'purchasing.periods.index' => __('navigation.period_management'),
            'purchasing.requisitions.index' => __('navigation.requisition'),
            'purchasing.import-suppliers.index' => __('navigation.import_suppliers'),
            'purchasing.quotations.index' => __('navigation.quotation'),
            'purchasing.comparison.inter-supplier' => __('navigation.price_comparison'),
            'purchasing.comparison.historical' => __('navigation.price_comparison'),
            'purchasing.comparison.vs-best' => __('navigation.price_comparison'),
            'purchasing.purchase-orders.index' => __('navigation.purchase_order'),
            'purchasing.shipments.index' => __('navigation.shipment_logistics_short'),
            'purchasing.arrival-schedule.index' => __('arrival_schedule.title'),
            'purchasing.local-vendors.index' => __('navigation.local_vendors'),
            'purchasing.supplier-audits.index' => __('navigation.supplier_audit'),
            'purchasing.local-procurement.index' => __('navigation.local_po_gr'),
            'purchasing.drp.supplier' => __('navigation.drp_supplier'),
            'purchasing.drp.ga' => __('navigation.drp_ga'),
            'purchasing.drp.paid.index' => __('navigation.drp_paid'),
            'purchasing.payment-vouchers.index' => __('navigation.payment_vouchers'),
            'purchasing.master-data.material-hs-code.index' => __('navigation.materials'),
            'purchasing.master-data.material-masters.index' => __('navigation.materials'),
            'purchasing.master-data.hs-code-rules.index' => __('navigation.materials'),
            'purchasing.master-data.master-data-quality.index' => __('navigation.materials'),
            'purchasing.master-data.reference-prices.index' => __('materials.reference_prices.nav'),
            'purchasing.master-data.exchange-rates.index' => __('navigation.exchange_rates'),
            'purchasing.master-data.departments.index' => __('navigation.departments'),
            'purchasing.master-data.departments.show' => __('navigation.departments'),
            'purchasing.conversations.index' => __('common.chat.title'),
            'purchasing.claims.index' => __('navigation.material_claim'),
            'purchasing.reports.index' => __('navigation.report'),
            'qc.dashboard' => __('navigation.dashboard'),
            'qc.inspections.index' => __('navigation.qc_inspection'),
            'supplier.dashboard' => __('navigation.dashboard'),
            'supplier.outstanding-materials.index' => __('navigation.outstanding_materials'),
            'supplier.quotations.index' => __('navigation.quotation_period'),
            'supplier.requests.index' => __('navigation.purchasing_requests'),
            'supplier.purchase-orders.index' => __('navigation.purchase_order'),
            'supplier.shipments.index' => __('navigation.shipments_deliveries_short'),
            'supplier.arrival-schedule.index' => __('arrival_schedule.title'),
            'supplier.goods-locations.index' => __('shipments.preshipment.locations_title'),
            'supplier.conversations.index' => __('common.chat.title'),
            'supplier.claims.index' => __('navigation.material_claim'),
            'supplier.price-history.index' => __('navigation.price_history'),
            'supplier.announcements.index' => __('navigation.adasi_information'),
            'supplier.company-profile.show' => __('navigation.company_profile'),
            'profile.edit' => __('navigation.profile'),
            'profile.customization' => __('navigation.customization'),
            'profile.notifications' => __('navigation.notification_settings'),
            'notifications.index' => __('common.notification.title'),
        ];
    }

    public static function menuLabelForRoute(?Route $route): ?string
    {
        $name = (string) ($route?->getName() ?? '');
        if ($name === '') {
            return null;
        }

        $map = self::menuRouteLabelMap();

        return $map[$name] ?? null;
    }

    /**
     * Build UUID and canonical-path module lookup maps so both PageRegistry UUID links and direct route links
     * resolve deterministically to the same single tab per module.
     *
     * @return array{uuidMap: array<string, array{key: string, url: string}>, pathMap: array<string, array{key: string, url: string}>, menuPathTitles: array<string, string>}
     */
    public static function moduleLookupMaps(?User $user = null, ?string $activeScopeOverride = null, ?Request $request = null): array
    {
        $user ??= auth()->user();
        if (! $user instanceof User) {
            return [
                'uuidMap' => [],
                'pathMap' => [],
                'menuPathTitles' => [],
            ];
        }

        $activeScope = $user->isSupplier()
            ? ($activeScopeOverride ?? PortalContext::current($user) ?? '__none__')
            : null;
        $scopeGrants = $user->isSupplier() ? implode(',', $user->supplierScopeValues()) : '';
        $locale = app()->getLocale();
        $rawPrefix = trim(PortalPath::prefix(), '/');
        $httpBase = PortalPath::baseUrl($request);
        $hostKey = app()->runningInConsole() && ! app()->runningUnitTests()
            ? 'cli'
            : (string) ($request?->getSchemeAndHttpHost() ?? request()->getSchemeAndHttpHost());
        $routes = RouteFacade::getRoutes();
        $memoKey = implode('|', [
            (string) spl_object_id($routes),
            self::routeCountToken($routes),
            $locale,
            $httpBase,
            $rawPrefix,
            $hostKey,
            (string) $user->getKey(),
            (string) ($user->role ?? ''),
            (string) ($activeScope ?? ''),
            $scopeGrants,
            $user->is_active ? '1' : '0',
            app(MenuAccessService::class)->versionTokenFor($user, $activeScope === '__none__' ? null : $activeScope),
        ]);

        if (isset(self::$moduleMapsCache[$memoKey])) {
            return self::$moduleMapsCache[$memoKey];
        }

        $registry = config('page_registry', []);
        $prefix = PortalPath::httpPrefix($request);
        $uuidMap = [];
        $pathMap = [];
        $menuPathTitles = [];
        $routeLabels = self::menuRouteLabelMap();
        $mappedRoutes = [];

        if (is_array($registry)) {
            foreach ($registry as $uuid => $routeName) {
                if (! is_string($uuid) || ! is_string($routeName)) {
                    continue;
                }
                if (! PortalSessionAuthorizer::canAccess($user, $routeName, $activeScope)) {
                    continue;
                }

                $routeObj = $routes->getByName($routeName);
                if ($routeName === 'dashboard') {
                    // Resolve generic dashboard UUID to the user's frameable role dashboard; skip top-level context picker.
                    $resolvedDash = PortalContext::dashboard($user, absolute: true);
                    $dashPath = rtrim((string) parse_url($resolvedDash, PHP_URL_PATH), '/') ?: '/';
                    if (str_contains($dashPath, '/supplier-context')) {
                        continue;
                    }
                    $uuidMap[$prefix.'/'.strtolower($uuid)] = ['key' => 'dashboard', 'url' => $resolvedDash];

                    continue;
                }

                if (! $routeObj instanceof Route || ! self::isShellEligibleRoute($routeObj)) {
                    continue;
                }

                try {
                    $targetUrl = route($routeName);
                } catch (\Throwable) {
                    continue;
                }

                $targetPath = rtrim((string) parse_url($targetUrl, PHP_URL_PATH), '/') ?: '/';
                $key = self::moduleKeyForRouteName($routeName, $targetPath);
                $entry = ['key' => $key, 'url' => $targetUrl];

                $uuidMap[$prefix.'/'.strtolower($uuid)] = $entry;
                $pathMap[$targetPath] = $entry;
                if (isset($routeLabels[$routeName])) {
                    $menuPathTitles[$targetPath] = $routeLabels[$routeName];
                }
                $mappedRoutes[$routeName] = true;
            }
        }

        foreach ($routeLabels as $routeName => $label) {
            if (isset($mappedRoutes[$routeName])) {
                continue;
            }
            if (! PortalSessionAuthorizer::canAccess($user, $routeName, $activeScope)) {
                continue;
            }

            try {
                $targetUrl = route($routeName);
            } catch (\Throwable) {
                continue;
            }

            $targetPath = rtrim((string) parse_url($targetUrl, PHP_URL_PATH), '/') ?: '/';
            if (! isset($pathMap[$targetPath])) {
                $pathMap[$targetPath] = [
                    'key' => self::moduleKeyForRouteName($routeName, $targetPath),
                    'url' => $targetUrl,
                ];
            }
            $menuPathTitles[$targetPath] = $label;
        }

        return self::$moduleMapsCache[$memoKey] = [
            'uuidMap' => $uuidMap,
            'pathMap' => $pathMap,
            'menuPathTitles' => $menuPathTitles,
        ];
    }

    /**
     * Route count for memo keys. A cached route table never changes during a request, and asking it for its
     * routes builds one Route object per route, so it is identified by its class instead of being counted.
     */
    public static function routeCountToken(object $routes): string
    {
        return $routes instanceof CompiledRouteCollection
            ? 'compiled'
            : (string) count($routes->getRoutes());
    }

    /**
     * Reset in-process lookup caches (used when routes or page registry config change in tests).
     */
    public static function resetCaches(): void
    {
        self::$moduleMapsCache = [];
        self::$staticIndexPathsCache = [];
        self::$menuRouteLabelMapCache = [];
        PortalContextCodec::resetCaches();
        PortalPath::resetCache();
    }

    /**
     * Deterministic per-session one-time prerender cache key for handing off the top-level
     * shell request's already-rendered embedded HTML directly to its initial iframe request.
     */
    public static function prerenderCacheKey(Request $request): ?string
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return null;
        }

        $sessionId = $request->hasSession() ? (string) $request->session()->getId() : '';
        $cleanUrl = self::stripEmbedParam($request->fullUrl(), ['favoriteContext', 'LogicalId']);
        $fingerprint = implode('|', [
            (string) $user->getKey(),
            (string) ($user->role ?? ''),
            (string) ((int) ($user->auth_session_version ?? 0)),
            (string) (PortalContext::current() ?? ''),
            app(MenuAccessService::class)->versionTokenFor($user),
            $sessionId,
            app()->getLocale(),
            $cleanUrl,
        ]);

        return 'workspace_shell.prerender.'.$user->getKey().'.'.sha1($fingerprint);
    }

    /**
     * Collect parameter-free GET shell route paths (excluding create screens) so sibling overview views
     * stay in-place instead of opening duplicate child tabs.
     *
     * @param  array<string, mixed>  $pathMap
     * @return list<string>
     */
    private static function staticIndexPaths(array $pathMap, ?Request $request = null): array
    {
        $httpBase = PortalPath::baseUrl($request);
        $rawPrefix = trim(PortalPath::prefix(), '/');
        $routeCount = self::routeCountToken(RouteFacade::getRoutes());
        $memoKey = $httpBase.'|'.$rawPrefix.'|'.$routeCount.'|'.count($pathMap);

        if (isset(self::$staticIndexPathsCache[$memoKey])) {
            return self::$staticIndexPathsCache[$memoKey];
        }

        $paths = [];
        foreach (array_keys($pathMap) as $path) {
            if (is_string($path) && $path !== '' && ! str_ends_with($path, '/create')) {
                $paths[$path] = true;
            }
        }

        $scannedRoutes = Cache::remember(
            'workspace_shell.static_index_routes.'.sha1($httpBase.'|'.$rawPrefix.'|'.$routeCount),
            now()->addMinutes(10),
            static function () use ($request): array {
                $routePaths = [];
                foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
                    if (! in_array('GET', $route->methods(), true) || $route->parameterNames() !== []) {
                        continue;
                    }

                    $name = (string) ($route->getName() ?? '');
                    if ($name === '' || Str::endsWith($name, '.create') || ! self::isShellEligibleRoute($route)) {
                        continue;
                    }

                    try {
                        $relative = PortalPath::routePath($name, [], $request);
                    } catch (\Throwable) {
                        continue;
                    }

                    $normalized = rtrim((string) parse_url($relative, PHP_URL_PATH), '/') ?: '/';
                    if (! str_ends_with($normalized, '/create')) {
                        $routePaths[$normalized] = true;
                    }
                }

                return array_keys($routePaths);
            }
        );

        foreach ($scannedRoutes as $normalized) {
            $paths[$normalized] = true;
        }

        return self::$staticIndexPathsCache[$memoKey] = array_keys($paths);
    }

    /**
     * Build initial view data for the outer workspace shell layout.
     *
     * @return array<string, mixed>
     */
    public static function shellViewData(Request $request, string $innerHtml, ?Route $route = null): array
    {
        $internalCleanUrl = self::stripEmbedParam($request->fullUrl());
        $embedUrl = self::appendEmbedParam($internalCleanUrl);
        $moduleKey = self::moduleKeyForRoute($route, $request->path());
        $menuTitle = self::menuLabelForRoute($route);
        $title = $menuTitle ?? self::extractPageTitle($innerHtml);
        $outerCleanUrl = self::projectOuterDisplayUrl($internalCleanUrl, $request->user(), $request) ?? $internalCleanUrl;

        return self::buildShellViewData(
            $request,
            $outerCleanUrl,
            $internalCleanUrl,
            $embedUrl,
            $moduleKey,
            $title,
            null
        );
    }

    /**
     * Resolve the direct Infor-style Shortcuts home URL after login when both flags are active.
     */
    public static function shortcutsHomeUrl(?User $user = null, bool $absolute = false): ?string
    {
        if (! config('portal_urls.context_urls.enabled', false) || ! self::enabled()) {
            return null;
        }

        if (! $user instanceof User) {
            return null;
        }

        if ($user->isSupplier() && PortalContext::resolve($user) === null) {
            return route('supplier-context.index', absolute: $absolute);
        }

        $appUuid = strtolower((string) config('portal_urls.context_urls.app_uuid', ''));
        if ($appUuid === '' || ! RouteFacade::has('portal.page')) {
            return null;
        }

        return route('portal.page', ['pageUuid' => $appUuid], absolute: $absolute);
    }

    /**
     * Build outer workspace shell view data starting directly on the Shortcuts home panel.
     *
     * @return array<string, mixed>
     */
    public static function shellViewDataForShortcuts(Request $request): array
    {
        $user = $request->user();
        $shortcutsUrl = self::shortcutsHomeUrl($user, absolute: true) ?? $request->url();

        return self::buildShellViewData(
            $request,
            $shortcutsUrl,
            $shortcutsUrl,
            null,
            'shortcuts',
            __('navigation.workspace_shell.shortcuts'),
            null,
            'shortcuts'
        );
    }

    /**
     * Build outer workspace shell view data from a pre-authorized decoded context payload.
     *
     * @param  array<string, mixed>  $resolved
     * @return array<string, mixed>
     */
    public static function shellViewDataForResolved(Request $request, array $resolved): array
    {
        $moduleKey = self::moduleKeyForRouteName((string) $resolved['routeName'], (string) $resolved['internalPath']);
        $title = is_string($resolved['menuTitle'] ?? null) && trim($resolved['menuTitle']) !== ''
            ? $resolved['menuTitle']
            : 'ADASI Portal';

        return self::buildShellViewData(
            $request,
            (string) $resolved['canonicalContextUrl'],
            (string) $resolved['internalUrl'],
            (string) $resolved['internalEmbedUrl'],
            $moduleKey,
            $title,
            $resolved['requiredSupplierScope'] ?? null
        );
    }

    /**
     * Role- and scope-filtered context URL configuration exported to the shell JS controller (SEC-01).
     *
     * @return array{enabled: bool, linkProjection: bool, appUuid: string, basePath: string, pathPrefix: string, logicalIdPrefix: string, shortcutsUrl: null|string, sessionMap: list<array<string, mixed>>, resourceMap: list<array<string, mixed>>}
     */
    public static function contextLinksConfig(?User $user = null, ?string $activeScope = null, ?Request $request = null): array
    {
        $enabled = (bool) config('portal_urls.context_urls.enabled', false);
        $linkProjection = $enabled && (bool) config('portal_urls.link_projection.enabled', false);
        $rawPrefix = trim(PortalPath::prefix(), '/');
        $appUuid = strtolower((string) config('portal_urls.context_urls.app_uuid', '934f47ee-06a4-4f2d-a619-e7cf35e9d91b'));

        return [
            'enabled' => $enabled,
            'linkProjection' => $linkProjection,
            'appUuid' => $appUuid,
            'basePath' => PortalPath::baseUrl($request),
            'pathPrefix' => $rawPrefix !== '' ? '/'.$rawPrefix : '',
            'logicalIdPrefix' => (string) config('portal_urls.context_urls.logical_id_prefix', 'lid://adasi.portal.'),
            'shortcutsUrl' => $enabled && $appUuid !== '' && RouteFacade::has('portal.page')
                ? route('portal.page', ['pageUuid' => $appUuid], absolute: true)
                : null,
            'sessionMap' => $enabled && $user instanceof User
                ? PortalContextCodec::sessionIndex($user, $activeScope)
                : [],
            'resourceMap' => $linkProjection && $user instanceof User
                ? PortalContextCodec::resourceIndex($user, $activeScope)
                : [],
        ];
    }

    private static function projectOuterDisplayUrl(string $internalUrl, ?User $user, ?Request $request = null): ?string
    {
        if (! config('portal_urls.context_urls.enabled', false) || ! $user instanceof User) {
            return null;
        }

        return PortalContextCodec::project($internalUrl, $user, options: [
            'basePath' => PortalPath::baseUrl($request),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function buildShellViewData(
        Request $request,
        string $outerCleanUrl,
        string $internalCleanUrl,
        ?string $embedUrl,
        string $moduleKey,
        string $title,
        ?string $activeScopeOverride,
        string $initialMode = 'frame'
    ): array {
        $user = $request->user();
        $basePath = PortalPath::baseUrl($request);
        $pathPrefix = PortalPath::httpPrefix($request);
        $activeScope = $user instanceof User && $user->isSupplier()
            ? ($activeScopeOverride ?? PortalContext::current($user) ?? '__none__')
            : null;
        $maps = self::moduleLookupMaps($user, $activeScope, $request);
        $indexPaths = self::staticIndexPaths($maps['pathMap'], $request);

        $quickAccessPaths = [];
        $resolvedPortalScope = $activeScopeOverride ?? PortalContext::current($user) ?? 'import';
        $shortcutsState = [];
        if ($user instanceof User) {
            try {
                $preferenceService = app(UserPreferenceService::class);
                $preferences = $preferenceService->for($user);
                $shortcutsState = $preferenceService->workspaceShortcutsForScope($user, $preferences, $resolvedPortalScope);
                $quickAccess = app(QuickAccessService::class);
                $selected = $quickAccess->selectedFor(
                    $user,
                    $preferences['quick_access'] ?? [],
                    $activeScopeOverride ?? $quickAccess->contextFor($user),
                );
                foreach ($selected as $item) {
                    $resolvedItemUrl = ! empty($item['route']) && RouteFacade::has($item['route'])
                        ? PortalPath::routePath($item['route'], [], $request)
                        : (string) ($item['url'] ?? '');
                    $itemPath = rtrim((string) parse_url($resolvedItemUrl, PHP_URL_PATH), '/');
                    if ($itemPath !== '') {
                        $quickAccessPaths[] = $itemPath;
                    }
                }
            } catch (\Throwable) {
                $quickAccessPaths = [];
                $shortcutsState = [];
            }
        }

        $dashboardUrl = $user
            ? (app(MenuAccessService::class)->resolveLandingUrl($user, $activeScopeOverride, absolute: true) ?? route('dashboard'))
            : route('login');

        $isShortcutsInitial = $initialMode === 'shortcuts';
        $initialSession = $isShortcutsInitial ? null : [
            'key' => $moduleKey,
            'label' => $title,
            'url' => $internalCleanUrl,
            'displayUrl' => $outerCleanUrl,
            'embedUrl' => $embedUrl,
            'pinned' => false,
            'closable' => true,
        ];

        $contextLinks = self::contextLinksConfig($user, $activeScope, $request);

        return [
            'isWorkspaceShell' => true,
            'initialMode' => $initialMode,
            'initialCleanUrl' => $outerCleanUrl,
            'initialEmbedUrl' => $isShortcutsInitial ? null : $embedUrl,
            'initialModuleKey' => $moduleKey,
            'initialTitle' => $title,
            'isInitialDashboard' => ! $isShortcutsInitial && $moduleKey === 'dashboard',
            'dashboardUrl' => $dashboardUrl,
            'workspaceConfig' => [
                'enabled' => true,
                'initialMode' => $initialMode,
                'shortcutsUrl' => $contextLinks['shortcutsUrl'],
                'maxSessions' => self::maxSessions(),
                'maxTabs' => self::maxSessions(),
                'maxLiveFrames' => self::maxLiveFrames(),
                'maxPinnedSessions' => self::maxPinnedSessions(),
                'staleAfterMs' => self::staleAfterSeconds() * 1000,
                'slotTimeoutMs' => self::slotTimeoutMs(),
                'dataReadyTimeoutMs' => self::dataReadyTimeoutMs(),
                'queueWaitTimeoutMs' => self::queueWaitTimeoutMs(),
                'serverTabsTimeoutMs' => self::serverTabsTimeoutMs(),
                'slowLoaderThresholdMs' => max(0, (int) config('ui.navigation.slow_loader_threshold_ms', 2500)),
                'pageFadeMs' => max(0, (int) config('ui.navigation.page_fade_ms', 500)),
                'menuPreload' => [
                    'enabled' => (bool) config('ui.navigation.menu_preload.enabled', false),
                    'dwellMs' => max(0, (int) config('ui.navigation.menu_preload.dwell_ms', 65)),
                    'ttlMs' => max(1000, (int) config('ui.navigation.menu_preload.ttl_ms', 10000)),
                ],
                'embedParam' => self::EMBED_QUERY_PARAM,
                'basePath' => $basePath,
                'pathPrefix' => $pathPrefix,
                'userId' => $user?->getKey(),
                'portalScope' => $resolvedPortalScope,
                'shortcutsState' => $shortcutsState,
                'shortcutsSyncUrl' => $user instanceof User && RouteFacade::has('profile.workspace-shortcuts.update')
                    ? route('profile.workspace-shortcuts.update')
                    : null,
                'dashboardUrl' => $dashboardUrl,
                'uuidMap' => $maps['uuidMap'],
                'pathMap' => $maps['pathMap'],
                'menuPathTitles' => $maps['menuPathTitles'],
                'contextLinks' => $contextLinks,
                'indexPaths' => $indexPaths,
                'quickAccessPaths' => $quickAccessPaths,
                'shortcutsSession' => [
                    'key' => 'shortcuts',
                    'label' => __('navigation.workspace_shell.shortcuts'),
                    'pinned' => true,
                    'closable' => false,
                ],
                'shortcutsTab' => [
                    'key' => 'shortcuts',
                    'label' => __('navigation.workspace_shell.shortcuts'),
                    'pinned' => true,
                    'closable' => false,
                ],
                'initialSession' => $initialSession,
                'initialTab' => $initialSession,
                'i18n' => self::shellI18n(),
            ],
        ];
    }

    /**
     * Compact, locale-sensitive Workspace Shell config returned by POST /locale
     * for single-round-trip outer shell translation without executing inner page controllers.
     *
     * @return array<string, mixed>
     */
    public static function localeShellConfig(User $user, Request $request): array
    {
        $activeScope = $user->isSupplier()
            ? (PortalContext::current($user) ?? '__none__')
            : null;
        $maps = self::moduleLookupMaps($user, $activeScope, $request);
        $indexPaths = self::staticIndexPaths($maps['pathMap'], $request);

        $quickAccessPaths = [];
        try {
            $preferenceService = app(UserPreferenceService::class);
            $preferences = $preferenceService->for($user);
            $quickAccess = app(QuickAccessService::class);
            $selected = $quickAccess->selectedFor(
                $user,
                $preferences['quick_access'] ?? [],
                $quickAccess->contextFor($user),
            );
            foreach ($selected as $item) {
                $resolvedItemUrl = ! empty($item['route']) && RouteFacade::has($item['route'])
                    ? PortalPath::routePath($item['route'], [], $request)
                    : (string) ($item['url'] ?? '');
                $itemPath = rtrim((string) parse_url($resolvedItemUrl, PHP_URL_PATH), '/');
                if ($itemPath !== '') {
                    $quickAccessPaths[] = $itemPath;
                }
            }
        } catch (\Throwable) {
            $quickAccessPaths = [];
        }

        return [
            'i18n' => self::shellI18n(),
            'menuPathTitles' => $maps['menuPathTitles'],
            'contextLinks' => self::contextLinksConfig($user, $activeScope, $request),
            'quickAccessPaths' => $quickAccessPaths,
            'indexPaths' => $indexPaths,
            'shortcutsSession' => [
                'key' => 'shortcuts',
                'label' => __('navigation.workspace_shell.shortcuts'),
                'pinned' => true,
                'closable' => false,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function shellI18n(): array
    {
        return [
            'sessionsLabel' => __('navigation.workspace_shell.sessions_label'),
            'tabsLabel' => __('navigation.workspace_shell.sessions_label'),
            'shortcuts' => __('navigation.workspace_shell.shortcuts'),
            'favorites' => __('navigation.workspace_shell.favorites'),
            'bookmarks' => __('navigation.workspace_shell.bookmarks'),
            'frequentlyUsed' => __('navigation.workspace_shell.frequently_used'),
            'addFavorite' => __('navigation.workspace_shell.add_favorite'),
            'removeFavorite' => __('navigation.workspace_shell.remove_favorite'),
            'addBookmark' => __('navigation.workspace_shell.add_bookmark'),
            'removeBookmark' => __('navigation.workspace_shell.remove_bookmark'),
            'removeFrequent' => __('navigation.workspace_shell.remove_frequent'),
            'openItem' => __('navigation.workspace_shell.open_item'),
            'openItemNewWindow' => __('navigation.workspace_shell.open_item_new_window'),
            'locateInMenu' => __('navigation.workspace_shell.locate_in_menu'),
            'deleteItem' => __('navigation.workspace_shell.delete_item'),
            'deleteAllItems' => __('navigation.workspace_shell.delete_all_items'),
            'shortcutActions' => __('navigation.workspace_shell.shortcut_actions'),
            'shortcutActionsFor' => __('navigation.workspace_shell.shortcut_actions_for'),
            'deleteAllConfirmTitle' => __('navigation.workspace_shell.delete_all_confirm_title'),
            'deleteAllConfirmText' => __('navigation.workspace_shell.delete_all_confirm_text'),
            'deleteAllConfirmAction' => __('navigation.workspace_shell.delete_all_confirm_action'),
            'locatedInMenuAnnouncement' => __('navigation.workspace_shell.located_in_menu_announcement'),
            'removedFromPaneAnnouncement' => __('navigation.workspace_shell.removed_from_pane_announcement'),
            'clearedPaneAnnouncement' => __('navigation.workspace_shell.cleared_pane_announcement'),
            'addedFavoriteAnnouncement' => __('navigation.workspace_shell.added_favorite_announcement'),
            'emptyFavorites' => __('navigation.workspace_shell.empty_favorites'),
            'emptyBookmarks' => __('navigation.workspace_shell.empty_bookmarks'),
            'cancel' => __('common.actions.cancel'),
            'minimizePane' => __('navigation.workspace_shell.minimize_pane'),
            'expandPane' => __('navigation.workspace_shell.expand_pane'),
            'resizeShortcutsPanes' => __('navigation.workspace_shell.resize_shortcuts_panes'),
            'resizePanePair' => __('navigation.workspace_shell.resize_pane_pair'),
            'minimizedPanels' => __('navigation.workspace_shell.minimized_panels'),
            'allModules' => __('navigation.workspace_shell.all_modules'),
            'searchShortcuts' => __('navigation.workspace_shell.search_shortcuts'),
            'clearSearch' => __('navigation.workspace_shell.clear_search'),
            'noShortcutsMatch' => __('navigation.workspace_shell.no_shortcuts_match'),
            'openInstancesCount' => __('navigation.workspace_shell.open_instances_count'),
            'refreshSession' => __('navigation.workspace_shell.refresh_session'),
            'refreshTab' => __('navigation.workspace_shell.refresh_session'),
            'closeSession' => __('navigation.workspace_shell.close_session'),
            'closeTab' => __('navigation.workspace_shell.close_session'),
            'duplicateSession' => __('navigation.workspace_shell.duplicate_session'),
            'duplicateTab' => __('navigation.workspace_shell.duplicate_session'),
            'closeOthers' => __('navigation.workspace_shell.close_others'),
            'closeRight' => __('navigation.workspace_shell.close_right'),
            'closeAll' => __('navigation.workspace_shell.close_all'),
            'closeGroup' => __('navigation.workspace_shell.close_group'),
            'sessionActions' => __('navigation.workspace_shell.session_actions'),
            'tabActions' => __('navigation.workspace_shell.session_actions'),
            'stackedPagesCount' => __('navigation.workspace_shell.stacked_pages_count'),
            'hibernatedBadge' => __('navigation.workspace_shell.hibernated_badge'),
            'confirmCloseDirtyBulk' => __('navigation.workspace_shell.confirm_close_dirty_bulk'),
            'staleBadge' => __('navigation.workspace_shell.stale_badge'),
            'staleHint' => __('navigation.workspace_shell.stale_hint'),
            'unsavedBadge' => __('navigation.workspace_shell.unsaved_badge'),
            'closeDirtyConfirm' => __('navigation.workspace_shell.close_dirty_confirm'),
            'evictionBlocked' => __('navigation.workspace_shell.eviction_blocked'),
            'loadingModule' => __('navigation.workspace_shell.loading_module'),
            'loadingModuleError' => __('navigation.workspace_shell.loading_module_error'),
            'loadingTimeoutError' => __('navigation.workspace_shell.loading_timeout_error'),
            'loadingNetworkError' => __('navigation.workspace_shell.loading_network_error'),
            'retryLoad' => __('navigation.workspace_shell.retry_load'),
            'scrollSessionsLeft' => __('navigation.workspace_shell.scroll_sessions_left'),
            'scrollTabsLeft' => __('navigation.workspace_shell.scroll_sessions_left'),
            'scrollSessionsRight' => __('navigation.workspace_shell.scroll_sessions_right'),
            'scrollTabsRight' => __('navigation.workspace_shell.scroll_sessions_right'),
            'openSessions' => __('navigation.workspace_shell.open_workspaces'),
            'openWorkspaces' => __('navigation.workspace_shell.open_workspaces'),
            'statusActive' => __('navigation.workspace_shell.status_active'),
            'statusUnsaved' => __('navigation.workspace_shell.status_unsaved'),
            'statusStale' => __('navigation.workspace_shell.status_stale'),
            'statusHibernated' => __('navigation.workspace_shell.status_hibernated'),
            'statusQueued' => __('navigation.workspace_shell.status_queued'),
            'queuedAnnouncement' => __('navigation.workspace_shell.queued_announcement'),
            'readyAnnouncement' => __('navigation.workspace_shell.ready_announcement'),
            'pinSession' => __('navigation.workspace_shell.pin_session'),
            'unpinSession' => __('navigation.workspace_shell.unpin_session'),
            'pinnedBadge' => __('navigation.workspace_shell.pinned_badge'),
            'maxPinnedReached' => __('navigation.workspace_shell.max_pinned_reached'),
            'pinnedCloseProtected' => __('navigation.workspace_shell.pinned_close_protected'),
            'moveSessionLeft' => __('navigation.workspace_shell.move_session_left'),
            'moveSessionRight' => __('navigation.workspace_shell.move_session_right'),
            'movedAnnouncement' => __('navigation.workspace_shell.moved_announcement'),
            'pinnedAnnouncement' => __('navigation.workspace_shell.pinned_announcement'),
            'unpinnedAnnouncement' => __('navigation.workspace_shell.unpinned_announcement'),
            'reopenClosedSession' => __('navigation.workspace_shell.reopen_closed_session'),
            'recentlyClosed' => __('navigation.workspace_shell.recently_closed'),
            'clearRecentlyClosed' => __('navigation.workspace_shell.clear_recently_closed'),
            'reopenedAnnouncement' => __('navigation.workspace_shell.reopened_announcement'),
            'closedAnnouncement' => __('navigation.workspace_shell.closed_announcement'),
            'leaveDirtyTitle' => __('navigation.workspace_shell.leave_dirty_title'),
            'leaveDirtyConfirm' => __('navigation.workspace_shell.leave_dirty_confirm'),
            'leaveDirtyAction' => __('navigation.workspace_shell.leave_dirty_action'),
            'logoutDirtyConfirm' => __('navigation.workspace_shell.logout_dirty_confirm'),
            'logoutDirtyAction' => __('navigation.workspace_shell.logout_dirty_action'),
        ];
    }

    /**
     * @param  list<string>  $patterns
     */
    private static function matchesAnyPattern(string $value, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($value !== '' && Str::is($pattern, $value)) {
                return true;
            }
        }

        return false;
    }
}
