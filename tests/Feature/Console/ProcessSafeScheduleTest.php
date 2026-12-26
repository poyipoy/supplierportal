<?php

namespace Tests\Feature\Console;

use App\Models\AuthAuditLog;
use App\Models\AuthReconnectGrant;
use App\Models\AuthRememberToken;
use App\Support\Console\ProcessSafeCommandEvent;
use App\Support\Console\ProcessSafeSchedule;
use Illuminate\Console\Command;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Context\Repository as ContextRepository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Illuminate\Support\Stringable;
use RuntimeException;
use stdClass;
use Tests\TestCase;

class ProcessSafeScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_application_schedule_is_bound_to_process_safe_schedule_and_lists_cleanly(): void
    {
        $schedule = $this->app->make(Schedule::class);

        $this->assertInstanceOf(ProcessSafeSchedule::class, $schedule);

        $events = $schedule->events();
        $this->assertNotEmpty($events);

        foreach ($events as $event) {
            $this->assertInstanceOf(ProcessSafeCommandEvent::class, $event);
        }

        $this->artisan('schedule:list', ['--no-ansi' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('model:prune')
            ->expectsOutputToContain('geoip:sync')
            ->expectsOutputToContain('maintenance:activate-due')
            ->expectsOutputToContain('po-documents:reconcile')
            ->expectsOutputToContain('dlq:inspect');

        // Long-running background-eligible tasks must appear after fast every-minute/hourly
        // tasks so sequential in-process fallback never stalls quick jobs behind slow ones.
        $commands = array_map(static fn ($event): string => (string) $event->command, $events);
        $indexOf = static function (string $needle) use ($commands): int {
            foreach ($commands as $index => $command) {
                if (str_contains($command, $needle)) {
                    return $index;
                }
            }

            return -1;
        };

        $geoIndex = $indexOf('geoip:sync');
        $workerIndex = $indexOf('queue:work');

        $this->assertGreaterThan(-1, $geoIndex);
        $this->assertGreaterThan(-1, $workerIndex);
        $this->assertGreaterThan($indexOf('maintenance:activate-due'), $geoIndex);
        $this->assertGreaterThan($indexOf('po-documents:reconcile'), $geoIndex);
        $this->assertGreaterThan($indexOf('sla:watchdog'), $geoIndex);
        $this->assertGreaterThan($indexOf('storage:inode-guard --hours=2'), $geoIndex);
        $this->assertGreaterThan($indexOf('dlq:inspect --health'), $geoIndex);
        $this->assertGreaterThan($geoIndex, $workerIndex);
    }

    public function test_in_process_fallback_runs_inline_array_mixed_and_numeric_parameter_commands(): void
    {
        $recorded = [];

        Artisan::command('test:sched-capture {--flag} {--tag=} {--model=*}', function () use (&$recorded): int {
            $recorded[] = [
                'flag' => (bool) $this->option('flag'),
                'tag' => $this->option('tag'),
                'models' => $this->option('model'),
                'interactive' => $this->input->isInteractive(),
            ];

            $this->line('captured:'.$this->option('tag'));

            return Command::SUCCESS;
        });

        $schedule = new ProcessSafeSchedule('UTC', static fn (): bool => false);

        $inlineEvent = $schedule->command('test:sched-capture --tag=alpha')
            ->everyMinute()
            ->withoutOverlapping();

        $arrayEvent = $schedule->command('test:sched-capture', [
            '--tag' => 'beta',
            '--model' => [AuthAuditLog::class],
        ])
            ->everyMinute()
            ->withoutOverlapping();

        $mixedEvent = $schedule->command('test:sched-capture --flag --tag="gamma delta"', [
            '--model' => [AuthRememberToken::class],
        ])
            ->everyMinute()
            ->withoutOverlapping();

        $numericOptionsEvent = $schedule->command('test:sched-capture', [
            '--flag',
            '--tag=epsilon',
        ])
            ->everyMinute()
            ->withoutOverlapping();

        $this->assertInstanceOf(ProcessSafeCommandEvent::class, $inlineEvent);
        $this->assertTrue($inlineEvent->usesInProcessExecution());
        $this->assertStringContainsString('test:sched-capture --tag=alpha', (string) $inlineEvent->command);
        $this->assertStringContainsString('test:sched-capture', (string) $arrayEvent->command);

        $beforeCalled = false;
        $afterCalled = false;
        $inlineEvent->before(static function () use (&$beforeCalled): void {
            $beforeCalled = true;
        })->onSuccess(static function () use (&$afterCalled): void {
            $afterCalled = true;
        });

        foreach ([$inlineEvent, $arrayEvent, $mixedEvent, $numericOptionsEvent] as $event) {
            $event->run($this->app);
            $this->assertSame(0, $event->exitCode);
            $this->assertFalse($event->mutex->exists($event));
        }

        $this->assertTrue($beforeCalled);
        $this->assertTrue($afterCalled);

        $this->assertSame([
            [
                'flag' => false,
                'tag' => 'alpha',
                'models' => [],
                'interactive' => false,
            ],
            [
                'flag' => false,
                'tag' => 'beta',
                'models' => [AuthAuditLog::class],
                'interactive' => false,
            ],
            [
                'flag' => true,
                'tag' => 'gamma delta',
                'models' => [AuthRememberToken::class],
                'interactive' => false,
            ],
            [
                'flag' => true,
                'tag' => 'epsilon',
                'models' => [],
                'interactive' => false,
            ],
        ], $recorded);
    }

    public function test_command_class_string_resolves_name_and_description_for_in_process_execution(): void
    {
        $ran = false;

        $command = new class($ran) extends Command
        {
            protected $signature = 'test:sched-class-cmd';

            protected $description = 'Synthetic scheduled command class';

            public function __construct(private bool &$ranFlag)
            {
                parent::__construct();
            }

            public function handle(): int
            {
                $this->ranFlag = true;

                return self::SUCCESS;
            }
        };

        $this->app->instance($command::class, $command);
        Artisan::registerCommand($command);

        $schedule = new ProcessSafeSchedule('UTC', static fn (): bool => false);
        $event = $schedule->command($command::class)->everyMinute();

        $this->assertSame('Synthetic scheduled command class', $event->description);
        $this->assertStringContainsString('test:sched-class-cmd', (string) $event->command);

        $event->run($this->app);

        $this->assertTrue($ran);
        $this->assertSame(0, $event->exitCode);
    }

    public function test_run_in_background_and_group_attributes_degrade_safely_when_proc_open_unavailable(): void
    {
        $runs = 0;

        Artisan::command('test:sched-bg', function () use (&$runs): int {
            $runs++;

            return Command::SUCCESS;
        });

        $fallbackSchedule = new ProcessSafeSchedule('UTC', static fn (): bool => false);
        $event = $fallbackSchedule->command('test:sched-bg')
            ->everyMinute()
            ->runInBackground()
            ->withoutOverlapping(30);

        $afterRan = false;
        $event->after(static function () use (&$afterRan): void {
            $afterRan = true;
        });

        $this->assertFalse($event->runInBackground);

        // Even if runInBackground is mutated directly, run() must still finish and clear mutex.
        $event->runInBackground = true;
        $event->run($this->app);

        $this->assertSame(1, $runs);
        $this->assertTrue($afterRan);
        $this->assertSame(0, $event->exitCode);
        $this->assertFalse($event->runInBackground);
        $this->assertFalse($event->mutex->exists($event));

        // Schedule::group() / PendingEventAttributes must propagate through ProcessSafeSchedule::command().
        $groupSchedule = new ProcessSafeSchedule('UTC', static fn (): bool => false);
        $groupSchedule->everyMinute()->timezone('Asia/Jakarta')->withoutOverlapping(15)->runInBackground()->group(function (Schedule $grouped): void {
            $grouped->command('test:sched-bg');
        });
        $groupedEvent = $groupSchedule->events()[0];
        $this->assertInstanceOf(ProcessSafeCommandEvent::class, $groupedEvent);
        $this->assertSame('Asia/Jakarta', $groupedEvent->timezone);
        $this->assertTrue($groupedEvent->withoutOverlapping);
        $this->assertFalse($groupedEvent->runInBackground);
        $groupedEvent->run($this->app);
        $this->assertSame(2, $runs);
        $this->assertFalse($groupedEvent->mutex->exists($groupedEvent));

        // When subprocess spawning IS available, runInBackground() stays enabled.
        $subprocessSchedule = new ProcessSafeSchedule('UTC', static fn (): bool => true);
        $subprocessEvent = $subprocessSchedule->command('test:sched-bg')->runInBackground();

        $this->assertTrue($subprocessEvent->runInBackground);
        $this->assertFalse($subprocessEvent->usesInProcessExecution());
    }

    public function test_without_overlapping_skips_execution_when_mutex_is_held(): void
    {
        $runs = 0;

        Artisan::command('test:sched-mutex', function () use (&$runs): int {
            $runs++;

            return Command::SUCCESS;
        });

        $schedule = new ProcessSafeSchedule('UTC', static fn (): bool => false);
        $event = $schedule->command('test:sched-mutex')->everyMinute()->withoutOverlapping();

        $this->assertTrue($event->mutex->create($event));

        try {
            $event->run($this->app);
            $this->assertSame(0, $runs);
        } finally {
            $event->mutex->forget($event);
        }

        $event->run($this->app);
        $this->assertSame(1, $runs);
    }

    public function test_schedule_run_marks_non_zero_and_throwing_commands_failed_runs_on_failure_and_continues(): void
    {
        $executed = [];

        Artisan::command('test:sched-fail-code', function () use (&$executed): int {
            $executed[] = 'fail-code';

            return Command::FAILURE;
        });

        Artisan::command('test:sched-throw', function () use (&$executed): int {
            $executed[] = 'throw';

            throw new RuntimeException('Synthetic scheduled command failure');
        });

        Artisan::command('test:sched-ok', function () use (&$executed): int {
            $executed[] = 'ok';

            return Command::SUCCESS;
        });

        $throwOutputFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'adasi-sched-throw-'.uniqid('', true).'.log';

        try {
            $schedule = new ProcessSafeSchedule('UTC', static fn (): bool => false);
            $failEvent = $schedule->command('test:sched-fail-code')->everyMinute()->withoutOverlapping();
            $throwEvent = $schedule->command('test:sched-throw')
                ->everyMinute()
                ->withoutOverlapping()
                ->sendOutputTo($throwOutputFile);
            $okEvent = $schedule->command('test:sched-ok')->everyMinute()->withoutOverlapping();

            $failHookFired = false;
            $throwHookOutput = null;

            $failEvent->onFailure(static function () use (&$failHookFired): void {
                $failHookFired = true;
            });
            $throwEvent->onFailureWithOutput(static function (Stringable $output) use (&$throwHookOutput): void {
                $throwHookOutput = (string) $output;
            });

            $this->app->instance(Schedule::class, $schedule);

            $failedTasks = [];
            $finishedTasks = [];

            EventFacade::listen(ScheduledTaskFailed::class, static function (ScheduledTaskFailed $event) use (&$failedTasks): void {
                $failedTasks[] = (string) $event->task->command;
            });
            EventFacade::listen(ScheduledTaskFinished::class, static function (ScheduledTaskFinished $event) use (&$finishedTasks): void {
                $finishedTasks[] = (string) $event->task->command;
            });

            $this->artisan('schedule:run')->assertSuccessful();

            $this->assertSame(['fail-code', 'throw', 'ok'], $executed);
            $this->assertTrue($failHookFired);
            $this->assertNotNull($throwHookOutput);
            $this->assertStringContainsString('Synthetic scheduled command failure', $throwHookOutput);
            $this->assertSame(1, $failEvent->exitCode);
            $this->assertSame(1, $throwEvent->exitCode);
            $this->assertSame(0, $okEvent->exitCode);
            $this->assertCount(2, $failedTasks);
            $this->assertCount(3, $finishedTasks);
            $this->assertFalse($failEvent->mutex->exists($failEvent));
            $this->assertFalse($throwEvent->mutex->exists($throwEvent));
            $this->assertFalse($okEvent->mutex->exists($okEvent));
        } finally {
            @unlink($throwOutputFile);
        }
    }

    public function test_in_process_execution_captures_output_files_and_handles_unwritable_output_cleanly(): void
    {
        Artisan::command('test:sched-output {msg}', function (): int {
            $this->line((string) $this->argument('msg'));

            return Command::SUCCESS;
        });

        $tempFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'adasi-sched-test-'.uniqid('', true).'.log';
        $unwritableFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nonexistent-adasi-dir-'.uniqid('', true).DIRECTORY_SEPARATOR.'out.log';

        try {
            $schedule = new ProcessSafeSchedule('UTC', static fn (): bool => false);

            $capturedByCallback = null;
            $first = $schedule->command('test:sched-output first-line')
                ->everyMinute()
                ->sendOutputTo($tempFile)
                ->thenWithOutput(static function (Stringable $output) use (&$capturedByCallback): void {
                    $capturedByCallback = trim((string) $output);
                });

            $first->run($this->app);

            $this->assertSame('first-line', $capturedByCallback);
            $this->assertSame("first-line\n", str_replace("\r\n", "\n", (string) file_get_contents($tempFile)));

            $second = $schedule->command('test:sched-output second-line')
                ->everyMinute()
                ->appendOutputTo($tempFile);

            $second->run($this->app);

            $this->assertSame("first-line\nsecond-line\n", str_replace("\r\n", "\n", (string) file_get_contents($tempFile)));

            $badOutput = $schedule->command('test:sched-output nope')
                ->everyMinute()
                ->withoutOverlapping()
                ->sendOutputTo($unwritableFile);

            try {
                $badOutput->run($this->app);
                $this->fail('Expected RuntimeException for unwritable scheduled output path.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Unable to open scheduled command output file', $exception->getMessage());
            }

            $this->assertSame(1, $badOutput->exitCode);
            $this->assertFalse($badOutput->mutex->exists($badOutput));
        } finally {
            @unlink($tempFile);
        }
    }

    public function test_in_process_execution_isolates_unprimed_context_facade_and_keeps_di_in_sync(): void
    {
        // Simulate fresh production schedule:run where Context:: facade has NOT been resolved yet.
        Facade::clearResolvedInstance(ContextRepository::class);
        $this->app->forgetScopedInstances();

        $diParityInsideFirst = null;
        $seenInSecond = [];

        Artisan::command('test:sched-unprimed-first', function () use (&$diParityInsideFirst): int {
            Context::add('child_key', 'from-first');
            Context::addHidden('child_secret', 'hidden-from-first');

            $diRepo = $this->laravel->make(ContextRepository::class);
            $diParityInsideFirst = [
                'same_key' => $diRepo->get('child_key'),
                'same_hidden' => $diRepo->getHidden('child_secret'),
            ];

            return Command::SUCCESS;
        });

        Artisan::command('test:sched-unprimed-second', function () use (&$seenInSecond): int {
            $diRepo = $this->laravel->make(ContextRepository::class);
            $seenInSecond = [
                'facade_key' => Context::has('child_key'),
                'facade_hidden' => Context::hasHidden('child_secret'),
                'di_key' => $diRepo->has('child_key'),
                'di_hidden' => $diRepo->hasHidden('child_secret'),
            ];

            return Command::SUCCESS;
        });

        $schedule = new ProcessSafeSchedule('UTC', static fn (): bool => false);
        $first = $schedule->command('test:sched-unprimed-first')->everyMinute();
        $second = $schedule->command('test:sched-unprimed-second')->everyMinute();

        $first->run($this->app);
        $second->run($this->app);

        $this->assertSame([
            'same_key' => 'from-first',
            'same_hidden' => 'hidden-from-first',
        ], $diParityInsideFirst);

        $this->assertSame([
            'facade_key' => false,
            'facade_hidden' => false,
            'di_key' => false,
            'di_hidden' => false,
        ], $seenInSecond);
    }

    public function test_in_process_execution_isolates_locale_primed_context_and_scoped_instances_between_commands(): void
    {
        $this->app->scoped('test.sched.scoped', static fn (): stdClass => (object) ['id' => uniqid('scoped-', true)]);

        $seenScopedIds = [];
        $seenInFirst = [];
        $seenInSecond = [];

        Artisan::command('test:sched-polluter', function () use (&$seenScopedIds, &$seenInFirst): int {
            $this->laravel->setLocale('id');
            Context::add('leaked_key', 'from-first');
            Context::addHidden('leaked_hidden', 'secret-from-first');

            $diRepo = $this->laravel->make(ContextRepository::class);
            $seenInFirst = [
                'parent_from_di' => $diRepo->get('parent_key'),
                'child_from_di' => $diRepo->get('leaked_key'),
            ];
            $seenScopedIds[] = $this->laravel->make('test.sched.scoped')->id;

            return Command::SUCCESS;
        });

        Artisan::command('test:sched-clean-reader', function () use (&$seenScopedIds, &$seenInSecond): int {
            $diRepo = $this->laravel->make(ContextRepository::class);
            $seenInSecond = [
                'locale' => $this->laravel->getLocale(),
                'has_leaked_key' => Context::has('leaked_key'),
                'has_leaked_hidden' => Context::hasHidden('leaked_hidden'),
                'di_has_leaked_key' => $diRepo->has('leaked_key'),
                'parent_key' => Context::get('parent_key'),
                'parent_hidden' => Context::getHidden('parent_hidden'),
                'di_parent_key' => $diRepo->get('parent_key'),
            ];
            $seenScopedIds[] = $this->laravel->make('test.sched.scoped')->id;

            return Command::SUCCESS;
        });

        $originalLocale = $this->app->getLocale();
        Context::flush();
        Context::add('parent_key', 'keep-me');
        Context::addHidden('parent_hidden', 'keep-hidden');

        try {
            $schedule = new ProcessSafeSchedule('UTC', static fn (): bool => false);
            $first = $schedule->command('test:sched-polluter')->everyMinute();
            $second = $schedule->command('test:sched-clean-reader')->everyMinute();

            $first->run($this->app);
            $second->run($this->app);

            $this->assertSame([
                'parent_from_di' => 'keep-me',
                'child_from_di' => 'from-first',
            ], $seenInFirst);

            $this->assertSame($originalLocale, $this->app->getLocale());
            $this->assertSame([
                'locale' => $originalLocale,
                'has_leaked_key' => false,
                'has_leaked_hidden' => false,
                'di_has_leaked_key' => false,
                'parent_key' => 'keep-me',
                'parent_hidden' => 'keep-hidden',
                'di_parent_key' => 'keep-me',
            ], $seenInSecond);
            $this->assertCount(2, $seenScopedIds);
            $this->assertNotSame($seenScopedIds[0], $seenScopedIds[1]);
        } finally {
            $this->app->setLocale($originalLocale);
            Context::flush();
        }
    }

    public function test_registered_routes_console_model_prune_entries_execute_cleanly_in_process(): void
    {
        $originalSchedule = $this->app->make(Schedule::class);
        $inProcessSchedule = new ProcessSafeSchedule(config('app.timezone'), static fn (): bool => false);
        ScheduleFacade::swap($inProcessSchedule);

        try {
            require base_path('routes/console.php');

            $pruneEvents = array_values(array_filter(
                $inProcessSchedule->events(),
                static fn ($event): bool => str_contains((string) $event->command, 'model:prune'),
            ));

            $this->assertCount(3, $pruneEvents);

            $expectedModels = [
                AuthAuditLog::class,
                AuthRememberToken::class,
                AuthReconnectGrant::class,
            ];

            foreach ($pruneEvents as $index => $event) {
                $this->assertInstanceOf(ProcessSafeCommandEvent::class, $event);
                $this->assertStringContainsString($expectedModels[$index], (string) $event->command);

                $event->run($this->app);

                $this->assertSame(0, $event->exitCode, "In-process model:prune failed for {$expectedModels[$index]}");
                $this->assertFalse($event->mutex->exists($event));
            }
        } finally {
            ScheduleFacade::swap($originalSchedule);
        }
    }

    public function test_schedule_cache_store_config_is_wired_into_process_safe_schedule(): void
    {
        config(['cache.schedule_store' => 'array']);
        $this->app->forgetInstance(Schedule::class);
        Facade::clearResolvedInstance(Schedule::class);

        $schedule = $this->app->make(Schedule::class);
        $event = $schedule->command('inspire');

        $this->assertInstanceOf(ProcessSafeSchedule::class, $schedule);
        $this->assertInstanceOf(CacheEventMutex::class, $event->mutex);
        $this->assertSame('array', $event->mutex->store);
    }
}
