@extends('layouts.app')
@section('title', __('finance.closure.ga_title', ['audience' => 'Finance AP']))
@section('page-title', __('finance.drp.ga_heading'))

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header
        :title="__('finance.drp.general_affairs')"
        :description="__('finance.drp_surface.ga_help')"
        :eyebrow="__('finance.labels.finance_ap')"
    >
        <x-slot:actions>
            <x-ui.button :href="route('finance.dashboard')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('common.labels_review.dashboard') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('finance.payment-vouchers.index', ['tab' => 'claims'])" variant="outline" size="sm">
                <x-ui.icon name="receipt" size="sm" />
                <span>{{ __('navigation.payment_vouchers') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('finance.drp.supplier')" variant="outline" size="sm">
                <x-ui.icon name="wallet" size="sm" />
                <span>{{ __('finance.drp.open_supplier') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('finance.drp.paid.index')" variant="outline" size="sm">
                <x-ui.icon name="badge-check" size="sm" />
                <span>{{ __('navigation.drp_paid') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.alert tone="info" :title="__('finance.drp_surface.ga_workflow')">
        {{ __('common.final_copy.ga_workflow', ['amount' => 'Rp 0']) }}
    </x-ui.alert>

    {{-- Section 1: Eligible GA Claims Candidates --}}
    <div class="tw:grid tw:gap-3">
        @php
            $gaCandidateResetUrl = route('finance.drp.ga');
            $gaCandidateRemoveUrl = static function (array $dropKeys) use ($gaCandidateResetUrl): string {
                $query = request()->query();
                foreach ($dropKeys as $key) {
                    unset($query[$key]);
                }

                return $query === [] ? $gaCandidateResetUrl : $gaCandidateResetUrl.'?'.http_build_query($query);
            };

            $gaCandidateChips = [];
            if (request()->filled('q')) {
                $gaCandidateChips[] = [
                    'key' => 'q',
                    'label' => __('local_invoice.actions.search'),
                    'value' => (string) request('q'),
                    'removeUrl' => $gaCandidateRemoveUrl(['q']),
                ];
            }
            if (request()->filled('claim_type')) {
                $gaCandidateChips[] = [
                    'key' => 'claim_type',
                    'label' => __('ga.labels.claim_type'),
                    'value' => \App\Models\GaClaim::claimTypeLabel((string) request('claim_type')),
                    'removeUrl' => $gaCandidateRemoveUrl(['claim_type']),
                ];
            }
        @endphp

        <x-ui.filter-bar
            id="drpGaCandidateFilterForm"
            :action="$gaCandidateResetUrl"
            variant="embedded"
            :has-active-filters="count($gaCandidateChips) > 0"
            :reset-url="$gaCandidateResetUrl"
            :reset-label="__('finance.candidates.reset')"
            :submit-label="__('common.labels_review.filter')"
        >
            <x-slot:search>
                <label for="ga-candidate-search" class="tw:sr-only">{{ __('local_invoice.actions.search') }}</label>
                <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                <input
                    id="ga-candidate-search"
                    type="search"
                    name="q"
                    value="{{ request('q') }}"
                    placeholder="{{ __('finance.candidates.search_ga') }}"
                    class="ui-input ui-input--sm ui-filter-bar__search-input"
                    maxlength="100"
                    autocomplete="off"
                >
            </x-slot:search>

            <x-slot:filters>
                <label for="ga-candidate-type" class="tw:sr-only">{{ __('ga.labels.claim_type') }}</label>
                <select id="ga-candidate-type" name="claim_type" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-48">
                    <option value="">{{ __('finance.candidates.all_types') }}</option>
                    @foreach(\App\Models\GaClaim::CLAIM_TYPES as $type)
                        <option value="{{ $type }}" @selected(request('claim_type') === $type)>{{ \App\Models\GaClaim::claimTypeLabel($type) }}</option>
                    @endforeach
                </select>
            </x-slot:filters>

            <x-slot:chips>
                <x-ui.filter-chips id="drpGaCandidateChips" :items="$gaCandidateChips" :clear-url="$gaCandidateResetUrl" />
            </x-slot:chips>
        </x-ui.filter-bar>

        <x-ui.ag-grid
            id="drpGaCandidateGrid"
            :title="__('finance.candidates.create_ga')"
            :description="__('finance.candidates.ga_help')"
            variant="index"
            mode="paginated"
            :selectable="true"
            table-key="finance.drp.ga_candidates"
            :data-url="route('finance.drp.ga.candidates.grid-data')"
            filter-bar-selector="#drpGaCandidateFilterForm"
            filter-chips-selector="#drpGaCandidateChips"
            data-bulk-form-selector="#drpGaCreateForm"
            data-bulk-input-name="claim_ids[]"
            :columns="$candidateGridColumns"
            :initial-rows="$candidateGridInitialRows"
            :initial-pagination="$candidateGridInitialPagination"
            :initial-totals="$candidateGridInitialTotals"
            :page-size="$candidateGridPageSize"
            :views-endpoint="$candidateTableViewPayload['views_endpoint']"
            :initial-view="$candidateTableViewPayload['initial_view']"
            :saved-views="$candidateTableViewPayload['saved_views']"
            :can-share-team-views="$candidateTableViewPayload['can_share_team_views']"
            :empty-description="__('finance.candidates.empty_ga')"
        >
            <x-slot:bulkActions>
                <form id="drpGaCreateForm" method="POST" action="{{ route('finance.drp.ga.create') }}" class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    @csrf
                    <input
                        type="text"
                        name="notes"
                        maxlength="1000"
                        class="ui-input ui-input--sm tw:w-56"
                        aria-label="{{ __('common.final_review.batch_notes') }}"
                        placeholder="{{ __('common.final_review.batch_notes') }}"
                    >
                    <x-ui.button type="submit" variant="primary" size="sm" data-adasi-bulk-submit disabled>
                        <x-ui.icon name="plus" size="sm" />
                        <span>{{ __('finance.candidates.create_ga') }}</span>
                    </x-ui.button>
                </form>
            </x-slot:bulkActions>
        </x-ui.ag-grid>
    </div>

    {{-- Section 2: GA DRP Batches --}}
    <x-ui.ag-grid
        id="drpGaBatchGrid"
        :title="__('finance.drp.ga_list')"
        :description="__('finance.drp.ga_submissions')"
        variant="index"
        mode="paginated"
        :selectable="true"
        table-key="finance.drp.ga_batches"
        :data-url="route('finance.drp.ga.batches.grid-data')"
        :columns="$batchGridColumns"
        :initial-rows="$batchGridInitialRows"
        :initial-pagination="$batchGridInitialPagination"
        :initial-totals="$batchGridInitialTotals"
        :page-size="$batchGridPageSize"
        :views-endpoint="$batchTableViewPayload['views_endpoint']"
        :initial-view="$batchTableViewPayload['initial_view']"
        :saved-views="$batchTableViewPayload['saved_views']"
        :can-share-team-views="$batchTableViewPayload['can_share_team_views']"
        :empty-description="__('finance.drp.empty_ga_submitted')"
    >
        <x-slot:bulkActions>
            <x-ui.button
                type="button"
                variant="primary"
                size="sm"
                id="btnExportTransferClaim"
                disabled
                data-adasi-bulk-transfer-btn
                data-transfer-url="{{ route('finance.drp.export-transfer') }}"
                :title="__('finance.drp_surface.choose_claim_batch')"
            >
                <x-ui.icon name="download" size="sm" />
                <span>{{ __('exports.actions.transfer') }}</span>
            </x-ui.button>
        </x-slot:bulkActions>
    </x-ui.ag-grid>
</div>
@endsection

@push('scripts')
<script>
(() => {
    const bootDrpGa = () => {
        window.AdasiFilterBar?.bindLive?.('#drpGaCandidateFilterForm', {
            debounceMs: 250,
            fields: [
                { key: 'q', label: @json(__('local_invoice.actions.search')), selector: '#ga-candidate-search', type: 'search' },
                { key: 'claim_type', label: @json(__('ga.labels.claim_type')), selector: '#ga-candidate-type', type: 'select' },
            ],
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootDrpGa, { once: true });
    } else {
        bootDrpGa();
    }
})();
</script>
@endpush
