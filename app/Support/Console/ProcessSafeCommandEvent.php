<?php

namespace App\Support\Console;

use App\Models\User;
use App\Support\WorkspaceShell;
use Closure;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Log\Context\Repository as ContextRepository;
use Illuminate\Support\Facades\Facade;
use RuntimeException;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Throwable;

/**
 * Scheduled Artisan command event that transparently falls back to in-process
 * execution when PHP disables proc_open / proc_get_status / proc_close (e.g. cPanel).
 */
class ProcessSafeCommandEvent extends Event
{
    /**
     * @param  array<int|string, mixed>  $artisanParameters
     * @param  \DateTimeZone|string|null  $timezone
     * @param  (Closure(): bool)|null  $canSpawnSubprocessResolver
     */
    public function __construct(
        EventMutex $mutex,
        string $command,
        private readonly string $artisanCommand,
        private readonly array $artisanParameters = [],
        $timezone = null,
        private readonly ?Closure $canSpawnSubprocessResolver = null,
    ) {
        parent::__construct($mutex, $command, $timezone);
    }

    /**
     * Match Symfony Process::__construct() prerequisites for spawning child processes.
     */
    public static function canSpawnSubprocess(): bool
    {
        return function_exists('proc_open')
            && function_exists('proc_get_status')
            && function_exists('proc_close');
    }

    public function usesInProcessExecution(): bool
    {
        return ! $this->canUseSubprocess();
    }

    public function runInBackground()
    {
        if (! $this->canUseSubprocess()) {
            // In-process execution cannot detach a child shell; keep foreground
            // semantics so Event::run() always runs finish() and releases the mutex.
            $this->runInBackground = false;

            return $this;
        }

        return parent::runInBackground();
    }

    public function run(Container $container)
    {
        if (! $this->canUseSubprocess()) {
            $this->runInBackground = false;
        }

        parent::run($container);
    }

    protected function canUseSubprocess(): bool
    {
        if ($this->canSpawnSubprocessResolver !== null) {
            return (bool) ($this->canSpawnSubprocessResolver)();
        }

        return self::canSpawnSubprocess();
    }

    protected function execute($container)
    {
        if ($this->canUseSubprocess()) {
            return parent::execute($container);
        }

        return $this->executeInProcess($container);
    }

    protected function executeInProcess(Container $container): int
    {
        /** @var ConsoleKernel $kernel */
        $kernel = $container->make(ConsoleKernel::class);
        $previousLocale = method_exists($container, 'getLocale') ? $container->getLocale() : null;
        $hasContext = $container->bound(ContextRepository::class);
        $previousContextData = [];
        $previousContextHidden = [];

        if ($hasContext) {
            /** @var ContextRepository $existingContext */
            $existingContext = $container->make(ContextRepository::class);
            $previousContextData = $existingContext->all();
            $previousContextHidden = $existingContext->allHidden();
        }

        [$command, $parameters] = $this->prepareInProcessCall();
        [$output, $stream] = $this->createInProcessOutput();

        try {
            $this->resetPerCommandState($container);
            $this->seedContext($container, $hasContext, $previousContextData, $previousContextHidden);

            return (int) $kernel->call($command, $parameters, $output);
        } catch (Throwable $exception) {
            // Mirror Illuminate\Foundation\Console\Kernel::handle() for subprocesses:
            // report and render the throwable, then return exit code 1 so Event::finish()
            // still runs onFailure* / after callbacks and ScheduleRunCommand marks FAIL.
            if ($container->bound(ExceptionHandler::class)) {
                /** @var ExceptionHandler $handler */
                $handler = $container->make(ExceptionHandler::class);
                $handler->report($exception);
                $handler->renderForConsole($output, $exception);
            }

            return 1;
        } finally {
            if (is_resource($stream)) {
                @fflush($stream);
                fclose($stream);
            }

            $this->resetPerCommandState($container);
            $this->seedContext($container, $hasContext, $previousContextData, $previousContextHidden);

            if (is_string($previousLocale) && $previousLocale !== '' && method_exists($container, 'setLocale')) {
                $container->setLocale($previousLocale);
            }
        }
    }

    /**
     * @return array{0: string, 1: array<int|string, mixed>}
     */
    protected function prepareInProcessCall(): array
    {
        $trimmedCommand = trim($this->artisanCommand);

        if ($this->artisanParameters === []) {
            if (
                ! preg_match('/(?:^|\s)(?:--no-interaction|-n)(?:\s|$)/', $trimmedCommand)
                && ! str_contains($trimmedCommand, ' -- ')
            ) {
                $trimmedCommand .= ' --no-interaction';
            }

            return [$trimmedCommand, []];
        }

        [$commandName, $inlineParameters] = $this->splitCommandAndInlineOptions($trimmedCommand);
        $parameters = $this->normalizeParameters(array_merge($inlineParameters, $this->artisanParameters));

        if (! array_key_exists('--no-interaction', $parameters) && ! array_key_exists('-n', $parameters)) {
            $parameters['--no-interaction'] = true;
        }

        return [$commandName, $parameters];
    }

