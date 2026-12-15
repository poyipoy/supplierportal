<?php

namespace App\Services;

use App\Models\User;
use App\Services\MenuAccess\MenuAccessService;
use App\Support\PageRegistry;
use App\Support\PortalContext;
use App\Support\PurchasingNavigation;
use Illuminate\Support\Facades\Route;

class QuickAccessService
{
    public function contextFor(User $user): ?string
    {
        if (! $user->isSupplier()) {
            return null;
        }

        $context = PortalContext::current($user);

        if ($context === PortalContext::SCOPE_LOCAL && $user->isLocalEligible()) {
            return $context;
        }

        if ($context === PortalContext::SCOPE_IMPORT && $user->isImportEligible()) {
            return $context;
        }

        return null;
    }

    public function availableFor(User $user): array
    {
        return $this->availableForContext($user, $this->contextFor($user));
    }

    /**
     * @param  list<string>|null  $onlyKeys
     */
    public function availableForContext(User $user, ?string $context, ?array $onlyKeys = null): array
    {
        $audiences = config('quick_access.audiences', []);

        if ($user->isSupplier()) {
            if (! in_array($context, [PortalContext::SCOPE_LOCAL, PortalContext::SCOPE_IMPORT], true)) {
                return [];
            }

            $eligible = $context === PortalContext::SCOPE_LOCAL
                ? $user->isLocalEligible()
                : $user->isImportEligible();
            $items = $eligible ? ($audiences['supplier'][$context] ?? []) : [];
        } else {
            $items = $audiences[$user->role] ?? [];
        }

        if ($onlyKeys !== null) {
            $items = array_intersect_key($items, array_flip($onlyKeys));
        }

        $available = [];
        $menuAccess = app(MenuAccessService::class);

        foreach ($items as $key => $item) {
            $routeName = (string) ($item['route'] ?? '');
            if ($routeName === '' || ! Route::has($routeName)) {
                continue;
            }
            if (! $menuAccess->canAccessRoute($user, $routeName, $context)) {
                continue;
            }

            $available[$key] = [
                'key' => $key,
                ...$item,
                'label' => __($item['label']),
                'url' => PageRegistry::url($item['route'], ! empty($item['purchasing_list'])
                    ? PurchasingNavigation::listUrl($item['route'])
                    : null),
                'active' => request()->routeIs(...(array) ($item['active'] ?? $item['route'])),
            ];
        }

        return $available;
    }

    public function selectedFor(User $user, array $keys, ?string $context = null): array
    {
        $requestedKeys = array_values(array_unique(array_filter($keys, 'is_string')));
        if ($requestedKeys === []) {
            return [];
        }

        $available = $this->availableForContext(
            $user,
            $user->isSupplier() ? ($context ?? $this->contextFor($user)) : null,
            $requestedKeys,
        );

        $selected = [];
        foreach ($requestedKeys as $key) {
            if (isset($available[$key])) {
                $selected[] = $available[$key];
            }
        }

        return $selected;
    }

    public function isAvailableKey(User $user, string $key, ?string $context = null): bool
    {
        $available = $this->availableForContext(
            $user,
            $user->isSupplier() ? ($context ?? $this->contextFor($user)) : null,
            [$key],
        );

        return isset($available[$key]);
    }

    public function availableInOtherSupplierContext(User $user, array $keys, ?string $activeContext): array
    {
        if (! $user->isSupplier()) {
            return [];
        }

        $otherContexts = match ($activeContext) {
            PortalContext::SCOPE_LOCAL => [PortalContext::SCOPE_IMPORT],
            PortalContext::SCOPE_IMPORT => [PortalContext::SCOPE_LOCAL],
            default => [PortalContext::SCOPE_LOCAL, PortalContext::SCOPE_IMPORT],
        };
        $available = [];

        foreach ($otherContexts as $context) {
            $available += $this->availableForContext($user, $context);
        }

        return collect($keys)
            ->filter(fn ($key) => is_string($key) && isset($available[$key]))
            ->unique()
            ->values()
            ->all();
    }
}
