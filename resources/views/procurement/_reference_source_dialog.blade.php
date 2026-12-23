@props([
    'dialogId',
    'material' => null,
    'mainSources' => [],
    'altSources' => [],
    'fmt' => null,
    'fmtPrice' => null,
    'currencyLabel' => null,
    'backLabel' => null,
])

{{--
    Infor LN zoom session listing the PO lines behind a reference price (lookup-modal chrome, read-only
    table). Opened by the trigger in procurement._reference_source_list through data-ui-modal-open.
    Render it outside any <table>: ancestor table rules (.is-offer-row td, .ui-table td) would otherwise
    leak into this table.
--}}
@php
    $mainList = is_array($mainSources) ? $mainSources : [];
    $altList = is_array($altSources) ? $altSources : [];
    $totalCount = count($mainList) + count($altList);
    $formatNumber = $fmt ?? static fn ($value, int $decimals = 2): string => $value === null
        ? '—'
        : \App\Support\NumberFormat::maxDecimals($value, $decimals);
    $formatPrice = $fmtPrice ?? $formatNumber;
    $hist = 'materials.reference_prices.historical';
    $titleId = $dialogId.'-title';
    $descId = $dialogId.'-desc';
    $columnCount = 5;
    $priceHeading = __($hist.'.converted_price').($currencyLabel ? ' ('.$currencyLabel.')' : '');
    $groups = [
        ['label' => count($altList) > 0 ? __($hist.'.main_benchmark') : null, 'items' => $mainList],
        ['label' => __($hist.'.supplier_alternative'), 'items' => $altList],
    ];
@endphp

<dialog
    id="{{ $dialogId }}"
    class="ui-native-dialog ui-lookup-modal"
    aria-labelledby="{{ $titleId }}"
    aria-describedby="{{ $descId }}"
    closedby="any"
    data-reference-sources-dialog
