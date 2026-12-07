<?php

namespace App\Http\Controllers\Supplier;

use App\Enums\PoAcknowledgementStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Export\Filters\PurchaseOrderExportFilters;
use App\Models\MaterialClaim;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Services\MaterialProgressService;
use App\Services\Procurement\PoAcknowledgementService;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridEloquentFilters;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\HashidCodec;
use App\Support\Money;
use App\Support\PortalPath;
use App\Support\StatusHelper;
use App\Support\Ui\RowAction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Yajra\DataTables\Facades\DataTables;

class SupplierPurchaseOrderController extends Controller
{
    /**
     * Supplier: View accepted POs (read-only).
     */
    public function index(Request $request, RegionalDisplayFormatter $regionalFormatter, UserPreferenceService $preferences)
    {
        $filters = PurchaseOrderExportFilters::validated($request, supplier: true, index: true);
        $supplierId = (int) auth()->id();

        if ($request->ajax()) {
            $query = $this->buildIndexQuery($supplierId, $filters);

            return DataTables::eloquent($query)
                ->defaultOrder(fn ($query) => $query->orderBy('purchase_orders.created_at', 'desc'))
                ->whitelist(['po_number', 'period_name', 'pr_reference', 'remark_display', 'status', 'estimated_arrival'])
                ->orderColumn('period_name', false)
                ->orderColumn('pr_reference', false)
                ->orderColumn('remark_display', false)
                ->filter(fn ($query) => null)
                ->addColumn('po_number_display', fn ($po) => $po->po_number)
                ->addColumn('period_name', function ($po) {
                    $periods = $po->quotations->map(fn ($q) => $q->purchaseRequisition?->period?->display_label)->filter()->unique();

                    return $periods->count() > 1
                        ? $periods->first().' +'.($periods->count() - 1)
                        : ($periods->first() ?? '-');
                })
                ->addColumn('pr_reference', fn ($po) => e($po->pr_reference))
                ->addColumn('remark_display', function ($po) {
                    $notes = trim((string) $po->notes);

                    if ($notes === '') {
                        return '-';
                    }

                    $preview = Str::limit((string) preg_replace('/\s+/u', ' ', $notes), 40);

                    return '<span title="'.e($notes).'">'.e($preview).'</span>';
                })
                // Q4C: a foreign PO without a snapshot rate has no IDR total.
                ->addColumn('total_idr', fn ($po) => $po->resolved_total_idr === null
                    ? '— ('.__('purchasing.copy.exchange_rate_unavailable').')'
                    : 'Rp '.$regionalFormatter->number(number_format((float) $po->resolved_total_idr, 0, ',', '.'), 'indonesian'))
                ->addColumn('status_badge', function ($po) {
                    return StatusHelper::poStatusChip(
                        $po->status,
                        $po->is_overdue,
                        $po->has_active_shipments
                    );
                })
                ->addColumn('outstanding_breakdown', function ($po) {
                    $items = collect($po->fulfillmentProjection()['items'] ?? []);
                    $activeQty = (int) $items->sum(fn ($item) => (int) ($item['remaining_qty'] ?? 0) + (int) ($item['in_transit_qty'] ?? 0));
                    $waitingQcQty = (int) $items->sum(fn ($item) => (int) ($item['waiting_qc_qty'] ?? 0));

                    $activeChip = '<span class="ui-status-chip ui-status-chip--info">'
                        .e(__('supplier.copy.outstanding_active_pcs', ['qty' => number_format($activeQty)]))
                        .'</span>';
                    $waitingTone = $waitingQcQty > 0 ? 'warning' : 'neutral';
                    $waitingChip = '<span class="ui-status-chip ui-status-chip--'.$waitingTone.'">'
                        .e(__('supplier.copy.outstanding_waiting_qc_pcs', ['qty' => number_format($waitingQcQty)]))
                        .'</span>';

                    return '<div class="tw:inline-flex tw:flex-wrap tw:items-center tw:gap-1 ui-tabular-nums" title="'.e(__('supplier.copy.outstanding_breakdown_tooltip')).'">'
                        .$activeChip.$waitingChip
                        .'</div>';
                })
                ->addColumn('estimated_date', fn ($po) => $po->estimated_arrival ? $regionalFormatter->date($po->estimated_arrival, 'human') : '-')
                ->addColumn('action', function ($po) {
                    $html = '<div class="tw:inline-flex tw:gap-1 tw:justify-end tw:flex-wrap">';
                    if ($po->pending_claim_id) {
                        $html .= RowAction::link(
                            route('supplier.claims.show', HashidCodec::encode((int) $po->pending_claim_id)),
                            'Claim Response',
                            'danger',
                            $po->po_number
                        );
                    } elseif ($po->latest_claim_id) {
                        $html .= RowAction::link(
                            route('supplier.claims.show', HashidCodec::encode((int) $po->latest_claim_id)),
                            'View Claim',
                            'danger',
                            $po->po_number
                        );
                    }
                    $html .= RowAction::detail(route('supplier.purchase-orders.show', $po), $po->po_number);
                    $html .= '</div>';

                    return $html;
                })
                ->filterColumn('period_name', function ($query, $keyword) {
                    $query->whereHas('quotations.purchaseRequisition.period', fn ($periodQuery) => $periodQuery->where('name', 'like', '%'.$keyword.'%'));
                })
                ->filterColumn('pr_reference', function ($query, $keyword) {
                    $query->wherePrReferenceContains($keyword);
                })
                ->filterColumn('remark_display', function ($query, $keyword) {
                    $query->where('notes', 'like', '%'.$keyword.'%');
                })
                ->rawColumns(['status_badge', 'outstanding_breakdown', 'remark_display', 'action'])
                ->ignoreSelectsInCountQuery()
                ->only([
                    'po_number_display',
                    'period_name',
                    'pr_reference',
                    'remark_display',
                    'total_idr',
                    'status_badge',
                    'outstanding_breakdown',
                    'estimated_date',
                    'action',
                ])
                ->make(true);
        }

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $tableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'supplier.purchase_orders', $request);
        $gridColumns = $this->gridColumnDefinitions();

