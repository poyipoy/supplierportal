<?php

namespace App\Enums;

use App\Models\Quotation;

enum NegotiationStatus: string
{
    case DRAFT = 'DRAFT';
    case SUBMITTED = 'SUBMITTED';
    case COUNTERED = 'COUNTERED';
    case PENDING_APPROVAL = 'PENDING_APPROVAL';
    case AGREED = 'AGREED';
    case REJECTED = 'REJECTED';
    case EXPIRED = 'EXPIRED';

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::DRAFT => [self::SUBMITTED],
            self::SUBMITTED => [self::COUNTERED, self::PENDING_APPROVAL, self::AGREED, self::REJECTED, self::EXPIRED],
            self::COUNTERED => [self::COUNTERED, self::SUBMITTED, self::REJECTED, self::EXPIRED],
            self::PENDING_APPROVAL => [self::SUBMITTED, self::AGREED, self::EXPIRED],
            self::EXPIRED => [self::COUNTERED, self::SUBMITTED, self::REJECTED],
            self::AGREED, self::REJECTED => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    public function turn(?NegotiationTurn $previousTurn = null): NegotiationTurn
    {
        return match ($this) {
            self::DRAFT, self::COUNTERED => NegotiationTurn::SUPPLIER,
            self::SUBMITTED => NegotiationTurn::BUYER,
            self::PENDING_APPROVAL => NegotiationTurn::APPROVER,
            self::AGREED, self::REJECTED => NegotiationTurn::NONE,
            self::EXPIRED => $previousTurn === NegotiationTurn::SUPPLIER
                ? NegotiationTurn::SUPPLIER
                : NegotiationTurn::BUYER,
        };
    }

    public static function forQuotation(Quotation $quotation): self
    {
        return match ($quotation->statusEnum()) {
            QuotationStatus::DRAFT => self::DRAFT,
            QuotationStatus::SUBMITTED, QuotationStatus::ALL_UNAVAILABLE => self::SUBMITTED,
            QuotationStatus::REVISION_REQUESTED => self::COUNTERED,
            QuotationStatus::ACCEPTED => self::AGREED,
            QuotationStatus::REJECTED => self::REJECTED,
        };
    }
}
