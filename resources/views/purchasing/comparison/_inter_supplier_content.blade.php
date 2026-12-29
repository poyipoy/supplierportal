@php
    $isFlushInter = \App\Support\Ui\Surface::flush();
    $pca = 'purchasing.comparison_analytics';
    // Flush (Infor 360 workbench) and card branches share every control below; only the frames differ.
    $interScaleButtonClass = $isFlushInter
        ? 'ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:items-center tw:border-0 tw:bg-transparent tw:px-3 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant tw:cursor-pointer tw:not-aria-pressed:hover:bg-surface-container tw:aria-pressed:bg-button-primary tw:aria-pressed:text-button-primary-foreground'
        : 'ui-focus-ring tw:min-h-8 tw:rounded-ui-sm tw:border-0 tw:bg-transparent tw:px-3 tw:text-ui-sm tw:font-semibold tw:text-on-surface-variant tw:hover:bg-surface-container tw:aria-pressed:bg-button-primary tw:aria-pressed:text-button-primary-foreground';
    $interMaterialLabelClass = $isFlushInter ? 'tw:sr-only' : 'ui-label tw:text-ui-xs tw:font-bold tw:mb-0';
    $interMaterialClass = $isFlushInter ? 'ui-workbench360__control--md' : 'tw:gap-1';
    $interPlotClass = $isFlushInter ? 'tw:h-48' : 'tw:h-80';
    $interLegendClass = $isFlushInter
        ? 'tw:mt-2 tw:flex tw:flex-wrap tw:items-center tw:justify-center tw:gap-x-1 tw:gap-y-0.5'
        : 'tw:mt-3 tw:flex tw:flex-wrap tw:items-stretch tw:justify-center tw:gap-2.5';
    $interCommercialGrid = null;
@endphp

{{-- PR combobox: one markup source for the card toolbar and the Flush filter column. --}}
@php ob_start(); @endphp

    <div class="tw:relative">
        <input type="hidden" name="pr_id" id="comparisonPrId" value="{{ $selectedPrOption['id'] ?? '' }}">
        <input type="hidden" name="benchmark_year" id="comparisonBenchmarkYearInput" value="{{ $benchmarkYear ?? '' }}">
        <input type="hidden" name="benchmark_month" id="comparisonBenchmarkMonthInput" value="{{ $benchmarkMonth ?? '' }}">
        <div class="tw:relative tw:flex tw:items-center">
            <span class="tw:pointer-events-none tw:absolute tw:start-3 tw:top-1/2 tw:-translate-y-1/2 tw:inline-flex tw:items-center tw:text-on-surface-variant" aria-hidden="true">
                <x-ui.icon name="search" size="sm" />
            </span>
            <input type="text"
                   class="ui-input ui-input--sm tw:min-h-[var(--ui-control-height-sm)] tw:ps-9 {{ $isFlushInter ? 'tw:pe-16' : 'tw:pe-10' }} ui-focus-ring"
                   id="comparisonPrSearch"
                   value="{{ $selectedPrOption['label'] ?? '' }}"
                   placeholder="{{ __('purchasing.copy.type_a_pr_number_or_period') }}"
                   aria-describedby="comparisonPrHelp"
                   role="combobox"
                   aria-autocomplete="list"
                   aria-expanded="false"
                   aria-controls="comparisonPrSuggestions"
                   autocomplete="off">
            <span class="tw:pointer-events-none tw:absolute {{ $isFlushInter ? 'tw:end-8' : 'tw:end-1' }} tw:top-1/2 tw:-translate-y-1/2 tw:inline-flex tw:items-center">
                <x-ui.icon-button
                    icon="x"
                    :label="__('purchasing.copy.clear_pr_selection')"
                    size="sm"
                    id="comparisonPrClear"
                    class="tw:pointer-events-auto {{ $selectedPrOption ? '' : 'tw:hidden' }}"
                />
            </span>
        </div>
        <div class="tw:list-none tw:m-0 tw:p-0 tw:border tw:border-outline-variant tw:rounded-ui-sm tw:bg-surface tw:absolute tw:w-full tw:shadow-ui-2 tw:hidden tw:z-drawer tw:max-h-[260px] tw:overflow-y-auto"
             id="comparisonPrSuggestions"
             role="listbox"
             aria-labelledby="comparisonPrLabel"></div>
        <span id="comparisonPrStatus" class="tw:sr-only" role="status" aria-live="polite"></span>
    </div>
@php $interPrCombobox = ob_get_clean(); @endphp

@if($comparison)

    @php
        $supplierTotals = [];
        $supplierWins = [];
        foreach($comparison['suppliers'] as $sup) {
            $supplierTotals[$sup['quotation_id']] = [
                'name' => $sup['name'],
                'total' => 0,
                'total_price_per_kg_idr' => 0,
                'quoted_items_count' => 0,
            ];
            $supplierWins[$sup['quotation_id']] = 0;
        }

        foreach($comparison['matrix'] as &$row) {
            $idrPrices = collect($row['prices'])->pluck('price_idr')->filter()->values();
            $minIdr = $idrPrices->count() > 0 ? $idrPrices->min() : null;
            $maxIdr = $idrPrices->count() > 0 ? $idrPrices->max() : null;

            $row['spread_pct'] = 0;
            if($minIdr && $minIdr > 0 && $maxIdr) {
                $row['spread_pct'] = (($maxIdr - $minIdr) / $minIdr) * 100;
            }

            foreach($comparison['suppliers'] as $sup) {
                $p = $row['prices'][$sup['quotation_id']] ?? null;
                if($p && $p['is_available'] && $p['price_idr']) {
                    $supplierTotals[$sup['quotation_id']]['total'] += $p['offer_amount_idr'] ?? 0;
                    $supplierTotals[$sup['quotation_id']]['total_price_per_kg_idr'] += (float) $p['price_idr'];
                    $supplierTotals[$sup['quotation_id']]['quoted_items_count']++;
                    if($minIdr && $p['price_idr'] <= $minIdr) {
                        $supplierWins[$sup['quotation_id']]++;
                    }
                }
            }
        }
        unset($row);

        // B1, B2, B4: Best Total is determined by the lowest Total Price/kg (IDR), NOT Estimated Total.
        $validTotals = array_filter(
            $supplierTotals,
            fn($v) => $v['total_price_per_kg_idr'] > 0 && $v['quoted_items_count'] > 0
        );
        $recommendedSupId = null;
        if(count($validTotals) > 0) {
            $maxQuotedCount = max(array_column($validTotals, 'quoted_items_count'));
            $topCoverageTotals = array_filter($validTotals, fn($v) => $v['quoted_items_count'] === $maxQuotedCount);
            $minPricePerKgTotal = min(array_column($topCoverageTotals, 'total_price_per_kg_idr'));
            foreach($topCoverageTotals as $qid => $data) {
                if(abs($data['total_price_per_kg_idr'] - $minPricePerKgTotal) < 0.01) {
                    $recommendedSupId = $qid;
                    break;
                }
            }
        }
    @endphp
    @php
        $interBestTotal = $recommendedSupId !== null ? ($supplierTotals[$recommendedSupId] ?? null) : null;
        $interHighSpreadCount = collect($comparison['matrix'])->filter(fn ($row) => ($row['spread_pct'] ?? 0) > 15)->count();
        $interMoney = fn ($value) => isset($regionalFormatter) ? $regionalFormatter->groupedDecimal($value, 2, 'indonesian') : \App\Support\NumberFormat::maxDecimals($value, 2);
    @endphp

    {{-- Commercial overview --}}
    @if(count($validTotals) > 0)
        @php
            $commercialOverviewGrid = \App\Support\Grid\PriceComparisonLocalGrids::commercialOverview(
                $validTotals,
                $supplierWins,
                $recommendedSupId,
                $regionalFormatter ?? app(\App\Services\RegionalDisplayFormatter::class),
            );
        @endphp
        @php ob_start(); @endphp

        <x-ui.ag-grid
            id="interSupplierCommercialOverview"
            variant="detail"
            mode="local"
            record-dialog
            :title="__('purchasing.copy.commercial_overview')"
            :description="__('purchasing.copy.ranked_supplier_totals_and_line_item_price_leadership_for_the_selected_pr')"
            :columns="$commercialOverviewGrid['columns']"
            :initial-rows="$commercialOverviewGrid['rows']"
            :local-total="$commercialOverviewGrid['total']"
            :local-truncated="$commercialOverviewGrid['truncated']"
            :selectable="false"
            :qbe-open="false"
            height="auto"
        />
        @php $interCommercialGrid = ob_get_clean(); @endphp
    @endif

                @php
                    $interMaterialFilterOptions = collect([
                        ['value' => '', 'label' => __('purchasing.copy.all_material'), 'dataset' => ['material-name' => '', 'shape' => '']],
                    ])->merge(
                        $materialOptions->map(fn ($material) => [
                            'value' => (string) $material->id,
                            'label' => $material->material_name.($materialOptions->where('material_name', $material->material_name)->count() > 1 && $material->shape ? ' ('.$material->shape.')' : ''),
                            'dataset' => [
                                'material-name' => (string) $material->material_name,
                                'shape' => (string) ($material->shape ?? ''),
                            ],
                        ])
                    )->values()->all();
                @endphp
    @php ob_start(); @endphp
            <x-ui.searchable-select
                id="comparisonMaterialFilter"
                :label="__('purchasing.copy.material')"
                :label-class="$interMaterialLabelClass"
                size="sm"
                :placeholder="__('purchasing.copy.all_material')"
                :show-sublabel-on-trigger="false"
                value=""
                :options="$interMaterialFilterOptions"
                :class="$interMaterialClass"
            />
    @php $interMaterialFilter = ob_get_clean(); @endphp

    @php ob_start(); @endphp
    @foreach(['price' => __('purchasing.comparison_analytics.chart_scale_price', ['currency' => $currency]), 'relative' => __('purchasing.comparison_analytics.chart_scale_relative')] as $scale => $scaleLabel)
        <button type="button"
                class="{{ $interScaleButtonClass }}"
                aria-pressed="{{ (request('chart_scale') === 'relative') === ($scale === 'relative') ? 'true' : 'false' }}"
                data-comparison-chart-scale="{{ $scale }}">{{ $scaleLabel }}</button>
    @endforeach
    @php $interScaleButtons = ob_get_clean(); @endphp

    @php ob_start(); @endphp
    {{-- The aria-label carries the lowest-offer summary (set by the chart script); the matrix lists every price. --}}
    <x-ui.chart id="comparisonChart" :label="__('purchasing.copy.supplier_quotation_price_comparison')" :fallback="__('purchasing.copy.supplier_quotation_price_comparison_chart')" :auto-summary="false" :plot-class="$interPlotClass" :scrollable="true" />
    <div id="comparisonChartLegend" class="{{ $interLegendClass }}" @if($isFlushInter) data-legend-variant="compact" @endif role="list" aria-label="{{ __('purchasing.copy.supplier_quotation_price_comparison') }}"></div>
    @if($selectedPr && ! $selectedPr->hasSealedOffers())
        @php
            $interScatterUrl = route('purchasing.analytics.comparison.inter-supplier-scatter', [
                'pr_id' => $selectedPr->getRouteKey(),
                'currency' => $currency,
            ]);
            $pricingAnalyticsI18n = array_merge(__('charts.pricing'), __('charts.legend'));
        @endphp
        <div class="tw:mt-4" data-pricing-analytics-root>
            <script type="application/json" data-pricing-analytics-i18n>@json($pricingAnalyticsI18n)</script>
            <x-ui.chart
                id="comparisonParetoScatterChart"
                :label="__('charts.pricing.scatter_title')"
                :title="__('charts.pricing.scatter_title')"
                :subtitle="__('charts.pricing.scatter_subtitle')"
                direction="lower"
                formula-version="pricing-v1.0"
                :methodology="__('charts.pricing.scatter_methodology')"
                :analytics-endpoint="$interScatterUrl"
                analytics-kind="pricing-inter-scatter"
                export-filename="comparison-price-availability-pareto"
                :deferred="true"
                :show-toolbar="true"
                :show-csv-export="true"
                :empty-message="__('charts.pricing.empty_scatter')"
                plot-class="tw:h-72"
            >
                <x-slot:toolbar>
                    <button type="button" class="ui-chart-aa__tool-btn" data-pricing-scale="log" aria-pressed="false" aria-disabled="true">{{ __('charts.scorecard.scale_log') }}</button>
                </x-slot:toolbar>
                <x-slot:filters>
                    <label for="comparisonScatterItemSelect" class="tw:font-semibold tw:text-on-surface-variant">{{ __('charts.pricing.item_filter_label') }}</label>
                    <select id="comparisonScatterItemSelect" class="ui-select ui-select--sm tw:max-w-[16rem]" data-pricing-item-select>
                        <option value="">{{ __('charts.pricing.all_pr_items') }}</option>
                    </select>
                </x-slot:filters>
                <x-slot:scope>{{ $selectedPr->pr_number }}</x-slot:scope>
                <x-slot:table>
                    <table class="ui-table tw:w-full tw:m-0">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('charts.scorecard.col_supplier') }}</th>
                                <th scope="col">{{ __('purchasing.copy.price_kg') }}</th>
                                <th scope="col">{{ __('charts.pricing.col_availability') }}</th>
                                <th scope="col">{{ __('charts.pricing.col_items') }}</th>
                                <th scope="col">{{ __('scorecard.export.cols.status') }}</th>
                            </tr>
                        </thead>
                        <tbody data-adasi-chart-table-body></tbody>
                    </table>
                </x-slot:table>
            </x-ui.chart>
        </div>
    @endif
    @php $interChartFrame = ob_get_clean(); @endphp

