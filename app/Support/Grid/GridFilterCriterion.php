<?php

namespace App\Support\Grid;

use InvalidArgumentException;

/**
 * Immutable value object representing a single parsed column QBE filter criterion.
 */
final readonly class GridFilterCriterion
{
    public const OP_CONTAINS = 'contains';

    public const OP_NOT_CONTAINS = 'not_contains';

    public const OP_EQ = 'eq';

    public const OP_NEQ = 'neq';

    public const OP_STARTS = 'starts';

    public const OP_ENDS = 'ends';

    public const OP_GT = 'gt';

    public const OP_GTE = 'gte';

    public const OP_LT = 'lt';

    public const OP_LTE = 'lte';

    public const OP_BETWEEN = 'between';

    public const OP_IN = 'in';

    public const OP_EMPTY = 'empty';

    public const OP_NOT_EMPTY = 'not_empty';

    /** @var list<string> */
    public const OPERATORS = [
        self::OP_CONTAINS,
        self::OP_NOT_CONTAINS,
        self::OP_EQ,
        self::OP_NEQ,
        self::OP_STARTS,
        self::OP_ENDS,
        self::OP_GT,
        self::OP_GTE,
        self::OP_LT,
        self::OP_LTE,
        self::OP_BETWEEN,
        self::OP_IN,
        self::OP_EMPTY,
        self::OP_NOT_EMPTY,
    ];

    public const MAX_IN_VALUES = 50;

    private const MAX_INSPECTED_IN_VALUES = 250;

    /** @var list<string> */
    public array $values;

    /**
     * @param  list<string>  $values
     */
    public function __construct(
        public string $col,
        public string $op,
        public ?string $val = null,
        public ?string $valTo = null,
        array $values = [],
    ) {
        if (preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $col) !== 1) {
            throw new InvalidArgumentException("Invalid grid filter column key [{$col}].");
        }

        if (! in_array($op, self::OPERATORS, true)) {
            throw new InvalidArgumentException("Unsupported grid filter operator [{$op}].");
        }

        if ($val !== null && (! mb_check_encoding($val, 'UTF-8') || str_contains($val, "\0"))) {
            throw new InvalidArgumentException("Grid filter value for [{$col}] must be valid UTF-8 without null bytes.");
        }

        if ($valTo !== null && (! mb_check_encoding($valTo, 'UTF-8') || str_contains($valTo, "\0"))) {
            throw new InvalidArgumentException("Grid filter upper bound for [{$col}] must be valid UTF-8 without null bytes.");
        }

        $normalizedValues = [];
        $seen = [];
        $inspected = 0;

        foreach ($values as $value) {
            if ($inspected >= self::MAX_INSPECTED_IN_VALUES) {
                break;
            }
            $inspected++;

            if (! is_string($value) || $value === '' || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
                continue;
            }

            if (isset($seen[$value])) {
                continue;
            }
            $seen[$value] = true;
            $normalizedValues[] = $value;

            if (count($normalizedValues) >= self::MAX_IN_VALUES) {
                break;
            }
        }

        $this->values = $normalizedValues;
    }

    public function withVal(?string $val): self
    {
        return new self(
            col: $this->col,
            op: $this->op,
            val: $val,
            valTo: $this->valTo,
            values: $this->values,
        );
    }

    public function withBounds(?string $val, ?string $valTo): self
    {
        return new self(
            col: $this->col,
            op: $this->op,
            val: $val,
            valTo: $valTo,
            values: $this->values,
        );
    }

    /**
     * @param  list<string>  $values
     */
    public function withValues(array $values): self
    {
        return new self(
            col: $this->col,
            op: $this->op,
            val: $this->val,
            valTo: $this->valTo,
            values: $values,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return match ($this->op) {
            self::OP_EMPTY, self::OP_NOT_EMPTY => [
                'op' => $this->op,
            ],
            self::OP_IN => [
                'op' => $this->op,
                'values' => $this->values,
            ],
            self::OP_BETWEEN => [
                'op' => $this->op,
                'val' => $this->val,
                'val_to' => $this->valTo,
            ],
            default => [
                'op' => $this->op,
                'val' => $this->val,
            ],
        };
    }
}
