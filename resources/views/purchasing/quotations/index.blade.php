@extends('layouts.app')
@section('title', __('purchasing.copy.quotation_list_adasi_portal'))
@section('page-title', __('purchasing.copy.supplier_quotations'))

@section('content')
    <div class="tw:grid tw:gap-4">
        {{-- 1. Compact Page Header --}}
        <x-ui.page-header
            :title="__('purchasing.copy.supplier_quotations')"
            :eyebrow="__('purchasing.copy.purchasing')"
            :description="__('purchasing.copy.review_submitted_supplier_offers_validity_currency_and_workflow_status_across_requisitions')"
        >
            <x-slot:actions>
<x-export.advanced-modal export-key="purchasing.quotations" :action="route('purchasing.export.quotations')" :suppliers="$suppliers" :periods="\App\Models\Period::orderByDesc('year')->get()" :filter-selectors="['search'=>'#quotationFilterForm [name=pr_number]', 'supplier_id'=>'#quotationFilterForm [name=supplier_id]', 'status'=>'#quotationFilterForm [name=status]', 'currency'=>'#quotationFilterForm [name=currency]', 'date_from'=>'#quotationDateFrom', 'date_to'=>'#quotationDateTo']" trigger-id="exportQuotationsBtn" />
                <span class="ui-status-chip ui-status-chip--neutral ui-tabular-nums" id="quotationCountBadge">
                    {{ trans_choice('purchasing.summary.quotations', $quotations->total(), ['count' => $quotations->total()]) }}
                </span>
            </x-slot:actions>
        </x-ui.page-header>

        {{-- 2. Operational Filter Bar --}}
        @php
            $quotationResetUrl = route('purchasing.quotations.index');
            $quotationRemoveUrl = static function (array $dropKeys) use ($quotationResetUrl): string {
                $query = request()->query();
                foreach ($dropKeys as $key) {
                    unset($query[$key]);
                }

                return $query === [] ? $quotationResetUrl : $quotationResetUrl.'?'.http_build_query($query);
            };

            $quotationAdvCount = collect([
                request()->filled('supplier_id'),
                request()->filled('currency'),
            ])->filter()->count();

            $quotationStatusLabels = [
                'submitted' => __('purchasing.copy.submitted'),
                'all_unavailable' => __('purchasing.copy.all_unavailable'),
                'revision_requested' => __('purchasing.copy.needs_revision'),
                'accepted' => __('purchasing.copy.accepted'),
                'rejected' => __('purchasing.copy.rejected'),
            ];

            $quotationChips = [];
            if (request()->filled('pr_number')) {
                $quotationChips[] = [
                    'key' => 'pr_number',
                    'label' => __('purchasing.copy.pr_no'),
                    'value' => (string) request('pr_number'),
                    'removeUrl' => $quotationRemoveUrl(['pr_number']),
                ];
            }
            if (request()->filled('status')) {
                $quotationChips[] = [
                    'key' => 'status',
                    'label' => __('purchasing.copy.status'),
                    'value' => $quotationStatusLabels[request('status')] ?? (string) request('status'),
                    'removeUrl' => $quotationRemoveUrl(['status']),
                ];
            }
            if (request()->filled('date_from') || request()->filled('date_to')) {
                $quotationDateVal = request()->filled('date_from') && request()->filled('date_to')
                    ? request('date_from').' - '.request('date_to')
                    : (string) (request('date_from') ?: request('date_to'));
                $quotationChips[] = [
                    'key' => 'date_range',
                    'label' => __('purchasing.copy.period'),
                    'value' => $quotationDateVal,
                    'removeUrl' => $quotationRemoveUrl(['date_from', 'date_to']),
                ];
            }
            if (request()->filled('supplier_id')) {
                $selectedQuotationSupplier = $suppliers->first(fn ($s) => (string) $s->getRouteKey() === (string) request('supplier_id'));
                $quotationChips[] = [
                    'key' => 'supplier_id',
                    'label' => __('purchasing.copy.supplier'),
                    'value' => $selectedQuotationSupplier ? $selectedQuotationSupplier->name : (string) request('supplier_id'),
                    'removeUrl' => $quotationRemoveUrl(['supplier_id']),
                ];
            }
            if (request()->filled('currency')) {
                $quotationChips[] = [
                    'key' => 'currency',
                    'label' => __('purchasing.copy.currency'),
                    'value' => \App\Models\ExchangeRate::currencyLabel((string) request('currency')),
                    'removeUrl' => $quotationRemoveUrl(['currency']),
                ];
            }
        @endphp

        <x-ui.filter-bar
            id="quotationFilterForm"
            :action="$quotationResetUrl"
            :sticky="true"
            advanced-id="quotationMoreFilters"
            :advanced-count="$quotationAdvCount"
            :advanced-open="$quotationAdvCount > 0"
            :has-active-filters="count($quotationChips) > 0"
            :reset-url="$quotationResetUrl"
            :reset-label="__('purchasing.copy.reset')"
            :submit-label="__('purchasing.copy.apply_filters_926161')"
            :submit-attrs="['data-calendar-native-submit' => '']"
            class="quotation-filter"
            data-managed-submit
        >
            <x-slot:search>
                <label for="quotationPrSearch" class="tw:sr-only">{{ __('purchasing.copy.filter_by_pr_number') }}</label>
                <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                <input
                    id="quotationPrSearch"
                    type="text"
                    name="pr_number"
                    class="ui-input ui-input--sm ui-filter-bar__search-input"
                    value="{{ request('pr_number') }}"
                    placeholder="{{ __('purchasing.copy.pr_number_req') }}"
                    aria-label="{{ __('purchasing.copy.filter_by_pr_number') }}"
                />
            </x-slot:search>

            <x-slot:filters>
                <label for="quotationStatusFilter" class="tw:sr-only">{{ __('purchasing.copy.filter_by_status') }}</label>
                <select id="quotationStatusFilter" name="status" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-44" aria-label="{{ __('purchasing.copy.filter_by_status') }}">
                    <option value="">{{ __('purchasing.copy.all_statuses') }}</option>
                    <option value="submitted" {{ request('status') == 'submitted' ? 'selected' : '' }}>{{ __('purchasing.copy.submitted') }}</option>
                    <option value="all_unavailable" {{ request('status') == 'all_unavailable' ? 'selected' : '' }}>{{ __('purchasing.copy.all_unavailable') }}</option>
                    <option value="revision_requested" {{ request('status') == 'revision_requested' ? 'selected' : '' }}>{{ __('purchasing.copy.needs_revision') }}</option>
                    <option value="accepted" {{ request('status') == 'accepted' ? 'selected' : '' }}>{{ __('purchasing.copy.accepted') }}</option>
                    <option value="rejected" {{ request('status') == 'rejected' ? 'selected' : '' }}>{{ __('purchasing.copy.rejected') }}</option>
                </select>

                <div class="tw:w-full tw:min-w-0 tw:sm:w-64">
                    <x-ui.date-range-picker
                        id="quotationDateRangeControl"
                        granularity="month"
                        start-name="date_from"
                        start-id="quotationDateFrom"
                        :start-label="__('purchasing.copy.from')"
                        :start-value="request('date_from')"
                        end-name="date_to"
                        end-id="quotationDateTo"
                        :end-label="__('purchasing.copy.to')"
                        :end-value="request('date_to')"
                        error-id="quotationDateError"
                        compact
                    />
                </div>
            </x-slot:filters>

            <x-slot:advanced>
                <div>
                    <label for="quotationSupplierFilter" class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('purchasing.copy.supplier') }}</label>
                    <select id="quotationSupplierFilter" name="supplier_id" class="ui-select ui-select--sm tw:w-full" aria-label="{{ __('purchasing.copy.filter_by_supplier') }}">
                        <option value="">{{ __('purchasing.copy.all_suppliers_3a7a53') }}</option>
                        @foreach($suppliers as $supplier)
                            <option value="{{ $supplier->getRouteKey() }}" {{ request('supplier_id') === $supplier->getRouteKey() ? 'selected' : '' }}>
                                {{ $supplier->name }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="quotationCurrencyFilter" class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('purchasing.copy.currency') }}</label>
                    <select id="quotationCurrencyFilter" name="currency" class="ui-select ui-select--sm tw:w-full" aria-label="{{ __('purchasing.copy.filter_by_currency') }}">
                        <option value="">{{ __('purchasing.copy.all_curr') }}</option>
                        @foreach(\App\Models\ExchangeRate::CURRENCIES as $currency)
                            <option value="{{ $currency }}" {{ request('currency') == $currency ? 'selected' : '' }}>{{ \App\Models\ExchangeRate::currencyLabel($currency) }}</option>
                        @endforeach
                    </select>
                </div>
            </x-slot:advanced>

            <x-slot:chips>
                <x-ui.filter-chips id="quotationFilterChips" :items="$quotationChips" :clear-url="$quotationResetUrl" />
            </x-slot:chips>
        </x-ui.filter-bar>

        {{-- 3. Balanced Data Grid --}}
        @php
            $quotationInitialExtraParams = array_filter([
                'pr_number' => request('pr_number'),
                'status' => request('status'),
                'supplier_id' => request('supplier_id'),
                'currency' => request('currency'),
                'date_from' => request('date_from'),
                'date_to' => request('date_to'),
            ], static fn ($value) => $value !== null && $value !== '');
        @endphp

        <x-ui.ag-grid
            id="purchasingQuotationsGrid"
            :title="__('purchasing.copy.supplier_quotations')"
            variant="index"
            mode="paginated"
            table-key="purchasing.quotations"
            :data-url="route('purchasing.quotations.grid-data')"
            filter-bar-selector="#quotationFilterForm"
            filter-chips-selector="#quotationFilterChips"
            :columns="$gridColumns"
            :initial-rows="$gridInitialRows"
            :initial-pagination="$gridInitialPagination"
            :initial-extra-params="$quotationInitialExtraParams"
            :page-size="$gridPageSize"
            :views-endpoint="$tableViewPayload['views_endpoint']"
            :initial-view="$tableViewPayload['initial_view']"
            :saved-views="$tableViewPayload['saved_views']"
            :can-share-team-views="$tableViewPayload['can_share_team_views']"
            :empty-title="__('purchasing.copy.no_quotations_received')"
            :empty-description="__('purchasing.copy.submitted_supplier_quotations_will_appear_here')"
        />
    </div>
