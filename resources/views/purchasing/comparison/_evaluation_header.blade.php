{{--
    Mission 07 (Q4, Q9): evaluation date (business today, resolved once per
    request), the analysis currency and the benchmark/annual rate status. A missing
    rate keeps explicit `data-rate-unavailable` markers, never 1/0.

    @param array       $evaluation  PriceComparisonSharedTrait::evaluationMeta()
    @param string      $route       Route name of the current tab
    @param array|null  $prContext   Optional PR summary ['number' => string, 'terms' => string] rendered inline in the Flush strip
--}}
@php
    $pc = 'purchasing.comparison_analytics';
    $rawQuery = collect(request()->query())->except(['currency', 'history_page', 'view', '_']);
    $preserved = $rawQuery->filter(fn ($value) => is_scalar($value) && $value !== '');
    $preservedArrays = $rawQuery->filter(fn ($value) => is_array($value));
    $selectId = 'analysisCurrency'.\Illuminate\Support\Str::studly(str_replace(['.', '-'], '_', $route));
    $isFlushContext = \App\Support\Ui\Surface::flush();
    $isAnnualRates = ($evaluation['rate_basis'] ?? null) === 'annual';
    $annualLabels = $isAnnualRates ? (array) ($evaluation['annual_labels'] ?? []) : [];
    $benchmarkRates = ! $isAnnualRates
        ? collect($evaluation['rates'] ?? [])->reject(fn ($rate, $code) => $code === 'IDR')->all()
        : [];
    $rateCount = $isAnnualRates ? count($annualLabels) : count($benchmarkRates);
    $unavailableCount = $isAnnualRates
        ? collect($annualLabels)->where('available', false)->count()
        : collect($benchmarkRates)->where('available', false)->count();
    $prNumber = is_array($prContext ?? null) ? ($prContext['number'] ?? null) : null;
    $prTerms = is_array($prContext ?? null) ? ($prContext['terms'] ?? null) : null;
@endphp
@if($isFlushContext)
{{-- Flush: compact 1-row Infor LN evaluation context strip above the workbench overview + modal dialog for rate details. --}}
<div class="ui-comparison-context-bar" data-evaluation-header role="group" aria-label="{{ __($pc.'.evaluation_title') }}">
    @if(filled($prNumber))
        <div class="ui-comparison-context-bar__pr">
            <span class="ui-comparison-context-bar__pr-title" id="historicalPrContextHeading">{{ $prNumber }}</span>
            @if(filled($prTerms))
                <span class="ui-comparison-context-bar__pr-terms">{{ $prTerms }}</span>
            @endif
        </div>
    @endif

    <div class="ui-comparison-context-bar__item">
        <span class="ui-comparison-context-bar__label">{{ __($pc.'.evaluation_date_label') }}</span>
        <span class="ui-comparison-context-bar__value ui-tabular-nums" data-evaluation-date="{{ $evaluation['date'] }}">{{ $evaluation['date_display'] }} ({{ $evaluation['timezone'] }})</span>
    </div>

    <div class="ui-comparison-context-bar__item">
        <button
            type="button"
            class="ui-comparison-context-bar__rates-btn ui-focus-ring"
            data-ui-modal-open="#comparisonEvaluationRatesDialog"
            aria-haspopup="dialog"
            aria-controls="comparisonEvaluationRatesDialog"
            @if($isAnnualRates) data-annual-rate-trigger @endif
            @if($isAnnualRates && $rateCount === 0) hidden @endif
        >
            <x-ui.icon name="landmark" size="xs" aria-hidden="true" />
            <span>{{ __($pc.($isAnnualRates ? '.annual_rates_label' : '.rates_label')) }}:</span>
            @if($isAnnualRates)
                <span class="ui-comparison-context-bar__rates-count ui-tabular-nums" data-annual-rate-toggle data-template="{{ __($pc.'.annual_rates_toggle', ['count' => ':count']) }}">{{ __($pc.'.annual_rates_toggle', ['count' => $rateCount]) }}</span>
            @else
                <span class="ui-comparison-context-bar__rates-count ui-tabular-nums">{{ __($pc.'.rates_effective_count', ['count' => $rateCount]) }}</span>
            @endif
        </button>
        <span
            class="ui-status-chip ui-status-chip--warning"
            data-evaluation-unavailable-badge
            data-template="{{ __($pc.'.rates_unavailable_badge', ['count' => ':count']) }}"
            @if($unavailableCount === 0) hidden @endif
        >{{ __($pc.'.rates_unavailable_badge', ['count' => $unavailableCount]) }}</span>
    </div>

    <form method="GET" action="{{ route($route) }}" class="ui-comparison-context-bar__currency" data-server-tabs-form>
        @foreach($preserved as $key => $value)
            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
        @endforeach
        @foreach($preservedArrays as $key => $items)
            @foreach($items as $item)
                @if(is_scalar($item) && (string) $item !== '')
                    <input type="hidden" name="{{ $key }}[]" value="{{ $item }}">
                @endif
            @endforeach
        @endforeach
        <label for="{{ $selectId }}" class="ui-comparison-context-bar__label">{{ __($pc.'.currency') }}</label>
        <div class="ui-comparison-context__currency">
            @include('purchasing.comparison._currency_zoom', ['id' => $selectId, 'value' => (string) $evaluation['currency']])
        </div>
        <noscript><x-ui.button type="submit" variant="outline-primary" size="sm">{{ __($pc.'.apply') }}</x-ui.button></noscript>
    </form>
