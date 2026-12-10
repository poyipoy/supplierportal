@props([
    'mainSources' => [],
    'altSources' => [],
    'fmt' => null,
    'fmtPrice' => null,
    'currencyLabel' => null,
])

@php
    $mainList = is_array($mainSources) ? $mainSources : [];
    $altList = is_array($altSources) ? $altSources : [];
    $totalCount = count($mainList) + count($altList);
    $formatNumber = $fmt ?? static fn ($value, int $decimals = 2): string => $value === null
        ? '—'
        : \App\Support\NumberFormat::maxDecimals($value, $decimals);
    $formatPrice = $fmtPrice ?? $formatNumber;
@endphp

@if($totalCount > 0)
    <details class="tw:mt-1 tw:text-start" data-reference-sources>
        <summary class="tw:cursor-pointer tw:text-ui-2xs tw:font-medium tw:text-primary ui-focus-ring tw:inline-flex tw:items-center tw:min-h-6 tw:py-0.5">{{ __('materials.reference_prices.historical.view_sources_count', ['count' => $totalCount]) }}</summary>
        <ul class="tw:mt-1 tw:space-y-1 tw:list-none tw:p-0 tw:m-0 tw:text-ui-2xs tw:text-on-surface-variant" style="min-width: 15rem;">
            @foreach([['label' => null, 'items' => $mainList], ['label' => __('materials.reference_prices.historical.supplier_alternative_badge'), 'items' => $altList]] as $group)
                @if(count($group['items']) > 0)
                    @if($group['label'] !== null)
                        <li class="tw:font-semibold tw:text-on-surface tw:pt-1">{{ $group['label'] }}</li>
                    @endif
                    @foreach($group['items'] as $src)
                        @php
                            $sourceType = (string) ($src['source_type'] ?? 'portal_po');
                            $poId = $src['po_id'] ?? $src['purchase_order_id'] ?? null;
                            $poDate = $src['po_created_at'] ?? $src['po_datetime_utc'] ?? null;
                            $weight = $src['kg'] ?? $src['ordered_weight_kg'] ?? null;
                            $convertedPrice = $src['converted_price_per_kg'] ?? null;
                            $isExcluded = (bool) ($src['is_excluded'] ?? false);
                        @endphp
                        <li class="tw:rounded tw:bg-surface-container-low tw:px-2 tw:py-1">
                            <div class="tw:flex tw:items-center tw:justify-between tw:gap-2">
                                <span class="tw:font-semibold tw:text-on-surface">
                                    @if($sourceType === 'portal_po' && ! empty($poId))
                                        <a href="{{ route('purchasing.purchase-orders.show', \App\Support\HashidCodec::encode((int) $poId)) }}" class="tw:text-primary hover:tw:underline ui-focus-ring">{{ $src['po_number'] ?? 'PO' }}</a>
                                    @else
                                        {{ $src['po_number'] ?? '-' }} <span class="ui-status-chip ui-status-chip--neutral">{{ __('materials.reference_prices.historical.imported_source_short') }}</span>
                                    @endif
                                </span>
                                <span>{{ ! empty($poDate) ? \App\Support\BusinessTime::format($poDate, 'd M Y') : '—' }}</span>
                            </div>
                            <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:mt-0.5">
                                <span class="tw:truncate">{{ $src['supplier_name'] ?? $src['supplier_name_snapshot'] ?? '-' }}</span>
                                <span class="ui-tabular-nums tw:whitespace-nowrap">
                                    @if(! $isExcluded && $convertedPrice !== null)
                                        {{ $formatPrice($convertedPrice, 4) }}@if($currencyLabel) {{ $currencyLabel }}@endif · {{ $formatNumber($weight) }} kg
                                    @else
                                        <span class="tw:text-warning">{{ __('materials.reference_prices.reasons.exchange_rate_missing') }}</span>
                                    @endif
                                </span>
                            </div>
                        </li>
                    @endforeach
                @endif
            @endforeach
        </ul>
    </details>
@endif
