@props([
    'benchmarks' => [],
    'singleBenchmark' => null,
    'currency' => 'IDR',
    'regionalFormatter' => null,
    'prMode' => false,
])

@php
    $itemsList = $singleBenchmark !== null
        ? [$singleBenchmark]
        : (is_array($benchmarks['items'] ?? null) ? $benchmarks['items'] : []);
    $decimals = strtoupper((string) $currency) === 'IDR' ? 2 : 4;
    $fmtNum = static fn ($value, int $d = 2): string => $value === null
        ? '—'
        : ($regionalFormatter ? $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($value, $d), 'decimal') : \App\Support\NumberFormat::maxDecimals($value, $d));
    $fmtPrice = static fn ($value, int $d = 2): string => $value === null
        ? '—'
        : ($regionalFormatter ? $regionalFormatter->groupedDecimal($value, $d) : \App\Support\NumberFormat::maxDecimals($value, $d));
@endphp

<section
    id="historicalCompanyReferencePanel"
    class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:p-4 {{ $itemsList === [] ? 'tw:hidden' : '' }}"
    aria-labelledby="historicalCompanyRefHeading"
    data-company-reference-panel
>
    <div class="tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:pb-3 tw:mb-3">
        <div class="tw:min-w-0">
            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                <h2 id="historicalCompanyRefHeading" class="tw:m-0 tw:text-ui-base tw:font-semibold tw:text-on-surface">
                    {{ __('materials.reference_prices.historical.company_wide_title') }}
                </h2>
                <span class="ui-status-chip ui-status-chip--info">
                    {{ __('materials.reference_prices.historical.all_suppliers_scope') }}
                </span>
            </div>
            <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">
                {{ __('materials.reference_prices.historical.company_wide_subtitle') }}
            </p>
        </div>
    </div>

    <div id="historicalCompanyReferenceBody" class="tw:space-y-4">
        @foreach($itemsList as $itemIdx => $refItem)
            @php
                $ytd = $refItem['ytd_summary'] ?? null;
                $ytdMatched = is_array($ytd) && ! empty($ytd['matched']);
                $yearlyRows = $refItem['yearly_summaries'] ?? [];
                $availableRules = $refItem['available_rules'] ?? [];
                $selectedRuleHash = $refItem['selected_rule_hash'] ?? null;
                $sourceLines = $refItem['source_lines'] ?? [];
            @endphp
            <article class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container-low/40 tw:p-3.5 tw:space-y-3" data-company-ref-item>
                <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
                    <div class="tw:min-w-0">
                        <div class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $refItem['material_label'] ?? '-' }}</div>
                        <div class="tw:text-ui-xs tw:text-on-surface-variant">
                            @if(! empty($refItem['category_key']))
                                {{ $refItem['category_name'] ?? $refItem['category_key'] }}@if(! empty($refItem['dimension_range'])) ({{ $refItem['dimension_range'] }})@endif
                            @else
                                {{ __('materials.reference_prices.reasons.'.($refItem['reason'] ?? 'no_rule')) }}
                            @endif
                        </div>
                    </div>

                    @if(! $prMode && count($availableRules) > 1)
                        <div class="tw:flex tw:items-center tw:gap-2">
                            <label for="historicalCompanyRefRuleSelect_{{ $itemIdx }}" class="ui-label tw:mb-0 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">
                                {{ __('materials.reference_prices.rules.category_name') }}
                            </label>
                            <select
                                id="historicalCompanyRefRuleSelect_{{ $itemIdx }}"
                                data-company-ref-rule-select
                                class="ui-input ui-input--sm tw:min-h-8 tw:w-auto ui-focus-ring"
                            >
                                @foreach($availableRules as $ruleOpt)
                                    <option value="{{ $ruleOpt['hash'] }}" @selected($ruleOpt['hash'] === $selectedRuleHash)>
                                        {{ $ruleOpt['category_name'] }} ({{ $ruleOpt['dimension_range'] }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                </div>

                @if($ytdMatched)
                    <div class="tw:grid tw:grid-cols-2 sm:tw:grid-cols-4 tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:p-3">
                        <div>
                            <div class="tw:text-ui-2xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-on-surface-variant">
                                {{ __('materials.reference_prices.historical.ytd_weighted_avg_label', ['year' => $refItem['ytd_year'] ?? '']) }}
                            </div>
                            <div class="ui-tabular-nums tw:mt-0.5 tw:text-ui-lg tw:font-bold tw:text-primary">
                                {{ $currency }} {{ $fmtPrice($ytd['weighted_average'], $decimals) }}
                            </div>
                            <div class="tw:text-ui-2xs tw:text-on-surface-variant ui-tabular-nums">
                                {{ __('materials.reference_prices.historical.basis_short', ['pos' => $ytd['po_count'] ?? 0, 'kg' => $fmtNum($ytd['total_kg'] ?? '0')]) }}
                            </div>
                        </div>
                        <div>
                            <div class="tw:text-ui-2xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-on-surface-variant">{{ __('purchasing.comparison_analytics.best_price') }}</div>
                            <div class="ui-tabular-nums tw:mt-0.5 tw:text-ui-base tw:font-semibold tw:text-success">
                                {{ $currency }} {{ $fmtPrice($ytd['lowest'], $decimals) }}
                            </div>
                        </div>
                        <div>
                            <div class="tw:text-ui-2xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-on-surface-variant">{{ __('purchasing.copy.highest_price') }}</div>
                            <div class="ui-tabular-nums tw:mt-0.5 tw:text-ui-base tw:font-semibold tw:text-on-surface">
                                {{ $currency }} {{ $fmtPrice($ytd['highest'], $decimals) }}
                            </div>
                        </div>
                        <div>
                            <div class="tw:text-ui-2xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-on-surface-variant">{{ __('materials.reference_prices.historical.last_purchase_label') }}</div>
                            <div class="ui-tabular-nums tw:mt-0.5 tw:text-ui-base tw:font-semibold tw:text-on-surface">
                                {{ $currency }} {{ $fmtPrice($ytd['last_purchase'], $decimals) }}
                            </div>
                        </div>
                    </div>
                @else
                    <div class="tw:rounded-ui-sm tw:border tw:border-dashed tw:border-outline-variant tw:bg-surface tw:px-3 tw:py-2 tw:text-ui-xs tw:text-on-surface-variant">
                        {{ __('materials.reference_prices.historical.no_ytd_for_year', ['year' => $refItem['ytd_year'] ?? '']) }}
                    </div>
                @endif

                @if(count($yearlyRows) > 0)
                    <div class="tw:overflow-x-auto tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface">
                        <table class="ui-table ui-table--sm ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs">
                            <caption class="tw:sr-only">{{ __('materials.reference_prices.historical.yearly_breakdown_caption', ['material' => $refItem['material_label'] ?? '-']) }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col" class="tw:text-start">{{ __('annual_rates.year') }}</th>
                                    <th scope="col" class="tw:text-end">{{ __('purchasing.comparison_analytics.weighted_average') }}</th>
                                    <th scope="col" class="tw:text-end">{{ __('purchasing.comparison_analytics.best_price') }}</th>
                                    <th scope="col" class="tw:text-end">{{ __('purchasing.copy.highest_price') }}</th>
                                    <th scope="col" class="tw:text-end">{{ __('materials.reference_prices.historical.last_purchase_label') }}</th>
                                    <th scope="col" class="tw:text-end">{{ __('purchasing.comparison_analytics.volume') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($yearlyRows as $yrRow)
                                    <tr>
                                        <th scope="row" class="tw:text-start tw:font-semibold tw:whitespace-nowrap">
                                            {{ $yrRow['year'] }}
                                            @if(! empty($yrRow['is_ytd']))
                                                <span class="ui-status-chip ui-status-chip--info tw:ms-1">YTD</span>
                                            @endif
                                        </th>
                                        <td class="tw:text-end tw:font-semibold tw:text-primary ui-tabular-nums tw:whitespace-nowrap">
                                            {{ ($yrRow['weighted_average'] ?? null) !== null ? $currency.' '.$fmtPrice($yrRow['weighted_average'], $decimals) : '—' }}
                                        </td>
                                        <td class="tw:text-end tw:text-success ui-tabular-nums tw:whitespace-nowrap">
                                            {{ ($yrRow['lowest'] ?? null) !== null ? $currency.' '.$fmtPrice($yrRow['lowest'], $decimals) : '—' }}
                                        </td>
                                        <td class="tw:text-end ui-tabular-nums tw:whitespace-nowrap">
                                            {{ ($yrRow['highest'] ?? null) !== null ? $currency.' '.$fmtPrice($yrRow['highest'], $decimals) : '—' }}
                                        </td>
                                        <td class="tw:text-end ui-tabular-nums tw:whitespace-nowrap">
                                            {{ ($yrRow['last_purchase'] ?? null) !== null ? $currency.' '.$fmtPrice($yrRow['last_purchase'], $decimals) : '—' }}
                                        </td>
                                        <td class="tw:text-end tw:text-on-surface-variant ui-tabular-nums tw:whitespace-nowrap">
                                            {{ __('materials.reference_prices.historical.basis_short', ['pos' => $yrRow['po_count'] ?? 0, 'kg' => $fmtNum($yrRow['total_kg'] ?? '0')]) }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                @include('procurement._reference_source_list', [
                    'mainSources' => $sourceLines,
                    'currencyLabel' => $currency,
                    'fmt' => $fmtNum,
                    'fmtPrice' => $fmtPrice,
                ])
            </article>
        @endforeach
    </div>

    @php
        $companyRefI18n = [
            'prMode' => (bool) $prMode,
            'year' => __('annual_rates.year'),
            'weightedAverage' => __('purchasing.comparison_analytics.weighted_average'),
            'bestPrice' => __('purchasing.comparison_analytics.best_price'),
            'highestPrice' => __('purchasing.copy.highest_price'),
            'lastPurchase' => __('materials.reference_prices.historical.last_purchase_label'),
            'volume' => __('purchasing.comparison_analytics.volume'),
            'categoryLabel' => __('materials.reference_prices.rules.category_name'),
            'ytdAvgTemplate' => __('materials.reference_prices.historical.ytd_weighted_avg_label', ['year' => ':year']),
            'noYtdTemplate' => __('materials.reference_prices.historical.no_ytd_for_year', ['year' => ':year']),
            'basisTemplate' => __('materials.reference_prices.historical.basis_short', ['pos' => ':pos', 'kg' => ':kg']),
            'captionTemplate' => __('materials.reference_prices.historical.yearly_breakdown_caption', ['material' => ':material']),
            'viewSourcesTemplate' => __('materials.reference_prices.historical.view_sources_count', ['count' => ':count']),
            'importedShort' => __('materials.reference_prices.historical.imported_source_short'),
            'rateUnavailable' => __('materials.reference_prices.reasons.exchange_rate_missing'),
            'reasons' => __('materials.reference_prices.reasons'),
        ];
    @endphp
    <script id="companyReferenceI18n" type="application/json">@json($companyRefI18n)</script>
</section>
