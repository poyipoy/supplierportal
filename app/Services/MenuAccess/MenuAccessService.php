<?php

namespace App\Services\MenuAccess;

use App\Exceptions\MenuAccessException;
use App\Models\Menu;
use App\Models\MenuAccessAuditLog;
use App\Models\PaymentBatch;
use App\Models\RoleMenuPermission;
use App\Models\SupplierScope;
use App\Models\User;
use App\Models\UserMenuOverride;
use App\Services\Ga\GaApprovalService;
use App\Services\SupplierAudit\SupplierAuditInvoiceGate;
use App\Support\BusinessTime;
use App\Support\PortalContext;
use App\Support\WorkspaceShell;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class MenuAccessService
{
    private const GLOBAL_VERSION_KEY = 'menu_access:v:global';

    private const ROLE_VERSION_PREFIX = 'menu_access:v:role:';

    private const USER_VERSION_PREFIX = 'menu_access:v:user:';

    private const EFFECTIVE_CACHE_PREFIX = 'menu_access:eff:';

    private const STORAGE_READY_CACHE_PREFIX = 'menu_access:storage_ready:v1:';

    /** @var array<string, array{allowed_slugs: array<string, true>, route_rules: list<array{slug: string, allowed: bool, patterns: list<string>, exclude_patterns: list<string>}>, tree: list<array<string, mixed>>}> */
    private array $resolvedCache = [];

    /** @var array<string, MenuRouteAccessIndex> */
    private array $routeAccessIndexes = [];

    private ?MenuRouteAccessIndex $alwaysAllowedIndex = null;

    private array $alwaysAllowedPatterns = [];

    private ?bool $storageReadyMemo = null;

    /** @var array<string, int> Version numbers already read in this request; dropped with the other memos on every bump. */
    private array $versionMemo = [];

    public static function globalCacheVersion(): int
    {
        return (int) Cache::get(self::GLOBAL_VERSION_KEY, 1);
    }

    public static function roleCacheVersion(string $profileKey): int
    {
        return (int) Cache::get(self::ROLE_VERSION_PREFIX.$profileKey, 1);
    }

    public static function userCacheVersion(int $userId): int
    {
        return (int) Cache::get(self::USER_VERSION_PREFIX.$userId, 1);
    }

    public static function bumpGlobalCacheVersion(): void
    {
        Cache::add(self::GLOBAL_VERSION_KEY, 1);
        Cache::increment(self::GLOBAL_VERSION_KEY);
        self::resetRuntimeMemos();
    }

    public static function bumpRoleCacheVersion(string $profileKey): void
    {
        $key = self::ROLE_VERSION_PREFIX.$profileKey;
        Cache::add($key, 1);
        Cache::increment($key);
        self::resetRuntimeMemos();
    }

    public static function bumpUserCacheVersion(int $userId): void
    {
        $key = self::USER_VERSION_PREFIX.$userId;
        Cache::add($key, 1);
        Cache::increment($key);
        self::resetRuntimeMemos();
    }

    public static function roleStateVersion(string $profileKey): int
    {
        return (int) (MenuAccessAuditLog::query()
            ->where('target_type', MenuAccessAuditLog::TARGET_ROLE)
            ->where('target_profile_key', $profileKey)
            ->max('id') ?? 0);
    }

    public static function userStateVersion(int $userId): int
    {
        return (int) (MenuAccessAuditLog::query()
            ->where('target_type', MenuAccessAuditLog::TARGET_USER)
            ->where('target_user_id', $userId)
            ->max('id') ?? 0);
    }

    public static function resetRuntimeMemos(): void
    {
        if (app()->resolved(self::class)) {
            app(self::class)->clearMemo();
        }
        WorkspaceShell::resetCaches();
    }

    public function clearMemo(): void
    {
        $this->resolvedCache = [];
        $this->routeAccessIndexes = [];
        $this->alwaysAllowedIndex = null;
        $this->alwaysAllowedPatterns = [];
        $this->storageReadyMemo = null;
        $this->versionMemo = [];
    }

    public function isEnforcementEnabled(): bool
    {
        return (bool) config('menu_access.enforcement_enabled', true);
    }

    public function isStorageReady(): bool
    {
        if ($this->storageReadyMemo !== null) {
            return $this->storageReadyMemo;
        }

        $cacheKey = null;
        try {
            $cacheKey = $this->storageReadyCacheKey();
            if (Cache::get($cacheKey) === true) {
                return $this->storageReadyMemo = true;
            }
        } catch (\Throwable) {
            $cacheKey = null;
        }

        try {
            $ready = Schema::hasTable('menus')
                && Schema::hasTable('role_menu_permissions')
                && Schema::hasTable('user_menu_overrides');

            if ($ready && $cacheKey !== null) {
                try {
                    Cache::put($cacheKey, true, now()->addMinutes(10));
                } catch (\Throwable) {
                    // Cache write failures must never break menu access checks.
                }
            }

            return $this->storageReadyMemo = $ready;
        } catch (\Throwable) {
            return $this->storageReadyMemo = false;
        }
    }

    private function storageReadyCacheKey(): string
    {
        $connectionName = DB::getDefaultConnection();
        $databaseName = (string) DB::connection($connectionName)->getDatabaseName();

        return self::STORAGE_READY_CACHE_PREFIX.sha1($connectionName.'|'.$databaseName);
    }

    /**
     * @return list<string>
     */
    public function validProfileKeys(): array
    {
        return array_keys(config('menu_access.profiles', []));
    }

    public function isValidProfileKey(string $profileKey): bool
    {
        return in_array($profileKey, $this->validProfileKeys(), true);
    }

    /**
     * Return all operational profile keys owned by a user (2 for dual-scope suppliers).
     *
     * @return list<string>
     */
    public function profileKeysForUser(User $user): array
    {
        if ($user->isSupplier()) {
            $profiles = [];
            foreach ([PortalContext::SCOPE_IMPORT, PortalContext::SCOPE_LOCAL] as $scope) {
                if ($user->hasSupplierScope($scope)) {
                    $profiles[] = 'supplier:'.$scope;
                }
            }

            return $profiles;
        }

        $mapped = $user->role === 'accounting' ? 'finance' : (string) $user->role;

        return $this->isValidProfileKey($mapped) ? [$mapped] : [];
    }

    /**
     * Resolve the single operational profile key governing a user's current request or scope.
     */
    public function resolveProfileForUser(User $user, ?string $scope = null, ?string $routeName = null): ?string
    {
        if (! $user->isSupplier()) {
            $mapped = $user->role === 'accounting' ? 'finance' : (string) $user->role;

            return $this->isValidProfileKey($mapped) ? $mapped : null;
        }

        // Route namespace takes precedence for dual-scope suppliers visiting a scoped URL
        // or Import-only shared endpoints (exports.*, conversations.*) directly.
        if ($routeName !== null && $routeName !== '') {
            if (Str::is('local-supplier.*', $routeName)) {
                return $user->hasSupplierScope(PortalContext::SCOPE_LOCAL) ? 'supplier:local' : null;
            }
            if (Str::is(['supplier.*', 'exports.*', 'conversations.*'], $routeName)) {
                return $user->hasSupplierScope(PortalContext::SCOPE_IMPORT) ? 'supplier:import' : null;
            }
        }

        $resolvedScope = in_array($scope, [PortalContext::SCOPE_IMPORT, PortalContext::SCOPE_LOCAL], true)
            ? $scope
            : PortalContext::current($user);

        if ($resolvedScope === null || ! $user->hasSupplierScope($resolvedScope)) {
            return null;
        }

        return 'supplier:'.$resolvedScope;
    }

    public function versionTokenFor(User $user, ?string $scope = null): string
    {
        $profileKey = $this->resolveProfileForUser($user, $scope) ?? 'none';

        return sprintf(
            'g%d:r%d:u%d:%s',
            $this->memoVersion('global', static fn (): int => self::globalCacheVersion()),
            $profileKey !== 'none' ? $this->memoVersion('role:'.$profileKey, static fn (): int => self::roleCacheVersion($profileKey)) : 0,
            $this->memoVersion('user:'.$user->getKey(), static fn (): int => self::userCacheVersion((int) $user->getKey())),
            $profileKey,
        );
    }

    /**
     * Every permission check and every projected link needs these numbers, so one page used to
     * read the same three cache keys hundreds of times.
     *
     * @param  \Closure(): int  $read
     */
    private function memoVersion(string $key, \Closure $read): int
    {
        return $this->versionMemo[$key] ??= $read();
    }

    public function isAlwaysAllowedRoute(string $routeName): bool
    {
        if ($routeName === '') {
            return true;
        }

        $patterns = config('menu_access.always_allowed_routes', []);

        if (! is_array($patterns)) {
            return false;
        }

        if ($this->alwaysAllowedIndex === null || $this->alwaysAllowedPatterns !== $patterns) {
            $this->alwaysAllowedPatterns = $patterns;
            $this->alwaysAllowedIndex = new MenuRouteAccessIndex([[
                'allowed' => true,
                'patterns' => array_values(array_map(static fn ($pattern): string => (string) $pattern, $patterns)),
                'exclude_patterns' => [],
            ]], defaultAllowed: false);
        }

        return $this->alwaysAllowedIndex->allows($routeName);
    }

    /**
     * Check whether a user may access a specific named route under Menu Access rules.
     */
    public function canAccessRoute(User $user, string $routeName, ?string $scope = null): bool
    {
        if (! $this->isEnforcementEnabled() || $this->isAlwaysAllowedRoute($routeName) || ! $this->isStorageReady()) {
            return true;
        }

        $profileKey = $this->resolveProfileForUser($user, $scope, $routeName);
        if ($profileKey === null) {
            return true;
        }

        $indexKey = $user->getKey().':'.$profileKey;
        $index = $this->routeAccessIndexes[$indexKey] ??= new MenuRouteAccessIndex(
            $this->resolveEffectiveState($user, $profileKey)['route_rules'],
        );

        // Unmatched routes retain their existing Role/Scope/Policy rules.
        return $index->allows($routeName);
    }

    /**
     * Check whether a specific menu slug is effectively accessible for the user.
     */
    public function canAccessSlug(User $user, string $slug, ?string $scope = null): bool
    {
        if (! $this->isEnforcementEnabled() || ! $this->isStorageReady()) {
            return true;
        }

        $profileKey = $this->resolveProfileForUser($user, $scope);
        if ($profileKey === null) {
            return false;
        }

        $state = $this->resolveEffectiveState($user, $profileKey);

        return isset($state['allowed_slugs'][$slug]);
    }

    /**
     * Check whether at least one of the given menu slugs is effectively accessible.
     *
     * @param  list<string>  $slugs
     */
    public function canAccessAnySlug(User $user, array $slugs, ?string $scope = null): bool
    {
        if ($slugs === []) {
            return false;
        }

        if (! $this->isEnforcementEnabled() || ! $this->isStorageReady()) {
            return true;
        }

        $profileKey = $this->resolveProfileForUser($user, $scope);
        if ($profileKey === null) {
            return false;
        }

        $state = $this->resolveEffectiveState($user, $profileKey);

        foreach ($slugs as $slug) {
            if (isset($state['allowed_slugs'][$slug])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Enforce sibling DRP category separation (`drp-supplier` vs `drp-ga` vs `drp-paid`)
     * on shared batch/group/item/voucher routes.
     */
    public function canAccessPaymentBatch(
        User $user,
        PaymentBatch $batch,
        string $area = 'finance',
        bool $allowPaidView = false,
    ): bool {
        if (! $this->isEnforcementEnabled() || ! $this->isStorageReady()) {
            return true;
        }

        if ($user->isAdmin()) {
            return true;
        }

        $primarySlug = $batch->batch_type === PaymentBatch::TYPE_GA
            ? $area.'.drp-ga'
            : $area.'.drp-supplier';

        $slugs = [$primarySlug];

        if ($allowPaidView && in_array($batch->status, [
            PaymentBatch::STATUS_FINALIZED,
            PaymentBatch::STATUS_PARTIALLY_PAID,
            PaymentBatch::STATUS_PAID,
        ], true)) {
            $slugs[] = $area.'.drp-paid';
        }

        return $this->canAccessAnySlug($user, $slugs);
    }

    /**
     * Return the user's effective hierarchical sidebar tree with empty groups pruned
     * and live dynamic gates (Dept Head / GA Approver) evaluated per request.
     *
     * @return list<array<string, mixed>>
     */
    public function sidebarTreeFor(User $user, ?string $scope = null): array
    {
        if (! $this->isStorageReady()) {
            return [];
        }

        $profileKey = $this->resolveProfileForUser($user, $scope);
        if ($profileKey === null) {
            return [];
        }

        $state = $this->resolveEffectiveState($user, $profileKey);

        return $this->filterDynamicGates($state['tree'], $user);
    }

    /**
     * Return sidebar nodes ready for `partials.sidebar`, transparently supporting
     * legacy `accounting` users with `accounting.*` compatibility links governed by
     * their unified `finance` permissions & overrides.
     *
     * @return list<array<string, mixed>>
     */
    public function sidebarNodesFor(User $user, ?string $scope = null): array
    {
        if ($user->role === 'accounting') {
            return $this->buildLegacyAccountingSidebarNodes($user);
        }

        return $this->sidebarTreeFor($user, $scope);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildLegacyAccountingSidebarNodes(User $user): array
    {
        $nodes = [];

        if ($this->canAccessSlug($user, 'finance.dashboard')) {
            $nodes[] = [
                'slug' => 'accounting.dashboard',
                'type' => Menu::TYPE_ITEM,
                'label_key' => 'navigation.dashboard',
                'short_label_key' => null,
                'icon' => 'gauge',
                'route_name' => 'accounting.dashboard',
                'active_patterns' => ['accounting.dashboard'],
                'meta' => [],
            ];
        }

        if ($user->canAccessDeptHeadApprovals() && $this->canAccessSlug($user, 'finance.dept-head-approvals')) {
            $nodes[] = [
                'slug' => 'accounting.dept-head-approvals',
                'type' => Menu::TYPE_ITEM,
                'label_key' => 'navigation.dept_head_approvals',
                'short_label_key' => null,
                'icon' => 'user-check',
                'route_name' => 'dept-head.approvals.index',
                'active_patterns' => ['dept-head.approvals.*'],
                'meta' => [
                    'badge_key' => 'dept_head_pending',
                    'approval_attr' => 'dept-head',
                ],
            ];
        }

        $invoiceChildren = [];
        if ($this->canAccessSlug($user, 'finance.invoices')) {
            $invoiceChildren[] = [
                'slug' => 'accounting.invoices',
                'type' => Menu::TYPE_ITEM,
                'label_key' => 'navigation.invoice_register',
                'short_label_key' => null,
                'icon' => 'receipt',
                'route_name' => 'accounting.invoices.index',
                'active_patterns' => ['accounting.invoices.*'],
                'meta' => [],
            ];
            $invoiceChildren[] = [
                'slug' => 'accounting.physical-verification',
                'type' => Menu::TYPE_ITEM,
                'label_key' => 'navigation.physical_verification',
                'short_label_key' => null,
                'icon' => 'clipboard-check',
                'route_name' => 'accounting.physical-verification',
                'active_patterns' => ['accounting.physical-verification'],
                'meta' => [],
            ];
            $invoiceChildren[] = [
                'slug' => 'accounting.payment-schedule',
                'type' => Menu::TYPE_ITEM,
                'label_key' => 'navigation.payment_schedule',
                'short_label_key' => null,
                'icon' => 'calendar-days',
                'route_name' => 'accounting.payment-schedule',
                'active_patterns' => ['accounting.payment-schedule'],
                'meta' => [],
            ];
        }
        if ($this->canAccessSlug($user, 'finance.master-invoices')) {
            $invoiceChildren[] = [
                'slug' => 'accounting.reports',
                'type' => Menu::TYPE_ITEM,
                'label_key' => 'navigation.reports',
                'short_label_key' => null,
                'icon' => 'file-chart-column',
                'route_name' => 'accounting.reports',
                'active_patterns' => ['accounting.reports*'],
                'meta' => [],
            ];
        }
        if ($this->canAccessSlug($user, 'finance.exports')) {
            $invoiceChildren[] = [
                'slug' => 'accounting.exports',
                'type' => Menu::TYPE_ITEM,
                'label_key' => 'navigation.export_history',
                'short_label_key' => null,
                'icon' => 'file-spreadsheet',
                'route_name' => 'exports.index',
                'active_patterns' => ['exports.*'],
                'meta' => [],
            ];
        }

        if ($invoiceChildren !== []) {
            $nodes[] = [
                'slug' => 'accounting-invoice-control',
                'type' => Menu::TYPE_GROUP,
                'label_key' => 'navigation.invoice_control',
                'short_label_key' => null,
                'icon' => 'receipt-text',
                'meta' => ['expanded_default' => true],
                'children' => $invoiceChildren,
            ];
        }

        return $nodes;
    }

    /**
     * Resolve the safe landing URL for `/dashboard` and post-login redirects.
     * Returns null when zero menus are accessible (triggers dedicated 403 no-access page).
     */
    public function resolveLandingUrl(User $user, ?string $scope = null, bool $absolute = false): ?string
    {
        if ($user->isSupplier()) {
            $resolvedScope = in_array($scope, [PortalContext::SCOPE_IMPORT, PortalContext::SCOPE_LOCAL], true)
                ? $scope
                : PortalContext::resolve($user);

            if ($resolvedScope === null) {
                return route('supplier-context.index', absolute: $absolute);
            }

            $scope = $resolvedScope;
        }

        $defaultRoute = $this->defaultDashboardRouteFor($user, $scope);
        if ($defaultRoute !== null && Route::has($defaultRoute) && $this->canAccessRoute($user, $defaultRoute, $scope)) {
            return route($defaultRoute, absolute: $absolute);
        }

        if (! $this->isEnforcementEnabled() || ! $this->isStorageReady()) {
            return $defaultRoute !== null && Route::has($defaultRoute)
                ? route($defaultRoute, absolute: $absolute)
                : null;
        }

        // Legacy accounting accounts use accounting.* routes mapped to finance menu slugs.
        if ($user->role === 'accounting') {
            foreach ([
                'accounting.invoices.index',
                'accounting.physical-verification',
                'accounting.payment-schedule',
                'accounting.reports',
                'exports.index',
            ] as $legacyRoute) {
                if (Route::has($legacyRoute) && $this->canAccessRoute($user, $legacyRoute)) {
                    return route($legacyRoute, absolute: $absolute);
                }
            }

            if ($user->canAccessDeptHeadApprovals()
                && Route::has('dept-head.approvals.index')
                && $this->canAccessRoute($user, 'dept-head.approvals.index')) {
                return route('dept-head.approvals.index', absolute: $absolute);
            }

            return null;
        }

        $firstRoute = $this->findFirstAccessibleRoute($this->sidebarTreeFor($user, $scope), $user, $scope);

        return $firstRoute !== null ? route($firstRoute, absolute: $absolute) : null;
    }

    /**
     * Build the 8 operational profile summaries for the Admin UI left pane.
     *
     * @return list<array<string, mixed>>
     */
    public function roleSummaries(): array
    {
        $profilesConfig = config('menu_access.profiles', []);
        $leafCounts = Menu::query()
            ->where('is_active', true)
            ->where('node_type', Menu::TYPE_ITEM)
            ->selectRaw('profile_key, COUNT(*) as total')
            ->groupBy('profile_key')
            ->pluck('total', 'profile_key')
            ->all();

        $allowedCounts = DB::table('role_menu_permissions as rmp')
            ->join('menus as m', 'm.id', '=', 'rmp.menu_id')
            ->where('m.is_active', true)
            ->where('m.node_type', Menu::TYPE_ITEM)
            ->where('rmp.can_access', true)
            ->selectRaw('rmp.profile_key, COUNT(*) as total')
            ->groupBy('rmp.profile_key')
            ->pluck('total', 'profile_key')
            ->all();

        $roleUserCounts = User::query()
            ->selectRaw('role, COUNT(*) as total')
            ->groupBy('role')
            ->pluck('total', 'role')
            ->all();

        $supplierScopeCounts = SupplierScope::query()
            ->join('users', 'users.id', '=', 'supplier_scopes.supplier_id')
            ->where('users.role', 'supplier')
            ->selectRaw('supplier_scopes.scope, COUNT(DISTINCT supplier_scopes.supplier_id) as total')
            ->groupBy('supplier_scopes.scope')
            ->pluck('total', 'scope')
            ->all();

        $summaries = [];
        foreach ($profilesConfig as $profileKey => $cfg) {
            $userCount = 0;
            if (! empty($cfg['supplier_scope'])) {
                $userCount = (int) ($supplierScopeCounts[$cfg['supplier_scope']] ?? 0);
            } else {
                foreach ((array) ($cfg['roles'] ?? []) as $roleName) {
                    $userCount += (int) ($roleUserCounts[$roleName] ?? 0);
                }
            }

            $summaries[] = [
                'profile_key' => $profileKey,
                'label' => __($cfg['label_key']),
                'description' => __($cfg['description_key']),
                'icon' => $cfg['icon'] ?? 'shield-check',
                'user_count' => $userCount,
                'allowed_count' => (int) ($allowedCounts[$profileKey] ?? 0),
                'total_count' => (int) ($leafCounts[$profileKey] ?? 0),
                'version' => self::roleStateVersion($profileKey),
                'sort_order' => (int) ($cfg['sort_order'] ?? 0),
            ];
        }

        usort($summaries, static fn (array $a, array $b): int => $a['sort_order'] <=> $b['sort_order']);

        return $summaries;
    }

    /**
     * Build the hierarchical permission matrix for a Role profile (Admin UI right pane).
     *
     * @return array<string, mixed>
     */
    public function roleMatrix(string $profileKey): array
    {
        if (! $this->isValidProfileKey($profileKey)) {
            throw new MenuAccessException(__('menu_access.errors.invalid_profile'));
        }

        $cfg = config('menu_access.profiles.'.$profileKey, []);
        $menus = Menu::query()
            ->forProfile($profileKey)
            ->active()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $permissions = RoleMenuPermission::query()
            ->where('profile_key', $profileKey)
            ->pluck('can_access', 'menu_id')
            ->map(static fn ($v): bool => (bool) $v)
            ->all();

        $stats = ['allowed' => 0, 'denied' => 0, 'locked' => 0, 'total' => 0];
        $tree = $this->buildAdminTreeForRole($menus, $permissions, $profileKey, null, $stats);

        $lastAudit = MenuAccessAuditLog::query()
            ->where('target_type', MenuAccessAuditLog::TARGET_ROLE)
            ->where('target_profile_key', $profileKey)
            ->latest('created_at')
            ->first();

        return [
            'mode' => 'role',
            'profile_key' => $profileKey,
            'label' => __($cfg['label_key'] ?? $profileKey),
            'description' => __($cfg['description_key'] ?? ''),
            'icon' => $cfg['icon'] ?? 'shield-check',
            'version' => $lastAudit !== null ? (int) $lastAudit->id : 0,
            'stats' => $stats,
            'last_updated_at' => $lastAudit?->created_at ? BusinessTime::format($lastAudit->created_at) : null,
            'last_updated_by' => $lastAudit?->actor_name_snapshot,
            'tree' => $tree,
        ];
    }

    /**
     * Build the hierarchical effective + override matrix for a specific User (supports dual-scope suppliers).
     *
     * @return array<string, mixed>
     */
    public function userMatrix(User $targetUser): array
    {
        $profileKeys = $this->profileKeysForUser($targetUser);
        $profilesConfig = config('menu_access.profiles', []);

        $menus = $profileKeys === []
            ? collect()
            : Menu::query()
                ->whereIn('profile_key', $profileKeys)
                ->active()
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

        $rolePermissions = $profileKeys === []
            ? []
            : RoleMenuPermission::query()
                ->whereIn('profile_key', $profileKeys)
                ->pluck('can_access', 'menu_id')
                ->map(static fn ($v): bool => (bool) $v)
                ->all();

        $userOverrides = UserMenuOverride::query()
            ->where('user_id', $targetUser->id)
            ->pluck('effect', 'menu_id')
            ->all();

        $stats = [
            'allowed' => 0,
            'denied' => 0,
            'inherited' => 0,
            'override_allow' => 0,
            'override_deny' => 0,
            'locked' => 0,
            'total' => 0,
        ];

        $isDualProfile = count($profileKeys) > 1;
        $tree = [];

        foreach ($profileKeys as $profileKey) {
            $profileMenus = $menus->where('profile_key', $profileKey)->values();
            $children = $this->buildAdminTreeForUser(
                menus: $profileMenus,
                rolePermissions: $rolePermissions,
                userOverrides: $userOverrides,
                profileKey: $profileKey,
                isTargetAdmin: $targetUser->isAdmin(),
                parentId: null,
                stats: $stats,
            );

            if ($isDualProfile) {
                $cfg = $profilesConfig[$profileKey] ?? [];
                $tree[] = [
                    'id' => 'scope:'.$profileKey,
                    'slug' => 'scope:'.$profileKey,
                    'profile_key' => $profileKey,
                    'type' => Menu::TYPE_GROUP,
                    'is_scope_root' => true,
                    'label' => __($cfg['label_key'] ?? $profileKey),
                    'icon' => $cfg['icon'] ?? 'globe',
                    'session_code' => null,
                    'children' => $children,
                ];
            } else {
                $tree = $children;
            }
        }

        $lastAudit = MenuAccessAuditLog::query()
            ->where('target_type', MenuAccessAuditLog::TARGET_USER)
            ->where('target_user_id', $targetUser->id)
            ->latest('created_at')
            ->first();

        return [
            'mode' => 'user',
            'user' => [
                'id' => $targetUser->getRouteKey(),
                'name' => $targetUser->name,
                'email' => $targetUser->email,
                'role' => $targetUser->role,
                'role_label' => __('navigation.roles.'.$targetUser->role),
                'is_active' => (bool) $targetUser->is_active,
                'profile_keys' => $profileKeys,
                'scopes' => $targetUser->isSupplier() ? $targetUser->supplierScopeValues() : [],
                'is_legacy_accounting' => $targetUser->role === 'accounting',
            ],
            'version' => $lastAudit !== null ? (int) $lastAudit->id : 0,
            'stats' => $stats,
            'last_updated_at' => $lastAudit?->created_at ? BusinessTime::format($lastAudit->created_at) : null,
            'last_updated_by' => $lastAudit?->actor_name_snapshot,
            'tree' => $tree,
        ];
    }

    /**
     * Atomically update baseline permissions for a Role profile with anti-lockout & audit log.
     *
     * @param  array<int, bool>  $permissionsByMenuId  Map of menu_id => can_access
     * @return array{changed_count: int, matrix: array<string, mixed>}
     */
    public function updateRolePermissions(
        string $profileKey,
        array $permissionsByMenuId,
        User $actor,
        ?string $ip = null,
        ?string $userAgent = null,
        ?int $expectedVersion = null,
    ): array {
        if (! $this->isValidProfileKey($profileKey)) {
            throw new MenuAccessException(__('menu_access.errors.invalid_profile'));
        }

        $changedCount = 0;

        DB::transaction(function () use (
            $profileKey,
            $permissionsByMenuId,
            $actor,
            $ip,
            $userAgent,
            $expectedVersion,
            &$changedCount
        ): void {
            $leafMenus = Menu::query()
                ->forProfile($profileKey)
                ->active()
                ->where('node_type', Menu::TYPE_ITEM)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($expectedVersion !== null && $expectedVersion !== self::roleStateVersion($profileKey)) {
                throw new ConflictHttpException(__('menu_access.errors.version_conflict'));
            }

            $existing = RoleMenuPermission::query()
                ->where('profile_key', $profileKey)
                ->lockForUpdate()
                ->get()
                ->keyBy('menu_id');

            $changes = [];

            foreach ($permissionsByMenuId as $rawMenuId => $rawAllowed) {
                $menuId = (int) $rawMenuId;
                $menu = $leafMenus->get($menuId);
                if (! $menu instanceof Menu) {
                    throw new MenuAccessException(__('menu_access.errors.invalid_menu_for_profile'));
                }

                $newAllowed = (bool) $rawAllowed;
                if ($profileKey === 'admin' && $menu->is_locked_for_admin && ! $newAllowed) {
                    throw new MenuAccessException(__('menu_access.errors.admin_lockout_forbidden'));
                }

                $currentPerm = $existing->get($menuId);
                $oldAllowed = $currentPerm instanceof RoleMenuPermission ? (bool) $currentPerm->can_access : false;

                if ($currentPerm instanceof RoleMenuPermission && $oldAllowed === $newAllowed) {
                    continue;
                }

                RoleMenuPermission::query()->updateOrCreate(
                    [
                        'profile_key' => $profileKey,
                        'menu_id' => $menuId,
                    ],
                    [
                        'can_access' => $newAllowed,
                        'updated_by' => $actor->id,
                    ],
                );

                $changes[] = [
                    'slug' => $menu->slug,
                    'label_key' => $menu->label_key,
                    'before' => $oldAllowed ? 'allow' : 'deny',
                    'after' => $newAllowed ? 'allow' : 'deny',
                ];
            }

            $changedCount = count($changes);

            if ($changedCount > 0) {
                $profileLabelKey = config('menu_access.profiles.'.$profileKey.'.label_key', $profileKey);
                MenuAccessAuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'actor_name_snapshot' => Str::limit((string) $actor->name, 160, ''),
                    'target_type' => MenuAccessAuditLog::TARGET_ROLE,
                    'target_profile_key' => $profileKey,
                    'target_user_id' => null,
                    'target_label_snapshot' => Str::limit((string) __($profileLabelKey), 160, ''),
                    'action' => MenuAccessAuditLog::ACTION_ROLE_UPDATED,
                    'changes_summary' => $changes,
                    'changed_count' => $changedCount,
                    'ip_address' => $ip !== null ? Str::limit($ip, 45, '') : null,
                    'user_agent' => $userAgent !== null ? Str::limit($userAgent, 255, '') : null,
                ]);

                DB::afterCommit(static function () use ($profileKey): void {
                    self::bumpRoleCacheVersion($profileKey);
                });
            }
        });

        return [
            'changed_count' => $changedCount,
            'matrix' => $this->roleMatrix($profileKey),
        ];
    }

    /**
     * Atomically update per-user menu overrides (`inherit` | `allow` | `deny`) with anti-lockout & audit log.
     *
     * @param  array<int, string>  $effectsByMenuId  Map of menu_id => 'inherit'|'allow'|'deny'
     * @return array{changed_count: int, matrix: array<string, mixed>}
     */
    public function updateUserOverrides(
        User $targetUser,
        array $effectsByMenuId,
        User $actor,
        ?string $ip = null,
        ?string $userAgent = null,
        ?int $expectedVersion = null,
    ): array {
        $targetUserId = (int) $targetUser->id;
        $changedCount = 0;

        DB::transaction(function () use (
            $targetUser,
            $targetUserId,
            $effectsByMenuId,
            $actor,
            $ip,
            $userAgent,
            $expectedVersion,
            &$changedCount
        ): void {
            $lockedUser = User::query()->whereKey($targetUserId)->lockForUpdate()->firstOrFail();

            if ($expectedVersion !== null && $expectedVersion !== self::userStateVersion($targetUserId)) {
                throw new ConflictHttpException(__('menu_access.errors.version_conflict'));
            }

            $profileKeys = $this->profileKeysForUser($lockedUser);
            $allowedLeafMenus = $profileKeys === []
                ? collect()
                : Menu::query()
                    ->whereIn('profile_key', $profileKeys)
                    ->active()
                    ->where('node_type', Menu::TYPE_ITEM)
                    ->get()
                    ->keyBy('id');

            $existing = UserMenuOverride::query()
                ->where('user_id', $targetUserId)
                ->lockForUpdate()
                ->get()
                ->keyBy('menu_id');

            $changes = [];

            foreach ($effectsByMenuId as $rawMenuId => $rawEffect) {
                $menuId = (int) $rawMenuId;
                $menu = $allowedLeafMenus->get($menuId);
                if (! $menu instanceof Menu) {
                    throw new MenuAccessException(__('menu_access.errors.invalid_menu_for_user'));
                }

                $effect = (string) $rawEffect;
                if (! in_array($effect, [
                    UserMenuOverride::EFFECT_INHERIT,
                    UserMenuOverride::EFFECT_ALLOW,
                    UserMenuOverride::EFFECT_DENY,
                ], true)) {
                    throw new MenuAccessException(__('menu_access.errors.invalid_override_effect'));
                }

                if ($lockedUser->isAdmin()
                    && $menu->is_locked_for_admin
                    && $effect === UserMenuOverride::EFFECT_DENY) {
                    throw new MenuAccessException(__('menu_access.errors.admin_lockout_forbidden'));
                }

                $current = $existing->get($menuId);
                $oldEffect = $current instanceof UserMenuOverride
                    ? $current->effect
                    : UserMenuOverride::EFFECT_INHERIT;

                if ($oldEffect === $effect) {
                    continue;
                }

                if ($effect === UserMenuOverride::EFFECT_INHERIT) {
                    if ($current instanceof UserMenuOverride) {
                        $current->delete();
                    }
                } else {
                    UserMenuOverride::query()->updateOrCreate(
                        [
                            'user_id' => $targetUserId,
                            'menu_id' => $menuId,
                        ],
                        [
                            'effect' => $effect,
                            'updated_by' => $actor->id,
                        ],
                    );
                }

                $changes[] = [
                    'slug' => $menu->slug,
                    'label_key' => $menu->label_key,
                    'before' => $oldEffect,
                    'after' => $effect,
                ];
            }

            $changedCount = count($changes);

            if ($changedCount > 0) {
                MenuAccessAuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'actor_name_snapshot' => Str::limit((string) $actor->name, 160, ''),
                    'target_type' => MenuAccessAuditLog::TARGET_USER,
                    'target_profile_key' => null,
                    'target_user_id' => $targetUserId,
                    'target_label_snapshot' => Str::limit($targetUser->name.' ('.$targetUser->email.')', 160, ''),
                    'action' => MenuAccessAuditLog::ACTION_USER_UPDATED,
                    'changes_summary' => $changes,
                    'changed_count' => $changedCount,
                    'ip_address' => $ip !== null ? Str::limit($ip, 45, '') : null,
                    'user_agent' => $userAgent !== null ? Str::limit($userAgent, 255, '') : null,
                ]);

                DB::afterCommit(static function () use ($targetUserId): void {
                    self::bumpUserCacheVersion($targetUserId);
                });
            }
        });

        return [
            'changed_count' => $changedCount,
            'matrix' => $this->userMatrix($targetUser->fresh()),
        ];
    }

    /**
     * Delete all overrides for a user, returning them to their Role baseline.
     *
     * @return array{changed_count: int, matrix: array<string, mixed>}
     */
    public function resetUserOverrides(
        User $targetUser,
        User $actor,
        ?string $ip = null,
        ?string $userAgent = null,
        ?int $expectedVersion = null,
    ): array {
        $targetUserId = (int) $targetUser->id;
        $changedCount = 0;

        DB::transaction(function () use ($targetUser, $targetUserId, $actor, $ip, $userAgent, $expectedVersion, &$changedCount): void {
            User::query()->whereKey($targetUserId)->lockForUpdate()->firstOrFail();

            if ($expectedVersion !== null && $expectedVersion !== self::userStateVersion($targetUserId)) {
                throw new ConflictHttpException(__('menu_access.errors.version_conflict'));
            }

            $existing = UserMenuOverride::query()
                ->with('menu:id,slug,label_key')
                ->where('user_id', $targetUserId)
                ->lockForUpdate()
                ->get();

            if ($existing->isEmpty()) {
                return;
            }

            $changes = [];
            foreach ($existing as $override) {
                $changes[] = [
                    'slug' => $override->menu?->slug ?? 'menu#'.$override->menu_id,
                    'label_key' => $override->menu?->label_key ?? '',
                    'before' => $override->effect,
                    'after' => UserMenuOverride::EFFECT_INHERIT,
                ];
            }

            UserMenuOverride::query()->where('user_id', $targetUserId)->delete();
            $changedCount = count($changes);

            MenuAccessAuditLog::query()->create([
                'actor_id' => $actor->id,
                'actor_name_snapshot' => Str::limit((string) $actor->name, 160, ''),
                'target_type' => MenuAccessAuditLog::TARGET_USER,
                'target_profile_key' => null,
                'target_user_id' => $targetUserId,
                'target_label_snapshot' => Str::limit($targetUser->name.' ('.$targetUser->email.')', 160, ''),
                'action' => MenuAccessAuditLog::ACTION_USER_RESET,
                'changes_summary' => $changes,
                'changed_count' => $changedCount,
                'ip_address' => $ip !== null ? Str::limit($ip, 45, '') : null,
                'user_agent' => $userAgent !== null ? Str::limit($userAgent, 255, '') : null,
            ]);

            DB::afterCommit(static function () use ($targetUserId): void {
                self::bumpUserCacheVersion($targetUserId);
            });
        });

        return [
            'changed_count' => $changedCount,
            'matrix' => $this->userMatrix($targetUser->fresh()),
        ];
    }

    /**
     * Resolve and cache effective menu permissions, route rules, and pruned tree.
     *
     * @return array{allowed_slugs: array<string, true>, route_rules: list<array{slug: string, allowed: bool, patterns: list<string>, exclude_patterns: list<string>}>, tree: list<array<string, mixed>>}
     */
    private function resolveEffectiveState(User $user, string $profileKey): array
    {
        $userId = (int) $user->getKey();
        $cacheKey = sprintf(
            '%sg%d:r%d:u%d:%d:%s',
            self::EFFECTIVE_CACHE_PREFIX,
            $this->memoVersion('global', static fn (): int => self::globalCacheVersion()),
            $this->memoVersion('role:'.$profileKey, static fn (): int => self::roleCacheVersion($profileKey)),
            $this->memoVersion('user:'.$userId, static fn (): int => self::userCacheVersion($userId)),
            $userId,
            $profileKey,
        );

        if (isset($this->resolvedCache[$cacheKey])) {
            return $this->resolvedCache[$cacheKey];
        }

        $ttl = max(60, (int) config('menu_access.cache_ttl_seconds', 1800));

        return $this->resolvedCache[$cacheKey] = Cache::remember(
            $cacheKey,
            $ttl,
            fn (): array => $this->computeEffectiveState($userId, $profileKey),
        );
    }

    /**
     * @return array{allowed_slugs: array<string, true>, route_rules: list<array{slug: string, allowed: bool, patterns: list<string>, exclude_patterns: list<string>}>, tree: list<array<string, mixed>>}
     */
    private function computeEffectiveState(int $userId, string $profileKey): array
    {
        $menus = Menu::query()
            ->forProfile($profileKey)
            ->active()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($menus->isEmpty()) {
            return [
                'allowed_slugs' => [],
                'route_rules' => [],
                'tree' => [],
            ];
        }

        $menuIds = $menus->pluck('id')->all();

        $rolePermissions = RoleMenuPermission::query()
            ->where('profile_key', $profileKey)
            ->whereIn('menu_id', $menuIds)
            ->pluck('can_access', 'menu_id')
            ->map(static fn ($v): bool => (bool) $v)
            ->all();

        $userOverrides = UserMenuOverride::query()
            ->where('user_id', $userId)
            ->whereIn('menu_id', $menuIds)
            ->pluck('effect', 'menu_id')
            ->all();

        $allowedById = [];
        $allowedSlugs = [];
        $routeRules = [];

        foreach ($menus as $menu) {
            if (! $menu->isItem()) {
                continue;
            }

            $allowed = $this->evaluateLeafAccess(
                menu: $menu,
                profileKey: $profileKey,
                rolePermissions: $rolePermissions,
                userOverrides: $userOverrides,
            );

            $allowedById[$menu->id] = $allowed;
            if ($allowed) {
                $allowedSlugs[$menu->slug] = true;
            }

            $patterns = is_array($menu->route_patterns) ? $menu->route_patterns : [];
            if ($patterns !== []) {
                $meta = is_array($menu->meta) ? $menu->meta : [];
                $routeRules[] = [
                    'slug' => $menu->slug,
                    'allowed' => $allowed,
                    'patterns' => array_values(array_filter($patterns, 'is_string')),
                    'exclude_patterns' => array_values(array_filter((array) ($meta['exclude_route_patterns'] ?? []), 'is_string')),
                ];
            }
        }

        $tree = $this->buildPrunedSidebarTree($menus, $allowedById, null);

        return [
            'allowed_slugs' => $allowedSlugs,
            'route_rules' => $routeRules,
            'tree' => $tree,
        ];
    }

    /**
     * Precedence: Anti-Lockout Floor (admin locked items) > User Override > Role Permission > Default Deny.
     *
     * @param  array<int, bool>  $rolePermissions
     * @param  array<int, string>  $userOverrides
     */
    private function evaluateLeafAccess(
        Menu $menu,
        string $profileKey,
        array $rolePermissions,
        array $userOverrides,
    ): bool {
        if (! $menu->is_active) {
            return false;
        }

        if ($profileKey === 'admin' && $menu->is_locked_for_admin) {
            return true;
        }

        $override = $userOverrides[$menu->id] ?? null;
        if ($override === UserMenuOverride::EFFECT_ALLOW) {
            return true;
        }
        if ($override === UserMenuOverride::EFFECT_DENY) {
            return false;
        }

        if (array_key_exists($menu->id, $rolePermissions)) {
            return (bool) $rolePermissions[$menu->id];
        }

        return false;
    }

    /**
     * @param  Collection<int, Menu>  $menus
     * @param  array<int, bool>  $allowedById
     * @return list<array<string, mixed>>
     */
    private function buildPrunedSidebarTree(Collection $menus, array $allowedById, ?int $parentId): array
    {
        $nodes = [];

        foreach ($menus->where('parent_id', $parentId) as $menu) {
            if ($menu->isGroup()) {
                $children = $this->buildPrunedSidebarTree($menus, $allowedById, $menu->id);
                if ($children === []) {
                    continue;
                }

                $nodes[] = [
                    'id' => $menu->id,
                    'slug' => $menu->slug,
                    'type' => Menu::TYPE_GROUP,
                    'label_key' => $menu->label_key,
                    'short_label_key' => $menu->short_label_key,
                    'icon' => $menu->icon,
                    'meta' => is_array($menu->meta) ? $menu->meta : [],
                    'children' => $children,
                ];

                continue;
            }

            if (! ($allowedById[$menu->id] ?? false)) {
                continue;
            }

            $nodes[] = [
                'id' => $menu->id,
                'slug' => $menu->slug,
                'type' => Menu::TYPE_ITEM,
                'label_key' => $menu->label_key,
                'short_label_key' => $menu->short_label_key,
                'icon' => $menu->icon,
                'route_name' => $menu->route_name,
                'active_patterns' => is_array($menu->active_patterns) ? $menu->active_patterns : [],
                'meta' => is_array($menu->meta) ? $menu->meta : [],
                'session_code' => $menu->session_code,
            ];
        }

        return $nodes;
    }

    /**
     * Filter live dynamic gates (Dept Head & GA Approval queues) without polluting cross-request cache.
     * Rows whose route is gone are skipped too: a deploy removes the route before `menu:sync`
     * deactivates its row, and `route()` on such a row would fail every page of that role.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    private function filterDynamicGates(array $nodes, User $user): array
    {
        $filtered = [];

        foreach ($nodes as $node) {
            if (($node['type'] ?? Menu::TYPE_ITEM) === Menu::TYPE_GROUP) {
                $children = $this->filterDynamicGates($node['children'] ?? [], $user);
                if ($children === []) {
                    continue;
                }
                $node['children'] = $children;
                $filtered[] = $node;

                continue;
            }

            $routeName = $node['route_name'] ?? null;
            if (is_string($routeName) && $routeName !== '' && ! Route::has($routeName)) {
                continue;
            }

            $gate = $node['meta']['dynamic_gate'] ?? null;
            if (! $this->passesDynamicGate($gate, $user)) {
                continue;
            }

            $filtered[] = $node;
        }

        return $filtered;
    }

    private function passesDynamicGate(mixed $gate, User $user): bool
    {
        if (! is_string($gate) || $gate === '') {
            return true;
        }

        return match ($gate) {
            'dept_head_approvals' => $user->canAccessDeptHeadApprovals(),
            'ga_approvals' => app(GaApprovalService::class)->isGaApprover($user),
            default => true,
        };
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     */
    private function findFirstAccessibleRoute(array $nodes, User $user, ?string $scope): ?string
    {
        foreach ($nodes as $node) {
            if (($node['type'] ?? Menu::TYPE_ITEM) === Menu::TYPE_GROUP) {
                $found = $this->findFirstAccessibleRoute($node['children'] ?? [], $user, $scope);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            $disabledGate = $node['meta']['disabled_gate'] ?? null;
            if ($disabledGate === 'supplier_audit_invoice_block'
                && app(SupplierAuditInvoiceGate::class)->blockingAudit($user) !== null) {
                continue;
            }

            $routeName = $node['route_name'] ?? null;
            if (! is_string($routeName) || $routeName === '' || ! Route::has($routeName)) {
                continue;
            }

            $routeObj = Route::getRoutes()->getByName($routeName);
            if ($routeObj !== null && $routeObj->parameterNames() !== []) {
                continue;
            }

            if ($this->canAccessRoute($user, $routeName, $scope)) {
                return $routeName;
            }
        }

        return null;
    }

    private function defaultDashboardRouteFor(User $user, ?string $scope = null): ?string
    {
        if ($user->isSupplier()) {
            $resolvedScope = $scope ?? PortalContext::resolve($user);

            return match ($resolvedScope) {
                PortalContext::SCOPE_LOCAL => 'local-supplier.dashboard',
                PortalContext::SCOPE_IMPORT => 'supplier.dashboard',
                default => null,
            };
        }

        return match ($user->role) {
            'admin' => 'admin.dashboard',
            'purchasing' => 'purchasing.dashboard',
            'finance' => 'finance.dashboard',
            'accounting' => 'accounting.dashboard',
            'ga' => 'ga.dashboard',
            'qc' => 'qc.dashboard',
            'employee' => 'employee.claims.index',
            default => null,
        };
    }

    /**
     * @param  Collection<int, Menu>  $menus
     * @param  array<int, bool>  $permissions
     * @param  array{allowed: int, denied: int, locked: int, total: int}  $stats
     * @return list<array<string, mixed>>
     */
    private function buildAdminTreeForRole(
        Collection $menus,
        array $permissions,
        string $profileKey,
        ?int $parentId,
        array &$stats,
    ): array {
        $nodes = [];

        foreach ($menus->where('parent_id', $parentId) as $menu) {
            if ($menu->isGroup()) {
                $children = $this->buildAdminTreeForRole($menus, $permissions, $profileKey, $menu->id, $stats);
                if ($children === []) {
                    continue;
                }

                $nodes[] = [
                    'id' => $menu->id,
                    'slug' => $menu->slug,
                    'profile_key' => $menu->profile_key,
                    'type' => Menu::TYPE_GROUP,
                    'label' => __($menu->label_key),
                    'icon' => $menu->icon,
                    'session_code' => null,
                    'children' => $children,
                ];

                continue;
            }

            $isLocked = $profileKey === 'admin' && $menu->is_locked_for_admin;
            $canAccess = $isLocked ? true : (bool) ($permissions[$menu->id] ?? false);

            $stats['total']++;
            if ($canAccess) {
                $stats['allowed']++;
            } else {
                $stats['denied']++;
            }
            if ($isLocked) {
                $stats['locked']++;
            }

            $meta = is_array($menu->meta) ? $menu->meta : [];

            $nodes[] = [
                'id' => $menu->id,
                'slug' => $menu->slug,
                'profile_key' => $menu->profile_key,
                'type' => Menu::TYPE_ITEM,
                'label' => __($menu->label_key),
                'icon' => $menu->icon,
                'route_name' => $menu->route_name,
                'session_code' => $menu->session_code,
                'can_access' => $canAccess,
                'is_locked' => $isLocked,
                'dynamic_gate' => is_string($meta['dynamic_gate'] ?? null) ? $meta['dynamic_gate'] : null,
            ];
        }

        return $nodes;
    }

    /**
     * @param  Collection<int, Menu>  $menus
     * @param  array<int, bool>  $rolePermissions
     * @param  array<int, string>  $userOverrides
     * @param  array{allowed: int, denied: int, inherited: int, override_allow: int, override_deny: int, locked: int, total: int}  $stats
     * @return list<array<string, mixed>>
     */
    private function buildAdminTreeForUser(
        Collection $menus,
        array $rolePermissions,
        array $userOverrides,
        string $profileKey,
        bool $isTargetAdmin,
        ?int $parentId,
        array &$stats,
    ): array {
        $nodes = [];

        foreach ($menus->where('parent_id', $parentId) as $menu) {
            if ($menu->isGroup()) {
                $children = $this->buildAdminTreeForUser(
                    $menus,
                    $rolePermissions,
                    $userOverrides,
                    $profileKey,
                    $isTargetAdmin,
                    $menu->id,
                    $stats,
                );
                if ($children === []) {
                    continue;
                }

                $nodes[] = [
                    'id' => $menu->id,
                    'slug' => $menu->slug,
                    'profile_key' => $menu->profile_key,
                    'type' => Menu::TYPE_GROUP,
                    'label' => __($menu->label_key),
                    'icon' => $menu->icon,
                    'session_code' => null,
                    'children' => $children,
                ];

                continue;
            }

            $isLocked = $isTargetAdmin && $profileKey === 'admin' && $menu->is_locked_for_admin;
            $roleAllowed = $isLocked ? true : (bool) ($rolePermissions[$menu->id] ?? false);
            $override = $isLocked
                ? UserMenuOverride::EFFECT_INHERIT
                : ($userOverrides[$menu->id] ?? UserMenuOverride::EFFECT_INHERIT);

            $effectiveAllowed = match ($override) {
                UserMenuOverride::EFFECT_ALLOW => true,
                UserMenuOverride::EFFECT_DENY => false,
                default => $roleAllowed,
            };

            $source = match (true) {
                $isLocked => 'locked',
                $override === UserMenuOverride::EFFECT_ALLOW => 'override_allow',
                $override === UserMenuOverride::EFFECT_DENY => 'override_deny',
                $roleAllowed => 'role_allow',
                default => 'role_deny',
            };

            $stats['total']++;
            if ($effectiveAllowed) {
                $stats['allowed']++;
            } else {
                $stats['denied']++;
            }
            if ($isLocked) {
                $stats['locked']++;
            }
            if ($override === UserMenuOverride::EFFECT_ALLOW) {
                $stats['override_allow']++;
            } elseif ($override === UserMenuOverride::EFFECT_DENY) {
                $stats['override_deny']++;
            } else {
                $stats['inherited']++;
            }

            $meta = is_array($menu->meta) ? $menu->meta : [];

            $nodes[] = [
                'id' => $menu->id,
                'slug' => $menu->slug,
                'profile_key' => $menu->profile_key,
                'type' => Menu::TYPE_ITEM,
                'label' => __($menu->label_key),
                'icon' => $menu->icon,
                'route_name' => $menu->route_name,
                'session_code' => $menu->session_code,
                'role_allowed' => $roleAllowed,
                'override_effect' => $override,
                'effective_allowed' => $effectiveAllowed,
                'source' => $source,
                'is_locked' => $isLocked,
                'dynamic_gate' => is_string($meta['dynamic_gate'] ?? null) ? $meta['dynamic_gate'] : null,
            ];
        }

        return $nodes;
    }
}
