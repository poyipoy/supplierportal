<?php

namespace App\Exceptions\Queue;

use RuntimeException;

/**
 * Stops a cancelled export's chunk chain. Recorded in failed_jobs with
 * failure_kind "cancelled" so it is never counted, alerted on or replayed.
 */
final class ExportCancelled extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Export cancelled.');
    }
}
