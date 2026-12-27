<?php

namespace App\Http\Controllers\Purchasing;

use App\Exceptions\BusinessRuleException;
use App\Exports\PrFormExport;
use App\Exports\PrImportTemplateExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Export\Filters\RequisitionExportFilters;
use App\Http\Requests\ExportPrFormRequest;
use App\Http\Requests\Purchasing\CancelPurchaseRequisitionRequest;
use App\Http\Requests\SavePurchaseRequisitionRequest;
use App\Imports\PrItemsImport;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Materials\PurchaseRequisitionItemSynchronizer;
use App\Services\NotificationService;
use App\Services\Procurement\PurchaseRequisitionCancellationService;
use App\Services\Procurement\PurchaseRequisitionSubmissionService;
use App\Services\Procurement\QuotationDeadlineService;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridEloquentFilters;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\QuotationDeadlineGrid;
use App\Support\Grid\TableViewRegistry;
use App\Support\HashidCodec;
use App\Support\Money;
use App\Support\NumberFormat;
use App\Support\PortalPath;
use App\Support\Procurement\LogisticsTerms;
use App\Support\Procurement\QuotationDeadline;
use App\Support\Procurement\SealedOffers;
use App\Support\PurchasingNavigation;
use App\Support\SpreadsheetImportReader;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use Throwable;

