<?php

namespace App\Support\Grid;

use App\Services\RegionalDisplayFormatter;
use App\Support\Procurement\QuotationDeadline;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

/** The quotation deadline column of the requisition grids (Purchasing list, supplier request and period lists). */
final class QuotationDeadlineGrid
{
    public const FIELD = 'quotation_deadline_at';

    private const DB_COLUMN = 'purchase_requisitions.quotation_deadline_at';

    /**
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'field' => self::FIELD,
            'headerName' => __('procurement.deadline.label'),
            'type' => 'datetime',
            'sortable' => true,
            'filter' => 'date',
            'stacked' => true,
            'width' => 208,
            'minWidth' => 176,
        ];
    }

    public static function column(): GridColumn
    {
        return GridColumn::datetime(
            key: self::FIELD,
            dbColumn: self::DB_COLUMN,
            sortable: true,
            // Requisitions without a deadline go last in both directions.
            sortUsing: static function (Builder $query, string $direction): void {
                $query->orderByRaw(self::DB_COLUMN.' IS NULL')
                    ->orderBy(self::DB_COLUMN, strtolower($direction) === 'asc' ? 'asc' : 'desc');
            },
            filterable: true,
        );
    }

    /**
     * The same column for a supplier. Rows cancelled for them hide the deadline, so SQL
     * treats it as empty too and sorting or filtering cannot reveal it.
     */
    public static function supplierColumn(int $supplierId): GridColumn
    {
        $visible = "CASE WHEN purchase_requisitions.status = 'cancelled' OR EXISTS (SELECT 1 FROM purchase_requisition_suppliers AS prs_d WHERE prs_d.pr_id = purchase_requisitions.id AND prs_d.supplier_id = ? AND prs_d.cancelled_at IS NOT NULL) THEN NULL ELSE ".self::DB_COLUMN.' END';

        return GridColumn::datetime(
            key: self::FIELD,
            sortable: true,
            sortUsing: static function (Builder $query, string $direction) use ($visible, $supplierId): void {
                $direction = strtolower($direction) === 'asc' ? 'ASC' : 'DESC';
                $query->orderByRaw("(({$visible}) IS NULL) ASC, ({$visible}) {$direction}", [$supplierId, $supplierId]);
            },
            filterable: true,
            filterUsing: static function (Builder $query, GridFilterCriterion $criterion) use ($visible, $supplierId): void {
                GridEloquentFilters::applySubqueryDateTime($query, $visible, [$supplierId], $criterion);
            },
        );
    }

    /**
     * Absolute time in the reader's zone; the time left underneath while offers are collected.
     *
     * @return array<string, mixed>
     */
    public static function cell(?DateTimeInterface $deadline, string $status, RegionalDisplayFormatter $formatter): array
    {
        // The formatter already names the zone, so the cell adds none.
        if ($deadline === null) {
            return GridCells::datetime(null, __('procurement.deadline.none'), tz: '');
        }

        return GridCells::datetime(
            $deadline,
            $formatter->zonedTimestamp($deadline),
            tz: '',
            subtitle: in_array($status, ['submitted', 'bidding'], true)
                ? QuotationDeadline::remainingLabel($deadline)
                : null,
        );
    }
}
