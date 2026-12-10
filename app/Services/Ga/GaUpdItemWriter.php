<?php

namespace App\Services\Ga;

use App\Models\GaClaim;
use App\Models\GaUpdItem;
use App\Support\Ga\ClaimRules;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;

/**
 * Persists the multi-row UPD expense lines (`ga_upd_items`) for an UPD Employee or UPD Sales claim.
 * Must run inside the caller's transaction; existing rows are replaced atomically.
 */
class GaUpdItemWriter
{
    /**
     * @param  list<array<string, mixed>>  $items  validated upd_items[]
     * @return Collection<int, GaUpdItem>
     */
    public function replace(GaClaim $claim, array $items): Collection
    {
        GaUpdItem::where('ga_claim_id', $claim->id)->delete();

        foreach (array_values($items) as $index => $item) {
            $eligibility = strtoupper(trim((string) ($item['eligibility_code'] ?? GaUpdItem::ELIGIBILITY_E)));
            if (! in_array($eligibility, GaUpdItem::ELIGIBILITY_CODES, true)) {
                $eligibility = GaUpdItem::ELIGIBILITY_E;
            }

            $destination = trim((string) ($item['destination'] ?? ''));
            $kmOver60 = trim((string) ($item['km_over_60'] ?? ''));

            GaUpdItem::create([
                'ga_claim_id' => $claim->id,
                'sort_order' => $index,
                'item_date' => trim((string) $item['item_date']),
                'claim_description' => trim((string) $item['claim_description']),
                'destination' => $destination !== '' ? $destination : null,
                'eligibility_code' => $eligibility,
                'km_over_60' => $kmOver60 !== '' ? $kmOver60 : null,
                'km_before' => ClaimRules::normalizeKmValue($item['km_before'] ?? null),
                'km_after' => ClaimRules::normalizeKmValue($item['km_after'] ?? null),
                'km_net' => ClaimRules::normalizeKmValue($item['km_net'] ?? null),
                'amount' => Money::normalize((string) $item['amount']),
            ]);
        }

        return $claim->updItems()->get();
    }
}