class PurchaseRequisitionController extends Controller
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly PurchaseRequisitionItemSynchronizer $itemSynchronizer,
        private readonly PurchaseRequisitionSubmissionService $submissionService,
    ) {}

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request, UserPreferenceService $preferences)
    {
        $filters = RequisitionExportFilters::validated($request);

        $periods = Period::orderByDesc('year')->orderByRaw('month IS NULL DESC')->orderByDesc('month')->get();
        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $tableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'purchasing.purchase_requisitions', $request);
        $gridColumns = $this->gridColumnDefinitions();

        // Grid-first deep links: a status link lands in the Status filter cell; a period link has no
        // exact column (the Period cell is free text), so it becomes a removable scope chip.
        $initialFilters = isset($filters['status']) ? ['status' => ['op' => 'eq', 'val' => $filters['status']]] : [];
        $initialSearch = trim((string) ($filters['search'] ?? ''));
        $scopeChips = [];
        if (! empty($filters['period_id'])) {
            $periodIds = is_array($filters['period_id']) ? array_map('intval', $filters['period_id']) : [(int) $filters['period_id']];
            $labels = collect($periodIds)
                ->map(static fn (int $pid) => $periods->firstWhere('id', $pid)?->display_label)
                ->filter()
                ->values()
                ->all();
            if ($labels !== []) {
                $valueLabel = count($labels) === 1
                    ? (string) $labels[0]
                    : __('table.lookup.selected_summary_more', ['first' => (string) $labels[0], 'count' => count($labels) - 1]);
                $scopeChips[] = ['name' => 'period_id', 'value' => implode(',', array_map('strval', $periodIds)), 'label' => __('purchasing.copy.period'), 'valueLabel' => $valueLabel];
            }
        }

        return view('purchasing.pr.index', compact(
            'periods',
            'pageSize',
            'tableViewPayload',
            'gridColumns',
            'initialFilters',
            'initialSearch',
            'scopeChips',
        ));
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Purchasing Requisitions.
     */
    public function gridData(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        $filters = RequisitionExportFilters::validated($request);
        $gridRequest = GridRequest::fromHttpRequest($request);
        $columnMap = $this->gridColumnMap();

        $page = GridQueryApplier::apply(
            query: $this->buildIndexQuery($filters),
            request: $gridRequest,
            columns: $columnMap,
            defaultOrder: static function (Builder $q): void {
                $q->orderBy('purchase_requisitions.created_at', 'desc');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('purchase_requisitions.id', 'desc');
            },
        );

        $filteredBase = GridQueryApplier::applySearchAndFilters(
            $this->buildBaseFilterQuery($filters),
            $gridRequest,
            $columnMap,
        );

        $totals = $this->computeFilteredTotals(
            $filteredBase['query'],
            $page->total,
            $filters,
            $gridRequest->search,
            $filteredBase['applied_filters'],
            $regionalFormatter,
        );

        $actorId = (int) auth()->id();
        $rows = $page->rows->map(function (PurchaseRequisition $pr) use ($request, $regionalFormatter, $actorId): array {
            $detailUrl = PortalPath::httpPath(PurchasingNavigation::toRoute('purchasing.requisitions.show', $pr, false), $request);
            $editUrl = PortalPath::httpPath(PurchasingNavigation::toRoute('purchasing.requisitions.edit', $pr, false), $request);
            $previewUrl = PortalPath::routePath('purchasing.requisitions.items-preview', $pr, $request);
            $smartPanelUrl = PortalPath::routePath('context-panel.show', ['entityType' => 'import-pr', 'hash' => $pr->getRouteKey()], $request);

            $statusMeta = $this->prStatusMeta((string) $pr->status, (int) ($pr->submitted_supplier_count ?? 0));
            $notes = trim((string) preg_replace('/\s+/u', ' ', (string) $pr->notes));
            $itemCount = (int) $pr->items_count;
            $invitedCount = (int) $pr->invited_suppliers_count;
            $totalKgRaw = Money::normalize((string) ($pr->total_kg ?? '0'), 4);
            $totalKgFormatted = $regionalFormatter->number(NumberFormat::maxDecimals((float) $totalKgRaw), 'decimal').' kg';

            $isOwner = (int) $pr->created_by === $actorId;
            $canEdit = $isOwner && in_array((string) $pr->status, ['draft', 'rejected'], true);
            $actions = [];

            if ($isOwner && (string) $pr->status === 'draft') {
                $actions[] = GridAction::make(
                    key: 'submit_draft',
                    label: __('purchasing.copy.submit'),
                    url: PortalPath::routePath('purchasing.requisitions.submit', $pr, $request),
                    method: 'PUT',
                    primary: true,
                    tone: 'primary',
                    confirm: true,
                    confirmMessage: __('purchasing.copy.status_will_change_to_submitted_and_cannot_be_edited_anymore'),
                    icon: 'send',
                    confirmTitle: __('purchasing.copy.submit_requisition'),
                );
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('purchasing.copy.view_details'),
                    url: $detailUrl,
                    icon: 'eye',
                );
                $actions[] = GridAction::make(
                    key: 'edit_draft',
                    label: __('purchasing.copy.edit_draft'),
                    url: $editUrl,
                    icon: 'pencil',
                );
            } elseif ($canEdit) {
                $actions[] = GridAction::make(
                    key: 'edit',
                    label: __('purchasing.copy.edit'),
                    url: $editUrl,
                    primary: true,
                    tone: 'primary',
                    icon: 'pencil',
                );
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('purchasing.copy.view_details'),
                    url: $detailUrl,
                    icon: 'eye',
                );
            } else {
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: $detailUrl,
                    primary: true,
                    icon: 'eye',
                );
            }

            if ($canEdit) {
                $actions[] = GridAction::make(
                    key: 'delete',
                    label: __('purchasing.copy.delete_requisition'),
                    url: PortalPath::routePath('purchasing.requisitions.destroy', $pr, $request),
                    method: 'DELETE',
                    tone: 'danger',
                    confirm: true,
                    confirmMessage: __('purchasing.copy.this_material_requisition_will_be_permanently_deleted'),
                    icon: 'trash-2',
                    confirmTitle: __('purchasing.copy.are_you_sure_you_want_to_delete'),
                );
            }

            return GridResponse::row(
                id: $pr->getRouteKey(),
                cells: [
                    'pr_number' => GridCells::link($pr->pr_number, $detailUrl),
                    'period_name' => GridCells::text($pr->period?->display_label, $pr->period?->display_label ?? '—'),
                    'creator_name' => GridCells::text($pr->creator?->name, $pr->creator?->name ?? '—'),
                    'invited_suppliers_count' => GridCells::number(
                        raw: $invitedCount,
                        formatted: $regionalFormatter->number((string) $invitedCount, 'plain'),
                        maxDecimals: 0,
                    ),
                    'item_count' => GridCells::number(
                        raw: $itemCount,
                        formatted: trans_choice('purchasing.copy.item_count', $itemCount, ['count' => $itemCount]),
                        maxDecimals: 0,
                    ),
                    'total_kg' => GridCells::number(
                        raw: $totalKgRaw,
                        formatted: $totalKgFormatted,
                        maxDecimals: 4,
                        unit: 'kg',
                    ),
                    'notes' => GridCells::text($notes !== '' ? $notes : null, $notes !== '' ? $notes : '—'),
                    'status' => GridCells::status(
                        raw: (string) $pr->status,
                        label: $statusMeta['label'],
                        tone: $statusMeta['tone'],
                        tooltip: $statusMeta['tooltip'],
                    ),
                    'quotation_deadline_at' => QuotationDeadlineGrid::cell($pr->quotation_deadline_at, (string) $pr->status, $regionalFormatter),
                    'created_at' => GridCells::datetime(
                        raw: $pr->created_at,
                        formatted: $pr->created_at ? BusinessTime::format($pr->created_at, 'd M Y, H:i') : '—',
                    ),
                ],
                actions: $actions,
                mmtRef: ($pr->pr_number !== null && trim((string) $pr->pr_number) !== '')
                    ? (string) $pr->pr_number
                    : __('purchasing.copy.draft'),
                smartPanelUrl: $smartPanelUrl,
                extraMeta: [
                    'items_preview_url' => $previewUrl,
                ],
            );
        })->values()->all();

        $hashids = array_map(static fn (array $row): string => $row['id'], $rows);
        PurchasingNavigation::rememberRecordWindow('purchasing.requisitions.index', $hashids);

        return new GridResponse(
            page: $page,
            rows: $rows,
            totals: $totals,
        );
    }

    /**
     * Authorized JSON preview of PR line items for the PR index slide-over drawer.
     */
    public function itemsPreview(
        Request $request,
        PurchaseRequisition $requisition,
        RegionalDisplayFormatter $regionalFormatter,
    ): JsonResponse {
        $requisition->load([
            'period:id,name,month,year',
            'creator:id,name',
            'items' => static fn ($q) => $q->orderBy('id'),
        ]);

        $submittedCount = (int) Quotation::query()
            ->where('pr_id', $requisition->id)
            ->whereNotNull('submitted_at')
            ->whereNull('deleted_at')
            ->distinct('supplier_id')
            ->count('supplier_id');

        $statusMeta = $this->prStatusMeta((string) $requisition->status, $submittedCount);
        $totalQty = 0;
        $totalWeightKg = Money::zero(4);

        $items = $requisition->items->values()->map(static function (PrItem $item, int $idx) use (&$totalQty, &$totalWeightKg, $regionalFormatter): array {
            $qty = $item->quantity_value;
            $unitWeight = Money::normalize((string) ($item->weight_needed ?? '0'), 4);
            $lineWeight = Money::multiply($unitWeight, (string) $qty, 4);
            $totalQty += $qty;
            $totalWeightKg = Money::add($totalWeightKg, $lineWeight, 4);

            return [
                'line_no' => $idx + 1,
                'material_name' => (string) ($item->material_name ?? ''),
                'hs_code' => $item->hs_code ? (string) $item->hs_code : null,
                'shape' => $item->shape ? (string) $item->shape : null,
                'shape_label' => $item->shape ? PrItem::shapeLabel((string) $item->shape) : '—',
                'dimension_label' => $item->dimension_label,
                'quantity' => $qty,
                'quantity_formatted' => $regionalFormatter->number((string) $qty, 'plain'),
                'unit_weight_kg' => $unitWeight,
                'unit_weight_kg_formatted' => $regionalFormatter->number(NumberFormat::maxDecimals((float) $unitWeight), 'decimal').' kg',
                'total_weight_kg' => $lineWeight,
                'total_weight_kg_formatted' => $regionalFormatter->number(NumberFormat::maxDecimals((float) $lineWeight), 'decimal').' kg',
                'remark' => $item->remark !== null && trim((string) $item->remark) !== '' ? trim((string) $item->remark) : null,
            ];
        })->all();

        $detailUrl = PortalPath::httpPath(
            PurchasingNavigation::toRoute('purchasing.requisitions.show', $requisition, false),
            $request,
        );

        return response()->json([
            'id' => $requisition->getRouteKey(),
            'pr_number' => (string) ($requisition->pr_number ?? ''),
            'period_label' => $requisition->period?->display_label,
            'creator_name' => $requisition->creator?->name,
            'status' => (string) $requisition->status,
            'status_label' => $statusMeta['label'],
            'status_tone' => $statusMeta['tone'],
            'detail_url' => $detailUrl,
            'summary' => [
                'item_count' => count($items),
                'total_qty' => $totalQty,
                'total_qty_formatted' => $regionalFormatter->number((string) $totalQty, 'plain'),
                'total_weight_kg' => $totalWeightKg,
                'total_weight_kg_formatted' => $regionalFormatter->number(NumberFormat::maxDecimals((float) $totalWeightKg), 'decimal'),
            ],
            'items' => $items,
        ], 200, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildBaseFilterQuery(array $filters): Builder
    {
        $query = PurchaseRequisition::query()->select(['purchase_requisitions.id']);
        RequisitionExportFilters::apply($query, $filters);

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildIndexQuery(array $filters): Builder
    {
        $query = PurchaseRequisition::query()
            ->select([
                'purchase_requisitions.id',
                'purchase_requisitions.period_id',
                'purchase_requisitions.created_by',
                'purchase_requisitions.pr_number',
                'purchase_requisitions.notes',
                'purchase_requisitions.status',
                'purchase_requisitions.created_at',
                'purchase_requisitions.quotation_deadline_at',
            ])
            ->with([
                'period:id,name,month,year',
                'creator:id,name',
            ])
            ->withCount(['items', 'invitedSuppliers'])
            ->selectSub(
                PrItem::query()
                    ->selectRaw('COALESCE(SUM(COALESCE(pr_items.weight_needed, 0) * CASE WHEN pr_items.quantity IS NULL OR pr_items.quantity < 1 THEN 1 ELSE pr_items.quantity END), 0)')
                    ->whereColumn('pr_items.pr_id', 'purchase_requisitions.id'),
                'total_kg',
            )
            ->selectSub(
                Quotation::query()
                    ->selectRaw('COUNT(DISTINCT quotations.supplier_id)')
                    ->whereColumn('quotations.pr_id', 'purchase_requisitions.id')
                    ->whereNotNull('quotations.submitted_at')
                    ->whereNull('quotations.deleted_at'),
                'submitted_supplier_count',
            );

        RequisitionExportFilters::apply($query, $filters);

        return $query;
    }

    private function gridColumnMap(): GridColumnMap
    {
        $invitedSubSql = 'SELECT COUNT(*) FROM purchase_requisition_suppliers AS prs WHERE prs.pr_id = purchase_requisitions.id AND prs.cancelled_at IS NULL';
        $itemsCountSubSql = 'SELECT COUNT(*) FROM pr_items AS pi_cnt WHERE pi_cnt.pr_id = purchase_requisitions.id';
        $totalKgSubSql = 'SELECT COALESCE(SUM(COALESCE(pi_wt.weight_needed, 0) * CASE WHEN pi_wt.quantity IS NULL OR pi_wt.quantity < 1 THEN 1 ELSE pi_wt.quantity END), 0) FROM pr_items AS pi_wt WHERE pi_wt.pr_id = purchase_requisitions.id';

        return GridColumnMap::make([
            GridColumn::text(
                key: 'pr_number',
                dbColumn: 'purchase_requisitions.pr_number',
                sortable: true,
                filterable: true,
            ),
            GridColumn::text(
                key: 'period_name',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir): void {
                    GridEloquentFilters::applyPeriodOrder($q, $dir, 'purchase_requisitions.period_id');
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyPeriodDisplay($q, 'period', $criterion);
                },
            ),
            GridColumn::text(
                key: 'creator_name',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw('(SELECT u.name FROM users AS u WHERE u.id = purchase_requisitions.created_by LIMIT 1) '.$direction);
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'creator', 'users.name', $criterion);
                },
            ),
            GridColumn::number(
                key: 'invited_suppliers_count',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($invitedSubSql): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$invitedSubSql}) {$direction}");
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($invitedSubSql): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $invitedSubSql, [], $criterion);
                },
            ),
            GridColumn::number(
                key: 'item_count',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($itemsCountSubSql): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$itemsCountSubSql}) {$direction}");
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($itemsCountSubSql): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $itemsCountSubSql, [], $criterion);
                },
            ),
            GridColumn::number(
                key: 'total_kg',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($totalKgSubSql): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$totalKgSubSql}) {$direction}");
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($totalKgSubSql): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $totalKgSubSql, [], $criterion);
                },
            ),
            GridColumn::text(
                key: 'notes',
                dbColumn: 'purchase_requisitions.notes',
                sortable: true,
                filterable: true,
            ),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'purchase_requisitions.status',
                allowedValues: ['draft', 'submitted', 'rejected', 'bidding', 'completed', 'cancelled'],
                sortable: true,
                filterable: true,
            ),
            QuotationDeadlineGrid::column(),
            GridColumn::datetime(
                key: 'created_at',
                dbColumn: 'purchase_requisitions.created_at',
                sortable: true,
                filterable: true,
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
                'field' => 'pr_number',
                'headerName' => __('purchasing.copy.pr_no'),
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
                'headerName' => __('purchasing.copy.period'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'width' => 152,
                'minWidth' => 124,
            ],
            [
                'field' => 'creator_name',
                'headerName' => __('purchasing.copy.created_by'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'flex' => 1,
                'minWidth' => 148,
            ],
            [
                'field' => 'invited_suppliers_count',
                'headerName' => __('purchasing.copy.suppliers'),
                'type' => 'number',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 112,
                'minWidth' => 96,
            ],
            [
                'field' => 'item_count',
                'headerName' => __('purchasing.copy.items'),
                'type' => 'number',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 116,
                'minWidth' => 96,
            ],
            [
                'field' => 'total_kg',
                'headerName' => __('purchasing.copy.total_kg'),
                'type' => 'number',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 136,
                'minWidth' => 112,
            ],
            [
                'field' => 'notes',
                'headerName' => __('purchasing.copy.remark'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'flex' => 1.2,
                'minWidth' => 150,
            ],
            [
                'field' => 'status',
                'headerName' => __('purchasing.copy.status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'width' => 152,
                'minWidth' => 132,
                'filterOptions' => [
                    ['value' => 'draft', 'label' => __('purchasing.copy.draft')],
                    ['value' => 'submitted', 'label' => __('purchasing.copy.submitted')],
                    ['value' => 'rejected', 'label' => __('purchasing.copy.rejected')],
                    ['value' => 'bidding', 'label' => __('purchasing.copy.bidding')],
                    ['value' => 'completed', 'label' => __('purchasing.copy.completed')],
                    ['value' => 'cancelled', 'label' => __('status.pr.cancelled')],
                ],
            ],
            QuotationDeadlineGrid::definition(),
            [
                'field' => 'created_at',
                'headerName' => __('purchasing.copy.date_created'),
                'type' => 'datetime',
                'sortable' => true,
                'filter' => 'date',
                'width' => 164,
                'minWidth' => 144,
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
                'width' => 180,
                'minWidth' => 160,
            ],
        ];
    }

    /**
     * @return array{label: string, tone: string, tooltip: ?string}
     */
    private function prStatusMeta(string $status, int $submittedSupplierCount): array
    {
        $tone = match ($status) {
            'draft' => 'neutral',
            'submitted' => 'info',
            'rejected', 'cancelled' => 'error',
            'bidding' => 'warning',
            'completed' => 'success',
            default => 'neutral',
        };
        $baseLabel = match ($status) {
            'draft' => __('purchasing.copy.draft'),
            'submitted' => __('purchasing.copy.submitted'),
            'rejected' => __('purchasing.copy.rejected'),
            'bidding' => __('purchasing.copy.bidding'),
            'completed' => __('purchasing.copy.completed'),
            'cancelled' => __('status.pr.cancelled'),
            default => __('purchasing.copy.unknown_status'),
        };

        if ($status === 'bidding') {
            return [
                'label' => $baseLabel.' ('.$submittedSupplierCount.')',
                'tone' => $tone,
                'tooltip' => __('purchasing.a11y.quotation_count', ['count' => $submittedSupplierCount]),
            ];
        }

        return [
            'label' => $baseLabel,
            'tone' => $tone,
            'tooltip' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, GridFilterCriterion>  $appliedFilters
     * @return array<string, array<string, mixed>>
     */
    private function computeFilteredTotals(
        Builder $filteredQuery,
        int $totalRows,
        array $filters,
        string $search,
        array $appliedFilters,
        RegionalDisplayFormatter $regionalFormatter,
    ): array {
        if ($totalRows <= 0) {
            return [];
        }

        $isUnfiltered = $filters === [] && $search === '' && $appliedFilters === [];
        $cacheKey = 'pr:grid_totals:v1:'.PurchaseRequisition::totalsCacheVersion().':'.sha1(json_encode([
            'filters' => $filters,
            'search' => $search,
            'qbe' => $appliedFilters,
        ], JSON_THROW_ON_ERROR));

        $snapshot = Cache::remember($cacheKey, now()->addSeconds(60), static function () use ($filteredQuery, $isUnfiltered): array {
            $kgSql = 'COALESCE(SUM(COALESCE(pr_items.weight_needed, 0) * CASE WHEN pr_items.quantity IS NULL OR pr_items.quantity < 1 THEN 1 ELSE pr_items.quantity END), 0)';

            if ($isUnfiltered) {
                $agg = DB::table('pr_items')
                    ->whereNotExists(static function ($q): void {
                        $q->selectRaw('1')
                            ->from('purchase_requisitions as pr')
                            ->whereColumn('pr.id', 'pr_items.pr_id')
                            ->whereNotNull('pr.deleted_at');
                    })
                    ->selectRaw("COUNT(*) as total_items, {$kgSql} as total_kg")
                    ->first();
            } else {
                $filteredIds = (clone $filteredQuery)
                    ->reorder()
                    ->select(['purchase_requisitions.id'])
                    ->toBase();

                $agg = DB::table('pr_items')
                    ->whereIn('pr_items.pr_id', $filteredIds)
                    ->selectRaw("COUNT(*) as total_items, {$kgSql} as total_kg")
                    ->first();
            }

            return [
                'total_items' => (int) ($agg->total_items ?? 0),
                'total_kg' => Money::normalize((string) ($agg->total_kg ?? '0'), 4),
            ];
        });

        $totalItems = $snapshot['total_items'];
        $totalKg = $snapshot['total_kg'];

        return [
            'pr_number' => GridCells::text(__('table.totals.filtered_total')),
            'item_count' => GridCells::number(
                raw: $totalItems,
                formatted: trans_choice('purchasing.copy.item_count', $totalItems, ['count' => $totalItems]),
                maxDecimals: 0,
            ),
            'total_kg' => GridCells::number(
                raw: $totalKg,
                formatted: $regionalFormatter->number(NumberFormat::maxDecimals((float) $totalKg), 'decimal').' kg',
                maxDecimals: 4,
                unit: 'kg',
            ),
        ];
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request, RegionalDisplayFormatter $regionalFormatter)
    {
        $periods = Period::where('status', 'open')->orderByDesc('year')->orderByRaw('month IS NULL DESC')->orderByDesc('month')->get();
        $suppliers = User::importEligible()
            ->with('supplier')
            ->orderBy('name')
            ->get();

        if ($periods->isEmpty()) {
            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', __('purchasing.copy.no_active_open_period_please_contact_admin_to_open_a_period'));
        }

        $duplicatePr = null;
        $duplicateParam = trim((string) $request->query('duplicate', ''));
        if ($duplicateParam !== '') {
            $candidate = (new PurchaseRequisition)->resolveRouteBinding($duplicateParam);
            if ($candidate instanceof PurchaseRequisition) {
                $candidate->load([
                    'items.hsCodeRule:id,material_category',
                    'items.materialMaster:id,material_code,hs_category',
                    'invitedSuppliers:id',
                ]);
                $duplicatePr = $candidate;
            }
        }

        $prFormContext = $this->buildPrFormViewContext(null, $regionalFormatter, $request);

        return view('purchasing.pr.create', compact('periods', 'suppliers', 'duplicatePr', 'prFormContext'));
    }

    public function importTemplate()
    {
        return Excel::download(new PrImportTemplateExport, 'template_import_pr.xlsx');
    }

    public function exportForm(ExportPrFormRequest $request)
    {
        $validated = $request->validated();
        $items = $validated['items'] ?? [];
        $prNumber = trim((string) ($validated['pr_number'] ?? ''));
        $safeNumber = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $prNumber), '_');
        $filename = $safeNumber !== ''
            ? 'template_import_pr_'.$safeNumber.'.xlsx'
            : 'template_import_pr.xlsx';

        $response = Excel::download(
            new PrFormExport($items),
            $filename
        );
        $response->headers->set('Cache-Control', 'no-store, private');
        Cell::setValueBinder(new DefaultValueBinder);

        return $response;
    }

    public function importPreview(Request $request)
    {
        $validator = Validator::make(['import_file' => $request->file('import_file')], [
            'import_file' => [
                'required',
                File::types(['xlsx', 'xls', 'csv'])->max(10240),
                'extensions:xlsx,xls,csv',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json(
                $this->importFailurePayload($validator->errors()->get('import_file')),
                422
            );
        }

        $import = app(PrItemsImport::class);

        try {
            SpreadsheetImportReader::import($import, $request->file('import_file'));
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(
                $this->importFailurePayload([__('purchasing.copy.the_spreadsheet_could_not_be_read_verify_the_file_and_try_again')]),
                422
            );
        }

        return response()->json(
            $import->preview(),
            $import->hasBlockingErrors() ? 422 : 200
        );
    }

    /**
     * Submit an existing draft requisition from the requisition list.
     */
    public function submitDraft(Request $request, string $id)
    {
        $pr = PurchaseRequisition::findOrFail($id);

        if ($pr->created_by !== auth()->id() || $pr->status !== 'draft') {
            $message = __('purchasing.copy.only_your_draft_requisitions_can_be_submitted_from_this_list');
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 403);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', $message);
        }

        // The list quick-submit posts no form fields; the draft must already
        // carry both logistics terms (decision 12, shared submit guard) and a
        // quotation deadline that has not passed.
        try {
            LogisticsTerms::assertSubmittable($pr->port_of_discharge, $pr->incoterm);
            QuotationDeadline::assertSubmittable($pr->quotation_deadline_at, $pr->is_sealed);
        } catch (ValidationException $exception) {
            $message = (string) collect($exception->errors())->flatten()->first();
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $message,
                    'errors' => $exception->errors(),
                ], 422);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->withErrors($exception->errors())
                ->with('error', $message);
        }

        try {
            $this->submissionService->submitDraft($pr, auth()->user());
            $message = __('purchasing.copy.purchase_requisition_successfully_submitted');
            if ($request->expectsJson()) {
                return response()->json(['success' => true, 'message' => $message]);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('success', $message);
        } catch (ValidationException $exception) {
            $message = __('purchasing.copy.complete_every_material_before_submitting_this_requisition');
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $message,
                    'errors' => $exception->errors(),
                ], 422);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->withErrors($exception->errors())
                ->with('error', $message);
        } catch (Throwable $exception) {
            report($exception);
            $message = __('purchasing.copy.a_system_error_occurred_while_submitting_the_purchase_requisition');
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 500);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', $message);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(SavePurchaseRequisitionRequest $request)
    {
        $validated = $request->validated();

        try {
            $pr = $this->submissionService->create($validated, auth()->user());

            $message = $validated['action'] === 'submitted'
                ? __('purchasing.copy.purchase_requisition_successfully_submitted')
                : __('purchasing.copy.purchase_requisition_successfully_saved_as_draft');

            if ($validated['action'] === 'draft' && ($validated['save_mode'] ?? 'exit') === 'stay') {
                return redirect()->route('purchasing.requisitions.edit', $pr)->with('success', $message);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))->with('success', $message);

        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return back()->withInput()->with('error', __('purchasing.copy.a_system_error_occurred_while_saving_the_requisition'));
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $pr = PurchaseRequisition::with([
            'period',
            'items.hsCodeRule:id,material_category',
            'items.materialMaster:id,material_code,hs_category',
            'invitedSuppliers.supplier',
            'cancelledInvitedSuppliers.supplier',
            'quotations.supplier',
            'quotations.items.prItem',
            'quotations.exchange_rate',
            'creator',
            'cancelledBy',
        ])->findOrFail($id);

        // Quotation exposes total_amount/total_idr accessors backed by the
        // stored Offer Amount (with the model's documented legacy fallback).
        $quotations = $pr->quotations;

        $lowestTotalIdr = $pr->hasSealedOffers() ? null : $quotations
            ->pluck('total_idr')
            ->filter(fn ($total) => $total !== null && $total > 0)
            ->min();

        $submittedQuotationCount = Quotation::query()
            ->where('pr_id', $pr->id)
            ->whereNotNull('submitted_at')
            ->whereNull('deleted_at')
            ->distinct('supplier_id')
            ->count('supplier_id');
        $totalKg = $pr->items->sum(fn ($item) => $item->total_weight);
        // Footer totals are server-authoritative (decision 06).
        $totalQty = (int) $pr->items->sum(fn ($item) => $item->quantity_value);

        $hasAnyQuotation = Quotation::withTrashed()
            ->where('pr_id', $pr->id)
            ->exists();
        $canCancelPr = $pr->canBeCancelled();

        // Supplier invitation management: only for a requisition that is open
        // for quotations and already restricted to an invitation list.
        $canManageSuppliers = in_array($pr->status, PurchaseRequisitionSupplierController::MUTABLE_STATUSES, true)
            && $pr->invitedSuppliers->isNotEmpty();
        $invitableSuppliers = collect();
        $suppliersWithQuotation = [];
        $cancelledSupplierIds = $pr->cancelledInvitedSuppliers
            ->pluck('id')
            ->map(fn ($sid) => (int) $sid)
            ->all();
        if ($canManageSuppliers) {
            $invitableSuppliers = User::importEligible()
                ->whereNotIn('id', $pr->invitedSuppliers->pluck('id'))
                ->with('supplier')
                ->orderBy('name')
                ->get();
            $suppliersWithQuotation = Quotation::withTrashed()
                ->where('pr_id', $pr->id)
                ->pluck('supplier_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }
        $invitationEvents = $pr->supplierInvitationEvents()
            ->with(['supplier.supplier', 'actor'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        $recordNav = PurchasingNavigation::recordWindowNavigation(
            'purchasing.requisitions.index',
            'purchasing.requisitions.show',
            $pr->getRouteKey(),
        );

        return view('purchasing.pr.show', compact(
            'pr',
            'quotations',
            'lowestTotalIdr',
            'submittedQuotationCount',
            'totalKg',
            'totalQty',
            'hasAnyQuotation',
            'canCancelPr',
            'canManageSuppliers',
            'invitableSuppliers',
            'suppliersWithQuotation',
            'cancelledSupplierIds',
            'invitationEvents',
            'recordNav',
        ) + [
            'sealedState' => $pr->is_sealed ? SealedOffers::statusText($pr) : null,
            'canOpenOffers' => auth()->user()->role === 'purchasing' && $pr->hasSealedOffers()
                && in_array($pr->status, QuotationDeadlineService::EXTENDABLE_STATUSES, true),
        ]);
    }

    public function showLine(
        Request $request,
        PurchaseRequisition $requisition,
        PrItem $prItem,
    ): View {
        abort_unless((int) $prItem->pr_id === (int) $requisition->id, 404);

        $requisition->loadMissing('period');
        $prItem->load([
            'hsCodeRule:id,material_category',
            'materialMaster:id,material_code,hs_category',
            'quotationItems' => static fn ($q) => $q->with([
                'quotation.supplier.supplier',
            ])->orderBy('id'),
        ]);

        $orderedIds = $requisition->items()->orderBy('id')->pluck('id')->all();
        $recordNav = PurchasingNavigation::siblingLineNavigation(
            $orderedIds,
            $prItem->id,
            static fn (string|int $id): string => PortalPath::routePath(
                'purchasing.requisitions.lines.show',
                ['requisition' => $requisition, 'prItem' => HashidCodec::encode((int) $id)],
                $request,
            ),
        );

        return view('purchasing.pr.line-show', [
            'pr' => $requisition,
            'prItem' => $prItem,
            'quotationItems' => $prItem->quotationItems,
            'prUrl' => PortalPath::routePath('purchasing.requisitions.show', $requisition, $request),
            'recordNav' => $recordNav,
        ]);
    }

    /**
     * Terminally cancel a submitted Purchase Requisition that has zero quotations.
     */
    public function cancel(
        CancelPurchaseRequisitionRequest $request,
        string $id,
        PurchaseRequisitionCancellationService $cancellationService,
    ) {
        $pr = PurchaseRequisition::findOrFail($id);

        try {
            $cancellationService->cancel(
                $pr,
                $request->user(),
                (string) $request->validated('cancellation_reason'),
            );
        } catch (DomainException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $exception->getMessage(),
                    'errors' => [
                        'cancellation_reason' => [$exception->getMessage()],
                    ],
                ], 422);
            }

            return back()->withInput()->with('error', $exception->getMessage());
        }

        $parameters = [$pr];
        if (PurchasingNavigation::isSafeUrl($request->input('return_url'))) {
            $parameters['return_url'] = $request->input('return_url');
        }
        $redirectUrl = route('purchasing.requisitions.show', $parameters);

        if ($request->expectsJson()) {
            $request->session()->flash('success', __('purchasing.copy.pr_cancelled_success'));

            return response()->json([
                'success' => true,
                'redirect' => $redirectUrl,
            ]);
        }

        return redirect($redirectUrl)
            ->with('success', __('purchasing.copy.pr_cancelled_success'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, string $id, RegionalDisplayFormatter $regionalFormatter)
    {
        $pr = PurchaseRequisition::with([
            'period',
            'creator',
            'items.hsCodeRule:id,material_category',
            'items.materialMaster:id,material_code,hs_category',
            'invitedSuppliers.supplier',
        ])->findOrFail($id);

        if ($pr->created_by !== auth()->id() || ! in_array($pr->status, ['draft', 'rejected'])) {
            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', __('purchasing.copy.you_cannot_edit_this_requisition'));
        }

        $this->submissionService->resolveUnlinkedMaterials($pr);

        $periods = Period::where('status', 'open')
            ->orWhere('id', $pr->period_id) // Allow keeping current period even if closed
            ->orderByDesc('year')->orderByRaw('month IS NULL DESC')->orderByDesc('month')->get();

        $existingInvitedIds = $pr->invitedSuppliers->pluck('id')->all();
        $suppliers = User::importEligible()
            ->orWhereIn('id', $existingInvitedIds)
            ->with('supplier')
            ->orderBy('name')
            ->get();

        $prFormContext = $this->buildPrFormViewContext($pr, $regionalFormatter, $request);

        return view('purchasing.pr.edit', compact('pr', 'periods', 'suppliers', 'prFormContext'));
    }

    /**
     * Build formatted Infor LN tdpur2600m000 form metadata (requester, timestamps, bounded edit navigation).
     *
     * @return array<string, mixed>
     */
    private function buildPrFormViewContext(
        ?PurchaseRequisition $pr,
        RegionalDisplayFormatter $regionalFormatter,
        Request $request,
    ): array {
        $requester = $pr?->creator ?? $request->user();
        $timestamp = $pr?->created_at ?? BusinessTime::now();
        $navUrls = ['first' => null, 'prev' => null, 'next' => null, 'last' => null];

        if ($pr instanceof PurchaseRequisition && $request->user()) {
            $ownerScope = static fn () => PurchaseRequisition::query()
                ->select(['id'])
                ->where('created_by', $request->user()->id)
                ->whereIn('status', ['draft', 'rejected']);

            $first = $ownerScope()->orderBy('id')->first();
            $last = $ownerScope()->orderByDesc('id')->first();
            $prev = $ownerScope()->where('id', '<', $pr->id)->orderByDesc('id')->first();
            $next = $ownerScope()->where('id', '>', $pr->id)->orderBy('id')->first();

            $toEdit = static fn (?PurchaseRequisition $target): ?string => $target && $target->id !== $pr->id
                ? route('purchasing.requisitions.edit', $target)
                : null;

            $navUrls = [
                'first' => $toEdit($first),
                'prev' => $toEdit($prev),
                'next' => $toEdit($next),
                'last' => $toEdit($last),
            ];
        }

        return [
            'requester_code' => $requester ? str_pad((string) $requester->id, 4, '0', STR_PAD_LEFT) : '',
            'requester_name' => $requester ? (string) $requester->name : '',
            'date_display' => $regionalFormatter->timestamp($timestamp, 'date'),
            'time_display' => $regionalFormatter->time($timestamp),
            'nav_urls' => $navUrls,
        ];
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(SavePurchaseRequisitionRequest $request, string $id)
    {
        $pr = PurchaseRequisition::findOrFail($id);

        if ($pr->created_by !== auth()->id() || ! in_array($pr->status, ['draft', 'rejected'])) {
            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', __('purchasing.copy.you_cannot_edit_this_requisition'));
        }

        $validated = $request->validated();

        try {
            $this->submissionService->update($pr, $validated, $request, auth()->user());

            $message = $validated['action'] === 'submitted'
                ? __('purchasing.copy.purchase_requisition_successfully_submitted')
                : __('purchasing.copy.draft_purchase_requisition_successfully_updated');

            if ($validated['action'] === 'draft' && ($validated['save_mode'] ?? 'exit') === 'stay') {
                return redirect()->route('purchasing.requisitions.edit', $pr)->with('success', $message);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))->with('success', $message);

        } catch (ValidationException|BusinessRuleException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return back()->withInput()->with('error', __('purchasing.copy.a_system_error_occurred_while_saving_the_requisition'));
        }
    }

    private function importFailurePayload(array $messages): array
    {
        return [
            'success' => false,
            'rows' => [],
            'warnings' => [],
            'summary' => [
                'total' => 0,
                'valid' => 0,
                'invalid' => 0,
            ],
            'errors' => collect($messages)
                ->map(fn (string $message) => [
                    'row' => null,
                    'column' => 'import_file',
                    'message' => $message,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, string $id)
    {
        $pr = PurchaseRequisition::findOrFail($id);

        if ($pr->created_by !== auth()->id() || ! in_array($pr->status, ['draft', 'rejected'])) {
            $message = __('purchasing.copy.purchase_requisition_cannot_be_deleted_because_it_has_been_processed');
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 403);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', $message);
        }

        $hasReferencedItems = $pr->items()
            ->where(function ($query) {
                $query->whereHas('quotationItems')->orWhereHas('qcItems');
            })
            ->exists();
        if ($hasReferencedItems) {
            $message = __('purchasing.copy.this_requisition_contains_material_referenced_by_a_quotation_or_qc_record_and_cannot_be_deleted');
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 422);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', $message);
        }

        try {
            DB::beginTransaction();
            $pr->items()->delete();
            $pr->delete();
            DB::commit();

            $message = __('purchasing.copy.purchase_requisition_successfully_deleted');
            if ($request->expectsJson()) {
                return response()->json(['success' => true, 'message' => $message]);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();

            $message = __('purchasing.copy.an_error_occurred_while_deleting_data');
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 500);
            }

            return back()->with('error', $message);
        }
    }
}
