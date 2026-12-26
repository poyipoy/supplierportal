<?php

namespace App\Services\Procurement;

use App\Models\BusinessHoliday;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Support\BusinessTime;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridFilterCriterion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Read-only queries behind the arrival schedule (360 KPI summaries, server-mode AG Grid feeds
 * for purchase orders and shipments, and the month calendar). Query counts stay constant
 * regardless of row volume, and all compared columns are calendar dates (no timezone drift).
 */
class ArrivalScheduleService
{
    public const CARD_LIMIT = 50;

    public const ARRIVED_WINDOW_DAYS = 30;

    public const DUE_SOON_DAYS = 7;

    /** @var list<string> */
    public const PO_BUCKETS = ['all_open', 'overdue', 'due_7_days', 'active', 'waiting_qc', 'claim_needed', 'completed'];

    /** @var list<string> */
    public const SHIPMENT_BUCKETS_PURCHASING = ['all_open', 'late', 'in_transit', 'arrived'];

    /** @var list<string> */
    public const SHIPMENT_BUCKETS_SUPPLIER = ['all_open', 'drafts', 'late', 'in_transit', 'arrived'];

    private const OPEN_PO_STATUSES = ['active', 'overdue', 'waiting_qc', 'claim_needed'];

    private const ALLOWED_DUE_DATE_COLUMNS = [
        'purchase_orders.estimated_arrival',
        'shipments.estimated_arrival_date',
    ];

    /** SQL predicates mirroring the timed-row logic in mapPurchaseOrderRow/mapShipmentRow so untimed rows stay blank in sort and filter. */
    private const DUE_TIMED_PREDICATES = [
        'purchase_orders.estimated_arrival' => "purchase_orders.status IN ('active', 'overdue') AND purchase_orders.actual_arrival IS NULL AND purchase_orders.estimated_arrival IS NOT NULL",
        'shipments.estimated_arrival_date' => "shipments.status = 'submitted' AND shipments.estimated_arrival_date IS NOT NULL",
    ];

    /** Order of entries within one day: what arrived before what is expected. */
    private const KIND_ORDER = ['shipment_arrival' => 0, 'po_arrival' => 1, 'shipment_estimate' => 2, 'po_estimate' => 3];

    /**
     * 360 KPI tile counts for the Purchase Orders arrival schedule tab.
     *
     * @return array{counts: array<string, int>, completed: int}
     */
    public function purchaseOrderSummary(ArrivalScheduleViewer $viewer, string $search, ?CarbonImmutable $today = null): array
    {
        $today ??= BusinessTime::today();
        $overdue = $this->applyPurchaseOrderBucket($this->purchaseOrders($viewer, $search), 'overdue', $today)->count();
        $dueSoon = $this->applyPurchaseOrderBucket($this->purchaseOrders($viewer, $search), 'due_7_days', $today)->count();
        $active = $this->applyPurchaseOrderBucket($this->purchaseOrders($viewer, $search), 'active', $today)->count();
        $waitingQc = $this->applyPurchaseOrderBucket($this->purchaseOrders($viewer, $search), 'waiting_qc', $today)->count();
        $claimNeeded = $this->applyPurchaseOrderBucket($this->purchaseOrders($viewer, $search), 'claim_needed', $today)->count();
        $completed = $this->applyPurchaseOrderBucket($this->purchaseOrders($viewer, $search), 'completed', $today)->count();

        return [
            'counts' => [
                'all_open' => $overdue + $active + $waitingQc + $claimNeeded,
                'overdue' => $overdue,
                'due_7_days' => $dueSoon,
                'active' => $active,
                'waiting_qc' => $waitingQc,
                'claim_needed' => $claimNeeded,
            ],
            'completed' => $completed,
        ];
    }

    /**
     * 360 KPI tile counts for the Shipments arrival schedule tab.
     * Drafts are a supplier's own unfinished work, so only that supplier gets the tile.
     *
     * @return array<string, int>
     */
    public function shipmentSummary(ArrivalScheduleViewer $viewer, string $search, ?CarbonImmutable $today = null): array
    {
        $today ??= BusinessTime::today();
        $counts = [];
        $total = 0;

        $keys = $viewer->isSupplier ? ['drafts', 'late', 'in_transit', 'arrived'] : ['late', 'in_transit', 'arrived'];
        foreach ($keys as $key) {
            $count = $this->applyShipmentBucket($this->shipments($viewer, $search), $key, $viewer, $today)->count();
            $counts[$key] = $count;
            $total += $count;
        }

        return ['all_open' => $total, ...$counts];
    }

