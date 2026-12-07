{{--
    Multi-PR PO detail: the banner row that heads one PR group (Purchasing and Supplier PO show).
    Render it inside the caller's <tbody class="ui-po-group-banner">; the group's item rows live in
    the next <tbody id="{{ $groupBodyId }}" data-group-body>, which the toggle collapses
    (resources/js/table-group-toggles.js). The subtotal cells sit under the Amount and IDR columns.

    @param string      $groupBodyId   id of the item tbody this banner controls
    @param string|null $prNumber
    @param string|null $periodLabel
    @param string|null $rateText      Pre-formatted locked-rate text, null to omit
    @param int         $itemCount
    @param float       $subtotal      Sum of the group's line amounts (quotation currency)
    @param string      $currency
    @param float|null  $subtotalIdr   null when the snapshot rate is unavailable
    @param int         $leadColspan   Columns before the Amount column
    @param int         $trailColspan  Columns after the IDR column
    @param string      $rowClass
--}}
<tr class="{{ $rowClass }}">
    <td colspan="{{ $leadColspan }}" class="tw:py-1.5 tw:ps-2">
        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-0.5">
            <button
                type="button"
                class="ui-focus-ring tw:group tw:inline-flex tw:min-h-6 tw:cursor-pointer tw:items-center tw:gap-1 tw:rounded-ui-sm tw:border-0 tw:bg-transparent tw:px-1 tw:font-bold tw:text-inherit tw:hover:bg-surface-container"
                data-group-toggle
                aria-expanded="true"
                aria-controls="{{ $groupBodyId }}"
            >
                <x-ui.icon name="chevron-right" size="sm" class="tw:transition-transform tw:duration-150 tw:motion-reduce:transition-none tw:group-aria-expanded:rotate-90" />
                <span>{{ $prNumber ?? 'PR -' }}</span>
            </button>
            @if($periodLabel)
                <span class="tw:font-normal tw:text-on-surface-variant">({{ $periodLabel }})</span>
            @endif
            @if($rateText)
                <span class="tw:font-normal tw:text-on-surface-variant ui-tabular-nums">&bull; {{ $rateText }}</span>
            @endif
            <span class="tw:font-normal tw:text-on-surface-variant ui-tabular-nums">&bull; {{ trans_choice('procurement.po_groups.item_count', $itemCount, ['count' => $itemCount]) }}</span>
            <span class="tw:ms-auto tw:pe-1 tw:font-semibold tw:text-on-surface">{{ __('procurement.po_groups.subtotal') }}</span>
        </div>
    </td>
    <td class="tw:text-end tw:font-semibold tw:text-on-surface ui-tabular-nums tw:whitespace-nowrap">{{ $regionalFormatter->groupedDecimal($subtotal) }} {{ $currency }}</td>
    <td class="tw:text-end tw:font-semibold tw:text-on-surface ui-tabular-nums tw:whitespace-nowrap">{{ $subtotalIdr === null ? '— ('.__('purchasing.copy.exchange_rate_unavailable').')' : 'Rp '.$regionalFormatter->groupedDecimal($subtotalIdr) }}</td>
    @if($trailColspan > 0)
        <td colspan="{{ $trailColspan }}"></td>
    @endif
</tr>