>
    <div class="ui-lookup-modal__shell">
        <header class="ui-lookup-modal__header">
            <div class="tw:min-w-0">
                <h2 id="{{ $titleId }}" class="ui-lookup-modal__title" tabindex="-1">{{ __($hist.'.sources_dialog_title') }}</h2>
                <p id="{{ $descId }}" class="ui-comparison-zoom-dialog__desc">{{ __($hist.'.sources_dialog_description') }}</p>
            </div>
            <button type="button" class="ui-lookup-modal__close ui-focus-ring" data-ui-modal-close aria-label="{{ __('common.actions.close') }}">
                <x-ui.icon name="x" size="sm" aria-hidden="true" />
            </button>
        </header>

        <div class="ui-lookup-modal__toolbar" role="toolbar" aria-label="{{ __('table.lookup.toolbar_label') }}">
            <div class="ui-lookup-modal__toolbar-left" role="group" aria-label="{{ __('table.lookup.toolbar_label') }}">
                <button type="button" class="ui-ag-command ui-motion ui-lookup-modal__cmd--strong ui-focus-ring" data-ui-modal-close autofocus>
                    @if($backLabel)
                        <x-ui.icon name="arrow-left" size="xs" aria-hidden="true" />
                        <span>{{ $backLabel }}</span>
                    @else
                        <span>{{ __('common.actions.close') }}</span>
                    @endif
                </button>
            </div>
        </div>

        @if($material || $currencyLabel)
            <div class="ui-lookup-modal__context-bar">
                @if($material)
                    <span class="ui-lookup-modal__context-label">{{ __('procurement.quotation.material') }}:</span>
                    <span class="ui-lookup-modal__context-name tw:font-semibold">{{ $material }}</span>
                @endif
                @if($currencyLabel)
                    <span class="ui-lookup-modal__context-label">{{ __('purchasing.copy.currency') }}:</span>
                    <span class="ui-lookup-modal__context-code">{{ $currencyLabel }}</span>
                @endif
            </div>
        @endif

        <div class="tw:min-h-0 tw:flex-1 tw:overflow-hidden">
            <div class="ui-lookup-modal__table-scroll" tabindex="0" role="region" aria-labelledby="{{ $titleId }}">
                <table class="ui-lookup-modal__table" style="min-width: 46rem;">
                    <caption class="tw:sr-only">{{ __($hist.'.sources_dialog_title') }}@if($material): {{ $material }}@endif</caption>
                    <colgroup>
                        <col style="width: 24%;">
                        <col style="width: 16%;">
                        <col style="width: 28%;">
                        <col style="width: 18%;">
                        <col style="width: 14%;">
                    </colgroup>
                    <thead>
                        <tr class="ui-lookup-modal__head-row">
                            <th scope="col">{{ __($hist.'.po_number') }}</th>
                            <th scope="col">{{ __($hist.'.po_date') }}</th>
                            <th scope="col">{{ __($hist.'.supplier') }}</th>
                            <th scope="col" style="text-align: end;">{{ $priceHeading }}</th>
                            <th scope="col" style="text-align: end;">{{ __($hist.'.ordered_kg') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($groups as $group)
                            @if(count($group['items']) > 0)
                                @if($group['label'] !== null)
                                    <tr class="ui-lookup-modal__row">
                                        <td colspan="{{ $columnCount }}" class="tw:font-semibold">{{ $group['label'] }}</td>
                                    </tr>
                                @endif
                                @foreach($group['items'] as $src)
                                    @php
                                        $sourceType = (string) ($src['source_type'] ?? 'portal_po');
                                        $poId = $src['po_id'] ?? $src['purchase_order_id'] ?? null;
                                        $poDate = $src['po_created_at'] ?? $src['po_datetime_utc'] ?? null;
                                        $weight = $src['kg'] ?? $src['ordered_weight_kg'] ?? null;
                                        $convertedPrice = $src['converted_price_per_kg'] ?? null;
                                        $isExcluded = (bool) ($src['is_excluded'] ?? false);
                                        $supplierName = $src['supplier_name'] ?? $src['supplier_name_snapshot'] ?? '-';
                                    @endphp
                                    <tr class="ui-lookup-modal__row">
                                        <td>
                                            @if($sourceType === 'portal_po' && ! empty($poId))
                                                <a href="{{ route('purchasing.purchase-orders.show', \App\Support\HashidCodec::encode((int) $poId)) }}" class="tw:font-semibold tw:text-primary hover:tw:underline ui-focus-ring">{{ $src['po_number'] ?? 'PO' }}</a>
                                            @else
                                                <span class="tw:font-semibold">{{ $src['po_number'] ?? '-' }}</span>
                                                <span class="ui-status-chip ui-status-chip--neutral">{{ __($hist.'.imported_source_short') }}</span>
                                            @endif
                                        </td>
                                        <td class="ui-tabular-nums">{{ ! empty($poDate) ? \App\Support\BusinessTime::format($poDate, 'd M Y') : '—' }}</td>
                                        <td title="{{ $supplierName }}">{{ $supplierName }}</td>
                                        <td class="tw:text-end ui-tabular-nums">
                                            @if(! $isExcluded && $convertedPrice !== null)
                                                {{ $formatPrice($convertedPrice, 4) }}
                                            @else
                                                <span class="tw:text-warning">{{ __('materials.reference_prices.reasons.exchange_rate_missing') }}</span>
                                            @endif
                                        </td>
                                        <td class="tw:text-end ui-tabular-nums">{{ $formatNumber($weight) }}</td>
                                    </tr>
                                @endforeach
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <footer class="ui-lookup-modal__statusbar">
            <div class="ui-lookup-modal__status-left">
                <span class="ui-lookup-modal__status-cell ui-tabular-nums">{{ __($hist.'.sources_status_count', ['count' => $totalCount]) }}</span>
            </div>
        </footer>
    </div>
</dialog>
