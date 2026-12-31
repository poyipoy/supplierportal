<?php

namespace App\Http\Requests\Qc;

use App\Enums\QcDefectType;
use App\Models\PrItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class StoreQcInspectionRequest extends FormRequest
{
    public const ACTUAL_FIELD_BY_DIMENSION = [
        'thickness' => 'actual_thickness',
        'd_inner' => 'actual_d_inner',
        'd_outer' => 'actual_d_outer',
        'width' => 'actual_width',
        'length' => 'actual_length',
        'weight' => 'actual_weight',
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @param  Collection<int, PrItem>  $poPrItems
     * @return array<string, mixed>
     */
    public static function validateFor(Request $request, Collection $poPrItems): array
    {
        self::prepareInspectionInput($request, $poPrItems);

        $validator = validator(
            $request->all(),
            self::rulesFor($request, $poPrItems),
            self::messagesFor(),
        );

        $validator->after(static function ($validator) use ($request): void {
            foreach ((array) $request->input('items', []) as $index => $itemData) {
                if (! is_array($itemData)) {
                    continue;
                }

                $hasGood = array_key_exists('good_qty', $itemData) && $itemData['good_qty'] !== null && $itemData['good_qty'] !== '';
                $hasNg = array_key_exists('ng_qty', $itemData) && $itemData['ng_qty'] !== null && $itemData['ng_qty'] !== '';

                if ($hasGood !== $hasNg) {
                    $missingField = $hasGood ? 'ng_qty' : 'good_qty';
                    $validator->errors()->add(
                        "items.{$index}.{$missingField}",
                        __('qc.entry.qty_pair_required', ['position' => (int) $index + 1])
                    );

                    continue;
                }

                if (! $hasGood || ! $hasNg || ! is_numeric($itemData['good_qty']) || ! is_numeric($itemData['ng_qty'])) {
                    continue;
                }

                $status = (string) ($itemData['status'] ?? '');
                $ngQty = (int) $itemData['ng_qty'];

                if ($status === 'ok' && $ngQty > 0) {
                    $validator->errors()->add(
                        "items.{$index}.ng_qty",
                        __('qc.entry.ng_qty_must_be_zero_when_ok', ['position' => (int) $index + 1])
                    );
                }

                if ($status === 'ng' && $ngQty < 1) {
                    $validator->errors()->add(
                        "items.{$index}.ng_qty",
                        __('qc.entry.ng_qty_required_when_ng', ['position' => (int) $index + 1])
                    );
                }
            }
        });

        return $validator->validate();
    }

    /**
     * @param  Collection<int, PrItem>  $poPrItems
     * @return array<string, mixed>
     */
    public static function rulesFor(Request $request, Collection $poPrItems): array
    {
        $rules = [
            'items' => 'required|array',
            'items.*.pr_item_id' => ['required', Rule::in($poPrItems->keys()->all())],
            'items.*.actual_thickness' => 'nullable|numeric',
            'items.*.actual_d_inner' => 'nullable|numeric',
            'items.*.actual_d_outer' => 'nullable|numeric',
            'items.*.actual_width' => 'nullable|numeric',
            'items.*.actual_length' => 'nullable|numeric',
            'items.*.actual_weight' => 'nullable|numeric|gt:0|max:999999.9999',
            'items.*.status' => 'required|in:ok,ng',
            'items.*.good_qty' => 'nullable|integer|min:0|max:999999',
            'items.*.ng_qty' => 'nullable|integer|min:0|max:999999',
            'items.*.notes' => 'nullable|string',
            'attachments' => 'nullable|array',
            'attachments.*' => 'nullable|array',
            'attachments.*.*' => 'nullable|file|mimes:jpg,jpeg,png|max:10240',
        ];

        foreach ($request->input('items', []) as $index => $itemData) {
            // QC-01: every dimension of a known shape is measured, for OK and NG alike. The shape is
            // the stored PR item's; a missing or unknown shape keeps the weight-only inspection.
            $shape = PrItem::canonicalShape($poPrItems->get($itemData['pr_item_id'] ?? null)?->shape);
            foreach (PrItem::relevantDimensionFields($shape) as $dimension) {
                $rules["items.{$index}.".self::ACTUAL_FIELD_BY_DIMENSION[$dimension]] = 'required|numeric|gt:0|max:999999.9999';
            }
            if (($itemData['status'] ?? null) === 'ng') {
                $rules["items.{$index}.defect_code"] = ['required', Rule::in(QcDefectType::cases())];
                if (($itemData['defect_code'] ?? null) === QcDefectType::OTHER->value) {
                    $rules["items.{$index}.notes"] = 'required|string';
                }
                $rules["attachments.{$index}"] = 'required|array|min:1';
                $rules["attachments.{$index}.*"] = 'required|file|mimes:jpg,jpeg,png|max:10240';
            }
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public static function messagesFor(): array
    {
        $measurements = [];
        foreach (self::ACTUAL_FIELD_BY_DIMENSION as $dimension => $field) {
            $name = $dimension === 'weight' ? __('qc.copy.weight_unit') : PrItem::dimensionLabel($dimension);
            $measurements["items.*.{$field}.required"] = __('qc.entry.line_missing', ['measurement' => $name]);
            foreach (['numeric', 'gt', 'max'] as $rule) {
                $measurements["items.*.{$field}.{$rule}"] = __('qc.entry.line_out_of_range', ['measurement' => $name]);
            }
        }

        // The validator fills :position with the line number, the first index of the key.
        $onLine = static fn (string $key, array $replace = []): string => __('qc.entry.line_message', ['message' => __($key, $replace)]);

        return [
            ...$measurements,
            'items.*.pr_item_id.in' => $onLine('qc.copy.the_inspected_material_does_not_match_this_po'),
            'items.*.defect_code.required' => $onLine('qc.entry.defect_missing'),
            'items.*.defect_code.in' => $onLine('qc.entry.defect_missing'),
            'items.*.notes.required' => $onLine('qc.entry.defect_note_missing', ['type' => QcDefectType::OTHER->label()]),
            'attachments.*.required' => $onLine('qc.copy.evidence_photos_are_required_for_every_ng_item'),
            'attachments.*.min' => $onLine('qc.copy.evidence_photos_are_required_for_every_ng_item'),
            'attachments.*.*.required' => $onLine('qc.copy.evidence_photos_are_required_for_every_ng_item'),
            'attachments.*.*.mimes' => $onLine('qc.copy.ng_evidence_photos_must_be_jpg_jpeg_or_png_files'),
            'attachments.*.*.max' => $onLine('qc.copy.each_ng_evidence_photo_must_not_exceed_10mb'),
        ];
    }

    /**
     * @param  Collection<int, PrItem>  $poPrItems
     */
    public static function prepareInspectionInput(Request $request, Collection $poPrItems): void
    {
        $items = $request->input('items');

        if (! is_array($items)) {
            return;
        }

        $prepared = [];
        foreach ($items as $index => $itemData) {
            if (! is_array($itemData)) {
                continue;
            }

            $prItem = $poPrItems->get((int) ($itemData['pr_item_id'] ?? 0));
            $prepared[$index] = array_merge(
                $itemData,
                self::sanitizeActualMeasurements($itemData, $prItem)
            );
        }

        $request->merge(['items' => $prepared]);
    }

    /**
     * @param  array<string, mixed>  $itemData
     * @return array<string, mixed>
     */
    public static function sanitizeActualMeasurements(array $itemData, ?PrItem $prItem): array
    {
        $relevantDimensions = $prItem
            ? PrItem::relevantDimensionFields(PrItem::canonicalShape($prItem->shape))
            : [];
        $relevantDimensions[] = 'weight';

        $measurements = [];
        foreach (self::ACTUAL_FIELD_BY_DIMENSION as $dimension => $field) {
            $measurements[$field] = in_array($dimension, $relevantDimensions, true)
                ? ($itemData[$field] ?? null)
                : null;
        }

        return $measurements;
    }
}
