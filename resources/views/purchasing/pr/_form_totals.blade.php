{{-- Server-calculated footer totals (PUR-02). Calculated by the server without saving and verified again on save. --}}
@php
    $isFlushTotals = \App\Support\Ui\Surface::flush();
    $formatter = app(\App\Services\RegionalDisplayFormatter::class);
    $sourceItems = old('items') ?? (isset($pr) ? $pr->items?->toArray() : null) ?? [];
    $initialQty = 0;
    $initialKg = \App\Support\Money::normalize(0, 4);
    foreach ($sourceItems as $rawItem) {
        $itemArr = is_array($rawItem) ? $rawItem : (method_exists($rawItem, 'toArray') ? $rawItem->toArray() : []);
        $rawQty = is_int($itemArr['quantity'] ?? null) ? (string) $itemArr['quantity'] : trim((string) ($itemArr['quantity'] ?? ''));
        $qty = preg_match('/^[1-9]\d*$/', $rawQty) === 1 ? (int) $rawQty : null;
        if ($qty !== null) {
            $initialQty += $qty;
        }
        $uKg = is_numeric($itemArr['weight_needed'] ?? null) ? (float) $itemArr['weight_needed'] : 0.0;
        if ($uKg > 0 && $qty !== null) {
            $initialKg = \App\Support\Money::add($initialKg, \App\Support\Money::multiply($uKg, $qty, 4), 4);
        }
    }
    $initialQtyDisplay = $formatter->number(number_format($initialQty, 0, '.', ','), 'international');
    $initialKgDisplay = $formatter->money($initialKg, 4, 'international');
@endphp
<tfoot
    id="prFormTotals"
    class="tw:bg-surface-container-low"
    data-totals-url="{{ route('purchasing.material-calculations.totals') }}"
    data-calculating-text="{{ __('procurement.totals.calculating') }}"
    data-error-text="{{ __('procurement.totals.sync_error') }}"
>
    <tr>
        @if($isFlushTotals)
            <td class="pr-sticky-select" data-matrix-col="select" aria-hidden="true"></td>
            <td class="pr-sticky-drill" data-matrix-col="drill" aria-hidden="true"></td>
        @endif
        <td class="pr-sticky-number" data-matrix-col="number" aria-hidden="true"></td>
        <td class="pr-sticky-material" data-matrix-col="material" aria-hidden="true"></td>
        <th scope="row" colspan="3" class="tw:text-end tw:font-semibold tw:whitespace-nowrap">
            {{ __('procurement.totals.total') }}
        </th>
        <td colspan="2" class="tw:text-center tw:font-bold ui-tabular-nums tw:whitespace-nowrap">
            <span class="tw:sr-only">{{ __('procurement.totals.total_qty') }}:</span>
            <output id="prFormTotalQty" aria-live="polite">{{ $initialQtyDisplay }}</output>
        </td>
        <td colspan="{{ count(\App\Models\PrItem::FIXED_DIMENSION_ORDER) + 1 }}" class="tw:text-end tw:font-semibold tw:text-on-surface-variant tw:whitespace-nowrap">{{ __('procurement.totals.total_kg') }}</td>
        <td class="tw:text-end tw:font-bold ui-tabular-nums tw:whitespace-nowrap">
            <output id="prFormTotalKg" aria-live="polite">{{ $initialKgDisplay }}</output>
        </td>
        <td></td>
        @if(! $isFlushTotals)
            <td class="pr-sticky-action" data-matrix-col="action" aria-hidden="true"></td>
        @endif
    </tr>
</tfoot>