@endsection

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const filterForm = document.getElementById('quotationFilterForm');
            const dateFrom = document.getElementById('quotationDateFrom');
            const dateTo = document.getElementById('quotationDateTo');
            const dateRangeControl = document.getElementById('quotationDateRangeControl');
            const dateError = document.getElementById('quotationDateError');
            const countBadge = document.getElementById('quotationCountBadge');
            const gridHost = document.getElementById('purchasingQuotationsGrid');
            const countSingular = @js(__('purchasing.summary.quotations', ['count' => ':count']));

            const toggleDateError = (show) => {
                if (!dateRangeControl || !dateError) return;
                dateRangeControl.classList.toggle('is-invalid', show);
                dateRangeControl.dataset.calendarInvalid = String(show);
                const msgEl = dateError.querySelector('[data-calendar-error-message]');
                if (msgEl) {
                    msgEl.textContent = @js(__('purchasing.copy.end_month_cannot_be_before_start_month'));
                }
                dateError.classList.toggle('tw:hidden', !show);
            };

            const hasInvalidDateRange = () => Boolean(dateFrom?.value && dateTo?.value && dateTo.value < dateFrom.value);

            const validateRange = (event) => {
                if (hasInvalidDateRange()) {
                    toggleDateError(true);
                    event?.stopImmediatePropagation?.();
                    event?.preventDefault?.();
                    return false;
                }
                toggleDateError(false);
                return true;
            };

            if (filterForm) {
                filterForm.addEventListener('submit', validateRange, true);
            }
            if (dateRangeControl) {
                dateRangeControl.addEventListener('adasi:date-range-commit', () => {
                    if (!validateRange()) return;
                    filterForm?.dispatchEvent(new CustomEvent('adasi:filter-bar:change', {
                        bubbles: true,
                        detail: { reason: 'change' },
                    }));
                });
            }
            if (gridHost && countBadge) {
                gridHost.addEventListener('adasi:ag-grid:loaded', (event) => {
                    const total = event.detail?.pagination?.total;
                    if (typeof total === 'number' && Number.isFinite(total)) {
                        const parts = String(countSingular).split('|');
                        const tpl = total === 1 ? parts[0] : (parts[1] || parts[0]);
                        countBadge.textContent = tpl.replace(/^\{\d+\}|^\[[^\]]+\]/, '').replace(':count', String(total)).trim();
                    }
                });
            }
        });
    </script>
@endpush