    /** Base query for the Purchase Orders server-mode AG Grid (zero price/amount columns). */
    public function purchaseOrderGridQuery(
        ArrivalScheduleViewer $viewer,
        string $search,
        string $bucket = 'all_open',
        ?CarbonImmutable $today = null,
    ): Builder {
        $today ??= BusinessTime::today();
        $resolvedBucket = in_array($bucket, self::PO_BUCKETS, true) ? $bucket : 'all_open';
        $query = $this->printable($this->purchaseOrders($viewer, $search), $viewer)->withCount('awards');

        return $this->applyPurchaseOrderBucket($query, $resolvedBucket, $today);
    }

    /** Base query for the Shipments server-mode AG Grid (zero price/amount columns). */
    public function shipmentGridQuery(
        ArrivalScheduleViewer $viewer,
        string $search,
        string $bucket = 'all_open',
        ?CarbonImmutable $today = null,
    ): Builder {
        $today ??= BusinessTime::today();
        $allowed = $viewer->isSupplier ? self::SHIPMENT_BUCKETS_SUPPLIER : self::SHIPMENT_BUCKETS_PURCHASING;
        $resolvedBucket = in_array($bucket, $allowed, true) ? $bucket : 'all_open';
        $query = $this->printable($this->shipments($viewer, $search), $viewer)->withCount('items');

        return $this->applyShipmentBucket($query, $resolvedBucket, $viewer, $today);
    }

    /** Default grid ordering: earliest estimate first (NULL last), or latest arrival first for arrived/completed. */
    public function applyDefaultGridOrder(Builder $query, string $bucket, string $estimateColumn, string $actualColumn): void
    {
        if (in_array($bucket, ['arrived', 'completed'], true)) {
            $query->orderByRaw($actualColumn.' IS NULL')
                ->orderByDesc($actualColumn)
                ->orderByDesc($query->getModel()->getQualifiedKeyName());

            return;
        }

        $this->earliestFirst($query, $estimateColumn);
    }

    /** Parameterized DATEDIFF sort for `due_days` with untimed or NULL-date rows always sorted last. */
    public function applyDueDaysSort(Builder $query, string $dateColumn, string $direction, CarbonImmutable $today): void
    {
        $timedSql = $this->dueTimedPredicate($dateColumn);
        $dir = strtolower($direction) === 'desc' ? 'DESC' : 'ASC';

        $query->orderByRaw("CASE WHEN ({$timedSql}) THEN 0 ELSE 1 END ASC")
            ->orderByRaw("CASE WHEN ({$timedSql}) THEN DATEDIFF({$dateColumn}, ?) ELSE NULL END {$dir}", [$today->toDateString()]);
    }

    /** Parameterized DATEDIFF numeric filter for `due_days`, restricted to timed rows whose cell renders a value. */
    public function applyDueDaysFilter(Builder $query, string $dateColumn, GridFilterCriterion $criterion, CarbonImmutable $today): void
    {
        $timedSql = $this->dueTimedPredicate($dateColumn);
        $op = $criterion->op;
        $todayIso = $today->toDateString();

        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw("NOT ({$timedSql})");

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereRaw("({$timedSql})");

            return;
        }

        if ($op === GridFilterCriterion::OP_IN) {
            $days = array_values(array_unique(array_map(
                static fn (string $v): int => (int) $v,
                array_filter($criterion->values, static fn (string $v): bool => $v !== '' && is_numeric($v)),
            )));
            if ($days === []) {
                return;
            }
            $placeholders = implode(', ', array_fill(0, count($days), '?'));
            $query->whereRaw("({$timedSql})")
                ->whereRaw("DATEDIFF({$dateColumn}, ?) IN ({$placeholders})", [$todayIso, ...$days]);

            return;
        }

