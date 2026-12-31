{{-- Gate 1 Historical comparison, PR mode (C1-C7, E1-E3). Values arrive pre-formatted from the controller. --}}
@php
    $qh = $quotationHistory;
    $notRecorded = __('purchasing.quotation_history.not_recorded');
    $portLabel = fn (?string $code) => $code === null ? $notRecorded : \App\Support\Procurement\LogisticsTerms::portLabel($code);
    $statusMessage = [
        'not_offered' => __('purchasing.quotation_history.not_offered_message'),
        'spec_incomplete' => __('purchasing.quotation_history.spec_incomplete_message'),
        'insufficient_history' => __('purchasing.quotation_history.insufficient_message'),
        'basis_differs' => __('purchasing.quotation_history.basis_differs_message'),
        'fx_unavailable' => __('purchasing.quotation_history.fx_unavailable_message'),
    ];
@endphp
@php
    $isFlushPr = \App\Support\Ui\Surface::flush();
    $pca = 'purchasing.comparison_analytics';
    $prPlotClass = $isFlushPr ? 'tw:h-56' : 'tw:h-72';
    $prModeButtonClass = $isFlushPr
        ? 'ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:items-center tw:border-0 tw:bg-transparent tw:px-3 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant tw:cursor-pointer tw:not-aria-pressed:hover:bg-surface-container tw:aria-pressed:bg-button-primary tw:aria-pressed:text-button-primary-foreground'
        : 'ui-focus-ring tw:min-h-8 tw:rounded-ui-sm tw:border-0 tw:bg-transparent tw:px-3 tw:text-ui-sm tw:font-semibold tw:text-on-surface-variant tw:hover:bg-surface-container tw:aria-pressed:bg-button-primary tw:aria-pressed:text-button-primary-foreground';
@endphp

@php ob_start(); @endphp
                @foreach(['current_previous', 'quote_trend', 'po_history'] as $mode)
                    <button type="button"
                            class="{{ $prModeButtonClass }}"
                            aria-pressed="{{ $qh['chart'] === $mode ? 'true' : 'false' }}"
                            data-historical-chart-mode="{{ $mode }}">{{ __('purchasing.quotation_history.mode_'.$mode) }}</button>
                @endforeach
@php $prModeButtons = ob_get_clean(); @endphp
@php ob_start(); @endphp
        {{-- The script rewrites the aria-label with the plotted count and basis; the history table below lists every quote. --}}
        <x-ui.chart id="historicalPrChart" :label="__('purchasing.quotation_history.chart_title')" :auto-summary="false" :plot-class="$prPlotClass" :scrollable="true">
            {{-- Sits inside the plot box, centered, when nothing can be plotted; the script sets the message per chart mode. --}}
            <x-slot:overlay>
                <x-ui.empty-state id="historicalPrChartEmpty" role="status" icon="chart-line"
                                  :title="__('purchasing.quotation_history.chart_empty')"
                                  class="tw:absolute tw:inset-0 tw:rounded-ui-sm tw:border tw:border-dashed tw:border-outline-variant tw:bg-surface" hidden />
            </x-slot:overlay>
        </x-ui.chart>
@php $prChartFrame = ob_get_clean(); @endphp
@php ob_start(); @endphp
@foreach($qh['notices'] as $notice)
    <div class="tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface-container tw:px-3 tw:py-2 tw:text-ui-sm tw:text-on-surface" role="status">{{ $notice }}</div>
@endforeach
@php $prNotices = ob_get_clean(); @endphp
@php ob_start(); @endphp
@php
    $historyGrid = \App\Support\Grid\PriceComparisonLocalGrids::quotationHistory(
        $historyGroups,
        $statusMessage,
        \App\Support\PortalPath::routePath('purchasing.comparison.historical'),
    );
@endphp
<x-ui.ag-grid
    id="historicalPrHistoryGrid"
    variant="detail"
    mode="local"
    record-dialog
    :title="__('purchasing.quotation_history.table_title')"
    :description="__('purchasing.quotation_history.table_description').' '.__('purchasing.quotation_history.table_caption')"
    :columns="$historyGrid['columns']"
    :initial-rows="$historyGrid['rows']"
    :local-total="$historyGrid['total']"
    :local-truncated="$historyGrid['truncated']"
    :qbe-open="false"
    :empty-title="__('purchasing.quotation_history.empty_no_quotations')"
    :command-bar="$isFlushPr"
    :height="$isFlushPr ? 'clamp(24rem, 62dvh, 50rem)' : 'clamp(18rem, 56dvh, 40rem)'"
