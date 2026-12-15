<?php

namespace App\Support;

use App\Models\User;
use App\Services\MenuAccess\MenuAccessService;
use Illuminate\Http\Request;

class PortalContext
{
    public const SCOPE_IMPORT = 'import';

    public const SCOPE_LOCAL = 'local';

    public const LABEL_IMPORT = 'Material Procurement';

    public const LABEL_LOCAL = 'Local Supplier';

    public static function dashboard(User $user, bool $absolute = false): string
    {
        $menuAccess = app(MenuAccessService::class);
        if ($menuAccess->isEnforcementEnabled() && $menuAccess->isStorageReady()) {
            $resolved = $menuAccess->resolveLandingUrl($user, absolute: $absolute);

            return $resolved ?? route('dashboard', absolute: $absolute);
        }

        if ($user->isFinance()) {
            return route('finance.dashboard', absolute: $absolute);
        }
        if ($user->isGa()) {
            return route('ga.dashboard', absolute: $absolute);
        }
        if ($user->isEmployee()) {
            return route('employee.claims.index', absolute: $absolute);
        }
        if ($user->isLocalOperator()) {
            return route('accounting.dashboard', absolute: $absolute);
        }
        if (! $user->isSupplier()) {
            return route($user->role.'.dashboard', absolute: $absolute);
        }

        $context = self::resolve($user);

        return match ($context) {
            self::SCOPE_LOCAL => route('local-supplier.dashboard', absolute: $absolute),
            self::SCOPE_IMPORT => route('supplier.dashboard', absolute: $absolute),
            default => route('supplier-context.index', absolute: $absolute),
        };
    }

    public static function isLocal(User $user): bool
    {
        if (! $user->isSupplier()) {
            return $user->isLocalOperator();
        }

        return self::current($user) === self::SCOPE_LOCAL;
    }

    public static function isImport(User $user): bool
    {
        if (! $user->isSupplier()) {
            return false;
        }

        return self::current($user) === self::SCOPE_IMPORT;
    }

    public static function current(?User $user = null): ?string
    {
        $user ??= auth()->user();

        if (! $user instanceof User || ! $user->isSupplier()) {
            return null;
        }

        if (request()->routeIs('local-supplier.*')) {
            return $user->hasSupplierScope(self::SCOPE_LOCAL) ? self::SCOPE_LOCAL : null;
        }

        if (request()->routeIs('supplier.*')) {
            return $user->hasSupplierScope(self::SCOPE_IMPORT) ? self::SCOPE_IMPORT : null;
        }

        return self::resolve($user);
    }

    public static function resolve(User $user): ?string
    {
        if (! $user->isSupplier()) {
            return null;
        }

        $scopes = $user->supplierScopeValues();

        if (count($scopes) === 1) {
            return $scopes[0];
        }

        if (count($scopes) > 1) {
            $context = session('supplier_context');
            if ($context && in_array($context, $scopes, true)) {
                return $context;
            }
        }

        return null;
    }

    public static function isDualScope(?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user instanceof User || ! $user->isSupplier()) {
            return false;
        }

        return $user->hasSupplierScope(self::SCOPE_IMPORT) && $user->hasSupplierScope(self::SCOPE_LOCAL);
    }

    public static function switchTo(Request $request, string $scope): void
    {
        $user = $request->user();

        abort_unless(
            $user instanceof User
            && $user->is_active
            && $user->isSupplier()
            && in_array($scope, [self::SCOPE_IMPORT, self::SCOPE_LOCAL], true)
            && $user->hasSupplierScope($scope),
            403
        );

        $request->session()->put('supplier_context', $scope);
    }

    public static function label(?string $scope): string
    {
        return match ($scope) {
            self::SCOPE_IMPORT => __('navigation.material_procurement'),
            self::SCOPE_LOCAL => __('navigation.local_supplier'),
            default => '',
        };
    }

    public static function description(?string $scope): string
    {
        return match ($scope) {
            self::SCOPE_IMPORT => __('navigation.portal_descriptions.import'),
            self::SCOPE_LOCAL => __('navigation.portal_descriptions.local'),
            default => '',
        };
    }
}
