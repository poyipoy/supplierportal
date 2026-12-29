@php
    // Lucide markup for strings built in JS. Same renderer as <x-ui.icon>.
    $comparisonIcon = static fn (string $name, string $size, string $class = ''): string => \App\View\Components\Ui\Icon::html(
        new \Illuminate\View\ComponentAttributeBag(['name' => $name, 'size' => $size, 'class' => $class]),
    );
    $comparisonConfig = [
        'icons' => [
            'close' => $comparisonIcon('x', 'xs'),
            'chart' => $comparisonIcon('chart-no-axes-combined', 'md'),
            'chartEmpty' => $comparisonIcon('chart-no-axes-combined', 'lg', 'tw:size-8'),
            'warning' => $comparisonIcon('triangle-alert', 'sm', 'tw:mt-0.5 tw:shrink-0 tw:text-warning'),
        ],
        // Placeholders such as :count stay in the text; the script fills them.
        'copy' => collect([
            'purchasing.comparison_analytics.per_material_summary',
            'purchasing.comparison_analytics.open_multi_summary_count',
            'purchasing.comparison_analytics.multi_material_title',
            'purchasing.copy.comparison_select_material_from_supplier',
            'purchasing.copy.comparison_failed_material_list',
            'purchasing.comparison_analytics.chart_axis_capped_note',
            'purchasing.comparison_analytics.chart_summary_overall_highest',
            'purchasing.comparison_analytics.chart_summary_overall_lowest',
            'purchasing.comparison_analytics.chart_summary_latest',
            'purchasing.comparison_analytics.chart_summary_breakdown_toggle',
            'charts.columns.period',
            'charts.axis.material',
            'charts.series.average',
            'charts.series.highest',
            'charts.series.lowest',
            'purchasing.comparison_analytics.history_basis',
            'purchasing.comparison_analytics.tooltip_vs_prev',
            'purchasing.comparison_analytics.tooltip_group_lowest_badge',
            'purchasing.comparison_analytics.tooltip_group_highest_badge',
            'purchasing.copy.comparison_price_trend_title',
            'purchasing.comparison_analytics.all_suppliers',
            'purchasing.comparison_analytics.chart_axis_period',
            'purchasing.comparison_analytics.chart_axis_material',
            'purchasing.copy.highest_price',
            'purchasing.copy.comparison_no_quotation_data',
            'purchasing.copy.comparison_select_supplier_and_material',
            'purchasing.copy.comparison_failed_historical_data',
            'purchasing.comparison_analytics.select_material',
        ])->mapWithKeys(static fn (string $key): array => [$key => __($key)])->all(),
    ];
    $comparisonScript = static fn (string $file): string => asset('assets/js/'.$file).'?v='.filemtime(public_path('assets/js/'.$file));
@endphp
{{-- Chart copy for charts that are first rendered by fetch (historical results); <x-ui.chart> shares the once-key. --}}
@once('adasi-chart-i18n')
<script type="application/json" data-adasi-chart-i18n>@json(__('charts.js'))</script>
@endonce
<script type="application/json" id="priceComparisonConfig">@json($comparisonConfig)</script>
<script src="{{ $comparisonScript('price-comparison.js') }}"></script>
<script src="{{ $comparisonScript('price-comparison-pr.js') }}"></script>
