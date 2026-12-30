<?php

namespace App\Support\Grid;

use App\Models\Period;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Support\PortalPath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Server-side AG Grid builder for Supplier -> Quotations (`supplier.quotations`): one row per period.
 *
 * The caller authorizes the request and passes the supplier the rows belong to.
 */
final class SupplierQuotationPeriodGridBuilder
{
    public const TABLE_KEY = 'supplier.quotations';

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(): array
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

    /**
     * @param  int  $supplierId  Owner (`users.id`) every row and count is limited to.
     */
    public function gridResponse(Request $request, int $supplierId): GridResponse
    {
        $gridRequest = GridRequest::fromHttpRequest($request);

        $page = GridQueryApplier::apply(
            query: $this->periodsQuery($supplierId),
            request: $gridRequest,
            columns: $this->columnMap($supplierId),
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

    /**
     * Open periods holding a requisition the supplier may see or has already quoted.
     */
    public function periodsQuery(int $supplierId): Builder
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

    private function columnMap(int $supplierId): GridColumnMap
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
}