/>
@php $prHistoryGrid = ob_get_clean(); @endphp

@if($isFlushPr)
@php
    $shouldEmbedPrLinks = \App\Support\WorkspaceShell::enabled()
        && auth()->check()
        && \App\Support\WorkspaceShell::originatedFromEmbed(request());
    $safeInterSupplierUrl = $shouldEmbedPrLinks ? \App\Support\WorkspaceShell::appendEmbedParam($interSupplierUrl) : $interSupplierUrl;
    $safeClearPrUrl = $shouldEmbedPrLinks ? \App\Support\WorkspaceShell::appendEmbedParam($clearPrUrl) : $clearPrUrl;
@endphp
<x-purchasing.comparison-toolbar active="historical" :title="__('purchasing.copy.historical_price_analysis')">
    <div class="ui-ag-commands__group" data-command-group="navigate">
        <a href="{{ $safeInterSupplierUrl }}" class="ui-ag-command ui-motion ui-focus-ring" data-server-tab data-tab-name="inter-supplier">
            <x-ui.icon name="arrow-left" size="sm" aria-hidden="true" />
            <span class="ui-ag-command__label">{{ __('purchasing.quotation_history.back_to_award') }}</span>
        </a>
        <a href="{{ $safeClearPrUrl }}" class="ui-ag-command ui-motion ui-focus-ring" data-historical-clear-pr>
            <x-ui.icon name="x" size="sm" aria-hidden="true" />
            <span class="ui-ag-command__label">{{ __('purchasing.quotation_history.clear_pr') }}</span>
        </a>
    </div>
    @if($qh['chart_item'] !== null)
        <div class="ui-ag-commands__group" data-command-group="view">
            <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-open="#historicalPrChartDialog" aria-haspopup="dialog" aria-controls="historicalPrChartDialog">
                <x-ui.icon name="maximize-2" size="sm" aria-hidden="true" />
                <span class="ui-ag-command__label">{{ __('charts.dialog.open') }}</span>
            </button>
        </div>
    @endif
    @if(($companyReferenceBenchmark ?? null) !== null)
        {{-- The company-wide reference belongs to the charted item. --}}
        <div class="ui-ag-commands__group" data-command-group="menus">
            <x-ui.grid-command-menu id="historicalPrToolbarReferences" :label="__('table.toolbar.references')">
                <x-ui.grid-command-item icon="landmark" modal="#historicalCompanyReferenceDialog" id="historicalPrCompanyRefBtn">{{ __('purchasing.comparison_analytics.company_ref_open_details') }}</x-ui.grid-command-item>
            </x-ui.grid-command-menu>
        </div>
    @endif
</x-purchasing.comparison-toolbar>
{{-- Infor LN 360 workbench, like the other comparison views: PR context and chart item on the left, the chart on
     the right, the quotation history grid below the splitter. --}}
<x-ui.workbench-360
    id="historicalPrWorkbench360"
    :company-bar="false"
    :default-ratio="52"
    grid-id="historicalPrHistoryGrid"
    :splitter-label="__($pca.'.resize_panes')"
    class="ui-comparison-workbench ui-comparison-workbench--pr"