</div>
@else
<section class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:px-4 tw:py-3" data-evaluation-header aria-label="{{ __($pc.'.evaluation_title') }}">
    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-4 tw:gap-y-2">
        <div class="tw:text-ui-sm tw:font-semibold tw:text-on-surface" data-evaluation-date="{{ $evaluation['date'] }}">
            {{ __($pc.'.evaluation_date', ['date' => $evaluation['date_display'], 'timezone' => $evaluation['timezone']]) }}
        </div>
        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
            <button
                type="button"
                class="ui-comparison-context-bar__rates-btn ui-focus-ring"
                data-ui-modal-open="#comparisonEvaluationRatesDialog"
                aria-haspopup="dialog"
                aria-controls="comparisonEvaluationRatesDialog"
                @if($isAnnualRates) data-annual-rate-trigger @endif
                @if($isAnnualRates && $rateCount === 0) hidden @endif
            >
                <x-ui.icon name="landmark" size="xs" aria-hidden="true" />
                <span>{{ __($pc.($isAnnualRates ? '.annual_rates_label' : '.rates_label')) }}:</span>
                @if($isAnnualRates)
                    <span class="ui-comparison-context-bar__rates-count ui-tabular-nums" data-annual-rate-toggle data-template="{{ __($pc.'.annual_rates_toggle', ['count' => ':count']) }}">{{ __($pc.'.annual_rates_toggle', ['count' => $rateCount]) }}</span>
                @else
                    <span class="ui-comparison-context-bar__rates-count ui-tabular-nums">{{ __($pc.'.rates_effective_count', ['count' => $rateCount]) }}</span>
                @endif
            </button>
            <span
                class="ui-status-chip ui-status-chip--warning"
                data-evaluation-unavailable-badge
                data-template="{{ __($pc.'.rates_unavailable_badge', ['count' => ':count']) }}"
                @if($unavailableCount === 0) hidden @endif
            >{{ __($pc.'.rates_unavailable_badge', ['count' => $unavailableCount]) }}</span>
        </div>
    </div>
    <form method="GET" action="{{ route($route) }}" class="tw:flex tw:items-end tw:gap-2" data-server-tabs-form>
        @foreach($preserved as $key => $value)
            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
        @endforeach
        @foreach($preservedArrays as $key => $items)
            @foreach($items as $item)
                @if(is_scalar($item) && (string) $item !== '')
                    <input type="hidden" name="{{ $key }}[]" value="{{ $item }}">
                @endif
            @endforeach
        @endforeach
        <div class="tw:grid tw:min-w-36 tw:gap-1.5">
            <label for="{{ $selectId }}" class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">{{ __($pc.'.currency') }}</label>
            @include('purchasing.comparison._currency_zoom', ['id' => $selectId, 'value' => (string) $evaluation['currency']])
        </div>
        <noscript><x-ui.button type="submit" variant="outline-primary" size="sm">{{ __($pc.'.apply') }}</x-ui.button></noscript>
    </form>
