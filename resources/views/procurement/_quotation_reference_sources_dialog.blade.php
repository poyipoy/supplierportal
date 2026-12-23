@props([
    'quotation',
    'referencePrices' => null,
    'dialogId' => 'quotationReferenceSourcesModal',
    'supplierName' => null,
    'fmt' => null,
    'fmtPrice' => null,
])

{{--
    Two-level Reference Price Sources dialog for Purchasing Quotation Detail:
    - Level 1 (#quotationReferenceSourcesModal): lists every material in the quotation with offer
      price, historical benchmark average, delta, PO source count, and a left-pinned Infor LN
      drill-down arrow button for materials that have underlying PO sources.
    - Level 2 (#refSources-{itemId}): sibling <dialog>s rendered right after Level 1 (outside any
      <table> and outside Level 1's DOM subtree so Top-Layer stacking, Esc, and backdrop clicks
      dismiss only the active Level-2 modal and return focus to the exact row arrow button).
--}}
@php
    $hist = 'materials.reference_prices.historical';
    $titleId = $dialogId.'-title';
    $descId = $dialogId.'-desc';
    $currency = (string) ($quotation->currency ?? 'IDR');
    $formatNumber = $fmt ?? static fn ($value, int $decimals = 2): string => $value === null
        ? '—'
        : \App\Support\NumberFormat::maxDecimals($value, $decimals);
    $formatPrice = $fmtPrice ?? $formatNumber;
    $refMap = $referencePrices ?? collect();
    $detailDialogs = [];
    $totalMaterials = $quotation->items->count();
    $totalSourcesAll = 0;
@endphp

<dialog
    id="{{ $dialogId }}"
    class="ui-native-dialog ui-lookup-modal"
    aria-labelledby="{{ $titleId }}"
    aria-describedby="{{ $descId }}"
    closedby="any"
    data-reference-sources
>
    <div class="ui-lookup-modal__shell">
        <header class="ui-lookup-modal__header">
            <div class="tw:min-w-0">
                <h2 id="{{ $titleId }}" class="ui-lookup-modal__title" tabindex="-1">{{ __($hist.'.materials_dialog_title') }}</h2>
                <p id="{{ $descId }}" class="ui-comparison-zoom-dialog__desc">{{ __($hist.'.materials_dialog_description') }}</p>
            </div>
            <button type="button" class="ui-lookup-modal__close ui-focus-ring" data-ui-modal-close aria-label="{{ __('common.actions.close') }}">
                <x-ui.icon name="x" size="sm" aria-hidden="true" />
            </button>
        </header>

        <div class="ui-lookup-modal__toolbar" role="toolbar" aria-label="{{ __('table.lookup.toolbar_label') }}">
            <div class="ui-lookup-modal__toolbar-left" role="group" aria-label="{{ __('table.lookup.toolbar_label') }}">
                <button type="button" class="ui-ag-command ui-motion ui-lookup-modal__cmd--strong ui-focus-ring" data-ui-modal-close autofocus>
                    <span>{{ __('common.actions.close') }}</span>
                </button>
            </div>
        </div>

        <div class="ui-lookup-modal__context-bar">
            @if($quotation->purchaseRequisition?->pr_number)
                <span class="ui-lookup-modal__context-label">{{ __('purchasing.copy.pr_number') }}:</span>
                <span class="ui-lookup-modal__context-code ui-tabular-nums">{{ $quotation->purchaseRequisition->pr_number }}</span>
            @endif
            <span class="ui-lookup-modal__context-label">{{ __('purchasing.copy.currency') }}:</span>
            <span class="ui-lookup-modal__context-code">{{ $currency }}</span>
            @if($supplierName)
                <span class="ui-lookup-modal__context-label">{{ __($hist.'.supplier') }}:</span>
                <span class="ui-lookup-modal__context-name tw:font-semibold">{{ $supplierName }}</span>
            @endif
        </div>

        <div class="tw:min-h-0 tw:flex-1 tw:overflow-hidden">
            <div class="ui-lookup-modal__table-scroll" tabindex="0" role="region" aria-labelledby="{{ $titleId }}">
                <table class="ui-lookup-modal__table" style="min-width: 56rem;">
                    <caption class="tw:sr-only">{{ __($hist.'.materials_dialog_title') }}</caption>
                    <colgroup>
                        <col class="ui-lookup-modal__col-pick">
                        <col>
                        <col style="width: 10rem;">
                        <col style="width: 14rem;">
                        <col style="width: 8.5rem;">
                        <col style="width: 6.5rem;">
                    </colgroup>
                    <thead>
                        <tr class="ui-lookup-modal__head-row">
                            <th scope="col" class="ui-lookup-modal__col-pick">
                                <span class="tw:sr-only">{{ __($hist.'.col_drill') }}</span>
                            </th>
                            <th scope="col">{{ __('procurement.quotation.material') }}</th>
                            <th scope="col" class="tw:text-end">{{ __($hist.'.col_offer_price') }} ({{ $currency }})</th>
                            <th scope="col" class="tw:text-end">{{ __($hist.'.col_reference_avg') }} ({{ $currency }})</th>
                            <th scope="col" class="tw:text-end">{{ __($hist.'.col_delta') }}</th>
                            <th scope="col" class="tw:text-end">{{ __($hist.'.col_sources_count') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($quotation->items as $item)
                            @php
                                $prItem = $item->prItem;
                                $materialName = $prItem?->material_name ?? '-';
                                $shape = $prItem?->shape;
                                $reference = $item->is_available ? ($refMap[$item->id] ?? null) : null;
                                $mainRef = $reference?->main;
                                $altRef = $reference?->supplierAlternative;
                                $mainSources = $mainRef?->sourceLines ?? [];
                                $altSources = $altRef?->sourceLines ?? [];
                                $sourceCount = count($mainSources) + count($altSources);
                                $totalSourcesAll += $sourceCount;
                                $itemDialogId = 'refSources-'.$item->id;

                                if ($sourceCount > 0) {
                                    $detailDialogs[] = view('procurement._reference_source_dialog', [
                                        'dialogId' => $itemDialogId,
                                        'material' => $materialName,
                                        'mainSources' => $mainSources,
                                        'altSources' => $altSources,
                                        'fmt' => $formatNumber,
                                        'fmtPrice' => $formatPrice,
                                        'currencyLabel' => $currency,
                                        'backLabel' => __($hist.'.back_to_materials'),
                                    ])->render();
                                }
                            @endphp
                            <tr class="ui-lookup-modal__row">
                                <td class="ui-lookup-modal__col-pick">
                                    @if($sourceCount > 0)
                                        <button
                                            type="button"
                                            class="ui-lookup-modal__pick-btn tw:text-primary ui-focus-ring"
                                            data-ui-modal-open="#{{ $itemDialogId }}"
                                            aria-haspopup="dialog"
                                            aria-controls="{{ $itemDialogId }}"
                                            aria-label="{{ __($hist.'.drill_action_label', ['material' => $materialName, 'count' => $sourceCount]) }}"
                                            data-ui-tooltip="{{ __($hist.'.drill_action_label', ['material' => $materialName, 'count' => $sourceCount]) }}"
                                            data-ui-tooltip-placement="right"
                                        >
                                            <x-ui.icon name="arrow-right" size="sm" aria-hidden="true" />
                                        </button>
                                    @else
                                        <span class="tw:text-on-surface-variant" aria-hidden="true">—</span>
                                    @endif
                                </td>
                                <td class="ui-col-data-name">
                                    <div class="tw:truncate tw:font-semibold tw:text-on-surface" title="{{ $materialName }}">{{ $materialName }}</div>
                                    @if($shape || $mainRef?->rule)
                                        <div class="tw:text-xs tw:text-on-surface-variant">
                                            @if($shape){{ $shape }}@endif
                                            @if($shape && $mainRef?->rule) · @endif
                                            @if($mainRef?->rule){{ $mainRef->rule->category_name ?? $mainRef->rule->category_key }}@endif
                                        </div>
                                    @endif
                                </td>
                                <td class="tw:text-end ui-tabular-nums">
                                    @if($item->is_available)
                                        <span class="tw:font-semibold">{{ $formatPrice($item->price_per_kg, 4) }}</span>
                                    @else
                                        <span class="ui-status-chip ui-status-chip--error">{{ __('procurement.quotation.not_available') }}</span>
                                    @endif
                                </td>
                                <td class="tw:text-end ui-tabular-nums">
                                    @if(! $item->is_available)
                                        <span class="tw:text-on-surface-variant">—</span>
                                    @elseif($mainRef?->isMatched())
                                        <div class="tw:font-semibold">{{ $formatPrice($mainRef->weightedAveragePricePerKg, 4) }}</div>
                                        @if($reference->hasAlternative && $altRef?->isMatched())
                                            <div class="tw:text-ui-2xs tw:text-on-surface-variant">
                                                {{ __($hist.'.supplier_alternative_badge') }}: {{ $formatPrice($altRef->weightedAveragePricePerKg, 4) }}
                                            </div>
                                        @endif
                                    @elseif($mainRef)
                                        <div class="tw:text-xs tw:text-on-surface-variant tw:whitespace-normal tw:leading-snug">{{ __('materials.reference_prices.reasons.'.$mainRef->reasonCode) }}</div>
                                        @if($reference->hasAlternative && $altRef?->isMatched())
                                            <div class="tw:mt-0.5 tw:text-xs tw:text-on-surface-variant">
                                                {{ __($hist.'.supplier_alternative_badge') }}: {{ $formatPrice($altRef->weightedAveragePricePerKg, 4) }}
                                            </div>
                                        @endif
                                    @else
                                        <span class="tw:text-on-surface-variant">—</span>
                                    @endif
                                </td>
                                <td class="tw:text-end ui-tabular-nums">
                                    @if($item->is_available && $reference?->mainDelta !== null)
                                        @php
                                            $deltaTone = bccomp($reference->mainDelta, '0', 4) > 0 ? 'tw:text-warning' : 'tw:text-success';
                                            $deltaSign = bccomp($reference->mainDelta, '0', 4) > 0 ? '+' : '';
                                        @endphp
                                        <div class="{{ $deltaTone }} tw:font-semibold">
                                            <span class="tw:sr-only">{{ __('materials.reference_prices.reference_delta') }}</span>{{ $deltaSign }}{{ $formatPrice($reference->mainDelta, 4) }}
                                        </div>
                                        @if($reference->mainDeltaPercent !== null)
                                            @php $pctSign = bccomp((string) $reference->mainDeltaPercent, '0', 2) > 0 ? '+' : ''; @endphp
                                            <div class="{{ $deltaTone }} tw:text-xs">{{ $pctSign }}{{ $formatNumber($reference->mainDeltaPercent, 2) }}%</div>
                                        @endif
                                    @else
                                        <span class="tw:text-on-surface-variant">—</span>
                                    @endif
                                </td>
                                <td class="tw:text-end ui-tabular-nums">
                                    @if($sourceCount > 0)
                                        <span class="tw:font-semibold tw:text-on-surface">{{ $sourceCount }}</span>
                                    @else
                                        <span class="tw:text-on-surface-variant">0</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="ui-lookup-modal__state">{{ __('common.states.empty') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <footer class="ui-lookup-modal__statusbar">
            <div class="ui-lookup-modal__status-left">
                <span class="ui-lookup-modal__status-cell ui-tabular-nums">{{ __($hist.'.materials_status_summary', ['materials' => $totalMaterials, 'sources' => $totalSourcesAll]) }}</span>
            </div>
        </footer>
    </div>
</dialog>

{!! implode('', $detailDialogs) !!}