>
    <x-slot:context>
        @include('purchasing.comparison._evaluation_header', [
            'evaluation' => $evaluation,
            'route' => 'purchasing.comparison.historical',
            'prContext' => [
                'number' => __('purchasing.quotation_history.pr_context', ['pr' => $qh['pr']['number'] ?? '-']),
                'terms' => __('purchasing.quotation_history.pr_terms', ['incoterm' => $qh['pr']['incoterm'] ?? $notRecorded, 'port' => $portLabel($qh['pr']['port_of_discharge'] ?? null)]),
            ],
        ])
    </x-slot:context>
    <x-slot:overview>
        <div class="ui-workbench360__left" data-historical-pr-context>
            <h2 class="tw:sr-only">{{ __('purchasing.quotation_history.pr_context', ['pr' => $qh['pr']['number'] ?? '-']) }}</h2>
            @if($qh['chart_item'] !== null)
                <div class="ui-workbench360__field">
                    <label for="historicalPrChartItemDisplay" class="ui-workbench360__field-label">{{ __('purchasing.quotation_history.chart_item') }}</label>
                    <div class="ui-workbench360__field-control">
                        <div class="ui-workbench360__control--md">
                            @include('purchasing.comparison._pr_item_zoom', [
                                'prHash' => $qh['pr']['hash'],
                                'value' => $qh['chart_item']['hash'],
                                'label' => $qh['chart_item']['label'],
                            ])
                        </div>
                    </div>
                </div>
            @endif
            {!! $prNotices !!}
        </div>

        <div class="ui-workbench360__left">
            <h2 class="tw:sr-only">{{ __($pca.'.overview_heading') }}</h2>
            @if($qh['chart_item'] !== null)
                <section class="ui-comparison-chart" aria-labelledby="historicalPrChartTitle">
                    <div class="ui-comparison-chart__head">
                        <h3 class="ui-comparison-chart__title" id="historicalPrChartTitle">{{ __('purchasing.quotation_history.chart_title') }}</h3>
                        <div class="ui-comparison-chart__tools">
                            <div class="tw:inline-flex tw:shrink-0 tw:overflow-hidden tw:rounded-ui-sm tw:border tw:border-input tw:bg-surface" role="group" aria-label="{{ __('purchasing.quotation_history.chart_modes') }}">
                                {!! $prModeButtons !!}
                            </div>
                        </div>
                    </div>
                    <p class="ui-comparison-field-hint" id="historicalPrChartBasis" aria-live="polite"></p>
                    {!! $prChartFrame !!}
                    <div class="tw:text-ui-xs tw:text-on-surface-variant" id="historicalPrChartExcluded"></div>
                    <div class="tw:text-ui-xs tw:text-on-surface-variant" id="historicalPrPoSummary" hidden></div>
                </section>
            @else
                <x-ui.empty-state icon="chart-line" :title="__('purchasing.quotation_history.chart_empty')" class="tw:py-6" />
            @endif
        </div>
    </x-slot:overview>

    {!! $prHistoryGrid !!}
</x-ui.workbench-360>

{{-- Company-Wide Reference Price for the charted item: a dialog opened beside the chart item picker. --}}
@include('purchasing.comparison._company_reference_panel', [
    'singleBenchmark' => $companyReferenceBenchmark ?? null,
    'currency' => $currency,
    'regionalFormatter' => $regionalFormatter ?? null,
    'prMode' => true,
    'dialog' => true,
])

@if($qh['chart_item'] !== null)
    {{-- Enlarged Infor chart (Show Chart); the provider is registered in public/assets/js/price-comparison-pr.js. --}}
    <x-ui.chart-dialog id="historicalPrChartDialog" />
@endif
@else
@include('purchasing.comparison._evaluation_header', ['evaluation' => $evaluation, 'route' => 'purchasing.comparison.historical'])

<section class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:px-4 tw:py-3" aria-label="{{ __('purchasing.quotation_history.pr_context', ['pr' => $qh['pr']['number'] ?? '-']) }}" data-historical-pr-context>
    <div class="tw:min-w-0">
        <div class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('purchasing.quotation_history.pr_context', ['pr' => $qh['pr']['number'] ?? '-']) }}</div>
        <div class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('purchasing.quotation_history.pr_terms', ['incoterm' => $qh['pr']['incoterm'] ?? $notRecorded, 'port' => $portLabel($qh['pr']['port_of_discharge'] ?? null)]) }}</div>
    </div>
    <div class="tw:flex tw:flex-wrap tw:gap-2">
        @php
            $shouldEmbedPrLinks = \App\Support\WorkspaceShell::enabled()
                && auth()->check()
                && \App\Support\WorkspaceShell::originatedFromEmbed(request());
            $safeInterSupplierUrl = $shouldEmbedPrLinks ? \App\Support\WorkspaceShell::appendEmbedParam($interSupplierUrl) : $interSupplierUrl;
            $safeClearPrUrl = $shouldEmbedPrLinks ? \App\Support\WorkspaceShell::appendEmbedParam($clearPrUrl) : $clearPrUrl;
        @endphp
        <x-ui.button :href="$safeInterSupplierUrl" variant="outline" size="sm" data-server-tab data-tab-name="inter-supplier">
            <x-ui.icon name="arrow-left" size="sm" />
            <span>{{ __('purchasing.quotation_history.back_to_award') }}</span>
        </x-ui.button>
        <x-ui.button :href="$safeClearPrUrl" variant="ghost" size="sm" data-historical-clear-pr>
            <x-ui.icon name="x" size="sm" />
            <span>{{ __('purchasing.quotation_history.clear_pr') }}</span>
        </x-ui.button>
    </div>
