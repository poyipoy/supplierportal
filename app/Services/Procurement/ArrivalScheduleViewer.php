<?php

namespace App\Services\Procurement;

/**
 * Whose arrival schedule is being read. Every ArrivalScheduleService read takes one, so the
 * supplier restriction cannot be left out, and a Purchasing supplier filter cannot be mistaken
 * for a supplier's own page (which also shows that supplier's drafts and no supplier names).
 */
final class ArrivalScheduleViewer
{
    private function __construct(
        public readonly ?int $supplierId,
        public readonly bool $isSupplier,
    ) {}

    public static function supplier(int $supplierId): self
    {
        return new self($supplierId, true);
    }

    public static function purchasing(?int $supplierFilterId): self
    {
        return new self($supplierFilterId, false);
    }
}
