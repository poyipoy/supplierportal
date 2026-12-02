<?php

namespace App\Services\Ga;

use App\Models\GaEntertainmentRelation;
use App\Models\Supplier;
use App\Models\User;

/**
 * Relation suggestions for the nominative form, limited to rows the user recorded
 * on submitted claims or settlements (decision K3: no shared customer master, so
 * one salesperson's contacts never appear for another).
 */
class GaRelationSuggestions
{
    /**
     * @return list<array<string, mixed>>
     */
    public function forUser(User $user, string $term): array
    {
        $bs = chr(92);
        $like = '%'.str_replace([$bs, '%', '_'], [$bs.$bs, $bs.'%', $bs.'_'], mb_substr($term, 0, 100)).'%';

        return GaEntertainmentRelation::query()
            ->select(['relation_name', 'position', 'company_name', 'business_type'])
            ->whereHas('detail', fn ($detail) => $detail->where('recorded_by', $user->id))
            ->where(fn ($q) => $q->where('relation_name', 'like', $like)->orWhere('company_name', 'like', $like))
            ->groupBy('relation_name', 'position', 'company_name', 'business_type')
            ->orderByRaw('MAX(id) DESC')
            ->limit(20)
            ->get()
            ->map(fn (GaEntertainmentRelation $row): array => [
                'value' => implode('|', [$row->relation_name, $row->position, $row->company_name, $row->business_type]),
                'label' => $row->relation_name,
                'sublabel' => $row->position.' · '.$row->company_name,
                'searchKeywords' => mb_strtolower($row->relation_name.' '.$row->company_name),
                'dataset' => [
                    'name' => $row->relation_name,
                    'position' => $row->position,
                    'company' => $row->company_name,
                    'businessType' => $row->business_type,
                ],
            ])
            ->values()
            ->all();
    }

    /**
     * Active Local Suppliers from the vendor master, offered as the relation's company on
     * the payment voucher form. Only the company name is exposed. An empty term lists the
     * first suppliers alphabetically so the lookup is useful before any history exists.
     *
     * @return list<array<string, mixed>>
     */
    public function localSuppliers(string $term, int $limit = 20): array
    {
        $bs = chr(92);
        $term = mb_substr(trim($term), 0, 100);

        return Supplier::query()
            ->select(['id', 'company_name'])
            ->whereNotNull('company_name')
            ->where('company_name', '<>', '')
            ->whereHas('user', fn ($user) => $user->localEligible())
            ->when($term !== '', fn ($q) => $q->where('company_name', 'like', '%'.str_replace([$bs, '%', '_'], [$bs.$bs, $bs.'%', $bs.'_'], $term).'%'))
            ->orderBy('company_name')
            ->limit($limit)
            ->get()
            ->map(fn (Supplier $supplier): array => [
                'value' => 'supplier:'.$supplier->id,
                'label' => $supplier->company_name,
                'sublabel' => __('ga.entertainment.local_supplier_sublabel'),
                'searchKeywords' => mb_strtolower($supplier->company_name),
                'dataset' => ['company' => $supplier->company_name],
            ])
            ->values()
            ->all();
    }
}
