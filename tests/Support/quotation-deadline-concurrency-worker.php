<?php

use App\Exceptions\BusinessRuleException;
use App\Exceptions\ProcurementAvailabilityException;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Services\Procurement\QuotationDeadlineService;
use App\Services\Procurement\QuotationSubmissionService;
use App\Services\Procurement\SealedBiddingService;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Concurrency worker: `<submit|extend|open> <prId> <userId> [seenDeadlineTimestamp]`
// The requisition is loaded before the caller's row lock is met, so whatever it
// decides must come from the row it re-reads under that lock.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $mode, $prId, $userId] = $argv;

config([
    'database.connections.mysql.database' => 'adasi_portal_test',
    'database.connections.mysql.url' => null,
    'cache.default' => 'array',
    'queue.default' => 'sync',
    'broadcasting.default' => 'null',
]);
DB::purge('mysql');
if (DB::connection()->getDatabaseName() !== 'adasi_portal_test') {
    exit(3);
}

$user = User::findOrFail((int) $userId);
Auth::login($user);
$pr = PurchaseRequisition::with(['allInvitedSuppliers', 'items.materialMaster'])->findOrFail((int) $prId);

try {
    if ($mode === 'open') {
        app(SealedBiddingService::class)->open($pr, $user);
        echo 'opened';

        return;
    }

    if ($mode === 'extend') {
        app(QuotationDeadlineService::class)->extend(
            $pr, $user, CarbonImmutable::now('UTC')->addDays(5), 'Concurrent extension', (int) $argv[4],
        );
        echo 'extended';

        return;
    }

    $items = $pr->items->map(fn ($item) => [
        'pr_item_id' => $item->id,
        'is_available' => '1',
        'available_qty' => $item->quantity_value,
        'offered_weight_per_unit' => 3,
        'price_per_kg' => '2.5',
    ])->values()->all();
    $payload = [
        'action' => 'submitted',
        'currency' => 'USD',
        'estimated_delivery' => BusinessTime::today()->addDays(14)->toDateString(),
        'payment_terms' => 'TT 30 Days',
        'validity_period' => BusinessTime::today()->addDays(30)->toDateString(),
        'items' => $items,
    ];
    $request = Request::create('/quotations', 'POST', $payload, server: ['HTTP_ACCEPT' => 'application/json']);
    $request->setUserResolver(fn () => $user);
    $request->setLaravelSession(app('session')->driver('array'));
    app()->instance('request', $request);

    app(QuotationSubmissionService::class)->save($request, $pr, $pr->id, $payload, false);
    echo 'submitted';
} catch (ProcurementAvailabilityException $exception) {
    echo $exception->errorCode;
} catch (BusinessRuleException $exception) {
    echo 'refused:'.$exception->getMessage();
} catch (ValidationException $exception) {
    echo 'invalid:'.json_encode($exception->errors());
}