        return view('supplier.po.index', compact(
            'pageSize',
            'tableViewPayload',
            'gridColumns',
        ));
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for the authenticated import supplier's POs.
     */
    public function gridData(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        $filters = PurchaseOrderExportFilters::validated($request, supplier: true, index: true);
        $supplierId = (int) auth()->id();
        $gridRequest = GridRequest::fromHttpRequest($request);
        $columnMap = $this->gridColumnMap();

        $page = GridQueryApplier::apply(
            query: $this->buildIndexQuery($supplierId, $filters),
            request: $gridRequest,
            columns: $columnMap,
            defaultOrder: static function (Builder $q): void {
                $q->orderBy('purchase_orders.created_at', 'desc');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('purchase_orders.id', 'desc');
            },
        );

        $filteredTotalsQuery = GridQueryApplier::applySearchAndFilters(
            $this->buildBaseFilterQuery($supplierId, $filters),
            $gridRequest,
            $columnMap,
        )['query'];

        $totals = $this->computeFilteredIdrTotals($filteredTotalsQuery, $page->total, $regionalFormatter);

        $rows = $page->rows->map(static function (PurchaseOrder $po) use ($request, $regionalFormatter): array {
            $detailUrl = PortalPath::routePath('supplier.purchase-orders.show', $po, $request);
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

            $projectionItems = collect($po->fulfillmentProjection()['items'] ?? []);
            $activeQty = (int) $projectionItems->sum(static fn ($item): int => (int) ($item['remaining_qty'] ?? 0) + (int) ($item['in_transit_qty'] ?? 0));
            $waitingQcQty = (int) $projectionItems->sum(static fn ($item): int => (int) ($item['waiting_qc_qty'] ?? 0));
            $breakdownTooltip = __('supplier.copy.outstanding_breakdown_tooltip');
            $outstandingCell = GridCells::badgeList([
                [
                    'label' => __('supplier.copy.outstanding_active_pcs', ['qty' => number_format($activeQty)]),
                    'tone' => 'info',
                    'tooltip' => $breakdownTooltip,
                ],
                [
                    'label' => __('supplier.copy.outstanding_waiting_qc_pcs', ['qty' => number_format($waitingQcQty)]),
                    'tone' => $waitingQcQty > 0 ? 'warning' : 'neutral',
                    'tooltip' => $breakdownTooltip,
                ],
            ]);

            $actions = [
                GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: $detailUrl,
                    primary: true,
                    icon: 'eye',
                ),
            ];

            if ($po->pending_claim_id) {
                $actions[] = GridAction::make(
                    key: 'claim_response',
                    label: __('supplier.copy.respond_to_claim'),
                    url: PortalPath::routePath('supplier.claims.show', HashidCodec::encode((int) $po->pending_claim_id), $request),
                    tone: 'danger',
                    icon: 'shield-alert',
                );
            } elseif ($po->latest_claim_id) {
                $actions[] = GridAction::make(
                    key: 'view_claim',
                    label: __('supplier.copy.view_claim'),
                    url: PortalPath::routePath('supplier.claims.show', HashidCodec::encode((int) $po->latest_claim_id), $request),
                    tone: 'danger',
                    icon: 'shield-alert',
                );
            }

            $actions[] = GridAction::make(
                key: 'print_pdf',
                label: __('purchasing.copy.print_pdf'),
                url: PortalPath::routePath('shared.pdf.purchase-order', $po, $request),
                icon: 'printer',
                target: '_blank',
            );

            return GridResponse::row(
                id: $po->getRouteKey(),
                cells: [
                    'po_number' => GridCells::link($po->po_number, $detailUrl),
                    'period_name' => GridCells::text($periods->first(), $periodDisplay, $periodTooltip),
                    'pr_reference' => GridCells::text($po->pr_reference !== '-' ? $po->pr_reference : null, $po->pr_reference !== '-' ? $po->pr_reference : '—'),
                    'remark' => GridCells::text($notes !== '' ? $notes : null, $notes !== '' ? $notes : '—'),
                    'total_idr' => $totalCell,
                    'status' => $statusCell,
                    'outstanding_breakdown' => $outstandingCell,
                    'estimated_arrival' => GridCells::date(
                        raw: $po->estimated_arrival,
                        formatted: $po->estimated_arrival ? $regionalFormatter->date($po->estimated_arrival, 'human') : '—',
                    ),
                ],
                actions: $actions,
                mmtRef: (string) $po->po_number,
                smartPanelUrl: PortalPath::routePath('context-panel.show', ['entityType' => 'import-po', 'hash' => $po->getRouteKey()], $request),
            );
        })->values()->all();

