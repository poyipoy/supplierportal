<?php

namespace App\Support;

use App\Models\User;
use App\Services\MenuAccess\MenuAccessService;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;

final class PortalSessionAuthorizer
{
    /**
     * Authorize whether an actor can access a named portal route without leaking unauthorized routes.
     *
     * Passing a non-null $activeSupplierScope (used when building UI lookup maps) restricts supplier
     * routes to that active portal scope for dual-scope suppliers.
     */
    public static function canAccess(?User $user, string $routeName, ?string $activeSupplierScope = null): bool
    {
        return self::authorizeRoute($user, $routeName, $activeSupplierScope, allowPasswordConfirm: false);
    }

    /**
     * Authorize whether an actor can access a non-shell resource route via the 302 resource resolver.
     * Routes protected by `password.confirm` are allowed here only because the resolver issues a top-level
     * 302 redirect to the target route, which enforces password confirmation itself.
     */
    public static function canAccessResource(?User $user, string $routeName, ?string $activeSupplierScope = null): bool
    {
        return self::authorizeRoute($user, $routeName, $activeSupplierScope, allowPasswordConfirm: true);
    }

    private static function authorizeRoute(?User $user, string $routeName, ?string $activeSupplierScope, bool $allowPasswordConfirm): bool
    {
        if (! $user instanceof User || ! $user->isAuthenticationEligible()) {
            return false;
        }

        $route = RouteFacade::getRoutes()->getByName($routeName);
        if (! $route instanceof Route) {
            return false;
        }

        $middlewares = $route->gatherMiddleware();

        if (
            in_array('guest', $middlewares, true)
            || in_array('mfa.pending', $middlewares, true)
            || (! $allowPasswordConfirm && self::hasPasswordConfirmMiddleware($middlewares))
        ) {
            return false;
        }

        foreach ($middlewares as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            if (str_starts_with($middleware, 'role:')) {
                $allowedRoles = array_map('trim', explode(',', substr($middleware, 5)));
                if (! in_array($user->role, $allowedRoles, true)) {
                    return false;
                }
            }

            if (str_starts_with($middleware, 'supplier.scope:')) {
                $requiredScope = trim(substr($middleware, 15));
                if (! $user->hasSupplierScope($requiredScope)) {
                    return false;
                }
                if ($activeSupplierScope !== null && $activeSupplierScope !== $requiredScope) {
                    return false;
                }
            }
        }

        if (Str::is('dept-head.approvals.*', $routeName) && ! $user->canAccessDeptHeadApprovals()) {
            return false;
        }

        if (! self::passesSupplierDomainRules($user, $routeName, $activeSupplierScope, allowLocalAttachments: $allowPasswordConfirm)) {
            return false;
        }

        return app(MenuAccessService::class)->canAccessRoute($user, $routeName, $activeSupplierScope);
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

    public static function requiredSupplierScope(string $routeName): ?string
    {
        $route = RouteFacade::getRoutes()->getByName($routeName);
        if (! $route instanceof Route) {
            return null;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'supplier.scope:')) {
                $scope = trim(substr($middleware, 15));

                return $scope !== '' ? $scope : null;
            }
        }

        return null;
    }

    private static function passesSupplierDomainRules(
        User $user,
        string $routeName,
        ?string $activeSupplierScope,
        bool $allowLocalAttachments = false
    ): bool {
        // Mirror EnforceSupplierDomain's explicit attachments.show exception for LocalPurchaseOrder,
        // LocalGoodsReceipt, SupplierOverpaymentRefund, and SupplierAudit (per-attachment authorization
        // is still enforced by EnforceSupplierDomain + AttachmentPolicy on the target route after 302).
        if ($allowLocalAttachments && $routeName === 'attachments.show') {
            if ($user->isEmployee()) {
                return false;
            }
            if ($user->isSupplier()) {
                if ($activeSupplierScope !== null) {
                    return $user->hasSupplierScope($activeSupplierScope);
                }

                return $user->hasSupplierScope(PortalContext::SCOPE_IMPORT)
                    || $user->hasSupplierScope(PortalContext::SCOPE_LOCAL);
            }

            return true;
        }

        if (($user->isLocalOperator() || $user->isGa() || $user->isEmployee()) && Str::is(['attachments.*', 'conversations.*', 'negotiations.*', 'shared.pdf.*'], $routeName)) {
            return false;
        }

        if ($user->isSupplier() && ! $user->hasSupplierScope(PortalContext::SCOPE_IMPORT) && Str::is('exports.*', $routeName)) {
            return false;
        }

        if ($user->isSupplier() && Str::is(['supplier.*', 'attachments.*', 'conversations.*', 'negotiations.*', 'shared.pdf.*'], $routeName)) {
            if (! $user->hasSupplierScope(PortalContext::SCOPE_IMPORT)) {
                return false;
            }
            if ($activeSupplierScope !== null && $activeSupplierScope !== PortalContext::SCOPE_IMPORT) {
                return false;
            }
        }

        return true;
    }
}
