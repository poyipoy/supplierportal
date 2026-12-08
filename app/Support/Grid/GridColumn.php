<?php

namespace App\Support\Grid;

use BackedEnum;
use Closure;
use InvalidArgumentException;

/**
 * Immutable allowlist definition for a single server-side grid column.
 *
 * Enforces strict identifier syntax and unconditionally rejects any security-sensitive
 * column name from self::SENSITIVE_COLUMNS at construction time.
 */
final readonly class GridColumn
{
    /**
     * Security-sensitive columns that must never be exposed to client-controlled
     * grid search, filter, or ordering clauses.
     *
     * @var list<string>
     */
    public const SENSITIVE_COLUMNS = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'two_factor_last_used_step',
        'token_hash',
        'jti_hash',
        'device_hash',
        'auth_session_version',
        'secret',
        'access_token',
        'refresh_token',
        'api_token',
        'client_secret',
        'verification_token',
        'private_key',
    ];

    public const TYPE_TEXT = 'text';

    public const TYPE_NUMBER = 'number';

    public const TYPE_DATE = 'date';

    public const TYPE_DATETIME = 'datetime';

    public const TYPE_ENUM = 'enum';

    public const TYPE_BOOLEAN = 'boolean';

    /** @var list<string> */
    public const TYPES = [
        self::TYPE_TEXT,
        self::TYPE_NUMBER,
        self::TYPE_DATE,
        self::TYPE_DATETIME,
        self::TYPE_ENUM,
        self::TYPE_BOOLEAN,
    ];

    /** @var list<string> */
    public array $allowedOps;

    /** @var list<string> */
    public array $allowedValues;

    /**
     * @param  list<string>|null  $allowedOps
     * @param  list<string|BackedEnum>  $allowedValues
     */
    public function __construct(
        public string $key,
        public string $type,
        public ?string $dbColumn = null,
        public bool $sortable = false,
        public ?Closure $sortUsing = null,
        public bool $filterable = false,
        ?array $allowedOps = null,
        array $allowedValues = [],
        public ?Closure $filterUsing = null,
        public bool $searchable = false,
        public ?Closure $searchUsing = null,
    ) {
        self::assertSafeKey($key);

        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException("Unsupported grid column type [{$type}] for column [{$key}].");
        }

        if ($dbColumn !== null) {
            self::assertSafeDbColumn($dbColumn, $key);
        }

        if ($sortable && $dbColumn === null && $sortUsing === null) {
            throw new InvalidArgumentException("Sortable grid column [{$key}] must declare dbColumn or sortUsing.");
        }

        if ($filterable && $dbColumn === null && $filterUsing === null) {
            throw new InvalidArgumentException("Filterable grid column [{$key}] must declare dbColumn or filterUsing.");
        }

        if ($searchable && $dbColumn === null && $searchUsing === null) {
            throw new InvalidArgumentException("Searchable grid column [{$key}] must declare dbColumn or searchUsing.");
        }

        $defaults = self::defaultAllowedOps($type);
        $ops = $allowedOps === null ? $defaults : array_values(array_unique($allowedOps));

        foreach ($ops as $op) {
            if (! is_string($op) || ! in_array($op, GridFilterCriterion::OPERATORS, true)) {
                throw new InvalidArgumentException("Invalid allowed operator for grid column [{$key}].");
            }
            if ($filterUsing === null && ! in_array($op, $defaults, true)) {
                throw new InvalidArgumentException(
                    "Operator [{$op}] is not supported for built-in [{$type}] grid column [{$key}]."
                );
            }
        }
        $this->allowedOps = $ops;

        $normalizedEnumValues = [];
        foreach ($allowedValues as $value) {
            if ($value instanceof BackedEnum) {
                $stringValue = (string) $value->value;
            } elseif (is_string($value)) {
                $stringValue = $value;
            } else {
                throw new InvalidArgumentException("Allowed enum values for grid column [{$key}] must be strings or BackedEnums.");
            }

            if ($stringValue !== '') {
                $normalizedEnumValues[] = $stringValue;
            }
        }
        $this->allowedValues = array_values(array_unique($normalizedEnumValues));

        if ($type === self::TYPE_ENUM && $filterable && $filterUsing === null && $this->allowedValues === []) {
            throw new InvalidArgumentException("Filterable enum grid column [{$key}] must declare non-empty allowedValues.");
        }
    }

    /**
     * @param  list<string>|null  $allowedOps
     */
    public static function text(
        string $key,
        ?string $dbColumn = null,
        bool $sortable = false,
        ?callable $sortUsing = null,
        bool $filterable = false,
        ?array $allowedOps = null,
        ?callable $filterUsing = null,
        bool $searchable = false,
        ?callable $searchUsing = null,
    ): self {
        return new self(
            key: $key,
            type: self::TYPE_TEXT,
            dbColumn: $dbColumn,
            sortable: $sortable,
            sortUsing: $sortUsing !== null ? Closure::fromCallable($sortUsing) : null,
            filterable: $filterable,
            allowedOps: $allowedOps,
            filterUsing: $filterUsing !== null ? Closure::fromCallable($filterUsing) : null,
            searchable: $searchable,
            searchUsing: $searchUsing !== null ? Closure::fromCallable($searchUsing) : null,
        );
    }

    /**
     * @param  list<string>|null  $allowedOps
     */
    public static function number(
        string $key,
        ?string $dbColumn = null,
        bool $sortable = false,
        ?callable $sortUsing = null,
        bool $filterable = false,
        ?array $allowedOps = null,
        ?callable $filterUsing = null,
        bool $searchable = false,
        ?callable $searchUsing = null,
    ): self {
        return new self(
            key: $key,
            type: self::TYPE_NUMBER,
            dbColumn: $dbColumn,
            sortable: $sortable,
            sortUsing: $sortUsing !== null ? Closure::fromCallable($sortUsing) : null,
            filterable: $filterable,
            allowedOps: $allowedOps,
            filterUsing: $filterUsing !== null ? Closure::fromCallable($filterUsing) : null,
            searchable: $searchable,
            searchUsing: $searchUsing !== null ? Closure::fromCallable($searchUsing) : null,
        );
    }

    /**
     * @param  list<string>|null  $allowedOps
     */
    public static function date(
        string $key,
        ?string $dbColumn = null,
        bool $sortable = false,
        ?callable $sortUsing = null,
        bool $filterable = false,
        ?array $allowedOps = null,
        ?callable $filterUsing = null,
    ): self {
        return new self(
            key: $key,
            type: self::TYPE_DATE,
            dbColumn: $dbColumn,
            sortable: $sortable,
            sortUsing: $sortUsing !== null ? Closure::fromCallable($sortUsing) : null,
            filterable: $filterable,
            allowedOps: $allowedOps,
            filterUsing: $filterUsing !== null ? Closure::fromCallable($filterUsing) : null,
        );
    }

    /**
     * @param  list<string>|null  $allowedOps
     */
    public static function datetime(
        string $key,
        ?string $dbColumn = null,
        bool $sortable = false,
        ?callable $sortUsing = null,
        bool $filterable = false,
        ?array $allowedOps = null,
        ?callable $filterUsing = null,
    ): self {
        return new self(
            key: $key,
            type: self::TYPE_DATETIME,
            dbColumn: $dbColumn,
            sortable: $sortable,
            sortUsing: $sortUsing !== null ? Closure::fromCallable($sortUsing) : null,
            filterable: $filterable,
            allowedOps: $allowedOps,
            filterUsing: $filterUsing !== null ? Closure::fromCallable($filterUsing) : null,
        );
    }

    /**
     * @param  list<string|BackedEnum>  $allowedValues
     * @param  list<string>|null  $allowedOps
     */
    public static function enum(
        string $key,
        ?string $dbColumn = null,
        array $allowedValues = [],
        bool $sortable = false,
        ?callable $sortUsing = null,
        bool $filterable = false,
        ?array $allowedOps = null,
        ?callable $filterUsing = null,
        bool $searchable = false,
        ?callable $searchUsing = null,
    ): self {
        return new self(
            key: $key,
            type: self::TYPE_ENUM,
            dbColumn: $dbColumn,
            sortable: $sortable,
            sortUsing: $sortUsing !== null ? Closure::fromCallable($sortUsing) : null,
            filterable: $filterable,
            allowedOps: $allowedOps,
            allowedValues: $allowedValues,
            filterUsing: $filterUsing !== null ? Closure::fromCallable($filterUsing) : null,
            searchable: $searchable,
            searchUsing: $searchUsing !== null ? Closure::fromCallable($searchUsing) : null,
        );
    }

    /**
     * @param  list<string>|null  $allowedOps
     */
    public static function boolean(
        string $key,
        ?string $dbColumn = null,
        bool $sortable = false,
        ?callable $sortUsing = null,
        bool $filterable = false,
        ?array $allowedOps = null,
        ?callable $filterUsing = null,
    ): self {
        return new self(
            key: $key,
            type: self::TYPE_BOOLEAN,
            dbColumn: $dbColumn,
            sortable: $sortable,
            sortUsing: $sortUsing !== null ? Closure::fromCallable($sortUsing) : null,
            filterable: $filterable,
            allowedOps: $allowedOps,
            filterUsing: $filterUsing !== null ? Closure::fromCallable($filterUsing) : null,
        );
    }

    /**
     * @return list<string>
     */
    public static function defaultAllowedOps(string $type): array
    {
        return match ($type) {
            self::TYPE_TEXT => [
                GridFilterCriterion::OP_CONTAINS,
                GridFilterCriterion::OP_NOT_CONTAINS,
                GridFilterCriterion::OP_EQ,
                GridFilterCriterion::OP_NEQ,
                GridFilterCriterion::OP_STARTS,
                GridFilterCriterion::OP_ENDS,
                GridFilterCriterion::OP_IN,
                GridFilterCriterion::OP_EMPTY,
                GridFilterCriterion::OP_NOT_EMPTY,
            ],
            self::TYPE_NUMBER => [
                GridFilterCriterion::OP_EQ,
                GridFilterCriterion::OP_NEQ,
                GridFilterCriterion::OP_GT,
                GridFilterCriterion::OP_GTE,
                GridFilterCriterion::OP_LT,
                GridFilterCriterion::OP_LTE,
                GridFilterCriterion::OP_BETWEEN,
                GridFilterCriterion::OP_IN,
                GridFilterCriterion::OP_EMPTY,
                GridFilterCriterion::OP_NOT_EMPTY,
            ],
            self::TYPE_DATE, self::TYPE_DATETIME => [
                GridFilterCriterion::OP_EQ,
                GridFilterCriterion::OP_NEQ,
                GridFilterCriterion::OP_GT,
                GridFilterCriterion::OP_GTE,
                GridFilterCriterion::OP_LT,
                GridFilterCriterion::OP_LTE,
                GridFilterCriterion::OP_BETWEEN,
                GridFilterCriterion::OP_EMPTY,
                GridFilterCriterion::OP_NOT_EMPTY,
            ],
            self::TYPE_ENUM => [
                GridFilterCriterion::OP_EQ,
                GridFilterCriterion::OP_NEQ,
                GridFilterCriterion::OP_IN,
                GridFilterCriterion::OP_EMPTY,
                GridFilterCriterion::OP_NOT_EMPTY,
            ],
            self::TYPE_BOOLEAN => [
                GridFilterCriterion::OP_EQ,
                GridFilterCriterion::OP_NEQ,
                GridFilterCriterion::OP_EMPTY,
                GridFilterCriterion::OP_NOT_EMPTY,
            ],
            default => throw new InvalidArgumentException("Unsupported grid column type [{$type}]."),
        };
    }

    public function allowsOperator(string $op): bool
    {
        return $this->filterable && in_array($op, $this->allowedOps, true);
    }

    public function allowsValue(string $value): bool
    {
        if ($this->allowedValues === []) {
            return false;
        }

        return in_array($value, $this->allowedValues, true);
    }

    public static function isSensitiveIdentifier(string $identifier): bool
    {
        foreach (explode('.', $identifier) as $segment) {
            if (in_array(strtolower($segment), self::SENSITIVE_COLUMNS, true)) {
                return true;
            }
        }

        return false;
    }

    private static function assertSafeKey(string $key): void
    {
        if (preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $key) !== 1) {
            throw new InvalidArgumentException("Invalid grid column key [{$key}].");
        }

        if (self::isSensitiveIdentifier($key)) {
            throw new InvalidArgumentException("Grid column key [{$key}] references a restricted sensitive column.");
        }
    }

    private static function assertSafeDbColumn(string $dbColumn, string $key): void
    {
        if (preg_match('/\A[A-Za-z0-9_]{1,64}(?:\.[A-Za-z0-9_]{1,64})?\z/', $dbColumn) !== 1) {
            throw new InvalidArgumentException("Invalid dbColumn [{$dbColumn}] for grid column [{$key}].");
        }

        if (self::isSensitiveIdentifier($dbColumn)) {
            throw new InvalidArgumentException("Grid dbColumn [{$dbColumn}] for column [{$key}] references a restricted sensitive column.");
        }
    }
}
