<?php

namespace Tests\Feature\Queue;

use App\Exports\RequisitionsExport;
use App\Jobs\ProcessExportJob;
use App\Models\ExportJob;
use App\Models\User;
use App\Support\Queue\QueuePayloadMeta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class DlqCommandsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
        $this->owner = User::factory()->create(['role' => 'purchasing']);
    }

    public function test_execute_requires_reason_operator_and_a_selection(): void
    {
        $this->assertSame(2, Artisan::call('dlq:replay', ['--execute' => true, '--class' => 'X']));
        $this->assertSame(2, Artisan::call('dlq:replay', ['--execute' => true, '--reason' => 'r', '--operator' => 'o']));
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $uuid = $this->failExport($this->export(ExportJob::STATUS_QUEUED));

        Artisan::call('dlq:replay', ['uuid' => [$uuid]]);

        $this->assertStringContainsString('would_replay', Artisan::output());
        $this->assertNull(DB::table('failed_jobs')->where('uuid', $uuid)->value('replayed_at'));
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_raw_replay_pushes_once_with_a_new_uuid_and_cannot_repeat(): void
    {
        $uuid = $this->failExport($this->export(ExportJob::STATUS_QUEUED));

        $this->replay([$uuid]);
        $this->replay([$uuid]);

        $job = DB::table('jobs')->where('queue', 'exports')->sole();
        $payload = json_decode((string) $job->payload, true);
        $this->assertNotSame($uuid, $payload['uuid'], 'A replay needs a new uuid (failed_jobs.uuid is unique).');
        $this->assertSame($uuid, QueuePayloadMeta::read($payload)['replay_of']);
        $this->assertSame(0, (int) $job->attempts);

        $failed = DB::table('failed_jobs')->where('uuid', $uuid)->sole();
        $this->assertNotNull($failed->replayed_at);
        $this->assertSame('job:'.$payload['uuid'], $failed->replayed_as);
        $this->assertSame(1, (int) $failed->replay_count);
    }

    public function test_a_failed_export_is_replayed_as_a_new_export_for_its_owner(): void
    {
        $record = $this->export(ExportJob::STATUS_FAILED);
        $first = $this->failExport($record);
        $second = $this->failExport($record);

        $this->replay([$first, $second]);

        $replay = ExportJob::query()->whereKeyNot($record->getKey())->sole();
        $this->assertSame($this->owner->id, (int) $replay->user_id);
        $this->assertSame(ExportJob::STATUS_QUEUED, $replay->status);
        $this->assertSame(RequisitionsExport::class, $replay->export_class);
        $this->assertSame('export_job:'.$replay->getKey(), DB::table('failed_jobs')->where('uuid', $first)->value('replayed_as'));
        $this->assertSame('covered_by:export_job:'.$replay->getKey(), DB::table('failed_jobs')->where('uuid', $second)->value('replayed_as'), 'One record is replayed once.');
        $this->assertSame(1, DB::table('jobs')->where('queue', 'exports')->count());
    }

    public function test_an_inactive_owner_is_skipped_and_the_row_stays_replayable(): void
    {
        $record = $this->export(ExportJob::STATUS_FAILED);
        $uuid = $this->failExport($record);
        $this->owner->forceFill(['is_active' => false])->save();

        $this->replay([$uuid]);

        $this->assertStringContainsString('skipped', Artisan::output());
        $this->assertSame(1, ExportJob::query()->count());
        $this->assertNull(DB::table('failed_jobs')->where('uuid', $uuid)->value('replayed_at'));
    }

    /**
     * The owner keeps an active account but may no longer reach this export:
     * a Local operator (Import export) or a supplier without the import scope.
     * Replay must refuse, exactly as a rerun from the export center would.
     */
    public function test_an_owner_who_lost_access_to_the_export_domain_is_skipped(): void
    {
        foreach (['finance', 'supplier'] as $role) {
            $record = $this->export(ExportJob::STATUS_FAILED);
            $uuid = $this->failExport($record);
            $this->owner->forceFill(['role' => $role])->save();
            $this->assertFalse($this->owner->fresh()->hasSupplierScope('import'));

            $this->replay([$uuid]);

            $this->assertStringContainsString('skipped', Artisan::output(), $role);
            $this->assertSame(0, ExportJob::query()->where('status', ExportJob::STATUS_QUEUED)->count(), $role);
            $this->assertNull(DB::table('failed_jobs')->where('uuid', $uuid)->value('replayed_at'), $role);
        }
    }

    public function test_completed_cancelled_and_realtime_rows_are_refused(): void
    {
        $completed = $this->failExport($this->export(ExportJob::STATUS_COMPLETED));
        $cancelled = $this->failExport($this->export(ExportJob::STATUS_CANCELLED));
        $broadcast = 'broadcast-row';
        DB::table('failed_jobs')->insert([
            'uuid' => $broadcast, 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['uuid' => $broadcast, 'displayName' => 'App\\Events\\Something', 'data' => []]),
            'exception' => 'x', 'failed_at' => now(), 'job_class' => 'Illuminate\\Broadcasting\\BroadcastEvent', 'failure_kind' => 'exhausted',
        ]);

        $this->replay([$completed, $cancelled, $broadcast]);

        $output = Artisan::output();
        $this->assertStringContainsString('export_completed', $output);
        $this->assertStringContainsString('cancelled_by_user', $output);
        $this->assertStringContainsString('stale_realtime_push', $output);
        $this->assertSame(0, DB::table('failed_jobs')->whereNotNull('replayed_at')->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_inspect_lists_shows_and_counts_without_changing_rows(): void
    {
        $uuid = $this->failExport($this->export(ExportJob::STATUS_FAILED));

        $this->assertSame(0, Artisan::call('dlq:inspect', ['--json' => true]));
        $rows = json_decode(Artisan::output(), true);
        $this->assertSame($uuid, $rows[0]['uuid']);
        $this->assertSame('export', $rows[0]['replay']);

        $this->assertSame(0, Artisan::call('dlq:inspect', ['uuid' => $uuid, '--json' => true]));
        $this->assertSame('export_job', json_decode(Artisan::output(), true)['adasi']['entity_type']);

        $this->assertSame(0, Artisan::call('dlq:inspect', ['--stats' => true, '--json' => true]));
        $this->assertSame(1, json_decode(Artisan::output(), true)['total']);

        $this->assertSame(0, Artisan::call('dlq:inspect', ['--health' => true, '--json' => true]));
        $this->assertNull(DB::table('failed_jobs')->where('uuid', $uuid)->value('replayed_at'));
    }

    private function export(string $status): ExportJob
    {
        return ExportJob::create([
            'user_id' => $this->owner->id,
            'label' => 'DLQ export',
            'export_class' => RequisitionsExport::class,
            'export_args' => [null, null, null],
            'file_name' => 'dlq.xlsx',
            'disk' => 'private',
            'status' => $status,
        ]);
    }

    /**
     * Writes a real ProcessExportJob payload to failed_jobs through queue.failer,
     * the way the worker does.
     */
    private function failExport(ExportJob $record): string
    {
        ProcessExportJob::dispatch((int) $record->getKey())->onQueue('exports');
        $job = DB::table('jobs')->latest('id')->first();
        DB::table('jobs')->where('id', $job->id)->delete();

        return (string) app('queue.failer')->log('database', 'exports', $job->payload, new RuntimeException('Connection reset'));
    }

    private function replay(array $uuids): void
    {
        Artisan::call('dlq:replay', ['uuid' => $uuids, '--execute' => true, '--reason' => 'test', '--operator' => 'tester']);
    }
}