        if ($op === GridFilterCriterion::OP_BETWEEN) {
            $hasFrom = $criterion->val !== null && $criterion->val !== '' && is_numeric($criterion->val);
            $hasTo = $criterion->valTo !== null && $criterion->valTo !== '' && is_numeric($criterion->valTo);
            if ($hasFrom || $hasTo) {
                $query->whereRaw("({$timedSql})");
            }
            if ($hasFrom) {
                $query->whereRaw("DATEDIFF({$dateColumn}, ?) >= ?", [$todayIso, (int) $criterion->val]);
            }
            if ($hasTo) {
                $query->whereRaw("DATEDIFF({$dateColumn}, ?) <= ?", [$todayIso, (int) $criterion->valTo]);
            }

            return;
        }

        if ($criterion->val === null || $criterion->val === '' || ! is_numeric($criterion->val)) {
            return;
        }

        $sqlOp = match ($op) {
            GridFilterCriterion::OP_EQ => '=',
            GridFilterCriterion::OP_NEQ => '!=',
            GridFilterCriterion::OP_GT => '>',
            GridFilterCriterion::OP_GTE => '>=',
            GridFilterCriterion::OP_LT => '<',
            GridFilterCriterion::OP_LTE => '<=',
            default => null,
        };
        if ($sqlOp === null) {
            return;
        }

