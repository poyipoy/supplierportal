<?php

namespace App\Support\Grid;

use App\Http\Requests\Export\Filters\PurchaseOrderExportFilters;
use App\Models\MaterialClaim;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Models\Shipment;
use App\Services\RegionalDisplayFormatter;
use App\Support\HashidCodec;
use App\Support\Money;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Server-side AG Grid builder for Purchasing -> Purchase Orders (`purchasing.purchase_orders`).
 */
final class PurchaseOrderGridBuilder
{
    public const TABLE_KEY = 'purchasing.purchase_orders';

    public function __construct(private readonly RegionalDisplayFormatter $formatter) {}

    /**
     * Declarative column metadata passed to `<x-ui.ag-grid>` on `purchasing/po/index`.
     *
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(): array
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

    public function gridResponse(Request $request): GridResponse
    {
        $filters = PurchaseOrderExportFilters::validated($request, index: true);
        $gridRequest = GridRequest::fromHttpRequest($request);
        $columnMap = $this->columnMap();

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

        $totals = $this->formatFilteredIdrTotals($totalsSnapshot);

        $rows = $page->rows->map(fn (PurchaseOrder $po): array => $this->mapRow($po, $request))->values()->all();

        $hashids = array_map(static fn (array $row): string => $row['id'], $rows);
        PurchasingNavigation::rememberRecordWindow('purchasing.purchase-orders.index', $hashids);

        return new GridResponse(
            page: $page,
            rows: $rows,
            totals: $totals,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function mapRow(PurchaseOrder $po, Request $request): array
    {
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
                formatted: 'Rp '.$this->formatter->money($normalizedIdr, 0, 'indonesian'),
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
        $arrivalFormatted = $po->estimated_arrival ? $this->formatter->date($po->estimated_arrival, 'human') : '—';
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
     * Full index query used by `gridResponse()`.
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

    private function columnMap(): GridColumnMap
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
                    GridEloquentFilters::applyRelatedText($q, 'supplier', 'users.name', $criterion);
                },
            ),
            GridColumn::text(
                key: 'period_name',
                sortable: false,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyPeriodDisplay($q, 'quotations.purchaseRequisition.period', $criterion);
                },
            ),
            GridColumn::text(
                key: 'pr_reference',
                sortable: false,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'quotations.purchaseRequisition', 'purchase_requisitions.pr_number', $criterion);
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
                    GridEloquentFilters::applySubqueryNumeric($q, $totalIdrExpr, [], $criterion);
                },
            ),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'purchase_orders.status',
                allowedValues: ['active', 'waiting_qc', 'claim_needed', 'overdue', 'completed', 'cancelled'],
                sortable: true,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    self::applyStatusCriterion($q, $criterion);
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
    private function formatFilteredIdrTotals(array $snapshot): array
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
                formatted: 'Rp '.$this->formatter->money($normalizedSum, 0, 'indonesian'),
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

    private static function applyStatusCriterion(Builder $query, GridFilterCriterion $criterion): void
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
}
