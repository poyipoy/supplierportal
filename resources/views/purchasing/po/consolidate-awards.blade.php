@extends('layouts.app')
@section('title', __('purchasing.copy.consolidate_selected_items_adasi_portal'))
@section('page-title', __('purchasing.copy.consolidate_selected_items'))
@section('content')
<div class="tw:grid tw:gap-4">
    <x-ui.page-header :title="__('purchasing.copy.consolidate_selected_items')" :eyebrow="__('purchasing.copy.purchasing')"
        :description="__('purchasing.copy.select_previously_chosen_item_offers_from_one_supplier_and_currency_to_combine_into_a_purchase_order')">
        <x-slot:actions>
            <x-ui.button :href="route('purchasing.purchase-orders.index')" variant="outline">{{ __('purchasing.copy.purchase_orders') }}</x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>
    @php
        $consolidateResetUrl = route('purchasing.purchase-orders.consolidate-awards');
        $consolidateRemoveUrl = static function (array $dropKeys) use ($consolidateResetUrl): string {
            $query = request()->query();
            foreach ($dropKeys as $key) {
                unset($query[$key]);
            }

            return $query === [] ? $consolidateResetUrl : $consolidateResetUrl.'?'.http_build_query($query);
        };

        $consolidateChips = [];
        if (request()->filled('search')) {
            $consolidateChips[] = [
                'key' => 'search',
                'label' => __('purchasing.copy.search'),
                'value' => (string) request('search'),
                'removeUrl' => $consolidateRemoveUrl(['search']),
            ];
        }
        if (request()->filled('supplier_id')) {
            $selectedConsSupplier = $suppliers->firstWhere('hash', request('supplier_id'));
            $consolidateChips[] = [
                'key' => 'supplier_id',
                'label' => __('purchasing.copy.supplier'),
                'value' => $selectedConsSupplier ? $selectedConsSupplier->name : (string) request('supplier_id'),
                'removeUrl' => $consolidateRemoveUrl(['supplier_id']),
            ];
        }
        if (request()->filled('currency')) {
            $consolidateChips[] = [
                'key' => 'currency',
                'label' => __('purchasing.copy.currency'),
                'value' => \App\Models\ExchangeRate::currencyLabel((string) request('currency')),
                'removeUrl' => $consolidateRemoveUrl(['currency']),
            ];
        }
        $firstAwardPort = $awards->first()?->purchaseRequisition?->port_of_discharge;
        $defaultConsolidationPort = old('port_of_discharge', $firstAwardPort ?: (\App\Support\Procurement\LogisticsTerms::ports()[0] ?? 'TANJUNG_PRIOK'));
    @endphp

    <x-ui.filter-bar
        id="consolidateAwardsFilterForm"
        :action="$consolidateResetUrl"
        :has-active-filters="count($consolidateChips) > 0"
        :reset-url="$consolidateResetUrl"
        :reset-label="__('purchasing.copy.reset')"
        :submit-label="__('purchasing.copy.filter')"
    >
        <x-slot:search>
            <label for="consolidateSearchInput" class="tw:sr-only">{{ __('purchasing.copy.search_pr_or_material') }}</label>
            <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
            <input
                id="consolidateSearchInput"
                type="search"
                name="search"
                class="ui-input ui-input--sm ui-filter-bar__search-input"
                value="{{ request('search') }}"
                placeholder="{{ __('purchasing.copy.search_pr_or_material') }}"
                aria-label="{{ __('purchasing.copy.search_pr_or_material') }}"
            >
        </x-slot:search>

        <x-slot:filters>
            <label for="consolidateSupplierFilter" class="tw:sr-only">{{ __('purchasing.copy.supplier') }}</label>
            <select id="consolidateSupplierFilter" name="supplier_id" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-56" aria-label="{{ __('purchasing.copy.supplier') }}">
                <option value="">{{ __('purchasing.copy.all_suppliers') }}</option>
                @foreach($suppliers as $supplier)
                    <option value="{{ $supplier->hash }}" @selected(request('supplier_id') === $supplier->hash)>{{ $supplier->name }}</option>
                @endforeach
            </select>

            <label for="consolidateCurrencyFilter" class="tw:sr-only">{{ __('purchasing.copy.currency') }}</label>
            <select id="consolidateCurrencyFilter" name="currency" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-36" aria-label="{{ __('purchasing.copy.currency') }}">
                <option value="">{{ __('purchasing.copy.all_currencies') }}</option>
                @foreach(\App\Models\ExchangeRate::CURRENCIES as $currency)
                    <option value="{{ $currency }}" @selected(request('currency') === $currency)>{{ \App\Models\ExchangeRate::currencyLabel($currency) }}</option>
                @endforeach
            </select>
        </x-slot:filters>

        <x-slot:chips>
            <x-ui.filter-chips id="consolidateAwardsFilterChips" :items="$consolidateChips" :clear-url="$consolidateResetUrl" />
        </x-slot:chips>
    </x-ui.filter-bar>

    @unless($poGenerationEnabled)
        <x-ui.alert tone="warning">{{ __('procurement.po_generation.disabled_notice') }}</x-ui.alert>
    @endunless
    @error('award_ids')<x-ui.alert tone="error">{{ $message }}</x-ui.alert>@enderror
    {{-- Q1 pre-warning only; the server guard is authoritative. --}}
    <x-ui.alert id="mixedLogisticsWarning" tone="warning" class="tw:hidden" role="status">{{ __('procurement.logistics.mixed_selection_warning') }}</x-ui.alert>

    <x-ui.ag-grid
        id="consolidateAwardsGrid"
        :title="__('purchasing.copy.consolidate_selected_items')"
        :description="__('purchasing.copy.only_checked_items_on_this_page_will_be_included')"
        variant="index"
        mode="paginated"
        :selectable="true"
        table-key="purchasing.po.consolidate_awards"
        :data-url="route('purchasing.purchase-orders.consolidate-awards.grid-data')"
        filter-bar-selector="#consolidateAwardsFilterForm"
        filter-chips-selector="#consolidateAwardsFilterChips"
        :columns="$gridColumns"
        :initial-rows="$gridInitialRows"
        :initial-pagination="$gridInitialPagination"
        :initial-totals="$gridInitialTotals"
        :page-size="$gridPageSize"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :empty-description="__('purchasing.copy.no_eligible_selected_offers_match_these_filters')"
    >
        <x-slot:bulkActions>
            <span
                class="tw:hidden tw:inline-flex tw:items-center tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface tw:px-2 tw:py-0.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface ui-tabular-nums"
                data-consolidate-selected-weight
                hidden
            ></span>
        </x-slot:bulkActions>
    </x-ui.ag-grid>

    <x-ui.card>
        <form id="awardConsolidationForm" method="POST" action="{{ route('purchasing.purchase-orders.consolidate-awards.store') }}">
            @csrf
            <div class="tw:mb-3 tw:max-w-xs">
                <x-ui.date-picker
                    id="consolidationArrival"
                    name="estimated_arrival"
                    :label="__('purchasing.copy.estimated_arrival_944622')"
                    :value="old('estimated_arrival', \App\Support\BusinessTime::today()->addDays(14)->toDateString())"
                    required
                />
            </div>
            <div class="tw:mb-3">
                <label for="consolidationNotes" class="ui-label">{{ __('purchasing.copy.notes') }}</label>
                <textarea id="consolidationNotes" name="notes" class="ui-textarea" maxlength="5000">{{ old('notes') }}</textarea>
            </div>
            <div class="tw:mb-3 tw:p-3 tw:border tw:border-outline-variant tw:rounded-ui-sm tw:bg-surface-container-low">
                <div class="tw:mb-2 tw:max-w-sm">
                    <label for="consolidationPortOfDischarge" class="ui-label tw:font-semibold">
                        {{ __('purchasing.copy.confirm_port_of_discharge_label') }} <span class="tw:text-error">*</span>
                    </label>
                    <select name="port_of_discharge" id="consolidationPortOfDischarge" class="ui-select ui-select--sm @error('port_of_discharge') is-invalid @enderror" required>
                        @foreach(\App\Support\Procurement\LogisticsTerms::ports() as $portCode)
                            <option value="{{ $portCode }}" {{ $defaultConsolidationPort === $portCode ? 'selected' : '' }}>
                                {{ \App\Support\Procurement\LogisticsTerms::portLabel($portCode) }}
                            </option>
                        @endforeach
                    </select>
                    @error('port_of_discharge')<div class="ui-field-error">{{ $message }}</div>@enderror
                </div>
                <div class="ui-check-group">
                    <input
                        type="checkbox"
                        name="confirm_port_of_discharge"
                        id="consolidationConfirmPort"
                        value="1"
                        class="ui-check @error('confirm_port_of_discharge') is-invalid @enderror"
                        {{ old('confirm_port_of_discharge') ? 'checked' : '' }}
                        required
                    >
                    <label for="consolidationConfirmPort" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:cursor-pointer">
                        {{ __('purchasing.copy.confirm_port_of_discharge_checkbox') }}
                    </label>
                    @error('confirm_port_of_discharge')<div class="ui-field-error tw:block">{{ $message }}</div>@enderror
                </div>
            </div>
            <x-ui.button
                id="createConsolidatedPo"
                type="submit"
                data-no-auto-spinner
                data-always-disabled="{{ $poGenerationEnabled ? 'false' : 'true' }}"
                :disabled="! $poGenerationEnabled"
            >
                <span id="consolidationSpinner" class="ui-spinner" hidden aria-hidden="true"></span>
                <span>{{ __('purchasing.copy.create_consolidated_po') }}</span>
            </x-ui.button>
        </form>
    </x-ui.card>
