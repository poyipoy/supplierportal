<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateRoleMenuPermissionsRequest;
use App\Http\Requests\Admin\UpdateUserMenuOverridesRequest;
use App\Models\Menu;
use App\Models\MenuAccessAuditLog;
use App\Models\RoleMenuPermission;
use App\Models\User;
use App\Models\UserMenuOverride;
use App\Services\MenuAccess\MenuAccessService;
use App\Support\BusinessTime;
use App\View\Components\Ui\Icon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\ComponentAttributeBag;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class MenuAccessController extends Controller
{
    public function __construct(private readonly MenuAccessService $menuAccess) {}

    public function index(): View
    {
        $roles = $this->menuAccess->roleSummaries();
        $defaultProfile = $roles[0]['profile_key'] ?? 'admin';
        $initialMatrix = $this->menuAccess->roleMatrix($defaultProfile);

        $roleFilterOptions = array_map(
            static fn (array $role): array => [
                'value' => $role['profile_key'],
                'label' => $role['label'],
            ],
            $roles,
        );

        return view('admin.menu-access.index', [
            'bootstrap' => [
                'roles' => $roles,
                'initialProfileKey' => $defaultProfile,
                'initialMatrix' => $initialMatrix,
                'roleFilterOptions' => $roleFilterOptions,
                'sessionCode' => __('menu_access.session_code'),
                'endpoints' => [
                    'rolesIndex' => route('admin.menu-access.roles.index'),
                    'roleShowTemplate' => route('admin.menu-access.roles.show', ['profileKey' => '__PROFILE__']),
                    'roleUpdateTemplate' => route('admin.menu-access.roles.update', ['profileKey' => '__PROFILE__']),
                    'usersIndex' => route('admin.menu-access.users.index'),
                    'userShowTemplate' => route('admin.menu-access.users.show', ['user' => '__USER__']),
                    'userUpdateTemplate' => route('admin.menu-access.users.update', ['user' => '__USER__']),
                    'userResetTemplate' => route('admin.menu-access.users.reset', ['user' => '__USER__']),
                    'auditLogs' => route('admin.menu-access.audit-logs.index'),
                ],
                'icons' => $this->renderIconMap(),
                'i18n' => trans('menu_access'),
            ],
        ]);
    }

    /**
     * Pre-render trusted Lucide SVG markup via <x-ui.icon> for dynamic tree & profile rows.
     *
     * @return array<string, string>
     */
    private function renderIconMap(): array
    {
        $names = Menu::query()
            ->active()
            ->whereNotNull('icon')
            ->distinct()
            ->pluck('icon')
            ->all();

        foreach (config('menu_access.profiles', []) as $profile) {
            if (! empty($profile['icon'])) {
                $names[] = (string) $profile['icon'];
            }
        }

        $names = array_values(array_unique(array_merge($names, ['folder', 'folder-open', 'file-text', 'lock'])));

        $map = [];
        foreach ($names as $name) {
            $map[$name] = trim(Icon::html(new ComponentAttributeBag([
                'name' => $name,
                'size' => 'sm',
            ])));
        }

        return $map;
    }

    public function roles(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'roles' => $this->menuAccess->roleSummaries(),
        ]);
    }

    public function showRole(string $profileKey): JsonResponse
    {
        abort_unless($this->menuAccess->isValidProfileKey($profileKey), 404);

        return response()->json([
            'success' => true,
            'matrix' => $this->menuAccess->roleMatrix($profileKey),
        ]);
    }

    public function updateRole(UpdateRoleMenuPermissionsRequest $request, string $profileKey): JsonResponse
    {
        abort_unless($this->menuAccess->isValidProfileKey($profileKey), 404);

        try {
            $result = $this->menuAccess->updateRolePermissions(
                profileKey: $profileKey,
                permissionsByMenuId: $request->permissionMap(),
                actor: $request->user(),
                ip: $request->ip(),
                userAgent: $request->userAgent(),
                expectedVersion: $request->filled('expected_version') ? (int) $request->input('expected_version') : null,
            );
        } catch (ConflictHttpException $e) {
            return response()->json([
                'success' => false,
                'conflict' => true,
                'message' => $e->getMessage(),
                'matrix' => $this->menuAccess->roleMatrix($profileKey),
                'roles' => $this->menuAccess->roleSummaries(),
            ], 409);
        }

        $changedCount = $result['changed_count'];

        return response()->json([
            'success' => true,
            'changed_count' => $changedCount,
            'message' => $changedCount > 0
                ? __('menu_access.feedback.role_saved', ['count' => $changedCount])
                : __('menu_access.feedback.no_changes'),
            'matrix' => $result['matrix'],
            'roles' => $this->menuAccess->roleSummaries(),
        ]);
    }

    public function users(Request $request): JsonResponse
    {
        $search = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        $roleFilter = mb_substr(trim((string) $request->query('role', '')), 0, 32);
        $overridesOnly = filter_var($request->query('overrides_only', false), FILTER_VALIDATE_BOOLEAN);
        $perPage = max(10, min(50, (int) $request->query('per_page', 20)));

        $query = User::query()
            ->with(['supplier:id,user_id,company_name', 'supplierScopes:id,supplier_id,scope']);

        if ($search !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
            $like = '%'.$escaped.'%';
            $query->where(function ($sub) use ($like): void {
                $sub->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("email LIKE ? ESCAPE '!'", [$like])
                    ->orWhereHas('supplier', fn ($sq) => $sq->whereRaw("company_name LIKE ? ESCAPE '!'", [$like]));
            });
        }

        if ($roleFilter !== '' && $this->menuAccess->isValidProfileKey($roleFilter)) {
            $cfg = config('menu_access.profiles.'.$roleFilter, []);
            if (! empty($cfg['supplier_scope'])) {
                $scope = (string) $cfg['supplier_scope'];
                $query->where('role', 'supplier')
                    ->whereHas('supplierScopes', fn ($sq) => $sq->where('scope', $scope));
            } else {
                $roles = (array) ($cfg['roles'] ?? [$roleFilter]);
                $query->whereIn('role', $roles);
            }
        }

        if ($overridesOnly) {
            // Only match users holding active overrides relevant to their current role/scopes.
            $query->whereExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('user_menu_overrides as umo')
                    ->join('menus as m', 'm.id', '=', 'umo.menu_id')
                    ->whereColumn('umo.user_id', 'users.id')
                    ->where('m.is_active', true)
                    ->where('m.node_type', Menu::TYPE_ITEM)
                    ->where(function ($scopeMatch): void {
                        $scopeMatch->where(function ($adminMatch): void {
                            $adminMatch->where('users.role', 'admin')
                                ->where('m.profile_key', 'admin')
                                ->where('m.is_locked_for_admin', false);
                        })->orWhere(function ($financeMatch): void {
                            $financeMatch->whereIn('users.role', ['finance', 'accounting'])
                                ->where('m.profile_key', 'finance');
                        })->orWhere(function ($directMatch): void {
                            $directMatch->whereIn('users.role', ['purchasing', 'ga', 'qc', 'employee'])
                                ->whereColumn('m.profile_key', 'users.role');
                        })->orWhere(function ($supplierMatch): void {
                            $supplierMatch->where('users.role', 'supplier')
                                ->whereExists(function ($ss): void {
                                    $ss->selectRaw('1')
                                        ->from('supplier_scopes as ss')
                                        ->whereColumn('ss.supplier_id', 'users.id')
                                        ->whereRaw("m.profile_key = CONCAT('supplier:', ss.scope)");
                                });
                        });
                    });
            });
        }

        $paginator = $query
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->paginate($perPage);

        // Preload baseline leaf counts and role permissions once (0 N+1 queries)
        $leafTotalsByProfile = Menu::query()
            ->active()
            ->where('node_type', Menu::TYPE_ITEM)
            ->selectRaw('profile_key, COUNT(*) as total')
            ->groupBy('profile_key')
            ->pluck('total', 'profile_key')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        $roleAllowedMenuIds = RoleMenuPermission::query()
            ->join('menus', 'menus.id', '=', 'role_menu_permissions.menu_id')
            ->where('menus.is_active', true)
            ->where('menus.node_type', Menu::TYPE_ITEM)
            ->where('role_menu_permissions.can_access', true)
            ->get(['role_menu_permissions.profile_key', 'role_menu_permissions.menu_id'])
            ->groupBy('profile_key')
            ->map(static fn ($rows): array => $rows->pluck('menu_id')->map(static fn ($id): int => (int) $id)->flip()->all())
            ->all();

        $userIds = $paginator->getCollection()->pluck('id')->all();
        $overridesByUser = $userIds === []
            ? collect()
            : UserMenuOverride::query()
                ->join('menus', 'menus.id', '=', 'user_menu_overrides.menu_id')
                ->where('menus.is_active', true)
                ->where('menus.node_type', Menu::TYPE_ITEM)
                ->whereIn('user_menu_overrides.user_id', $userIds)
                ->get([
                    'user_menu_overrides.user_id',
                    'user_menu_overrides.menu_id',
                    'user_menu_overrides.effect',
                    'menus.profile_key',
                    'menus.is_locked_for_admin',
                ])
                ->groupBy('user_id');

        $items = $paginator->getCollection()->map(function (User $user) use ($leafTotalsByProfile, $roleAllowedMenuIds, $overridesByUser): array {
            $profiles = $this->menuAccess->profileKeysForUser($user);
            $totalMenus = 0;
            $allowedMenus = 0;
            $overrideAllowCount = 0;
            $overrideDenyCount = 0;

            foreach ($profiles as $profileKey) {
                $totalMenus += $leafTotalsByProfile[$profileKey] ?? 0;
                $allowedMenus += count($roleAllowedMenuIds[$profileKey] ?? []);
            }

            foreach ($overridesByUser->get($user->id, collect()) as $override) {
                $profileKey = (string) $override->profile_key;
                if (! in_array($profileKey, $profiles, true)) {
                    continue;
                }
                if ($user->isAdmin() && $profileKey === 'admin' && (bool) $override->is_locked_for_admin) {
                    continue;
                }
                $menuId = (int) $override->menu_id;
                $roleAllows = isset($roleAllowedMenuIds[$profileKey][$menuId]);
                if ($override->effect === UserMenuOverride::EFFECT_ALLOW) {
                    $overrideAllowCount++;
                    if (! $roleAllows) {
                        $allowedMenus++;
                    }
                } elseif ($override->effect === UserMenuOverride::EFFECT_DENY) {
                    $overrideDenyCount++;
                    if ($roleAllows) {
                        $allowedMenus--;
                    }
                }
            }

            return [
                'id' => $user->getRouteKey(),
                'name' => $user->name,
                'email' => $user->email,
                'company_name' => $user->supplier?->company_name,
                'role' => $user->role,
                'role_label' => __('navigation.roles.'.$user->role),
                'is_active' => (bool) $user->is_active,
                'is_legacy_accounting' => $user->role === 'accounting',
                'scopes' => $user->isSupplier() ? $user->supplierScopes->pluck('scope')->values()->all() : [],
                'profile_keys' => $profiles,
                'allowed_count' => max(0, min($totalMenus, $allowedMenus)),
                'total_count' => $totalMenus,
                'override_allow_count' => $overrideAllowCount,
                'override_deny_count' => $overrideDenyCount,
            ];
        })->values()->all();

        return response()->json([
            'success' => true,
            'users' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function showUser(User $user): JsonResponse
    {
        return response()->json([
            'success' => true,
            'matrix' => $this->menuAccess->userMatrix($user),
        ]);
    }

    public function updateUser(UpdateUserMenuOverridesRequest $request, User $user): JsonResponse
    {
        try {
            $result = $this->menuAccess->updateUserOverrides(
                targetUser: $user,
                effectsByMenuId: $request->overrideMap(),
                actor: $request->user(),
                ip: $request->ip(),
                userAgent: $request->userAgent(),
                expectedVersion: $request->filled('expected_version') ? (int) $request->input('expected_version') : null,
            );
        } catch (ConflictHttpException $e) {
            return response()->json([
                'success' => false,
                'conflict' => true,
                'message' => $e->getMessage(),
                'matrix' => $this->menuAccess->userMatrix($user->fresh()),
            ], 409);
        }

        $changedCount = $result['changed_count'];

        return response()->json([
            'success' => true,
            'changed_count' => $changedCount,
            'message' => $changedCount > 0
                ? __('menu_access.feedback.user_saved', ['count' => $changedCount])
                : __('menu_access.feedback.no_changes'),
            'matrix' => $result['matrix'],
        ]);
    }

    public function resetUser(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['nullable', 'integer', 'min:0'],
        ]);

        try {
            $result = $this->menuAccess->resetUserOverrides(
                targetUser: $user,
                actor: $request->user(),
                ip: $request->ip(),
                userAgent: $request->userAgent(),
                expectedVersion: array_key_exists('expected_version', $validated) && $validated['expected_version'] !== null
                    ? (int) $validated['expected_version']
                    : null,
            );
        } catch (ConflictHttpException $e) {
            return response()->json([
                'success' => false,
                'conflict' => true,
                'message' => $e->getMessage(),
                'matrix' => $this->menuAccess->userMatrix($user->fresh()),
            ], 409);
        }

        $changedCount = $result['changed_count'];

        return response()->json([
            'success' => true,
            'changed_count' => $changedCount,
            'message' => $changedCount > 0
                ? __('menu_access.feedback.user_reset', ['count' => $changedCount])
                : __('menu_access.feedback.no_changes'),
            'matrix' => $result['matrix'],
        ]);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $targetType = trim((string) $request->query('target_type', ''));
        $profileKey = mb_substr(trim((string) $request->query('profile_key', '')), 0, 32);
        $userHash = mb_substr(trim((string) $request->query('user_id', '')), 0, 64);
        $limit = max(1, min(50, (int) $request->query('limit', 30)));

        $query = MenuAccessAuditLog::query()->latest('created_at')->latest('id');

        if ($targetType === MenuAccessAuditLog::TARGET_ROLE) {
            if ($this->menuAccess->isValidProfileKey($profileKey)) {
                $query->where('target_type', MenuAccessAuditLog::TARGET_ROLE)
                    ->where('target_profile_key', $profileKey);
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif ($targetType === MenuAccessAuditLog::TARGET_USER) {
            $resolvedUser = $userHash !== '' ? (new User)->resolveRouteBinding($userHash) : null;
            if ($resolvedUser instanceof User) {
                $query->where('target_type', MenuAccessAuditLog::TARGET_USER)
                    ->where('target_user_id', $resolvedUser->id);
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif ($targetType !== '') {
            $query->whereRaw('1 = 0');
        }

        $logs = $query->limit($limit)->get()->map(static function (MenuAccessAuditLog $log): array {
            $changes = array_map(static function (array $change): array {
                $labelKey = (string) ($change['label_key'] ?? '');

                return [
                    'slug' => (string) ($change['slug'] ?? ''),
                    'label' => $labelKey !== '' ? __($labelKey) : (string) ($change['slug'] ?? ''),
                    'before' => (string) ($change['before'] ?? ''),
                    'after' => (string) ($change['after'] ?? ''),
                ];
            }, (array) $log->changes_summary);

            return [
                'key' => 'audit-'.$log->id,
                'actor_name' => $log->actor_name_snapshot,
                'target_type' => $log->target_type,
                'target_label' => $log->target_label_snapshot,
                'action' => $log->action,
                'action_label' => __('menu_access.audit.action_'.$log->action),
                'changed_count' => $log->changed_count,
                'changes' => $changes,
                'created_at' => BusinessTime::format($log->created_at),
            ];
        })->values()->all();

        return response()->json([
            'success' => true,
            'logs' => $logs,
        ]);
    }
}