</section>
@endif

<dialog
    id="comparisonEvaluationRatesDialog"
    class="ui-native-dialog ui-lookup-modal ui-comparison-zoom-dialog ui-comparison-rates-dialog"
    aria-labelledby="comparisonEvaluationRatesHeading"
    closedby="any"
>
    <div class="ui-lookup-modal__shell">
        <header class="ui-lookup-modal__header">
            <div class="tw:min-w-0">
                <h2 id="comparisonEvaluationRatesHeading" class="ui-lookup-modal__title" tabindex="-1">
                    {{ __($pc.($isAnnualRates ? '.annual_rates_label' : '.rates_label')) }}
                </h2>
                <p class="ui-comparison-zoom-dialog__desc">
                    @if($isAnnualRates)
                        {{ __('annual_rates.basis') }}. {{ __('annual_rates.required') }}
                    @else
                        {{ __($pc.'.rate_dates') }}
                    @endif
                </p>
            </div>
            <button type="button" class="ui-lookup-modal__close ui-focus-ring" data-ui-modal-close aria-label="{{ __('common.actions.close') }}">
                <x-ui.icon name="x" size="sm" aria-hidden="true" />
            </button>
        </header>
        <div class="ui-comparison-rates-dialog__body">
            @if($isAnnualRates)
                <ul data-annual-rate-list class="ui-comparison-rates-list" aria-label="{{ __('annual_rates.title') }}" aria-live="polite">
                    @foreach($annualLabels as $annualLabel)
                        <li @if(! $annualLabel['available']) data-rate-unavailable="{{ $annualLabel['currency'] }}" class="is-unavailable" @endif>{{ $annualLabel['label'] }}</li>
                    @endforeach
                </ul>
            @else
                <table class="ui-table ui-table--sm tw:w-full tw:m-0 tw:text-ui-xs" aria-label="{{ __($pc.'.rate_dates') }}">
                    <caption class="tw:sr-only">{{ __($pc.'.rate_dates') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col" class="tw:text-start">{{ __($pc.'.rates_currency_column') }}</th>
                            <th scope="col" class="tw:text-start">{{ __($pc.'.rates_effective_date_column') }}</th>
                            <th scope="col" class="tw:text-start">{{ __($pc.'.rates_status_column') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($benchmarkRates as $code => $rate)
                            <tr>
                                <th scope="row" class="tw:font-semibold">{{ $code }}</th>
                                <td class="ui-tabular-nums">
                                    {{ $rate['available'] ? __($pc.'.rate_effective', ['currency' => $code, 'date' => $rate['valid_from_display']]) : '—' }}
                                </td>
                                <td>
                                    @if($rate['available'])
                                        <span class="ui-status-chip ui-status-chip--success">{{ __($pc.'.rates_available') }}</span>
                                    @else
                                        <span class="ui-status-chip ui-status-chip--warning" data-rate-unavailable="{{ $code }}">{{ __($pc.'.rate_unavailable') }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
        <div class="ui-lookup-modal__toolbar" role="group" aria-label="{{ __('table.lookup.toolbar_label') }}">
            <div class="ui-lookup-modal__toolbar-left">
                <button type="button" class="ui-ag-command ui-motion ui-lookup-modal__cmd--strong ui-focus-ring" data-ui-modal-close>{{ __('common.actions.close') }}</button>
            </div>
        </div>
    </div>
</dialog>
