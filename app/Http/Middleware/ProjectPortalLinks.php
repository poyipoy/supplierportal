<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\PortalContext;
use App\Support\PortalContextCodec;
use App\Support\PortalLinkHtmlRewriter;
use App\Support\PortalPath;
use App\Support\ServerTabsResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectPortalLinks
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! PortalContextCodec::linkProjectionEnabled()) {
            return $response;
        }

        if ($response->getStatusCode() !== 200 || $response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return $response;
        }

        $isServerTabsFragment = $response instanceof JsonResponse && ServerTabsResponse::wants($request);
        $contentType = strtolower((string) $response->headers->get('Content-Type', ''));
        if (! $isServerTabsFragment && ! str_contains($contentType, 'text/html')) {
            return $response;
        }

        $user = $request->user();
        if (! $user instanceof User || ! $user->is_active) {
            return $response;
        }

        $activeScope = $user->isSupplier() ? (PortalContext::current($user) ?? '__none__') : null;
        $origin = $request->getSchemeAndHttpHost();
        $basePath = PortalPath::baseUrl($request);

        if ($isServerTabsFragment) {
            $data = $response->getData(true);
            if (! is_array($data)) {
                return $response;
            }

            $changed = false;
            foreach (['html', 'nav'] as $fragmentKey) {
                if (is_string($data[$fragmentKey] ?? null) && $data[$fragmentKey] !== '') {
                    $rewritten = PortalLinkHtmlRewriter::rewriteHtml($data[$fragmentKey], $user, $activeScope, $origin, $basePath);
                    if ($rewritten !== $data[$fragmentKey]) {
                        $data[$fragmentKey] = $rewritten;
                        $changed = true;
                    }
                }
            }

            if ($changed) {
                $response->setData($data);
            }

            return $response;
        }

        $content = $response->getContent();
        if (! is_string($content) || $content === '') {
            return $response;
        }

        $rewritten = PortalLinkHtmlRewriter::rewriteHtml($content, $user, $activeScope, $origin, $basePath);
        if ($rewritten !== $content) {
            $response->setContent($rewritten);
        }

        return $response;
    }
}
