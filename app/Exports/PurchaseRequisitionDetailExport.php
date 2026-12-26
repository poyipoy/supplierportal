<?php

namespace App\Exports;

use App\Contracts\TracksExportProgress;
use App\Exports\Concerns\InteractsWithExportProgress;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Support\SpreadsheetCellSanitizer;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;

class PurchaseRequisitionDetailExport implements FromCollection, HasLocalePreference, TracksExportProgress, WithColumnWidths, WithHeadings
{
    use InteractsWithExportProgress;

    public function __construct(private readonly int $prId) {}

    public function authorizeUser(User $user): void
    {
        abort_unless($user->isAuthenticationEligible() && in_array($user->role, ['admin', 'purchasing'], true), 403);
    }

    public function collection()
    {
        $pr = PurchaseRequisition::with(['period', 'items'])->findOrFail($this->prId);
        $prTotalKg = $pr->items->sum(fn ($prItem) => $prItem->total_weight);

        return $pr->items->map(function ($item) use ($pr, $prTotalKg) {
            $specification = collect([
                $item->shape,
                $item->dimension_label !== '-' ? $item->dimension_label : null,
            ])->filter()->implode(' | ');

            return [
                SpreadsheetCellSanitizer::text($pr->pr_number, __('status.pr.draft')),
                SpreadsheetCellSanitizer::text($item->hs_code),
                SpreadsheetCellSanitizer::text($item->material_name),
                SpreadsheetCellSanitizer::text($specification),
                $item->quantity_value,
                (float) $item->weight_needed,
                (float) $item->total_weight,
                (float) $prTotalKg,
                SpreadsheetCellSanitizer::text($item->remark),
            ];
        });
    }

    public function headings(): array
    {
        return [__('exports.headings.pr_number'), __('exports.headings.hs_code'), __('exports.headings.material_name'), __('exports.headings.specification'), __('exports.headings.qty'), __('exports.headings.weight_unit'), __('exports.headings.total_weight'), __('exports.headings.pr_total_kg'), __('exports.headings.remark')];
    }

    public function progressTotalRows(): int
    {
        $requisition = PurchaseRequisition::query()
            ->select('id')
            ->findOrFail($this->prId);

        return $requisition->items()->count();
    }

    public function columnWidths(): array
    {
        return [
            'A' => 22,
            'B' => 16,
            'C' => 30,
            'D' => 38,
            'E' => 10,
            'F' => 15,
            'G' => 15,
            'H' => 15,
            'I' => 30,
        ];
    }
}
