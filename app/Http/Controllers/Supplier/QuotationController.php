<?php

namespace App\Http\Controllers\Supplier;

use App\Exceptions\ProcurementAvailabilityException;
use App\Exports\QuotationFormExport;
use App\Exports\QuotationImportTemplateExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Export\Filters\QuotationExportFilters;
use App\Http\Requests\ExportQuotationFormRequest;
use App\Http\Requests\Supplier\StoreQuotationRequest;
use App\Imports\QuotationItemsImport;
use App\Models\Conversation;
use App\Models\ExchangeRate;
use App\Models\Period;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Services\Materials\MaterialWeightCalculator;
use App\Services\NotificationService;
use App\Services\Procurement\QuotationSubmissionService;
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
use App\Support\PortalPath;
use App\Support\Procurement\ProcurementFeatures;
use App\Support\Procurement\QuotationDeadline;
use App\Support\PurchasingNavigation;
use App\Support\SpreadsheetImportReader;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\File;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use Throwable;

class QuotationController extends Controller
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly MaterialWeightCalculator $weightCalculator,
        private readonly QuotationSubmissionService $submissionService,
    ) {}

    /**
     * Display open quotation periods.
     */
    public function index(Request $request, UserPreferenceService $preferences)
    {
        Gate::authorize('viewAny', Quotation::class);
        $supplierId = (int) auth()->id();

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        $exportPeriods = $this->supplierPeriodsQuery($supplierId)
            ->orderByDesc('year')
            ->orderByRaw('month IS NULL DESC')
            ->orderByDesc('month')
            ->get(['id', 'name', 'month', 'year']);

        return view('supplier.quotations.index', [
            'periods' => $exportPeriods,
            'pageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'supplier.quotations', $request),
            'gridColumns' => $this->indexGridColumnDefinitions(),
            'initialSearch' => trim((string) $request->query('search', '')),
            'initialFilters' => [],
        ]);
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Supplier Quotation Periods.
     * STRICT ISOLATION: scoped to periods containing PRs accessible or quoted by auth()->id().
     */
    public function indexGridData(Request $request): GridResponse
    {
        Gate::authorize('viewAny', Quotation::class);
        $supplierId = (int) auth()->id();
        $gridRequest = GridRequest::fromHttpRequest($request);

        $page = GridQueryApplier::apply(
            query: $this->supplierPeriodsQuery($supplierId),
            request: $gridRequest,
            columns: $this->indexGridColumnMap($supplierId),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('periods.year')
                    ->orderByRaw('periods.month IS NULL DESC')
                    ->orderByDesc('periods.month');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('periods.id');
            },
        );

        $periodIds = $page->rows->pluck('id')->all();
        $activePrsByPeriod = collect();
        $accessiblePrsByPeriod = collect();
        $quotationsByPeriod = collect();

        if ($periodIds !== []) {
            $activePrsByPeriod = PurchaseRequisition::whereIn('period_id', $periodIds)
                ->whereIn('status', ['submitted', 'bidding'])
                ->visibleToSupplier($supplierId)
                ->get(['id', 'period_id'])
                ->groupBy('period_id');

            $accessiblePrsByPeriod = PurchaseRequisition::whereIn('period_id', $periodIds)
                ->accessibleBySupplier($supplierId)
                ->get(['id', 'period_id'])
                ->groupBy('period_id');

            $quotationsByPeriod = Quotation::where('supplier_id', $supplierId)
                ->whereHas('purchaseRequisition', static function (Builder $query) use ($periodIds): void {
                    $query->whereIn('period_id', $periodIds);
                })
                ->with('purchaseRequisition:id,period_id')
                ->get(['id', 'pr_id', 'supplier_id', 'status'])
                ->groupBy(static fn (Quotation $q) => $q->purchaseRequisition?->period_id);
        }

        return GridResponse::fromPage(
            page: $page,
            rowMapper: static function (Period $period) use ($request, $activePrsByPeriod, $accessiblePrsByPeriod, $quotationsByPeriod): array {
                $periodActivePrs = $activePrsByPeriod->get($period->id, collect());
                $periodAccessiblePrs = $accessiblePrsByPeriod->get($period->id, collect());
                $periodQuotations = $quotationsByPeriod->get($period->id, collect());

                $accessiblePrIds = $periodAccessiblePrs->pluck('id');
                $quotedPrIds = $periodQuotations->pluck('pr_id');
                $totalPrs = $accessiblePrIds->merge($quotedPrIds)->unique()->count();
                $respondedPrs = $periodQuotations->count();
                $rejectedPrs = $periodQuotations->where('status', 'rejected')->count();
                $quotedPrIdSet = $quotedPrIds->unique()->flip();
                $unrespondedPrs = $periodActivePrs->reject(static fn ($pr) => isset($quotedPrIdSet[$pr->id]))->count();

                $periodUrl = PortalPath::routePath('supplier.quotations.period', $period->id, $request);

                return GridResponse::row(
                    id: (string) $period->id,
                    cells: [
                        'period_name' => GridCells::link($period->display_label, $periodUrl, $period->display_label),
                        'status' => $period->status === 'open'
                            ? GridCells::status('open', __('status.finance.open'), 'success', 'circle-dot')
                            : GridCells::status('closed', __('status.claim.closed'), 'neutral'),
                        'unresponded_prs' => $unrespondedPrs > 0
                            ? GridCells::status(
                                (string) $unrespondedPrs,
                                trans_choice('purchasing.copy.pr_count', $unrespondedPrs, ['count' => $unrespondedPrs]),
                                'error',
                            )
                            : GridCells::number(0, '—', 0),
                        'responded_prs' => $respondedPrs > 0
                            ? GridCells::status(
                                (string) $respondedPrs,
                                trans_choice('purchasing.copy.pr_count', $respondedPrs, ['count' => $respondedPrs]),
                                'info',
                            )
                            : GridCells::number(0, '—', 0),
                        'rejected_prs' => $rejectedPrs > 0
                            ? GridCells::status(
                                (string) $rejectedPrs,
                                trans_choice('purchasing.copy.pr_count', $rejectedPrs, ['count' => $rejectedPrs]),
                                'neutral',
                            )
                            : GridCells::number(0, '—', 0),
                    ],
                    actions: [
                        GridAction::make(
                            key: 'detail',
                            label: __('common.actions.details'),
                            url: $periodUrl,
                            primary: true,
                            icon: 'eye',
                        ),
                    ],
                    mmtRef: $period->display_label,
                    extraMeta: [
                        'metrics' => [
                            'total_prs' => $totalPrs,
                            'responded_prs' => $respondedPrs,
                            'rejected_prs' => $rejectedPrs,
                            'unresponded_prs' => $unrespondedPrs,
                        ],
                    ],
                );
            },
        );
    }

    private function supplierPeriodsQuery(int $supplierId): Builder
    {
        return Period::query()
            ->where('periods.status', 'open')
            ->where(static function (Builder $periodQuery) use ($supplierId): void {
                $periodQuery->whereHas('purchaseRequisitions', static function (Builder $query) use ($supplierId): void {
                    $query->accessibleBySupplier($supplierId);
                })->orWhereHas('purchaseRequisitions.quotations', static function (Builder $query) use ($supplierId): void {
                    $query->where('supplier_id', $supplierId);
                });
            });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function indexGridColumnDefinitions(): array
    {
        return [
            [
                'field' => 'period_name',
                'headerName' => __('supplier.copy.procurement_period'),
                'type' => 'link',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'text',
                'flex' => 1.5,
                'minWidth' => 210,
            ],
            [
                'field' => 'status',
                'headerName' => __('supplier.copy.status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'open', 'label' => __('status.finance.open')],
                    ['value' => 'closed', 'label' => __('status.claim.closed')],
                ],
                'width' => 136,
                'minWidth' => 112,
            ],
            [
                'field' => 'unresponded_prs',
                'headerName' => __('supplier.copy.awaiting_quotation'),
                'type' => 'status',
                'sortable' => false,
                'filter' => 'number',
                'width' => 165,
                'minWidth' => 135,
            ],
            [
                'field' => 'responded_prs',
                'headerName' => __('supplier.copy.submitted_quotations'),
                'type' => 'status',
                'sortable' => false,
                'filter' => 'number',
                'width' => 165,
                'minWidth' => 135,
            ],
            [
                'field' => 'rejected_prs',
                'headerName' => __('supplier.copy.rejected_quotations'),
                'type' => 'status',
                'sortable' => false,
                'filter' => 'number',
                'width' => 165,
                'minWidth' => 135,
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
                'width' => 124,
                'minWidth' => 108,
            ],
        ];
    }

    private function indexGridColumnMap(int $supplierId): GridColumnMap
    {
        $displayExpr = "CASE WHEN periods.month IS NULL THEN CAST(periods.year AS CHAR) ELSE CONCAT(COALESCE(periods.name, ''), ' (', LPAD(periods.month, 2, '0'), '/', periods.year, ')') END";

        $unrespondedSub = PurchaseRequisition::query()
            ->selectRaw('COUNT(*)')
            ->whereColumn('purchase_requisitions.period_id', 'periods.id')
            ->whereIn('purchase_requisitions.status', ['submitted', 'bidding'])
            ->visibleToSupplier($supplierId)
            ->whereDoesntHave('quotations', static fn (Builder $q) => $q->where('supplier_id', $supplierId));
        $unrespondedSql = $unrespondedSub->toSql();
        $unrespondedBindings = $unrespondedSub->getBindings();

        $respondedSql = 'SELECT COUNT(*) FROM quotations AS q INNER JOIN purchase_requisitions AS pr ON pr.id = q.pr_id AND pr.deleted_at IS NULL WHERE q.supplier_id = ? AND q.deleted_at IS NULL AND pr.period_id = periods.id';
        $rejectedSql = "SELECT COUNT(*) FROM quotations AS q INNER JOIN purchase_requisitions AS pr ON pr.id = q.pr_id AND pr.deleted_at IS NULL WHERE q.supplier_id = ? AND q.status = 'rejected' AND q.deleted_at IS NULL AND pr.period_id = periods.id";

        return GridColumnMap::make([
            GridColumn::text(
                key: 'period_name',
                dbColumn: 'periods.name',
                searchable: true,
                filterable: true,
                sortable: true,
                searchUsing: static function (Builder $q, string $term) use ($displayExpr): void {
                    GridEloquentFilters::applySubqueryText(
                        $q,
                        $displayExpr,
                        new GridFilterCriterion('period_name', GridFilterCriterion::OP_CONTAINS, $term),
                    );
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($displayExpr): void {
                    GridEloquentFilters::applySubqueryText($q, $displayExpr, $criterion);
                },
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderBy('periods.year', $direction)
                        ->orderByRaw('periods.month IS NULL '.$direction)
                        ->orderBy('periods.month', $direction)
                        ->orderBy('periods.name', $direction);
                },
            ),
            GridColumn::enum('status', 'periods.status', ['open', 'closed'], searchable: false, filterable: true, sortable: true),
            GridColumn::number(
                key: 'unresponded_prs',
                filterable: true,
                sortable: false,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($unrespondedSql, $unrespondedBindings): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $unrespondedSql, $unrespondedBindings, $criterion);
                },
            ),
            GridColumn::number(
                key: 'responded_prs',
                filterable: true,
                sortable: false,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($respondedSql, $supplierId): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $respondedSql, [$supplierId], $criterion);
                },
            ),
            GridColumn::number(
                key: 'rejected_prs',
                filterable: true,
                sortable: false,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($rejectedSql, $supplierId): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $rejectedSql, [$supplierId], $criterion);
                },
            ),
        ]);
    }

    /**
     * Display PRs for a selected period.
     */
    public function period(Request $request, $period_id, UserPreferenceService $preferences)
    {
        Gate::authorize('viewAny', Quotation::class);
        $validated = QuotationExportFilters::validated($request, supplier: true);
        $period = Period::findOrFail($period_id);

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $tableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'supplier.quotations.period', $request);
        $gridColumns = $this->periodGridColumnDefinitions();

        $initialSearch = trim((string) ($validated['search'] ?? ''));
        $initialFilters = [];
        if (! empty($validated['pr_number'])) {
            $initialFilters['pr_number'] = [
                'op' => GridFilterCriterion::OP_CONTAINS,
                'val' => trim((string) $validated['pr_number']),
            ];
        }
        if (! empty($validated['status'])) {
            $initialFilters['status'] = [
                'op' => GridFilterCriterion::OP_EQ,
                'val' => (string) $validated['status'],
            ];
        }

        return view('supplier.quotations.period', compact(
            'period',
            'pageSize',
            'tableViewPayload',
            'gridColumns',
            'initialSearch',
            'initialFilters',
        ));
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for supplier quotations within a period.
     */
    public function periodGridData(
        Request $request,
        Period $period,
    ): GridResponse {
        Gate::authorize('viewAny', Quotation::class);

        $supplierId = (int) auth()->id();
        $filters = QuotationExportFilters::validated($request, supplier: true);
        $gridRequest = GridRequest::fromHttpRequest($request);
        $columnMap = $this->periodGridColumnMap($supplierId);

        $baseQuery = $this->buildPeriodQuery($period->id, $supplierId, $filters);

        if ($search = trim((string) ($filters['search'] ?? ''))) {
            $baseQuery->where(static function (Builder $group) use ($search): void {
                GridQueryApplier::applyLike($group, 'purchase_requisitions.pr_number', $search, GridFilterCriterion::OP_CONTAINS, false, 'and');
                GridQueryApplier::applyLike($group, 'purchase_requisitions.updated_at', $search, GridFilterCriterion::OP_CONTAINS, false, 'or');
            });
        }

        $page = GridQueryApplier::apply(
            query: $baseQuery,
            request: $gridRequest,
            columns: $columnMap,
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('purchase_requisitions.updated_at');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('purchase_requisitions.id');
            },
        );

        $actor = $request->user();
        // Rows are PRs; only the rows that open a quotation belong to the quotation record window.
        $viewQuotationKeys = [];
        $regionalFormatter = app(RegionalDisplayFormatter::class);
        $rows = $page->rows->map(static function (PurchaseRequisition $pr) use ($request, $supplierId, $actor, $regionalFormatter, &$viewQuotationKeys): array {
            $isCancelled = $pr->isCancelledForSupplier($supplierId);
            $quotation = $pr->quotations->first();
            $effectiveStatus = $isCancelled ? 'cancelled' : ($quotation ? (string) $quotation->status : 'unresponded');

            $actions = [];
            $primaryLinkUrl = null;

            if ($isCancelled) {
                $requestUrl = PortalPath::routePath('supplier.requests.show', $pr, $request);
                $primaryLinkUrl = $requestUrl;
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: $requestUrl,
                    primary: true,
                    icon: 'eye',
                );
            } else {
                // Delegate write vs read-only action eligibility to the authoritative Gate 2 SUP-01 resolver
                // so de-invited drafts, completed PR drafts, and PO/award-frozen quotations never link to create().
                $resolvedAction = $actor !== null
                    ? $pr->supplierQuotationAction($actor)
                    : ['type' => null, 'url' => null, 'quotation' => $quotation];
                $createUrl = PortalPath::routePath('supplier.quotations.create', $pr, $request);
                $resolvedQuotation = $resolvedAction['quotation'] ?? $quotation;
                $showUrl = $resolvedQuotation ? PortalPath::routePath('supplier.quotations.show', $resolvedQuotation, $request) : null;

                if ($resolvedAction['type'] === 'create') {
                    $primaryLinkUrl = $createUrl;
                    $actions[] = GridAction::make(
                        key: 'create_quotation',
                        label: __('supplier.copy.create_quotation'),
                        url: $createUrl,
                        primary: true,
                        tone: 'primary',
                        icon: 'plus',
                    );
                    $actions[] = GridAction::make(
                        key: 'detail',
                        label: __('supplier.copy.create_quotation'),
                        url: $createUrl,
                        icon: 'eye',
                    );
                } elseif ($resolvedAction['type'] === 'continue') {
                    $primaryLinkUrl = $createUrl;
                    $actions[] = GridAction::make(
                        key: 'continue_quotation',
                        label: __('supplier.copy.continue'),
                        url: $createUrl,
                        primary: true,
                        tone: 'primary',
                        icon: 'pencil',
                    );
                    $actions[] = GridAction::make(
                        key: 'detail',
                        label: __('supplier.copy.continue'),
                        url: $createUrl,
                        icon: 'eye',
                    );
                } elseif ($resolvedAction['type'] === 'revise') {
                    $primaryLinkUrl = $createUrl;
                    $actions[] = GridAction::make(
                        key: 'revise_quotation',
                        label: __('supplier.copy.revise_quotation'),
                        url: $createUrl,
                        primary: true,
                        tone: 'warning',
                        icon: 'pencil',
                    );
                    $actions[] = GridAction::make(
                        key: 'detail',
                        label: __('supplier.copy.revise_quotation'),
                        url: $createUrl,
                        icon: 'eye',
                    );
                } elseif ($resolvedAction['type'] === 'view' && $showUrl !== null) {
                    $viewQuotationKeys[] = $resolvedQuotation->getRouteKey();
                    $primaryLinkUrl = $showUrl;
                    $actions[] = GridAction::make(
                        key: 'detail',
                        label: __('common.actions.details'),
                        url: $showUrl,
                        primary: true,
                        icon: 'eye',
                    );
                }
            }

            $statusCell = match ($effectiveStatus) {
                'cancelled' => GridCells::status('cancelled', __('status.pr.cancelled'), 'error', 'circle-x'),
                'unresponded' => GridCells::status('unresponded', __('supplier.copy.not_responded'), 'error'),
                'draft' => GridCells::status('draft', __('supplier.copy.draft'), 'neutral'),
                'revision_requested' => GridCells::status('revision_requested', __('supplier.copy.revision_requested'), 'warning'),
                'submitted' => GridCells::status(
                    raw: 'submitted',
                    label: __('supplier.copy.submitted').($quotation?->submitted_at ? ' ('.BusinessTime::format($quotation->submitted_at, 'd M Y H:i').')' : ''),
                    tone: 'success',
                ),
                'all_unavailable' => GridCells::status('all_unavailable', __('supplier.copy.all_unavailable'), 'neutral'),
                'accepted' => GridCells::status('accepted', __('supplier.copy.accepted'), 'info'),
                'rejected' => GridCells::status('rejected', __('supplier.copy.rejected'), 'error'),
                default => GridCells::status($effectiveStatus, ucwords($effectiveStatus), 'neutral'),
            };

            $itemCount = (int) $pr->items_count;
            $itemCountCell = $isCancelled
                ? GridCells::number(raw: null, formatted: '—', maxDecimals: 0)
                : GridCells::number(
                    raw: $itemCount,
                    formatted: trans_choice('purchasing.copy.item_count', $itemCount, ['count' => $itemCount]),
                    maxDecimals: 0,
                );

            return GridResponse::row(
                id: $pr->getRouteKey(),
                cells: [
                    'pr_number' => $primaryLinkUrl !== null
                        ? GridCells::link($pr->pr_number, $primaryLinkUrl)
                        : GridCells::text($pr->pr_number, $pr->pr_number ?? '—'),
                    'updated_at' => GridCells::datetime(
                        raw: $pr->updated_at,
                        formatted: $pr->updated_at ? BusinessTime::format($pr->updated_at, 'd M Y, H:i') : '—',
                    ),
                    'quotation_deadline_at' => $isCancelled
                        ? GridCells::datetime(null, '—', tz: '')
                        : QuotationDeadlineGrid::cell($pr->quotation_deadline_at, (string) $pr->status, $regionalFormatter),
                    'item_count' => $itemCountCell,
                    'status' => $statusCell,
                ],
                actions: $actions,
                mmtRef: (string) ($pr->pr_number ?? $pr->getRouteKey()),
                smartPanelUrl: PortalPath::routePath('context-panel.show', ['entityType' => 'import-pr', 'hash' => $pr->getRouteKey()], $request),
            );
        })->values()->all();

        PurchasingNavigation::rememberRecordWindow('supplier.quotations.index', $viewQuotationKeys);

        return new GridResponse(
            page: $page,
            rows: $rows,
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildPeriodQuery(int $periodId, int $supplierId, array $filters): Builder
    {
        $query = PurchaseRequisition::query()
            ->select([
                'purchase_requisitions.id',
                'purchase_requisitions.period_id',
                'purchase_requisitions.pr_number',
                'purchase_requisitions.status',
                'purchase_requisitions.updated_at',
                'purchase_requisitions.quotation_deadline_at',
            ])
            ->with([
                'quotations' => static fn ($q) => $q
                    ->select(['id', 'pr_id', 'supplier_id', 'status', 'submitted_at'])
                    ->where('supplier_id', $supplierId),
            ])
            ->withCount('items')
            ->withExists([
                'allInvitedSuppliers as has_any_invitations',
                'invitedSuppliers as has_invitations',
                'invitedSuppliers as is_invited' => static fn ($q) => $q->where('users.id', $supplierId),
                'cancelledInvitedSuppliers as is_cancelled_invitation' => static fn ($q) => $q->where('users.id', $supplierId),
            ])
            ->where('purchase_requisitions.period_id', $periodId)
            ->accessibleBySupplier($supplierId);

        if ($prNumber = trim((string) ($filters['pr_number'] ?? ''))) {
            GridQueryApplier::applyLike($query, 'purchase_requisitions.pr_number', $prNumber, GridFilterCriterion::OP_CONTAINS);
        }

        if (! empty($filters['status'])) {
            self::applySupplierQuotationStatusFilter($query, $supplierId, (string) $filters['status']);
        }

        return $query;
    }

    private function periodGridColumnMap(int $supplierId): GridColumnMap
    {
        // Mask cancelled PR item counts as NULL in SQL too so numeric QBE filters/sorts cannot leak them.
        $visibleItemCountSub = "CASE WHEN purchase_requisitions.status = 'cancelled' OR EXISTS (SELECT 1 FROM purchase_requisition_suppliers AS prs_c WHERE prs_c.pr_id = purchase_requisitions.id AND prs_c.supplier_id = ? AND prs_c.cancelled_at IS NOT NULL) THEN NULL ELSE (SELECT COUNT(*) FROM pr_items AS pi_cnt WHERE pi_cnt.pr_id = purchase_requisitions.id) END";
        $effectiveStatusSub = "CASE WHEN purchase_requisitions.status = 'cancelled' OR EXISTS (SELECT 1 FROM purchase_requisition_suppliers AS prs_s WHERE prs_s.pr_id = purchase_requisitions.id AND prs_s.supplier_id = ? AND prs_s.cancelled_at IS NOT NULL) THEN 'cancelled' ELSE COALESCE((SELECT q_st.status FROM quotations AS q_st WHERE q_st.pr_id = purchase_requisitions.id AND q_st.supplier_id = ? AND q_st.deleted_at IS NULL ORDER BY q_st.id DESC LIMIT 1), 'unresponded') END";

        return GridColumnMap::make([
            GridColumn::text(
                key: 'pr_number',
                dbColumn: 'purchase_requisitions.pr_number',
                sortable: true,
                filterable: true,
            ),
            GridColumn::datetime(
                key: 'updated_at',
                dbColumn: 'purchase_requisitions.updated_at',
                sortable: true,
                filterable: true,
            ),
            QuotationDeadlineGrid::supplierColumn($supplierId),
            GridColumn::number(
                key: 'item_count',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($visibleItemCountSub, $supplierId): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw(
                        "(({$visibleItemCountSub}) IS NULL) ASC, ({$visibleItemCountSub}) {$direction}",
                        [$supplierId, $supplierId],
                    );
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($visibleItemCountSub, $supplierId): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $visibleItemCountSub, [$supplierId], $criterion);
                },
            ),
            GridColumn::enum(
                key: 'status',
                allowedValues: ['unresponded', 'draft', 'revision_requested', 'submitted', 'all_unavailable', 'accepted', 'rejected', 'cancelled'],
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($effectiveStatusSub, $supplierId): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$effectiveStatusSub}) {$direction}", [$supplierId, $supplierId]);
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($supplierId): void {
                    self::applySupplierQuotationStatusCriterion($q, $supplierId, $criterion);
                },
            ),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function periodGridColumnDefinitions(): array
    {
        return [
            [
                'field' => 'pr_number',
                'headerName' => __('supplier.copy.pr_number'),
                'type' => 'link',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'text',
                'width' => 196,
                'minWidth' => 156,
            ],
            [
                'field' => 'updated_at',
                'headerName' => __('supplier.copy.date_issued'),
                'type' => 'datetime',
                'sortable' => true,
                'filter' => 'date',
                'width' => 180,
                'minWidth' => 156,
            ],
            QuotationDeadlineGrid::definition(),
            [
                'field' => 'item_count',
                'headerName' => __('supplier.copy.items'),
                'type' => 'number',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 132,
                'minWidth' => 104,
            ],
            [
                'field' => 'status',
                'headerName' => __('supplier.copy.my_quotation_status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'flex' => 1.2,
                'minWidth' => 196,
                'filterOptions' => [
                    ['value' => 'unresponded', 'label' => __('supplier.copy.awaiting_quotation')],
                    ['value' => 'draft', 'label' => __('supplier.copy.draft')],
                    ['value' => 'revision_requested', 'label' => __('supplier.copy.revision_requested')],
                    ['value' => 'submitted', 'label' => __('supplier.copy.submitted')],
                    ['value' => 'all_unavailable', 'label' => __('supplier.copy.all_unavailable')],
                    ['value' => 'accepted', 'label' => __('supplier.copy.accepted')],
                    ['value' => 'rejected', 'label' => __('supplier.copy.rejected')],
                    ['value' => 'cancelled', 'label' => __('status.pr.cancelled')],
                ],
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
                'width' => 188,
                'minWidth' => 160,
            ],
        ];
    }

    private static function applySupplierQuotationStatusFilter(Builder $query, int $supplierId, string $status): void
    {
        if ($status === 'cancelled') {
            $query->cancelledForSupplier($supplierId);

            return;
        }

        if ($status === 'unresponded') {
            $query->whereIn('purchase_requisitions.status', ['submitted', 'bidding'])
                ->whereDoesntHave('cancelledInvitedSuppliers', static fn ($s) => $s->where('users.id', $supplierId))
                ->whereDoesntHave('quotations', static fn ($q) => $q->where('supplier_id', $supplierId));

            return;
        }

        $query->whereNot(static fn (Builder $cancelled) => $cancelled->cancelledForSupplier($supplierId))
            ->whereHas('quotations', static function (Builder $q) use ($supplierId, $status): void {
                $q->where('supplier_id', $supplierId)->where('status', $status);
            });
    }

    private static function applySupplierQuotationStatusCriterion(Builder $query, int $supplierId, GridFilterCriterion $criterion): void
    {
        $allowed = ['unresponded', 'draft', 'revision_requested', 'submitted', 'all_unavailable', 'accepted', 'rejected', 'cancelled'];
        $op = $criterion->op;

        if ($op === GridFilterCriterion::OP_EMPTY) {
            // Every visible requisition has a computed effective status (never blank).
            $query->whereRaw('1 = 0');

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            return;
        }

        if ($op === GridFilterCriterion::OP_IN) {
            $valid = array_values(array_intersect($criterion->values, $allowed));
            if ($valid === []) {
                return;
            }
            $query->where(static function (Builder $group) use ($supplierId, $valid): void {
                foreach ($valid as $idx => $status) {
                    $method = $idx === 0 ? 'where' : 'orWhere';
                    $group->{$method}(static function (Builder $branch) use ($supplierId, $status): void {
                        self::applySupplierQuotationStatusFilter($branch, $supplierId, $status);
                    });
                }
            });

            return;
        }

        $val = $criterion->val;
        if ($val === null || ! in_array($val, $allowed, true)) {
            return;
        }

        if ($op === GridFilterCriterion::OP_EQ) {
            self::applySupplierQuotationStatusFilter($query, $supplierId, $val);

            return;
        }

        if ($op === GridFilterCriterion::OP_NEQ) {
            $query->whereNot(static function (Builder $branch) use ($supplierId, $val): void {
                self::applySupplierQuotationStatusFilter($branch, $supplierId, $val);
            });
        }
    }

    /**
     * Passive availability check polled by the quotation form to detect mid-form cancellation.
     */
    public function availability(Request $request, $pr_id): JsonResponse
    {
        Gate::authorize('viewAny', Quotation::class);
        $supplierId = (int) auth()->id();

        $pr = PurchaseRequisition::query()
            ->select(['id', 'pr_number', 'status', 'cancelled_at', 'quotation_deadline_at'])
            ->withExists([
                'cancelledInvitedSuppliers as is_cancelled_invitation' => fn ($query) => $query->where('users.id', $supplierId),
            ])
            ->findOrFail($pr_id);

        if (! $pr->isAccessibleBySupplier($supplierId)) {
            abort(403, __('supplier.copy.you_are_not_invited_to_submit_a_quotation_for_this_requisition'));
        }

        $isCancelledForSupplier = $pr->isCancelledForSupplier($supplierId);
        $available = ! $isCancelledForSupplier && in_array($pr->status, ['submitted', 'bidding'], true);

        $code = match (true) {
            $pr->isCancelled() => ProcurementAvailabilityException::CODE_PR_CANCELLED,
            $isCancelledForSupplier => ProcurementAvailabilityException::CODE_INVITATION_CANCELLED,
            ! $available => ProcurementAvailabilityException::CODE_PR_UNAVAILABLE,
            default => null,
        };

        $message = match ($code) {
            ProcurementAvailabilityException::CODE_PR_CANCELLED => __('supplier_requests.availability.pr_cancelled_banner'),
            ProcurementAvailabilityException::CODE_INVITATION_CANCELLED => __('supplier_requests.availability.invitation_cancelled_banner'),
            ProcurementAvailabilityException::CODE_PR_UNAVAILABLE => __('supplier.copy.this_requisition_is_no_longer_available_for_quotation'),
            default => null,
        };

        $deadline = $isCancelledForSupplier ? null : $pr->quotation_deadline_at;

        return response()->json([
            'deadline_at' => QuotationDeadline::iso($deadline),
            'server_now' => QuotationDeadline::iso(now()),
            'deadline_label' => $deadline ? app(RegionalDisplayFormatter::class)->zonedTimestamp($deadline) : null,
            'available' => $available,
            'status' => $isCancelledForSupplier ? 'cancelled' : ($available ? 'open' : 'closed'),
            'code' => $code,
            'message' => $message,
            'redirect_url' => route('supplier.requests.show', $pr),
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    /**
     * Display the quotation create/edit form for a selected PR.
     */
    public function create($pr_id)
    {
        Gate::authorize('create', Quotation::class);
        $supplierId = (int) auth()->id();
        $pr = PurchaseRequisition::with([
            'allInvitedSuppliers',
            'quotations' => fn ($q) => $q->where('supplier_id', $supplierId),
        ])->findOrFail($pr_id);

        if (! $pr->isAccessibleBySupplier($supplierId)) {
            abort(403, __('supplier.copy.you_are_not_invited_to_submit_a_quotation_for_this_requisition'));
        }

        if ($pr->isCancelledForSupplier($supplierId)) {
            $warning = $pr->isCancelled()
                ? __('supplier_requests.availability.pr_cancelled_redirect')
                : __('supplier_requests.availability.invitation_cancelled_redirect');

            return redirect()->route('supplier.requests.show', $pr)->with('warning', $warning);
        }

        if (! in_array($pr->status, ['submitted', 'bidding'], true)) {
            return redirect()->route('supplier.quotations.index')->with('error', __('supplier.copy.this_requisition_is_not_available_for_quotation'));
        }

        $pr->load('items');

        // Find an existing quotation.
        $quotation = Quotation::with('items.attachments')
            ->where('pr_id', $pr_id)
            ->where('supplier_id', $supplierId)
            ->first();

        // Final quotations are read-only; drafts and revision_requested quotations can be edited.
        if ($quotation && ! $quotation->canBeRevisedBySupplier()) {
            return redirect()->route('supplier.quotations.show', $quotation)
                ->with('info', __('supplier.copy.you_have_already_submitted_a_quotation_for_this_requisition'));
        }
        // store() refuses to revise a quotation an award or PO refers to; do not
        // offer a form that can only be refused.
        if ($quotation && $quotation->isReferencedByAwardOrPurchaseOrder()) {
            return redirect()->route('supplier.quotations.show', $quotation)
                ->with('error', __('supplier.copy.this_quotation_is_locked_or_used_by_an_award_or_purchase_order_and_cannot_be_changed'));
        }
        if ($quotation) {
            Gate::authorize('update', $quotation);
        }

        $revisionDraft = $quotation?->status === Quotation::STATUS_REVISION_REQUESTED
            ? $quotation->revisionDraft()->first()
            : null;
        $revisionDraftSavedAt = null;
        $revisionDraftItemsChanged = false;
        $revisionDraftVersion = null;
        if ($revisionDraft) {
            $payload = $revisionDraft->payload;
            $draftLines = collect($payload['items'])->keyBy('pr_item_id');
            $publishedLines = $quotation->items->keyBy('pr_item_id');
            $revisionDraftItemsChanged = $draftLines->keys()->sort()->values()->all() !== $pr->items->pluck('id')->sort()->values()->all();
            $revisionDraftSavedAt = app(RegionalDisplayFormatter::class)->timestamp($revisionDraft->updated_at);
            $revisionDraftVersion = hash('sha256', json_encode([$payload, $pr->items->modelKeys()], JSON_THROW_ON_ERROR));

            $quotation = clone $quotation;
            $quotation->fill(Arr::only($payload, ['currency', 'estimated_delivery', 'payment_terms', 'validity_period', 'general_notes']));
            $quotation->setRelation('items', $pr->items
                ->filter(fn ($prItem) => $draftLines->has($prItem->id))
                ->map(function ($prItem) use ($draftLines, $publishedLines): QuotationItem {
                    $line = $draftLines->get($prItem->id);
                    $item = new QuotationItem(Arr::except($line, 'keep_existing_attachment'));
                    $item->setRelation('attachments', $line['keep_existing_attachment']
                        ? ($publishedLines->get($prItem->id)?->attachments ?? collect())
                        : collect());

                    return $item;
                })->values());
        }

        $currencyOptions = ExchangeRate::CURRENCIES;
        $supplierCurrency = old('currency', $quotation?->currency);
        if (! in_array($supplierCurrency, $currencyOptions, true)) {
            $supplierCurrency = '';
        }

        $supplierRate = $supplierCurrency ? ExchangeRate::latestRate($supplierCurrency) : null;
        $currencyRates = ExchangeRate::query()
            ->whereIn('currency', $currencyOptions)
            ->orderByDesc('valid_from')
            ->get()
            ->unique('currency')
            ->mapWithKeys(fn ($rate) => [$rate->currency => (float) $rate->rate_to_idr])
            ->all();

        $surplusOffersAllowed = ProcurementFeatures::surplusOffersAllowed();
        $shipmentMtcEnabled = ProcurementFeatures::shipmentMtcEnabled();

        return view('supplier.quotations.create', compact(
            'pr', 'quotation', 'supplierCurrency', 'supplierRate', 'currencyOptions', 'currencyRates',
            'surplusOffersAllowed', 'shipmentMtcEnabled', 'revisionDraftSavedAt', 'revisionDraftItemsChanged', 'revisionDraftVersion',
        ));
    }

    public function importTemplate(Request $request, $pr_id)
    {
        try {
            $pr = $this->importableRequisition($pr_id);
        } catch (ProcurementAvailabilityException $exception) {
            $pr = PurchaseRequisition::findOrFail($pr_id);

            return $this->cancelledAvailabilityResponse($request, $pr, $exception->errorCode, $exception->getMessage());
        }

        $safeNumber = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $pr->pr_number ?? ''), '_');
        $safeNumber = $safeNumber !== '' ? $safeNumber : 'PR_'.$pr->id;

        return Excel::download(
            new QuotationImportTemplateExport($pr->id),
            'template_import_quotation_'.$safeNumber.'.xlsx'
        );
    }

    /**
     * GEN-03 Mode 1: download the entered, unsaved form as an import-compatible
     * XLSX. Authorised like import-preview; validated before any output; no
     * database write and no ExportJob.
     */
    public function exportForm(Request $request, $pr_id)
    {
        try {
            $pr = $this->importableRequisition($pr_id);
        } catch (ProcurementAvailabilityException $exception) {
            $pr = PurchaseRequisition::findOrFail($pr_id);

            return $this->cancelledAvailabilityResponse($request, $pr, $exception->errorCode, $exception->getMessage());
        }

        $validated = ExportQuotationFormRequest::validateFor($request, $pr);
        $safeNumber = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $pr->pr_number ?? ''), '_');
        $safeNumber = $safeNumber !== '' ? $safeNumber : 'PR_'.$pr->id;

        $response = Excel::download(
            new QuotationFormExport($pr, $validated['items']),
            'template_import_quotation_'.$safeNumber.'.xlsx'
        );
        $response->headers->set('Cache-Control', 'no-store, private');
        // The file is written; do not leave the export's value binder registered globally.
        Cell::setValueBinder(new DefaultValueBinder);

        return $response;
    }

    public function importPreview(Request $request, $pr_id)
    {
        try {
            $pr = $this->importableRequisition($pr_id);
        } catch (ProcurementAvailabilityException $exception) {
            $pr = PurchaseRequisition::findOrFail($pr_id);

            return $this->cancelledAvailabilityResponse($request, $pr, $exception->errorCode, $exception->getMessage(), forceJson: true);
        }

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

        $import = new QuotationItemsImport($pr->items);

        try {
            SpreadsheetImportReader::import($import, $request->file('import_file'));
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(
                $this->importFailurePayload([__('supplier.copy.the_spreadsheet_could_not_be_read_verify_the_file_and_try_again')]),
                422
            );
        }

        return response()->json(
            $import->preview(),
            $import->hasBlockingErrors() ? 422 : 200
        );
    }

    /**
     * Save quotation as draft or submitted.
     */
    public function store(Request $request, $pr_id)
    {
        Gate::authorize('create', Quotation::class);
        $supplierId = (int) auth()->id();
        $pr = PurchaseRequisition::with([
            'allInvitedSuppliers',
            'items.materialMaster',
        ])->findOrFail($pr_id);

        if (! $pr->isAccessibleBySupplier($supplierId)) {
            abort(403, __('supplier.copy.you_are_not_invited_to_submit_a_quotation_for_this_requisition'));
        }

        if ($pr->isCancelledForSupplier($supplierId)) {
            $code = $pr->isCancelled()
                ? ProcurementAvailabilityException::CODE_PR_CANCELLED
                : ProcurementAvailabilityException::CODE_INVITATION_CANCELLED;

            return $this->cancelledAvailabilityResponse($request, $pr, $code);
        }

        if (! in_array($pr->status, ['submitted', 'bidding'], true)) {
            if ($request->expectsJson()) {
                return $this->cancelledAvailabilityResponse(
                    $request,
                    $pr,
                    ProcurementAvailabilityException::CODE_PR_UNAVAILABLE,
                    __('supplier.copy.this_requisition_is_not_available_for_quotation'),
                );
            }

            return redirect()->route('supplier.quotations.index')->with('error', __('supplier.copy.this_requisition_is_not_available_for_quotation'));
        }

        $payload = StoreQuotationRequest::validateFor($request, $pr, $this->submissionService);

        try {
            return $this->submissionService->save(
                $request,
                $pr,
                $pr_id,
                $payload['validated'],
                $payload['allUnavailable'],
            );
        } catch (ProcurementAvailabilityException $exception) {
            // The requisition is still open, only late: nothing is locked and the input is kept.
            if ($exception->errorCode === ProcurementAvailabilityException::CODE_DEADLINE_PASSED) {
                return $request->expectsJson()
                    ? response()->json([
                        'success' => false,
                        'code' => $exception->errorCode,
                        'message' => $exception->getMessage(),
                        'errors' => ['action' => [$exception->getMessage()]],
                    ], 422)
                    : back()->withInput()->with('error', $exception->getMessage());
            }

            return $this->cancelledAvailabilityResponse($request, $pr, $exception->errorCode, $exception->getMessage());
        }
    }

    /**
     * Display quotation details.
     */
    public function show($id)
    {
        $quotation = Quotation::with(['items.prItem', 'items.attachments', 'items.award.purchaseOrder', 'purchaseOrders', 'purchaseRequisition.period', 'exchange_rate'])
            ->findOrFail($id);

        Gate::authorize('view', $quotation);

        $conversation = $quotation->negotiationThread?->conversation;
        if ($conversation && ! $conversation->isMember(auth()->id())) {
            $conversation = null;
        }
        $conversation ??= Conversation::where('conversable_type', PurchaseRequisition::class)
            ->where('conversable_id', $quotation->pr_id)
            ->where('supplier_user_id', auth()->id())->forUser(auth()->user())
            ->oldest('id')->first();

        $recordNav = PurchasingNavigation::recordWindowNavigation('supplier.quotations.index', 'supplier.quotations.show', $quotation->getRouteKey());

        return view('supplier.quotations.show', compact('quotation', 'conversation', 'recordNav'));
    }

    private function importableRequisition($prId): PurchaseRequisition
    {
        Gate::authorize('create', Quotation::class);
        $supplier = auth()->user();

        if (! $supplier || ! $supplier->is_active) {
            abort(403, __('supplier.copy.this_supplier_account_is_not_active'));
        }

        $supplierId = (int) $supplier->id;
        $pr = PurchaseRequisition::with([
            'items',
            'allInvitedSuppliers',
            'quotations' => fn ($query) => $query->where('supplier_id', $supplierId),
        ])->findOrFail($prId);

        if (! $pr->isAccessibleBySupplier($supplierId)) {
            abort(403, __('supplier.copy.you_are_not_invited_to_submit_a_quotation_for_this_requisition'));
        }

        if ($pr->isCancelledForSupplier($supplierId)) {
            throw new ProcurementAvailabilityException(
                $pr->isCancelled()
                    ? ProcurementAvailabilityException::CODE_PR_CANCELLED
                    : ProcurementAvailabilityException::CODE_INVITATION_CANCELLED,
                $pr->isCancelled()
                    ? __('supplier_requests.availability.pr_cancelled_toast')
                    : __('supplier_requests.availability.invitation_cancelled_toast'),
            );
        }

        if (! in_array($pr->status, ['submitted', 'bidding'], true)) {
            abort(403, __('supplier.copy.this_requisition_is_not_available_for_quotation_import'));
        }

        $quotation = $pr->quotations->first();

        if ($quotation && ! $quotation->canBeRevisedBySupplier()) {
            abort(403, __('supplier.copy.this_quotation_can_no_longer_be_imported_or_changed'));
        }
        if ($quotation) {
            Gate::authorize('update', $quotation);
        }

        return $pr;
    }

    private function cancelledAvailabilityResponse(
        Request $request,
        PurchaseRequisition $pr,
        string $code,
        ?string $message = null,
        bool $forceJson = false,
    ): JsonResponse|RedirectResponse {
        $resolvedMessage = $message ?? match ($code) {
            ProcurementAvailabilityException::CODE_PR_CANCELLED => __('supplier_requests.availability.pr_cancelled_toast'),
            ProcurementAvailabilityException::CODE_INVITATION_CANCELLED => __('supplier_requests.availability.invitation_cancelled_toast'),
            default => __('supplier.copy.this_requisition_is_no_longer_available_for_quotation'),
        };

        $isCancelledCode = in_array($code, [
            ProcurementAvailabilityException::CODE_PR_CANCELLED,
            ProcurementAvailabilityException::CODE_INVITATION_CANCELLED,
        ], true);

        $redirectUrl = $isCancelledCode
            ? route('supplier.requests.show', $pr)
            : route('supplier.quotations.index');

        if ($forceJson || $request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => false,
                'code' => $code,
                'status' => $isCancelledCode ? 'cancelled' : 'closed',
                'message' => $resolvedMessage,
                'redirect' => $redirectUrl,
            ], 409);
        }

        return redirect($redirectUrl)->with($isCancelledCode ? 'warning' : 'error', $resolvedMessage);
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
}
