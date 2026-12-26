<?php

namespace App\Http\Middleware;

use App\Support\Auth\SessionLifecycle;
use App\Support\WorkspaceShell;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Workspace Shell can load a page in a hidden panel while the pointer still rests on its link
 * (resources/js/workspace-preload.js). An iframe cannot send custom headers, so that request is marked
 * `_embed=preload`. The marker is translated here into the two rules that already exist for requests the
 * user has not asked for yet: X-Adasi-Prefetch (no remembered list URL, no record window) and a passive
 * session (SessionLifecycle). Everything after this middleware sees an ordinary `_embed=1` page.
 */
class MarkWorkspacePreload
{
    public const MARKER = 'preload';

    /** Opening these pages does something by itself: a conversation marks its messages as read. */
    private const ONLY_WHEN_OPENED = ['*.conversations.show'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && $request->query(WorkspaceShell::EMBED_QUERY_PARAM) === self::MARKER) {
            if ($request->routeIs(...self::ONLY_WHEN_OPENED)) {
                // Not a workspace page, so the shell loads the real one once the user opens it.
                // Plain text, because the browser would report a refused frame for an HTML answer without a user.
                return response('', headers: ['Content-Type' => 'text/plain']);
            }

            $request->attributes->set(SessionLifecycle::PRELOAD_ATTR, true);
            $request->headers->set('X-Adasi-Prefetch', '1');
            $request->query->set(WorkspaceShell::EMBED_QUERY_PARAM, '1');
            $request->server->set('QUERY_STRING', http_build_query($request->query->all(), '', '&', PHP_QUERY_RFC3986));
        }

        return $next($request);
    }
}