{{-- Card surface: the matrix table form. Flush builds a grid + PO dialog form further below. --}}
@unless($isFlushInter)
    @php ob_start(); @endphp
    <form method="POST" action="{{ route('purchasing.comparison.save-awards') }}" id="itemAwardForm" class="tw:min-w-0 tw:max-w-full">
        @csrf
        <input type="hidden" name="pr_id" value="{{ $selectedPr->getRouteKey() }}">

        {{-- Side-by-side comparison table --}}
        <x-ui.data-table sticky :scroll-label="__('procurement.tables.comparison_matrix')" :title="__('purchasing.page.comparison_title', ['pr' => $selectedPr->pr_number])" :description="__('purchasing.copy.select_supplier_offers_per_pr_item_maximum_one_offer_per_item')" class="tw:min-w-0 tw:max-w-full">
                <table class="ui-table ui-table--bordered ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-xs comparison-matrix-table" data-adasi-matrix>
                    <thead class="tw:text-center">
                        <tr>
                            <th scope="col" rowspan="2" class="tw:align-middle ui-sticky-col ui-table-sticky-col comparison-material-col" data-matrix-sticky="start" data-matrix-col="material">{{ __('purchasing.copy.material') }}</th>
                            <th scope="col" rowspan="2" class="tw:align-middle col-ref-qty tw:text-center">{{ __('purchasing.copy.qty') }}</th>
                            <th scope="col" rowspan="2" class="tw:align-middle col-ref-weight tw:text-center">{{ __('purchasing.comparison_analytics.kg_per_unit') }}</th>
                            <th scope="col" rowspan="2" class="tw:align-middle col-ref-total-weight tw:text-center">{{ __('purchasing.comparison_analytics.total_kg') }}</th>
                            @foreach($comparison['suppliers'] as $sup)
                                <th scope="colgroup" colspan="3" class="tw:text-center col-supplier-group">
                                    <div class="tw:font-bold tw:text-on-surface">{{ $sup['name'] }}</div>
                                    <div class="tw:mt-1">
                                        <x-ui.status-chip :tone="$sup['status'] === 'accepted' ? 'success' : ($sup['status'] === 'rejected' ? 'error' : 'info')" size="sm">
                                            {{ \App\Support\StatusHelper::quotationLabel($sup['status']) }}
                                        </x-ui.status-chip>
                                    </div>
                                    <div class="tw:mt-1.5 tw:text-ui-xs tw:text-on-surface-variant" title="{{ __('purchasing.copy.supplier_estimate_delivery') }}">
                                        <span class="tw:font-semibold">{{ __('purchasing.copy.supplier_estimate_delivery_prefix') }}</span>
                                        <span class="tw:text-on-surface">{{ $sup['estimated_delivery_formatted'] ?? '-' }}</span>
                                    </div>
                                    {{-- PUR-03: no supplier contact person on Price Comparison. --}}
                                </th>
                            @endforeach
                        </tr>
                        <tr>
                            @foreach($comparison['suppliers'] as $sup)
                                <th scope="col" class="tw:text-center tw:text-ui-xs col-supplier-cell">{{ __('purchasing.copy.price_kg') }} ({{ $sup['currency'] }})</th>
                                <th scope="col" class="tw:text-center tw:text-ui-xs col-supplier-cell">{{ __('purchasing.copy.price_kg_idr') }}</th>
                                <th scope="col" class="tw:text-center tw:text-ui-xs col-supplier-cell">{{ __('purchasing.copy.offer_amount') }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @php
                            $formatNumber = fn ($value, $decimals = 2) => $value !== null ? (isset($regionalFormatter) ? $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($value, $decimals), 'decimal') : \App\Support\NumberFormat::maxDecimals($value, $decimals)) : '-';
                            $formatPrice = fn ($value, $decimals = 2) => $value !== null ? (isset($regionalFormatter) ? $regionalFormatter->groupedDecimal($value, $decimals, 'indonesian') : \App\Support\NumberFormat::maxDecimals($value, $decimals)) : '-';
                            $formatInteger = fn ($value) => $value !== null ? (isset($regionalFormatter) ? $regionalFormatter->number(number_format((float) $value, 0, ',', '.'), 'indonesian') : number_format((float) $value, 0, ',', '.')) : '-';
                        @endphp
                        @foreach($comparison['matrix'] as $row)
                            @php
                                $idrPrices = collect($row['prices'])->pluck('price_idr')->filter()->values();
                                $minIdr = $idrPrices->count() > 0 ? $idrPrices->min() : null;
                            @endphp
                            <tr data-comparison-row data-material-id="{{ $row['item']->id }}" class="{{ ($row['spread_pct'] ?? 0) > 15 ? 'tw:bg-warning-container/30' : '' }}">
                                <td class="tw:font-semibold ui-sticky-col ui-table-sticky-col comparison-material-col ui-col-data-name" data-matrix-col="material">
                                    <div class="tw:font-semibold tw:text-on-surface">{{ $row['item']->material_name }}</div>
                                    <div class="tw:text-on-surface-variant tw:text-ui-xs tw:mt-0.5" data-requested-dimensions>{{ $row['dimension_display'] }}</div>
                                    @if(($row['spread_pct'] ?? 0) > 15)
                                        <button type="button" class="ui-focus-ring tw:inline-flex tw:items-center tw:border-0 tw:bg-transparent tw:p-0 tw:text-ui-xs tw:text-error tw:mt-1 tw:cursor-help" data-ui-tooltip="{{ __('purchasing.copy.high_price_spread_15') }}">
                                            <x-ui.icon name="triangle-alert" class="tw:me-1" />{{ __('purchasing.copy.price_spread') }} {{ isset($regionalFormatter) ? $regionalFormatter->number(number_format($row['spread_pct'], 1, ',', '.'), 'indonesian') : number_format($row['spread_pct'], 1) }}%
                                        </button>
                                    @endif
                                </td>
                                <td class="tw:text-center col-ref-qty">{{ $formatInteger($row['item']->quantity_value) }}</td>
                                <td class="tw:text-center col-ref-weight">{{ $formatNumber($row['item']->weight_needed) }}</td>
                                <td class="tw:text-center tw:font-semibold tw:text-primary col-ref-total-weight">{{ $formatNumber($row['item']->total_weight) }}</td>
                                @foreach($comparison['suppliers'] as $sup)
                                    @php $p = $row['prices'][$sup['quotation_id']] ?? null; @endphp
                                    @if($p && !$p['is_available'])
                                        <td class="tw:text-center" colspan="3">
                                            <span class="ui-status-chip ui-status-chip--error">{{ __('purchasing.copy.not_available') }}</span>
                                            @if($p['detail_url'])
                                                <x-ui.icon-button :href="$p['detail_url']" icon="external-link" :label="__('purchasing.copy.open_quotation_details')" size="sm" class="tw:ms-1" />
                                            @endif
                                        </td>
                                    @elseif($p && $p['price_per_kg'])
                                        <td class="tw:text-end">
                                            {{ $formatPrice($p['price_per_kg'], 4) }}
                                            <div class="tw:text-on-surface-variant tw:text-ui-xs tw:mt-0.5" data-offered-dimensions>{{ $p['dimension_display'] }}</div>
                                        </td>
                                        <td class="tw:text-end tw:font-bold {{ ($p['price_idr'] && $minIdr && $p['price_idr'] <= $minIdr) ? 'ui-best-price-cell' : '' }}">
                                            Rp {{ $formatPrice($p['price_idr']) }}
                                            @if($p['price_idr'] && $minIdr && $p['price_idr'] <= $minIdr)
                                                <x-ui.icon name="circle-check" class="tw:ms-1" />
                                            @endif
                                            @if($p['detail_url'])
                                                <x-ui.icon-button :href="$p['detail_url']" icon="external-link" :label="__('purchasing.copy.open_quotation_details')" size="sm" class="tw:ms-1" />
                                            @endif
                                            @if(($p['ref_delta'] ?? null) !== null)
                                                @php $offerDeltaTone = bccomp((string) $p['ref_delta'], '0', 4) > 0 ? 'tw:text-warning' : 'tw:text-success'; @endphp
                                                <div class="{{ $offerDeltaTone }} tw:text-ui-2xs tw:font-normal ui-tabular-nums tw:mt-0.5" data-offer-ref-delta>
                                                    <span class="tw:sr-only">{{ __('materials.reference_prices.reference_delta') }}</span>{{ __('materials.reference_prices.historical.vs_ref_short') }} {{ bccomp((string) $p['ref_delta'], '0', 4) > 0 ? '+' : '' }}{{ $currency }} {{ $formatPrice($p['ref_delta'], $currency === 'IDR' ? 2 : 4) }}@if(($p['ref_delta_percent'] ?? null) !== null) ({{ bccomp((string) $p['ref_delta_percent'], '0', 2) > 0 ? '+' : '' }}{{ $formatNumber($p['ref_delta_percent']) }}%)@endif
                                                </div>
                                            @endif
                                            @if(!empty($p['ref_alternative']))
                                                @php $offerAlt = $p['ref_alternative']; @endphp
                                                <div class="tw:text-ui-2xs tw:font-normal tw:mt-1 tw:pt-1 tw:border-t tw:border-outline-variant/60" data-offer-ref-alternative>
                                                    <div class="tw:mb-0.5"><span class="ui-status-chip ui-status-chip--warning">{{ __('materials.reference_prices.historical.supplier_alternative_badge') }}</span></div>
                                                    @if(!empty($offerAlt['matched']))
                                                        <div class="tw:font-semibold tw:text-on-surface ui-tabular-nums">{{ $currency }} {{ $formatPrice($offerAlt['average_converted'], $currency === 'IDR' ? 2 : 4) }}</div>
                                                        <div class="tw:text-on-surface-variant">{{ $offerAlt['category_name'] ?? $offerAlt['category_key'] }} · {{ __('materials.reference_prices.historical.basis_short', ['pos' => $offerAlt['po_count'] ?? 0, 'kg' => \App\Support\NumberFormat::maxDecimals($offerAlt['total_kg'] ?? '0')]) }}</div>
                                                        @if(($offerAlt['delta'] ?? null) !== null)
                                                            @php $altDeltaTone = bccomp((string) $offerAlt['delta'], '0', 4) > 0 ? 'tw:text-warning' : 'tw:text-success'; @endphp
                                                            <div class="{{ $altDeltaTone }} ui-tabular-nums">{{ bccomp((string) $offerAlt['delta'], '0', 4) > 0 ? '+' : '' }}{{ $currency }} {{ $formatPrice($offerAlt['delta'], $currency === 'IDR' ? 2 : 4) }}@if(($offerAlt['delta_percent'] ?? null) !== null) ({{ bccomp((string) $offerAlt['delta_percent'], '0', 2) > 0 ? '+' : '' }}{{ $formatNumber($offerAlt['delta_percent']) }}%)@endif</div>
                                                        @endif
                                                    @else
                                                        <span class="ui-status-chip ui-status-chip--neutral">{{ __('materials.reference_prices.reasons.'.($offerAlt['reason'] ?? 'no_historical_po')) }}</span>
                                                        @if(!empty($offerAlt['category_key']))
                                                            <div class="tw:text-on-surface-variant">{{ $offerAlt['category_name'] ?? $offerAlt['category_key'] }}</div>
                                                        @endif
                                                    @endif
                                                </div>
                                            @endif
                                        </td>
                                        <td class="tw:text-end tw:font-semibold ui-tabular-nums">
                                            {{ $formatPrice($p['offer_amount']) }} {{ $p['currency'] }}
                                            <div class="tw:text-on-surface-variant tw:text-ui-xs">Rp {{ $formatPrice($p['offer_amount_idr']) }}</div>
                                            @if(!empty($p['is_selectable']))
                                                <div class="tw:mt-2 tw:pt-1.5 tw:border-t tw:border-outline-variant tw:text-center">
                                                    <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:cursor-pointer">
                                                        <input type="radio"
                                                               name="awards[{{ $row['item']->id }}]"
                                                               value="{{ $p['quotation_item_id'] }}"
                                                               {{ !empty($p['is_awarded']) ? 'checked' : '' }}
                                                               class="ui-check tw:mt-0 award-radio"
                                                               data-matrix-cell
                                                               data-pr-item-id="{{ $row['item']->id }}"
                                                               data-pr-item-name="{{ $row['item']->material_name }}"
                                                               data-supplier-id="{{ $sup['id'] }}"
                                                               data-supplier-name="{{ $sup['name'] }}"
                                                               data-supplier-estimated-ready="{{ $sup['estimated_delivery'] ?? '' }}"
                                                               data-price="Rp {{ \App\Support\NumberFormat::maxDecimals($p['price_idr'] ?? 0) }}"
                                                               data-price-display="Rp {{ $formatPrice($p['price_idr'] ?? 0) }}"
                                                        >
                                                        <span class="tw:text-ui-xs tw:font-bold {{ !empty($p['is_awarded']) ? 'tw:text-success' : 'tw:text-primary' }}">
                                                            {{ !empty($p['is_awarded']) ? __('purchasing.copy.selected_offer') : __('purchasing.copy.select_offer') }}
                                                        </span>
                                                    </label>
                                                    @if(\App\Support\Procurement\ProcurementFeatures::orderedQuantityWriteEnabled())
                                                        @include('procurement._order_qty_control', [
                                                            'prItemId' => $row['item']->id,
                                                            'material' => $row['item']->material_name,
                                                            'requested' => $row['item']->quantity_value,
                                                            'offered' => (int) ($p['available_qty'] ?? $row['item']->quantity_value),
                                                            'value' => $p['ordered_qty'] ?? null,
                                                            'disabled' => empty($p['is_awarded']),
                                                            'specDifferent' => ($p['spec_code'] ?? null) === 'different',
                                                            'specAccepted' => ! empty($p['spec_accepted']),
                                                            'requestedSpec' => $p['requested_spec'] ?? null,
                                                            'offeredSpec' => $p['offered_spec'] ?? null,
                                                            'idSuffix' => $row['item']->id.'_'.$p['quotation_item_id'],
                                                        ])
                                                    @endif
                                                </div>
                                            @elseif(!empty($p['is_awarded']))
                                                <div class="tw:mt-2 tw:pt-1.5 tw:border-t tw:border-outline-variant tw:text-center">
                                                    <span class="ui-status-chip ui-status-chip--success">{{ __('purchasing.copy.po_created') }}</span>
                                                    @if(!empty($p['purchase_order_url']))
                                                        <a href="{{ $p['purchase_order_url'] }}" class="tw:block tw:mt-1 tw:text-ui-xs tw:text-primary tw:font-semibold tw:underline">
                                                            {{ $p['purchase_order_number'] ?? __('purchasing.copy.view_purchase_order') }}
                                                        </a>
                                                    @else
                                                        <span class="tw:block tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('purchasing.copy.purchase_order_assigned') }}</span>
                                                    @endif
                                                </div>
                                            @endif
                                        </td>
                                    @else
                                        <td class="tw:text-center tw:text-on-surface-variant" colspan="3">{{ __('purchasing.copy.no_quotation') }}</td>
                                    @endif
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
        </x-ui.data-table>

        {{-- Mission 07: benchmark indicators per PR item --}}
        <div class="tw:mt-4">@include('purchasing.comparison._price_indicators', ['matrix' => $comparison['matrix'], 'currency' => $currency, 'benchmarkYear' => $benchmarkYear ?? null, 'benchmarkMonth' => $benchmarkMonth ?? null])</div>

        @if($hasActionableAwardSelections)
            {{-- Existing PO assignments remain visible while unassigned items stay actionable. --}}
            @if($assignedPurchaseOrders->isNotEmpty() || $assignedPurchaseOrderCount > 0)
                <x-ui.card :title="__('purchasing.copy.existing_purchase_order_s')" class="tw:mt-4">
                    <div class="tw:flex tw:flex-wrap tw:gap-2">
                        @forelse($assignedPurchaseOrders as $assignedPurchaseOrder)
                            <a href="{{ \App\Support\PurchasingNavigation::toRoute('purchasing.purchase-orders.show', $assignedPurchaseOrder) }}" class="ui-status-chip ui-status-chip--success tw:no-underline">{{ $assignedPurchaseOrder->po_number }}</a>
                        @empty
                            <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('purchasing.copy.purchase_order_assignment_is_recorded_but_its_detail_is_unavailable') }}</span>
                        @endforelse
                    </div>
                </x-ui.card>
            @endif

            {{-- Offer Selection & PO Grouping Preview Card --}}
            <x-ui.card :title="__('purchasing.copy.offer_selection_po_grouping_preview')" class="tw:mt-4">
                <div class="tw:grid tw:gap-4 tw:lg:grid-cols-2">
                    <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
                        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
                            <div class="tw:flex tw:items-center tw:gap-1.5 tw:font-bold tw:text-ui-sm tw:text-on-surface">
                                <x-ui.icon name="check-check" size="sm" class="tw:text-primary" />
                                <span>{{ __('purchasing.copy.selected_line_item_offers') }}</span>
                                <span id="awardPreviewCountBadge" class="ui-status-chip ui-status-chip--neutral tw:hidden" aria-live="polite"></span>
                            </div>
                            <div class="tw:w-full tw:sm:w-52">
                                <label for="awardPreviewSearch" class="tw:sr-only">{{ __('purchasing.copy.filter_selected_offers_label') }}</label>
                                <input
                                    type="search"
                                    id="awardPreviewSearch"
                                    class="ui-input ui-input--sm"
                                    placeholder="{{ __('purchasing.copy.filter_selected_offers') }}"
                                    autocomplete="off"
                                    disabled
                                >
                            </div>
                        </div>
                        <div
                            id="awardPreviewItems"
                            role="region"
                            tabindex="0"
                            aria-label="{{ __('purchasing.copy.selected_line_item_offers') }}"
                            class="ui-focus-ring tw:max-h-72 tw:overflow-y-auto tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:text-ui-xs"
                        >
                            <div class="tw:p-3 tw:text-on-surface-variant">{{ __('purchasing.copy.select_offers_in_the_table_above_to_preview_selection_and_supplier_po_groups') }}</div>
                        </div>
                    </div>

                    <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
                        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:min-h-[1.9375rem]">
                            <div class="tw:flex tw:items-center tw:gap-1.5 tw:font-bold tw:text-ui-sm tw:text-on-surface">
                                <x-ui.icon name="building" size="sm" class="tw:text-primary" />
                                <span>{{ __('purchasing.copy.resulting_po_grouping_preview_1_po_per_selected_supplier') }}</span>
                                <span id="supplierGroupCountBadge" class="ui-status-chip ui-status-chip--info tw:hidden" aria-live="polite"></span>
                            </div>
                        </div>
                        <div
                            id="supplierGroupPreview"
                            role="region"
                            tabindex="0"
                            aria-label="{{ __('purchasing.copy.resulting_po_grouping_preview_1_po_per_selected_supplier') }}"
                            class="ui-focus-ring tw:max-h-72 tw:overflow-y-auto tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-2.5 tw:text-ui-xs"
                        >
                            <div class="tw:p-0.5 tw:text-on-surface-variant">{{ __('purchasing.copy.1_po_will_be_created_per_selected_supplier_group_upon_confirmation') }}</div>
                        </div>
                    </div>
                </div>

                <div class="tw:mt-4 tw:pt-4 tw:border-t tw:border-outline-variant tw:grid tw:gap-3 tw:sm:grid-cols-2">
                    <div>
                        <x-ui.date-picker
                            id="poEstimatedArrival"
                            name="estimated_arrival"
                            :label="__('purchasing.copy.po_target_arrival_date')"
                            :value="now()->addDays(14)->format('Y-m-d')"
                        />
                        <div class="ui-field-help tw:text-ui-xs tw:text-on-surface-variant tw:mt-1">
                            <span class="tw:font-semibold">{{ __('purchasing.copy.supplier_estimate_delivery_prefix') }}</span> {{ __('purchasing.copy.when_supplier_expects_material_ready_to_send') }}<br>
                            <span class="tw:font-semibold">{{ __('purchasing.copy.po_target_arrival_date_21ee07') }}</span> {{ __('purchasing.copy.when_purchasing_expects_material_at_adsi') }}
                        </div>
                        <div id="targetArrivalWarning" class="tw:hidden tw:mt-2 tw:flex tw:items-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-warning/40 tw:bg-warning-container tw:px-2.5 tw:py-1.5 tw:text-ui-xs tw:text-warning-container-foreground" role="alert">
                            <x-ui.icon name="triangle-alert" size="sm" class="tw:shrink-0 tw:text-warning" />
                            <span>{{ __('purchasing.copy.po_target_earlier_than_supplier_estimate_delivery') }}</span>
                        </div>
                    </div>
                    <div>
                        <label for="poNotes" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('purchasing.copy.po_notes_remarks') }}</label>
                        <input type="text" name="notes" id="poNotes" class="ui-input ui-input--sm" placeholder="{{ __('purchasing.copy.optional_notes_for_generated_po_s') }}">
                    </div>
                </div>

                {{-- D2: Destination Port (Port of Discharge) re-confirmation before PO generation --}}
                @php
                    $defaultPort = old('port_of_discharge', $selectedPr?->port_of_discharge ?? \App\Support\Procurement\LogisticsTerms::ports()[0] ?? 'TANJUNG_PRIOK');
                @endphp
                <div class="tw:mt-3 tw:p-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low">
                    <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2 tw:items-start">
                        <div>
                            <label for="poPortOfDischarge" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('purchasing.copy.confirm_port_of_discharge_label') }} <span class="tw:text-error">*</span>
                            </label>
                            <select name="port_of_discharge" id="poPortOfDischarge" class="ui-select ui-select--sm @error('port_of_discharge') is-invalid @enderror">
                                @foreach(\App\Support\Procurement\LogisticsTerms::ports() as $portCode)
                                    <option value="{{ $portCode }}" {{ $defaultPort === $portCode ? 'selected' : '' }}>
                                        {{ \App\Support\Procurement\LogisticsTerms::portLabel($portCode) }}
                                    </option>
                                @endforeach
                            </select>
                            @error('port_of_discharge')<div class="ui-field-error">{{ $message }}</div>@enderror
                        </div>
                        <div class="tw:sm:pt-6">
                            <div class="ui-check-group tw:mb-0">
                                <input
                                    type="checkbox"
                                    name="confirm_port_of_discharge"
                                    id="confirmPortOfDischarge"
                                    value="1"
                                    class="ui-check @error('confirm_port_of_discharge') is-invalid @enderror"
                                    {{ old('confirm_port_of_discharge') ? 'checked' : '' }}
                                >
                                <label for="confirmPortOfDischarge" class="tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:cursor-pointer">
                                    {{ __('purchasing.copy.confirm_port_of_discharge_checkbox') }}
                                </label>
                                @error('confirm_port_of_discharge')<div class="ui-field-error tw:block">{{ $message }}</div>@enderror
                            </div>
                        </div>
                    </div>
                </div>

                @unless($poGenerationEnabled)
                    <x-ui.alert tone="warning" class="tw:mt-3">{{ __('procurement.po_generation.disabled_notice') }}</x-ui.alert>
                @endunless
            </x-ui.card>

            <x-ui.action-bar :sticky="true" class="tw:mt-4">
                <x-slot:left>
                    <div id="awardPreviewFooterSummary" class="tw:text-ui-xs tw:text-on-surface-variant tw:font-semibold" aria-live="polite">
                        {{ __('purchasing.copy.selected_offers_summary_empty') }}
                    </div>
                </x-slot:left>
                <x-slot:right>
                    <x-ui.button type="submit" name="action" value="save" variant="outline" size="sm">
                        <x-slot:leading><x-ui.icon name="save" size="sm" /></x-slot:leading>
                        {{ __('purchasing.copy.save_selected_offers') }}
                    </x-ui.button>
                    <x-ui.button type="submit" name="action" value="generate_pos" variant="primary" size="sm" id="btnGeneratePos" :disabled="! $poGenerationEnabled">
                        <x-slot:leading><x-ui.icon name="receipt" size="sm" /></x-slot:leading>
                        {{ __('purchasing.audit_ui.confirm_generation') }}
                    </x-ui.button>
                </x-slot:right>
            </x-ui.action-bar>
        @elseif($allItemsAssignedToPurchaseOrder)
            <x-ui.card :title="__('purchasing.copy.purchase_order_s_already_generated')" class="tw:mt-4">
                <div class="tw:flex tw:flex-col tw:gap-3">
                    <div class="tw:text-ui-sm tw:text-on-surface-variant">
                        {{ __('purchasing.copy.all_pr_items_have_been_assigned_to_purchase_order_s_no_additional_selection_or_po_action_is_required') }}
                    </div>
                    <div class="tw:flex tw:flex-wrap tw:gap-2">
                        @forelse($assignedPurchaseOrders as $assignedPurchaseOrder)
                            <a href="{{ \App\Support\PurchasingNavigation::toRoute('purchasing.purchase-orders.show', $assignedPurchaseOrder) }}" class="ui-status-chip ui-status-chip--success tw:no-underline">{{ $assignedPurchaseOrder->po_number }}</a>
                        @empty
                            <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('purchasing.copy.purchase_order_assignment_is_recorded_but_its_detail_is_unavailable') }}</span>
                        @endforelse
                    </div>
                </div>
            </x-ui.card>
        @else
            <x-ui.card :title="__('purchasing.copy.item_selection_status')" class="tw:mt-4">
                <div class="tw:text-ui-sm tw:text-on-surface-variant">{{ __('purchasing.copy.no_additional_offer_selections_are_currently_available_for_this_pr') }}</div>
            </x-ui.card>
        @endif
    </form>
    @php $interAwardForm = ob_get_clean(); @endphp
