@props([
    'scorecard' => null,
    'supplier' => null,
    'detailUrl' => null,
    'periodBaseUrl' => null,
    'title' => null,
    'compact' => false,
    'headingTag' => 'h2',
])

@php
    if (! $scorecard instanceof \App\Data\Scorecard\ImportSupplierScorecardData && $supplier instanceof \App\Models\User && $supplier->isImportEligible()) {
        $scorecard = app(\App\Services\Scorecard\ImportSupplierScorecardService::class)->evaluate($supplier);
    }

    $cardTitle = $title ?? ($compact && $scorecard ? $scorecard->companyName : __('scorecard.title'));
    $resolvedHeadingTag = in_array((string) $headingTag, ['h2', 'h3', 'h4'], true) ? (string) $headingTag : 'h2';
    $rootTag = $compact ? 'article' : 'section';
    $titleId = 'scorecard-title-import-' . ($scorecard?->supplierId ?? $supplier?->id ?? 'default');
    $tone = $scorecard?->gradeTone() ?? 'neutral';
    $periodMonths = $scorecard?->period->months ?? \App\Data\Scorecard\ScorecardPeriod::DEFAULT_MONTHS;
@endphp

@if($scorecard instanceof \App\Data\Scorecard\ImportSupplierScorecardData)
    <{{ $rootTag }}
        {{ $attributes->class(['ui-scorecard', 'ui-scorecard--compact' => (bool) $compact]) }}
        data-supplier-scorecard="import"
        data-scorecard-grade="{{ $scorecard->grade }}"
        aria-labelledby="{{ $titleId }}"
    >
        <div class="ui-scorecard__header">
            <div class="ui-scorecard__identity">
                <div class="ui-scorecard__title-row">
                    <x-ui.icon name="award" size="sm" class="tw:text-primary tw:shrink-0" aria-hidden="true" />
                    <{{ $resolvedHeadingTag }} id="{{ $titleId }}" class="ui-scorecard__title">{{ $cardTitle }}</{{ $resolvedHeadingTag }}>
                    @if(! $compact)
                        <x-ui.status-chip tone="neutral" size="sm">{{ __('scorecard.scopes.import') }}</x-ui.status-chip>
                    @endif
                </div>
                <p class="ui-scorecard__meta ui-tabular-nums">
                    @if($compact)
                        <span>{{ $scorecard->email }}</span>
                        <span> · </span>
                        <span>{{ trans_choice('scorecard.evaluated_pos_count', $scorecard->evaluatedPoCount, ['count' => $scorecard->evaluatedPoCount]) }}</span>
                    @elseif($scorecard->hasSufficientData)
                        {{ __('scorecard.subtitle', [
                            'months' => $scorecard->period->months,
                            'start' => $scorecard->period->startDateWib->toDateString(),
                            'end' => $scorecard->period->endDateWib->toDateString(),
                            'count' => $scorecard->evaluatedPoCount,
                        ]) }}
                    @else
                        {{ __('scorecard.no_data_subtitle', [
                            'start' => $scorecard->period->startDateWib->toDateString(),
                            'end' => $scorecard->period->endDateWib->toDateString(),
                        ]) }}
                    @endif
                </p>
            </div>

            <div class="ui-scorecard__score-block">
                @if($periodBaseUrl !== null)
                    <nav class="ui-scorecard__period-group" aria-label="{{ __('scorecard.period_label') }}">
                        @foreach(\App\Data\Scorecard\ScorecardPeriod::ALLOWED_MONTHS as $monthsOption)
                            @php
                                $separator = str_contains($periodBaseUrl, '?') ? '&' : '?';
                                $periodHref = $periodBaseUrl.$separator.'period='.$monthsOption;
                            @endphp
                            <a
                                href="{{ $periodHref }}"
                                class="ui-scorecard__period-link ui-focus-ring ui-tabular-nums"
                                @if($periodMonths === $monthsOption) aria-current="true" @endif
                            >{{ __('scorecard.period_short', ['months' => $monthsOption]) }}</a>
                        @endforeach
                    </nav>
                @endif

                <div class="ui-scorecard__total">
                    <span class="tw:sr-only">
                        {{ __('scorecard.total_score') }}: {{ $scorecard->totalScoreDisplay ?? __('scorecard.grade_na') }},
                        {{ __('scorecard.grade_label') }}: {{ $scorecard->grade }}
                    </span>
                    <span class="ui-scorecard__total-label" aria-hidden="true">{{ __('scorecard.total_score') }}</span>
                    <strong class="ui-scorecard__total-value ui-tabular-nums" aria-hidden="true">
                        @if($scorecard->totalScoreDisplay !== null)
                            {{ $scorecard->totalScoreDisplay }}<span class="ui-scorecard__total-denom"> / 100</span>
                        @else
                            {{ __('scorecard.grade_na') }}
                        @endif
                    </strong>
                </div>

                <div class="ui-scorecard__grade-ring ui-scorecard__grade-ring--{{ $tone }}" aria-hidden="true">
                    <span class="ui-scorecard__grade-caption">{{ __('scorecard.grade_label') }}</span>
                    <span class="ui-scorecard__grade-value">{{ $scorecard->grade }}</span>
                </div>
            </div>
        </div>

        @if($scorecard->isNormalized)
            <x-ui.alert tone="info" class="ui-scorecard__notice">
                {{ __('scorecard.normalized_notice', [
                    'active' => $scorecard->activeWeightSum,
                    'raw' => $scorecard->rawWeightedSumDisplay,
                ]) }}
            </x-ui.alert>
        @endif

        <div class="ui-scorecard__kpis">
            @foreach($scorecard->orderedKpis() as $kpi)
                @php
                    $kpiLabel = __('scorecard.kpis.'.$kpi->key);
                    $progressValue = $kpi->isAvailable && $kpi->rawAverageDisplay !== null
                        ? min(100, max(0, (float) $kpi->rawAverageDisplay))
                        : 0;
                    $sampleLabel = $kpi->key === 'legality'
                        ? __('scorecard.kpi_sample_docs', ['count' => $kpi->sampleCount])
                        : trans_choice('scorecard.kpi_sample_po', $kpi->sampleCount, ['count' => $kpi->sampleCount]);
                    $weightedDisplay = $kpi->isAvailable && $kpi->weightedScoreDisplay !== null
                        ? $kpi->weightedScoreDisplay
                        : __('scorecard.kpi_na');
                    $rawDisplay = $kpi->isAvailable && $kpi->rawAverageDisplay !== null
                        ? __('scorecard.kpi_avg_raw', ['avg' => $kpi->rawAverageDisplay])
                        : __('scorecard.kpi_na');
                    $progressAriaValueText = $kpi->isAvailable && $kpi->weightedScoreDisplay !== null
                        ? $kpi->weightedScoreDisplay.' / '.$kpi->weight.'.00'
                        : __('scorecard.kpi_na');
                @endphp
                @if($compact)
                    <div @class(['ui-scorecard__kpi', 'ui-scorecard__kpi--row', 'ui-scorecard__kpi--unavailable' => ! $kpi->isAvailable]) data-scorecard-kpi="{{ $kpi->key }}">
                        <div class="ui-scorecard__kpi-main">
                            <div class="ui-scorecard__kpi-label">
                                <span class="ui-scorecard__kpi-name">{{ $kpiLabel }}</span>
                                <span class="ui-scorecard__kpi-weight ui-tabular-nums">{{ $kpi->weight }}%</span>
                            </div>
                            <progress
                                class="ui-progress ui-scorecard__kpi-bar tw:h-1.5 tw:w-full"
                                value="{{ $progressValue }}"
                                max="100"
                                aria-valuetext="{{ $progressAriaValueText }}"
                                aria-label="{{ $kpiLabel }}"
                            ></progress>
                            <strong class="ui-scorecard__kpi-weighted ui-tabular-nums">{{ $weightedDisplay }}</strong>
                        </div>
                        <div class="ui-scorecard__kpi-meta ui-tabular-nums">
                            <span class="ui-scorecard__kpi-sample">
                                <span>{{ $sampleLabel }}</span>
                                @if($kpi->excludedCount > 0)
                                    <span aria-hidden="true"> · </span>
                                    <span>{{ __('scorecard.kpi_excluded_note', ['count' => $kpi->excludedCount]) }}</span>
                                @endif
                            </span>
                            <span class="ui-scorecard__kpi-raw">{{ $rawDisplay }}</span>
                        </div>
                    </div>
                @else
                    <div class="ui-scorecard__kpi" data-scorecard-kpi="{{ $kpi->key }}">
                        <div class="ui-scorecard__kpi-top">
                            <span class="ui-scorecard__kpi-name">{{ $kpiLabel }}</span>
                            <span class="ui-scorecard__kpi-weight ui-tabular-nums">{{ $kpi->weight }}%</span>
                        </div>
                        <div class="ui-scorecard__kpi-score-row">
                            <strong class="ui-scorecard__kpi-weighted ui-tabular-nums">{{ $weightedDisplay }}</strong>
                            <span class="ui-scorecard__kpi-raw ui-tabular-nums">{{ $rawDisplay }}</span>
                        </div>
                        <progress
                            class="ui-progress tw:h-1.5 tw:w-full"
                            value="{{ $progressValue }}"
                            max="100"
                            aria-valuetext="{{ $progressAriaValueText }}"
                            aria-label="{{ $kpiLabel }}"
                        ></progress>
                        <div class="ui-scorecard__kpi-foot ui-tabular-nums">
                            <span>{{ $sampleLabel }}</span>
                            @if($kpi->excludedCount > 0)
                                <span>{{ __('scorecard.kpi_excluded_note', ['count' => $kpi->excludedCount]) }}</span>
                            @endif
                        </div>
                    </div>
                @endif
            @endforeach
        </div>

        @if($detailUrl !== null)
            <div class="ui-scorecard__footer">
                <span class="tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">
                    {{ __('scorecard.period_window', [
                        'start' => $scorecard->period->startDateWib->toDateString(),
                        'end' => $scorecard->period->endDateWib->toDateString(),
                    ]) }}
                </span>
                <x-ui.button :href="$detailUrl" variant="outline" size="sm">
                    <span>{{ __('scorecard.detail_link') }}@if($compact)<span class="tw:sr-only">: {{ $scorecard->companyName }}</span>@endif</span>
                    <x-slot:trailing><x-ui.icon name="chevrons-right" size="sm" /></x-slot:trailing>
                </x-ui.button>
            </div>
        @endif
    </{{ $rootTag }}>
@endif
