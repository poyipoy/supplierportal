<?php

/**
 * Runs local-procurement-import-benchmark.php several times per scenario and checks the
 * load criteria of docs/plans/IMPLEMENTATION-PLAN-BULK-IMPORT-PERFORMANCE-20261217.md §4.6.
 * Reports median and worst run. Test database only: the benchmark refuses any other schema.
 *
 *   php tests/Support/local-procurement-import-load-criteria.php [runs=5] [--quick]
 *
 * --quick uses one run and 3,000/10,500 rows to check the harness itself; its verdict says
 * nothing about capacity. Activation switches are passed through the environment, for example
 * LOCAL_PROCUREMENT_PROJECTED_READER=true. Criteria that need a browser, staging traffic or
 * a killed worker are listed as not automated.
 */
$runs = max(1, (int) ($argv[1] ?? 5));
$quick = in_array('--quick', $argv, true);
if ($quick) {
    $runs = 1;
}
// Both sizes stay above the fast path (2,000 rows), so every file goes through the worker.
[$small, $large] = $quick ? [3000, 10500] : [20000, 70000];
$scenarios = [
    'gr_small' => ['GR', $small, 'shared'],
    'gr_large' => ['GR', $large, 'shared'],
    'gr_csv' => ['GR', $large, 'new', 'csv'],
    'gr_invalid' => ['GR', $large, 'invalid'],
    'po_large' => ['PO', $large, 'shared'],
];
$benchmark = __DIR__.'/local-procurement-import-benchmark.php';
$results = [];
foreach ($scenarios as $name => $scenario) {
    [$kind, $rows, $type] = $scenario;
    $format = $scenario[3] ?? 'xlsx';
    for ($run = 1; $run <= $runs; $run++) {
        fwrite(STDERR, "{$name} run {$run}/{$runs}\n");
        $command = [PHP_BINARY, '-d', 'memory_limit=512M', $benchmark, $kind, (string) $rows, '0', '60', $type, $format];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $start = strrpos($output, "\n{\n");
        $metrics = $start === false ? null : json_decode(substr($output, $start + 1), true);
        $results[$name][] = is_array($metrics) ? $metrics + ['exit' => $exit] : ['exit' => $exit];
    }
}

$values = fn (string $name, string $field) => array_values(array_filter(array_map(fn ($run) => $run[$field] ?? null, $results[$name] ?? []), 'is_numeric'));
$median = function (array $list): ?float {
    if ($list === []) {
        return null;
    }
    sort($list);
    $middle = intdiv(count($list), 2);

    return count($list) % 2 ? (float) $list[$middle] : ($list[$middle - 1] + $list[$middle]) / 2;
};
$worst = fn (array $list) => $list === [] ? null : (float) max($list);
$all = fn (string $field) => array_merge(...array_map(fn ($name) => $values($name, $field), array_keys($scenarios)));
$criteria = [];
$check = function (string $label, ?float $actual, float $limit, string $unit = '') use (&$criteria) {
    $criteria[] = ['criterion' => $label, 'actual' => $actual === null ? null : round($actual, 3).$unit, 'limit' => $limit.$unit,
        'result' => $actual === null ? 'NO DATA' : ($actual <= $limit ? 'PASS' : 'FAIL')];
};
// Files on the fast path are checked inside the request by design; the limit is for files sent to the worker.
$queuedAccept = [];
foreach ($results as $runsOfScenario) {
    foreach ($runsOfScenario as $run) {
        if (($run['preview_deliveries'] ?? []) !== [] && is_numeric($run['accept_cpu_seconds'] ?? null)) {
            $queuedAccept[] = $run['accept_cpu_seconds'];
        }
    }
}
$check('Upload request CPU, worst file sent to the worker', $worst($queuedAccept), 0.5, ' s');
$check("Preview {$large} GR rows, CPU (median)", $median($values('gr_large', 'preview_cpu_seconds')), 25, ' s');
$check("Preview {$large} GR rows, duration (median)", $median($values('gr_large', 'preview_seconds')), 45, ' s');
$check("Save {$large} GR, median", $median($values('gr_large', 'confirm_seconds')), 10, ' s');
$check("Save {$large} GR, worst", $worst($values('gr_large', 'confirm_seconds')), 20, ' s');
$check('Peak PHP memory, worst run', $worst($all('peak_php_mb')), 128, ' MB');
$smallPeak = $median($values('gr_small', 'peak_php_mb'));
$largePeak = $median($values('gr_large', 'peak_php_mb'));
$check('Memory growth small to large file', $smallPeak && $largePeak ? 100 * ($largePeak - $smallPeak) / $smallPeak : null, 20, ' %');
$smallPreview = $median($values('gr_small', 'preview_seconds'));
$largePreview = $median($values('gr_large', 'preview_seconds'));
$check('Preview time ratio large/small (linear = '.round($large / $small, 1).')', $smallPreview && $largePreview ? $largePreview / $smallPreview : null, round(1.2 * $large / $small, 1));
$validCpu = $median($values('gr_large', 'preview_cpu_seconds'));
$invalidCpu = $median($values('gr_invalid', 'preview_cpu_seconds'));
$check('All-invalid file CPU / valid file CPU', $validCpu && $invalidCpu !== null ? $invalidCpu / $validCpu : null, 2);
foreach (['gr_large' => 'created_gr', 'gr_csv' => 'created_gr', 'po_large' => 'created_po'] as $name => $field) {
    $wrong = count(array_filter($results[$name] ?? [], fn ($run) => ($run['final_status'] ?? '') !== 'COMPLETED'
        || ($run[$field] ?? -1) !== ($run['rows'] ?? -2) || ($run['creation_audits'] ?? -1) !== ($run['rows'] ?? -2)));
    $check("Correctness {$name}: runs with missing records or audits", (float) $wrong, 0);
}
$wrongInvalid = count(array_filter($results['gr_invalid'] ?? [], fn ($run) => ($run['final_status'] ?? '') !== 'VALIDATION_FAILED' || ($run['created_gr'] ?? -1) !== 0));
$check('Correctness gr_invalid: runs that saved anything', (float) $wrongInvalid, 0);

echo json_encode([
    'runs_per_scenario' => $runs,
    'quick' => $quick,
    'switches' => ['projected_reader' => getenv('LOCAL_PROCUREMENT_PROJECTED_READER') ?: 'default', 'set_based_commit' => getenv('LOCAL_PROCUREMENT_SET_BASED_COMMIT') ?: 'default'],
    'criteria' => $criteria,
    'not_automated' => [
        'p95 of other pages during an import: staging access log',
        'manual GR on another PO during a save: LocalImportCommitConcurrencyTest',
        'two imports at the same time without deadlock: LocalImportCommitConcurrencyTest and the commit GET_LOCK',
        'worker killed during a save: manual staging check',
    ],
    'medians' => array_map(fn ($name) => ['accept_cpu_seconds' => $median($values($name, 'accept_cpu_seconds')), 'file_bytes' => $median($values($name, 'file_bytes')),
        'preview_seconds' => $median($values($name, 'preview_seconds')),
        'preview_cpu_seconds' => $median($values($name, 'preview_cpu_seconds')), 'confirm_seconds' => $median($values($name, 'confirm_seconds')),
        'peak_php_mb' => $median($values($name, 'peak_php_mb'))], array_combine(array_keys($scenarios), array_keys($scenarios))),
], JSON_PRETTY_PRINT).PHP_EOL;
exit(in_array('FAIL', array_column($criteria, 'result'), true) || in_array('NO DATA', array_column($criteria, 'result'), true) ? 1 : 0);
