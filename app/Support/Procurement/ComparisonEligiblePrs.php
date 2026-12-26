<?php

namespace App\Support\Procurement;

use App\Models\PurchaseRequisition;
use App\Support\Grid\GridQueryApplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Single source for "PRs that can be compared on Price Comparison": at least two
 * submitted/accepted/rejected quotations that are not sealed, created within the
 * last three years.
 * Used by the Inter-Supplier PR picker, its search endpoint and the PR zoom lookup.
 */
final class ComparisonEligiblePrs
{
    public static function query(string $term = ''): Builder
    {
        $eligibleQuotationCountsSub = DB::table('quotations')
            ->select('pr_id', DB::raw('COUNT(*) as quotation_count'))
            ->whereNull('deleted_at')
            ->whereIn('status', ['submitted', 'accepted', 'rejected'])
            ->groupBy('pr_id')
            ->havingRaw('COUNT(*) >= 2');
        SealedOffers::whereUnsealed($eligibleQuotationCountsSub);

        $query = PurchaseRequisition::query()
            ->select([
                'purchase_requisitions.id',
                'purchase_requisitions.period_id',
                'purchase_requisitions.pr_number',
                'purchase_requisitions.created_at',
                'eligible_quotations.quotation_count as eligible_quotation_count',
            ])
            ->joinSub($eligibleQuotationCountsSub, 'eligible_quotations', static function ($join): void {
                $join->on('eligible_quotations.pr_id', '=', 'purchase_requisitions.id');
            })
            ->with([
                'period:id,name,month,year',
                'items:id,pr_id,material_name',
            ])
            ->where('purchase_requisitions.created_at', '>=', now()->subYears(3));

        $term = trim($term);
        if ($term !== '') {
            $pattern = '%'.GridQueryApplier::escapeLike($term, '!').'%';
            $query->where(static function ($sub) use ($pattern): void {
                $sub->whereRaw("purchase_requisitions.pr_number LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereHas('period', static function ($periodQ) use ($pattern): void {
                        $periodQ->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]);
                    })
                    ->orWhereHas('items', static function ($itemQ) use ($pattern): void {
                        $itemQ->whereRaw("material_name LIKE ? ESCAPE '!'", [$pattern]);
                    });
            });
        }

        return $query;
    }

    /**
     * Picker option for one eligible PR (label, counts and a three-material preview).
     *
     * @return array{id: string, label: string, prNumber: string, period: string, quotationCount: int, quotationCountLabel: string, previewMaterials: string, search: string}
     */
    public static function option(PurchaseRequisition $pr): array
    {
        $quotationCount = (int) ($pr->eligible_quotation_count ?? 0);
        $itemCount = $pr->items->count();
        $prNumber = $pr->pr_number ?? __('purchasing.copy.draft');
        $periodLabel = $pr->period->display_label ?? $pr->period->name ?? '-';
        $quotationCountLabel = trans_choice('purchasing.copy.comparison_quotation_count', $quotationCount, ['count' => $quotationCount]);
        $label = $prNumber.' - '.$periodLabel.' ('.$quotationCountLabel.')';

        $previewMaterials = $pr->items->take(3)->pluck('material_name')->implode(', ');
        if ($itemCount > 3) {
            $previewMaterials .= ' ('.__('purchasing.copy.more_materials_count', ['count' => $itemCount - 3]).')';
        }

        return [
            'id' => (string) $pr->getRouteKey(),
            'label' => $label,
            'prNumber' => (string) $prNumber,
            'period' => (string) $periodLabel,
            'quotationCount' => $quotationCount,
            'quotationCountLabel' => $quotationCountLabel,
            'previewMaterials' => $previewMaterials,
            'search' => strtolower($label),
        ];
    }
}
