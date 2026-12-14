<?php

namespace Tests\Unit\Queue;

use App\Exceptions\BusinessRuleException;
use App\Exceptions\ImportBudgetExceeded;
use App\Exceptions\Queue\ExportCancelled;
use App\Exceptions\Queue\PermanentJobFailure;
use App\Support\Queue\FailureClassifier;
use App\Support\Queue\FailureKind;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Throwable;
use TypeError;

class FailureClassifierTest extends TestCase
{
    public static function queryErrors(): array
    {
        return [
            'deadlock 1213' => ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction', FailureKind::Transient, 'concurrency'],
            'lock wait 1205' => ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction', FailureKind::Transient, 'concurrency'],
            'gone away 2006' => ['HY000', 2006, 'MySQL server has gone away', FailureKind::Transient, 'lost_connection'],
            'duplicate 1062' => ['23000', 1062, "Duplicate entry 'PO-1' for key 'po_number'", FailureKind::Permanent, 'database_contract'],
            'fk 1451' => ['23000', 1451, 'Cannot delete or update a parent row', FailureKind::Permanent, 'database_contract'],
            'mysql check 3819' => ['HY000', 3819, "Check constraint 'x' is violated.", FailureKind::Permanent, 'database_contract'],
            'mariadb check 4025' => ['23000', 4025, 'CONSTRAINT `x` failed', FailureKind::Permanent, 'database_contract'],
            'too long 1406' => ['22001', 1406, "Data too long for column 'name'", FailureKind::Permanent, 'database_contract'],
        ];
    }

    #[DataProvider('queryErrors')]
    public function test_query_errors_are_classified_by_driver_code(string $sqlState, int $code, string $message, FailureKind $kind, string $reason): void
    {
        $this->assertSame([$kind, $reason], (new FailureClassifier)->decide($this->queryException($sqlState, $code, $message)));
    }

    public static function otherErrors(): array
    {
        return [
            'validation' => [fn () => ValidationException::withMessages(['x' => 'y']), FailureKind::Permanent, 'validation'],
            'authorization' => [fn () => new AuthorizationException, FailureKind::Permanent, 'authorization'],
            'business rule' => [fn () => new BusinessRuleException('Rule.'), FailureKind::Permanent, 'business_rule'],
            'model missing' => [fn () => new ModelNotFoundException, FailureKind::Permanent, 'missing_model'],
            'http 403' => [fn () => new HttpException(403), FailureKind::Permanent, 'client_error'],
            'http 503' => [fn () => new HttpException(503), FailureKind::Transient, 'unclassified'],
            'invalid argument' => [fn () => new InvalidArgumentException('Invalid stored export options.'), FailureKind::Permanent, 'invalid_argument'],
            'type error' => [fn () => new TypeError('bad'), FailureKind::Permanent, 'code_error'],
            'budget' => [fn () => new ImportBudgetExceeded('Budget.'), FailureKind::Permanent, 'budget'],
            'permanent wrapper' => [fn () => new PermanentJobFailure('Unsupported export class.', 'contract'), FailureKind::Permanent, 'contract'],
            'timeout' => [fn () => new TimeoutExceededException('timed out'), FailureKind::Timeout, 'timeout'],
            'max attempts' => [fn () => new MaxAttemptsExceededException('too many'), FailureKind::Timeout, 'max_attempts'],
            'cancelled' => [fn () => new ExportCancelled, FailureKind::Cancelled, 'cancelled'],
            'generic runtime' => [fn () => new RuntimeException('Pusher unavailable'), FailureKind::Transient, 'unclassified'],
        ];
    }

    #[DataProvider('otherErrors')]
    public function test_other_errors(callable $make, FailureKind $kind, string $reason): void
    {
        $this->assertSame([$kind, $reason], (new FailureClassifier)->decide($make()));
    }

    public function test_a_deadlock_wrapped_in_another_exception_stays_transient(): void
    {
        $wrapped = new RuntimeException('Outer', 0, $this->queryException('40001', 1213, 'Deadlock found when trying to get lock'));

        $this->assertSame(FailureKind::Transient, (new FailureClassifier)->classify($wrapped));
    }

    public function test_fingerprint_is_stable_and_never_contains_sql_values(): void
    {
        $classifier = new FailureClassifier;
        $first = $this->queryException('23000', 1062, "Duplicate entry 'SECRET-1' for key 'po_number'", "insert into t values ('SECRET-1')");
        $second = $this->queryException('23000', 1062, "Duplicate entry 'OTHER-2' for key 'po_number'", "insert into t values ('OTHER-2')");

        $this->assertSame($classifier->fingerprint($first), $classifier->fingerprint($second));
        $this->assertSame(64, strlen($classifier->fingerprint($first)));
        $this->assertNull($classifier->safeMessage($first), 'Driver/SQL text must never be logged.');
    }

    public function test_fingerprint_groups_messages_that_differ_only_in_numbers_and_quotes(): void
    {
        $classifier = new FailureClassifier;

        $this->assertSame(
            $classifier->fingerprint(new RuntimeException("Export 12 failed for 'a'")),
            $classifier->fingerprint(new RuntimeException("Export 345 failed for 'b'")),
        );
    }

    public function test_cause_unwraps_the_permanent_wrapper_and_keeps_the_message(): void
    {
        $cause = ValidationException::withMessages(['x' => 'y']);
        $wrapped = PermanentJobFailure::wrap($cause, 'validation');

        $this->assertSame($cause->getMessage(), $wrapped->getMessage());
        $this->assertSame($cause, FailureClassifier::cause($wrapped));
        $this->assertSame($wrapped, PermanentJobFailure::wrap($wrapped, 'other'));
    }

    public function test_safe_message_is_only_given_for_application_exceptions(): void
    {
        $classifier = new FailureClassifier;

        $this->assertSame('Unsupported export class.', $classifier->safeMessage(new PermanentJobFailure('Unsupported export class.')));
        $this->assertNull($classifier->safeMessage(new RuntimeException('vendor text')));
    }

    private function queryException(string $sqlState, int $code, string $message, string $sql = 'select 1'): Throwable
    {
        $pdo = new PDOException("SQLSTATE[{$sqlState}]: {$message}");
        $pdo->errorInfo = [$sqlState, $code, $message];

        return new QueryException('mysql', $sql, [], $pdo);
    }
}
