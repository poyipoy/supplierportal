<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

class PurchasingNavigation
{
    public const RETURN_URL_KEY = 'return_url';

    private const MAX_RECORD_WINDOW = 100;

    /** Keeps the session small: only the most recently viewed lists keep a record window. */
    private const MAX_RECORD_WINDOW_LISTS = 8;

    public const LIST_ROUTES = [
        'purchasing.dashboard',
        'purchasing.outstanding-materials.index',
        'purchasing.periods.index',
        'purchasing.requisitions.index',
        'purchasing.quotations.index',
        'purchasing.comparison.inter-supplier',
        'purchasing.comparison.historical',
        'purchasing.comparison.vs-best',
        'purchasing.purchase-orders.index',
        'purchasing.shipments.index',
        'purchasing.arrival-schedule.index',
        'purchasing.import-suppliers.index',
        'purchasing.local-vendors.index',
        'purchasing.supplier-audits.index',
        'purchasing.local-procurement.index',
        'purchasing.drp.supplier',
        'purchasing.drp.ga',
        'purchasing.drp.paid.index',
        'purchasing.payment-vouchers.index',
        'purchasing.conversations.index',
        'purchasing.claims.index',
        'purchasing.reports.index',
    ];

    public static function isListRoute(?string $routeName): bool
    {
        return $routeName !== null && in_array($routeName, self::LIST_ROUTES, true);
    }

    public static function rememberListUrl(string $routeName, string $url): void
    {
        session()->put("purchasing.index_urls.{$routeName}", $url);
        session()->put('purchasing.last_list_url', $url);
    }

    public static function listUrl(string $routeName, array $parameters = []): string
    {
        $storedUrl = session("purchasing.index_urls.{$routeName}");

        if (self::isSafeUrl($storedUrl)) {
            return $storedUrl;
        }

        return Route::has($routeName)
            ? route($routeName, $parameters)
            : route('purchasing.dashboard');
    }

    public const COMPARISON_ROUTES = [
        'purchasing.comparison.inter-supplier',
        'purchasing.comparison.historical',
        'purchasing.comparison.vs-best',
    ];

    /** Shared Price Comparison context: present sets, absent removes (PUR-05). */
    private const COMPARISON_SHARED_KEYS = ['material_name', 'shape', 'currency'];

    /** Historical-local focus that never travels to another tab (Gate 1 C6.1). */
    private const COMPARISON_LOCAL_KEYS = ['pr_item', 'chart'];

    /** Removed by Clear PR from remembered comparison URLs (Gate 1 C6). */
    private const COMPARISON_PR_KEYS = ['pr_id', 'pr_item', 'chart', 'material_name', 'shape', 'history_page', 'clear_pr'];

    /**
     * Price Comparison tab link (Gate 1 C6.2): the remembered list URL with the current
     * request's context applied. The active PR is whatever the current URL says, so a
     * remembered pr_id never re-activates a PR on Historical or Vs Best; Inter-Supplier keeps
     * its own remembered PR when the current page has none (existing behavior).
     *
     * @param  array<string, mixed>  $current  current request query
     */
    public static function comparisonTabUrl(string $routeName, array $current): string
    {
        [$base, $query] = self::splitUrl(self::listUrl($routeName));

        foreach (self::COMPARISON_SHARED_KEYS as $key) {
            if (is_scalar($current[$key] ?? null) && (string) $current[$key] !== '') {
                $query[$key] = (string) $current[$key];
            } else {
                unset($query[$key]);
            }
        }
        foreach (self::COMPARISON_LOCAL_KEYS as $key) {
            unset($query[$key]);
        }

        if (is_scalar($current['pr_id'] ?? null) && (string) $current['pr_id'] !== '') {
            $query['pr_id'] = (string) $current['pr_id'];
        } elseif ($routeName !== 'purchasing.comparison.inter-supplier') {
            unset($query['pr_id']);
        }

        return $query === [] ? $base : $base.'?'.http_build_query($query);
    }

