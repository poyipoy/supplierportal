<?php

namespace Tests\Feature\Procurement;

use App\Models\PrBiddingEvent;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A second PHP process meets the requisition row lock this test holds. It must
 * decide on the deadline it reads after the lock, never on the one it loaded
 * before waiting.
 */
class QuotationDeadlineConcurrencyTest extends TestCase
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

    private function requisition(\DateTimeInterface $deadline): PurchaseRequisition
    {
        $pr = $this->createRequisition([[]], 'submitted');
        $pr->forceFill(['quotation_deadline_at' => $deadline])->save();
        $pr->invitedSuppliers()->attach([$this->supplier->id => ['invited_at' => now()]]);

        return $pr;
    }

    /**
     * Hold the PR row, start the worker, wait until it queues on the lock, run
     * $whileHeld and commit. Returns what the worker printed.
     *
     * @param  list<string|int>  $arguments
     */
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

    public function test_a_submission_waiting_behind_an_extension_sees_the_new_deadline(): void
    {
        $pr = $this->requisition(now()->subHour());

        $result = $this->raceAgainstLock($pr, ['submit', $pr->id, $this->supplier->id], function () use ($pr): void {
            DB::table('purchase_requisitions')->where('id', $pr->id)->update(['quotation_deadline_at' => now()->addDay()]);
        });

        $this->assertSame('submitted', $result);
        $this->assertSame(Quotation::STATUS_SUBMITTED, Quotation::sole()->status);
    }

    public function test_a_submission_that_waits_past_the_deadline_is_refused(): void
    {
        $deadline = now()->addSeconds(8)->startOfSecond();
        $pr = $this->requisition($deadline);

        $result = $this->raceAgainstLock($pr, ['submit', $pr->id, $this->supplier->id], function () use ($deadline): void {
            while (now()->getTimestamp() < $deadline->getTimestamp()) {
                usleep(100000);
            }
        });

        $this->assertSame('deadline_passed', $result);
        $this->assertSame(0, Quotation::count());
    }

    public function test_a_second_extension_from_a_stale_page_is_refused(): void
    {
        $pr = $this->requisition(now()->addDay());
        $seen = $pr->fresh()->quotation_deadline_at->getTimestamp();

        $result = $this->raceAgainstLock($pr, ['extend', $pr->id, $this->purchasing->id, $seen], function () use ($pr): void {
            DB::table('purchase_requisitions')->where('id', $pr->id)->update(['quotation_deadline_at' => now()->addDays(2)]);
        });

        $this->assertSame('refused:'.__('purchasing.deadline.changed_meanwhile'), $result);
        $this->assertSame(0, PrBiddingEvent::count());
    }
}
