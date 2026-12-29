@extends('layouts.app')

@php
    $companyName = $scorecard->companyName;
    $isSupplier = $mode === 'supplier';
    $backUrl = $isSupplier
        ? route('supplier.dashboard', ['period' => $period->months])
        : route($routePrefix.'.supplier-scorecards.index', ['period' => $period->months]);
    $periodBaseUrl = $isSupplier
        ? route('supplier.scorecard.show')
        : route($routePrefix.'.supplier-scorecards.show', $vendor);
    $breadcrumbs = $isSupplier
        ? [
            __('purchasing.breadcrumbs.dashboard') => route('supplier.dashboard'),
            __('scorecard.title') => null,
        ]
        : [
            __('purchasing.breadcrumbs.dashboard') => route($routePrefix.'.dashboard'),
            __('scorecard.dashboard_title') => route($routePrefix.'.supplier-scorecards.index', ['period' => $period->months]),
            $companyName => null,
        ];

    $poRoute = match ($routePrefix) {
        'purchasing' => 'purchasing.purchase-orders.show',
        'supplier' => 'supplier.purchase-orders.show',
        default => null,
    };
    $shipmentRoute = match ($routePrefix) {
        'purchasing' => 'purchasing.shipments.show',
        'supplier' => 'supplier.shipments.show',
        default => null,
    };

    $legalUploadAction = match ($routePrefix) {
        'supplier' => route('supplier.company-profile.legal-documents.store'),
        'admin' => route('admin.import-suppliers.legal-documents.store', $vendor),
        default => route('purchasing.import-suppliers.legal-documents.store', $vendor),
    };
    $legalReviewRoute = match ($routePrefix) {
        'admin' => 'admin.import-suppliers.legal-documents.review',
        'purchasing' => 'purchasing.import-suppliers.legal-documents.review',
        default => null,
    };

    $bottomTabs = [];
    foreach ($scorecard->orderedKpis() as $kpi) {
        $bottomTabs[] = [
            'id' => 'kpi-'.$kpi->key,
            'label' => __('scorecard.kpis.'.$kpi->key).' ('.$kpi->weight.'%)',
            'count' => $kpi->key === 'legality' ? $kpi->sampleCount : count($kpi->breakdown),
        ];
    }

    $allowedTabs = array_column($bottomTabs, 'id');
    $requestedTab = (string) request()->query('tab', '');
    $hasLegalErrors = $errors->hasAny(['file', 'doc_type', 'document_number', 'expires_at', 'review_notes', 'decision']);
    $bottomActive = match (true) {
        $hasLegalErrors => 'kpi-legality',
        in_array($requestedTab, $allowedTabs, true) => $requestedTab,
        default => 'kpi-quality',
    };

    $exclusionText = static fn (?string $reason): string => \App\Services\Scorecard\ScorecardMath::formatExclusionReason($reason);
    $detailAnalyticsUrl = $isSupplier
        ? route('supplier.analytics.scorecard.own', ['period' => $period->months])
        : route($routePrefix.'.analytics.scorecards.supplier', ['vendor' => $vendor, 'period' => $period->months]);
    $formulaVersion = (string) config('analytics.scorecard.formula_version', 'scorecard-v2.0');
    $detailAnalyticsI18n = array_merge(__('charts.scorecard'), __('charts.legend'));
@endphp

@section('title', __('scorecard.detail_title', ['supplier' => $companyName]))
@section('page-title', __('scorecard.detail_title', ['supplier' => $companyName]))

