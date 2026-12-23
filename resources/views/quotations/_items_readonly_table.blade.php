{{--
    Read-only quotation detail (Decision 14): the same paired Requested / Offer
    structure as the Supplier entry form, without any input. Shared by the
    Supplier quotation page and the Purchasing quotation detail.

    @param \App\Models\Quotation $quotation  items.prItem + items.attachments + exchange_rate loaded
    @param bool $showAward  optional per-item award column; requires items.award.purchaseOrder loaded
--}}
@php
    $dimensionOrder = \App\Models\PrItem::FIXED_DIMENSION_ORDER;
    $scalarDimensions = array_values(array_filter($dimensionOrder, static fn (string $field): bool => $field !== 'length'));
    $rate = $quotation->exchange_rate ? (string) $quotation->exchange_rate->rate_to_idr : null;
    $isIdr = $quotation->currency === 'IDR';
    $showMtc = $quotation->items->contains(fn ($item) => $item->attachments->isNotEmpty());
    // Purchasing-only reference column; Est. IDR is redundant for IDR quotations.
    $showRef = isset($referencePrices);
    $showReferenceSourceLinks = (bool) ($showReferenceSourceLinks ?? true);
    // PO-source dialogs are collected here and printed after the table (a <dialog> must not sit in a <td>).
    $sourceDialogs = new \ArrayObject;
    $showIdr = ! $isIdr;
    $showAward = (bool) ($showAward ?? false);
    $trailingCols = 2 + ($showMtc ? 1 : 0) + ($showAward ? 1 : 0);
    $fmt = fn ($value, int $decimals = 2) => $value === null
        ? '—'
        : $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($value, $decimals), 'decimal');
    // Prices and amounts carry thousands grouping (PUR-06); weights and dimensions keep $fmt.
    $fmtPrice = fn ($value, int $decimals = 2) => $value === null ? '—' : $regionalFormatter->groupedDecimal($value, $decimals);

    // Server-authoritative totals (Decision 06), BCMath like the stored amounts.
    $totals = ['req_qty' => 0, 'off_qty' => 0, 'req_kg' => '0', 'off_kg' => '0', 'req_amount' => '0', 'off_amount' => '0'];
    foreach ($quotation->items as $line) {
        $totals['req_qty'] += (int) ($line->prItem?->quantity_value ?? 0);
        $totals['req_kg'] = bcadd($totals['req_kg'], (string) ($line->requested_total_weight ?? 0), 4);
        if ($line->is_available) {
            $totals['off_qty'] += (int) ($line->available_qty ?? 0);
            $totals['off_kg'] = bcadd($totals['off_kg'], (string) ($line->offered_total_weight ?? 0), 4);
            $totals['req_amount'] = bcadd($totals['req_amount'], (string) ($line->requested_amount ?? 0), 4);
            $totals['off_amount'] = bcadd($totals['off_amount'], (string) ($line->resolved_amount ?? 0), 4);
        }
    }
    // Transactional IDR (Q4C): identity for IDR, snapshot otherwise, never 1 or 0.
    $toIdr = fn ($amount) => $isIdr ? (string) $amount : ($rate !== null ? bcmul((string) $amount, $rate, 4) : null);
    $totalIdr = $toIdr($totals['off_amount']);
    $qtyChip = static function (array $quantity): array {
        $delta = $quantity['delta'] ?? null;

        return match ($quantity['code']) {
            'surplus' => ['ui-status-chip--info', __('procurement.quotation.qty_surplus', ['delta' => $delta])],
            'shortage' => ['ui-status-chip--warning', __('procurement.quotation.qty_shortage', ['delta' => abs((int) $delta)])],
            'match' => ['ui-status-chip--success', $quantity['label']],
            default => ['ui-status-chip--neutral', $quantity['label']],
        };
    };
    $specTone = static fn (string $code): string => match ($code) {
        'different' => 'ui-status-chip--warning',
        'exact', 'within_range' => 'ui-status-chip--success',
        'not_available' => 'ui-status-chip--error',
        default => 'ui-status-chip--neutral',
    };
