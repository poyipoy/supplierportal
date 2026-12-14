<?php

namespace Tests\Feature\Queue;

use App\Contracts\Queue\IdentifiesQueueEntity;
use App\Exports\RequisitionsExport;
use App\Jobs\Concerns\RetriesWithBackoff;
use App\Jobs\FinalizeExportJob;
use App\Jobs\Middleware\ClassifyJobFailure;
use App\Jobs\Middleware\TrackExportChunkProgress;
use App\Jobs\ProcessExportJob;
use App\Listeners\LogQueueJobLifecycle;
use App\Models\ExportJob;
use App\Models\User;
use App\Queue\ClassifyingFailedJobProvider;
use App\Support\ExportDispatcher;
use App\Support\Queue\QueuePayloadMeta;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Files\TemporaryFile;
use Maatwebsite\Excel\Jobs\AppendDataToSheet;
use Mockery;
use PDOException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\TestCase;

class QueueReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
        $this->owner = User::factory()->create(['role' => 'purchasing']);
        FlakyDeadlockJob::$attempts = 0;
    }

    public function test_a_permanent_error_fails_once_with_metadata_and_the_original_message(): void
    {
        $record = $this->exportRecord(['export_class' => 'App\\Exports\\DoesNotExist']);
        ProcessExportJob::dispatch((int) $record->getKey())->onQueue('exports');

        $this->work('exports');

        $this->assertSame(0, DB::table('jobs')->where('queue', 'exports')->count(), 'A permanent failure must not be released for a retry.');
        $failed = DB::table('failed_jobs')->sole();
        $this->assertSame('permanent', $failed->failure_kind);
        $this->assertSame('contract', $failed->failure_reason);
        $this->assertSame(ProcessExportJob::class, $failed->job_class);
        $this->assertSame(IdentifiesQueueEntity::EXPORT_JOB, $failed->entity_type);
        $this->assertSame((int) $record->getKey(), (int) $failed->entity_id);
        $this->assertSame(64, strlen((string) $failed->fingerprint));
        $this->assertSame(0, (int) $failed->replay_count);

        $record->refresh();
        $this->assertSame(ExportJob::STATUS_FAILED, $record->status);
        // ExportDownloadController::safeFailureMessage() maps this text by substring.
        $this->assertSame('Unsupported export class.', $record->error_message);
    }

    public function test_a_transient_error_is_released_with_exponential_backoff_then_succeeds(): void
    {
        FlakyDeadlockJob::dispatch()->onQueue('default');

        $this->work('default');

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $job = DB::table('jobs')->sole();
        $this->assertSame(1, (int) $job->attempts);
        $delay = (int) $job->available_at - now()->getTimestamp();
        $this->assertGreaterThanOrEqual(22, $delay, 'First retry waits about base_seconds (30s, -20% jitter).');
        $this->assertLessThanOrEqual(37, $delay, 'First retry waits about base_seconds (30s, +20% jitter).');

        DB::table('jobs')->update(['available_at' => now()->getTimestamp()]);
        $this->work('default');

        $this->assertSame(2, FlakyDeadlockJob::$attempts);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_failing_finalize_job_marks_the_export_failed_and_frees_the_concurrency_slot(): void
    {
        config(['exports.max_concurrent_per_user' => 1]);
        $record = $this->exportRecord(['status' => ExportJob::STATUS_PROCESSING]);

        (new FinalizeExportJob((int) $record->getKey()))->failed(new RuntimeException('The export file could not be stored.'));

        $this->assertSame(ExportJob::STATUS_FAILED, $record->fresh()->status);
        $this->actingAs($this->owner);
        $next = ExportDispatcher::dispatch('Next', RequisitionsExport::class, [null, null, null], 'next.xlsx');
        $this->assertSame(ExportJob::STATUS_QUEUED, $next->status, 'The failed export must not keep holding the slot.');
    }

    public function test_payloads_carry_fail_on_timeout_backoff_and_entity_metadata(): void
    {
        $record = $this->exportRecord(['status' => ExportJob::STATUS_PROCESSING]);
        FinalizeExportJob::dispatch((int) $record->getKey())->onQueue('exports');

        $payload = json_decode((string) DB::table('jobs')->value('payload'), true);

        $this->assertTrue($payload['failOnTimeout']);
        $this->assertSame(3, $payload['maxTries']);
        $this->assertCount(2, explode(',', (string) $payload['backoff']));
        $meta = QueuePayloadMeta::read($payload);
        $this->assertSame(IdentifiesQueueEntity::EXPORT_JOB, $meta['entity_type']);
        $this->assertSame((int) $record->getKey(), $meta['entity_id']);
        $this->assertSame('export_job:'.$record->getKey().':FinalizeExportJob', $meta['idempotency_key']);
    }

    public function test_payload_metadata_never_breaks_a_dispatch(): void
    {
        $broken = new class
        {
            public function queueEntity(): array
            {
                throw new RuntimeException('broken entity');
            }
        };

        $this->assertSame([], QueuePayloadMeta::forPayload(['data' => ['command' => $broken]]));
        $this->assertSame([], QueuePayloadMeta::forPayload(['data' => ['command' => 'not an object']]));
    }

    public function test_a_redelivered_chunk_with_a_recorded_stable_key_is_not_written_again(): void
    {
        $record = $this->exportRecord(['status' => ExportJob::STATUS_PROCESSING, 'total_rows' => 10]);
        $chunk = new AppendDataToSheet(new RequisitionsExport(null, null, null), Mockery::mock(TemporaryFile::class), 'Xlsx', 0, [['a'], ['b']]);
        $chunk->job = new class
        {
            public function uuid(): string
            {
                return 'delivery-uuid-1';
            }
        };
        $middleware = new TrackExportChunkProgress((int) $record->getKey());

        $writes = 0;
        $middleware->handle($chunk, function () use (&$writes): void {
            $writes++;
        });
        $middleware->handle($chunk, function () use (&$writes): void {
            $writes++;
        });

        $this->assertSame(1, $writes, 'The second delivery of the same chunk must be skipped.');
        $this->assertSame(['data:0:delivery-uuid-1'], $record->fresh()->processed_chunks);
        $this->assertSame(2, (int) $record->fresh()->processed_rows);
    }

    public function test_a_failure_inside_the_failer_decorator_keeps_the_failed_row(): void
    {
        $inner = Mockery::mock(FailedJobProviderInterface::class);
        $inner->shouldReceive('log')->once()->andReturn('decorator-test');
        // A table without the metadata columns makes the annotation update fail.
        $decorator = new ClassifyingFailedJobProvider($inner, app('db'), null, 'table_that_does_not_exist');

        $uuid = $decorator->log('database', 'default', json_encode(['uuid' => 'decorator-test', 'displayName' => 'X']), new RuntimeException('boom'));

        $this->assertSame('decorator-test', $uuid);
    }

    public function test_the_failer_is_decorated_and_prunes_old_rows(): void
    {
        $this->assertInstanceOf(ClassifyingFailedJobProvider::class, app('queue.failer'));
        DB::table('failed_jobs')->insert([
            ['uuid' => 'old', 'connection' => 'database', 'queue' => 'exports', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subDays(20)],
            ['uuid' => 'new', 'connection' => 'database', 'queue' => 'exports', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subDays(2)],
        ]);

        Artisan::call('queue:prune-failed', ['--hours' => 336]);

        $this->assertSame(['new'], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    public function test_failure_logs_are_structured_and_never_contain_sql(): void
    {
        $channel = Mockery::spy(LoggerInterface::class);
        Log::shouldReceive('channel')->with('queue')->andReturn($channel);

        $job = Mockery::mock(Job::class);
        $job->allows([
            'uuid' => 'u-1', 'resolveName' => 'App\\Jobs\\ProcessExportJob', 'getQueue' => 'exports',
            'payload' => ['uuid' => 'u-1', 'adasi' => ['entity_type' => 'export_job', 'entity_id' => 7]],
        ]);
        $pdo = new PDOException('SQLSTATE[23000]: Duplicate entry');
        $pdo->errorInfo = ['23000', 1062, "Duplicate entry 'SECRET' for key 'x'"];

        (new LogQueueJobLifecycle)->handleFailed(new JobFailed('database', $job, new QueryException('mysql', "insert into t values ('SECRET')", [], $pdo)));

        $channel->shouldHaveReceived('log')->withArgs(function (string $level, string $message, array $context): bool {
            $encoded = (string) json_encode($context);

            return $level === 'error' && $message === 'queue.job_failed'
                && $context['failure_kind'] === 'permanent'
                && $context['meta']['entity_id'] === 7
                && $context['exception_message'] === null
                && ! str_contains($encoded, 'SECRET')
                && ! str_contains($encoded, 'insert into');
        })->once();
    }

    private function exportRecord(array $attributes = []): ExportJob
    {
        return ExportJob::create(array_merge([
            'user_id' => $this->owner->id,
            'label' => 'Reliability export',
            'export_class' => RequisitionsExport::class,
            'export_args' => [null, null, null],
            'file_name' => 'reliability.xlsx',
            'disk' => 'private',
            'status' => ExportJob::STATUS_QUEUED,
        ], $attributes));
    }

    private function work(string $queue): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => $queue, '--once' => true, '--sleep' => 0]);
    }
}

/**
 * Throws a MySQL deadlock on its first attempt only.
 */
class FlakyDeadlockJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesWithBackoff;

    public static int $attempts = 0;

    public int $tries = 3;

    /** @return list<object> */
    public function middleware(): array
    {
        return [new ClassifyJobFailure];
    }

    public function handle(): void
    {
        self::$attempts++;

        if (self::$attempts === 1) {
            $pdo = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
            $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

            throw new QueryException('mysql', 'update t set x = 1', [], $pdo);
        }
    }
}
