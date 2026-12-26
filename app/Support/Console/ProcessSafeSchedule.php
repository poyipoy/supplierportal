<?php

namespace App\Support\Console;

use Closure;
use DateTimeZone;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

/**
 * Drop-in Schedule subclass whose command() events preserve stock command strings,
 * mutex names, and schedule:list output while falling back to in-process Artisan
 * execution when PHP disables proc_open.
 */
class ProcessSafeSchedule extends Schedule
{
    /**
     * @var (Closure(): bool)|null
     */
    protected ?Closure $canSpawnSubprocessResolver;

    /**
     * @param  DateTimeZone|string|null  $timezone
     * @param  (Closure(): bool)|null  $canSpawnSubprocessResolver
     */
    public function __construct($timezone = null, ?Closure $canSpawnSubprocessResolver = null)
    {
        parent::__construct($timezone);

        $this->canSpawnSubprocessResolver = $canSpawnSubprocessResolver;
    }

    /**
     * Add a new Artisan command event to the schedule.
     *
     * @param  SymfonyCommand|string  $command
     * @param  array<int|string, mixed>  $parameters
     */
    public function command($command, array $parameters = []): Event
    {
        $description = null;

        if ($command instanceof SymfonyCommand) {
            $instance = Container::getInstance()->make(get_class($command));
            $commandName = (string) $instance->getName();
            $description = $instance->getDescription();
        } elseif (is_string($command) && is_subclass_of($command, SymfonyCommand::class)) {
            $instance = Container::getInstance()->make($command);
            $commandName = (string) $instance->getName();
            $description = $instance->getDescription();
        } else {
            $commandName = (string) $command;
        }

        $formattedCommand = Application::formatCommandString($commandName);

        if ($parameters !== []) {
            $formattedCommand .= ' '.$this->compileParameters($parameters);
        }

        $this->events[] = $event = new ProcessSafeCommandEvent(
            $this->eventMutex,
            $formattedCommand,
            $commandName,
            $parameters,
            $this->timezone,
            $this->canSpawnSubprocessResolver,
        );

        if (is_string($description) && $description !== '') {
            $event->description($description);
        }

        $this->mergePendingAttributes($event);

        return $event;
    }
}
