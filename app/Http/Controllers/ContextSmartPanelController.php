<?php

namespace App\Http\Controllers;

use App\Services\DocumentChain\DocumentChainResolverService;
use App\Services\RegionalDisplayFormatter;
use App\Services\Timeline\DocumentTimelineService;
use App\Support\PortalPath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContextSmartPanelController extends Controller
{
    /** Panel entity types that have a timeline, mapped to the timeline's document type. */
    private const TIMELINE_TYPES = [
        'import-pr' => 'pr',
        'import-po' => 'po',
        'local-invoice' => 'local-invoice',
    ];

    public function show(
        Request $request,
        string $entityType,
        int|string $hash,
        DocumentChainResolverService $resolver,
    ): JsonResponse {
        $payload = $resolver->resolve($request->user(), $entityType, $hash);
        $payload['timeline_url'] = isset(self::TIMELINE_TYPES[$entityType])
            ? PortalPath::routePath('context-panel.timeline', [$entityType, $request->route()->originalParameter('hash')])
            : null;

        return response()->json($payload);
    }

    public function timeline(
        Request $request,
        string $entityType,
        int|string $hash,
        DocumentChainResolverService $resolver,
        DocumentTimelineService $timeline,
        RegionalDisplayFormatter $formatter,
    ): JsonResponse {
        $document = $resolver->authorizedDocument($request->user(), $entityType, $hash);

        $result = isset(self::TIMELINE_TYPES[$entityType])
            ? $timeline->for(self::TIMELINE_TYPES[$entityType], $document, $request->user())
            : ['entries' => [], 'notices' => []];

        return response()->json([
            'entries' => array_map(fn (array $entry): array => [
                'title' => $entry['title'],
                'reference' => $entry['reference'],
                'status_text' => $entry['status_text'],
                'actor_text' => __('timeline.actor.by', ['actor' => $entry['actor']]),
                'time_text' => $formatter->zonedTimestamp($entry['occurred_at'], 'datetime_comma'),
                'datetime' => $entry['occurred_at']->toIso8601String(),
                'reason' => $entry['reason'] ? __('timeline.reason.label').': '.$entry['reason'] : null,
                'tone' => $entry['tone'],
            ], $result['entries']),
            'notices' => $result['notices'],
            'empty' => __('timeline.empty'),
        ]);
    }
}
