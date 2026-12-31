<?php

namespace Tests\Support;

use App\Models\PrItem;

/**
 * Gate 2 QC-01: inspections of a known shape must report every relevant dimension, and an NG material its
 * defect type. This fills what a test does not care about, the dimensions from the stored PR item (values
 * a test sets are kept), so existing workflow tests keep testing their own behaviour.
 */
final class QcMeasurements
{
    /** @param list<array<string, mixed>> $items */
    public static function complete(array $items): array
    {
        return array_map(function (array $item): array {
            $prItem = PrItem::query()->find($item['pr_item_id'] ?? null);
            foreach (PrItem::relevantDimensionFields(PrItem::canonicalShape($prItem?->shape)) as $dimension) {
                $item['actual_'.$dimension] ??= (float) ($prItem->{$dimension} ?? 1);
            }
            if (($item['status'] ?? null) === 'ng') {
                $item['defect_code'] ??= 'size';
            }

            return $item;
        }, $items);
    }
}