        $query->whereRaw("({$timedSql})")
            ->whereRaw("DATEDIFF({$dateColumn}, ?) {$sqlOp} ?", [$todayIso, (int) $criterion->val]);
    }

    /**
     * Build a non-color-only typed grid cell for signed `due_days` (-N late, 0 due today, +N left).
     *
     * @return array<string, mixed>
     */
    public function dueDaysCell(?CarbonInterface $estimate, bool $timed, CarbonImmutable $today): array
    {
        if (! $timed || $estimate === null) {
            return GridCells::text(null);
        }

        $days = (int) $today->diffInDays(CarbonImmutable::parse($estimate->toDateString(), BusinessTime::tz()), false);

        if ($days < 0) {
            return GridCells::status(
                raw: (string) $days,
                label: trans_choice('arrival_schedule.card.late', abs($days), ['count' => abs($days)]),
                tone: 'error',
                icon: 'clock-alert',
            );
        }

        if ($days === 0) {
            return GridCells::status(
                raw: '0',
                label: __('arrival_schedule.card.due_today'),
                tone: 'info',
                icon: 'clock',
            );
        }

        return GridCells::status(
            raw: (string) $days,
            label: trans_choice('arrival_schedule.card.left', $days, ['count' => $days]),
            tone: $days <= self::DUE_SOON_DAYS ? 'warning' : 'neutral',
            icon: $days <= self::DUE_SOON_DAYS ? 'clock' : null,
        );
    }

    /**
     * One month of expected and recorded arrivals.
     *
     * @return array{
     *     days: array<string, list<array{kind: string, record: PurchaseOrder|Shipment, superseded: bool}>>,
     *     holidays: Collection<string, Collection<int, BusinessHoliday>>,
     *     withoutEstimate: array{total: int, records: Collection<int, PurchaseOrder>}
     * }
     */
    public function calendar(ArrivalScheduleViewer $viewer, string $search, CarbonImmutable $month): array
    {
        $range = [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()];
        $entries = [];

        $estimates = $this->printable($this->purchaseOrders($viewer, $search), $viewer)
            ->where('purchase_orders.status', '!=', 'cancelled')
            ->whereBetween('purchase_orders.estimated_arrival', $range)
            // The order estimate stays visible but must say that a shipment carries its own date.
            ->withExists(['shipmentItems as has_dated_shipment' => fn (Builder $line) => $line
                ->whereHas('shipment', fn (Builder $shipment) => $shipment
                    ->whereIn('status', [Shipment::STATUS_SUBMITTED, Shipment::STATUS_ARRIVED])
                    ->whereNotNull('estimated_arrival_date'))])
            ->get();
        foreach ($estimates as $order) {
            $entries[] = [$order->estimated_arrival, 'po_estimate', $order, (bool) $order->has_dated_shipment];
        }

        $arrivals = $this->printable($this->purchaseOrders($viewer, $search), $viewer)
            ->where('purchase_orders.status', '!=', 'cancelled')
            ->whereBetween('purchase_orders.actual_arrival', $range)
            // A shipment arrival on the same day is the same event: list it once, as the shipment.
            ->whereDoesntHave('shipmentItems', fn (Builder $line) => $line
                ->whereHas('shipment', fn (Builder $shipment) => $shipment
                    ->where('status', Shipment::STATUS_ARRIVED)
                    ->whereColumn('shipments.actual_arrival_date', 'purchase_orders.actual_arrival')))
            ->get();
        foreach ($arrivals as $order) {
            $entries[] = [$order->actual_arrival, 'po_arrival', $order, false];
        }

        $expected = $this->printable($this->shipments($viewer, $search), $viewer)
            ->whereIn('shipments.status', [Shipment::STATUS_SUBMITTED, Shipment::STATUS_ARRIVED])
            ->whereBetween('shipments.estimated_arrival_date', $range)
            ->get();
        foreach ($expected as $shipment) {
            $entries[] = [$shipment->estimated_arrival_date, 'shipment_estimate', $shipment, false];
        }

        $received = $this->printable($this->shipments($viewer, $search), $viewer)
            ->where('shipments.status', Shipment::STATUS_ARRIVED)
            ->whereBetween('shipments.actual_arrival_date', $range)
            ->get();
        foreach ($received as $shipment) {
            $entries[] = [$shipment->actual_arrival_date, 'shipment_arrival', $shipment, false];
        }

        $days = collect($entries)
            ->sortBy(fn (array $entry) => [self::KIND_ORDER[$entry[1]], $entry[2]->po_number ?? $entry[2]->shipment_number])
            ->groupBy(fn (array $entry) => $entry[0]->toDateString())
            ->map(fn (Collection $day) => $day->map(fn (array $entry) => ['kind' => $entry[1], 'record' => $entry[2], 'superseded' => $entry[3]])->values()->all())
            ->sortKeys()
            ->all();

        $open = $this->purchaseOrders($viewer, $search)
            ->whereIn('purchase_orders.status', self::OPEN_PO_STATUSES)
            ->whereNull('purchase_orders.estimated_arrival');

        return [
            'days' => $days,
            'holidays' => BusinessHoliday::query()->whereBetween('date', $range)->orderBy('date')->orderBy('id')
                ->get(['date', 'name', 'is_closed'])
                ->groupBy(fn (BusinessHoliday $holiday) => $holiday->date->toDateString()),
            'withoutEstimate' => [
                'total' => (clone $open)->count(),
                'records' => $this->printable($open, $viewer)->orderBy('purchase_orders.id')->limit(self::CARD_LIMIT)->get(),
            ],
        ];
    }

    private function applyPurchaseOrderBucket(Builder $query, string $bucket, CarbonImmutable $today): Builder
    {
        return match ($bucket) {
            'overdue' => PurchaseOrder::whereOverdue($query),
            'due_7_days' => $query->where('purchase_orders.status', 'active')
                ->whereNot(fn (Builder $overdue) => PurchaseOrder::whereOverdue($overdue))
                ->whereBetween('purchase_orders.estimated_arrival', [
                    $today->toDateString(),
                    $today->addDays(self::DUE_SOON_DAYS)->toDateString(),
                ]),
            'active' => $query->where('purchase_orders.status', 'active')
                ->whereNot(fn (Builder $overdue) => PurchaseOrder::whereOverdue($overdue)),
            'waiting_qc' => $query->where('purchase_orders.status', 'waiting_qc'),
            'claim_needed' => $query->where('purchase_orders.status', 'claim_needed'),
            'completed' => $query->where('purchase_orders.status', 'completed'),
            default => $query->whereIn('purchase_orders.status', self::OPEN_PO_STATUSES),
        };
    }

    private function applyShipmentBucket(Builder $query, string $bucket, ArrivalScheduleViewer $viewer, CarbonImmutable $today): Builder
    {
        $cutoff = $today->subDays(self::ARRIVED_WINDOW_DAYS)->toDateString();
        $todayIso = $today->toDateString();

        return match ($bucket) {
            'drafts' => $viewer->isSupplier
                ? $query->where('shipments.status', Shipment::STATUS_DRAFT)
                : $query->whereRaw('1 = 0'),
            'late' => $query->where('shipments.status', Shipment::STATUS_SUBMITTED)
                ->where('shipments.estimated_arrival_date', '<', $todayIso),
            'in_transit' => $query->where('shipments.status', Shipment::STATUS_SUBMITTED)
                ->where(fn (Builder $due) => $due
                    ->whereNull('shipments.estimated_arrival_date')
                    ->orWhere('shipments.estimated_arrival_date', '>=', $todayIso)),
            'arrived' => $query->where('shipments.status', Shipment::STATUS_ARRIVED)
                ->where('shipments.actual_arrival_date', '>=', $cutoff),
            default => $query->where(function (Builder $open) use ($viewer, $cutoff): void {
                $open->where('shipments.status', Shipment::STATUS_SUBMITTED)
                    ->orWhere(fn (Builder $arrived) => $arrived
                        ->where('shipments.status', Shipment::STATUS_ARRIVED)
                        ->where('shipments.actual_arrival_date', '>=', $cutoff));
                if ($viewer->isSupplier) {
                    $open->orWhere('shipments.status', Shipment::STATUS_DRAFT);
                }
            }),
        };
    }

    private function dueTimedPredicate(string $column): string
    {
        if (! in_array($column, self::ALLOWED_DUE_DATE_COLUMNS, true)) {
            throw new InvalidArgumentException("Unsupported arrival due date column [{$column}].");
        }

        return self::DUE_TIMED_PREDICATES[$column];
    }

    private function purchaseOrders(ArrivalScheduleViewer $viewer, string $search): Builder
    {
        $query = PurchaseOrder::query();
        if ($viewer->supplierId !== null) {
            $query->where('purchase_orders.supplier_id', $viewer->supplierId);
        }
        if ($search !== '') {
            $like = $this->like($search);
            $query->where(fn (Builder $match) => $match
                ->where('purchase_orders.po_number', 'like', $like)
                ->orWhereHas('shipmentItems.shipment', fn (Builder $shipment) => $this->visibleShipments($shipment, $viewer)
                    ->where('shipments.shipment_number', 'like', $like)));
        }

        return $query;
    }

    private function shipments(ArrivalScheduleViewer $viewer, string $search): Builder
    {
        $query = $this->visibleShipments(Shipment::query(), $viewer);
        if ($search !== '') {
            $like = $this->like($search);
            $query->where(fn (Builder $match) => $match
                ->where('shipments.shipment_number', 'like', $like)
                ->orWhereHas('items.purchaseOrder', function (Builder $order) use ($viewer, $like) {
                    if ($viewer->supplierId !== null) {
                        $order->where('purchase_orders.supplier_id', $viewer->supplierId);
                    }
                    $order->where('purchase_orders.po_number', 'like', $like);
                }));
        }

        return $query;
    }

    /** Cancelled shipments are on no schedule; drafts belong to their supplier alone. */
    private function visibleShipments(Builder $query, ArrivalScheduleViewer $viewer): Builder
    {
        if ($viewer->supplierId !== null) {
            $query->where('shipments.supplier_id', $viewer->supplierId);
        }

        return $query->whereIn('shipments.status', $viewer->isSupplier
            ? [Shipment::STATUS_DRAFT, Shipment::STATUS_SUBMITTED, Shipment::STATUS_ARRIVED]
            : [Shipment::STATUS_SUBMITTED, Shipment::STATUS_ARRIVED]);
    }

    /** Only the columns the arrival schedule displays, so no amount or price is ever loaded. */
    private function printable(Builder $query, ArrivalScheduleViewer $viewer): Builder
    {
        $columns = $query->getModel() instanceof PurchaseOrder
            ? ['id', 'supplier_id', 'po_number', 'status', 'estimated_arrival', 'actual_arrival']
            : ['id', 'supplier_id', 'shipment_number', 'status', 'estimated_arrival_date', 'actual_arrival_date'];
        $query->select(array_map($query->qualifyColumn(...), $columns));

        if (! $viewer->isSupplier) {
            $query->with(['supplier:id,name', 'supplier.supplier:id,user_id,company_name']);
        }

        return $query;
    }

    /** Earliest date first, records without one last. */
    private function earliestFirst(Builder $query, string $column): Builder
    {
        return $query->orderByRaw($column.' IS NULL')->orderBy($column)->orderBy($query->getModel()->getQualifiedKeyName());
    }

    /** The typed text is matched literally: LIKE wildcards in it are escaped. */
    private function like(string $search): string
    {
        return '%'.addcslashes($search, '\\%_').'%';
    }
}
