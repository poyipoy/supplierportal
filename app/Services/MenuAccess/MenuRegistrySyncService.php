<?php

namespace App\Services\MenuAccess;

use App\Models\Menu;
use App\Models\RoleMenuPermission;
use Illuminate\Support\Facades\DB;

class MenuRegistrySyncService
{
    /**
     * Synchronize the canonical menu hierarchy from `config/menu_registry.php`
     * into the database idempotently without overwriting admin permission edits.
     *
     * @return array{created: int, updated: int, deactivated: int, permissions_seeded: int}
     */
    public function sync(?array $registry = null): array
    {
        $profiles = $registry ?? config('menu_registry.profiles', []);
        $sessionLookup = $this->buildSessionCodeLookup();

        $stats = [
            'created' => 0,
            'updated' => 0,
            'deactivated' => 0,
            'permissions_seeded' => 0,
        ];

        DB::transaction(function () use ($profiles, $sessionLookup, &$stats): void {
            $seenSlugs = [];

            foreach ($profiles as $profileKey => $nodes) {
                if (! is_string($profileKey) || ! is_array($nodes)) {
                    continue;
                }

                $this->syncBranch(
                    profileKey: $profileKey,
                    nodes: $nodes,
                    parentId: null,
                    sessionLookup: $sessionLookup,
                    seenSlugs: $seenSlugs,
                    stats: $stats,
                );
            }

            if ($seenSlugs !== []) {
                $stats['deactivated'] = Menu::query()
                    ->where('is_active', true)
                    ->whereNotIn('slug', array_keys($seenSlugs))
                    ->update(['is_active' => false]);
            }

            DB::afterCommit(static function (): void {
                MenuAccessService::bumpGlobalCacheVersion();
            });
        });

        return $stats;
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<string, string>  $sessionLookup
     * @param  array<string, true>  $seenSlugs
     * @param  array{created: int, updated: int, deactivated: int, permissions_seeded: int}  $stats
     */
    private function syncBranch(
        string $profileKey,
        array $nodes,
        ?int $parentId,
        array $sessionLookup,
        array &$seenSlugs,
        array &$stats,
    ): void {
        $sortOrder = 0;

        foreach ($nodes as $node) {
            $sortOrder += 10;
            $slug = (string) ($node['slug'] ?? '');
            if ($slug === '') {
                continue;
            }

            $nodeType = ($node['type'] ?? Menu::TYPE_ITEM) === Menu::TYPE_GROUP
                ? Menu::TYPE_GROUP
                : Menu::TYPE_ITEM;
            $routeName = isset($node['route_name']) && is_string($node['route_name'])
                ? $node['route_name']
                : null;
            $sessionCode = isset($node['session_code']) && is_string($node['session_code'])
                ? $node['session_code']
                : ($routeName !== null ? ($sessionLookup[$routeName] ?? null) : null);
            $isLocked = (bool) ($node['is_locked_for_admin'] ?? false);

            $attributes = [
                'parent_id' => $parentId,
                'profile_key' => $profileKey,
                'session_code' => $sessionCode,
                'node_type' => $nodeType,
                'label_key' => (string) ($node['label_key'] ?? $slug),
                'short_label_key' => isset($node['short_label_key']) && is_string($node['short_label_key'])
                    ? $node['short_label_key']
                    : null,
                'icon' => isset($node['icon']) && is_string($node['icon']) ? $node['icon'] : null,
                'route_name' => $routeName,
                'route_patterns' => $nodeType === Menu::TYPE_ITEM
                    ? array_values(array_filter((array) ($node['route_patterns'] ?? []), 'is_string'))
                    : null,
                'active_patterns' => $nodeType === Menu::TYPE_ITEM
                    ? array_values(array_filter((array) ($node['active_patterns'] ?? []), 'is_string'))
                    : null,
                'meta' => isset($node['meta']) && is_array($node['meta']) && $node['meta'] !== []
                    ? $node['meta']
                    : null,
                'sort_order' => $sortOrder,
                'is_active' => true,
                'is_locked_for_admin' => $isLocked,
            ];

            $existing = Menu::query()->where('slug', $slug)->first();
            if ($existing === null) {
                $menu = Menu::query()->create(['slug' => $slug, ...$attributes]);
                $stats['created']++;
            } else {
                $existing->fill($attributes);
                if ($existing->isDirty()) {
                    $existing->save();
                    $stats['updated']++;
                }
                $menu = $existing;
            }

            $seenSlugs[$slug] = true;

            if ($nodeType === Menu::TYPE_ITEM) {
                $permission = RoleMenuPermission::query()->firstOrCreate(
                    [
                        'profile_key' => $profileKey,
                        'menu_id' => $menu->id,
                    ],
                    [
                        'can_access' => true,
                    ],
                );

                if ($permission->wasRecentlyCreated) {
                    $stats['permissions_seeded']++;
                } elseif ($profileKey === 'admin' && $isLocked && ! $permission->can_access) {
                    // Self-heal locked admin menus so admin can never be locked out after sync.
                    $permission->forceFill(['can_access' => true])->save();
                }
            }

            $children = $node['children'] ?? [];
            if ($nodeType === Menu::TYPE_GROUP && is_array($children) && $children !== []) {
                $this->syncBranch(
                    profileKey: $profileKey,
                    nodes: $children,
                    parentId: $menu->id,
                    sessionLookup: $sessionLookup,
                    seenSlugs: $seenSlugs,
                    stats: $stats,
                );
            }
        }
    }

    /**
     * Map parameterless portal routes to their canonical Infor session code.
     *
     * @return array<string, string>
     */
    private function buildSessionCodeLookup(): array
    {
        $sessions = config('portal_sessions', []);
        if (! is_array($sessions)) {
            return [];
        }

        $lookup = [];
        foreach ($sessions as $code => $definition) {
            if (! is_string($code) || ! is_array($definition)) {
                continue;
            }
            $route = $definition['route'] ?? null;
            $params = $definition['params'] ?? [];
            if (is_string($route) && $route !== '' && $params === [] && ! isset($lookup[$route])) {
                $lookup[$route] = $code;
            }
        }

        return $lookup;
    }
}
