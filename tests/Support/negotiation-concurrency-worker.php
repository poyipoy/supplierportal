<?php

use App\Exceptions\BusinessRuleViolation;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Services\PrItemAwardService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\Concerns\InteractsWithAuthentication;
use Illuminate\Foundation\Testing\Concerns\MakesHttpRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

// NEG-28 negotiation concurrency worker: `<spec.json>`.
// The spec lists one or more actions run in order by one real database connection:
//   http   {user_id, method, uri, headers, body} through the real HTTP kernel (route, middleware, policy);
//   award  {user_id, pr_id, selections} through PrItemAwardService::awardBatch();
//   expire {} through `negotiations:expire-due`;
//   poll   {user_id, uri, after_id, expect, timeout} cursor reader of conversations.messages.latest.
// With `hold`, the first committing transaction that took a row lock writes `<sync_dir>/<tag>.held`
// and waits for `<sync_dir>/<tag>.release` before its COMMIT, so a contender is proven to queue on
// the same row locks (deterministic interleaving instead of a timing race). `hold_before: <table>`
// parks earlier, right before the first INSERT into that table.
// Prints one JSON line: {results: [...], locks: [[table...] per transaction], held: bool}.
$timing = ['start' => microtime(true)];
require dirname(__DIR__, 2).'/vendor/autoload.php';
/** @var Application $app */
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$timing['booted'] = microtime(true);

$spec = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
config([
    'database.connections.mysql.database' => 'adasi_portal_test',
    'database.connections.mysql.url' => null,
    'cache.default' => 'array',
    'session.driver' => 'array',
    'broadcasting.default' => 'null',
    'queue.default' => 'database',
    'queue.connections.database.after_commit' => false,
    'negotiation.workspace_enabled' => true,
    'negotiation.counter_offer_enabled' => true,
    'negotiation.realtime_signal_enabled' => false,
]);
DB::purge('mysql');
if (DB::connection()->getDatabaseName() !== 'adasi_portal_test') {
    exit(3);
}
if (isset($spec['now'])) {
    Carbon::setTestNow(Carbon::parse($spec['now']));
    CarbonImmutable::setTestNow(CarbonImmutable::parse($spec['now']));
}

// Row-lock trace: canonical tables of every `for update` statement, grouped per transaction.
$locks = [[]];
$sawLock = false;
$held = false;
$park = function () use ($spec, &$held): void {
    $held = true;
    $dir = $spec['sync_dir'];
    file_put_contents("{$dir}/{$spec['tag']}.held", (string) getmypid());
    $deadline = microtime(true) + 30;
    while (! is_file("{$dir}/{$spec['tag']}.release") && microtime(true) < $deadline) {
        usleep(2000);
    }
};
DB::connection()->beforeExecuting(function (string $sql) use ($spec, $park, &$locks, &$sawLock, &$held, &$timing): void {
    if (stripos($sql, 'for update') !== false && preg_match('/\bfrom\s+`?(\w+)`?/i', $sql, $match) === 1) {
        $locks[array_key_last($locks)][] = $match[1];
        $sawLock = true;
        $timing['first_lock'] ??= microtime(true);
    }
    // `hold_before: <table>` parks after the row locks are taken but before the first INSERT into
    // that table, so another session can act inside the writer's critical section.
    $table = $spec['hold_before'] ?? null;
    if ($table !== null && ! $held && $sawLock && stripos($sql, "insert into `{$table}`") === 0) {
        $park();
    }
});
Event::listen(TransactionCommitting::class, function () use ($spec, $park, &$held, &$sawLock, &$locks): void {
    if (($spec['hold'] ?? false) && ! $held && $sawLock) {
        $park();
    }
    $sawLock = false;
    $locks[] = [];
});

$http = new class($app)
{
    use InteractsWithAuthentication;
    use MakesHttpRequests;

    public function __construct(public Application $app) {}
};

$run = function (array $action) use ($http): array {
    try {
        switch ($action['type']) {
            case 'http':
                $http->flushHeaders();
                $http->actingAs(User::findOrFail($action['user_id']));
                $response = $http->withHeaders($action['headers'] ?? [])
                    ->json($action['method'] ?? 'POST', $action['uri'], $action['body'] ?? []);
                $json = json_decode((string) $response->getContent(), true);

                return [
                    'status' => $response->status(),
                    'code' => is_array($json) ? ($json['code'] ?? null) : null,
                    'replayed' => $response->headers->get('Idempotency-Replayed') === 'true',
                    'message_id' => is_array($json) ? ($json['message_id'] ?? $json['message']['id'] ?? null) : null,
                    'offer_version' => is_array($json) ? ($json['negotiation']['offer_version'] ?? null) : null,
                    'error' => $response->status() >= 500 ? mb_substr((string) $response->getContent(), 0, 2000) : null,
                ];
            case 'award':
                app(PrItemAwardService::class)->awardBatch(
                    PurchaseRequisition::findOrFail($action['pr_id']),
                    array_map('intval', $action['selections']),
                    User::findOrFail($action['user_id']),
                );

                return ['status' => 200, 'code' => null];
            case 'expire':
                $exit = Artisan::call('negotiations:expire-due');

                return ['status' => $exit === 0 ? 200 : 500, 'code' => null, 'output' => trim(Artisan::output())];
            case 'poll':
                $seen = [];
                $cursor = $action['after_id'];
                $deadline = microtime(true) + ($action['timeout'] ?? 25);
                $requests = 0;
                while (count($seen) < $action['expect'] && microtime(true) < $deadline) {
                    $http->flushHeaders();
                    $http->actingAs(User::findOrFail($action['user_id']));
                    $page = $http->getJson($action['uri'].'?after_id='.$cursor.'&limit='.($action['limit'] ?? 5));
                    $requests++;
                    if ($page->status() !== 200) {
                        return ['status' => $page->status(), 'code' => 'poll_failed', 'ids' => $seen];
                    }
                    $messages = $page->json('messages') ?? [];
                    foreach ($messages as $message) {
                        $seen[] = (int) $message['id'];
                        $cursor = (int) $message['id'];
                    }
                    if ($messages === []) {
                        usleep(20000);
                    }
                }

                return ['status' => 200, 'code' => null, 'ids' => $seen, 'requests' => $requests];
        }

        throw new LogicException('Unknown worker action '.$action['type']);
    } catch (QueryException $exception) {
        return ['status' => 500, 'code' => ($exception->errorInfo[0] ?? null) === '40001' ? 'deadlock' : 'query_exception', 'error' => mb_substr($exception->getMessage(), 0, 500)];
    } catch (BusinessRuleViolation|InvalidArgumentException $exception) {
        return ['status' => 422, 'code' => 'refused:'.class_basename($exception), 'error' => mb_substr($exception->getMessage(), 0, 300)];
    }
};

$results = [];
foreach ($spec['actions'] as $action) {
    $results[] = $run($action);
}

echo json_encode([
    'results' => $results,
    'locks' => array_values(array_filter($locks, fn (array $tables): bool => $tables !== [])),
    'held' => $held,
    'timing' => array_map(fn (float $t): float => round($t - $timing['start'], 3), [...$timing, 'end' => microtime(true)]),
], JSON_UNESCAPED_SLASHES).PHP_EOL;
