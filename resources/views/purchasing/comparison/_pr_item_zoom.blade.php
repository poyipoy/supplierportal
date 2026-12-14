{{--
    "Chart material" as a read-only Infor LN zoom field (Historical PR Mode): displays the active
    PR item label without a dropdown chevron and keeps `#historicalPrChartItem` (`data-historical-chart-item`)
    + `#historicalPrHash` for the zoom modal and chart AJAX reload script.

    @param string $prHash  Hashed PR ID (`pr_id`)
    @param string $value   Hashed PR item ID (`pr_item`)
    @param string $label   Display label (`material_name (shape) dimensions`)
--}}
<div class="ui-comparison-zoom">
    <input
        type="text"
        id="historicalPrChartItemDisplay"
        value="{{ $label }}"
        title="{{ $label }}"
        class="ui-input ui-input--sm ui-comparison-zoom__input"
        aria-label="{{ __('purchasing.quotation_history.chart_item') }}"
        autocomplete="off"
        readonly
        data-comparison-zoom-display
    >
    <input
        type="hidden"
        id="historicalPrChartItem"
        value="{{ $value }}"
        data-historical-chart-item
    >
    <input type="hidden" id="historicalPrHash" value="{{ $prHash }}">
    <x-ui.browse-proxy
        entity="historical_pr_materials"
        for="#historicalPrChartItem"
        label-for="#historicalPrChartItemDisplay"
        :params-from="['pr' => '#historicalPrHash']"
    />
</div>
