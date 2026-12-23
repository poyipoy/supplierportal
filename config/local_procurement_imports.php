<?php

return [
    'max_rows' => 70000,
    'fast_path_max_rows' => (int) env('LOCAL_PROCUREMENT_FAST_PATH_MAX_ROWS', 2000),
    'fast_path_commit_max_records' => (int) env('LOCAL_PROCUREMENT_FAST_PATH_COMMIT_MAX_RECORDS', 1500),
    'max_file_kib' => 10240,
    // 70,000 GR rows are about 17 MB as CSV and 6 MB as XLSX.
    'max_csv_file_kib' => 25600,
    // Files above these sizes cannot fit the fast path. They are not probed in the web
    // request, and a large XLSX gets its full content inspection from the queue worker.
    'large_file' => [
        // About 0.5 MiB expanded per 1,000 GR rows, so 2 MiB is twice the fast path. Below it the
        // request inspects the content itself; measured 0.56 s CPU at 5.6 MiB (17 Dec 2026).
        'expanded_xlsx_bytes' => 2 * 1024 * 1024,
        'bytes' => 2 * 1024 * 1024,
    ],
    'max_expanded_bytes' => 512 * 1024 * 1024,
    'max_zip_entries' => 1000,
    'batch_size' => 500,
    'page_size' => 100,
    'active_per_user' => 2,
    'preview_hours' => 24,
    'retention_days' => max(1, (int) env('LOCAL_IMPORT_RETENTION_DAYS', 3)),
    'queue' => 'imports',
    'timeout_seconds' => 300,
    'commit_seconds' => 60,
    // Two commits of the same kind run one after the other. The web request waits briefly
    // and then leaves the save to the queue; the worker waits for a whole commit budget.
    'commit_lock_wait_seconds' => ['web' => 2, 'worker' => 75],
    // Switches for docs/guides/LOCAL-PROCUREMENT-IMPORTS.md, "Activation switches". Turn them on one by one.
    'commit_read_committed' => (bool) env('LOCAL_PROCUREMENT_COMMIT_READ_COMMITTED', true),
    'projected_reader' => (bool) env('LOCAL_PROCUREMENT_PROJECTED_READER', false),
    'set_based_commit' => (bool) env('LOCAL_PROCUREMENT_SET_BASED_COMMIT', false),
    'set_based_window' => 5000,
    // New uploads and rechecks that need the worker are refused while this much import work
    // is unfinished in the queue, portal-wide. 0 turns the limit off.
    'max_queue_work' => (int) env('LOCAL_PROCUREMENT_MAX_QUEUE_WORK', 10),
    // First thresholds for the admin import health panel (docs/plans/...BULK-IMPORT-PERFORMANCE §4.4).
    // Starting values from a laptop: tune them after a staging baseline.
    'health' => [
        'queue_depth' => 5,
        'queue_age_seconds' => 300,
        'cpu_percent' => 90,
        'cpu_seconds' => 120,
        'peak_mb' => 256,
        'rows_per_second' => 1000,
        'slow_rows_min' => 20000,
        'commit_seconds' => 30,
    ],
];
