<?php

namespace App\Support\Analytics;

use App\Support\BusinessTime;

final class ChartPayload
{
    public const SCHEMA_VERSION = '1.0';

    /**
     * Build a canonical analytics JSON payload stamped with WIB generation time.
     *
     * @param  array<string,mixed>  $meta
     * @param  array<string,mixed>  $data
     * @param  list<array{code:string,message:string}>  $warnings
     * @return array<string,mixed>
     */
    public static function make(
        string $chartId,
        string $title,
        array $meta,
        array $data,
        array $warnings = [],
    ): array {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'chart_id' => $chartId,
            'title' => $title,
            'meta' => array_merge([
                'chart_id' => $chartId,
                'title' => $title,
                'generated_at' => BusinessTime::now()->toIso8601String(),
                'timezone' => BusinessTime::tz(),
            ], $meta),
            'data' => $data,
            'warnings' => array_values($warnings),
        ];
    }
}