@endphp

<x-ui.data-table
    :title="__('procurement.quotation.detail_title')"
    :description="__('procurement.quotation.detail_description', ['currency' => $quotation->currency])"
    sticky
    :scroll-label="__('procurement.quotation.detail_title')"
    class="ui-quotation-readonly"
    data-quotation-readonly
>
    <table class="ui-table ui-table--bordered tw:align-middle tw:m-0 tw:text-ui-xs" style="width: max-content; min-width: 100%;">
        <caption class="tw:sr-only">{{ __('procurement.quotation.table_caption') }}</caption>
        <thead class="tw:text-center tw:align-middle">
            <tr>
                <th scope="col" class="ui-sticky-col" style="--ui-sticky-col-left: 0; width: 2.5rem;">#</th>
                <th scope="col" class="ui-sticky-col tw:text-start" style="--ui-sticky-col-left: 2.5rem; min-width: 12rem;">{{ __('procurement.quotation.material') }}</th>
                <th scope="col">{{ __('procurement.quotation.row_type') }}</th>
                <th scope="col">{{ __('procurement.quotation.qty') }}</th>
                @foreach($dimensionOrder as $dimensionField)
                    <th scope="col">{{ \App\Models\PrItem::dimensionLabel($dimensionField) }}</th>
                @endforeach
                <th scope="col" class="tw:text-end">{{ __('procurement.quotation.kg_per_unit') }}</th>
                <th scope="col" class="tw:text-end">{{ __('procurement.quotation.total_kg') }}</th>
                <th scope="col" class="tw:text-end">{{ __('procurement.quotation.price_per_kg', ['currency' => $quotation->currency]) }}</th>
                @if($showRef)<th scope="col" class="tw:text-end">{{ __('materials.reference_prices.reference_price') }}</th>@endif
                <th scope="col" class="tw:text-end">{{ __('procurement.quotation.amount', ['currency' => $quotation->currency]) }}</th>
                @if($showIdr)<th scope="col" class="tw:text-end">{{ __('procurement.quotation.est_idr') }}</th>@endif
                <th scope="col" class="tw:text-start">{{ __('procurement.quotation.notes') }}</th>
                <th scope="col">{{ __('procurement.quotation.status') }}</th>
                @if($showMtc)<th scope="col">MTC</th>@endif
                @if($showAward)<th scope="col">{{ __('supplier.copy.award_column') }}</th>@endif
            </tr>
        </thead>
        @foreach($quotation->items as $index => $item)
            @php
                $prItem = $item->prItem;
                $relevant = \App\Models\PrItem::relevantDimensionFields($prItem?->shape);
                $availability = $item->availability_comparison;
                $amount = $item->is_available ? $item->resolved_amount : null;
                $amountIdr = $amount === null ? null : $toIdr($amount);
                [$qtyTone, $qtyLabel] = $qtyChip($availability['quantity']);
                $offerLength = $item->available_length_min !== null && $item->available_length_max !== null
                    ? $fmt($item->available_length_min, 4).' – '.$fmt($item->available_length_max, 4)
                    : $fmt($item->available_length, 4);
            @endphp
            <tbody>
                <tr class="is-requested-row">
                    <td rowspan="2" class="ui-sticky-col tw:text-center ui-tabular-nums tw:text-on-surface-variant" style="--ui-sticky-col-left: 0;">{{ $index + 1 }}</td>
                    <th scope="rowgroup" rowspan="2" class="ui-sticky-col tw:text-start tw:font-normal ui-col-data-name" style="--ui-sticky-col-left: 2.5rem;">
                        <div class="tw:font-bold tw:text-on-surface">{{ $prItem?->material_name ?? '-' }}</div>
                        @if($prItem?->shape)
                            <span class="ui-status-chip ui-status-chip--neutral tw:mt-0.5">{{ $prItem->shape }}</span>
                        @endif
                    </th>
                    <td class="tw:text-center"><span class="ui-status-chip ui-status-chip--neutral">{{ __('procurement.quotation.row_requested') }}</span></td>
                    <td class="tw:text-center ui-tabular-nums">{{ $prItem?->quantity_value ?? '—' }}</td>
                    @foreach($scalarDimensions as $field)
                        <td class="tw:text-end ui-tabular-nums">{{ in_array($field, $relevant, true) ? $fmt($prItem?->{$field}, 4) : '—' }}</td>
                    @endforeach
                    <td class="tw:text-end ui-tabular-nums">{{ in_array('length', $relevant, true) ? $fmt($prItem?->length, 4) : '—' }}</td>
                    <td class="tw:text-end ui-tabular-nums">{{ $fmt($item->requested_weight_per_unit) }}</td>
                    <td class="tw:text-end ui-tabular-nums">{{ $fmt($item->requested_total_weight) }}</td>
                    <td class="tw:text-end ui-tabular-nums">{{ $fmtPrice($item->price_per_kg, 4) }}</td>
                    @if($showRef)<td class="tw:text-end tw:text-on-surface-variant">—</td>@endif
                    <td class="tw:text-end ui-tabular-nums tw:text-on-surface-variant">{{ $item->is_available ? $fmtPrice($item->requested_amount) : '—' }}</td>
                    @if($showIdr)<td class="tw:text-end tw:text-on-surface-variant">—</td>@endif
                    <td class="tw:text-start tw:text-on-surface-variant ui-col-data-name">{{ $prItem?->remark ?: '—' }}</td>
                    <td class="tw:text-center tw:text-on-surface-variant">—</td>
                    @if($showMtc)<td rowspan="2" class="tw:text-center">
                        @forelse($item->attachments as $attachment)
                            <x-ui.icon-button :href="route('attachments.show', $attachment)" icon="paperclip" :label="__('common.closure.attachment_open', ['name' => $attachment->file_name])" size="sm" data-pdf-preview />
                        @empty
                            <span class="tw:text-on-surface-variant">—</span>
                        @endforelse
                    </td>@endif
                    @if($showAward)<td rowspan="2" class="tw:text-center" data-item-award>
                        @if($item->award && $item->award->purchase_order_id)
                            <span class="ui-status-chip ui-status-chip--success tw:whitespace-nowrap">
                                <x-ui.icon name="check-circle" size="sm" class="tw:me-1" /> {{ __('supplier.copy.awarded') }} ({{ $item->award->purchaseOrder?->po_number ?? 'PO' }})
                            </span>
                        @else
                            <span class="ui-status-chip ui-status-chip--neutral tw:whitespace-nowrap">
                                <x-ui.icon name="minus-circle" size="sm" class="tw:me-1" /> {{ __('supplier.copy.not_awarded') }}
                            </span>
                        @endif
                    </td>@endif
                </tr>
                <tr class="is-offer-row">
                    <td class="tw:text-center"><span class="ui-status-chip ui-status-chip--info">{{ __('procurement.quotation.row_offer') }}</span></td>
                    @if($item->is_available)
                        <td class="tw:text-center tw:font-bold ui-tabular-nums">{{ $item->available_qty ?? '—' }}</td>
                        @foreach($scalarDimensions as $field)
                            <td class="tw:text-end tw:font-semibold ui-tabular-nums">{{ in_array($field, $relevant, true) ? $fmt($item->{'available_'.$field}, 4) : '—' }}</td>
                        @endforeach
                        <td class="tw:text-end tw:font-semibold ui-tabular-nums tw:whitespace-nowrap">{{ in_array('length', $relevant, true) ? $offerLength : '—' }}</td>
                        <td class="tw:text-end tw:font-semibold ui-tabular-nums tw:whitespace-nowrap">
                            {{ $fmt($item->offered_weight_per_unit ?? $item->requested_weight_per_unit) }}
                            @if($item->is_estimated_weight)<span class="ui-status-chip ui-status-chip--warning tw:ms-1">{{ __('procurement.quotation.est_weight') }}</span>@endif
                        </td>
                        <td class="tw:text-end tw:font-semibold ui-tabular-nums">{{ $fmt($item->offered_total_weight) }}</td>
                        <td class="tw:text-end tw:font-bold ui-tabular-nums tw:whitespace-nowrap">{{ $fmtPrice($item->price_per_kg, 4) }}</td>
                        {{-- Purchasing-only live Historical Rules reference (never passed on Supplier pages). --}}
                        @if($showRef)
                            <td class="tw:text-end tw:align-top">
                                @if($reference = $referencePrices[$item->id] ?? null)
                                    @php
                                        $mainRef = $reference->main;
                                        $altRef = $reference->supplierAlternative;
                                        $mainSources = $mainRef->sourceLines ?? [];
                                        $altSources = $altRef?->sourceLines ?? [];
                                    @endphp
                                    <div data-reference-price>
                                        @if($mainRef->isMatched())
                                            <div class="tw:font-semibold ui-tabular-nums tw:whitespace-nowrap">{{ $fmtPrice($mainRef->weightedAveragePricePerKg, 4) }}</div>
                                            @if($mainRef->rule)
                                                <div class="tw:text-ui-2xs tw:text-on-surface-variant tw:whitespace-nowrap">{{ $mainRef->rule->category_name ?? $mainRef->rule->category_key }} · {{ __('materials.reference_prices.historical.basis_short', ['pos' => $mainRef->poCount, 'kg' => \App\Support\NumberFormat::maxDecimals($mainRef->totalKg)]) }}</div>
                                            @endif
                                            @if($reference->mainDelta !== null)
                                                @php $deltaTone = bccomp($reference->mainDelta, '0', 4) > 0 ? 'tw:text-warning' : 'tw:text-success'; @endphp
                                                <div class="{{ $deltaTone }} tw:text-ui-2xs ui-tabular-nums tw:whitespace-nowrap"><span class="tw:sr-only">{{ __('materials.reference_prices.reference_delta') }}</span>{{ bccomp($reference->mainDelta, '0', 4) > 0 ? '+' : '' }}{{ $fmtPrice($reference->mainDelta, 4) }}@if($reference->mainDeltaPercent !== null) ({{ bccomp((string) $reference->mainDeltaPercent, '0', 2) > 0 ? '+' : '' }}{{ $fmt($reference->mainDeltaPercent, 2) }}%)@endif</div>
                                            @endif
                                            @if($mainRef->excludedLineCount > 0)
                                                <div class="tw:text-ui-2xs tw:text-warning">{{ __('materials.reference_prices.historical.excluded_notice', ['lines' => $mainRef->excludedLineCount, 'kg' => \App\Support\NumberFormat::maxDecimals($mainRef->excludedTotalKg)]) }}</div>
                                            @endif
                                        @else
                                            <span class="ui-status-chip ui-status-chip--neutral ui-quotation-readonly__ref-reason">{{ __('materials.reference_prices.reasons.'.$mainRef->reasonCode) }}</span>
                                            @if($mainRef->rule)
                                                <div class="tw:text-ui-2xs tw:text-on-surface-variant tw:whitespace-nowrap">{{ $mainRef->rule->category_name ?? $mainRef->rule->category_key }}</div>
                                            @endif
                                            @if($mainRef->excludedLineCount > 0)
                                                <div class="tw:text-ui-2xs tw:text-warning">{{ __('materials.reference_prices.historical.excluded_notice', ['lines' => $mainRef->excludedLineCount, 'kg' => \App\Support\NumberFormat::maxDecimals($mainRef->excludedTotalKg)]) }}</div>
                                            @endif
                                        @endif

                                        @if($reference->hasAlternative && $altRef !== null)
                                            <div class="tw:mt-1 tw:pt-1 tw:border-t tw:border-outline-variant/60" data-reference-alternative>
                                                <div class="tw:mb-0.5"><span class="ui-status-chip ui-status-chip--warning">{{ __('materials.reference_prices.historical.supplier_alternative_badge') }}</span></div>
                                                @if($altRef->isMatched())
                                                    <div class="tw:font-semibold ui-tabular-nums tw:whitespace-nowrap">{{ $fmtPrice($altRef->weightedAveragePricePerKg, 4) }}</div>
                                                    @if($altRef->rule)
                                                        <div class="tw:text-ui-2xs tw:text-on-surface-variant tw:whitespace-nowrap">{{ $altRef->rule->category_name ?? $altRef->rule->category_key }} · {{ __('materials.reference_prices.historical.basis_short', ['pos' => $altRef->poCount, 'kg' => \App\Support\NumberFormat::maxDecimals($altRef->totalKg)]) }}</div>
                                                    @endif
                                                    @if($reference->alternativeDelta !== null)
                                                        @php $altDeltaTone = bccomp($reference->alternativeDelta, '0', 4) > 0 ? 'tw:text-warning' : 'tw:text-success'; @endphp
                                                        <div class="{{ $altDeltaTone }} tw:text-ui-2xs ui-tabular-nums tw:whitespace-nowrap"><span class="tw:sr-only">{{ __('materials.reference_prices.reference_delta') }}</span>{{ bccomp($reference->alternativeDelta, '0', 4) > 0 ? '+' : '' }}{{ $fmtPrice($reference->alternativeDelta, 4) }}@if($reference->alternativeDeltaPercent !== null) ({{ bccomp((string) $reference->alternativeDeltaPercent, '0', 2) > 0 ? '+' : '' }}{{ $fmt($reference->alternativeDeltaPercent, 2) }}%)@endif</div>
                                                    @endif
                                                @else
                                                    <span class="ui-status-chip ui-status-chip--neutral ui-quotation-readonly__ref-reason">{{ __('materials.reference_prices.reasons.'.$altRef->reasonCode) }}</span>
                                                    @if($altRef->rule)
                                                        <div class="tw:text-ui-2xs tw:text-on-surface-variant tw:whitespace-nowrap">{{ $altRef->rule->category_name ?? $altRef->rule->category_key }}</div>
                                                    @endif
                                                @endif
                                            </div>
                                        @endif

                                        @if($showReferenceSourceLinks)
                                            @include('procurement._reference_source_list', [
                                                'mainSources' => $mainSources,
                                                'altSources' => $altSources,
                                                'fmt' => $fmt,
                                                'fmtPrice' => $fmtPrice,
                                                'dialogKey' => $item->id,
                                                'material' => $prItem?->material_name,
                                                'dialogSink' => $sourceDialogs,
                                            ])
                                        @endif
                                    </div>
                                @else
                                    <span class="tw:text-on-surface-variant">—</span>
                                @endif
                            </td>
                        @endif
                        <td class="tw:text-end tw:font-bold tw:text-primary ui-tabular-nums tw:whitespace-nowrap" data-offer-amount="{{ \App\Support\NumberFormat::maxDecimals($amount) }}">{{ $fmtPrice($amount) }}</td>
                        @if($showIdr)
                            <td class="tw:text-end tw:font-semibold ui-tabular-nums tw:whitespace-nowrap">
                                @if($amountIdr !== null)
                                    Rp {{ $fmtPrice($amountIdr) }}
                                @else
                                    <span title="{{ __('procurement.quotation.rate_unavailable') }}">—</span><span class="tw:sr-only">{{ __('procurement.quotation.rate_unavailable') }}</span>
                                @endif
                            </td>
                        @endif
                    @else
                        <td colspan="{{ count($dimensionOrder) + 5 + ($showRef ? 1 : 0) + ($showIdr ? 1 : 0) }}" class="tw:text-center">
                            <span class="ui-status-chip ui-status-chip--error">{{ __('procurement.quotation.not_available') }}</span>
                        </td>
                    @endif
                    <td class="tw:text-start tw:text-on-surface-variant ui-col-data-name">{{ $item->notes ?: '—' }}</td>
                    <td class="tw:text-center">
                        @if($item->is_available)
                            <div class="tw:flex tw:flex-col tw:items-center tw:gap-1">
                                <span class="ui-status-chip {{ $qtyTone }}">{{ $qtyLabel }}</span>
                                <span class="ui-status-chip {{ $specTone($availability['specification']['code']) }}">{{ $availability['specification']['label'] }}</span>
                            </div>
                        @else
                            <span class="ui-status-chip ui-status-chip--error">{{ __('procurement.quotation.not_available') }}</span>
                        @endif
                    </td>
                </tr>
            </tbody>
        @endforeach
        <tfoot class="tw:bg-surface-low tw:font-bold">
            <tr>
                {{-- Span only the sticky columns (# + Material); a wider sticky span covers scrolled cells. --}}
                <th scope="row" colspan="2" class="ui-sticky-col tw:text-end" style="--ui-sticky-col-left: 0;">{{ __('procurement.quotation.total_requested') }}</th>
                <td></td>
                <td class="tw:text-center ui-tabular-nums" data-total="requested-qty">{{ $totals['req_qty'] }}</td>
                <td colspan="{{ count($dimensionOrder) + 1 }}"></td>
                <td class="tw:text-end ui-tabular-nums tw:whitespace-nowrap" data-total="requested-kg">{{ $fmt($totals['req_kg']) }}</td>
                <td colspan="{{ $showRef ? 2 : 1 }}"></td>
                <td class="tw:text-end ui-tabular-nums tw:text-on-surface-variant tw:whitespace-nowrap" data-total="requested-amount">{{ $fmtPrice($totals['req_amount']) }}</td>
                <td colspan="{{ $trailingCols + ($showIdr ? 1 : 0) }}"></td>
            </tr>
            <tr>
                <th scope="row" colspan="2" class="ui-sticky-col tw:text-end" style="--ui-sticky-col-left: 0;">{{ __('procurement.quotation.total_offered') }}</th>
                <td></td>
                <td class="tw:text-center ui-tabular-nums" data-total="offered-qty">{{ $totals['off_qty'] }}</td>
                <td colspan="{{ count($dimensionOrder) + 1 }}"></td>
                <td class="tw:text-end ui-tabular-nums tw:whitespace-nowrap" data-total="offered-kg">{{ $fmt($totals['off_kg']) }}</td>
                <td colspan="{{ $showRef ? 2 : 1 }}"></td>
                <td class="tw:text-end tw:text-primary ui-tabular-nums tw:whitespace-nowrap" data-total="offered-amount">{{ $fmtPrice($totals['off_amount']) }} {{ $quotation->currency }}</td>
                @if($showIdr)
                    <td class="tw:text-end tw:text-primary ui-tabular-nums tw:whitespace-nowrap" data-total="offered-idr">
                        @if($totalIdr !== null)
                            Rp {{ $fmtPrice($totalIdr) }}
                        @else
                            <span aria-hidden="true">—</span> <span class="tw:text-ui-xs tw:font-normal">{{ __('procurement.quotation.rate_unavailable') }}</span>
                        @endif
                    </td>
                @endif
                <td colspan="{{ $trailingCols }}"></td>
            </tr>
        </tfoot>
    </table>
</x-ui.data-table>
{!! implode('', $sourceDialogs->getArrayCopy()) !!}