</section>

{!! $prNotices !!}
@if($qh['chart_item'] !== null)
    <section class="tw:grid tw:gap-3 tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:p-4" aria-labelledby="historicalPrChartTitle">
        <div class="tw:flex tw:flex-wrap tw:items-end tw:justify-between tw:gap-3">
            <div class="tw:grid tw:gap-2 tw:min-w-64">
                <h2 id="historicalPrChartTitle" class="tw:m-0 tw:text-ui-base tw:font-semibold tw:text-on-surface">{{ __('purchasing.quotation_history.chart_title') }}</h2>
                <div class="tw:grid tw:gap-1.5">
                    <label for="historicalPrChartItemDisplay" class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('purchasing.quotation_history.chart_item') }}</label>
                    @include('purchasing.comparison._pr_item_zoom', [
                        'prHash' => $qh['pr']['hash'],
                        'value' => $qh['chart_item']['hash'],
                        'label' => $qh['chart_item']['label'],
                    ])
                </div>
            </div>
            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
            @if(($companyReferenceBenchmark ?? null) !== null)
                <x-ui.button type="button" variant="outline" size="sm" id="historicalPrCompanyRefBtn" data-ui-modal-open="#historicalCompanyReferenceDialog" aria-haspopup="dialog">
                    <x-ui.icon name="landmark" size="sm" />
                    <span>{{ __('purchasing.comparison_analytics.company_ref_open_details') }}</span>
                </x-ui.button>
            @endif
            <div class="tw:flex tw:flex-wrap tw:gap-1 tw:rounded-ui-sm tw:border tw:border-outline tw:p-1" role="group" aria-label="{{ __('purchasing.quotation_history.chart_modes') }}">
{!! $prModeButtons !!}
            </div>
            </div>
        </div>
        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant" id="historicalPrChartBasis" aria-live="polite"></p>
{!! $prChartFrame !!}
        <div class="tw:text-ui-xs tw:text-on-surface-variant" id="historicalPrChartExcluded"></div>
        <div class="tw:text-ui-xs tw:text-on-surface-variant" id="historicalPrPoSummary" hidden></div>
    </section>
@endif

{{-- Company-Wide Reference Price for the charted item: a dialog opened beside the chart item picker. --}}
@include('purchasing.comparison._company_reference_panel', [
    'singleBenchmark' => $companyReferenceBenchmark ?? null,
    'currency' => $currency,
    'regionalFormatter' => $regionalFormatter ?? null,
    'prMode' => true,
    'dialog' => true,
])

{!! $prHistoryGrid !!}
@endif

<x-ui.dialog name="historical-quotation-dialog" :title="__('purchasing.quotation_history.drawer_title')" max-width="4xl">
    <p class="tw:m-0 tw:mb-3 tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:text-balance" id="historicalDrawerSubtitle"></p>
    <div id="historicalDrawerBody" aria-live="polite" aria-busy="false"></div>
    {{-- Static classes the drawer script assigns (literal so the Tailwind scanner sees them). --}}
    <template id="historicalDrawerClasses"
              data-toggle="ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:items-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-3 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant tw:hover:bg-surface-container tw:aria-pressed:border-primary tw:aria-pressed:bg-primary-container tw:aria-pressed:text-on-primary-container"
              data-row-selected="tw:bg-primary-container"
              data-up="tw:text-error"
              data-down="tw:text-success"></template>
</x-ui.dialog>

