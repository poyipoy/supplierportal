<?php

namespace App\Support\Negotiation;

use App\Models\NegotiationOfferVersion;
use App\Support\Money;

final class OfferVersionComparator
{
    public function compare(NegotiationOfferVersion $from, NegotiationOfferVersion $to): array
    {
        $previous = $from->lines->keyBy('pr_item_id');
        $current = $to->lines->keyBy('pr_item_id');
        $rows = [];
        foreach ($previous->keys()->merge($current->keys())->unique()->sort() as $id) {
            $old = $previous->get($id);
            $new = $current->get($id);
            $fields = [];
            foreach (['material_name', 'shape', 'requested_qty', 'is_available', 'qty', 'price_per_kg', 'weight_per_unit', 'total_weight_kg', 'amount', 'dimensions', 'notes'] as $field) {
                $numeric = in_array($field, ['requested_qty', 'qty', 'weight_per_unit', 'total_weight_kg'], true)
                    || ($from->currency === $to->currency && in_array($field, ['price_per_kg', 'amount'], true));
                $fields[$field] = $this->field($old?->{$field}, $new?->{$field}, $numeric);
            }
            $rows[] = [
                'pr_item_id' => $id,
                'material_name' => $new?->material_name ?? $old?->material_name,
                'change' => $old === null ? 'added' : ($new === null ? 'removed' : (collect($fields)->contains(fn ($field) => $field['change'] !== 'same') ? 'updated' : 'same')),
                'fields' => $fields,
            ];
        }
        $terms = [];
        foreach (['currency', 'payment_terms', 'estimated_delivery', 'validity_period', 'response_due_date', 'total_amount', 'total_amount_idr'] as $field) {
            $old = $from->{$field};
            $new = $to->{$field};
            $terms[$field] = $this->field($old instanceof \DateTimeInterface ? $old->format('Y-m-d') : $old, $new instanceof \DateTimeInterface ? $new->format('Y-m-d') : $new, in_array($field, ['total_amount', 'total_amount_idr'], true) && ($field !== 'total_amount' || $from->currency === $to->currency));
        }

        return ['from' => $from->offer_version, 'to' => $to->offer_version, 'terms' => $terms, 'lines' => $rows];
    }

    private function field(mixed $from, mixed $to, bool $numeric): array
    {
        $change = $from === $to ? 'same' : ($from === null ? 'added' : ($to === null ? 'removed' : 'updated'));
        $delta = $numeric && $from !== null && $to !== null ? Money::subtract($to, $from, 4) : null;
        $percent = $delta !== null && Money::compare($from, '0', 4) !== 0
            ? bcdiv(bcmul($delta, '100', 8), Money::normalize($from, 4), 4) : null;

        return ['from' => $from, 'to' => $to, 'change' => $change, 'delta' => $delta, 'delta_percent' => $percent];
    }
}
