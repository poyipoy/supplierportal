<?php

namespace App\Exports;

use App\Contracts\AcceptsExportOptions;
use App\Contracts\TracksExportProgress;
use App\Exports\Advanced\Concerns\UsesColumnCatalog;
use App\Exports\Concerns\InteractsWithExportProgress;
use App\Exports\Concerns\StylesOperationalWorkbook;
use App\Http\Requests\Export\Filters\QuotationExportFilters;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Support\BusinessTime;
use App\Support\Procurement\SnapshotRate;
use App\Support\SpreadsheetCellSanitizer;
use Carbon\Carbon;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithCustomCsvSettings;
use Maatwebsite\Excel\Concerns\WithCustomQuerySize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

class QuotationsExport implements AcceptsExportOptions, FromQuery, HasLocalePreference, TracksExportProgress, WithColumnFormatting, WithColumnWidths, WithCustomChunkSize, WithCustomCsvSettings, WithCustomQuerySize, WithHeadings, WithMapping, WithStyles
{
    use InteractsWithExportProgress;
    use StylesOperationalWorkbook;
    use UsesColumnCatalog;

    /** GEN-03 Mode 2: display masks for the catalog XLSX path; cell values are unchanged. */
    private const NUMBER_MASKS = [
        'requested_quantity' => '#,##0',
        'offered_quantity' => '#,##0',
        'price_per_kg' => '#,##0.0000',
        'amount' => '#,##0.00##',
        'exchange_rate' => '#,##0.00##',
        'total_idr' => '#,##0.00##',
        'offer_weight_unit' => '#,##0.0000',
        'offer_total_weight' => '#,##0.0000',
        'requested_amount' => '#,##0.00##',
        'offer_amount' => '#,##0.00##',
        'requested_thickness' => '#,##0.0000',
        'requested_width' => '#,##0.0000',
        'requested_d_outer' => '#,##0.0000',
        'requested_d_inner' => '#,##0.0000',
        'requested_length' => '#,##0.0000',
        'offered_thickness' => '#,##0.0000',
        'offered_width' => '#,##0.0000',
        'offered_d_outer' => '#,##0.0000',
        'offered_d_inner' => '#,##0.0000',
    ];

    public function __construct(
        private readonly array $filters = [],
        private readonly ?int $forcedSupplierId = null,
        private readonly bool $includeDrafts = false
    ) {}

    public function query(): Builder
    {
        $statuses = [
            Quotation::STATUS_SUBMITTED,
            Quotation::STATUS_REVISION_REQUESTED,
            Quotation::STATUS_ACCEPTED,
            Quotation::STATUS_REJECTED,
            Quotation::STATUS_ALL_UNAVAILABLE,
        ];

        if ($this->includeDrafts) {
            array_unshift($statuses, Quotation::STATUS_DRAFT);
        }

        $query = QuotationItem::query()->with($this->hasExportOptions() ? $this->catalogEagerLoads() : [
            'quotation.supplier.supplier',
            'quotation.purchaseRequisition.period',
            'quotation.exchange_rate',
            'prItem',
        ])->whereHas('quotation', fn (Builder $quotation) => $quotation->whereIn('status', $statuses));

        if ($this->hasExportOptions()) {
            $query->whereHas('quotation', fn ($q) => QuotationExportFilters::apply($q, $this->filters, $this->forcedSupplierId));

            return $query->orderByDesc('quotation_id')->orderBy('id');
        }

        if (in_array($this->filters['status'] ?? null, ['unresponded', 'cancelled'], true)) {
            return $query->whereRaw('1 = 0');
        }

        if ($this->forcedSupplierId !== null) {
            $query->whereHas('quotation', fn (Builder $quotation) => $quotation->where('supplier_id', $this->forcedSupplierId));
        } else {
            $query->whereHas('quotation', fn (Builder $quotation) => $quotation->unsealed());
            if (! empty($this->filters['supplier_id'])) {
                $query->whereHas('quotation', fn (Builder $quotation) => $quotation->where('supplier_id', $this->filters['supplier_id']));
            }
        }

        if ($prNumber = trim((string) ($this->filters['pr_number'] ?? ''))) {
            $query->whereHas('quotation.purchaseRequisition', fn (Builder $pr) => $pr->where('pr_number', 'like', '%'.$prNumber.'%'));
        }

        if (! empty($this->filters['period_id'])) {
            $query->whereHas('quotation.purchaseRequisition', fn (Builder $pr) => $pr->where('period_id', $this->filters['period_id']));
        }

        if (! empty($this->filters['date_from'])) {
            $dateFrom = Carbon::createFromFormat('Y-m', $this->filters['date_from'])->startOfMonth();
            $query->whereHas('quotation', fn (Builder $quotation) => $quotation->where('submitted_at', '>=', $dateFrom));
        }

        if (! empty($this->filters['date_to'])) {
            $dateToExclusive = Carbon::createFromFormat('Y-m', $this->filters['date_to'])->startOfMonth()->addMonth();
            $query->whereHas('quotation', fn (Builder $quotation) => $quotation->where('submitted_at', '<', $dateToExclusive));
        }

        if (! empty($this->filters['status'])) {
            $query->whereHas('quotation', fn (Builder $quotation) => $quotation->where('status', $this->filters['status']));
        }

        if (! empty($this->filters['currency'])) {
            $query->whereHas('quotation', fn (Builder $quotation) => $quotation->where('currency', $this->filters['currency']));
        }

        if ($search = trim((string) ($this->filters['search'] ?? ''))) {
            $query->whereHas('quotation.purchaseRequisition', function (Builder $pr) use ($search) {
                $pr->where(function (Builder $searchQuery) use ($search) {
                    $searchQuery->where('pr_number', 'like', '%'.$search.'%')
                        ->orWhere('updated_at', 'like', '%'.$search.'%');
                });
            });
        }

        return $query->orderByDesc('quotation_id')->orderBy('id');
    }

