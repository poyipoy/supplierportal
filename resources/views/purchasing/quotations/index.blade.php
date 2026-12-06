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

        {{-- 3. Balanced Data Table --}}
        <x-ui.data-table density="compact">
            <div id="quotationTableContainer">
                <table class="ui-table ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-sm tw:w-full">
                    <thead>
                        <tr>
                            <th scope="col" style="width: 40px;" class="tw:text-center">{{ __('purchasing.copy.no') }}</th>
                            <th scope="col">{{ __('purchasing.copy.supplier') }}</th>
                            <th scope="col">{{ __('purchasing.copy.pr_no') }}</th>
                            <th scope="col">{{ __('purchasing.copy.period') }}</th>
                            <th scope="col" class="tw:text-center">{{ __('purchasing.copy.currency') }}</th>
                            <th scope="col" class="tw:text-center">{{ __('purchasing.copy.items') }}</th>
                            <th scope="col" class="tw:text-center">{{ __('purchasing.copy.status') }}</th>
                            <th scope="col">{{ __('purchasing.copy.date_submitted') }}</th>
                            <th scope="col">
                                {{ __('purchasing.copy.valid_until') }}
                                <x-ui.icon name="info" tabindex="0" class="tw:ms-1 tw:text-on-surface-variant focus:tw:outline-hidden" data-ui-tooltip="{{ __('purchasing.copy.expired_quotations_cannot_be_used_to_create_a_po_until_the_supplier_submits_a_revision') }}" />
                            </th>
                            <th scope="col" class="tw:text-end" style="min-width: 96px;">{{ __('common.table.action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($quotations as $i => $q)
                            <tr>
                                <td class="tw:text-center tw:text-on-surface-variant">{{ $quotations->firstItem() + $i }}</td>
                                <td>
                                    <div class="tw:flex tw:items-center tw:gap-2">
                                        <x-ui.icon name="building" size="sm" class="tw:text-primary tw:shrink-0" />
                                        <span class="tw:font-bold tw:text-on-surface">{{ $q->supplier->name }}</span>
                                    </div>
                                </td>
                                <td>
                                    <span class="tw:font-bold tw:text-primary">{{ $q->purchaseRequisition->pr_number ?? '-' }}</span>
                                </td>
                                <td>{{ $q->purchaseRequisition->period->display_label ?? $q->purchaseRequisition->period->name ?? '-' }}</td>
                                <td class="tw:text-center"><span class="ui-status-chip ui-status-chip--neutral">{{ $q->currency }}</span></td>
                                <td class="tw:text-center tw:font-semibold">{{ $regionalFormatter->number((string) $q->items->count(), 'plain') }}</td>
                                <td class="tw:text-center">
                                    <x-status-badge type="quotation" :status="$q->status" />
                                </td>
                                <td class="tw:text-on-surface-variant">{{ $q->submitted_at ? $regionalFormatter->timestamp($q->submitted_at, 'datetime_comma') : '-' }}</td>
                                <td>
                                    @php
                                        $validityMeta = \App\Support\StatusHelper::quotationValidityMeta($q->validity_period, $q->status);
                                    @endphp
                                    @if($q->validity_period)
                                        <div class="tw:font-semibold tw:text-on-surface">{{ $regionalFormatter->date($q->validity_period, 'human') }}</div>
                                        {!! \App\Support\StatusHelper::badgeWithTooltip($validityMeta['class'], $validityMeta['label'], $validityMeta['description']) !!}
                                    @else
                                        {!! \App\Support\StatusHelper::badgeWithTooltip($validityMeta['class'], $validityMeta['label'], $validityMeta['description']) !!}
                                    @endif
                                </td>
                                <td class="tw:text-end">
                                    <x-ui.row-action
                                        :href="\App\Support\PurchasingNavigation::toRoute('purchasing.quotations.show', $q)"
                                        :context="$q->purchaseRequisition->pr_number ?? $q->supplier->name"
                                    />
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="10" class="tw:text-center tw:py-4">
                                    <x-ui.empty-state icon="inbox" :title="__('purchasing.copy.no_quotations_received')" :description="__('purchasing.copy.submitted_supplier_quotations_will_appear_here')" />
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <x-slot:pagination>
                <div class="tw:w-full" id="quotationPaginationContainer">
                    {{ $quotations->onEachSide(1)->links('pagination::bootstrap-5') }}
                </div>
            </x-slot:pagination>
        </x-ui.data-table>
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
            const exportButton = document.getElementById('exportQuotationsBtn');
            const textFilters = filterForm.querySelectorAll('input[type="text"]');
            const instantFilters = filterForm.querySelectorAll('select');
            let filterTimer;
            let filterRequest;

            const toggleDateError = (show) => {
                dateRangeControl.classList.toggle('is-invalid', show);
                dateRangeControl.dataset.calendarInvalid = String(show);
                dateError.querySelector('[data-calendar-error-message]').textContent = @json(__('purchasing.copy.end_month_cannot_be_before_start_month'));
                dateError.classList.toggle('tw:hidden', !show);
            };

            const hasInvalidDateRange = () => dateFrom.value && dateTo.value && dateTo.value < dateFrom.value;

            const buildFilterUrl = () => {
                const url = new URL(filterForm.action, window.location.origin);
                const formData = new FormData(filterForm);

                formData.forEach((value, key) => {
                    const normalized = String(value).trim();
                    if (normalized !== '') {
                        url.searchParams.set(key, normalized);
                    }
                });

                return url;
            };

            const updateExportUrl = () => {};

            const captureTextCursor = () => {
                const element = document.activeElement;
                if (!element || !filterForm.contains(element) || element.tagName !== 'INPUT' || element.type !== 'text') {
                    return null;
                }

                return {
                    name: element.name,
                    value: element.value,
                    start: element.selectionStart,
                    end: element.selectionEnd,
                };
            };

            const restoreTextCursor = (cursor) => {
                if (!cursor) return;

                const input = Array.from(filterForm.querySelectorAll('input[type="text"]'))
                    .find((element) => element.name === cursor.name);

                if (!input || input.value !== cursor.value) return;

                input.focus({ preventScroll: true });
                if (typeof input.setSelectionRange === 'function') {
                    input.setSelectionRange(cursor.start, cursor.end);
                }
            };

            const replaceFromResponse = (documentFragment) => {
                ['quotationCountBadge', 'quotationFilterChips', 'quotationTableContainer', 'quotationPaginationContainer'].forEach((id) => {
                    const current = document.getElementById(id);
                    const incoming = documentFragment.getElementById(id);
                    if (current && incoming) {
                        current.replaceWith(incoming);
                    }
                });
                window.initAdasiTooltips?.(document.getElementById('quotationTableContainer'));
            };

            const submitFilters = async (targetUrl = null, preserveCursor = true) => {
                if (hasInvalidDateRange()) {
                    toggleDateError(true);
                    return;
                }

                toggleDateError(false);
                const url = targetUrl || buildFilterUrl();
                updateExportUrl(url);
                const cursor = preserveCursor ? captureTextCursor() : null;

                if (filterRequest) {
                    filterRequest.abort();
                }

                const currentRequest = new AbortController();
                filterRequest = currentRequest;
                filterForm.setAttribute('aria-busy', 'true');
                const initialTableContainer = document.getElementById('quotationTableContainer');
                window.AdasiLoader?.setTableBusy?.(initialTableContainer, true);

                try {
                    const response = await fetch(url, {
                        headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        signal: currentRequest.signal,
                    });

                    if (!response.ok) {
                        throw new Error(@json(__('purchasing.copy.failed_to_load_quotation_data')));
                    }

                    const html = await response.text();
                    const nextDocument = new DOMParser().parseFromString(html, 'text/html');
                    replaceFromResponse(nextDocument);
                    window.history.replaceState({}, '', url);
                    restoreTextCursor(cursor);
                } catch (error) {
                    if (error.name !== 'AbortError') {
                        window.location.href = url.toString();
                    }
                } finally {
                    if (filterRequest === currentRequest) {
                        const activeTableContainer = document.getElementById('quotationTableContainer');
                        window.AdasiLoader?.setTableBusy?.(activeTableContainer || initialTableContainer, false);
                        filterForm.removeAttribute('aria-busy');
                    }
                }
            };

            textFilters.forEach((input) => {
                input.addEventListener('input', () => {
                    clearTimeout(filterTimer);
                    filterTimer = setTimeout(() => submitFilters(), 500);
                });
            });

            instantFilters.forEach((input) => {
                input.addEventListener('change', () => {
                    clearTimeout(filterTimer);
                    submitFilters();
                });
            });

            dateRangeControl.addEventListener('adasi:date-range-commit', () => {
                clearTimeout(filterTimer);
                submitFilters();
            });

            [dateFrom, dateTo].forEach((input) => {
                input.addEventListener('change', () => {
                    if (dateRangeControl.dataset.calendarEnhanced === 'true') return;
                    clearTimeout(filterTimer);
                    submitFilters();
                });
            });

            filterForm.addEventListener('submit', (event) => {
                event.preventDefault();
                clearTimeout(filterTimer);

                if (hasInvalidDateRange()) {
                    toggleDateError(true);
                    return;
                }

                toggleDateError(false);
                submitFilters();
            });

            document.addEventListener('click', (event) => {
                const target = event.target instanceof Element ? event.target : event.target.parentElement;
                const link = target?.closest('#quotationPaginationContainer a.page-link');
                if (!link || link.closest('.disabled')) return;

                event.preventDefault();
                // Projected page links carry the query inside favoriteContext; fetch the internal list URL.
                const href = window.AdasiPortalLinks?.toInternal?.(link.href) || link.href;
                submitFilters(new URL(href, window.location.origin), false);
            });
        });
    </script>
@endpush