@endunless
@endif

@if($isFlushInter)
@php
    $interResetUrl = route('purchasing.comparison.inter-supplier', array_filter(['currency' => request()->query('currency')], 'is_string'));
    if (\App\Support\WorkspaceShell::enabled() && auth()->check() && \App\Support\WorkspaceShell::originatedFromEmbed(request())) {
        $interResetUrl = \App\Support\WorkspaceShell::appendEmbedParam($interResetUrl);
    }
    $interCanAward = $comparison && $hasActionableAwardSelections;
    // The PO command is live once one offer is selected (selected offers are pre-checked from saved awards).
    $interHasSelection = $interCanAward && collect($comparison['matrix'])->contains(
        fn ($row) => collect($row['prices'])->contains(fn ($p) => is_array($p) && ! empty($p['is_selectable']) && ! empty($p['is_awarded']))
    );
    $interPoCommandDisabled = ! $poGenerationEnabled || ! $interHasSelection;
    $interPurchaseOrderLinks = $comparison
        ? $assignedPurchaseOrders->map(fn ($po) => [
            'number' => $po->po_number,
            'url' => \App\Support\PurchasingNavigation::toRoute('purchasing.purchase-orders.show', $po),
        ])->values()
        : collect();
@endphp
<x-purchasing.comparison-toolbar active="inter-supplier" :title="__('purchasing.copy.price_comparison')" />
<x-ui.workbench-360
    id="interSupplierWorkbench360"
    :company-bar="false"
    :default-ratio="52"
    :splitter-label="__($pca.'.resize_panes')"
    class="ui-comparison-workbench"
