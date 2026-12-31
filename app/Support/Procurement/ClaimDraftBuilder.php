<?php

namespace App\Support\Procurement;

use App\Enums\QcDefectType;
use App\Models\PrItem;
use App\Models\QcInspection;
use App\Models\QcItem;

/**
 * What a material claim says about an inspection's NG materials: the rows of the ordered-versus-actual table
 * and the first draft of the claim description. Sizes and percentages come from QcItem::measurements().
 */
final class ClaimDraftBuilder
{
    /**
     * Upper size of a draft as the browser submits it. The description column takes 65,535 bytes, so this leaves
     * Purchasing room to add their own text.
     */
    public const MAX_BYTES = 50000;

    /** A note longer than this is left to the table when the draft would not fit with every note repeated. */
    private const LONG_NOTE = 300;

    /**
     * Relations materials() and draft() read; without them every row queries on its own.
     *
     * @return list<string>
     */
    public static function relations(string $prefix = ''): array
    {
        return [$prefix.'items.prItem', $prefix.'items.shipmentItem.quotationItem.prItem'];
    }

    /**
     * The NG rows, numbered in inspection order. A dimension with neither an ordered nor a measured value is left out.
     * Without a shipment line the offer is not known, so the compared size is only the requested one (`from_request`).
     *
     * `defect` is the code QC chose (QcDefectType), null for an inspection older than the defect types.
     *
     * @return list<array{number: int, name: ?string, shape: ?string, defect: ?string, note: ?string, from_request: bool, lines: list<array{field: string, ordered: ?string, requested: ?string, actual: ?string, percent: ?string, differs: bool}>}>
     */
    public static function materials(QcInspection $inspection): array
    {
        return $inspection->items->where('status', 'ng')->sortBy('id')->values()
            ->map(static function (QcItem $item, int $index): array {
                $lines = [];
                foreach ($item->measurements() as $field => $line) {
                    if ($line['display'] === null && $line['actual'] === null) {
                        continue;
                    }
                    $lines[] = [
                        'field' => $field,
                        'ordered' => $line['display'],
                        'requested' => $line['requested'],
                        'actual' => $line['actual'],
                        'percent' => $line['percent'],
                        'differs' => $line['differs'],
                    ];
                }
                $note = trim(str_replace(["\r\n", "\r"], "\n", (string) $item->notes));

                return [
                    'number' => $index + 1,
                    'name' => $item->prItem?->material_name,
                    'shape' => $item->prItem?->shape,
                    'defect' => $item->defect_code,
                    'note' => $note === '' ? null : $note,
                    'from_request' => $item->shipmentItem?->quotationItem === null,
                    'lines' => $lines,
                ];
            })
            ->all();
    }

    /**
     * Plain text in English whatever the reader's locale, because it is Import Core text sent to the supplier.
     * It states what QC recorded (defect type, measurements, note): no verdict and no cause. Empty when nothing is NG.
     */
    public static function draft(QcInspection $inspection): string
    {
        $materials = self::materials($inspection);
        if ($materials === []) {
            return '';
        }

        $po = $inspection->purchaseOrder?->po_number;
        $heading = $po === null ? self::text('heading_without_po') : self::text('heading', ['po' => $po]);

        $blocks = array_map(static fn (array $material): string => self::block($material), $materials);
        $draft = implode("\n\n", [$heading, ...$blocks]);
        if (self::submittedBytes($draft) <= self::MAX_BYTES) {
            return $draft;
        }

        $blocks = array_map(static fn (array $material): string => self::block($material, self::LONG_NOTE), $materials);
        $draft = implode("\n\n", [$heading, ...$blocks]);
        if (self::submittedBytes($draft) <= self::MAX_BYTES) {
            return $draft;
        }

        // Whole materials only, then say how many are missing: nothing is cut in the middle.
        $reserved = self::submittedBytes("\n\n".self::omitted(count($blocks)));
        $size = self::submittedBytes($heading);
        $kept = [$heading];
        foreach ($blocks as $block) {
            $size += self::submittedBytes("\n\n".$block);
            if ($size + $reserved > self::MAX_BYTES) {
                break;
            }
            $kept[] = $block;
        }
        $kept[] = self::omitted(count($blocks) - count($kept) + 1);

        return implode("\n\n", $kept);
    }

    /**
     * @param  array{number: int, name: ?string, shape: ?string, defect: ?string, note: ?string, from_request: bool, lines: list<array<string, mixed>>}  $material
     */
    private static function block(array $material, ?int $noteLimit = null): string
    {
        $shape = PrItem::canonicalShape($material['shape']);
        $shape = $shape === null ? $material['shape'] : trans('materials.shape.'.strtolower($shape), [], 'en');
        $title = $material['number'].'. '.($material['name'] ?? self::text('material_unknown'));
        $text = [$shape === null || $shape === '' ? $title : $title.' ('.$shape.')'];
        $defect = QcDefectType::labelFor($material['defect'], 'en');
        if ($defect !== null) {
            $text[] = self::text('defect', ['type' => $defect]);
        }

        $measured = array_filter($material['lines'], static fn (array $line): bool => $line['actual'] !== null);
        foreach ($measured as $line) {
            $weight = $line['field'] === 'weight';
            $unit = $weight ? ' kg' : ' mm';
            $label = $weight ? self::text('weight') : trans('materials.dimensions.'.$line['field'], [], 'en');
            $ordered = $line['ordered'] === null ? self::text('ordered_unknown') : self::text($material['from_request'] ? 'requested' : 'ordered', ['value' => $line['ordered'].$unit]);
            $percent = $line['percent'] === null ? '' : ' ('.self::signed($line['percent']).'%)';
            $text[] = '- '.$label.': '.$ordered.', '.self::text('actual', ['value' => $line['actual'].$unit]).$percent;
        }
        if ($measured === []) {
            $text[] = self::text('no_measurement');
        }

        if ($material['note'] !== null) {
            $text[] = $noteLimit !== null && mb_strlen($material['note']) > $noteLimit
                ? self::text('note_too_long')
                : self::text('note', ['note' => $material['note']]);
        }

        return implode("\n", $text);
    }

    private static function signed(string $percent): string
    {
        return $percent === '0' || str_starts_with($percent, '-') ? $percent : '+'.$percent;
    }

    /** Browsers submit each line break of a textarea as two bytes. */
    private static function submittedBytes(string $text): int
    {
        return strlen($text) + substr_count($text, "\n");
    }

    private static function omitted(int $count): string
    {
        return trans_choice('claims.draft.omitted', $count, ['count' => $count], 'en');
    }

    /** @param  array<string, string>  $replace */
    private static function text(string $key, array $replace = []): string
    {
        return trans('claims.draft.'.$key, $replace, 'en');
    }
}
