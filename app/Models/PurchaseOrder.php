<?php

namespace App\Models;

use App\Casts\PurchaseOrderStatusCast;
use App\Enums\PoAcknowledgementStatus;
use App\Enums\PoSalesContractStatus;
use App\Enums\PurchaseOrderStatus;
use App\Services\Procurement\PurchaseOrderDeliveryMetricsService;
use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\Procurement\CustomsDocumentationProgressCalculator;
use App\Support\Procurement\OrderedLine;
use App\Traits\HasHashids;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * @property Carbon|null $estimated_arrival
 * @property Carbon|null $actual_arrival
 * @property string $currency enum widened by raw SQL migrations
 * @property string $status enum widened by raw SQL migrations
 */
class PurchaseOrder extends Model
{
    use HasHashids, SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const TOTALS_CACHE_VERSION_KEY = 'po:resolved_totals_cache_version';

    protected static function booted(): void
    {
        static::saved(static fn () => self::bumpTotalsCacheVersion());
        static::deleted(static fn () => self::bumpTotalsCacheVersion());
        static::restored(static fn () => self::bumpTotalsCacheVersion());
    }

    public static function totalsCacheVersion(): int
    {
        return (int) Cache::get(self::TOTALS_CACHE_VERSION_KEY, 1);
    }

    public static function bumpTotalsCacheVersion(): void
    {
        if (Cache::add(self::TOTALS_CACHE_VERSION_KEY, 2)) {
            return;
        }

        if (Cache::increment(self::TOTALS_CACHE_VERSION_KEY) === false) {
            Cache::forever(self::TOTALS_CACHE_VERSION_KEY, self::totalsCacheVersion() + 1);
        }
    }