    public function map($item): array
    {
        if ($this->hasExportOptions()) {
            return $this->catalogMap($item);
        }
        $quotation = $item->quotation;
        $supplierName = $quotation?->supplier?->supplier?->company_name
            ?: $quotation?->supplier?->name;
        $rate = SnapshotRate::forQuotation($quotation);
        $prItem = $item->prItem;
        $requestedAmount = $item->requested_amount;
        $offerAmount = $item->offer_amount;
        $amount = $offerAmount ?? 0.0;
        $pricePerKg = $item->price_per_kg === null ? null : (float) $item->price_per_kg;
        $requestedDimensions = $prItem?->dimension_label;
        $offeredDimensions = $item->available_dimension_label;

        return [
            SpreadsheetCellSanitizer::text($quotation?->purchaseRequisition?->pr_number),
            SpreadsheetCellSanitizer::text($quotation?->purchaseRequisition?->period?->display_label ?? $quotation?->purchaseRequisition?->period?->name),
            SpreadsheetCellSanitizer::text($supplierName),
            SpreadsheetCellSanitizer::text(strtoupper((string) $quotation?->currency)),
            SpreadsheetCellSanitizer::text($prItem?->material_name),
            SpreadsheetCellSanitizer::text($prItem?->hs_code),
            $prItem?->quantity_value,
            SpreadsheetCellSanitizer::text($requestedDimensions !== '-' ? $requestedDimensions : null),
            $item->available_qty,
            SpreadsheetCellSanitizer::text($offeredDimensions !== '-' ? $offeredDimensions : null),
            $pricePerKg,
            $amount,
            $rate,
            SnapshotRate::toIdr($offerAmount, $rate),
            SpreadsheetCellSanitizer::text($item->notes),
            SpreadsheetCellSanitizer::text($quotation?->statusLabel()),
            $quotation?->submitted_at ? BusinessTime::format($quotation->submitted_at, 'Y-m-d H:i:s', false) : '-',
            $item->is_available ? __('status.availability.available') : __('status.availability.not_available'),
            $item->available_length_display !== '-' ? $item->available_length_display : null,
            $item->offered_weight_per_unit === null ? null : (float) $item->offered_weight_per_unit,
            SpreadsheetCellSanitizer::text($item->offered_weight_source),
            $item->offered_total_weight,
            $requestedAmount,
            $offerAmount,
        ];
    }

    public function collection(): Collection
    {
        return $this->query()->get()->map(fn (QuotationItem $item) => $this->map($item));
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function progressTotalRows(): int
    {
        return $this->querySize();
    }

    public function headings(): array
    {
        if ($this->hasExportOptions()) {
            return $this->catalogHeadings();
        }

        return [
            __('exports.headings.pr_number'),
            __('exports.headings.period'),
            __('exports.headings.supplier'),
            __('exports.headings.currency'),
            __('exports.headings.material'),
            __('exports.headings.hs_code'),
            __('exports.headings.requested_quantity'),
            __('exports.headings.requested_dimensions'),
            __('exports.headings.offered_quantity'),
            __('exports.headings.offered_dimensions'),
            __('exports.headings.price_per_kg'),
            __('exports.headings.amount'),
            __('exports.headings.exchange_rate'),
            __('exports.headings.total_idr'),
            __('exports.headings.item_notes'),
            __('exports.headings.status'),
            __('exports.headings.submitted_at').' ('.BusinessTime::label().')',
            __('exports.headings.availability'),
            __('exports.headings.offered_length'),
            __('exports.headings.offer_weight_unit'),
            __('exports.headings.offer_weight_source'),
            __('exports.headings.offer_total_weight'),
            __('exports.headings.requested_amount'),
            __('exports.headings.offer_amount'),
        ];
    }

    public function columnFormats(): array
    {
        // The legacy (no-options) path and CSV keep their exact output.
        if (! $this->hasExportOptions() || ! $this->catalogStylesEnabled()) {
            return [];
        }
        $formats = [];
        foreach ($this->selectedColumns() as $index => $column) {
            if (isset(self::NUMBER_MASKS[$column->key])) {
                $formats[Coordinate::stringFromColumnIndex($index + 1)] = self::NUMBER_MASKS[$column->key];
            }
        }

        return $formats;
    }

    public function columnWidths(): array
    {
        if ($this->hasExportOptions()) {
            return $this->catalogWidths();
        }

        return [
            'A' => 18,
            'B' => 16,
            'C' => 22,
            'D' => 10,
            'E' => 22,
            'F' => 14,
            'G' => 12,
            'H' => 24,
            'I' => 12,
            'J' => 24,
            'K' => 18,
            'L' => 18,
            'M' => 16,
            'N' => 18,
            'O' => 24,
            'P' => 18,
            'Q' => 20,
            'R' => 18,
            'S' => 16,
            'T' => 16,
            'U' => 18,
            'V' => 16,
            'W' => 18,
            'X' => 18,
        ];
    }

    protected function workbookPresentationEnabled(): bool
    {
        return $this->catalogStylesEnabled();
    }

    protected function workbookWrappedColumns(): array
    {
        return $this->hasExportOptions() ? $this->catalogWrappedColumns() : ['C', 'E', 'H', 'J', 'O', 'P'];
    }

    protected function workbookNumberFormats(): array
    {
        return array_merge($this->catalogNumberFormats(), $this->columnFormats());
    }

    public function exportNumberFormats(): array
    {
        return $this->workbookNumberFormats();
    }
}
