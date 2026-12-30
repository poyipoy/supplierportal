<?php

namespace App\Support\Grid;

use App\Http\Requests\Export\Filters\RequisitionExportFilters;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Services\RegionalDisplayFormatter;
use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\NumberFormat;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Server-side AG Grid builder for Purchasing -> Purchase Requisitions (`purchasing.purchase_requisitions`).
 *
 * Counts how many suppliers answered; no offer value leaves (sealed requisitions included).
 */
final class PurchaseRequisitionGridBuilder
{
    public const TABLE_KEY = 'purchasing.purchase_requisitions';

    public function __construct(private readonly RegionalDisplayFormatter $formatter) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(): array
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

    public function gridResponse(Request $request, int $actorId): GridResponse
    {
        $filters = RequisitionExportFilters::validated($request);
        $gridRequest = GridRequest::fromHttpRequest($request);
        $columnMap = $this->columnMap();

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
        );

        $rows = $page->rows->map(fn (PurchaseRequisition $pr): array => $this->mapRow($pr, $request, $actorId))->values()->all();

        $hashids = array_map(static fn (array $row): string => $row['id'], $rows);
        PurchasingNavigation::rememberRecordWindow('purchasing.requisitions.index', $hashids);

        return new GridResponse(
            page: $page,
            rows: $rows,
            totals: $totals,
        );
    }

    /**
     * @return array{label: string, tone: string, tooltip: ?string}
     */
    public static function statusMeta(string $status, int $submittedSupplierCount): array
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
     * @return array<string, mixed>
     */
    private function mapRow(PurchaseRequisition $pr, Request $request, int $actorId): array
    {
        $detailUrl = PortalPath::httpPath(PurchasingNavigation::toRoute('purchasing.requisitions.show', $pr, false), $request);
        $editUrl = PortalPath::httpPath(PurchasingNavigation::toRoute('purchasing.requisitions.edit', $pr, false), $request);
        $previewUrl = PortalPath::routePath('purchasing.requisitions.items-preview', $pr, $request);
        $smartPanelUrl = PortalPath::routePath('context-panel.show', ['entityType' => 'import-pr', 'hash' => $pr->getRouteKey()], $request);

        $statusMeta = self::statusMeta((string) $pr->status, (int) ($pr->submitted_supplier_count ?? 0));
        $notes = trim((string) preg_replace('/\s+/u', ' ', (string) $pr->notes));
        $itemCount = (int) $pr->items_count;
        $invitedCount = (int) $pr->invited_suppliers_count;
        $totalKgRaw = Money::normalize((string) ($pr->total_kg ?? '0'), 4);
        $totalKgFormatted = $this->formatter->number(NumberFormat::maxDecimals((float) $totalKgRaw), 'decimal').' kg';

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
                    formatted: $this->formatter->number((string) $invitedCount, 'plain'),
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
                'quotation_deadline_at' => QuotationDeadlineGrid::cell($pr->quotation_deadline_at, (string) $pr->status, $this->formatter),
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

    private function columnMap(): GridColumnMap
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
                formatted: $this->formatter->number(NumberFormat::maxDecimals((float) $totalKg), 'decimal').' kg',
                maxDecimals: 4,
                unit: 'kg',
            ),
        ];
    }
}