    /**
     * Split a command string like "model:prune --pretend" into command name + inline option entries
     * so mixed inline options and array $parameters work cleanly with Symfony ArrayInput.
     *
     * @return array{0: string, 1: array<int|string, mixed>}
     */
    protected function splitCommandAndInlineOptions(string $command): array
    {
        $parts = preg_split('/\s+/', $command, 2);

        if (! is_array($parts) || count($parts) < 2) {
            return [$command, []];
        }

        [$commandName, $inlineTail] = $parts;
        preg_match_all('/(?:[^\s"\']+|"[^"]*"|\'[^\']*\')+/', $inlineTail, $matches);

        $stripQuotes = static function (string $value): string {
            if (
                strlen($value) >= 2
                && (($value[0] === '"' && str_ends_with($value, '"')) || ($value[0] === "'" && str_ends_with($value, "'")))
            ) {
                return substr($value, 1, -1);
            }

            return $value;
        };

        $tokens = [];
        foreach ($matches[0] ?? [] as $rawToken) {
            if (str_starts_with($rawToken, '-') && str_contains($rawToken, '=')) {
                [$opt, $val] = explode('=', $rawToken, 2);
                $tokens[] = $opt.'='.$stripQuotes($val);

                continue;
            }

            $tokens[] = $stripQuotes($rawToken);
        }

        $inline = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! str_starts_with($token, '-')) {
                $inline[] = $token;

                continue;
            }

            if (str_contains($token, '=')) {
                $inline[] = $token;

                continue;
            }

            $next = $tokens[$i + 1] ?? null;
            if (is_string($next) && ! str_starts_with($next, '-')) {
                $inline[] = $token.'='.$next;
                $i++;

                continue;
            }

            $inline[] = $token;
        }

        return [$commandName, $inline];
    }

    /**
     * Normalize numeric-key option strings (e.g. ['--health'], ['--hours=2']) into
     * associative ArrayInput entries while preserving array/backslash values verbatim.
     *
     * @param  array<int|string, mixed>  $parameters
     * @return array<int|string, mixed>
     */
    protected function normalizeParameters(array $parameters): array
    {
        $normalized = [];

        foreach ($parameters as $key => $value) {
            if (is_int($key) && is_string($value) && str_starts_with($value, '-')) {
                if (str_contains($value, '=')) {
                    [$optionName, $optionValue] = explode('=', $value, 2);
                    $this->assignOptionValue($normalized, $optionName, $optionValue);
                } else {
                    $normalized[$value] = true;
                }

                continue;
            }

            if (is_string($key) && str_starts_with($key, '-')) {
                $this->assignOptionValue($normalized, $key, $value);

                continue;
            }

            $normalized[$key] = $value;
        }

        return $normalized;
    }

    /**
     * @param  array<int|string, mixed>  $target
     */
    protected function assignOptionValue(array &$target, string $optionName, mixed $value): void
    {
        if (! array_key_exists($optionName, $target)) {
            $target[$optionName] = $value;

            return;
        }

        if (is_array($target[$optionName])) {
            $target[$optionName] = is_array($value)
                ? array_merge($target[$optionName], $value)
                : [...$target[$optionName], $value];

            return;
        }

        if (is_array($value)) {
            $target[$optionName] = [$target[$optionName], ...$value];

            return;
        }

        $target[$optionName] = $value;
    }

    /**
     * @return array{0: OutputInterface, 1: resource|null}
     */
    protected function createInProcessOutput(): array
    {
        if ($this->output === '' || $this->output === $this->getDefaultOutput()) {
            return [new NullOutput, null];
        }

        $mode = $this->shouldAppendOutput ? 'ab' : 'wb';
        $stream = @fopen($this->output, $mode);

        if (! is_resource($stream)) {
            $this->exitCode = 1;

            throw new RuntimeException(sprintf('Unable to open scheduled command output file [%s].', $this->output));
        }

        return [new StreamOutput($stream), $stream];
    }

    protected function resetPerCommandState(Container $container): void
    {
        User::resetSupplierScopeMemos();
        WorkspaceShell::resetCaches();
        Facade::clearResolvedInstance(ContextRepository::class);

        if (method_exists($container, 'forgetScopedInstances')) {
            $container->forgetScopedInstances();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $hidden
     */
    protected function seedContext(Container $container, bool $hasContext, array $data, array $hidden): void
    {
        if (! $hasContext || ($data === [] && $hidden === [])) {
            return;
        }

        /** @var ContextRepository $repository */
        $repository = $container->make(ContextRepository::class);

        if ($data !== []) {
            $repository->add($data);
        }

        if ($hidden !== []) {
            $repository->addHidden($hidden);
        }
    }
}