        return new GridResponse(
            page: $page,
            rows: $rows,
            totals: $totals,
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildBaseFilterQuery(int $supplierId, array $filters): Builder
    {
        $query = PurchaseOrder::query()
            ->select(['purchase_orders.id'])
            ->where('purchase_orders.supplier_id', $supplierId);
        PurchaseOrderExportFilters::apply($query, $filters);

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildIndexQuery(int $supplierId, array $filters): Builder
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
            ])
            ->withResolvedTotalIdr()
            ->with([
                'awards.quotationItem',
                'quotations:id,pr_id,currency,exchange_rate_id',
                'quotations.items.prItem',
                'quotations.exchange_rate',
                'quotations.purchaseRequisition:id,period_id,pr_number',
                'quotations.purchaseRequisition.period:id,name,month,year',
                'shipmentItems.shipment',
                'shipmentItems.qcItems.inspection.materialClaims',
            ])
            ->selectSub(
                MaterialClaim::query()
                    ->select('material_claims.id')
                    ->whereColumn('material_claims.po_id', 'purchase_orders.id')
                    ->where('material_claims.supplier_id', $supplierId)
                    ->where('material_claims.status', 'pending')
                    ->latest('material_claims.created_at')
                    ->limit(1),
                'pending_claim_id',
            )
            ->selectSub(
                MaterialClaim::query()
                    ->select('material_claims.id')
                    ->whereColumn('material_claims.po_id', 'purchase_orders.id')
                    ->where('material_claims.supplier_id', $supplierId)
                    ->latest('material_claims.created_at')
                    ->limit(1),
                'latest_claim_id',
            )
            ->where('purchase_orders.supplier_id', $supplierId);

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
        $totalIdrSub = PurchaseOrder::resolvedTotalIdrSubquery();
        $totalIdrSql = $totalIdrSub->toSql();
        $totalIdrBindings = $totalIdrSub->getBindings();

