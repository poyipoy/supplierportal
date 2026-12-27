<?php

namespace App\Services\Scorecard;

use App\Data\Scorecard\ScorecardPeriod;
use App\Models\Attachment;
use App\Models\ExchangeRate;
use App\Models\PurchaseOrder;
use App\Models\SupplierImportLegalDocument;
use App\Models\User;
use App\Services\Scorecard\Evaluators\PriceKpiEvaluator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use WeakMap;

/**
 * Batch-loads all scorecard inputs for 1..N Import Suppliers in O(1) SQL queries (zero N+1).
 */
class ScorecardDatasetLoader
{
    /** Relations PurchaseOrder::orderedLines() and the Harga KPI read (exchange rates are hydrated once in memory). */
    private const PRICE_RELATIONS_WITHOUT_RATES = ['awards', 'quotations.items.prItem'];

    /** Older POs per supplier, newest first, that are searched for previous prices before the whole history is. */
    private const RECENT_PRICE_POS = 100;

    public function __construct(private readonly PriceKpiEvaluator $price) {}

    /**
     * @param  Collection<int, User>  $suppliers
     * @return array<int, ScorecardSupplierDataset>
     */
    public function loadMany(Collection $suppliers, ScorecardPeriod $period): array
    {
        if ($suppliers->isEmpty()) {
            return [];
        }

        EloquentCollection::make($suppliers->all())->loadMissing('supplier');

        $suppliersById = $suppliers->keyBy('id');
        $supplierIds = $suppliersById->keys()->map(static fn ($id): int => (int) $id)->values()->all();

        // 1. Identify all valid POs whose MAX(qc_inspections.inspected_at) falls in [start, end).
        $qcWindowRows = DB::table('qc_inspections as qi')
            ->join('purchase_orders as po', 'po.id', '=', 'qi.po_id')
            ->whereIn('po.supplier_id', $supplierIds)
            ->whereNull('po.deleted_at')
            ->whereNotIn('po.status', ['draft', 'cancelled'])
            ->whereNull('qi.deleted_at')
            ->whereNotNull('qi.inspected_at')
            ->groupBy('qi.po_id', 'po.supplier_id')
            ->havingRaw('MAX(qi.inspected_at) >= ? AND MAX(qi.inspected_at) < ?', [
                $period->startStorageString(),
                $period->endExclusiveStorageString(),
            ])
            ->select('qi.po_id', 'po.supplier_id', DB::raw('MAX(qi.inspected_at) as max_inspected_at'))
            ->get();

        $qcPoIds = $qcWindowRows->pluck('po_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        $maxInspectedByPo = [];
        foreach ($qcWindowRows as $row) {
            $maxInspectedByPo[(int) $row->po_id] = (string) $row->max_inspected_at;
        }

        // 2. Eager-load full operational graphs ONLY for in-window QC POs.
        /** @var array<int, ExchangeRate> $exchangeRatesById */
        $exchangeRatesById = [];
        $qcPos = new EloquentCollection;
        $qcPosBySupplier = collect();
        $prIds = [];
        if ($qcPoIds !== []) {
            $qcPos = PurchaseOrder::query()
                ->whereIn('id', $qcPoIds)
                ->with([
                    'awards',
                    'quotations.items',
                    'quotations.purchaseRequisition.items',
                    'qcInspections' => static fn ($q) => $q->orderBy('inspected_at')->orderBy('id'),
                    'qcInspections.items',
                    'shipmentItems.shipment.documents.latestAttachment.fileInspection',
                    'shipmentItems.shipment.mtcAttachments.fileInspection',
                    'supplierSalesContractAttachment.fileInspection',
                    'purchasingSalesContractAttachment.fileInspection',
                ])
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            $this->hydratePrItemsFromRequisitions($qcPos);
            $this->hydrateExchangeRates($qcPos, $exchangeRatesById);

            foreach ($qcPos as $po) {
                foreach ($po->quotations as $quotation) {
                    if ($quotation->pr_id !== null) {
                        $prIds[] = (int) $quotation->pr_id;
                    }
                }
            }

            $qcPosBySupplier = $qcPos->groupBy('supplier_id');
        }

        // 3. Batch-load PR supplier invitation timestamps (invited_at fallback created_at) for linked PRs.
        $invitedAtBySupplierPr = [];
        $uniquePrIds = array_values(array_unique($prIds));
        if ($uniquePrIds !== []) {
            $pivotRows = DB::table('purchase_requisition_suppliers')
                ->whereIn('supplier_id', $supplierIds)
                ->whereIn('pr_id', $uniquePrIds)
                ->whereNull('cancelled_at')
                ->select('supplier_id', 'pr_id', 'invited_at', 'created_at')
                ->get();

            foreach ($pivotRows as $row) {
                $ts = $row->invited_at ?? $row->created_at;
                if ($ts !== null) {
                    $invitedAtBySupplierPr[(int) $row->supplier_id][(int) $row->pr_id] = (string) $ts;
                }
            }
        }

        // 4. Chronological POs for the Harga KPI (active window + the older POs it is compared with).
        $orderedLines = new WeakMap;
        $pricePosBySupplier = $this->loadPricePos($supplierIds, $period, $qcPos, $orderedLines, $exchangeRatesById)->groupBy('supplier_id');

        // 5. Batch-load Import Supplier Legal Documents.
        $legalDocsBySupplier = SupplierImportLegalDocument::query()
            ->whereIn('supplier_id', $supplierIds)
            ->with('attachment.fileInspection')
            ->orderByDesc('id')
            ->get()
            ->groupBy('supplier_id');

        // 6. Assemble per-supplier immutable datasets.
        $datasets = [];
        foreach ($suppliersById as $supplierId => $supplier) {
            /** @var Collection<int, PurchaseOrder> $supplierQcPos */
            $supplierQcPos = $qcPosBySupplier->get($supplierId, collect())->values();
            $poMaxMap = [];
            foreach ($supplierQcPos as $po) {
                if (isset($maxInspectedByPo[$po->id])) {
                    $poMaxMap[$po->id] = $maxInspectedByPo[$po->id];
                }
            }

            $datasets[(int) $supplierId] = new ScorecardSupplierDataset(
                supplier: $supplier,
                period: $period,
                qcWindowPos: $supplierQcPos,
                poMaxInspectedAt: $poMaxMap,
                allPriceHistoryPos: $pricePosBySupplier->get($supplierId, collect())->values(),
                prInvitedAt: $invitedAtBySupplierPr[(int) $supplierId] ?? [],
                legalDocuments: $legalDocsBySupplier->get($supplierId, collect())->values(),
                orderedLines: $orderedLines,
            );
        }

        return $datasets;
    }

    /**
     * The POs the Harga KPI reads, oldest first: every valid PO created in the window, plus the newest
     * older PO per material bought in it. A line is only ever compared with the latest previous price of
     * its material, so the other older POs cannot change a score and are not loaded.
     *
     * @param  list<int>  $supplierIds
     * @param  EloquentCollection<int, PurchaseOrder>  $qcPos  Already carry PRICE_RELATIONS, so they are reused
     * @param  WeakMap<PurchaseOrder, Collection>  $orderedLines  Receives the lines resolved here
     * @param  array<int, ExchangeRate>  $exchangeRatesById  Shared exchange rate identity map across load batches
     * @return EloquentCollection<int, PurchaseOrder>
     */
    private function loadPricePos(
        array $supplierIds,
        ScorecardPeriod $period,
        EloquentCollection $qcPos,
        WeakMap $orderedLines,
        array &$exchangeRatesById,
    ): EloquentCollection {
        $loaded = $qcPos->keyBy('id');
        $inWindow = PurchaseOrder::query()
            ->whereIn('supplier_id', $supplierIds)
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->where('created_at', '>=', $period->startStorageString())
            ->where('created_at', '<', $period->endExclusiveStorageString())
            ->pluck('id')
            ->all();
        $this->loadMissingPos($loaded, $inWindow, $exchangeRatesById);
        $selected = array_fill_keys($inWindow, true);

        // The query proposes candidates, newest first. PriceKpiEvaluator decides whether a PO really holds
        // a price for the material; if it does not, the next older candidate is tried.
        $wanted = $this->materialsBoughtIn($loaded->only($inWindow));
        $pricedKeys = [];
        foreach ([self::RECENT_PRICE_POS, null] as $newest) {
            $candidates = $this->previousPriceCandidates($supplierIds, $period, $wanted, $newest);
            while ($candidates !== []) {
                $this->loadMissingPos($loaded, array_unique(array_column($candidates, 0)), $exchangeRatesById);

                foreach ($candidates as $supplierMaterial => $poIds) {
                    $poId = $poIds[0];
                    $po = $loaded[$poId];
                    $pricedKeys[$poId] ??= array_flip($this->price->pricedMaterialKeys($po, $orderedLines[$po] ??= $po->orderedLines()));

                    if (isset($pricedKeys[$poId][explode('|', $supplierMaterial, 2)[1]])) {
                        $selected[$poId] = true;
                        unset($candidates[$supplierMaterial], $wanted[$supplierMaterial]);
                    } elseif (count($poIds) > 1) {
                        $candidates[$supplierMaterial] = array_slice($poIds, 1);
                    } else {
                        unset($candidates[$supplierMaterial]);
                    }
                }
            }
        }

        return $loaded->only(array_keys($selected))
            ->sortBy(static fn (PurchaseOrder $po): string => $po->getRawOriginal('created_at').sprintf('|%020d', $po->id))
            ->values();
    }

    /**
     * @param  EloquentCollection<int, PurchaseOrder>  $loaded  Keyed by id; receives the missing POs
     * @param  array<int, int>  $ids
     * @param  array<int, ExchangeRate>  $exchangeRatesById
     */
    private function loadMissingPos(EloquentCollection $loaded, array $ids, array &$exchangeRatesById): void
    {
        $missing = array_values(array_filter($ids, static fn (int $id): bool => ! $loaded->has($id)));
        if ($missing === []) {
            return;
        }

        $fetched = PurchaseOrder::query()
            ->whereIn('id', $missing)
            ->with(self::PRICE_RELATIONS_WITHOUT_RATES)
            ->get();

        $this->hydrateExchangeRates($fetched, $exchangeRatesById);

        foreach ($fetched as $po) {
            $loaded->put($po->id, $po);
        }
    }

    /**
     * Reuse PrItem models already loaded on `quotations.purchaseRequisition.items` instead of
     * executing a second `pr_items` query and hydrating duplicate models per quotation item.
     *
     * @param  EloquentCollection<int, PurchaseOrder>  $pos
     */
    private function hydratePrItemsFromRequisitions(EloquentCollection $pos): void
    {
        $prItemsById = [];
        foreach ($pos as $po) {
            foreach ($po->quotations as $quotation) {
                $pr = $quotation->purchaseRequisition;
                if ($pr !== null && $pr->relationLoaded('items')) {
                    foreach ($pr->items as $prItem) {
                        $prItemsById[(int) $prItem->id] = $prItem;
                    }
                }
            }
        }

        $unmatched = [];
        foreach ($pos as $po) {
            foreach ($po->quotations as $quotation) {
                foreach ($quotation->items as $qItem) {
                    $prItemId = $qItem->pr_item_id !== null ? (int) $qItem->pr_item_id : null;
                    if ($prItemId !== null && isset($prItemsById[$prItemId])) {
                        $qItem->setRelation('prItem', $prItemsById[$prItemId]);
                    } else {
                        $unmatched[] = $qItem;
                    }
                }
            }
        }

        if ($unmatched !== []) {
            EloquentCollection::make($unmatched)->loadMissing('prItem');
        }
    }

    /**
     * Hydrate both `po.exchangeRate` and `quotation.exchange_rate` from a single shared map
     * instead of repeating 2 exchange_rates queries on every PO load batch.
     *
     * @param  iterable<int, PurchaseOrder>  $pos
     * @param  array<int, ExchangeRate>  $exchangeRatesById
     */
    private function hydrateExchangeRates(iterable $pos, array &$exchangeRatesById): void
    {
        $missingRateIds = [];
        foreach ($pos as $po) {
            if ($po->exchange_rate_id !== null && ! isset($exchangeRatesById[(int) $po->exchange_rate_id])) {
                $missingRateIds[(int) $po->exchange_rate_id] = (int) $po->exchange_rate_id;
            }
            if ($po->relationLoaded('quotations')) {
                foreach ($po->quotations as $quotation) {
                    if ($quotation->exchange_rate_id !== null && ! isset($exchangeRatesById[(int) $quotation->exchange_rate_id])) {
                        $missingRateIds[(int) $quotation->exchange_rate_id] = (int) $quotation->exchange_rate_id;
                    }
                }
            }
        }

        if ($missingRateIds !== []) {
            foreach (ExchangeRate::query()->whereIn('id', array_values($missingRateIds))->get() as $rate) {
                $exchangeRatesById[(int) $rate->id] = $rate;
            }
        }

        foreach ($pos as $po) {
            $poRateId = $po->exchange_rate_id !== null ? (int) $po->exchange_rate_id : null;
            $po->setRelation('exchangeRate', $poRateId !== null ? ($exchangeRatesById[$poRateId] ?? null) : null);

            if ($po->relationLoaded('quotations')) {
                foreach ($po->quotations as $quotation) {
                    $qRateId = $quotation->exchange_rate_id !== null ? (int) $quotation->exchange_rate_id : null;
                    $quotation->setRelation('exchange_rate', $qRateId !== null ? ($exchangeRatesById[$qRateId] ?? null) : null);
                }
            }
        }
    }

    /**
     * @param  EloquentCollection<int, PurchaseOrder>  $pos
     * @return array<string, int|null> "supplier_id|material key" => material master
     */
    private function materialsBoughtIn(EloquentCollection $pos): array
    {
        $materials = [];
        foreach ($pos as $po) {
            foreach ($po->quotations as $quotation) {
                foreach ($quotation->items as $item) {
                    if (($prItem = $item->prItem) !== null) {
                        $master = $prItem->material_master_id;
                        $materials[$po->supplier_id.'|'.PriceKpiEvaluator::materialKey($master, $prItem->material_name, $prItem->shape)] = $master;
                    }
                }
            }
        }

        return $materials;
    }

    /**
     * Older valid POs with a priced commercial line of a wanted material.
     *
     * @param  list<int>  $supplierIds
     * @param  array<string, int|null>  $wanted  From materialsBoughtIn()
     * @param  int|null  $newest  Look only at this many of each supplier's newest older POs
     * @return array<string, list<int>> "supplier_id|material key" => PO ids, newest first
     */
    private function previousPriceCandidates(array $supplierIds, ScorecardPeriod $period, array $wanted, ?int $newest): array
    {
        if ($wanted === []) {
            return [];
        }

        $olderPos = DB::table('purchase_orders')
            ->whereIn('supplier_id', $supplierIds)
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->where('created_at', '<', $period->startStorageString())
            ->select('id', 'supplier_id', 'created_at')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY supplier_id ORDER BY created_at DESC, id DESC) AS age_rank');

        $rows = DB::query()->fromSub($olderPos, 'po')
            ->join('po_quotations as pq', 'pq.po_id', '=', 'po.id')
            ->join('quotations as q', 'q.id', '=', 'pq.quotation_id')
            ->join('quotation_items as qi', 'qi.quotation_id', '=', 'q.id')
            ->join('pr_items as pi', 'pi.id', '=', 'qi.pr_item_id')
            ->leftJoin('pr_item_awards as a', static fn ($join) => $join
                ->on('a.purchase_order_id', '=', 'po.id')
                ->on('a.quotation_item_id', '=', 'qi.id'))
            ->when($newest !== null, static fn ($query) => $query->where('po.age_rank', '<=', $newest))
            ->whereNull('q.deleted_at')
            ->where(static fn ($query) => $query
                ->whereIn('pi.material_master_id', array_unique(array_filter($wanted)))
                ->orWhereNull('pi.material_master_id'))
            ->where(static fn ($query) => $query
                ->whereNotNull('a.id')
                ->orWhereNotExists(static fn ($awards) => $awards->from('pr_item_awards')->whereColumn('purchase_order_id', 'po.id')))
            ->where(static fn ($query) => $query
                ->where('qi.price_per_kg', '>', 0)
                ->orWhere('a.ordered_price_per_kg', '>', 0))
            ->orderByDesc('po.created_at')
            ->orderByDesc('po.id')
            ->get(['po.id', 'po.supplier_id', 'pi.material_master_id', 'pi.material_name', 'pi.shape']);

        $candidates = [];
        foreach ($rows as $row) {
            $supplierMaterial = $row->supplier_id.'|'.PriceKpiEvaluator::materialKey($row->material_master_id, $row->material_name, $row->shape);
            if (isset($wanted[$supplierMaterial])) {
                $candidates[$supplierMaterial][(int) $row->id] = (int) $row->id;
            }
        }

        return array_map('array_values', $candidates);
    }

    /**
     * Determine whether an attachment is present and passed file security inspection.
     * Quarantined, rejected, error, or pending files are strictly treated as invalid.
     */
    public static function isAttachmentReadable(?Attachment $attachment): bool
    {
        if ($attachment === null) {
            return false;
        }

        if ($attachment->file_inspection_id !== null) {
            $status = $attachment->fileInspection?->status;

            return in_array($status, ['VALIDATED', 'HISTORICAL_UNVERIFIED'], true);
        }

        return trim((string) $attachment->file_path) !== '';
    }
}
