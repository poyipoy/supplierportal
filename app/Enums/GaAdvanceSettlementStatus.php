<?php

namespace App\Enums;

enum GaAdvanceSettlementStatus: string
{
    /** Entertainment advance settlement waiting for GA approval (4 Dec 2026). */
    case PENDING_GA = 'PENDING_GA';
    case SUBMITTED = 'SUBMITTED';
    case NEED_REVISION = 'NEED_REVISION';
    case AWAITING_PAYMENT = 'AWAITING_PAYMENT';
    case COMPLETED = 'COMPLETED';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::PENDING_GA => [self::SUBMITTED, self::AWAITING_PAYMENT, self::NEED_REVISION],
            self::SUBMITTED => [self::NEED_REVISION, self::AWAITING_PAYMENT, self::COMPLETED],
            self::NEED_REVISION => [self::PENDING_GA, self::SUBMITTED, self::AWAITING_PAYMENT],
            self::AWAITING_PAYMENT => [self::NEED_REVISION, self::COMPLETED],
            self::COMPLETED => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    public function label(): string
    {
        $key = 'status.ga_settlement.'.strtolower($this->value);

        return app('translator')->has($key)
            ? __($key)
            : __('status.meta.unknown_value', ['value' => $this->value]);
    }

    public function tone(): string
    {
        return match ($this) {
            self::COMPLETED => 'success',
            self::SUBMITTED, self::AWAITING_PAYMENT => 'info',
            self::NEED_REVISION, self::PENDING_GA => 'warning',
        };
    }
}