        return GridColumnMap::make([
            GridColumn::text(
                key: 'po_number',
                dbColumn: 'purchase_orders.po_number',
                sortable: true,
                filterable: true,
            ),
            GridColumn::text(
                key: 'period_name',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir): void {
                    GridEloquentFilters::applyPoPeriodOrder($q, $dir);
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyPeriodDisplay($q, 'quotations.purchaseRequisition.period', $criterion);
                },
            ),
            GridColumn::text(
                key: 'pr_reference',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir): void {
                    GridEloquentFilters::applyPoPrReferenceOrder($q, $dir);
                },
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
                sortUsing: static function (Builder $q, string $dir) use ($totalIdrSql, $totalIdrBindings): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw(
                        "(({$totalIdrSql}) IS NULL) ASC, ({$totalIdrSql}) {$direction}",
                        array_merge($totalIdrBindings, $totalIdrBindings),
                    );
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($totalIdrSql, $totalIdrBindings): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $totalIdrSql, $totalIdrBindings, $criterion);
                },
            ),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'purchase_orders.status',
                allowedValues: ['active', 'waiting_qc', 'claim_needed', 'overdue', 'completed', 'cancelled'],
                sortable: true,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyPurchaseOrderStatus($q, $criterion);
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
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(): array
    {
        return [
            [
                'field' => 'po_number',
                'headerName' => __('supplier.copy.po_number'),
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
                'field' => 'period_name',
                'headerName' => __('supplier.copy.period'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'width' => 148,
                'minWidth' => 120,
            ],
            [
                'field' => 'pr_reference',
                'headerName' => __('supplier.copy.reference_no_pr'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'width' => 168,
                'minWidth' => 132,
            ],
            [
                'field' => 'remark',
                'headerName' => __('supplier.copy.remark'),
                'type' => 'text',
                'sortable' => false,
                'filter' => 'text',
                'flex' => 1.1,
                'minWidth' => 148,
            ],
            [
                'field' => 'total_idr',
                'headerName' => __('supplier.copy.total_amount_idr'),
                'type' => 'money',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 172,
                'minWidth' => 144,
            ],
            [
                'field' => 'status',
                'headerName' => __('supplier.copy.status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'width' => 164,
                'minWidth' => 140,
                'filterOptions' => [
                    ['value' => 'active', 'label' => __('supplier.copy.active')],
                    ['value' => 'waiting_qc', 'label' => __('supplier.copy.waiting_qc')],
                    ['value' => 'claim_needed', 'label' => __('supplier.copy.claim_needed')],
                    ['value' => 'overdue', 'label' => __('supplier.copy.overdue')],
                    ['value' => 'completed', 'label' => __('supplier.copy.completed')],
                    ['value' => 'cancelled', 'label' => __('purchasing.copy.cancelled')],
                ],
            ],
            [
                'field' => 'outstanding_breakdown',
                'headerName' => __('supplier.copy.outstanding_status_breakdown'),
                'type' => 'badge_list',
                'sortable' => false,
                'filter' => false,
                'width' => 232,
                'minWidth' => 192,
            ],
            [
                'field' => 'estimated_arrival',
                'headerName' => __('supplier.copy.estimated_arrival'),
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
     * Exact BCMath IDR sum over the authenticated supplier's filtered POs.
     *
     * @return array<string, array<string, mixed>>
     */
    private function computeFilteredIdrTotals(
        Builder $filteredQuery,
        int $totalRows,
        RegionalDisplayFormatter $regionalFormatter,
    ): array {
        if ($totalRows <= 0) {
            return [];
        }

        $sum = Money::zero(4);
        $unavailableCount = 0;
        $availableCount = 0;

        (clone $filteredQuery)
            ->reorder()
            ->select(['purchase_orders.id'])
            ->selectSub(PurchaseOrder::resolvedTotalIdrSubquery(), 'resolved_total_idr')
            ->toBase()
            ->chunkById(1000, static function ($rows) use (&$sum, &$unavailableCount, &$availableCount): void {
                foreach ($rows as $row) {
                    $value = $row->resolved_total_idr;
                    if ($value === null || $value === '') {
                        $unavailableCount++;

                        continue;
                    }
                    $sum = Money::add($sum, Money::normalize((string) $value, 4), 4);
                    $availableCount++;
                }
            }, 'purchase_orders.id', 'id');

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
            $normalizedSum = Money::normalize($sum, 2);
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

    /**
     * Supplier: View detail PO (read-only).
     */
    public function show($id)
    {
        $supplierId = auth()->id();

        $po = PurchaseOrder::with([
            'supplier',
            'quotations.items.prItem',
            'quotations.purchaseRequisition.period',
            'quotations.exchange_rate',
            'documents',
            'materialClaims' => fn ($q) => $q->where('supplier_id', $supplierId)->latest(),
            'awards.latestProgressUpdate.updatedByUser',
            'awards.prItem',
            'awards.quotation',
            'awards.quotationItem',
            'shipmentItems.shipment.documents.latestAttachment',
            'supplierSalesContractAttachment',
            'purchasingSalesContractAttachment',
        ])->findOrFail($id);

        // STRICT: only allow if this PO belongs to the logged-in supplier
        if ((int) $po->supplier_id !== (int) $supplierId) {
            abort(403, __('supplier.copy.you_do_not_have_access_to_this_purchase_order_03db80'));
        }

        $quotationRates = $po->quotations->mapWithKeys(function ($q) {
            return [$q->id => $q->exchange_rate];
        });

        $progressService = app(MaterialProgressService::class);
        $poSummary = $progressService->poSummary($po);
        $itemProjections = collect($poSummary['items'] ?? []);

        // Read-only customs documentation summary for display (does not write to DB)
        $customsSummary = $po->customsDocumentationSummary();

        return view('supplier.po.show', compact('po', 'quotationRates', 'itemProjections', 'poSummary', 'customsSummary'));
    }

    public function acknowledge(Request $request, $id, PoAcknowledgementService $acknowledgementService)
    {
        $po = PurchaseOrder::where('supplier_id', auth()->id())->findOrFail($id);

        $validated = $request->validate([
            'mode' => ['nullable', 'string', 'in:confirm,propose_change'],
            'supplier_promised_date' => ['nullable', 'date'],
            'acknowledgement_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updatedPo = $acknowledgementService->acknowledgeImportPo($po, $request->user(), $validated);
        } catch (BusinessRuleArgumentException|BusinessRuleException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $message = $updatedPo->acknowledgementStatusEnum() === PoAcknowledgementStatus::CHANGE_REQUESTED
            ? __('purchasing.po_ack.messages.change_requested')
            : __('purchasing.po_ack.messages.acknowledged');

        return redirect()->route('supplier.purchase-orders.show', $updatedPo)
            ->with('success', $message);
    }

    public function uploadSalesContract(Request $request, $id, PoAcknowledgementService $acknowledgementService)
    {
        $po = PurchaseOrder::where('supplier_id', auth()->id())->findOrFail($id);

        $validated = $request->validate([
            'sales_contract_file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'],
            'sales_contract_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updatedPo = $acknowledgementService->uploadSupplierSalesContract(
                $po,
                $request->file('sales_contract_file'),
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
            $request->session()->flash('success', __('purchasing.copy.sales_contract_status_supplier_uploaded'));

            return response()->json(['redirect' => route('supplier.purchase-orders.show', $updatedPo)]);
        }

        return redirect()->route('supplier.purchase-orders.show', $updatedPo)
            ->with('success', __('purchasing.copy.sales_contract_status_supplier_uploaded'));
    }
}
