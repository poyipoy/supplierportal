@extends('layouts.app')

@section('title', __('scorecard.dashboard_title'))
@section('page-title', __('scorecard.dashboard_title'))

@section('content')
@php
    $indexRoute = $routePrefix.'.supplier-scorecards.index';
    $showRoute = $routePrefix.'.supplier-scorecards.show';
    $exportRoute = $routePrefix.'.supplier-scorecards.export';
    $exportParams = array_filter([
        'period' => $period->months,
        'grade' => $gradeFilter,
        'search' => $search !== '' ? $search : null,
    ], static fn ($v): bool => $v !== null && $v !== '');
@endphp

<div class="tw:grid tw:gap-4">
    <x-ui.page-header
        :title="__('scorecard.dashboard_title')"
        :eyebrow="__('scorecard.dashboard_eyebrow')"
        :description="__('scorecard.dashboard_description')"
        :breadcrumbs="[
            __('purchasing.breadcrumbs.dashboard') => route($routePrefix.'.dashboard'),
            __('scorecard.dashboard_title') => null,
        ]"
    >
        <x-slot:actions>
            <x-ui.button
                :href="route($exportRoute, $exportParams)"
                variant="outline"
                size="sm"
                data-async-export
                data-export-source-singular="{{ __('scorecard.export.source_singular') }}"
                data-export-source-plural="{{ __('scorecard.export.source_plural') }}"
                data-export-source-count="{{ $scorecards->total() }}"
                data-export-filtered="{{ ($gradeFilter !== null || $search !== '') ? 'true' : 'false' }}"
                data-export-row-label="{{ __('scorecard.export.row_label') }}"
                data-export-row-explanation="{{ __('scorecard.export.row_explanation') }}"
            >
                <x-ui.icon name="file-spreadsheet" size="sm" />
                <span>{{ __('scorecard.export.button') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Summary Metrics Strip --}}
    <div class="{{ \App\Support\Ui\Surface::flush() ? 'ui-surface--flush ui-flush-edge tw:grid tw:gap-px tw:bg-outline-variant tw:sm:grid-cols-3 tw:lg:grid-cols-6' : 'tw:grid tw:gap-px tw:overflow-hidden tw:rounded-ui-md tw:border tw:border-outline tw:bg-outline-variant tw:shadow-ui-surface tw:sm:grid-cols-3 tw:lg:grid-cols-6' }}">
        <x-ui.metric-card flat :label="__('scorecard.dashboard.total_suppliers')" :value="$regionalFormatter->number((string) $totalSuppliers, 'plain')" icon="building-2" tone="neutral" :href="route($indexRoute, ['period' => $period->months])" />
        <x-ui.metric-card flat :label="__('scorecard.dashboard.grade_a')" :value="$regionalFormatter->number((string) ($gradeCounts['A'] ?? 0), 'plain')" icon="award" tone="success" :href="route($indexRoute, ['period' => $period->months, 'grade' => 'A'])" />
        <x-ui.metric-card flat :label="__('scorecard.dashboard.grade_b')" :value="$regionalFormatter->number((string) ($gradeCounts['B'] ?? 0), 'plain')" icon="shield-check" tone="warning" :href="route($indexRoute, ['period' => $period->months, 'grade' => 'B'])" />
        <x-ui.metric-card flat :label="__('scorecard.dashboard.grade_c')" :value="$regionalFormatter->number((string) ($gradeCounts['C'] ?? 0), 'plain')" icon="alert-triangle" tone="error" :href="route($indexRoute, ['period' => $period->months, 'grade' => 'C'])" />
        <x-ui.metric-card flat :label="__('scorecard.dashboard.grade_na')" :value="$regionalFormatter->number((string) ($gradeCounts['N/A'] ?? 0), 'plain')" icon="clock" tone="neutral" :href="route($indexRoute, ['period' => $period->months, 'grade' => 'N/A'])" />
        <x-ui.metric-card flat :label="__('scorecard.dashboard.avg_score')" :value="$averageScoreDisplay ?? __('scorecard.grade_na')" icon="gauge" tone="primary" />
    </div>

    {{-- Period & Filter Toolbar --}}
    <x-ui.card>
        <form method="GET" action="{{ route($indexRoute) }}" class="tw:flex tw:flex-wrap tw:items-end tw:justify-between tw:gap-3">
            <div class="tw:flex tw:flex-wrap tw:items-end tw:gap-3">
                <div>
                    <span class="ui-label tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('scorecard.period_label') }}</span>
                    <div class="ui-scorecard__period-group" role="group" aria-label="{{ __('scorecard.period_label') }}">
                        @foreach(\App\Data\Scorecard\ScorecardPeriod::ALLOWED_MONTHS as $monthsOption)
                            <a
                                href="{{ route($indexRoute, array_filter(['period' => $monthsOption, 'grade' => $gradeFilter, 'search' => $search !== '' ? $search : null])) }}"
                                class="ui-scorecard__period-link ui-focus-ring ui-tabular-nums"
                                @if($period->months === $monthsOption) aria-current="true" @endif
                            >{{ __('scorecard.period_months', ['months' => $monthsOption]) }}</a>
                        @endforeach
                    </div>
                    <input type="hidden" name="period" value="{{ $period->months }}">
                </div>

                <div class="tw:min-w-[10rem]">
                    <label for="scorecardGradeFilter" class="ui-label tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('scorecard.dashboard.filter_grade') }}</label>
                    <select id="scorecardGradeFilter" name="grade" class="ui-select ui-select--sm">
                        <option value="">{{ __('scorecard.dashboard.all_grades') }}</option>
                        @foreach(['A', 'B', 'C', 'N/A'] as $g)
                            <option value="{{ $g }}" @selected($gradeFilter === $g)>{{ $g === 'N/A' ? __('scorecard.dashboard.grade_na') : __('scorecard.grade_badge', ['grade' => $g]) }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="tw:min-w-[15rem]">
                    <label for="scorecardSearchFilter" class="ui-label tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('scorecard.dashboard.search_label') }}</label>
                    <input
                        type="search"
                        id="scorecardSearchFilter"
                        name="search"
                        value="{{ $search }}"
                        class="ui-input ui-input--sm"
                        placeholder="{{ __('scorecard.dashboard.search_placeholder') }}"
                        maxlength="100"
                    >
                </div>
            </div>

            <div class="tw:flex tw:items-center tw:gap-2">
                <x-ui.button type="submit" variant="primary" size="sm">
                    <x-ui.icon name="filter" size="sm" />
                    <span>{{ __('scorecard.dashboard.apply_filter') }}</span>
                </x-ui.button>
                @if($gradeFilter !== null || $search !== '')
                    <x-ui.button :href="route($indexRoute, ['period' => $period->months])" variant="outline" size="sm">
                        <span>{{ __('scorecard.dashboard.reset_filter') }}</span>
                    </x-ui.button>
                @endif
            </div>
        </form>
        <p class="tw:m-0 tw:mt-2 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">
            {{ __('scorecard.period_window', [
                'start' => $period->startDateWib->toDateString(),
                'end' => $period->endDateWib->toDateString(),
            ]) }}
        </p>
    </x-ui.card>

    {{-- Supplier Scorecard Grid --}}
    @if($scorecards->isEmpty())
        <x-ui.card padding="none">
            <x-ui.empty-state
                icon="award"
                :title="__('scorecard.dashboard.empty_title')"
                :description="__('scorecard.dashboard.empty_description')"
            />
        </x-ui.card>
    @else
        <div class="tw:grid tw:gap-4 tw:xl:grid-cols-2">
            @foreach($scorecards as $sc)
                <x-ui.supplier-scorecard
                    :scorecard="$sc"
                    :compact="true"
                    :detail-url="route($showRoute, ['vendor' => $sc->supplierHash, 'period' => $period->months])"
                />
            @endforeach
        </div>

        @if($scorecards->hasPages())
            <div class="tw:flex tw:justify-end">
                {{ $scorecards->links() }}
            </div>
        @endif
    @endif
</div>
@endsection
