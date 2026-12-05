<?php

namespace App\Services\Ga;

use App\Models\GaClaim;
use App\Models\GaEntertainmentDetail;
use App\Models\User;
use App\Support\Ga\ClaimRules;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;

/**
 * Persists the multi-event daftar nominatif records for a claim
 * (Entertainment Sales claim or ENTERTAINMENT advance settlement).
 * Must run inside the caller's transaction; existing events and relations are replaced as a whole.
 */
class GaEntertainmentDetailWriter
{
    /**
     * @param  list<array<string, mixed>>  $items  validated entertainment_items[]
     * @return Collection<int, GaEntertainmentDetail>
     */
    public function replace(GaClaim $claim, array $items, User $actor, ?string $claimPurpose = null): Collection
    {
        $other = (string) config('ga_claims.entertainment_other_type', 'other');
        $fallbackPurpose = $claimPurpose !== null && trim($claimPurpose) !== '' ? trim($claimPurpose) : null;

        // Replace all existing event details (child relations cascade via FK).
        GaEntertainmentDetail::where('ga_claim_id', $claim->id)->delete();

        foreach (array_values($items) as $index => $item) {
            $type = (string) $item['type'];
            $itemPurpose = filled($item['business_purpose'] ?? null)
                ? trim((string) $item['business_purpose'])
                : $fallbackPurpose;

            $detail = GaEntertainmentDetail::create([
                'ga_claim_id' => $claim->id,
                'sort_order' => $index,
                'given_on' => $item['given_on'],
                'entertainment_type' => $type,
                'entertainment_type_note' => $type === $other ? trim((string) ($item['type_note'] ?? '')) : null,
                'venue_name' => trim((string) $item['venue_name']),
                'venue_address' => trim((string) $item['venue_address']),
                'amount' => Money::normalize((string) $item['amount']),
                'total_person' => (int) $item['total_person'],
                'business_purpose' => $itemPurpose,
                'internal_participants' => filled($item['internal_participants'] ?? null)
                    ? trim((string) $item['internal_participants'])
                    : null,
                'recorded_by' => $actor->id,
            ]);

            foreach (ClaimRules::relationRows($item['relations'] ?? []) as $relIndex => $row) {
                $detail->relations()->create([
                    'relation_name' => $row['name'],
                    'position' => $row['position'],
                    'company_name' => $row['company'],
                    'business_type' => $row['business_type'],
                    'sort_order' => $relIndex,
                ]);
            }
        }

        return $claim->entertainmentDetails()->with('relations')->get();
    }
}
