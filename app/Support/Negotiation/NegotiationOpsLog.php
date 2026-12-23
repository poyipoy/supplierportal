<?php

namespace App\Support\Negotiation;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NEG-31 operational log lines (JSON, on the existing structured "queue" channel). Only ids,
 * versions, roles, route names and durations are written: never a message body, note, price or
 * request payload. A log failure is swallowed so logging never changes a response or a job.
 */
final class NegotiationOpsLog
{
    public const CHANNEL = 'queue';

    /** @param  array<string, scalar|null>  $context */
    public static function info(string $event, array $context): void
    {
        try {
            Log::channel(self::CHANNEL)->info($event, $context);
        } catch (Throwable) {
            // Logging must never alter the request or job outcome.
        }
    }
}
