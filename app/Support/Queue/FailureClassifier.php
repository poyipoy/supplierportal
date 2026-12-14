<?php

namespace App\Support\Queue;

use App\Exceptions\BusinessRuleViolation;
use App\Exceptions\ImportBudgetExceeded;
use App\Exceptions\Queue\ExportCancelled;
use App\Exceptions\Queue\PermanentJobFailure;
use Error;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The single source of the queue failure rules: which errors are worth a
 * retry (transient) and which fail the job at once (permanent).
 *
 * Unknown errors are transient: they still end in failed_jobs after the job's
 * bounded attempts, recorded as "exhausted".
 */
final class FailureClassifier
{
    use DetectsConcurrencyErrors, DetectsLostConnections;

    /** MySQL/MariaDB driver codes that no retry can fix. */
    private const PERMANENT_DRIVER_CODES = [
        1048, // column cannot be null
        1054, // unknown column
        1062, // duplicate entry
        1064, // syntax error
        1146, // table does not exist
        1264, // value out of range
        1366, // incorrect value
        1406, // data too long
        1451, // foreign key: parent row referenced
        1452, // foreign key: parent row missing
        3819, // MySQL CHECK constraint
        4025, // MariaDB CHECK constraint
    ];

    /** SQLSTATE classes: 22 data exception, 23 integrity violation, 42 syntax/access rule. */
    private const PERMANENT_SQLSTATE_CLASSES = ['22', '23', '42'];

    public function classify(Throwable $exception): FailureKind
    {
        return $this->decide($exception)[0];
    }

    /**
     * @return array{0: FailureKind, 1: string} kind and a short machine reason
     */
    public function decide(Throwable $exception): array
    {
        if ($exception instanceof ExportCancelled) {
            return [FailureKind::Cancelled, 'cancelled'];
        }
        if ($exception instanceof TimeoutExceededException) {
            return [FailureKind::Timeout, 'timeout'];
        }
        if ($exception instanceof MaxAttemptsExceededException) {
            return [FailureKind::Timeout, 'max_attempts'];
        }
        if ($exception instanceof PermanentJobFailure) {
            return [FailureKind::Permanent, $exception->reason];
        }
        if ($exception instanceof ImportBudgetExceeded) {
            return [FailureKind::Permanent, 'budget'];
        }

        // Deadlocks, lock waits and dropped connections win over the SQLSTATE
        // class below, wherever they sit in the exception chain.
        for ($link = $exception; $link !== null; $link = $link->getPrevious()) {
            if ($this->causedByConcurrencyError($link)) {
                return [FailureKind::Transient, 'concurrency'];
            }
            if ($this->causedByLostConnection($link)) {
                return [FailureKind::Transient, 'lost_connection'];
            }
        }

        return match (true) {
            $exception instanceof ValidationException => [FailureKind::Permanent, 'validation'],
            $exception instanceof AuthorizationException => [FailureKind::Permanent, 'authorization'],
            $exception instanceof BusinessRuleViolation => [FailureKind::Permanent, 'business_rule'],
            $exception instanceof ModelNotFoundException => [FailureKind::Permanent, 'missing_model'],
            $exception instanceof QueryException && $this->isPermanentQueryError($exception) => [FailureKind::Permanent, 'database_contract'],
            $exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500 => [FailureKind::Permanent, 'client_error'],
            // Stored export options and similar payload contracts: the same
            // payload fails the same way on every attempt.
            $exception instanceof InvalidArgumentException => [FailureKind::Permanent, 'invalid_argument'],
            $exception instanceof Error => [FailureKind::Permanent, 'code_error'],
            default => [FailureKind::Transient, 'unclassified'],
        };
    }

    /**
     * The exception as originally thrown, without PermanentJobFailure wrappers.
     */
    public static function cause(Throwable $exception): Throwable
    {
        while ($exception instanceof PermanentJobFailure && $exception->getPrevious() !== null) {
            $exception = $exception->getPrevious();
        }

        return $exception;
    }

    /**
     * Groups repeats of the same failure. Query failures use SQLSTATE and the
     * driver code only, so no SQL or bound value reaches the hash input.
     */
    public function fingerprint(Throwable $exception): string
    {
        $cause = self::cause($exception);

        $signature = $cause instanceof QueryException
            ? $cause::class.'|'.($cause->errorInfo[0] ?? $cause->getCode()).'|'.($cause->errorInfo[1] ?? '')
            : $cause::class.'|'.self::normalize($cause->getMessage());

        return hash('sha256', $signature);
    }

    /**
     * A message that is safe to log: written by this application, never driver
     * or SQL text. Null for everything else.
     */
    public function safeMessage(Throwable $exception): ?string
    {
        $cause = self::cause($exception);

        if ($cause instanceof QueryException || ! str_starts_with($cause::class, 'App\\')) {
            return null;
        }

        return Str::limit($cause->getMessage(), 300, '');
    }

    private function isPermanentQueryError(QueryException $exception): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        if (in_array($driverCode, self::PERMANENT_DRIVER_CODES, true)) {
            return true;
        }

        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

        return in_array(substr($sqlState, 0, 2), self::PERMANENT_SQLSTATE_CLASSES, true);
    }

    private static function normalize(string $message): string
    {
        $message = mb_substr($message, 0, 300);
        $message = preg_replace('/\'[^\']*\'|"[^"]*"/u', '?', $message) ?? $message;

        return preg_replace('/\d+/', '#', $message) ?? $message;
    }
}
