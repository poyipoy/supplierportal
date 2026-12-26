<?php

namespace Tests\Feature\Procurement;

use App\Models\PrBiddingEvent;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Services\Procurement\SealedBiddingService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Two connections open, or open and extend, the same sealed requisition. Exactly
 * one opening may be recorded, and the one that waits decides on the row it reads
 * after the lock.
 */
class SealedBiddingConcurrencyTest extends TestCase
{
    use DatabaseTruncation;
    use ProcurementFixtures;

    protected $exceptTables = ['local_po_document_capacity'];

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('adasi_portal_test', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $this->truncateTablesForAllConnections();
        parent::tearDown();
    }

    private function sealedRequisition(\DateTimeInterface $deadline): PurchaseRequisition
    {
        $pr = $this->createRequisition([[]], 'submitted');
        $pr->forceFill(['quotation_deadline_at' => $deadline, 'is_sealed' => true])->save();

        return $pr;
    }

    private function secondBuyer(): User
    {
        return User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
    }

    private function raceAgainstLock(PurchaseRequisition $pr, array $arguments, callable $whileHeld): string
    {
        DB::beginTransaction();
        PurchaseRequisition::whereKey($pr->id)->lockForUpdate()->firstOrFail();

        $process = new Process(
            [PHP_BINARY, base_path('tests/Support/quotation-deadline-concurrency-worker.php'), ...array_map('strval', $arguments)],
            base_path(),
            ['APP_ENV' => 'testing'],
        );
        $process->setTimeout(120);
        $process->start();

        $giveUp = microtime(true) + 60;
        $queued = false;
        while (! $queued && $process->isRunning() && microtime(true) < $giveUp) {
            usleep(150000);
            $queued = (int) DB::selectOne("SELECT COUNT(*) AS waits FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'")->waits > 0;
        }
        $this->assertTrue($queued, 'worker never queued on the PR row: '.$process->getOutput().$process->getErrorOutput());

        $whileHeld();
        DB::commit();
        $process->wait();
        $this->assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());

        return trim($process->getOutput());
    }

    public function test_two_buyers_opening_at_once_record_one_opening(): void
    {
        $pr = $this->sealedRequisition(now()->subHour());
        $second = $this->secondBuyer();

        $result = $this->raceAgainstLock($pr, ['open', $pr->id, $second->id], function () use ($pr): void {
            app(SealedBiddingService::class)->open($pr, $this->purchasing);
        });

        $this->assertSame('opened', $result);
        $this->assertSame(1, PrBiddingEvent::where('event', PrBiddingEvent::OFFERS_OPENED)->count());
        $this->assertSame($this->purchasing->id, (int) $pr->fresh()->offers_opened_by);
    }

    public function test_an_opening_that_waits_behind_an_extension_is_refused(): void
    {
        $pr = $this->sealedRequisition(now()->subHour());

        $result = $this->raceAgainstLock($pr, ['open', $pr->id, $this->purchasing->id], function () use ($pr): void {
            DB::table('purchase_requisitions')->where('id', $pr->id)->update(['quotation_deadline_at' => now()->addDays(2)]);
        });

        $this->assertStringStartsWith('refused:', $result);
        $this->assertNull($pr->fresh()->offers_opened_at);
        $this->assertSame(0, PrBiddingEvent::count());
    }

    public function test_an_extension_that_waits_behind_an_opening_is_refused(): void
    {
        $pr = $this->sealedRequisition(now()->subHour());
        $seen = $pr->fresh()->quotation_deadline_at->getTimestamp();

        $result = $this->raceAgainstLock($pr, ['extend', $pr->id, $this->secondBuyer()->id, $seen], function () use ($pr): void {
            app(SealedBiddingService::class)->open($pr, $this->purchasing);
        });

        $this->assertSame('refused:'.__('purchasing.sealed.extend_after_opening'), $result);
        $this->assertSame(1, PrBiddingEvent::count());
    }
}
