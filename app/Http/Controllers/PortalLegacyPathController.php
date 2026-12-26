<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnforceRegistrationGeoAccess;
use App\Services\Geo\RegistrationGeoGate;
use App\Support\PortalPath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

class PortalLegacyPathController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless(in_array($request->method(), ['GET', 'HEAD'], true), 404);
        $path = $request->getPathInfo();
        $stripped = PortalPath::strip($path);
        $candidates = PortalPath::enabled() ? [PortalPath::path($path), PortalPath::path($stripped)] : [$stripped];
        foreach (array_unique($candidates) as $target) {
            if ($target === $path || ! str_starts_with($target, '/') || str_starts_with($target, '//')
                || preg_match('/[\x00-\x20\x7f\\\\]/', rawurldecode($target))) {
                continue;
            }
            $matched = self::matchRouteWithoutBinding(Request::create($target, $request->method()));
            if ($matched === null || self::isHiddenByGeoGate($matched, $request)) {
                continue;
            }
            $query = $request->server->get('QUERY_STRING', '');

            return new RedirectResponse(
                PortalPath::httpPath($target, $request).($query !== '' ? '?'.$query : ''),
                301,
                [
                    'Cache-Control' => 'no-store, private',
                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
        }

        $allowed = self::allowedMethods($request);
        if ($allowed !== []) {
            throw new MethodNotAllowedHttpException($allowed);
        }
        abort(404);
    }

    public function options(Request $request): Response
    {
        $allowed = self::allowedMethods($request);
        abort_if($allowed === [], 404);

        return response('', 200, [
            'Allow' => implode(',', $allowed),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Match only real endpoints, so compatibility fallbacks cannot invent supported verbs. */
    public static function allowedMethods(Request $request): array
    {
        $allowed = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! $route->isFallback && $route->matches($request, false) && ! self::isHiddenByGeoGate($route, $request)) {
                $allowed = array_merge($allowed, $route->methods());
            }
        }

        return array_values(array_intersect(Router::$verbs, $allowed));
    }

    private static function matchRouteWithoutBinding(Request $synthetic): ?RoutingRoute
    {
        foreach (Route::getRoutes()->getRoutesByMethod()[$synthetic->getMethod()] ?? [] as $route) {
            if (! $route->isFallback && $route->matches($synthetic, true)) {
                return $route;
            }
        }

        return null;
    }

    /**
     * Prevent legacy redirects, OPTIONS probes, and 405 responses from revealing
     * geo-restricted public registration/tracking routes to disallowed callers.
     */
    private static function isHiddenByGeoGate(RoutingRoute $route, Request $request): bool
    {
        $middlewares = $route->gatherMiddleware();
        if (! in_array('registration.geo', $middlewares, true)
            && ! in_array(EnforceRegistrationGeoAccess::class, $middlewares, true)) {
            return false;
        }

        return ! app(RegistrationGeoGate::class)->allowsRequest($request);
    }
}