    protected $fillable = [
        'supplier_id',
        'currency',
        'exchange_rate_id',
        'po_number',
        'status',
        'acknowledgement_status',
        'acknowledged_at',
        'acknowledged_by',
        'created_by',
        'estimated_arrival',
        'supplier_promised_date',
        'actual_arrival',
        'notes',
        'acknowledgement_notes',
        'sales_contract_status',
        'supplier_sales_contract_attachment_id',
        'supplier_sales_contract_uploaded_at',
        'purchasing_sales_contract_attachment_id',
        'purchasing_sales_contract_uploaded_at',
        'purchasing_sales_contract_uploaded_by',
        'sales_contract_notes',
        'port_of_discharge',
        'incoterm',
        'short_closed_at',
        'short_closed_by',
        'short_close_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => PurchaseOrderStatusCast::class,
            'acknowledgement_status' => PoAcknowledgementStatus::class,
            'acknowledged_at' => 'datetime',
            'supplier_sales_contract_uploaded_at' => 'datetime',
            'purchasing_sales_contract_uploaded_at' => 'datetime',
            'estimated_arrival' => 'date',
            'supplier_promised_date' => 'date',
            'actual_arrival' => 'date',
            'short_closed_at' => 'datetime',
        ];
    }

    public function statusEnum(): PurchaseOrderStatus
    {
        return PurchaseOrderStatus::tryFromWithLegacy($this->status ?? self::STATUS_DRAFT);
    }

    public function acknowledgementStatusEnum(): PoAcknowledgementStatus
    {
        return PoAcknowledgementStatus::tryFromOrDefault($this->acknowledgement_status);
    }

    public function salesContractStatusEnum(): ?PoSalesContractStatus
    {
        return PoSalesContractStatus::tryFromOrNull($this->sales_contract_status);
    }

    public function requiresSalesContractHandshake(): bool
    {
        return $this->salesContractStatusEnum() !== null;
    }

    public function hasSignedSalesContract(): bool
    {
        if (! $this->requiresSalesContractHandshake()) {
            return true;
        }

        return $this->salesContractStatusEnum() === PoSalesContractStatus::PURCHASING_SIGNED;
    }

    public function isAcknowledged(): bool
    {
        return $this->acknowledgementStatusEnum()->isAcknowledged();
    }

    public function canAcknowledge(): bool
    {
        return in_array((string) $this->status, ['active', 'overdue'], true)
            && $this->acknowledgementStatusEnum() === PoAcknowledgementStatus::PENDING
            && $this->hasSignedSalesContract();
    }

    public function supplierSalesContractAttachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'supplier_sales_contract_attachment_id');
    }

    public function purchasingSalesContractAttachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'purchasing_sales_contract_attachment_id');
    }

    public function purchasingSalesContractUploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'purchasing_sales_contract_uploaded_by');
    }

    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function shortClosedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'short_closed_by');
    }

    public function isShortClosed(): bool
    {
        return $this->short_closed_at !== null;
    }

    /**
     * Eligible for Purchasing short-close once at least one QC inspection exists,
     * no shipment is still in transit or awaiting QC, and no material claim is open.
     */
    public function canBeShortClosed(): bool
    {
        if (! in_array((string) $this->status, ['active', 'overdue', 'claim_needed'], true)) {
            return false;
        }

        $hasQc = $this->relationLoaded('qcInspections')
            ? $this->qcInspections->isNotEmpty()
            : $this->qcInspections()->exists();
        if (! $hasQc) {
            return false;
        }

        $hasInTransit = $this->relationLoaded('shipmentItems')
            ? $this->shipmentItems->contains(fn ($item) => $item->shipment?->status === Shipment::STATUS_SUBMITTED)
            : $this->shipmentItems()
                ->whereHas('shipment', static fn ($q) => $q->where('status', Shipment::STATUS_SUBMITTED))
                ->exists();
        if ($hasInTransit) {
            return false;
        }

        if ($this->hasArrivedShipmentsAwaitingQc()) {
            return false;
        }

        $hasOpenClaim = $this->relationLoaded('materialClaims')
            ? $this->materialClaims->contains(fn ($claim) => in_array((string) $claim->status, ['pending', 'responded', 'escalated'], true))
            : $this->materialClaims()->whereIn('status', ['pending', 'responded', 'escalated'])->exists();

        return ! $hasOpenClaim;
    }

    /**
     * Gate 2 PUR-08 (§2.1): actual_arrival records the latest arrival, not full receipt. A
     * shipment-based PO that is active again after a partial arrival is still overdue; a legacy
     * PO (no shipment lines) keeps the old meaning. waiting_qc/claim_needed are never masked.
     */
    public function getIsOverdueAttribute(): bool
    {
        if ($this->status === 'overdue') {
            return true;
        }
        if ($this->status !== 'active' || ! $this->estimated_arrival || ! $this->estimated_arrival->isBefore(BusinessTime::today())) {
            return false;
        }

        return ! $this->actual_arrival || $this->hasShipmentItemsForOverdue();
    }

    /** withExists('shipmentItems as has_shipment_items'), a loaded relation, or one query in the narrow branch. */
    private function hasShipmentItemsForOverdue(): bool
    {
        if (array_key_exists('has_shipment_items', $this->attributes)) {
            return (bool) $this->attributes['has_shipment_items'];
        }

        return $this->relationLoaded('shipmentItems')
            ? $this->shipmentItems->isNotEmpty()
            : $this->shipmentItems()->exists();
    }

    /** SQL twin of is_overdue; every list, filter and export uses this one predicate. */
    public static function whereOverdue(Builder|QueryBuilder $query): Builder|QueryBuilder
    {
        return $query->where(fn ($overdue) => $overdue
            ->where('purchase_orders.status', 'overdue')
            ->orWhere(fn ($active) => $active
                ->where('purchase_orders.status', 'active')
                ->whereNotNull('purchase_orders.estimated_arrival')
                ->where('purchase_orders.estimated_arrival', '<', BusinessTime::today()->toDateString())
                ->where(fn ($arrival) => $arrival
                    ->whereNull('purchase_orders.actual_arrival')
                    ->orWhereExists(fn ($lines) => $lines->selectRaw('1')
                        ->from('shipment_items as overdue_si')
                        ->whereColumn('overdue_si.purchase_order_id', 'purchase_orders.id')))));
    }

    /**
     * The QC queue: POs waiting for their inspection, plus a claimed PO whose replacement shipment
     * has arrived and still has uninspected lines. The QC list and dashboard share this predicate.
     */
    public function scopeAwaitingQcInspection(Builder $query): Builder
    {
        return $query->where(fn (Builder $queue) => $queue
            ->where('purchase_orders.status', 'waiting_qc')
            ->orWhere(fn (Builder $claimed) => $claimed
                ->where('purchase_orders.status', 'claim_needed')
                ->whereHas('shipmentItems', fn (Builder $line) => $line
                    ->whereHas('shipment', fn (Builder $shipment) => $shipment->where('status', Shipment::STATUS_ARRIVED))
                    ->whereDoesntHave('qcItems'))));
    }

    /**
     * SQL for the number of lines QC still has to inspect on a PO: the lines of its arrived shipments
     * without an inspection, or every quoted line when the PO was received without a shipment. Mirrors
     * the rows QcInspectionController::create() puts on the form.
     */
    public static function linesAwaitingQcExpression(): string
    {
        $arrived = "SELECT COUNT(*) FROM shipment_items AS qc_line
            INNER JOIN shipments AS qc_shipment ON qc_shipment.id = qc_line.shipment_id AND qc_shipment.deleted_at IS NULL
            WHERE qc_line.purchase_order_id = purchase_orders.id AND qc_shipment.status = '".Shipment::STATUS_ARRIVED."'
            AND NOT EXISTS (SELECT 1 FROM qc_inspections AS qc_done
                WHERE qc_done.po_id = purchase_orders.id AND qc_done.shipment_id = qc_shipment.id AND qc_done.deleted_at IS NULL)";
        $quoted = 'SELECT COUNT(*) FROM quotation_items AS qc_quoted
            INNER JOIN po_quotations AS qc_link ON qc_link.quotation_id = qc_quoted.quotation_id
            INNER JOIN quotations AS qc_quotation ON qc_quotation.id = qc_link.quotation_id AND qc_quotation.deleted_at IS NULL
            WHERE qc_link.po_id = purchase_orders.id';

        return "COALESCE(NULLIF(({$arrived}), 0), ({$quoted}))";
    }

    // ─── Relationships ───

    /**
     * Supplier pemilik PO (langsung, bukan lewat quotation).
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supplier_id');
    }

    /**
     * Kurs snapshot saat PO dibuat (opsional fallback).
     */
    public function exchangeRate(): BelongsTo
    {
        return $this->belongsTo(ExchangeRate::class, 'exchange_rate_id');
    }

    /**
     * Semua quotation yang termasuk dalam PO ini (Many-to-Many via po_quotations).
     */
    public function quotations(): BelongsToMany
    {
        return $this->belongsToMany(Quotation::class, 'po_quotations', 'po_id', 'quotation_id')
            ->withPivot('negotiation_offer_version_id')
            ->withTimestamps();
    }

    /**
     * Ambil quotation pertama dari relasi many-to-many.
     */
    public function getFirstQuotationAttribute(): ?Quotation
    {
        return $this->quotations->first();
    }

    /**
     * Commercial lines are award-scoped; quotation-wide lines are legacy only.
     * Keep the source quotation attached for its PR and exchange-rate snapshot.
     */
    public function commercialQuotationItems(): Collection
    {
        $this->loadMissing(['awards', 'quotations.items.prItem', 'quotations.exchange_rate']);
        $awardedIds = $this->awards->pluck('quotation_item_id', 'quotation_item_id');

        return $this->quotations->sortBy('id')->flatMap(function (Quotation $quotation) use ($awardedIds) {
            return $quotation->items
                ->filter(fn (QuotationItem $item) => $awardedIds->isEmpty() || $awardedIds->has($item->id))
                ->sortBy('id')
                ->map(function (QuotationItem $item) use ($quotation) {
                    return (clone $item)->setRelation('quotation', $quotation);
                });
        })->values();
    }

    /**
     * Single ordered qty/KG/amount resolver (Gate 1 section 11.2), one line per
     * commercial quotation item. Precedence per line: frozen award values ->
     * selected ordered_qty -> legacy award (offer) -> legacy PO without awards.
     *
     * Not yet read by the existing consumers; Mission 04-R moves them here.
     *
     * @return Collection<int, OrderedLine>
     */
    public function orderedLines(): Collection
    {
        $items = $this->commercialQuotationItems();
        $awardsByItem = $this->awards->keyBy('quotation_item_id');

        return $items->map(function (QuotationItem $item) use ($awardsByItem): OrderedLine {
            $award = $awardsByItem->get($item->id);

            return match (true) {
                $award === null => OrderedLine::legacy($item, null),
                $award->hasFrozenOrderedValues() => OrderedLine::frozen($item, $award),
                $award->ordered_qty !== null => OrderedLine::selected($item, $award),
                default => OrderedLine::legacy($item, $award),
            };
        })->values();
    }

    public function orderedLineFor(int $quotationItemId): ?OrderedLine
    {
        return $this->orderedLines()->first(fn (OrderedLine $line) => (int) $line->quotationItem->id === $quotationItemId);
    }

    /** Σ ordered amount in the PO currency (BCMath, 4 dp). */
    public function orderedAmountTotal(): string
    {
        return Money::sum($this->orderedLines()->pluck('amount'), OrderedLine::SCALE);
    }

    /**
     * Transactional IDR value from each line's quotation snapshot rate (Q4C):
     * IDR is the identity rate; a foreign line without a positive snapshot
     * rate makes the whole total unavailable (null), never partial, 1 or 0.
     */
    public function orderedAmountIdr(): ?string
    {
        $total = Money::zero(OrderedLine::SCALE);

        foreach ($this->orderedLines() as $line) {
            $quotation = $line->quotationItem->quotation;
            $currency = strtoupper((string) ($quotation?->currency ?: $this->currency));
            $rate = $currency === ExchangeRate::CURRENCY_IDR ? '1' : $quotation?->exchange_rate?->rate_to_idr;

            if ($rate === null || Money::compare($rate, '0', OrderedLine::SCALE) <= 0) {
                return null;
            }

            $total = Money::add($total, Money::multiply($line->amount, $rate, OrderedLine::SCALE), OrderedLine::SCALE);
        }

        return $total;
    }

    /** Group output without changing the original quotation's complete item relation. */
    public function commercialQuotations(): Collection
    {
        return $this->commercialQuotationItems()->groupBy('quotation_id')->map(function (Collection $items) {
            return (clone $items->first()->quotation)->setRelation('items', $items);
        })->values();
    }

    public function getPrReferenceAttribute(): string
    {
        $reference = $this->purchaseRequisitions()
            ->pluck('pr_number')
            ->filter(fn ($number) => is_string($number) && trim($number) !== '')
            ->map(fn ($number) => trim($number))
            ->unique()
            ->implode(', ');

        return $reference !== '' ? $reference : '-';
    }

    public function scopeWherePrReferenceContains(Builder $query, string $term): Builder
    {
        $term = trim($term);

        if ($term === '') {
            return $query;
        }

        return $query->whereHas('quotations.purchaseRequisition', function (Builder $requisitionQuery) use ($term) {
            $requisitionQuery->where('pr_number', 'like', '%'.$term.'%');
        });
    }

    /**
     * Reusable SQL expression shared by both the single-pass grouped derived table
     * and the legacy correlated subquery to mirror OrderedLine (I-15) and Q4C semantics.
     *
     * @return array{ordered_amount: string, resolved_amount: string, rate: string, missing_rate: string}
     */
    private static function resolvedTotalIdrSqlExpressions(): array
    {
        $quantityExpression = <<<'SQL'
            CASE
                WHEN pi.quantity IS NULL OR pi.quantity < 1 THEN 1
                ELSE pi.quantity
            END
            SQL;
        $totalWeightExpression = "ROUND(COALESCE(pi.weight_needed, 0) * ({$quantityExpression}), 4)";
        $resolvedAmountExpression = <<<SQL
            CASE
                WHEN COALESCE(qi.is_available, 1) = 0 THEN 0
                WHEN COALESCE(qi.amount, 0) > 0 THEN qi.amount
                WHEN COALESCE(qi.price_per_kg, 0) > 0
                    AND pi.id IS NOT NULL
                    AND {$totalWeightExpression} > 0
                    THEN ROUND(qi.price_per_kg * {$totalWeightExpression}, 4)
                ELSE COALESCE(qi.amount, 0)
            END
            SQL;

        // SQL mirror of orderedLines() precedence (I-15): frozen amount, then
        // the selected quantity, then the unchanged legacy expression.
        $orderedAmountExpression = <<<SQL
            CASE
                WHEN line_award.ordered_amount IS NOT NULL THEN line_award.ordered_amount
                WHEN line_award.ordered_qty IS NOT NULL THEN ROUND(
                    ROUND(line_award.ordered_qty * COALESCE(qi.offered_weight_per_unit, pi.weight_needed, 0), 4)
                    * COALESCE(qi.price_per_kg, 0), 4)
                ELSE ({$resolvedAmountExpression})
            END
            SQL;
        // Q4C: IDR is the identity rate; one foreign line without a positive
        // snapshot rate makes the whole total unavailable (NULL), never partial.
        $rateExpression = "CASE WHEN q.currency = 'IDR' THEN 1 ELSE er.rate_to_idr END";
        $missingRateExpression = "SUM(CASE WHEN q.currency <> 'IDR' AND (er.rate_to_idr IS NULL OR er.rate_to_idr <= 0) THEN 1 ELSE 0 END)";

        return [
            'ordered_amount' => $orderedAmountExpression,
            'resolved_amount' => $resolvedAmountExpression,
            'rate' => $rateExpression,
            'missing_rate' => $missingRateExpression,
        ];
    }

    /**
     * Grouped derived table computing per-PO resolved IDR totals with zero row-by-row correlated loops,
     * preserving exact OrderedLine (I-15) and Q4C semantics.
     *
     * Lines are summed per PO and quotation first, then multiplied by that quotation's rate once. DECIMAL
     * sums and products are exact, so the total equals the sum of the converted lines.
     *
     * @param  list<int>|null  $poIds
     */
    public static function resolvedTotalIdrDerivedTable(?int $supplierId = null, ?array $poIds = null): QueryBuilder
    {
        $sql = self::resolvedTotalIdrSqlExpressions();
        $scopeTo = static function (QueryBuilder $lines, string $poColumn) use ($supplierId, $poIds): void {
            if ($poIds !== null) {
                $lines->whereIn($poColumn, $poIds);
            } elseif ($supplierId !== null) {
                $lines->whereIn($poColumn, static fn ($sub) => $sub->select('id')
                    ->from('purchase_orders')
                    ->where('supplier_id', $supplierId));
            }
        };

        // A frozen amount needs nothing from the PR item, so those lines skip the lookup.
        $awardedLines = DB::table('pr_item_awards as line_award')
            ->join('quotation_items as qi', 'qi.id', '=', 'line_award.quotation_item_id')
            ->leftJoin('pr_items as pi', 'pi.id', '=', DB::raw('CASE WHEN line_award.ordered_amount IS NULL THEN qi.pr_item_id END'))
            ->whereNotNull('line_award.purchase_order_id')
            ->groupBy('line_award.purchase_order_id', 'qi.quotation_id')
            ->select('line_award.purchase_order_id as po_id', 'qi.quotation_id')
            ->selectRaw("SUM({$sql['ordered_amount']}) AS amount");
        $scopeTo($awardedLines, 'line_award.purchase_order_id');

        // POs that predate awards carry every line of their quotations.
        $legacyLines = DB::table('po_quotations as legacy_links')
            ->join('quotation_items as qi', 'qi.quotation_id', '=', 'legacy_links.quotation_id')
            ->leftJoin('pr_items as pi', 'pi.id', '=', 'qi.pr_item_id')
            ->whereNotExists(static fn ($awards) => $awards->selectRaw('1')
                ->from('pr_item_awards as po_awards')
                ->whereColumn('po_awards.purchase_order_id', 'legacy_links.po_id'))
            ->groupBy('legacy_links.po_id', 'qi.quotation_id')
            ->select('legacy_links.po_id', 'qi.quotation_id')
            ->selectRaw("SUM({$sql['resolved_amount']}) AS amount");
        $scopeTo($legacyLines, 'legacy_links.po_id');

        return DB::query()
            ->fromSub($awardedLines->unionAll($legacyLines), 'quotation_totals')
            ->join('po_quotations as links', static function ($join): void {
                $join->on('links.po_id', '=', 'quotation_totals.po_id')
                    ->on('links.quotation_id', '=', 'quotation_totals.quotation_id');
            })
            ->join('quotations as q', 'q.id', '=', 'links.quotation_id')
            ->leftJoin('exchange_rates as er', 'er.id', '=', 'q.exchange_rate_id')
            ->whereNull('q.deleted_at')
            ->groupBy('links.po_id')
            ->select('links.po_id')
            ->selectRaw("CASE WHEN {$sql['missing_rate']} > 0 THEN 1 ELSE 0 END AS has_missing_rate")
            ->selectRaw("CASE WHEN {$sql['missing_rate']} > 0 THEN NULL ELSE COALESCE(SUM(quotation_totals.amount * ({$sql['rate']})), 0) END AS resolved_total_idr");
    }

    /**
     * Hydrate `resolved_total_idr` for a bounded page of PurchaseOrder models in a single
     * PK-scoped query (~2ms for 25 rows), avoiding full-table aggregation when the page query
     * neither sorts nor filters by `total_idr`.
     */
    public static function hydrateResolvedTotalIdr(Collection $purchaseOrders): void
    {
        $poIds = $purchaseOrders
            ->filter(static fn ($po): bool => $po instanceof self && ! array_key_exists('resolved_total_idr', $po->getAttributes()))
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($poIds === []) {
            return;
        }

        $totalsByPoId = self::resolvedTotalIdrDerivedTable(poIds: $poIds)
            ->get()
            ->keyBy('po_id');

        foreach ($purchaseOrders as $po) {
            if (! $po instanceof self || array_key_exists('resolved_total_idr', $po->getAttributes())) {
                continue;
            }

            $row = $totalsByPoId->get($po->id);
            if ($row === null) {
                $po->setAttribute('resolved_total_idr', '0');
            } elseif ((int) ($row->has_missing_rate ?? 0) === 1) {
                $po->setAttribute('resolved_total_idr', null);
            } else {
                $po->setAttribute('resolved_total_idr', $row->resolved_total_idr ?? '0');
            }
        }
    }

    /**
     * Outer SQL expression over the `po_resolved_totals` LEFT JOIN preserving:
     * - NULL when any foreign line lacks a positive snapshot rate (Q4C)
     * - 0 when a PO has no active quotation lines
     * - exact DECIMAL sum otherwise
     */
    public static function resolvedTotalIdrJoinExpression(): string
    {
        return 'CASE WHEN po_resolved_totals.has_missing_rate = 1 THEN NULL ELSE COALESCE(po_resolved_totals.resolved_total_idr, 0) END';
    }

    /**
     * Reusable correlated SQL subquery kept for backward compatibility with direct callers.
     */
    public static function resolvedTotalIdrSubquery(): QueryBuilder
    {
        $sql = self::resolvedTotalIdrSqlExpressions();

        return DB::table('po_quotations as links')
            ->join('quotations as q', 'q.id', '=', 'links.quotation_id')
            ->join('quotation_items as qi', 'qi.quotation_id', '=', 'q.id')
            ->leftJoin('pr_items as pi', 'pi.id', '=', 'qi.pr_item_id')
            ->leftJoin('exchange_rates as er', 'er.id', '=', 'q.exchange_rate_id')
            ->leftJoin('pr_item_awards as line_award', function ($join): void {
                $join->on('line_award.quotation_item_id', '=', 'qi.id')
                    ->on('line_award.purchase_order_id', '=', 'purchase_orders.id');
            })
            ->whereColumn('links.po_id', 'purchase_orders.id')
            ->whereNull('q.deleted_at')
            ->where(function ($lines) {
                $lines->whereExists(function ($awards) {
                    $awards->selectRaw('1')->from('pr_item_awards as line_awards')
                        ->whereColumn('line_awards.purchase_order_id', 'purchase_orders.id')
                        ->whereColumn('line_awards.quotation_item_id', 'qi.id');
                })->orWhereNotExists(function ($awards) {
                    $awards->selectRaw('1')->from('pr_item_awards as po_awards')
                        ->whereColumn('po_awards.purchase_order_id', 'purchase_orders.id');
                });
            })
            ->selectRaw("CASE WHEN {$sql['missing_rate']} > 0 THEN NULL ELSE COALESCE(SUM(({$sql['ordered_amount']}) * ({$sql['rate']})), 0) END");
    }

    /**
     * Idempotently attach the single-pass `po_resolved_totals` LEFT JOIN.
     */
    public function scopeJoinResolvedTotalIdr(Builder $query, ?int $supplierId = null): Builder
    {
        $grammar = $query->getGrammar();
        foreach ($query->getQuery()->joins ?? [] as $join) {
            $table = $join->table instanceof Expression
                ? (string) $join->table->getValue($grammar)
                : (string) $join->table;
            if (str_contains($table, 'po_resolved_totals')) {
                return $query;
            }
        }

        return $query->leftJoinSub(
            self::resolvedTotalIdrDerivedTable($supplierId),
            'po_resolved_totals',
            'po_resolved_totals.po_id',
            '=',
            'purchase_orders.id',
        );
    }

    /**
     * Project the list total via single-pass LEFT JOIN while preserving exact OrderedLine + Q4C semantics.
     */
    public function scopeWithResolvedTotalIdr(Builder $query, ?int $supplierId = null): Builder
    {
        $query->joinResolvedTotalIdr($supplierId);
        if (empty($query->getQuery()->columns)) {
            $query->select($this->qualifyColumn('*'));
        }

        return $query->selectRaw(self::resolvedTotalIdrJoinExpression().' as resolved_total_idr');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(PoDocument::class, 'po_id');
    }

    public function qcInspections(): HasMany
    {
        return $this->hasMany(QcInspection::class, 'po_id');
    }

    public function materialClaims(): HasMany
    {
        return $this->hasMany(MaterialClaim::class, 'po_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function awards(): HasMany
    {
        return $this->hasMany(PrItemAward::class, 'purchase_order_id');
    }

    /** Mission 06B: immutable reference snapshots written at finalization. */
    public function referencePriceSnapshots(): HasMany
    {
        return $this->hasMany(AwardReferencePriceSnapshot::class)->orderBy('id');
    }

    public function shipmentItems(): HasMany
    {
        return $this->hasMany(ShipmentItem::class, 'purchase_order_id');
    }

    /**
     * Determine whether this PO is still eligible for the historical
     * PO-level arrival workflow.
     *
     * New award-based and shipment-aware POs must be received through a
     * Shipment, even before the first ShipmentItem exists.
     */
    public function isLegacyArrivalEligible(): bool
    {
        $hasAwards = $this->relationLoaded('awards')
            ? $this->awards->isNotEmpty()
            : $this->awards()->exists();

        if ($hasAwards) {
            return false;
        }

        return $this->relationLoaded('shipmentItems')
            ? $this->shipmentItems->isEmpty()
            : ! $this->shipmentItems()->exists();
    }

    /**
     * Determine whether this PO was received through the legacy PO-level path
     * without an arrived Shipment establishing shipment-based receiving.
     */
    public function hasLegacyOnlyArrivalState(): bool
    {
        $hasAwards = $this->relationLoaded('awards')
            ? $this->awards->isNotEmpty()
            : $this->awards()->exists();

        if ($hasAwards || ! $this->actual_arrival) {
            return false;
        }

        return ! $this->shipmentItems()
            ->whereHas('shipment', fn ($query) => $query
                ->withTrashed()
                ->where('status', Shipment::STATUS_ARRIVED))
            ->exists();
    }

    /**
     * Unique shipments associated with this PO.
     */
    public function shipments(): Collection
    {
        return $this->shipmentItems->map(fn ($item) => $item->shipment)->filter()->unique('id')->values();
    }

    /**
     * Determine whether this PO has active or arrived shipments.
     */
    public function hasActiveShipments(): bool
    {
        if (array_key_exists('has_active_shipments', $this->attributes)) {
            return (bool) $this->attributes['has_active_shipments'];
        }

        if ($this->relationLoaded('shipmentItems')) {
            return $this->shipmentItems->contains(
                fn ($item) => in_array($item->shipment?->status, [Shipment::STATUS_SUBMITTED, Shipment::STATUS_ARRIVED], true)
            );
        }

        return $this->shipmentItems()
            ->whereHas('shipment', fn ($query) => $query->whereIn('status', [Shipment::STATUS_SUBMITTED, Shipment::STATUS_ARRIVED]))
            ->exists();
    }

    /**
     * Aggregate customs documentation status combining PO documents and linked shipment documents.
     *
     * @return array<string, array{
     *     doc_type: string,
     *     label: string,
     *     po_doc: ?PoDocument,
     *     status: string,
     *     shipment_documents: array<int, array{
     *         shipment: Shipment,
     *         shipment_id: int,
     *         shipment_hash: string,
     *         shipment_number: string,
     *         status: string,
     *         document_number: ?string,
     *         attachment: ?Attachment
     *     }>
     * }>
     */
    public function customsDocumentationSummary(): array
    {
        return app(PurchaseOrderDeliveryMetricsService::class)->customsDocumentationSummary($this);
    }

    /**
     * Persist the derived PO document status (up or down) for this purchase
     * order. Idempotent; returns the number of rows written.
     */
    public function reconcileCustomsDocumentationStatus(): int
    {
        return PoDocument::recomputeForPurchaseOrders([$this->id]);
    }

    /**
     * Read-only customs documentation progress projection across active linked shipments.
     *
     * @return array<string, mixed>
     */
    public function customsDocumentationProgress(): array
    {
        return app(CustomsDocumentationProgressCalculator::class)->calculate($this);
    }

    /**
     * Total ordered weight in kg for this PO across awards or quotation items.
     */
    public function getTotalOrderedWeightAttribute(): float
    {
        return (float) Money::sum($this->orderedLines()->pluck('kg'), OrderedLine::SCALE);
    }

    /**
     * Total ordered quantity in pcs for this PO across awards or quotation items.
     * Awarded available_qty takes precedence, with fallback to PR requested quantity.
     */
    public function getTotalOrderedQuantityAttribute(): int
    {
        return (int) $this->orderedLines()->sum('qty');
    }

    public function getDeliveryProgressAttribute(): string
    {
        return app(PurchaseOrderDeliveryMetricsService::class)->deliveryProgress($this);
    }

    /**
     * @deprecated Obsolete ten-thousandth scaling helper retained for backward compatibility.
     * Discrete integer quantities are native; 1 piece equals 1 unit. Do not use in new code.
     */
    public static function quantityToUnits(mixed $value): int
    {
        if (is_int($value)) {
            $normalized = (string) $value;
        } elseif (is_float($value)) {
            $normalized = number_format($value, 4, '.', '');
        } elseif (is_string($value)) {
            $normalized = trim($value);
        } else {
            throw new \InvalidArgumentException(__('purchasing.copy.quantity_must_be_an_integer_float_or_numeric_string'));
        }

        if ($normalized === '') {
            throw new \InvalidArgumentException(__('purchasing.copy.quantity_cannot_be_empty'));
        }

        if (! is_numeric($normalized)) {
            throw new \InvalidArgumentException(__('purchasing.copy.quantity_must_be_numeric'));
        }

        if (str_contains($normalized, '-') || (float) $normalized < 0) {
            throw new \InvalidArgumentException(__('purchasing.copy.quantity_must_be_a_positive_plain_decimal_number'));
        }

        if (stripos($normalized, 'e') !== false) {
            throw new \InvalidArgumentException(__('purchasing.copy.quantity_must_be_a_plain_decimal_number'));
        }

        if (! preg_match('/^\d+(?:\.(\d+))?$/D', $normalized, $matches)) {
            throw new \InvalidArgumentException(__('purchasing.copy.quantity_must_be_a_non_negative_plain_decimal_number'));
        }

        $fraction = $matches[1] ?? '';
        if (strlen($fraction) > 4) {
            throw new \InvalidArgumentException(__('purchasing.copy.quantity_may_have_a_maximum_of_4_decimal_places'));
        }

        [$whole] = explode('.', $normalized, 2);
        if (strlen(ltrim($whole, '0')) > 8) {
            throw new \InvalidArgumentException(__('purchasing.copy.quantity_exceeds_the_decimal_12_4_storage_limit'));
        }
        $fraction = str_pad($fraction, 4, '0');

        return ((int) $whole * 10000) + (int) $fraction;
    }

    /**
     * @deprecated Obsolete ten-thousandth scaling helper retained for backward compatibility.
     * Discrete integer quantities are native; 1 piece equals 1 unit. Do not use in new code.
     */
    public static function quantityUnitsToDecimal(int $units): string
    {
        return number_format($units / 10000, 4, '.', '');
    }

    /**
     * Authoritative per-line commercial fulfillment projection.
     *
     * @return array<string, int|float|bool>
     */
    public function itemFulfillmentStatus(int $quotationItemId, ?int $excludeShipmentId = null): array
    {
        return app(PurchaseOrderDeliveryMetricsService::class)->itemFulfillmentStatus($this, $quotationItemId, $excludeShipmentId);
    }

    /**
     * Read-only fulfillment for every ordered line, loaded once (no per-item query). For display
     * only: never call it from ShipmentService, QC store or any guard; they need fresh reads.
     *
     * @return array{items: array<int, array<string, int|float|bool>>}
     */
    public function fulfillmentProjection(): array
    {
        return app(PurchaseOrderDeliveryMetricsService::class)->fulfillmentProjection($this);
    }

    /**
     * Check if the PO is fully fulfilled with delivered goods that passed QC.
     */
    public function isFullyFulfilledAndInspected(?Shipment $currentOkShipment = null): bool
    {
        return app(PurchaseOrderDeliveryMetricsService::class)->isFullyFulfilledAndInspected($this, $currentOkShipment);
    }

    /**
     * Check if this PO has any arrived shipments that have not yet been inspected.
     */
    public function hasArrivedShipmentsAwaitingQc(?int $excludeShipmentId = null): bool
    {
        return app(PurchaseOrderDeliveryMetricsService::class)->hasArrivedShipmentsAwaitingQc($this, $excludeShipmentId);
    }

    /**
     * Reconcile the operational PO state from claims, pending QC, and accepted fulfillment.
     */
    public function reconcileOperationalStatus(): string
    {
        return app(PurchaseOrderDeliveryMetricsService::class)->reconcileOperationalStatus($this);
    }

    // ─── Helpers ───

    /**
     * Ambil semua quotation items dari semua quotation di PO ini.
     */
    public function allQuotationItems(): Collection
    {
        return $this->quotations->flatMap(function ($quotation) {
            return $quotation->items;
        });
    }

    /**
     * Ambil semua PR terkait PO ini.
     */
    public function purchaseRequisitions(): Collection
    {
        return $this->quotations->map(function ($q) {
            return $q->purchaseRequisition;
        })->filter()->unique('id');
    }

    /**
     * Generate the next PO number for the current month.
     */
    public static function generatePoNumber(): string
    {
        return DB::transaction(function () {
            $bizNow = BusinessTime::now();
            $year = (int) $bizNow->year;
            $month = (int) $bizNow->month;

            $seq = DB::table('document_sequences')
                ->where('type', 'PO')
                ->where('year', $year)
                ->where('month', $month)
                ->lockForUpdate()
                ->first();

            if ($seq) {
                $next = $seq->last_number + 1;
                DB::table('document_sequences')
                    ->where('id', $seq->id)
                    ->update(['last_number' => $next, 'updated_at' => now()]);
            } else {
                $next = 1;
                DB::table('document_sequences')->insert([
                    'type' => 'PO',
                    'year' => $year,
                    'month' => $month,
                    'last_number' => $next,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return 'PO/'.$bizNow->format('m/Y').'/'.str_pad((string) $next, 3, '0', STR_PAD_LEFT);
        });
    }
}