>
    <x-slot:context>
        @include('purchasing.comparison._evaluation_header', ['evaluation' => $evaluation, 'route' => 'purchasing.comparison.inter-supplier'])
    </x-slot:context>
    <x-slot:overview>
        <div class="ui-workbench360__left">
            <h2 class="tw:sr-only" id="interSupplierFilterHeading">{{ __($pca.'.filter_heading') }}</h2>
            <search aria-labelledby="interSupplierFilterHeading">
                <form method="GET" action="{{ route('purchasing.comparison.inter-supplier') }}" class="ui-workbench360__filter-grid" id="interSupplierFilterForm" data-server-tabs-form>
                    <div class="ui-workbench360__filter-fields">
                        <div class="ui-workbench360__field">
                            <label for="comparisonPrSearch" id="comparisonPrLabel" class="ui-workbench360__field-label">{{ __('purchasing.copy.purchase_requisition') }}</label>
                            <div class="ui-workbench360__field-control">
                                {{-- Zoom inside the field (Infor): the browse button overlays the combobox end. --}}
                                <div class="ui-comparison-zoom ui-comparison-pr-picker">
                                    {!! $interPrCombobox !!}
                                    <x-ui.browse-proxy entity="comparison_prs" for="#comparisonPrId" label-for="#comparisonPrSearch" submit />
                                </div>
                                <p id="comparisonPrHelp" class="ui-comparison-field-hint">{{ __('purchasing.copy.type_to_display_pr_options_then_select_one_option') }}</p>
                            </div>
                        </div>
                        @if($comparison)
                            <div class="ui-workbench360__field">
                                <span class="ui-workbench360__field-label" aria-hidden="true">{{ __('purchasing.copy.material') }}</span>
                                <div class="ui-workbench360__field-control">
                                    {{-- Zoom inside the field: lists the selected PR's items; a pick drives the same client filter. --}}
                                    <div class="ui-comparison-zoom ui-workbench360__control--md">
                                        {!! $interMaterialFilter !!}
                                        <x-ui.browse-proxy entity="comparison_pr_materials" for="#comparisonMaterialFilter" :params-from="['pr' => '#comparisonPrId']" />
                                    </div>
                                </div>
                            </div>
                        @endif
                    </div>
                    <div class="ui-workbench360__filter-actions">
                        <x-ui.button type="submit" variant="primary" size="sm" class="tw:w-full tw:justify-center tw:whitespace-nowrap">
                            <x-ui.icon name="search" size="sm" aria-hidden="true" />
                            <span>{{ __('purchasing.copy.compare') }}</span>
                        </x-ui.button>
                        <x-ui.button :href="$interResetUrl" variant="outline" size="sm" class="tw:w-full tw:justify-center tw:whitespace-nowrap" data-server-tabs-reset>
                            <x-ui.icon name="rotate-ccw" size="sm" aria-hidden="true" />
                            <span>{{ __('purchasing.copy.reset') }}</span>
                        </x-ui.button>
                    </div>
                </form>
            </search>
        </div>

        <div class="ui-workbench360__left">
            <h2 class="tw:sr-only">{{ __($pca.'.overview_heading') }}</h2>
            @if($comparison)
                {{-- Key figures: Infor 360 number boxes, a large value above a plain label. --}}
                <div class="ui-workbench360__kpis ui-comparison-kpis" role="group" aria-label="{{ __($pca.'.kpi_region') }}">
                    @if($interBestTotal)
                        <div class="ui-workbench360__kpi-tile">
                            <span class="ui-comparison-kpi-value tw:text-on-surface">{{ $interBestTotal['name'] }}</span>
                            <span class="ui-workbench360__kpi-label">{{ __('purchasing.copy.best_total') }}</span>
                            <span class="ui-workbench360__kpi-sub ui-tabular-nums">{{ __('purchasing.copy.total_price_per_kg_idr') }}: Rp {{ $interMoney($interBestTotal['total_price_per_kg_idr']) }}</span>
                        </div>
                    @endif
                    <div class="ui-workbench360__kpi-tile">
                        <span class="ui-comparison-kpi-value ui-tabular-nums tw:text-on-surface">{{ count($comparison['suppliers']) }}</span>
                        <span class="ui-workbench360__kpi-label">{{ __($pca.'.kpi_suppliers') }}</span>
                    </div>
                    @if($awardCoverage)
                        <div class="ui-workbench360__kpi-tile" data-inter-kpi-selected data-total-items="{{ $awardCoverage['total_items'] }}">
                            <span class="ui-comparison-kpi-value ui-tabular-nums tw:text-on-surface" data-inter-kpi-selected-value>{{ __($pca.'.kpi_items_selected_value', ['awarded' => $awardCoverage['awarded_items'], 'total' => $awardCoverage['total_items']]) }}</span>
                            <span class="ui-workbench360__kpi-label">{{ __($pca.'.kpi_items_selected') }}</span>
                            <span class="ui-workbench360__kpi-sub ui-tabular-nums" data-inter-kpi-selected-sub>
                                @if($awardCoverage['is_fully_awarded'])
                                    {{ __('purchasing.copy.100_fully_selected') }}
                                @else
                                    {{ trans_choice('purchasing.page.unselected_count', $awardCoverage['unawarded_items']) }}
                                @endif
                            </span>
                        </div>
                    @endif
                    <div class="ui-workbench360__kpi-tile">
                        <span class="ui-comparison-kpi-value ui-tabular-nums {{ $interHighSpreadCount > 0 ? 'tw:text-error' : 'tw:text-on-surface' }}">{{ $interHighSpreadCount }}</span>
                        <span class="ui-workbench360__kpi-label">{{ __('purchasing.copy.high_price_spread_15') }}</span>
                    </div>
                </div>

                <section class="ui-comparison-chart" aria-labelledby="comparisonChartTitle">
                    <div class="ui-comparison-chart__head">
                        <div class="ui-comparison-chart__title-group">
                            <h3 class="ui-comparison-chart__title" id="comparisonChartTitle">{{ __($pca.'.chart_title', ['currency' => $currency]) }}</h3>
                            <button
                                type="button"
                                class="ui-ag-command ui-comparison-chart__open-btn ui-motion ui-focus-ring"
                                data-ui-modal-open="#interSupplierChartDialog"
                                aria-haspopup="dialog"
                                aria-controls="interSupplierChartDialog"
                            >
                                <x-ui.icon name="maximize-2" size="sm" aria-hidden="true" />
                                <span class="ui-ag-command__label">{{ __('charts.dialog.open') }}</span>
                            </button>
                        </div>
                        <div class="ui-comparison-chart__tools">
                            <div class="tw:inline-flex tw:shrink-0 tw:overflow-hidden tw:rounded-ui-sm tw:border tw:border-input tw:bg-surface" role="group" aria-label="{{ __($pca.'.chart_scale') }}">
                                {!! $interScaleButtons !!}
                            </div>
                        </div>
                    </div>
                    {!! $interChartFrame !!}
                </section>
            @elseif($selectedPr?->hasSealedOffers())
                @include('purchasing.comparison._sealed_state', ['pr' => $selectedPr])
            @elseif(request('pr_id'))
                <x-ui.alert tone="warning">{{ __('purchasing.copy.no_data_found_for_the_selected_pr') }}</x-ui.alert>
            @else
                <x-ui.empty-state icon="chart-no-axes-combined" :title="__('purchasing.copy.select_a_pr_to_compare')" :description="__('purchasing.copy.choose_an_eligible_purchase_requisition_above_to_compare_supplier_prices')" />
            @endif
        </div>
    </x-slot:overview>

    @if($comparison)
        @php
            $interFormatter = $regionalFormatter ?? app(\App\Services\RegionalDisplayFormatter::class);
            $interOrderQtyEnabled = \App\Support\Procurement\ProcurementFeatures::orderedQuantityWriteEnabled();

            // Price Benchmarks: the same reference period controls and label as the card indicator table.
            $interBenchYear = isset($benchmarkYear) && $benchmarkYear ? (int) $benchmarkYear : null;
            $interBenchMonth = isset($benchmarkMonth) && $benchmarkMonth ? (int) $benchmarkMonth : null;
            $interBenchMonthName = $interBenchMonth ? \Carbon\Carbon::create(2000, $interBenchMonth, 1)->translatedFormat('M') : null;
            $interReferencePeriodLabel = match (true) {
                $interBenchYear !== null && $interBenchMonthName !== null => $interBenchMonthName.' '.$interBenchYear,
                $interBenchYear !== null => (string) $interBenchYear,
                $interBenchMonthName !== null => $interBenchMonthName.' · '.__('purchasing.copy.all_years'),
                default => __('purchasing.copy.all_years'),
            };
            $interBenchmarkGrid = \App\Support\Grid\PriceComparisonLocalGrids::priceBenchmarks($comparison['matrix'], $currency, $interFormatter, $interReferencePeriodLabel);
            $interCurrentYear = (int) \App\Support\BusinessTime::now()->year;
            $interBenchYearOptions = collect([['value' => '', 'label' => __('common.filters.all')]])
                ->merge(collect(range($interCurrentYear, $interCurrentYear - 5))->map(fn ($yr) => ['value' => (string) $yr, 'label' => (string) $yr]))
                ->values()->all();
            $interBenchMonthOptions = collect([['value' => '', 'label' => __('common.filters.all')]])
                ->merge(collect(range(1, 12))->map(fn ($mn) => ['value' => (string) $mn, 'label' => \Carbon\Carbon::create(2000, $mn, 1)->translatedFormat('F')]))
                ->values()->all();

            // Order Qty is edited in the grid, so its server errors are listed above it.
            $interOrderQtyErrors = collect($errors->getMessages())
                ->filter(fn ($messages, $key) => str_starts_with((string) $key, 'order_qty.') || str_starts_with((string) $key, 'accept_spec.'))
                ->flatten()->unique()->values();

            $interGridTabs = [['id' => 'interSupplierMatrixPane', 'label' => __($pca.'.matrix_tab')]];
            if ($interCommercialGrid) {
                $interGridTabs[] = ['id' => 'interSupplierRankingPane', 'label' => __('purchasing.copy.commercial_overview')];
            }
            $interGridTabs[] = ['id' => 'interSupplierBenchmarkPane', 'label' => __($pca.'.indicators_title', ['currency' => $currency])];
        @endphp
        <x-slot:tabs>
            <x-ui.tab-list :label="__($pca.'.grid_sections')" active="interSupplierMatrixPane" :tabs="$interGridTabs" />
        </x-slot:tabs>

        <div id="interSupplierMatrixPane" class="active" role="tabpanel" aria-labelledby="interSupplierMatrixPane-tab" tabindex="0">
            @if($interOrderQtyErrors->isNotEmpty())
                <x-ui.alert tone="error" class="ui-comparison-pane-note">
                    <ul class="tw:m-0 tw:ps-4">
                        @foreach($interOrderQtyErrors as $orderQtyError)
                            <li>{{ $orderQtyError }}</li>
                        @endforeach
                    </ul>
                </x-ui.alert>
            @endif
            @if(! $hasActionableAwardSelections && $allItemsAssignedToPurchaseOrder)
                <x-ui.alert tone="success" class="ui-comparison-pane-note" :title="__('purchasing.copy.purchase_order_s_already_generated')">
                    <p class="tw:m-0">{{ __('purchasing.copy.all_pr_items_have_been_assigned_to_purchase_order_s_no_additional_selection_or_po_action_is_required') }}</p>
                    <div class="tw:mt-2 tw:flex tw:flex-wrap tw:gap-2">
                        @forelse($interPurchaseOrderLinks as $poLink)
                            <a href="{{ $poLink['url'] }}" class="ui-status-chip ui-status-chip--success tw:no-underline">{{ $poLink['number'] }}</a>
                        @empty
                            <span>{{ __('purchasing.copy.purchase_order_assignment_is_recorded_but_its_detail_is_unavailable') }}</span>
                        @endforelse
                    </div>
                </x-ui.alert>
            @elseif(! $hasActionableAwardSelections)
                <p class="ui-comparison-pane-note" role="status">{{ __('purchasing.copy.no_additional_offer_selections_are_currently_available_for_this_pr') }}</p>
            @endif
            @if($interCanAward)
                @php
                    $defaultPort = old('port_of_discharge', $selectedPr?->port_of_discharge ?? \App\Support\Procurement\LogisticsTerms::ports()[0] ?? 'TANJUNG_PRIOK');
                    $interPoDialogErrors = $errors->hasAny(['port_of_discharge', 'confirm_port_of_discharge', 'estimated_arrival', 'notes']);
                    $interPoLabelClass = 'ui-comparison-po-dialog__label';
                @endphp
                {{-- Flush award form: wraps the side-by-side matrix and PO confirmation dialog directly, keeping the same POST contract as the card surface. --}}
                <form method="POST" action="{{ route('purchasing.comparison.save-awards') }}" id="itemAwardForm" data-inter-award-form>
                    @csrf
                    <input type="hidden" name="pr_id" value="{{ $selectedPr->getRouteKey() }}">

                    @include('purchasing.comparison._inter_supplier_flush_matrix')

                    <dialog
                        id="interSupplierPoDialog"
                        class="ui-native-dialog ui-comparison-po-dialog"
                        aria-labelledby="interSupplierPoDialog-title"
                        aria-describedby="interSupplierPoDialog-desc"
                        @if($interPoDialogErrors) data-open-on-load @endif
                    >
                        <div class="modal-dialog modal-xl">
                            <div class="modal-content tw:rounded-ui-md tw:border tw:border-outline tw:bg-dialog tw:text-on-surface">
                                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:bg-surface-container tw:px-4 tw:py-3">
                                    <h2 id="interSupplierPoDialog-title" class="modal-title tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('purchasing.copy.offer_selection_po_grouping_preview') }}</h2>
                                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('common.actions.close')" data-ui-modal-close />
                                </div>

                                <div class="ui-comparison-po-dialog__commands" role="toolbar" aria-label="{{ __('table.toolbar.commands') }}">
                                    <button type="submit" name="action" value="generate_pos" @disabled(! $poGenerationEnabled) id="btnGeneratePos" class="ui-ag-command ui-ag-command--create ui-motion ui-focus-ring">
                                        <x-ui.icon name="receipt" size="sm" aria-hidden="true" />
                                        <span class="ui-ag-command__label tw:font-bold">{{ __('purchasing.audit_ui.confirm_generation') }}</span>
                                    </button>
                                    <button type="submit" name="action" value="save" class="ui-ag-command ui-motion ui-focus-ring">
                                        <x-ui.icon name="save" size="sm" aria-hidden="true" />
                                        <span class="ui-ag-command__label">{{ __('purchasing.copy.save_selected_offers') }}</span>
                                    </button>
                                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                                        <span class="ui-ag-command__label">{{ __('common.actions.close') }}</span>
                                    </button>
                                </div>

                                <div class="modal-body ui-comparison-po-dialog__body">
                                    <p id="interSupplierPoDialog-desc" class="ui-comparison-po-dialog__desc">{{ __('purchasing.copy.1_po_will_be_created_per_selected_supplier_group_upon_confirmation') }}</p>
                                    @unless($poGenerationEnabled)
                                        <x-ui.alert tone="warning">{{ __('procurement.po_generation.disabled_notice') }}</x-ui.alert>
                                    @endunless

                                    <div class="ui-comparison-po-dialog__previews">
                                        <section class="ui-comparison-po-dialog__section" aria-labelledby="interSupplierPoOffersHeading">
                                            <div class="ui-comparison-po-dialog__section-head">
                                                <h3 id="interSupplierPoOffersHeading" class="ui-comparison-po-dialog__heading">{{ __('purchasing.copy.selected_line_item_offers') }}</h3>
                                                <span id="awardPreviewCountBadge" class="ui-status-chip ui-status-chip--neutral tw:hidden" aria-live="polite"></span>
                                                <label for="awardPreviewSearch" class="tw:sr-only">{{ __('purchasing.copy.filter_selected_offers_label') }}</label>
                                                <input type="search" id="awardPreviewSearch" class="ui-input ui-input--sm ui-comparison-po-dialog__search" placeholder="{{ __('purchasing.copy.filter_selected_offers') }}" autocomplete="off" disabled>
                                            </div>
                                            <div id="awardPreviewItems" role="region" tabindex="0" aria-labelledby="interSupplierPoOffersHeading" class="ui-focus-ring ui-comparison-po-dialog__list">
                                                <div class="ui-comparison-po-dialog__empty">{{ __('purchasing.copy.select_offers_in_the_table_above_to_preview_selection_and_supplier_po_groups') }}</div>
                                            </div>
                                        </section>
                                        <section class="ui-comparison-po-dialog__section" aria-labelledby="interSupplierPoGroupsHeading">
                                            <div class="ui-comparison-po-dialog__section-head">
                                                <h3 id="interSupplierPoGroupsHeading" class="ui-comparison-po-dialog__heading">{{ __('purchasing.copy.resulting_po_grouping_preview_1_po_per_selected_supplier') }}</h3>
                                                <span id="supplierGroupCountBadge" class="ui-status-chip ui-status-chip--info tw:hidden" aria-live="polite"></span>
                                            </div>
                                            <div id="supplierGroupPreview" role="region" tabindex="0" aria-labelledby="interSupplierPoGroupsHeading" class="ui-focus-ring ui-comparison-po-dialog__list ui-comparison-po-dialog__list--groups">
                                                <div class="ui-comparison-po-dialog__empty">{{ __('purchasing.copy.1_po_will_be_created_per_selected_supplier_group_upon_confirmation') }}</div>
                                            </div>
                                        </section>
                                    </div>

                                    <fieldset class="ui-comparison-po-dialog__fields">
                                        <legend class="ui-comparison-po-dialog__heading">{{ __($pca.'.po_dialog_fields') }}</legend>

                                        {{-- The picker keeps its own label (it names the enhanced trigger); CSS hides it beside this one. --}}
                                        <span class="{{ $interPoLabelClass }}" aria-hidden="true">{{ __('purchasing.copy.po_target_arrival_date') }}</span>
                                        <div class="ui-comparison-po-dialog__value ui-comparison-po-dialog__date">
                                            <x-ui.date-picker id="poEstimatedArrival" name="estimated_arrival" size="sm" :label="__('purchasing.copy.po_target_arrival_date')" :value="now()->addDays(14)->format('Y-m-d')" />
                                            <p class="ui-comparison-po-dialog__hint">
                                                <span class="tw:font-semibold">{{ __('purchasing.copy.supplier_estimate_delivery_prefix') }}</span> {{ __('purchasing.copy.when_supplier_expects_material_ready_to_send') }}
                                                <span class="tw:font-semibold">{{ __('purchasing.copy.po_target_arrival_date_21ee07') }}</span> {{ __('purchasing.copy.when_purchasing_expects_material_at_adsi') }}
                                            </p>
                                            <div id="targetArrivalWarning" class="tw:hidden tw:mt-1 tw:flex tw:items-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-warning/40 tw:bg-warning-container tw:px-2.5 tw:py-1.5 tw:text-ui-xs tw:text-warning-container-foreground" role="alert">
                                                <x-ui.icon name="triangle-alert" size="sm" class="tw:shrink-0 tw:text-warning" />
                                                <span>{{ __('purchasing.copy.po_target_earlier_than_supplier_estimate_delivery') }}</span>
                                            </div>
                                        </div>

                                        <label for="poNotes" class="{{ $interPoLabelClass }}">{{ __('purchasing.copy.po_notes_remarks') }}</label>
                                        <div class="ui-comparison-po-dialog__value">
                                            <input type="text" name="notes" id="poNotes" class="ui-input ui-input--sm" value="{{ old('notes') }}" placeholder="{{ __('purchasing.copy.optional_notes_for_generated_po_s') }}">
                                            @error('notes')<div class="ui-field-error">{{ $message }}</div>@enderror
                                        </div>

                                        <label for="poPortOfDischarge" class="{{ $interPoLabelClass }}">
                                            {{ __('purchasing.copy.confirm_port_of_discharge_label') }}<span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                                        </label>
                                        <div class="ui-comparison-po-dialog__value">
                                            <select name="port_of_discharge" id="poPortOfDischarge" class="ui-select ui-select--sm @error('port_of_discharge') is-invalid @enderror">
                                                @foreach(\App\Support\Procurement\LogisticsTerms::ports() as $portCode)
                                                    <option value="{{ $portCode }}" @selected($defaultPort === $portCode)>{{ \App\Support\Procurement\LogisticsTerms::portLabel($portCode) }}</option>
                                                @endforeach
                                            </select>
                                            @error('port_of_discharge')<div class="ui-field-error">{{ $message }}</div>@enderror
                                            <div class="ui-check-group tw:mb-0 tw:mt-1.5">
                                                <input type="checkbox" name="confirm_port_of_discharge" id="confirmPortOfDischarge" value="1" class="ui-check @error('confirm_port_of_discharge') is-invalid @enderror" @checked(old('confirm_port_of_discharge'))>
                                                <label for="confirmPortOfDischarge" class="tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:cursor-pointer">{{ __('purchasing.copy.confirm_port_of_discharge_checkbox') }}</label>
                                                @error('confirm_port_of_discharge')<div class="ui-field-error tw:block">{{ $message }}</div>@enderror
                                            </div>
                                        </div>

                                        @if($interPurchaseOrderLinks->isNotEmpty())
                                            <span class="{{ $interPoLabelClass }}">{{ __('purchasing.copy.existing_purchase_order_s') }}</span>
                                            <div class="ui-comparison-po-dialog__value ui-comparison-po-dialog__po-links">
                                                @foreach($interPurchaseOrderLinks as $poLink)
                                                    <a href="{{ $poLink['url'] }}" class="ui-status-chip ui-status-chip--success tw:no-underline">{{ $poLink['number'] }}</a>
                                                @endforeach
                                            </div>
                                        @endif
                                    </fieldset>
                                </div>

                                <div class="ui-comparison-po-dialog__status">
                                    <span id="awardPreviewFooterSummary" class="ui-tabular-nums" aria-live="polite">{{ __('purchasing.copy.selected_offers_summary_empty') }}</span>
                                </div>
                            </div>
                        </div>
                    </dialog>
                </form>
            @else
                @include('purchasing.comparison._inter_supplier_flush_matrix')
            @endif
        </div>
        @if($interCommercialGrid)
            <div id="interSupplierRankingPane" role="tabpanel" aria-labelledby="interSupplierRankingPane-tab" tabindex="0" hidden>
                {!! $interCommercialGrid !!}
            </div>
        @endif
        <div id="interSupplierBenchmarkPane" role="tabpanel" aria-labelledby="interSupplierBenchmarkPane-tab" tabindex="0" hidden>
            <div class="ui-comparison-pane-filter" role="group" aria-label="{{ __($pca.'.reference_period_filter') }}" data-benchmark-period-filter>
                <div class="ui-comparison-pane-filter__field">
                    <x-ui.searchable-select
                        id="benchmarkYearSelect"
                        :label="__('purchasing.copy.year')"
                        label-class="ui-comparison-pane-filter__label"
                        size="sm"
                        :placeholder="__('common.filters.all')"
                        :show-sublabel-on-trigger="false"
                        :value="$interBenchYear ? (string) $interBenchYear : ''"
                        :options="$interBenchYearOptions"
                    />
                </div>
                <div class="ui-comparison-pane-filter__field">
                    <x-ui.searchable-select
                        id="benchmarkMonthSelect"
                        :label="__('purchasing.copy.month')"
                        label-class="ui-comparison-pane-filter__label"
                        size="sm"
                        :placeholder="__('common.filters.all')"
                        :show-sublabel-on-trigger="false"
                        :value="$interBenchMonth ? (string) $interBenchMonth : ''"
                        :options="$interBenchMonthOptions"
                    />
                </div>
                @if($interBenchYear || $interBenchMonth)
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" id="benchmarkPeriodResetBtn">
                        <x-ui.icon name="rotate-ccw" size="sm" aria-hidden="true" />
                        <span class="ui-ag-command__label">{{ __('common.actions.reset') }}</span>
                    </button>
                @endif
                <p class="ui-comparison-pane-filter__hint">{{ __($pca.'.indicators_description') }}</p>
            </div>
            <x-ui.ag-grid
                id="interSupplierBenchmarkGrid"
                variant="detail"
                mode="local"
                command-bar
                record-dialog
                :title="__($pca.'.indicators_title', ['currency' => $currency])"
                :description="__($pca.'.indicators_description')"
                :columns="$interBenchmarkGrid['columns']"
                :initial-rows="$interBenchmarkGrid['rows']"
                :local-total="$interBenchmarkGrid['total']"
                :local-truncated="$interBenchmarkGrid['truncated']"
                :selectable="false"
                :qbe-open="false"
                height="clamp(16rem, 46dvh, 38rem)"
                data-inter-benchmark-grid
            />
        </div>
    @endif
</x-ui.workbench-360>
@if($comparison)
    <x-ui.chart-dialog id="interSupplierChartDialog" />
@endif
@else

<x-ui.toolbar class="tw:mb-0">
    <form method="GET" action="{{ route('purchasing.comparison.inter-supplier') }}" class="tw:w-full" id="interSupplierFilterForm" data-server-tabs-form>
        <label for="comparisonPrSearch" id="comparisonPrLabel" class="ui-label tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('purchasing.copy.purchase_requisition') }}</label>
        <div class="tw:grid tw:gap-3 tw:md:grid-cols-[minmax(0,1fr)_auto] tw:md:items-center">
            {!! $interPrCombobox !!}
            <div>
                <x-ui.button type="submit" size="sm" class="tw:w-full tw:md:w-auto">
                    <x-slot:leading><x-ui.icon name="search" size="sm" /></x-slot:leading>
                    {{ __('purchasing.copy.compare') }}
                </x-ui.button>
            </div>
        </div>
        <div id="comparisonPrHelp" class="ui-field-help tw:mt-1">{{ __('purchasing.copy.type_to_display_pr_options_then_select_one_option') }}</div>
    </form>
</x-ui.toolbar>

@include('purchasing.comparison._evaluation_header', ['evaluation' => $evaluation, 'route' => 'purchasing.comparison.inter-supplier'])

@if($comparison)
    @if($interCommercialGrid)
        {!! $interCommercialGrid !!}
    @endif

    {{-- Grafik Batang --}}
    <x-ui.card :title="__('purchasing.comparison_analytics.chart_title', ['currency' => $currency])" x-data="adasiChartOpenToggle" data-alpine-config="{{ json_encode(['chartOpen' => true, 'hideLabel' => __('common.actions.hide'), 'showLabel' => __('common.actions.show')], JSON_UNESCAPED_UNICODE) }}">
        <x-slot:actions>
            <div class="tw:flex tw:flex-wrap tw:items-end tw:gap-3">
                <div class="tw:inline-flex tw:gap-1 tw:rounded-ui-sm tw:border tw:border-outline tw:p-1" role="group" aria-label="{{ __('purchasing.comparison_analytics.chart_scale') }}" x-show="chartOpen">
                    {!! $interScaleButtons !!}
                </div>
                <div class="tw:min-w-60" x-show="chartOpen">
                    {!! $interMaterialFilter !!}
                </div>

                <x-ui.button
                    type="button"
                    variant="outline"
                    size="sm"
                    x-on:click="toggle"
                    ::aria-expanded="expandedAttr"
                    aria-controls="comparisonChartCollapsibleBody"
                >
                    <x-ui.icon name="chevron-down" size="sm" class="tw:transition-transform tw:duration-150" ::class="chevronClass" />
                    <span x-text="toggleLabel">{{ __('common.actions.hide') }}</span>
                </x-ui.button>
            </div>
        </x-slot:actions>
        <div id="comparisonChartCollapsibleBody" x-show="chartOpen">
            {!! $interChartFrame !!}
        </div>
    </x-ui.card>

    {{-- Item-Level Selection Coverage Banner --}}
    @if($awardCoverage)
        <div class="tw:p-4 tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface-container tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
            <div class="tw:flex tw:items-center tw:gap-3">
                <div class="tw:rounded-full tw:p-2.5 tw:bg-primary-container tw:text-primary">
                    <x-ui.icon name="clipboard-check" size="md" />
                </div>
                <div>
                    <div class="tw:font-bold tw:text-ui-sm tw:text-on-surface">{{ __('purchasing.copy.item_selection_status') }}</div>
                    <div class="tw:text-ui-xs tw:text-on-surface-variant">
                        {{ trans_choice('purchasing.page.selection_coverage', $awardCoverage['total_items'], ['awarded' => $awardCoverage['awarded_items'], 'total' => $awardCoverage['total_items'], 'percentage' => $awardCoverage['coverage_percentage']]) }}
                    </div>
                </div>
            </div>
            <div class="tw:flex tw:items-center tw:gap-2">
                @if($awardCoverage['is_fully_awarded'])
                    <span class="ui-status-chip ui-status-chip--success">{{ __('purchasing.copy.100_fully_selected') }}</span>
                @else
                    <span class="ui-status-chip ui-status-chip--warning">{{ trans_choice('purchasing.page.unselected_count', $awardCoverage['unawarded_items']) }}</span>
                @endif
            </div>
        </div>
    @endif

    {!! $interAwardForm !!}
@elseif($selectedPr?->hasSealedOffers())
    <x-ui.card padding="none">
        @include('purchasing.comparison._sealed_state', ['pr' => $selectedPr])
    </x-ui.card>
@elseif(request('pr_id'))
    <x-ui.alert tone="warning">{{ __('purchasing.copy.no_data_found_for_the_selected_pr') }}</x-ui.alert>
@else
    <x-ui.card padding="none">
        <x-ui.empty-state icon="chart-no-axes-combined" :title="__('purchasing.copy.select_a_pr_to_compare')" :description="__('purchasing.copy.choose_an_eligible_purchase_requisition_above_to_compare_supplier_prices')" />
    </x-ui.card>
@endif
@endif

@php
    $interSupplierIcon = static fn (string $name): string => \App\View\Components\Ui\Icon::html(
        new \Illuminate\View\ComponentAttributeBag(['name' => $name, 'size' => 'xs']),
    );
    $interSupplierI18n = [
        'noMatchingPr' => __('purchasing.copy.no_matching_pr_was_found'),
        'bestTotal' => __('purchasing.copy.best_total'),
        'totalPricePerKgIdr' => __('purchasing.copy.total_price_per_kg_idr'),
        'preview' => [
            'emptyOffers' => __('purchasing.copy.no_items_selected_yet_select_supplier_offers_above'),
            'emptyGroups' => __('purchasing.copy.1_po_will_be_created_per_selected_supplier_group_upon_confirmation'),
            'noMatches' => __('purchasing.copy.no_matching_selected_offers'),
            'colMaterial' => __('purchasing.copy.material'),
            'colSupplier' => __('purchasing.copy.supplier'),
            'colPrice' => __('purchasing.copy.price_kg_idr'),
            'showLess' => __('purchasing.copy.show_less_materials'),
            'moreTemplate' => __('purchasing.copy.more_materials_count'),
            'summaryTemplate' => __('purchasing.copy.selected_offers_summary'),
            'summaryEmpty' => __('purchasing.copy.selected_offers_summary_empty'),
        ],
        'matrix' => [
            'selectedSupplier' => __($pca.'.matrix_selected_supplier', ['supplier' => ':supplier']),
            'unselected' => __($pca.'.matrix_unselected'),
            'poCreated' => __('purchasing.copy.po_created'),
            'showingItems' => __($pca.'.matrix_showing_items', ['visible' => ':visible', 'total' => ':total']),
            'statusSummary' => __($pca.'.matrix_status_summary', ['selected' => ':selected', 'total' => ':total', 'pos' => ':pos', 'amount' => ':amount']),
            'statusSummaryEmpty' => __($pca.'.matrix_status_summary_empty', ['total' => ':total']),
            'kpiSelectedValue' => __($pca.'.kpi_items_selected_value', ['awarded' => ':awarded', 'total' => ':total']),
            'kpiFullySelected' => __('purchasing.copy.100_fully_selected'),
            'kpiUnselected' => __($pca.'.matrix_kpi_unselected', ['count' => ':count']),
            'announcedUpdated' => __($pca.'.matrix_announced_updated', ['selected' => ':selected', 'total' => ':total']),
            'announcedFilteredUpdated' => __($pca.'.matrix_announced_filtered_updated', ['scope' => ':scope', 'selected' => ':selected', 'total' => ':total']),
            'announcedCleared' => __($pca.'.matrix_announced_cleared', ['scope' => ':scope']),
            'announcedJumped' => __($pca.'.matrix_announced_jumped', ['material' => ':material']),
            'noUnselectedLeft' => __($pca.'.matrix_no_unselected_left'),
            'saveSelectFirst' => __($pca.'.matrix_save_select_first'),
            'colMaterial' => __('purchasing.copy.material'),
            'colDimensions' => __('purchasing.copy.dimensions_mm'),
            'colStatus' => __('purchasing.copy.status'),
            'searchChipKey' => __('table.search_dialog.active_chip_key'),
            'clearActiveSearch' => __('table.search_dialog.clear_active_search', ['value' => ':value']),
        ],
    ];
    $chartI18n = [
        'title' => __('purchasing.comparison_analytics.chart_title', ['currency' => $currency ?? 'IDR']),
        'lowest' => __('purchasing.comparison_analytics.chart_lowest'),
        'noOffer' => __('purchasing.comparison_analytics.chart_no_offer'),
        'aboveLowest' => __('purchasing.comparison_analytics.chart_above_lowest', ['percent' => ':percent']),
        'summary' => __('purchasing.comparison_analytics.chart_summary', ['items' => ':items']),
        'allMaterials' => __('purchasing.copy.all_material'),
    ];
    $inlinePrOptions = $eligiblePrOptions->take(25)->values();
    if (!empty($selectedPrOption['id']) && !$inlinePrOptions->contains('id', $selectedPrOption['id'])) {
        $inlinePrOptions = $inlinePrOptions->prepend($selectedPrOption)->values();
    }
    $eligiblePrHasMore = (bool) ($eligiblePrHasMore ?? false) || ($eligiblePrOptions->count() > $inlinePrOptions->count());
@endphp
<script id="interSupplierConfig" type="application/json">
{
    "eligiblePrOptions": @json($inlinePrOptions),
    "eligiblePrHasMore": @json($eligiblePrHasMore),
    "eligiblePrSearchUrl": @json(\App\Support\PortalPath::routePath('purchasing.comparison.inter-supplier.eligible-prs')),
    "chartData": @json($chartData),
    "chartMaterialIds": @json($chartMaterialIds),
    "prNumber": @json($selectedPr?->pr_number),
    "chartI18n": @json($chartI18n),
    "i18n": @json($interSupplierI18n),
    "icons": { "package": @json($interSupplierIcon('package')) }
}
</script>