    /**
     * Clear PR (Gate 1 C6): strip the PR context from the remembered comparison URLs only;
     * every other remembered Purchasing list URL and the currency stay untouched.
     */
    public static function forgetComparisonPrContext(): void
    {
        foreach (self::COMPARISON_ROUTES as $routeName) {
            $stored = session("purchasing.index_urls.{$routeName}");
            if (is_string($stored) && $stored !== '') {
                session()->put("purchasing.index_urls.{$routeName}", self::withoutQueryKeys($stored, self::COMPARISON_PR_KEYS));
            }
        }

        $last = session('purchasing.last_list_url');
        if (is_string($last) && str_contains((string) parse_url($last, PHP_URL_PATH), '/comparison/')) {
            session()->put('purchasing.last_list_url', self::withoutQueryKeys($last, self::COMPARISON_PR_KEYS));
        }
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function splitUrl(string $url): array
    {
        $position = strpos($url, '?');
        if ($position === false) {
            return [$url, []];
        }
        parse_str(substr($url, $position + 1), $query);

        return [substr($url, 0, $position), $query];
    }

    /**
     * @param  list<string>  $keys
     */
    private static function withoutQueryKeys(string $url, array $keys): string
    {
        [$base, $query] = self::splitUrl($url);
        foreach ($keys as $key) {
            unset($query[$key]);
        }

        return $query === [] ? $base : $base.'?'.http_build_query($query);
    }

    public static function backUrl(?string $fallbackRouteName = null, array $parameters = []): string
    {
        $returnUrl = request()->query(self::RETURN_URL_KEY)
            ?? request()->input(self::RETURN_URL_KEY);

        if (self::isSafeUrl($returnUrl)) {
            return $returnUrl;
        }

        $listRoute = $fallbackRouteName ?: self::fallbackListRoute(request()->route()?->getName());

        if ($listRoute) {
            return self::listUrl($listRoute, $parameters);
        }

        $lastListUrl = session('purchasing.last_list_url');

        if (self::isSafeUrl($lastListUrl)) {
            return $lastListUrl;
        }

        return route('purchasing.dashboard');
    }

    public static function toRoute(string $routeName, mixed $parameters = [], bool $absolute = true): string
    {
        return route($routeName, self::withReturnUrl($parameters), $absolute);
    }

    public static function withReturnUrl(mixed $parameters = []): array
    {
        $returnUrl = self::currentUrlForReturn();

        if (is_array($parameters)) {
            return array_merge($parameters, [self::RETURN_URL_KEY => $returnUrl]);
        }

        if ($parameters === null || $parameters === '') {
            return [self::RETURN_URL_KEY => $returnUrl];
        }

        return [$parameters, self::RETURN_URL_KEY => $returnUrl];
    }

    public static function currentUrlForReturn(): string
    {
        if (request()->ajax() || request()->expectsJson() || self::isDataEndpointUrl(request()->url())) {
            $lastListUrl = session('purchasing.last_list_url');
            if (self::isSafeUrl($lastListUrl)) {
                return $lastListUrl;
            }

            $currentRoute = request()->route()?->getName();
            $fallback = self::fallbackListRoute($currentRoute);
            if ($fallback) {
                return self::listUrl($fallback);
            }

            return route('purchasing.dashboard');
        }

        return request()->fullUrlWithoutQuery([self::RETURN_URL_KEY, WorkspaceShell::EMBED_QUERY_PARAM]);
    }

    public static function isSafeUrl(mixed $url): bool
    {
        if (! is_string($url) || trim($url) === '') {
            return false;
        }

        $decoded = rawurldecode($url);

        if (str_contains($decoded, '\\') || preg_match('/[\x00-\x1f\x7f]/', $decoded)) {
            return false;
        }

        if (Str::startsWith(strtolower($decoded), ['//', 'javascript:', 'data:'])) {
            return false;
        }

        if (self::isDataEndpointUrl($decoded)) {
            return false;
        }

        if (Str::startsWith($decoded, '/')) {
            $parts = parse_url($decoded);

            return is_array($parts)
                && ! isset($parts['scheme']) && ! isset($parts['host'])
                && ! isset($parts['user']) && ! isset($parts['pass'])
                && ! self::containsLegacyNumericIdentifier($decoded);
        }

        $parsed = parse_url($decoded);

        if (! is_array($parsed) || empty($parsed['host'])) {
            return false;
        }

        return ($parsed['host'] ?? null) === request()->getHost()
            && in_array($parsed['scheme'] ?? request()->getScheme(), ['http', 'https'], true)
            && ! isset($parsed['user']) && ! isset($parsed['pass'])
            && ($parsed['port'] ?? request()->getPort()) === request()->getPort()
            && ! self::containsLegacyNumericIdentifier($decoded);
    }

    public static function isDataEndpointUrl(?string $url): bool
    {
        if (! is_string($url) || trim($url) === '') {
            return false;
        }

        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '');

        return (bool) preg_match(
            '~/(?:grid-data|items-preview|ajax|json|search|import-preview|preview)(?:/|$)~i',
            $path
        );
    }

    public static function listRoutePaths(): array
    {
        return collect(self::LIST_ROUTES)
            ->filter(fn (string $routeName) => Route::has($routeName))
            ->map(fn (string $routeName) => parse_url(route($routeName), PHP_URL_PATH))
            ->filter()
            ->values()
            ->all();
    }

