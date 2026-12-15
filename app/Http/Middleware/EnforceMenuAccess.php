<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\MenuAccess\MenuAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server-side route enforcement for Menu Access Management.
 *
 * Runs after auth/session/maintenance guards and before WorkspaceShell wrapping so
 * direct URLs, AJAX/JSON endpoints, and embedded iframes cannot bypass revoked menus.
 * Existing RoleMiddleware, SupplierScopeMiddleware, EnforceSupplierDomain, and Policies
 * remain hard security ceilings.
 */
class EnforceMenuAccess
{
    public function __construct(private readonly MenuAccessService $menuAccess) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        if (! $this->menuAccess->isEnforcementEnabled()) {
            return $next($request);
        }

        $routeName = (string) ($request->route()?->getName() ?? '');
        if ($routeName === '') {
            return $next($request);
        }

        if ($this->menuAccess->canAccessRoute($user, $routeName)) {
            return $next($request);
        }

        $message = __('menu_access.errors.route_forbidden');

        if ($request->expectsJson() || $request->ajax()) {
            $response = response()->json([
                'success' => false,
                'message' => $message,
            ], Response::HTTP_FORBIDDEN);
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }

        abort(Response::HTTP_FORBIDDEN, $message);
    }
}
