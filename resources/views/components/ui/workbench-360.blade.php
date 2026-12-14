@props([
    'id' => 'workbench360',
    'companyCode' => null,
    'companyName' => 'PT ASTRA DAIDO STEEL INDONESIA',
    'companyLabel' => null,
    'defaultRatio' => 38,
    'minRatio' => 20,
    'maxRatio' => 65,
    'summaryUrl' => null,
    'gridId' => null,
    'splitterLabel' => null,
    'initialSummary' => null,
    'i18n' => [],
    // false: pages that are not company-scoped (e.g. Price Comparison) drop the company bar.
    'companyBar' => true,
])

@php
    $topId = $id.'-top';
    $bottomId = $id.'-bottom';
    $resolvedCompanyLabel = $companyLabel ?? __('finance.workbench.financial_company');
    $resolvedSplitterLabel = $splitterLabel ?? __('finance.workbench.resize_panes');
@endphp

<section
    {{ $attributes->class(['ui-workbench360 ui-flush-edge']) }}
    data-workbench-360
    data-workbench-id="{{ $id }}"
    data-default-ratio="{{ $defaultRatio }}"
    data-min-ratio="{{ $minRatio }}"
    data-max-ratio="{{ $maxRatio }}"
    @if($summaryUrl) data-summary-url="{{ $summaryUrl }}" @endif
    @if($gridId) data-grid-id="{{ $gridId }}" @endif
>
    <div id="{{ $topId }}" class="ui-workbench360__top" data-workbench-top>
        @isset($context)
            <div class="ui-workbench360__context">
                {{ $context }}
            </div>
        @endisset

        @if($companyBar)
        <div class="ui-workbench360__company-bar">
            <span class="ui-workbench360__company-label">{{ $resolvedCompanyLabel }}:</span>
            @if(is_string($companyCode) && trim($companyCode) !== '')
                <span class="ui-workbench360__company-code ui-tabular-nums">{{ $companyCode }}</span>
            @endif
            <span class="ui-workbench360__company-name">{{ $companyName }}</span>
            @isset($companyExtra)
                <div class="ui-workbench360__company-extra">{{ $companyExtra }}</div>
            @endisset
        </div>
        @endif

        <div class="ui-workbench360__overview">
            {{ $overview ?? '' }}
        </div>
    </div>

    <x-ui.splitter
        orientation="horizontal"
        class="ui-workbench360__splitter"
        data-workbench-splitter
        :controls="$topId"
        :min="$minRatio"
        :max="$maxRatio"
        :value="$defaultRatio"
        :valuetext="$defaultRatio.'%'"
        :label="$resolvedSplitterLabel"
    />
    <span class="tw:sr-only" aria-live="polite" data-workbench-live></span>

    <div id="{{ $bottomId }}" class="ui-workbench360__bottom" data-workbench-bottom>
        @isset($tabs)
            <div class="ui-workbench360__tabs">
                {{ $tabs }}
            </div>
        @endisset

        <div class="ui-workbench360__grid-pane">
            {{ $slot }}
        </div>
    </div>

    @if(is_array($initialSummary))
        <script type="application/json" data-workbench-initial-summary>@json($initialSummary)</script>
    @endif
    @if(is_array($i18n) && $i18n !== [])
        <script type="application/json" data-workbench-i18n>@json($i18n)</script>
    @endif
</section>
