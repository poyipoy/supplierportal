<?php

namespace App\Http\Middleware;

use App\Services\Geo\RegistrationGeoGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceRegistrationGeoAccess
{
    public function __construct(
        private readonly RegistrationGeoGate $gate,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->gate->allowsRequest($request)) {
            abort(404);
        }

        return $next($request);
    }
}
