<?php

namespace App\Http\Controllers\Telemetry;

use App\Http\Controllers\Controller;
use App\Http\Requests\Telemetry\StoreFrontendTelemetryRequest;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class FrontendTelemetryController extends Controller
{
    /**
     * Ingest privacy-safe batched dashboard telemetry and field Core Web Vitals.
     * Drops silently with 204 when disabled so browsers never see failed beacons.
     */
    public function store(StoreFrontendTelemetryRequest $request): Response
    {
        if (! config('observability.frontend_telemetry_enabled', false)) {
            return response()->noContent();
        }

        $validated = $request->validated();
        $channel = (string) config('observability.channel', 'frontend_vitals');
        $role = (string) ($request->user()?->role ?? 'unknown');

        $allowedPropKeys = [
            'audience',
            'route_key',
            'surface',
            'tab_id',
            'ratio',
            'chart_id',
            'analytics_kind',
            'export_format',
            'metric',
            'value',
            'rating',
            'status',
            'code',
        ];

        foreach ($validated['events'] as $item) {
            $props = is_array($item['props'] ?? null)
                ? array_intersect_key($item['props'], array_flip($allowedPropKeys))
                : [];

            Log::channel($channel)->info('frontend_telemetry', [
                'event' => $item['event'],
                'role' => $role,
                'client_ts' => $item['ts'] ?? null,
                'props' => $props,
            ]);
        }

        return response()->noContent();
    }
}
