<?php

return [
    'scorecard' => [
        'formula_version' => env('ANALYTICS_SCORECARD_FORMULA_VERSION', 'scorecard-v2.0'),
        'min_pareto_sample' => max(1, (int) env('ANALYTICS_SCORECARD_MIN_PARETO_SAMPLE', 3)),
        'min_whisker_sample' => max(2, (int) env('ANALYTICS_SCORECARD_MIN_WHISKER_SAMPLE', 5)),
        'default_top_n' => max(5, (int) env('ANALYTICS_SCORECARD_DEFAULT_TOP_N', 15)),
        'log_scale_ratio_threshold' => 5.0,
    ],

    'supplier_peer_benchmark' => [
        // External supplier views stay strictly own-data-only until explicitly enabled.
        'enabled' => (bool) env('ANALYTICS_SUPPLIER_PEER_BENCHMARK_ENABLED', false),
        'min_cohort_size' => max(5, (int) env('ANALYTICS_SUPPLIER_PEER_MIN_COHORT', 5)),
    ],

    'cache' => [
        'ttl_internal_seconds' => max(30, (int) env('ANALYTICS_CACHE_TTL_INTERNAL', 180)),
        'ttl_external_seconds' => max(30, (int) env('ANALYTICS_CACHE_TTL_EXTERNAL', 120)),
    ],
];
