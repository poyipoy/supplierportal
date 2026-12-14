<?php

namespace App\Support\Queue;

/**
 * Why a queued job stopped. Stored in failed_jobs.failure_kind and in the
 * structured queue log; values are stable machine keys.
 */
enum FailureKind: string
{
    /** Worth retrying: deadlock, lost connection, I/O hiccup, unknown error. */
    case Transient = 'transient';

    /** Retrying repeats the same result: validation, authorization, contract, integrity, code error. */
    case Permanent = 'permanent';

    /** The job ran past its timeout or a previous attempt died mid-run. */
    case Timeout = 'timeout';

    /** The owner cancelled the work; not a failure. */
    case Cancelled = 'cancelled';

    /** A transient error that used up every attempt (failed_jobs only). */
    case Exhausted = 'exhausted';
}