</div>
@endsection

@push('scripts')
<script>
(() => {
    const orderQtyEnabled = @json((bool) $orderQtyEnabled);
    const weightTemplate = @json(__('table.selection.selected_weight'));
    const emptySelectMsg = @json(__('table.selection.select_at_least_one'));
    const orderQtyState = new Map();

    const bootConsolidateAwards = () => {
        window.AdasiFilterBar?.bindLive?.('#consolidateAwardsFilterForm', {
            debounceMs: 250,
            fields: [
                { key: 'search', label: @json(__('purchasing.copy.search')), selector: '#consolidateSearchInput', type: 'search' },
                { key: 'supplier_id', label: @json(__('purchasing.copy.supplier')), selector: '#consolidateSupplierFilter', type: 'select' },
                { key: 'currency', label: @json(__('purchasing.copy.currency')), selector: '#consolidateCurrencyFilter', type: 'select' },
            ],
        });

        const gridEl = document.getElementById('consolidateAwardsGrid');
        const formEl = document.getElementById('awardConsolidationForm');
        const warningEl = document.getElementById('mixedLogisticsWarning');
        const weightBadge = gridEl?.querySelector('[data-consolidate-selected-weight]');
        const submitBtn = document.getElementById('createConsolidatedPo');
        const spinnerEl = document.getElementById('consolidationSpinner');
        if (!gridEl || !formEl) return;

        gridEl.addEventListener('adasi:ag-grid:order-qty-change', (event) => {
            const detail = event.detail || {};
            if (detail.prItemId) {
                orderQtyState.set(String(detail.prItemId), {
                    orderQty: detail.orderQty,
                    acceptSpec: Boolean(detail.acceptSpec),
                    specDifferent: Boolean(detail.specDifferent),
                });
            }
        });

        gridEl.addEventListener('adasi:ag-grid:selection-change', (event) => {
            const detail = event.detail || {};
            const rows = Array.isArray(detail.selectedRows) ? detail.selectedRows : [];
            if (warningEl) {
                const logisticsSet = new Set(rows.map((r) => String(r?.meta?.logistics || '')).filter(Boolean));
                warningEl.classList.toggle('tw:hidden', logisticsSet.size <= 1);
            }
            if (weightBadge) {
                const rawWeight = detail.selectedWeightRaw;
                if (rows.length > 0 && rawWeight) {
                    const cleanWeight = rawWeight.replace(/\.?0+$/, '');
                    weightBadge.textContent = weightTemplate.replace(':weight', cleanWeight);
                    weightBadge.hidden = false;
                    weightBadge.classList.remove('tw:hidden');
                } else {
                    weightBadge.textContent = '';
                    weightBadge.hidden = true;
                    weightBadge.classList.add('tw:hidden');
                }
            }
        });

        const wireForm = (controller) => {
            if (!controller || formEl.dataset.bulkFormBound === '1') return;
            formEl.dataset.bulkFormBound = '1';
            window.AdasiAgBulk?.bindBulkFormSubmission?.({
                gridEl,
                controller,
                formEl,
                inputName: 'award_ids[]',
                submitBtnEl: submitBtn,
                emptyMessage: emptySelectMsg,
                extraHiddenBuilder: (selectedRows, appendHidden) => {
                    if (!orderQtyEnabled) return;
                    for (const row of selectedRows) {
                        const meta = row?.meta || {};
                        const prItemId = meta.pr_item_id;
                        if (!prItemId) continue;
                        const saved = orderQtyState.get(String(prItemId));
                        const qtyVal = saved?.orderQty ?? meta.order_qty_default;
                        if (qtyVal !== undefined && qtyVal !== null && String(qtyVal).trim() !== '') {
                            appendHidden(`order_qty[${prItemId}]`, String(qtyVal));
                        }
                        if (meta.spec_different) {
                            const accepted = saved ? Boolean(saved.acceptSpec) : Boolean(meta.spec_accepted_default);
                            appendHidden(`accept_spec[${prItemId}]`, '0');
                            if (accepted) appendHidden(`accept_spec[${prItemId}]`, '1');
                        }
                    }
                },
                onBeforeSubmit: () => {
                    if (spinnerEl) spinnerEl.hidden = false;
                },
            });
        };

        const existing = window.AdasiAgGrid?.get?.('consolidateAwardsGrid');
        if (existing) {
            wireForm(existing);
        } else {
            gridEl.addEventListener('adasi:ag-grid:ready', (event) => wireForm(event.detail?.controller), { once: true });
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootConsolidateAwards, { once: true });
    } else {
        bootConsolidateAwards();
    }
})();
</script>
@endpush
