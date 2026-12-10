@php
    $masterRoutePrefix = $masterRoutePrefix ?? 'admin';
@endphp
<div data-exchange-rates-restored="{{ $activeTab === 'annual' && $annualHasErrors ? 'true' : 'false' }}">
@if($activeTab === 'annual')
        @include('admin.exchange-rates._annual_matrix', ['annualManagement' => true])
    @else
    <div class="tw:grid tw:gap-4">
        <x-ui.card padding="none" aria-labelledby="rate-summary-title">
            <h2 id="rate-summary-title" class="tw:sr-only">{{ __('admin.copy.rate_history_summary') }}</h2>
            <dl class="tw:m-0 tw:grid tw:grid-cols-2 tw:lg:grid-cols-5">
                <div class="tw:border-b tw:border-r tw:border-outline-variant tw:p-4 tw:lg:border-b-0"><dt class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wide tw:text-on-surface-variant">{{ __('admin.copy.all_records') }}</dt><dd class="ui-tabular-nums tw:m-0 tw:mt-1 tw:text-xl tw:font-semibold">{{ number_format($totalRates) }}</dd></div>
                @foreach(\App\Models\ExchangeRate::CURRENCIES as $currency)
                    <div class="tw:border-b tw:border-r tw:border-outline-variant tw:p-4 tw:last:border-r-0 tw:lg:border-b-0"><dt class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wide tw:text-on-surface-variant">{{ __('common.final_review.currency_records', ['currency' => $currency]) }}</dt><dd class="ui-tabular-nums tw:m-0 tw:mt-1 tw:text-xl tw:font-semibold">{{ number_format($currencyCounts[$currency] ?? 0) }}</dd></div>
                @endforeach
            </dl>
        </x-ui.card>

        <x-ui.ag-grid
            id="effectiveExchangeRatesGrid"
            variant="index"
            table-key="admin.exchange_rates"
            :title="__('admin.copy.effective_rate_history')"
            :data-url="route($masterRoutePrefix.'.exchange-rates.grid-data')"
            :views-endpoint="$tableViewPayload['views_endpoint']"
            :initial-view="$tableViewPayload['initial_view']"
            :saved-views="$tableViewPayload['saved_views']"
            :can-share-team-views="$tableViewPayload['can_share_team_views']"
            :columns="$gridColumns"
            :page-size="$pageSize"
            :initial-filters="$initialFilters"
            :empty-title="__('admin.copy.no_exchange_rates_found')"
            :empty-description="__('admin.copy.add_an_effective_rate_or_clear_the_current_filter')"
            command-bar
            searchable
            :search-placeholder="__('table.search.exchange_rates_placeholder')"
            :search-label="__('table.search.exchange_rates_label')"
        >
            <x-slot:scope>
                <input type="hidden" name="tab" value="effective" data-filter-bar-preserve="true">
            </x-slot:scope>
            <x-slot:help>{{ __('annual_rates.workspace_description') }}</x-slot:help>
        </x-ui.ag-grid>
    </div>
    @endif
</div>