@section('content')
<x-ui.record-workspace
    id="import-scorecard-detail-ws"
    storage-key="scorecard.detail"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="$companyName"
            :eyebrow="__('scorecard.detail_eyebrow')"
            :description="$scorecard->email"
            :breadcrumbs="$breadcrumbs"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="$scorecard->gradeTone()" size="md">
                    {{ $scorecard->grade === 'N/A' ? __('scorecard.grade_na') : __('scorecard.grade_badge', ['grade' => $scorecard->grade]) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="$backUrl" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ $isSupplier ? __('scorecard.back_to_supplier_dashboard') : __('scorecard.back_to_dashboard') }}</span>
                </x-ui.button>
                @if($routePrefix === 'purchasing')
                    <x-ui.button :href="route('purchasing.import-suppliers.show', $vendor)" variant="outline" size="sm">
                        <x-ui.icon name="contact-round" size="sm" />
                        <span>{{ __('scorecard.open_supplier_profile') }}</span>
                    </x-ui.button>
                @endif
                @if($canExport)
                    <x-ui.button
                        :href="route($routePrefix.'.supplier-scorecards.export', ['vendor' => $vendor->hash, 'period' => $period->months])"
                        variant="primary"
                        size="sm"
                        data-async-export
                        data-export-source-singular="{{ __('scorecard.export.source_singular') }}"
                        data-export-source-plural="{{ __('scorecard.export.source_plural') }}"
                        data-export-source-count="1"
                        data-export-filtered="false"
                        data-export-row-label="{{ __('scorecard.export.row_label') }}"
                        data-export-row-explanation="{{ __('scorecard.export.row_explanation') }}"
                    >
                        <x-ui.icon name="file-spreadsheet" size="sm" />
                        <span>{{ __('scorecard.export.button') }}</span>
                    </x-ui.button>
                @endif
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Top summary card with rolling 3M / 6M / 12M period switcher --}}
    <x-ui.supplier-scorecard
        :scorecard="$scorecard"
        :period-base-url="$periodBaseUrl"
        :title="__('scorecard.detail.summary_heading')"
    />

    {{-- Own Supplier Performance Visual Deck (C1-own, C4, C3-own) --}}
    <section aria-label="{{ __('charts.scorecard.section_heading') }}" class="tw:mt-4 tw:grid tw:gap-4" data-scorecard-analytics-root>
        <script type="application/json" data-scorecard-analytics-i18n>@json($detailAnalyticsI18n)</script>

        <div class="tw:grid tw:gap-4 tw:xl:grid-cols-2">
            <x-ui.chart
                id="scorecardDetailKpiChart"
                :label="__('charts.scorecard.detail_kpi_title')"
                :title="__('charts.scorecard.detail_kpi_title')"
                :subtitle="__('charts.scorecard.detail_kpi_subtitle')"
                direction="higher"
                :formula-version="$formulaVersion"
                :methodology="__('charts.scorecard.ranked_methodology')"
                :analytics-endpoint="$detailAnalyticsUrl"
                analytics-kind="scorecard-detail-kpi"
                export-filename="supplier-kpi-contribution"
                :show-toolbar="true"
                :show-csv-export="true"
                :empty-message="__('charts.scorecard.empty_scorecard')"
                plot-class="tw:h-64"
            >
                <x-slot:scope>{{ __('scorecard.period_short', ['months' => $period->months]) }}</x-slot:scope>
                <x-slot:table>
                    <table class="ui-table tw:w-full tw:m-0">
                        <thead>
                            <tr>
                                <th scope="col">KPI</th>
                                <th scope="col">%</th>
                                <th scope="col">{{ __('charts.scorecard.col_raw') }}</th>
                                <th scope="col">{{ __('charts.scorecard.col_weighted') }}</th>
                            </tr>
                        </thead>
                        <tbody data-adasi-chart-table-body></tbody>
                    </table>
                </x-slot:table>
            </x-ui.chart>

            <x-ui.chart
                id="scorecardDetailTrendChart"
                :label="__('charts.scorecard.detail_trend_title')"
                :title="__('charts.scorecard.detail_trend_title')"
                :subtitle="__('charts.scorecard.detail_trend_subtitle')"
                direction="lower"
                :formula-version="$formulaVersion"
                :methodology="__('charts.scorecard.detail_trend_methodology')"
                :analytics-endpoint="$detailAnalyticsUrl"
                analytics-kind="scorecard-detail-trend"
                export-filename="supplier-monthly-trend"
                :show-toolbar="true"
                :show-csv-export="true"
                :empty-message="__('charts.scorecard.empty_trend')"
                plot-class="tw:h-64"
            >
                <x-slot:toolbar>
                    <button type="button" class="ui-chart-aa__tool-btn" data-detail-trend-metric="defect_rate_pct" aria-pressed="true">{{ __('charts.scorecard.metric_defect_rate') }}</button>
                    <button type="button" class="ui-chart-aa__tool-btn" data-detail-trend-metric="median_delivery_days" aria-pressed="false">{{ __('charts.scorecard.metric_delivery_days') }}</button>
                </x-slot:toolbar>
                <x-slot:scope>{{ __('scorecard.period_short', ['months' => $period->months]) }}</x-slot:scope>
                <x-slot:table>
                    <table class="ui-table tw:w-full tw:m-0">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('charts.columns.period') }}</th>
                                <th scope="col">{{ __('charts.scorecard.metric_defect_rate') }}</th>
                                <th scope="col">{{ __('charts.scorecard.metric_delivery_days') }}</th>
                                <th scope="col">{{ __('charts.scorecard.col_shipments') }}</th>
                            </tr>
                        </thead>
                        <tbody data-adasi-chart-table-body></tbody>
                    </table>
                </x-slot:table>
            </x-ui.chart>
        </div>

        <x-ui.chart
            id="scorecardDetailSpreadChart"
            :label="__('charts.scorecard.detail_spread_title')"
            :title="__('charts.scorecard.detail_spread_title')"
            :subtitle="__('charts.scorecard.detail_spread_subtitle')"
            direction="lower"
            :formula-version="$formulaVersion"
            :methodology="__('charts.scorecard.whisker_methodology')"
            :analytics-endpoint="$detailAnalyticsUrl"
            analytics-kind="scorecard-detail-spread"
            export-filename="supplier-lead-time-spread"
            :deferred="true"
            :show-toolbar="true"
            :show-csv-export="true"
            :empty-message="__('charts.scorecard.empty_whisker')"
            plot-class="tw:h-44"
        >
            <x-slot:scope>{{ __('scorecard.period_short', ['months' => $period->months]) }}</x-slot:scope>
            <x-slot:table>
                <table class="ui-table tw:w-full tw:m-0">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('charts.scorecard.col_dimension') }}</th>
                            <th scope="col">{{ __('charts.scorecard.col_shipments') }}</th>
                            <th scope="col">{{ __('charts.scorecard.col_median') }}</th>
                            <th scope="col">{{ __('charts.scorecard.col_iqr') }}</th>
                            <th scope="col">{{ __('charts.scorecard.col_range') }}</th>
                        </tr>
                    </thead>
                    <tbody data-adasi-chart-table-body></tbody>
                </table>
            </x-slot:table>
        </x-ui.chart>
    </section>

    <x-slot:bottom>
        {{-- KPI 1: Quality (20%) --}}
        @php $qualityKpi = $scorecard->kpi('quality'); @endphp
        <x-ui.record-pane id="kpi-quality" :active="$bottomActive === 'kpi-quality'">
            <div class="tw:grid tw:gap-3">
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('scorecard.kpi_descriptions.quality') }}</p>
                <x-ui.data-table :empty="$qualityKpi->breakdown === []" :scroll-label="__('scorecard.kpis.quality')">
                    <x-slot:emptyState>
                        <x-ui.empty-state icon="clipboard-check" :title="__('scorecard.detail.no_records')" />
                    </x-slot:emptyState>
                    <table class="ui-table ui-table--hover tw:text-ui-xs tw:w-full tw:m-0">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('scorecard.export.cols.po_number') }}</th>
                                <th scope="col">{{ __('scorecard.export.cols.qc_date') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.ordered_qty') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.ng_qty') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.ng_ratio') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.po_score') }}</th>
                                <th scope="col">{{ __('scorecard.export.cols.status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($qualityKpi->breakdown as $row)
                                <tr>
                                    <td class="tw:font-semibold">
                                        @if($poRoute && ! empty($row['po_hash']))
                                            <a href="{{ route($poRoute, $row['po_hash']) }}" class="tw:text-primary tw:underline tw:underline-offset-2">{{ $row['po_number'] }}</a>
                                        @else
                                            {{ $row['po_number'] }}
                                        @endif
                                    </td>
                                    <td class="ui-tabular-nums">{{ $row['qc_date'] ?? '—' }}</td>
                                    <td class="tw:text-end ui-tabular-nums">{{ number_format((int) ($row['ordered_qty'] ?? 0)) }} pcs</td>
                                    <td class="tw:text-end ui-tabular-nums">{{ $row['ng_qty'] !== null ? number_format((int) $row['ng_qty']).' pcs' : '—' }}</td>
                                    <td class="tw:text-end ui-tabular-nums">{{ $row['ng_ratio_display'] !== null ? $row['ng_ratio_display'].'%' : '—' }}</td>
                                    <td class="tw:text-end tw:font-bold ui-tabular-nums">{{ $row['score'] ?? '—' }}</td>
                                    <td>
                                        @if($row['excluded'])
                                            <x-ui.status-chip tone="neutral" size="sm">{{ $exclusionText($row['exclusion_reason'] ?? null) }}</x-ui.status-chip>
                                        @else
                                            <x-ui.status-chip tone="success" size="sm">{{ __('scorecard.detail.status_evaluated') }}</x-ui.status-chip>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-ui.data-table>
            </div>
        </x-ui.record-pane>

        {{-- KPI 2: Quantity (15%) --}}
        @php $quantityKpi = $scorecard->kpi('quantity'); @endphp
        <x-ui.record-pane id="kpi-quantity" :active="$bottomActive === 'kpi-quantity'">
            <div class="tw:grid tw:gap-3">
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('scorecard.kpi_descriptions.quantity') }}</p>
                <x-ui.data-table :empty="$quantityKpi->breakdown === []" :scroll-label="__('scorecard.kpis.quantity')">
                    <x-slot:emptyState>
                        <x-ui.empty-state icon="package-check" :title="__('scorecard.detail.no_records')" />
                    </x-slot:emptyState>
                    <table class="ui-table ui-table--hover tw:text-ui-xs tw:w-full tw:m-0">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('scorecard.export.cols.po_number') }}</th>
                                <th scope="col">{{ __('scorecard.export.cols.qc_date') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.ordered_qty') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.arrived_qty') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.qty_ratio') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.po_score') }}</th>
                                <th scope="col">{{ __('scorecard.export.cols.status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($quantityKpi->breakdown as $row)
                                <tr>
                                    <td class="tw:font-semibold">
                                        @if($poRoute && ! empty($row['po_hash']))
                                            <a href="{{ route($poRoute, $row['po_hash']) }}" class="tw:text-primary tw:underline tw:underline-offset-2">{{ $row['po_number'] }}</a>
                                        @else
                                            {{ $row['po_number'] }}
                                        @endif
                                        @if(! empty($row['is_short_closed']))
                                            <x-ui.status-chip tone="warning" size="sm" class="tw:ms-1">{{ __('scorecard.detail.short_closed_tag') }}</x-ui.status-chip>
                                        @endif
                                    </td>
                                    <td class="ui-tabular-nums">{{ $row['qc_date'] ?? '—' }}</td>
                                    <td class="tw:text-end ui-tabular-nums">{{ number_format((int) ($row['ordered_qty'] ?? 0)) }} pcs</td>
                                    <td class="tw:text-end ui-tabular-nums">
                                        @if($row['arrived_qty'] !== null)
                                            {{ number_format((int) $row['arrived_qty']) }} pcs
                                            @if(isset($row['good_qty'], $row['ng_qty']))
                                                <span class="tw:text-on-surface-variant">({{ $row['good_qty'] }}G + {{ $row['ng_qty'] }}NG)</span>
                                            @endif
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="tw:text-end ui-tabular-nums">{{ $row['qty_ratio_display'] !== null ? $row['qty_ratio_display'].'%' : '—' }}</td>
                                    <td class="tw:text-end tw:font-bold ui-tabular-nums">{{ $row['score'] ?? '—' }}</td>
                                    <td>
                                        @if($row['excluded'])
                                            <x-ui.status-chip tone="neutral" size="sm">{{ $exclusionText($row['exclusion_reason'] ?? null) }}</x-ui.status-chip>
                                        @else
                                            <x-ui.status-chip tone="success" size="sm">{{ __('scorecard.detail.status_evaluated') }}</x-ui.status-chip>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-ui.data-table>
            </div>
        </x-ui.record-pane>

        {{-- KPI 3: Harga (25%) --}}
        @php $priceKpi = $scorecard->kpi('price'); @endphp
        <x-ui.record-pane id="kpi-price" :active="$bottomActive === 'kpi-price'">
            <div class="tw:grid tw:gap-3">
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('scorecard.kpi_descriptions.price') }}</p>
                <x-ui.data-table :empty="$priceKpi->breakdown === []" :scroll-label="__('scorecard.kpis.price')">
                    <x-slot:emptyState>
                        <x-ui.empty-state icon="coins" :title="__('scorecard.detail.no_records')" />
                    </x-slot:emptyState>
                    <table class="ui-table ui-table--hover tw:text-ui-xs tw:w-full tw:m-0">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('scorecard.export.cols.po_number') }}</th>
                                <th scope="col">{{ __('scorecard.export.cols.po_date') }}</th>
                                <th scope="col">{{ __('scorecard.export.cols.material') }}</th>
                                <th scope="col">{{ __('scorecard.export.cols.prev_po') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.prev_price') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.current_price') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.delta_percent') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.item_score') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.po_score') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($priceKpi->breakdown as $poRow)
                                @php $items = $poRow['items'] ?? []; @endphp
                                @if($items === [])
                                    <tr>
                                        <td class="tw:font-semibold">{{ $poRow['po_number'] }}</td>
                                        <td class="ui-tabular-nums">{{ $poRow['po_date'] ?? '—' }}</td>
                                        <td colspan="6" class="tw:text-on-surface-variant">{{ $exclusionText($poRow['exclusion_reason'] ?? null) }}</td>
                                        <td class="tw:text-end ui-tabular-nums">—</td>
                                    </tr>
                                @else
                                    @foreach($items as $item)
                                        <tr>
                                            <td class="tw:font-semibold">
                                                @if($poRoute && ! empty($poRow['po_hash']))
                                                    <a href="{{ route($poRoute, $poRow['po_hash']) }}" class="tw:text-primary tw:underline tw:underline-offset-2">{{ $poRow['po_number'] }}</a>
                                                @else
                                                    {{ $poRow['po_number'] }}
                                                @endif
                                            </td>
                                            <td class="ui-tabular-nums">{{ $poRow['po_date'] ?? '—' }}</td>
                                            <td>{{ $item['material_name'] }}@if(! empty($item['shape'])) <span class="tw:text-on-surface-variant">({{ $item['shape'] }})</span>@endif</td>
                                            <td>{{ $item['prev_po_number'] ?? __('scorecard.detail.first_purchase') }}</td>
                                            <td class="tw:text-end ui-tabular-nums">{{ $item['price_prev_display'] !== null ? $item['price_prev_display'].' '.$item['comparison_currency'] : '—' }}</td>
                                            <td class="tw:text-end ui-tabular-nums">{{ $item['price_now_display'] }} {{ $item['comparison_currency'] }}</td>
                                            <td class="tw:text-end ui-tabular-nums">{{ $item['delta_percent_display'] !== null ? $item['delta_percent_display'].'%' : __('scorecard.detail.first_purchase') }}</td>
                                            <td class="tw:text-end ui-tabular-nums">{{ $item['score'] }}</td>
                                            <td class="tw:text-end tw:font-bold ui-tabular-nums">{{ $poRow['score_display'] ?? '—' }}</td>
                                        </tr>
                                    @endforeach
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </x-ui.data-table>
            </div>
        </x-ui.record-pane>

        {{-- KPI 4: Pengiriman (20%) --}}
        @php $deliveryKpi = $scorecard->kpi('delivery'); @endphp
        <x-ui.record-pane id="kpi-delivery" :active="$bottomActive === 'kpi-delivery'">
            <div class="tw:grid tw:gap-3">
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('scorecard.kpi_descriptions.delivery') }}</p>
                <x-ui.data-table :empty="$deliveryKpi->breakdown === []" :scroll-label="__('scorecard.kpis.delivery')">
                    <x-slot:emptyState>
                        <x-ui.empty-state icon="truck" :title="__('scorecard.detail.no_records')" />
                    </x-slot:emptyState>
                    <table class="ui-table ui-table--hover tw:text-ui-xs tw:w-full tw:m-0">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('scorecard.export.cols.po_number') }}</th>
                                <th scope="col">{{ __('scorecard.export.cols.shipment_number') }}</th>
                                <th scope="col">{{ __('scorecard.export.cols.submitted_date') }}</th>
                                <th scope="col">{{ __('scorecard.export.cols.qc_date') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.lead_time_days') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.po_avg_days') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.po_score') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($deliveryKpi->breakdown as $poRow)
                                @php $ships = $poRow['shipments'] ?? []; @endphp
                                @if($ships === [])
                                    <tr>
                                        <td class="tw:font-semibold">{{ $poRow['po_number'] }}</td>
                                        <td colspan="5" class="tw:text-on-surface-variant">{{ $exclusionText($poRow['exclusion_reason'] ?? null) }}</td>
                                        <td class="tw:text-end ui-tabular-nums">—</td>
                                    </tr>
                                @else
                                    @foreach($ships as $ship)
                                        <tr>
                                            <td class="tw:font-semibold">
                                                @if($poRoute && ! empty($poRow['po_hash']))
                                                    <a href="{{ route($poRoute, $poRow['po_hash']) }}" class="tw:text-primary tw:underline tw:underline-offset-2">{{ $poRow['po_number'] }}</a>
                                                @else
                                                    {{ $poRow['po_number'] }}
                                                @endif
                                            </td>
                                            <td>
                                                @if($shipmentRoute && ! empty($ship['shipment_hash']))
                                                    <a href="{{ route($shipmentRoute, $ship['shipment_hash']) }}" class="tw:text-primary tw:underline tw:underline-offset-2">{{ $ship['shipment_number'] }}</a>
                                                @else
                                                    {{ $ship['shipment_number'] }}
                                                @endif
                                            </td>
                                            <td class="ui-tabular-nums">{{ $ship['submitted_date'] }}</td>
                                            <td class="ui-tabular-nums">{{ $ship['qc_date'] }}</td>
                                            <td class="tw:text-end ui-tabular-nums">{{ __('scorecard.detail.days_unit', ['days' => $ship['days']]) }}</td>
                                            <td class="tw:text-end ui-tabular-nums">{{ $poRow['avg_days_display'] ?? '—' }}</td>
                                            <td class="tw:text-end tw:font-bold ui-tabular-nums">{{ $poRow['score'] ?? '—' }}</td>
                                        </tr>
                                    @endforeach
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </x-ui.data-table>
            </div>
        </x-ui.record-pane>

        {{-- KPI 5: After Sales (15%) --}}
        @php $afterSalesKpi = $scorecard->kpi('after_sales'); @endphp
        <x-ui.record-pane id="kpi-after_sales" :active="$bottomActive === 'kpi-after_sales'">
            <div class="tw:grid tw:gap-3">
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('scorecard.kpi_descriptions.after_sales') }}</p>
                <x-ui.data-table :empty="$afterSalesKpi->breakdown === []" :scroll-label="__('scorecard.kpis.after_sales')">
                    <x-slot:emptyState>
                        <x-ui.empty-state icon="headset" :title="__('scorecard.detail.no_records')" />
                    </x-slot:emptyState>
                    <table class="ui-table ui-table--hover tw:text-ui-xs tw:w-full tw:m-0">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('scorecard.export.cols.po_number') }}</th>
                                <th scope="col">{{ __('scorecard.export.cols.qc_date') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.detail.sub_availability') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.detail.sub_response') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.detail.sub_documents') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('scorecard.export.cols.po_score') }}</th>
                                <th scope="col">{{ __('scorecard.export.cols.status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($afterSalesKpi->breakdown as $row)
                                <tr>
                                    <td class="tw:font-semibold">
                                        @if($poRoute && ! empty($row['po_hash']))
                                            <a href="{{ route($poRoute, $row['po_hash']) }}" class="tw:text-primary tw:underline tw:underline-offset-2">{{ $row['po_number'] }}</a>
                                        @else
                                            {{ $row['po_number'] }}
                                        @endif
                                    </td>
                                    <td class="ui-tabular-nums">{{ $row['qc_date'] ?? '—' }}</td>
                                    <td class="tw:text-end ui-tabular-nums">
                                        @if($row['availability'])
                                            <strong>{{ $row['availability']['score'] }}</strong>
                                            <span class="tw:text-on-surface-variant">({{ $row['availability']['ratio_display'] }}%)</span>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="tw:text-end ui-tabular-nums">
                                        @if($row['response'])
                                            <strong>{{ $row['response']['score'] }}</strong>
                                            <span class="tw:text-on-surface-variant">({{ __('scorecard.detail.days_unit', ['days' => $row['response']['avg_days_display']]) }})</span>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="tw:text-end ui-tabular-nums">
                                        @if($row['documents'])
                                            <strong>{{ $row['documents']['score_display'] }}</strong>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="tw:text-end tw:font-bold ui-tabular-nums">{{ $row['total_score_display'] ?? '—' }}</td>
                                    <td>
                                        @if($row['excluded'])
                                            <x-ui.status-chip tone="neutral" size="sm">{{ $exclusionText($row['exclusion_reason'] ?? null) }}</x-ui.status-chip>
                                        @else
                                            <x-ui.status-chip tone="success" size="sm">{{ __('scorecard.detail.status_evaluated') }}</x-ui.status-chip>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-ui.data-table>
            </div>
        </x-ui.record-pane>

        {{-- KPI 6: Legalitas (5%) --}}
        <x-ui.record-pane id="kpi-legality" :active="$bottomActive === 'kpi-legality'">
            <div class="tw:grid tw:gap-3">
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('scorecard.kpi_descriptions.legality') }}</p>
                @include('scorecard._legal_documents_panel', [
                    'legalSummary' => $legalSummary,
                    'mode' => $isSupplier ? 'supplier' : 'internal',
                    'uploadAction' => $legalUploadAction,
                    'reviewRouteName' => $legalReviewRoute,
                    'returnTo' => 'scorecard',
                ])
            </div>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>
@endsection
