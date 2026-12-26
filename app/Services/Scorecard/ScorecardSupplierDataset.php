<?php

namespace App\Services\Scorecard;

use App\Data\Scorecard\ScorecardPeriod;
use App\Models\PurchaseOrder;
use App\Models\SupplierImportLegalDocument;
use App\Models\User;
use App\Support\Procurement\OrderedLine;
use Illuminate\Support\Collection;
use WeakMap;

/**
 * Preloaded, zero-N+1 dataset for a single import supplier within a rolling evaluation window.
 */
final readonly class ScorecardSupplierDataset
{
    /**
     * @param  Collection<int, PurchaseOrder>  $qcWindowPos  Valid POs whose MAX(qc_inspections.inspected_at) lies in period
     * @param  array<int, string>  $poMaxInspectedAt  po_id => storage timestamp string
     * @param  Collection<int, PurchaseOrder>  $allPriceHistoryPos  Valid POs created in period, plus the older POs that hold the previous price of a material bought in it, ordered chronologically
     * @param  array<int, string>  $prInvitedAt  pr_id => storage timestamp string (invited_at fallback created_at)
     * @param  Collection<int, SupplierImportLegalDocument>  $legalDocuments  Ordered newest-first by id
     * @param  WeakMap<PurchaseOrder, Collection<int, OrderedLine>>  $orderedLines  Lines already resolved while loading
     */
    public function __construct(
        public User $supplier,
        public ScorecardPeriod $period,
        public Collection $qcWindowPos,
        public array $poMaxInspectedAt,
        public Collection $allPriceHistoryPos,
        public array $prInvitedAt,
        public Collection $legalDocuments,
        private WeakMap $orderedLines = new WeakMap,
    ) {}

    /**
     * PurchaseOrder::orderedLines(), resolved once per PO and shared by the KPIs.
     *
     * @return Collection<int, OrderedLine>
     */
    public function orderedLines(PurchaseOrder $po): Collection
    {
        return $this->orderedLines[$po] ??= $po->orderedLines();
    }
}