    private static function fallbackListRoute(?string $routeName): ?string
    {
        if (! $routeName || ! Str::startsWith($routeName, 'purchasing.')) {
            return null;
        }

        $segments = explode('.', $routeName);

        if (count($segments) >= 3) {
            $listCandidate = $segments[0].'.'.$segments[1].'.index';
            if (self::isListRoute($listCandidate)) {
                return $listCandidate;
            }
        }

        return self::isListRoute($routeName) ? $routeName : null;
    }

    private static function containsLegacyNumericIdentifier(string $url): bool
    {
        $path = PortalPath::strip((string) (parse_url($url, PHP_URL_PATH) ?: ''));

        if (preg_match(
            '~^/purchasing/(?:requisitions|quotations|purchase-orders|claims|conversations|comparison)(?:/[^/?#]*)*/\d+(?:/|$)~',
            $path
        )) {
            return true;
        }

        if (preg_match(
            '~^/(?:purchasing/export/(?:requisitions|quotations|purchase-orders)|shared/pdf/(?:purchase-order|qc-inspection))/\d+(?:/|$)~',
            $path
        )) {
            return true;
        }

        parse_str((string) (parse_url($url, PHP_URL_QUERY) ?: ''), $query);

        foreach (['pr_id', 'supplier_id', 'supplier', 'user_id'] as $key) {
            $value = $query[$key] ?? null;

            if (is_scalar($value) && ctype_digit((string) $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remember an ordered window of non-numeric record hashids for a list route (max 100 entries).
     *
     * @param  array<int, mixed>  $hashids
     */
    public static function rememberRecordWindow(string $listRouteName, array $hashids): void
    {
        if (trim($listRouteName) === '') {
            return;
        }

        if (! app()->runningUnitTests() || request()->headers->has('X-Adasi-Prefetch') || request()->headers->has('Sec-Purpose')) {
            if (self::isPrefetchRequest(request())) {
                return;
            }
        }

        $sanitized = collect($hashids)
            ->filter(static fn (mixed $value): bool => self::isValidRecordHashid($value))
            ->map(static fn (string $value): string => trim($value))
            ->unique()
            ->take(self::MAX_RECORD_WINDOW)
            ->values()
            ->all();

        session()->put("purchasing.record_windows.{$listRouteName}", $sanitized);

        $recent = array_values(array_unique([$listRouteName, ...(array) session('purchasing.record_window_recent', [])]));
        foreach (array_slice($recent, self::MAX_RECORD_WINDOW_LISTS) as $evicted) {
            session()->forget("purchasing.record_windows.{$evicted}");
        }
        session()->put('purchasing.record_window_recent', array_slice($recent, 0, self::MAX_RECORD_WINDOW_LISTS));
    }

    /**
     * Remember the rows of a grid page (built by GridResponse::row()) as a list's record window.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public static function rememberRowWindow(string $listRouteName, array $rows): void
    {
        self::rememberRecordWindow($listRouteName, array_column($rows, 'id'));
    }

    /**
     * Resolve First / Prev / Next / Last URLs plus 1-based position and total count within the
     * remembered window. When a detail page can be reached from several lists, pass them all:
     * the most recently viewed list that holds the record wins. A "#variant" suffix separates two
     * windows of the same list route (two tabs with different record types).
     *
     * @param  string|list<string>  $listRouteName
     * @return array{first: ?string, prev: ?string, next: ?string, last: ?string, position: ?int, total: int}
     */
    public static function recordWindowNavigation(string|array $listRouteName, string $showRouteName, string $currentHashid): array
    {
        $empty = ['first' => null, 'prev' => null, 'next' => null, 'last' => null, 'position' => null, 'total' => 0];

        if (! self::isValidRecordHashid($currentHashid)) {
            return $empty;
        }

        if (is_array($listRouteName)) {
            $listRouteName = self::pickRecordWindow($listRouteName, trim($currentHashid));
        }

        $window = session("purchasing.record_windows.{$listRouteName}", []);
        if (! is_array($window) || $window === []) {
            return $empty;
        }

        $sanitizedWindow = array_values(array_filter(
            $window,
            static fn (mixed $value): bool => self::isValidRecordHashid($value)
        ));
        $index = array_search(trim($currentHashid), $sanitizedWindow, true);
        $urls = self::adjacentRecordUrls($listRouteName, $showRouteName, $currentHashid);
        $first = null;
        $last = null;

        if ($index !== false && Route::has($showRouteName)) {
            $returnUrl = self::windowReturnUrl($listRouteName);
            $lastIndex = count($sanitizedWindow) - 1;
            $first = $index > 0 ? route($showRouteName, [$sanitizedWindow[0], self::RETURN_URL_KEY => $returnUrl]) : null;
            $last = $index < $lastIndex ? route($showRouteName, [$sanitizedWindow[$lastIndex], self::RETURN_URL_KEY => $returnUrl]) : null;
        }

        return [
            'first' => $first,
            'prev' => $urls['prev'],
            'next' => $urls['next'],
            'last' => $last,
            'position' => $index !== false ? $index + 1 : null,
            'total' => count($sanitizedWindow),
        ];
    }

    /**
     * Stateless sibling First / Prev / Next / Last navigation for child line detail pages
     * (orderedKeys can be integer IDs or hashids within the parent record).
     *
     * @param  array<int, string|int>  $orderedKeys
     * @param  callable(string|int): string  $urlFor
     * @return array{first: ?string, prev: ?string, next: ?string, last: ?string, position: ?int, total: int}
     */
    public static function siblingLineNavigation(array $orderedKeys, string|int $currentKey, callable $urlFor): array
    {
        $normalized = array_values(array_map(static fn (string|int $k): string => (string) $k, $orderedKeys));
        $total = count($normalized);
        $index = array_search((string) $currentKey, $normalized, true);

        if ($total === 0 || $index === false) {
            return ['first' => null, 'prev' => null, 'next' => null, 'last' => null, 'position' => null, 'total' => $total];
        }

        $lastIndex = $total - 1;

        return [
            'first' => $index > 0 ? $urlFor($orderedKeys[0]) : null,
            'prev' => $index > 0 ? $urlFor($orderedKeys[$index - 1]) : null,
            'next' => $index < $lastIndex ? $urlFor($orderedKeys[$index + 1]) : null,
            'last' => $index < $lastIndex ? $urlFor($orderedKeys[$lastIndex]) : null,
            'position' => $index + 1,
            'total' => $total,
        ];
    }

    /** @param  list<string>  $candidates */
    private static function pickRecordWindow(array $candidates, string $currentHashid): string
    {
        $recent = array_intersect((array) session('purchasing.record_window_recent', []), $candidates);

        foreach (array_unique([...array_values($recent), ...$candidates]) as $candidate) {
            if (in_array($currentHashid, (array) session("purchasing.record_windows.{$candidate}", []), true)) {
                return $candidate;
            }
        }

        return $candidates[0] ?? '';
    }

    private static function windowReturnUrl(string $listRouteName): string
    {
        $listRoute = Str::before($listRouteName, '#');

        return Route::has($listRoute) ? self::backUrl($listRoute) : self::backUrl();
    }

    private static function isPrefetchRequest(?Request $request): bool
    {
        if (! $request instanceof Request) {
            return false;
        }

        return $request->header('X-Adasi-Prefetch') === '1'
            || str_contains(strtolower((string) $request->header('Sec-Purpose')), 'prefetch');
    }

    /**
     * Resolve previous and next record show URLs from the remembered window while preserving return_url.
     *
     * @return array{prev: ?string, next: ?string}
     */
    public static function adjacentRecordUrls(string $listRouteName, string $showRouteName, string $currentHashid): array
    {
        if (! self::isValidRecordHashid($currentHashid) || ! Route::has($showRouteName)) {
            return ['prev' => null, 'next' => null];
        }

        $normalizedCurrent = trim($currentHashid);
        $window = session("purchasing.record_windows.{$listRouteName}", []);
        if (! is_array($window) || $window === []) {
            return ['prev' => null, 'next' => null];
        }

        $sanitizedWindow = array_values(array_filter(
            $window,
            static fn (mixed $value): bool => self::isValidRecordHashid($value)
        ));

        $index = array_search($normalizedCurrent, $sanitizedWindow, true);
        if ($index === false) {
            return ['prev' => null, 'next' => null];
        }

        $returnUrl = self::windowReturnUrl($listRouteName);
        $prevHash = $index > 0 ? $sanitizedWindow[$index - 1] : null;
        $nextHash = $index < (count($sanitizedWindow) - 1) ? $sanitizedWindow[$index + 1] : null;

        return [
            'prev' => $prevHash !== null ? route($showRouteName, [$prevHash, self::RETURN_URL_KEY => $returnUrl]) : null,
            'next' => $nextHash !== null ? route($showRouteName, [$nextHash, self::RETURN_URL_KEY => $returnUrl]) : null,
        ];
    }

    private static function isValidRecordHashid(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $trimmed = trim($value);

        return $trimmed !== ''
            && preg_match('/^[+-]?\d+$/', $trimmed) !== 1
            && preg_match('/^[A-Za-z0-9_-]+$/', $trimmed) === 1;
    }
}
