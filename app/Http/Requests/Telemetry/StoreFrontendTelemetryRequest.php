<?php

namespace App\Http\Requests\Telemetry;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreFrontendTelemetryRequest extends FormRequest
{
    /** @var list<string> */
    public const ALLOWED_EVENTS = [
        'dashboard_view',
        'dashboard_tab_switch',
        'dashboard_splitter_resize',
        'dashboard_tile_drill',
        'chart_rendered',
        'chart_load_failed',
        'chart_exported',
        'web_vital',
        'client_error',
    ];

    /** @var list<string> */
    public const ALLOWED_METRICS = ['LCP', 'INP', 'CLS', 'FCP', 'TTFB'];

    /** @var list<string> */
    public const ALLOWED_RATINGS = ['good', 'needs-improvement', 'poor', 'unknown'];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'events' => ['required', 'array', 'min:1', 'max:50'],
            'events.*.event' => ['required', 'string', Rule::in(self::ALLOWED_EVENTS)],
            'events.*.ts' => ['nullable', 'integer', 'min:0'],
            'events.*.props' => ['nullable', 'array', 'max:12'],
            'events.*.props.audience' => ['nullable', 'string', 'max:40', 'regex:/^[a-z0-9._-]+$/'],
            'events.*.props.route_key' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9._-]+$/'],
            'events.*.props.surface' => ['nullable', 'string', Rule::in(['flush', 'card'])],
            'events.*.props.tab_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
            'events.*.props.ratio' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'events.*.props.chart_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
            'events.*.props.analytics_kind' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9._-]+$/'],
            'events.*.props.export_format' => ['nullable', 'string', Rule::in(['png', 'csv', 'svg'])],
            'events.*.props.metric' => ['nullable', 'string', Rule::in(self::ALLOWED_METRICS)],
            'events.*.props.value' => ['nullable', 'numeric', 'min:0', 'max:600000'],
            'events.*.props.rating' => ['nullable', 'string', Rule::in(self::ALLOWED_RATINGS)],
            'events.*.props.status' => ['nullable', 'integer', 'min:100', 'max:599'],
            'events.*.props.code' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9._-]+$/'],
        ];
    }
}