@php
    $qhKey = fn (string $key, array $replace = []) => __('purchasing.quotation_history.'.$key, $replace);
    $historicalPrConfig = [
        'dataUrl' => route('purchasing.comparison.historical'),
        'prId' => $qh['pr']['hash'],
        'currency' => $currency,
        'chart' => $qh['chart'],
        'chartItem' => $qh['chart_item']['hash'] ?? null,
        'chartItemLabel' => $qh['chart_item']['label'] ?? null,
        'charts' => $qh['charts'],
        'poHistory' => $poHistory,
        'timezone' => config('app.business_timezone', 'Asia/Jakarta'),
        'locale' => app()->getLocale(),
        'i18n' => [
            'current' => __('purchasing.quotation_history.series_current'),
            'previous' => __('purchasing.quotation_history.series_previous'),
            'indicative' => __('purchasing.quotation_history.indicative'),
            'indicativeNote' => __('purchasing.quotation_history.series_indicative_note'),
            'notPlotted' => __('purchasing.quotation_history.not_plotted'),
            'chartSummary' => __('purchasing.quotation_history.chart_summary', ['material' => ':material', 'count' => ':count', 'basis' => ':basis']),
            'poBasis' => __('purchasing.quotation_history.po_basis', ['currency' => $currency]),
            'poEmpty' => __('purchasing.quotation_history.po_empty'),
            'chartEmpty' => __('purchasing.quotation_history.chart_empty'),
            'loadError' => __('purchasing.quotation_history.load_error'),
            'drawerLoading' => __('purchasing.quotation_history.drawer_loading'),
            'drawerError' => __('purchasing.quotation_history.drawer_error'),
            'drawerEmpty' => __('purchasing.quotation_history.drawer_empty'),
            'drawerShowing' => __('purchasing.quotation_history.drawer_showing', ['shown' => ':shown', 'total' => ':total']),
            'drawerShowingPinned' => __('purchasing.quotation_history.drawer_showing_pinned', ['shown' => ':shown', 'total' => ':total']),
            'drawerSelected' => __('purchasing.quotation_history.drawer_selected'),
            'drawerOtherSpec' => __('purchasing.quotation_history.drawer_other_spec'),
            'retry' => __('purchasing.quotation_history.retry'),
            'openQuotation' => __('purchasing.quotation_history.open_quotation'),
            'weightedAverage' => __('purchasing.comparison_analytics.historical_average'),
            'historicalBest' => __('purchasing.comparison_analytics.historical_best'),
            'drawer' => [
                'current' => $qhKey('drawer_current', ['price' => ':price', 'date' => ':date']),
                'range' => $qhKey('drawer_range', ['lowest' => ':lowest', 'lowest_date' => ':lowest_date', 'highest' => ':highest', 'highest_date' => ':highest_date', 'count' => ':count']),
                'tabsLabel' => $qhKey('drawer_tabs_label'),
                'tabSame' => $qhKey('drawer_tab_same', ['key' => ':key', 'count' => ':count']),
                'tabOther' => $qhKey('drawer_tab_other', ['count' => ':count']),
                'caption' => $qhKey('drawer_caption'),
                'colDate' => $qhKey('field_date'),
                'colPo' => $qhKey('drawer_col_po'),
                'fromPr' => $qhKey('from_pr', ['pr' => ':pr']),
                'colPrice' => $qhKey('drawer_col_price'),
                'colSize' => $qhKey('drawer_col_size'),
                'colDiff' => $qhKey('drawer_col_diff'),
                'higher' => $qhKey('drawer_current_higher'),
                'lower' => $qhKey('drawer_current_lower'),
                'unchanged' => $qhKey('unchanged'),
                'inclFx' => $qhKey('incl_fx'),
                'otherTerms' => $qhKey('drawer_other_terms', ['terms' => ':terms']),
                'noDiff' => $qhKey('drawer_no_diff'),
                'otherNote' => $qhKey('drawer_other_note'),
                'noneSame' => $qhKey('drawer_none_same'),
                'noneOther' => $qhKey('drawer_none_other'),
            ],
        ],
    ];
@endphp
<script id="historicalPrConfig" type="application/json">@json($historicalPrConfig)</script>
