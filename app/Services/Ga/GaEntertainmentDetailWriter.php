<?php

namespace App\Services\Ga;

use App\Models\GaClaim;
use App\Models\GaEntertainmentDetail;
use App\Models\User;
use App\Support\Ga\ClaimRules;

/**
 * Persists the daftar nominatif record for a claim (Entertainment Sales claim or
 * ENTERTAINMENT advance request). Must run inside the caller's transaction; the
 * relation rows are replaced as a whole.
 */
class GaEntertainmentDetailWriter
{
    /**
     * @param  array<string, mixed>  $entertainment  validated entertainment.* input
     * @param  mixed  $relations  validated relations.* input
     */
    public function replace(GaClaim $claim, array $entertainment, mixed $relations, User $actor): GaEntertainmentDetail
    {
        $other = (string) config('ga_claims.entertainment_other_type', 'other');
        $type = (string) $entertainment['type'];

        $detail = GaEntertainmentDetail::updateOrCreate(
            ['ga_claim_id' => $claim->id],
            [
                'given_on' => $entertainment['given_on'],
                'entertainment_type' => $type,
                'entertainment_type_note' => $type === $other ? trim((string) ($entertainment['type_note'] ?? '')) : null,
                'venue_name' => trim((string) $entertainment['venue_name']),
                'venue_address' => trim((string) $entertainment['venue_address']),
                'business_purpose' => trim((string) $entertainment['business_purpose']),
                'internal_participants' => filled($entertainment['internal_participants'] ?? null)
                    ? trim((string) $entertainment['internal_participants'])
                    : null,
                'recorded_by' => $actor->id,
            ]
        );

        $detail->relations()->delete();
        foreach (ClaimRules::relationRows($relations) as $index => $row) {
            $detail->relations()->create([
                'relation_name' => $row['name'],
                'position' => $row['position'],
                'company_name' => $row['company'],
                'business_type' => $row['business_type'],
                'sort_order' => $index,
            ]);
        }

        return $detail->load('relations');
    }
}
