@extends('layouts.app')
@section('title', __('finance.closure.ga_title', ['audience' => 'Finance AP']))
@section('page-title', __('finance.drp.ga_heading'))

@section('content')
<div class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:gap-6 tw:min-w-0">
    <x-ui.grid-page-title :title="__('finance.drp.general_affairs')" />

    <x-ui.alert tone="info" :title="__('finance.drp_surface.ga_workflow')">
        {{ __('common.final_copy.ga_workflow', ['amount' => 'Rp 0']) }}
    </x-ui.alert>

    {{-- Section 1: Eligible GA Claims Candidates --}}
    <div class="tw:grid tw:gap-3">
        @php
            $gaCandidateInitialFilters = filled($filters['claim_type'] ?? null)
                ? ['claim_type' => ['op' => 'eq', 'val' => (string) $filters['claim_type']]]
                : [];
        @endphp

        <x-ui.ag-grid
            id="drpGaCandidateGrid"
            :title="__('finance.candidates.create_ga')"
            variant="index"
            mode="records"
            :selectable="true"
            table-key="finance.drp.ga_candidates"
            drill-action="detail"
            :data-url="route('finance.drp.ga.candidates.grid-data')"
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
            :initial-search="(string) ($filters['q'] ?? '')"
            :initial-filters="$gaCandidateInitialFilters"
            command-bar
            searchable
            search-name="q"
            :search-placeholder="__('finance.candidates.search_ga')"
            :search-label="__('finance.candidates.search_ga_label')"
        >
            <x-slot:references>
                <x-ui.grid-command-item icon="layout-dashboard" :href="route('finance.dashboard')">
                    {{ __('common.labels_review.dashboard') }}
                </x-ui.grid-command-item>
                <x-ui.grid-command-item icon="receipt" :href="route('finance.payment-vouchers.index', ['tab' => 'claims'])">
                    {{ __('navigation.payment_vouchers') }}
                </x-ui.grid-command-item>
                <x-ui.grid-command-item icon="wallet" :href="route('finance.drp.supplier')">
                    {{ __('navigation.drp_supplier') }}
                </x-ui.grid-command-item>
                <x-ui.grid-command-item icon="badge-check" :href="route('finance.drp.paid.index')">
                    {{ __('navigation.drp_paid') }}
                </x-ui.grid-command-item>
            </x-slot:references>
            <x-slot:help>{{ __('finance.drp_surface.ga_help') }} {{ __('finance.candidates.ga_help') }}</x-slot:help>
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
        variant="index"
        mode="records"
        :selectable="true"
        table-key="finance.drp.ga_batches"
        drill-action="detail"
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
        command-bar
    >
        <x-slot:help>{{ __('finance.drp.ga_submissions') }}</x-slot:help>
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
