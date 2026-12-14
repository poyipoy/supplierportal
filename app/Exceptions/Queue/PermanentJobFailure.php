<?php

namespace App\Exceptions\Queue;

use RuntimeException;
use Throwable;

/**
 * A queued job failure that no retry can fix. ClassifyJobFailure fails the job
 * once (failed_jobs) instead of releasing it back to the queue.
 *
 * The message is always the original message: export failure copy is mapped
 * from it by substring (ExportDownloadController::safeFailureMessage()).
 */
final class PermanentJobFailure extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'contract', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function wrap(Throwable $cause, string $reason): self
    {
        return $cause instanceof self ? $cause : new self($cause->getMessage(), $reason, $cause);
    }
}
