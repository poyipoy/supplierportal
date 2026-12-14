<?php

namespace App\Jobs\Concerns;

use App\Support\Queue\RetryBackoff;

/**
 * Exponential backoff with jitter for a job's retries. A job using this trait
 * must not declare a $backoff property: Laravel prefers the property.
 */
trait RetriesWithBackoff
{
    /** @return list<int> */
    public function backoff(): array
    {
        return RetryBackoff::delays(max(0, (int) ($this->tries ?? 1) - 1));
    }
}
