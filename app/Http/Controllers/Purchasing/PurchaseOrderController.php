<?php

namespace App\Http\Controllers\Purchasing;

use App\Enums\PurchaseOrderStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Export\Filters\PurchaseOrderExportFilters;
use App\Http\Requests\Procurement\ShortClosePurchaseOrderRequest;
use App\Models\MaterialClaim;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\User;
use App\Services\MaterialProgressService;
use App\Services\NotificationService;
use App\Services\Procurement\PoAcknowledgementService;
use App\Services\Procurement\PurchaseOrderDeliveryMetricsService;
use App\Services\Procurement\PurchaseOrderShortCloseService;
use App\Services\Procurement\PurchaseOrderStateEngine;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridCriterionNormalizer;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\HashidCodec;
use App\Support\Money;
use App\Support\Negotiation\NegotiationPresenter;
use App\Support\NotificationCategory;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\ServerTabsResponse;
use App\Support\StatusHelper;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PurchaseOrderController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * List all POs.
     */
    public function index(Request $request, UserPreferenceService $preferences, RegionalDisplayFormatter $regionalFormatter)
    {
        $filters = PurchaseOrderExportFilters::validated($request, index: true);

        $suppliers = User::importEligible()
            ->orWhereIn('id', DB::table('purchase_orders')->distinct()->pluck('supplier_id'))
            ->get();

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $tableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'purchasing.purchase_orders', $request);
        $gridColumns = $this->gridColumnDefinitions();

        // Grid-first deep links: a status link lands in the Status filter cell; criteria without a
        // column (supplier, created date) become removable scope chips sent as grid parameters.
        $initialFilters = isset($filters['status']) ? ['status' => ['op' => 'eq', 'val' => $filters['status']]] : [];
        $initialSearch = trim((string) ($filters['search'] ?? $filters['po_number'] ?? ''));
        $scopeChips = $this->indexScopeChips($filters, $suppliers, $regionalFormatter);

        return view('purchasing.po.index', compact(
            'suppliers',
            'pageSize',
            'tableViewPayload',
            'gridColumns',
            'initialFilters',
            'initialSearch',
            'scopeChips',
        ));
    }

    /**
     * @param  array<string, mixed>  $filters  Output of PurchaseOrderExportFilters::validated() (supplier already resolved).
     * @return list<array{name: string, value: string, label: string, valueLabel: string}>
     */
    private function indexScopeChips(array $filters, Collection $suppliers, RegionalDisplayFormatter $regionalFormatter): array
    {
        $chips = [];
        if (! empty($filters['supplier_id'])) {
            $supplierIds = is_array($filters['supplier_id'])
                ? array_map('intval', $filters['supplier_id'])
                : [(int) $filters['supplier_id']];
            $matchedSuppliers = collect($supplierIds)
                ->map(static fn (int $sid) => $suppliers->firstWhere('id', $sid) ?? User::query()->find($sid))
                ->filter(static fn ($u): bool => $u instanceof User)
                ->values();
            if ($matchedSuppliers->isNotEmpty()) {
                $first = $matchedSuppliers->first();
                $valueLabel = $matchedSuppliers->count() === 1
                    ? (string) $first->name
                    : __('table.lookup.selected_summary_more', ['first' => (string) $first->name, 'count' => $matchedSuppliers->count() - 1]);
                $valueStr = $matchedSuppliers->map(static fn (User $u): string => (string) $u->getRouteKey())->implode(',');
                $chips[] = ['name' => 'supplier_id', 'value' => $valueStr, 'label' => __('purchasing.copy.supplier'), 'valueLabel' => $valueLabel];
            }
        }
        foreach (['start_date', 'end_date'] as $key) {
            if (! empty($filters[$key])) {
                $chips[] = [
                    'name' => $key,
                    'value' => (string) $filters[$key],
                    'label' => __('purchasing.copy.'.$key),
                    'valueLabel' => (string) $regionalFormatter->date(BusinessTime::parseDate((string) $filters[$key])),
                ];
            }
        }

        return $chips;
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Purchasing Purchase Orders.
     */
    public function gridData(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        $filters = PurchaseOrderExportFilters::validated($request, index: true);
        $gridRequest = GridRequest::fromHttpRequest($request);
        $columnMap = $this->gridColumnMap();

        // Compute exact filtered count & IDR totals in a single pass (cached 60s by filter-hash + version).
        $filteredTotals = GridQueryApplier::applySearchAndFilters(
            $this->buildBaseFilterQuery($filters),
            $gridRequest,
            $columnMap,
        );
        $totalsSnapshot = $this->resolveFilteredIdrTotalsSnapshot(
            $filteredTotals['query'],
            $filters,
            $gridRequest->search,
            $filteredTotals['applied_filters'],
        );

        $needsTotalIdrJoin = isset($gridRequest->filters['total_idr'])
            || collect($gridRequest->sort)->contains(static fn (array $entry): bool => ($entry['col'] ?? '') === 'total_idr');

        $baseQuery = $this->buildIndexQuery($filters, $needsTotalIdrJoin);

        $page = GridQueryApplier::apply(
            query: $baseQuery,
            request: $gridRequest,
            columns: $columnMap,
            defaultOrder: static function (Builder $q): void {
                $q->orderBy('purchase_orders.created_at', 'desc');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('purchase_orders.id', 'desc');
            },
            precomputedTotal: $totalsSnapshot['total_rows'],
        );

        if (! $needsTotalIdrJoin) {
            PurchaseOrder::hydrateResolvedTotalIdr($page->rows);
        }

        $totals = $this->formatFilteredIdrTotals($totalsSnapshot, $regionalFormatter);

        $rows = $page->rows->map(function (PurchaseOrder $po) use ($request, $regionalFormatter): array {
            $detailUrl = PortalPath::httpPath(PurchasingNavigation::toRoute('purchasing.purchase-orders.show', $po, false), $request);
            $periods = $po->quotations
                ->map(static fn ($q): ?string => $q->purchaseRequisition?->period?->display_label)
                ->filter()
                ->unique()
                ->values();

            $periodDisplay = $periods->count() > 1
                ? $periods->first().' +'.($periods->count() - 1)
                : ($periods->first() ?? '—');
            $periodTooltip = $periods->count() > 1 ? $periods->implode(', ') : null;

            $notes = trim((string) preg_replace('/\s+/u', ' ', (string) $po->notes));

            if ($po->resolved_total_idr === null) {
                $totalCell = GridCells::money(
                    raw: null,
                    formatted: '— ('.__('purchasing.copy.exchange_rate_unavailable').')',
                    currency: 'IDR',
                    scale: 0,
                    unavailable: true,
                    unavailableLabel: __('purchasing.copy.exchange_rate_unavailable'),
                );
            } else {
                $normalizedIdr = Money::normalize((string) $po->resolved_total_idr, 2);
                $totalCell = GridCells::money(
                    raw: $normalizedIdr,
                    formatted: 'Rp '.$regionalFormatter->money($normalizedIdr, 0, 'indonesian'),
                    currency: 'IDR',
                    scale: 2,
                );
            }

            $effectiveStatusRaw = $po->is_overdue ? 'overdue' : (string) $po->status;
            $statusCell = GridCells::status(
                raw: $effectiveStatusRaw,
                label: StatusHelper::poLabel($po->status, $po->is_overdue, $po->has_active_shipments),
                tone: StatusHelper::poTone($po->status, $po->is_overdue, $po->has_active_shipments),
            );

            $arrivalMeta = StatusHelper::poArrivalMeta(
                $po->estimated_arrival,
                $po->is_overdue,
                $po->status,
                $po->actual_arrival,
            );
            $arrivalFormatted = $po->estimated_arrival ? $regionalFormatter->date($po->estimated_arrival, 'human') : '—';
            $arrivalTooltip = trim($arrivalMeta['label'].($arrivalMeta['description'] ? ' — '.$arrivalMeta['description'] : ''));

            $actions = [
                GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: $detailUrl,
                    primary: true,
                    icon: 'eye',
                ),
            ];

            if ($po->status === 'claim_needed') {
                if ($po->active_claim_id) {
                    $actions[] = GridAction::make(
                        key: 'view_claim',
                        label: __('purchasing.copy.view_active_claim'),
                        url: PortalPath::httpPath(PurchasingNavigation::toRoute('purchasing.claims.show', HashidCodec::encode((int) $po->active_claim_id), false), $request),
                        tone: 'danger',
                        icon: 'shield-alert',
                    );
                } elseif ($po->latest_ng_inspection_id) {
                    $actions[] = GridAction::make(
                        key: 'create_claim',
                        label: __('purchasing.copy.submit_material_claim'),
                        url: PortalPath::httpPath(PurchasingNavigation::toRoute('purchasing.claims.create', HashidCodec::encode((int) $po->latest_ng_inspection_id), false), $request),
                        tone: 'danger',
                        icon: 'shield-alert',
                    );
                }
            }

            $actions[] = GridAction::make(
                key: 'print_pdf',
                label: __('purchasing.copy.print_pdf'),
                url: PortalPath::routePath('shared.pdf.purchase-order', $po, $request),
                icon: 'printer',
            );

            return GridResponse::row(
                id: $po->getRouteKey(),
                cells: [
                    'po_number' => GridCells::link($po->po_number, $detailUrl),
                    'supplier_name' => GridCells::text($po->supplier?->name, $po->supplier?->name ?? '—'),
                    'period_name' => GridCells::text($periods->first(), $periodDisplay, $periodTooltip),
                    'pr_reference' => GridCells::text($po->pr_reference !== '-' ? $po->pr_reference : null, $po->pr_reference !== '-' ? $po->pr_reference : '—'),
                    'remark' => GridCells::text($notes !== '' ? $notes : null, $notes !== '' ? $notes : '—'),
                    'total_idr' => $totalCell,
                    'status' => $statusCell,
                    'estimated_arrival' => GridCells::date($po->estimated_arrival, $arrivalFormatted, $arrivalTooltip !== '' ? $arrivalTooltip : null),
                ],
                actions: $actions,
                mmtUrl: PortalPath::routePath('purchasing.purchase-orders.satellite', $po, $request),
                mmtRef: (string) $po->po_number,
                smartPanelUrl: PortalPath::routePath('context-panel.show', ['entityType' => 'import-po', 'hash' => $po->getRouteKey()], $request),
            );
        })->values()->all();

        $hashids = array_map(static fn (array $row): string => $row['id'], $rows);
        PurchasingNavigation::rememberRecordWindow('purchasing.purchase-orders.index', $hashids);

        return new GridResponse(
            page: $page,
            rows: $rows,
            totals: $totals,
        );
    }

    /**
     * Minimal filtered base query used for accurate filtered aggregate totals.
     *
     * @param  array<string, mixed>  $filters
     */
    private function buildBaseFilterQuery(array $filters): Builder
    {
        $query = PurchaseOrder::query()
            ->select(['purchase_orders.id'])
            ->joinResolvedTotalIdr();
        PurchaseOrderExportFilters::apply($query, $filters);

        return $query;
    }

    /**
     * Full index query used by `gridData()`.
     *
     * @param  array<string, mixed>  $filters
     */
    private function buildIndexQuery(array $filters, bool $includeTotalIdr = true): Builder
    {
        $query = PurchaseOrder::query()
            ->select([
                'purchase_orders.id',
                'purchase_orders.supplier_id',
                'purchase_orders.po_number',
                'purchase_orders.status',
                'purchase_orders.estimated_arrival',
                'purchase_orders.actual_arrival',
                'purchase_orders.notes',
                'purchase_orders.created_at',
            ]);

        if ($includeTotalIdr) {
            $query->withResolvedTotalIdr();
        }

        $query->with([
            'supplier:id,name',
            'quotations:id,pr_id',
            'quotations.purchaseRequisition:id,period_id,pr_number',
            'quotations.purchaseRequisition.period:id,name,month,year',
        ])
            ->selectSub(
                MaterialClaim::query()
                    ->select('material_claims.id')
                    ->whereColumn('material_claims.po_id', 'purchase_orders.id')
                    ->whereIn('material_claims.status', ['pending', 'responded', 'escalated'])
                    ->latest('material_claims.created_at')
                    ->limit(1),
                'active_claim_id',
            )
            ->selectSub(
                QcInspection::query()
                    ->select('qc_inspections.id')
                    ->whereColumn('qc_inspections.po_id', 'purchase_orders.id')
                    ->where('qc_inspections.status', 'ng')
                    // PUR-08: only an NG inspection without any claim (soft-deleted ones included)
                    // can open a claim; claims.store rejects the others.
                    ->whereNotExists(fn ($claims) => $claims->selectRaw('1')
                        ->from('material_claims')
                        ->whereColumn('material_claims.inspection_id', 'qc_inspections.id'))
                    ->latest('qc_inspections.inspected_at')
                    ->limit(1),
                'latest_ng_inspection_id',
            );

        PurchaseOrderExportFilters::apply($query, $filters);
        // PUR-08: is_overdue reads this flag instead of querying per row.
        $query->withExists('shipmentItems as has_shipment_items');
        // E7: Distinguish Active POs with vs without an active/arrived shipment.
        $query->withExists([
            'shipmentItems as has_active_shipments' => fn ($q) => $q->whereHas(
                'shipment',
                fn ($s) => $s->whereIn('status', [Shipment::STATUS_SUBMITTED, Shipment::STATUS_ARRIVED])
            ),
        ]);

        return $query;
    }

    private function gridColumnMap(): GridColumnMap
    {
        $totalIdrExpr = PurchaseOrder::resolvedTotalIdrJoinExpression();

        return GridColumnMap::make([
            GridColumn::text(
                key: 'po_number',
                dbColumn: 'purchase_orders.po_number',
                sortable: true,
                filterable: true,
            ),
            GridColumn::text(
                key: 'supplier_name',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw('(SELECT u.name FROM users AS u WHERE u.id = purchase_orders.supplier_id LIMIT 1) '.$direction);
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    self::applyRelatedTextCriterion($q, 'supplier', 'users.name', $criterion);
                },
            ),
            GridColumn::text(
                key: 'period_name',
                sortable: false,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    self::applyPeriodDisplayCriterion($q, $criterion);
                },
            ),
            GridColumn::text(
                key: 'pr_reference',
                sortable: false,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    self::applyRelatedTextCriterion($q, 'quotations.purchaseRequisition', 'purchase_requisitions.pr_number', $criterion);
                },
            ),
            GridColumn::text(
                key: 'remark',
                dbColumn: 'purchase_orders.notes',
                sortable: false,
                filterable: true,
            ),
            GridColumn::number(
                key: 'total_idr',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($totalIdrExpr): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->joinResolvedTotalIdr();
                    $q->orderByRaw("(({$totalIdrExpr}) IS NULL) ASC, ({$totalIdrExpr}) {$direction}");
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($totalIdrExpr): void {
                    $q->joinResolvedTotalIdr();
                    self::applySubqueryNumericCriterion($q, $totalIdrExpr, [], $criterion);
                },
            ),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'purchase_orders.status',
                allowedValues: ['active', 'waiting_qc', 'claim_needed', 'overdue', 'completed', 'cancelled'],
                sortable: true,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    self::applyPoStatusCriterion($q, $criterion);
                },
            ),
            GridColumn::date(
                key: 'estimated_arrival',
                dbColumn: 'purchase_orders.estimated_arrival',
                sortable: true,
                filterable: true,
            ),
            GridColumn::datetime(
                key: 'created_at',
                dbColumn: 'purchase_orders.created_at',
                sortable: true,
                filterable: false,
            ),
        ]);
    }

    /**
     * Declarative column metadata passed to `<x-ui.ag-grid>` on `purchasing/po/index`.
     *
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(): array
    {
        return [
            [
                'field' => 'po_number',
                'headerName' => __('purchasing.copy.po_number'),
                'type' => 'link',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'text',
                'width' => 176,
                'minWidth' => 140,
            ],
            [
                'field' => 'supplier_name',
                'headerName' => __('purchasing.copy.supplier'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'flex' => 1.2,
                'minWidth' => 170,
            ],
            [
                'field' => 'period_name',
                'headerName' => __('purchasing.copy.period'),
                'type' => 'text',
                'sortable' => false,
                'filter' => 'text',
                'width' => 148,
                'minWidth' => 120,
            ],
            [
                'field' => 'pr_reference',
                'headerName' => __('purchasing.copy.reference_pr'),
                'type' => 'text',
                'sortable' => false,
                'filter' => 'text',
                'width' => 168,
                'minWidth' => 130,
            ],
            [
                'field' => 'remark',
                'headerName' => __('purchasing.copy.remark'),
                'type' => 'text',
                'sortable' => false,
                'filter' => 'text',
                'flex' => 1.3,
                'minWidth' => 160,
            ],
            [
                'field' => 'total_idr',
                'headerName' => __('purchasing.copy.total_idr'),
                'type' => 'money',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 172,
                'minWidth' => 144,
            ],
            [
                'field' => 'status',
                'headerName' => __('purchasing.copy.status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'width' => 172,
                'minWidth' => 144,
                'filterOptions' => [
                    ['value' => 'active', 'label' => __('purchasing.copy.active')],
                    ['value' => 'waiting_qc', 'label' => __('purchasing.copy.waiting_qc')],
                    ['value' => 'claim_needed', 'label' => __('purchasing.copy.claim_needed')],
                    ['value' => 'overdue', 'label' => __('purchasing.copy.overdue')],
                    ['value' => 'completed', 'label' => __('purchasing.copy.completed')],
                    ['value' => 'cancelled', 'label' => __('purchasing.copy.cancelled')],
                ],
            ],
            [
                'field' => 'estimated_arrival',
                'headerName' => __('purchasing.copy.estimated_arrival'),
                'type' => 'date',
                'sortable' => true,
                'filter' => 'date',
                'width' => 152,
                'minWidth' => 132,
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
                'sortable' => false,
                'filter' => false,
                'width' => 144,
                'minWidth' => 124,
            ],
        ];
    }

    /**
     * Compute filtered row count and exact DECIMAL IDR aggregate in a single LEFT JOIN pass,
     * cached for 60s keyed by filter-hash + write-invalidated cache version.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, GridFilterCriterion>  $appliedFilters
     * @return array{total_rows: int, sum_idr: string, available_count: int, unavailable_count: int}
     */
    private function resolveFilteredIdrTotalsSnapshot(
        Builder $filteredQuery,
        array $filters,
        string $search,
        array $appliedFilters,
    ): array {
        $cacheKey = 'po:grid_totals:v1:purchasing:'.PurchaseOrder::totalsCacheVersion().':'.sha1(json_encode([
            'filters' => $filters,
            'search' => $search,
            'qbe' => $appliedFilters,
        ], JSON_THROW_ON_ERROR));

        return Cache::remember($cacheKey, now()->addSeconds(60), static function () use ($filteredQuery): array {
            $expr = PurchaseOrder::resolvedTotalIdrJoinExpression();
            $aggQuery = (clone $filteredQuery)
                ->reorder()
                ->joinResolvedTotalIdr()
                ->toBase();
            $aggQuery->columns = [];

            $agg = $aggQuery
                ->selectRaw('COUNT(*) AS total_rows')
                ->selectRaw("COALESCE(SUM(CASE WHEN ({$expr}) IS NOT NULL THEN ({$expr}) ELSE 0 END), 0) AS sum_idr")
                ->selectRaw("COALESCE(SUM(CASE WHEN ({$expr}) IS NOT NULL THEN 1 ELSE 0 END), 0) AS available_count")
                ->selectRaw("COALESCE(SUM(CASE WHEN ({$expr}) IS NULL THEN 1 ELSE 0 END), 0) AS unavailable_count")
                ->first();

            return [
                'total_rows' => (int) ($agg->total_rows ?? 0),
                'sum_idr' => Money::normalize((string) ($agg->sum_idr ?? '0'), 4),
                'available_count' => (int) ($agg->available_count ?? 0),
                'unavailable_count' => (int) ($agg->unavailable_count ?? 0),
            ];
        });
    }

    /**
     * @param  array{total_rows: int, sum_idr: string, available_count: int, unavailable_count: int}  $snapshot
     * @return array<string, array<string, mixed>>
     */
    private function formatFilteredIdrTotals(array $snapshot, RegionalDisplayFormatter $regionalFormatter): array
    {
        if ($snapshot['total_rows'] <= 0) {
            return [];
        }

        $availableCount = $snapshot['available_count'];
        $unavailableCount = $snapshot['unavailable_count'];

        if ($availableCount === 0 && $unavailableCount > 0) {
            $totalMoneyCell = GridCells::money(
                raw: null,
                formatted: '— ('.__('purchasing.copy.exchange_rate_unavailable').')',
                currency: 'IDR',
                scale: 0,
                unavailable: true,
                unavailableLabel: __('purchasing.copy.exchange_rate_unavailable'),
            );
        } else {
            $normalizedSum = Money::normalize($snapshot['sum_idr'], 2);
            $totalMoneyCell = GridCells::money(
                raw: $normalizedSum,
                formatted: 'Rp '.$regionalFormatter->money($normalizedSum, 0, 'indonesian'),
                currency: 'IDR',
                scale: 2,
            );
            if ($unavailableCount > 0) {
                $totalMoneyCell['tooltip'] = __('table.totals.partial_rate_hint', ['count' => $unavailableCount]);
            }
        }

        return [
            'po_number' => GridCells::text(__('table.totals.filtered_total')),
            'total_idr' => $totalMoneyCell,
        ];
    }

    private static function applyRelatedTextCriterion(Builder $query, string $relation, string $column, GridFilterCriterion $criterion): void
    {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereDoesntHave($relation, static function (Builder $rel) use ($column): void {
                $rel->whereNotNull($column)->where($column, '!=', '');
            });

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereHas($relation, static function (Builder $rel) use ($column): void {
                $rel->whereNotNull($column)->where($column, '!=', '');
            });

            return;
        }
        if ($op === GridFilterCriterion::OP_IN) {
            if ($criterion->values === []) {
                return;
            }
            $query->whereHas($relation, static function (Builder $rel) use ($column, $criterion): void {
                $rel->whereIn($column, $criterion->values);
            });

            return;
        }

        $val = $criterion->val;
        if ($val === null || $val === '') {
            return;
        }

        if ($op === GridFilterCriterion::OP_NOT_CONTAINS) {
            $query->whereDoesntHave($relation, static function (Builder $rel) use ($column, $val): void {
                GridQueryApplier::applyLike($rel, $column, $val, GridFilterCriterion::OP_CONTAINS);
            });

            return;
        }
        if ($op === GridFilterCriterion::OP_NEQ) {
            $query->whereDoesntHave($relation, static function (Builder $rel) use ($column, $val): void {
                $rel->where($column, '=', $val);
            });

            return;
        }

        $query->whereHas($relation, static function (Builder $rel) use ($column, $op, $val): void {
            if ($op === GridFilterCriterion::OP_EQ) {
                $rel->where($column, '=', $val);

                return;
            }
            if (in_array($op, [GridFilterCriterion::OP_CONTAINS, GridFilterCriterion::OP_STARTS, GridFilterCriterion::OP_ENDS], true)) {
                GridQueryApplier::applyLike($rel, $column, $val, $op);
            }
        });
    }

    /**
     * Match Period QBE filters against both `periods.name` and the displayed `Period::display_label`
     * (annual `YYYY` or monthly `Name (MM/YYYY)`), compatible with MySQL 8.0 and MariaDB 11.4.
     */
    private static function applyPeriodDisplayCriterion(Builder $query, GridFilterCriterion $criterion): void
    {
        $relation = 'quotations.purchaseRequisition.period';
        $displayExpr = "CASE WHEN periods.month IS NULL THEN CAST(periods.year AS CHAR) ELSE CONCAT(COALESCE(periods.name, ''), ' (', LPAD(periods.month, 2, '0'), '/', periods.year, ')') END";
        $op = $criterion->op;

        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereDoesntHave($relation);

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereHas($relation);

            return;
        }
        if ($op === GridFilterCriterion::OP_IN) {
            if ($criterion->values === []) {
                return;
            }
            $placeholders = implode(', ', array_fill(0, count($criterion->values), '?'));
            $query->whereHas($relation, static function (Builder $rel) use ($displayExpr, $placeholders, $criterion): void {
                $rel->where(static function (Builder $sub) use ($displayExpr, $placeholders, $criterion): void {
                    $sub->whereIn('periods.name', $criterion->values)
                        ->orWhereRaw("({$displayExpr}) IN ({$placeholders})", $criterion->values);
                });
            });

            return;
        }

        $val = $criterion->val;
        if ($val === null || $val === '') {
            return;
        }

        if ($op === GridFilterCriterion::OP_EQ) {
            $query->whereHas($relation, static function (Builder $rel) use ($displayExpr, $val): void {
                $rel->where(static function (Builder $sub) use ($displayExpr, $val): void {
                    $sub->where('periods.name', '=', $val)
                        ->orWhereRaw("({$displayExpr}) = ?", [$val]);
                });
            });

            return;
        }
        if ($op === GridFilterCriterion::OP_NEQ) {
            $query->whereDoesntHave($relation, static function (Builder $rel) use ($displayExpr, $val): void {
                $rel->where(static function (Builder $sub) use ($displayExpr, $val): void {
                    $sub->where('periods.name', '=', $val)
                        ->orWhereRaw("({$displayExpr}) = ?", [$val]);
                });
            });

            return;
        }

        $escaped = GridQueryApplier::escapeLike($val, '!');
        $pattern = match ($op) {
            GridFilterCriterion::OP_CONTAINS, GridFilterCriterion::OP_NOT_CONTAINS => '%'.$escaped.'%',
            GridFilterCriterion::OP_STARTS => $escaped.'%',
            GridFilterCriterion::OP_ENDS => '%'.$escaped,
            default => null,
        };
        if ($pattern === null) {
            return;
        }

        $matcher = static function (Builder $rel) use ($displayExpr, $pattern): void {
            $rel->where(static function (Builder $sub) use ($displayExpr, $pattern): void {
                $sub->whereRaw("periods.name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("({$displayExpr}) LIKE ? ESCAPE '!'", [$pattern]);
            });
        };

        if ($op === GridFilterCriterion::OP_NOT_CONTAINS) {
            $query->whereDoesntHave($relation, $matcher);

            return;
        }

        $query->whereHas($relation, $matcher);
    }

    /**
     * @param  list<mixed>  $bindings
     */
    private static function applySubqueryNumericCriterion(Builder $query, string $subSql, array $bindings, GridFilterCriterion $criterion): void
    {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw("({$subSql}) IS NULL", $bindings);

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereRaw("({$subSql}) IS NOT NULL", $bindings);

            return;
        }

        if ($op === GridFilterCriterion::OP_IN) {
            $valid = [];
            foreach ($criterion->values as $raw) {
                $parsed = GridCriterionNormalizer::parseStrictDecimal($raw);
                if ($parsed !== null) {
                    $valid[] = $parsed;
                }
            }
            $valid = array_values(array_unique($valid));
            if ($valid === []) {
                return;
            }
            $placeholders = implode(', ', array_fill(0, count($valid), '?'));
            $query->whereRaw("({$subSql}) IN ({$placeholders})", array_merge($bindings, $valid));

            return;
        }

        if ($op === GridFilterCriterion::OP_BETWEEN) {
            $from = $criterion->val !== null ? GridCriterionNormalizer::parseStrictDecimal($criterion->val) : null;
            $to = $criterion->valTo !== null ? GridCriterionNormalizer::parseStrictDecimal($criterion->valTo) : null;
            if ($from === null && $to === null) {
                return;
            }
            $query->where(static function (Builder $sub) use ($subSql, $bindings, $from, $to): void {
                if ($from !== null) {
                    $sub->whereRaw("({$subSql}) >= ?", array_merge($bindings, [$from]));
                }
                if ($to !== null) {
                    $sub->whereRaw("({$subSql}) <= ?", array_merge($bindings, [$to]));
                }
            });

            return;
        }

        $parsed = $criterion->val !== null ? GridCriterionNormalizer::parseStrictDecimal($criterion->val) : null;
        if ($parsed === null) {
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

        if ($sqlOp !== null) {
            $query->whereRaw("({$subSql}) {$sqlOp} ?", array_merge($bindings, [$parsed]));
        }
    }

    private static function applyPoStatusCriterion(Builder $query, GridFilterCriterion $criterion): void
    {
        $allowed = ['active', 'waiting_qc', 'claim_needed', 'overdue', 'completed', 'cancelled'];
        $op = $criterion->op;

        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereNull('purchase_orders.status');

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereNotNull('purchase_orders.status');

            return;
        }

        if ($op === GridFilterCriterion::OP_IN) {
            $valid = array_values(array_intersect($criterion->values, $allowed));
            if ($valid === []) {
                return;
            }
            $includeOverdue = in_array('overdue', $valid, true);
            $plainStatuses = array_values(array_diff($valid, ['overdue']));

            $query->where(static function (Builder $sub) use ($includeOverdue, $plainStatuses): void {
                if ($plainStatuses !== []) {
                    $sub->whereIn('purchase_orders.status', $plainStatuses);
                }
                if ($includeOverdue) {
                    $sub->orWhere(static fn (Builder $ov) => PurchaseOrder::whereOverdue($ov));
                }
            });

            return;
        }

        $val = $criterion->val;
        if ($val === null || ! in_array($val, $allowed, true)) {
            return;
        }

        if ($op === GridFilterCriterion::OP_EQ) {
            if ($val === 'overdue') {
                PurchaseOrder::whereOverdue($query);
            } else {
                $query->where('purchase_orders.status', '=', $val);
            }

            return;
        }

        if ($op === GridFilterCriterion::OP_NEQ) {
            if ($val === 'overdue') {
                $query->whereNot(static fn (Builder $ov) => PurchaseOrder::whereOverdue($ov));
            } else {
                $query->where('purchase_orders.status', '!=', $val);
            }
        }
    }

    private function resolveSupplierFilter(mixed $value): ?User
    {
        if ($value === null || $value === '') {
            return null;
        }

        abort_unless(is_string($value) && ! ctype_digit($value), 404);

        $supplier = (new User)->resolveRouteBinding($value);
        abort_unless($supplier instanceof User && $supplier->role === 'supplier', 404);

        return $supplier;
    }

    /**
     * Redirect the retired quotation-level PO entry point to item-level awards.
     */
    public function create($quotation_id)
    {
        $quotation = Quotation::with('purchaseRequisition')->findOrFail($quotation_id);

        return redirect()->route('purchasing.comparison.show', $quotation->purchaseRequisition)
            ->with('error', __('purchasing.copy.new_purchase_orders_must_be_finalized_through_item_offer_selection'));
    }

    /**
     * Reject the retired quotation-level PO write contract.
     */
    public function store(Request $request)
    {
        $request->validate([
            'quotation_ids' => 'required|array|min:1',
            'quotation_ids.*' => 'required|integer|distinct|exists:quotations,id',
            'estimated_arrival' => 'required|date',
            'notes' => 'nullable|string',
        ]);

        return back()->withInput()->with(
            'error',
            __('purchasing.copy.new_purchase_orders_must_be_created_from_valid_item_offer_selections')
        );
    }

    /**
     * PO details: Info, Documents, Timeline.
     */
    public function show($id)
    {
        $po = PurchaseOrder::with([
            'supplier.supplier',
            'quotations.supplier',
            'quotations.items.prItem',
            'quotations.purchaseRequisition.period',
            'quotations.exchange_rate',
            'documents',
            'creator',
            'qcInspections.inspector',
            'qcInspections.items.prItem',
            'qcInspections.attachments',
            'qcInspections.materialClaims' => fn ($claims) => $claims->withTrashed(),
            'materialClaims',
            'awards.latestProgressUpdate.updatedByUser',
            'awards.prItem',
            'awards.quotation',
            'awards.quotationItem',
            'shipmentItems.shipment.documents.latestAttachment.fileInspection',
            'shipmentItems.shipment.items.purchaseOrder:id,po_number',
            'shipmentItems.shipment.mtcAttachments.fileInspection',
            'shipmentItems.shipment.mtcAttachments.uploader',
            'referencePriceSnapshots.award.prItem',
            'referencePriceSnapshots.referencePrice',
            'referencePriceSnapshots.mainCalculationSnapshot.rule',
            'referencePriceSnapshots.mainCalculationSnapshot.sources',
            'referencePriceSnapshots.alternativeCalculationSnapshot.rule',
            'referencePriceSnapshots.alternativeCalculationSnapshot.sources',
            'supplierSalesContractAttachment',
            'purchasingSalesContractAttachment',
            'shortClosedBy:id,name',
        ])->findOrFail($id);

        // Collect rates per quotation for display
        $quotationRates = $po->quotations->mapWithKeys(function ($q) {
            return [$q->id => $q->exchange_rate];
        });

        // Material progress projections and summary
        $progressService = app(MaterialProgressService::class);
        $poProgressSummary = $progressService->poSummary($po);
        $itemProjections = collect($poProgressSummary['items'] ?? []);

        // Customs summary derives the PO-level status from active shipment
        // documents on read; po_documents is refreshed by every write path.
        $customsSummary = $po->customsDocumentationSummary();
        $customsProgress = $po->customsDocumentationProgress();
        $completionMeta = app(PurchaseOrderDeliveryMetricsService::class)
            ->customsCompletionMeta($customsSummary);
        $completedDocs = $completionMeta['completedDocs'];
        $totalDocs = $completionMeta['totalDocs'];
        $allDocsComplete = $completionMeta['allDocsComplete'];
        $docProgress = $completionMeta['docProgress'];
        $recordNav = PurchasingNavigation::recordWindowNavigation(
            'purchasing.purchase-orders.index',
            'purchasing.purchase-orders.show',
            $po->getRouteKey(),
        );

        $offerBases = NegotiationPresenter::purchaseOrderOfferBases($po, auth()->user());

        return view('purchasing.po.show', compact('po', 'quotationRates', 'completedDocs', 'totalDocs', 'allDocsComplete', 'docProgress', 'itemProjections', 'poProgressSummary', 'customsSummary', 'customsProgress', 'recordNav', 'offerBases'));
    }

    public function showLine(
        Request $request,
        int $po_id,
        int $award_id,
        MaterialProgressService $progressService,
    ): View {
        $po = PurchaseOrder::with([
            'supplier.supplier',
            'awards' => static fn ($q) => $q->select(['id', 'purchase_order_id'])->orderBy('id'),
        ])->findOrFail($po_id);

        Gate::authorize('view', $po);

        $award = PrItemAward::with([
            'prItem',
            'quotation.supplier.supplier',
            'quotationItem',
            'latestProgressUpdate.updatedByUser',
        ])->where('purchase_order_id', $po->id)->findOrFail($award_id);

        $projection = $progressService->projectionForAward($award);
        $history = $progressService->historyForAward($award);

        $orderedKeys = $po->awards
            ->map(static fn (PrItemAward $row): string => (string) $row->getRouteKey())
            ->all();

        $recordNav = PurchasingNavigation::siblingLineNavigation(
            $orderedKeys,
            (string) $award->getRouteKey(),
            static fn (string|int $hash): string => PortalPath::routePath(
                'purchasing.purchase-orders.lines.show',
                ['po_id' => $po, 'award_id' => $hash],
                $request,
            ),
        );

        return view('purchasing.po.line-show', [
            'po' => $po,
            'award' => $award,
            'projection' => $projection,
            'history' => $history,
            'poUrl' => PortalPath::routePath('purchasing.purchase-orders.show', $po, $request),
            'recordNav' => $recordNav,
        ]);
    }

    /**
     * Render the Master-Satellite preview tabs for a single Purchase Order.
     */
    public function satellite(Request $request, $id, RegionalDisplayFormatter $regionalFormatter)
    {
        $po = PurchaseOrder::query()
            ->with([
                'supplier:id,name',
                'awards.prItem',
                'awards.quotation',
                'awards.quotationItem',
                'quotations.items.prItem',
                'quotations.purchaseRequisition:id,pr_number,period_id',
                'quotations.exchange_rate',
                'shipmentItems.shipment',
                'materialClaims',
            ])
            ->findOrFail($id);

        Gate::authorize('view', $po);

        if (! ServerTabsResponse::wants($request)) {
            return redirect()->route('purchasing.purchase-orders.show', $po);
        }

        $orderedLines = $po->orderedLines();
        $shipments = $po->shipments();
        $claims = $po->materialClaims->sortByDesc('created_at')->values();

        $allowedTabs = ['items', 'shipments', 'claims'];
        $activeTab = (string) $request->query('tab', 'items');
        if (! in_array($activeTab, $allowedTabs, true)) {
            $activeTab = 'items';
        }

        $counts = [
            'items' => $orderedLines->count(),
            'shipments' => $shipments->count(),
            'claims' => $claims->count(),
        ];

        $viewData = [
            'po' => $po,
            'activeTab' => $activeTab,
            'counts' => $counts,
            'orderedLines' => $orderedLines,
            'shipments' => $shipments,
            'claims' => $claims,
            'regionalFormatter' => $regionalFormatter,
        ];

        return ServerTabsResponse::make(
            html: view('purchasing.po._mmt_satellite_content', $viewData)->render(),
            tab: $activeTab,
            request: $request,
            extra: [
                'nav' => view('purchasing.po._mmt_satellite_nav', $viewData)->render(),
            ],
        );
    }

    /**
     * Confirm material arrived.
     */
    public function confirmArrival(Request $request, $id)
    {
        $result = DB::transaction(function () use ($id) {
            $po = PurchaseOrder::query()
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $po->isLegacyArrivalEligible()) {
                return [
                    'po' => $po,
                    'error' => __('purchasing.copy.this_purchase_order_uses_shipment_based_receiving_confirm_physical_arrival_from_the_relevant_shipmen'),
                ];
            }

            if (! in_array($po->status, ['active', 'overdue'], true)) {
                return [
                    'po' => $po,
                    'error' => __('purchasing.copy.material_arrival_can_only_be_confirmed_for_active_or_overdue_po_records'),
                ];
            }

            $po = app(PurchaseOrderStateEngine::class)->transition(
                model: $po,
                target: PurchaseOrderStatus::WAITING_QC,
                actor: auth()->user(),
                metadata: [
                    'attributes' => [
                        'actual_arrival' => BusinessTime::today()->toDateString(),
                    ],
                ]
            );

            return ['po' => $po->fresh(), 'error' => null];
        });

        $po = $result['po'];
        if ($result['error']) {
            return redirect()->route('purchasing.purchase-orders.show', $po)
                ->with('error', $result['error']);
        }

        // Notify all QC users: material arrived
        $qcUsers = User::where('role', 'qc')->where('is_active', true)->get();
        $this->notifications->send(
            $qcUsers,
            'po.material_arrived',
            "po.material_arrived:{$po->id}",
            'purchasing.copy.material_arrived_ready_for_inspection',
            'purchasing.notify.arrived_body',
            route('qc.inspections.create', $po, absolute: false),
            'package text-warning',
            [
                'category' => NotificationCategory::OTHER,
                'po_id' => $po->id,
                'po_number' => $po->po_number,
            ],
            ['po' => $po->po_number],
        );

        return redirect()->route('purchasing.purchase-orders.show', $po)
            ->with('success', __('purchasing.copy.material_arrival_confirmed_qc_will_be_notified_for_inspection'));
    }

    public function respondPromiseChange(Request $request, $id, PoAcknowledgementService $acknowledgementService)
    {
        $po = PurchaseOrder::findOrFail($id);

        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:accept,reject'],
            'response_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updatedPo = $acknowledgementService->respondImportPromiseChange($po, $request->user(), $validated);
        } catch (BusinessRuleArgumentException|BusinessRuleException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $message = $validated['decision'] === 'accept'
            ? __('purchasing.po_ack.messages.change_accepted')
            : __('purchasing.po_ack.messages.change_rejected');

        return redirect()->route('purchasing.purchase-orders.show', $updatedPo)
            ->with('success', $message);
    }

    public function uploadSignedSalesContract(Request $request, $id, PoAcknowledgementService $acknowledgementService)
    {
        $po = PurchaseOrder::findOrFail($id);

        $validated = $request->validate([
            'signed_sales_contract_file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'],
            'sales_contract_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updatedPo = $acknowledgementService->uploadPurchasingSignedSalesContract(
                $po,
                $request->file('signed_sales_contract_file'),
                $request->user(),
                $validated['sales_contract_notes'] ?? null
            );
        } catch (BusinessRuleArgumentException|BusinessRuleException|\InvalidArgumentException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withInput()->with('error', $e->getMessage());
        }

        if ($request->expectsJson()) {
            $request->session()->flash('success', __('purchasing.copy.sales_contract_status_purchasing_signed'));

            return response()->json(['redirect' => route('purchasing.purchase-orders.show', $updatedPo)]);
        }

        return redirect()->route('purchasing.purchase-orders.show', $updatedPo)
            ->with('success', __('purchasing.copy.sales_contract_status_purchasing_signed'));
    }

    public function requestSalesContractRevision(Request $request, $id, PoAcknowledgementService $acknowledgementService)
    {
        $po = PurchaseOrder::findOrFail($id);

        $validated = $request->validate([
            'sales_contract_notes' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $updatedPo = $acknowledgementService->requestSalesContractRevision(
                $po,
                $request->user(),
                $validated['sales_contract_notes']
            );
        } catch (BusinessRuleArgumentException|BusinessRuleException|\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('purchasing.purchase-orders.show', $updatedPo)
            ->with('success', __('purchasing.copy.sales_contract_status_revision_requested'));
    }

    public function shortClose(
        ShortClosePurchaseOrderRequest $request,
        $id,
        PurchaseOrderShortCloseService $service,
    ) {
        $po = PurchaseOrder::findOrFail($id);
        Gate::authorize('shortClose', $po);

        try {
            $updatedPo = $service->shortClose(
                $po,
                $request->user(),
                (string) $request->validated('short_close_reason'),
            );
        } catch (BusinessRuleArgumentException|BusinessRuleException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => ['short_close_reason' => [$e->getMessage()]],
                ], 422);
            }

            return back()->withInput()->with('error', $e->getMessage());
        }

        $message = __('purchasing.short_close.feedback.completed', ['po' => $updatedPo->po_number]);
        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => route('purchasing.purchase-orders.show', $updatedPo)]);
        }

        return redirect()->route('purchasing.purchase-orders.show', $updatedPo)
            ->with('success', $message);
    }
}
