@extends('layouts.app')

@section('title', __('purchasing.copy.material_requisition_list_adasi_portal'))
@section('page-title', __('purchasing.copy.purchase_requisitions'))

@section('content')
<div class="tw:grid tw:gap-4">
    {{-- 1. Compact Page Header --}}
    <x-ui.page-header
        :title="__('purchasing.copy.purchase_requisition')"
        :eyebrow="__('purchasing.copy.purchasing')"
        :description="__('purchasing.copy.create_filter_and_monitor_material_requisitions_across_active_procurement_periods')"
    >
        <x-slot:actions>
            <x-export.advanced-modal
                export-key="purchasing.pr"
                :action="route('purchasing.export.requisitions')"
                :periods="$periods"
                :filter-selectors="[
                    'search' => '#filter_pr_search',
                    'period_id' => '#period_id',
                    'status' => '#status',
                ]"
                trigger-id="exportRequisitionsBtn"
            />
            <x-ui.button :href="\App\Support\PurchasingNavigation::toRoute('purchasing.requisitions.create')" size="sm">
                <x-ui.icon name="plus-circle" size="sm" />
                <span>{{ __('purchasing.copy.create_requisition') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    {{-- 2. Operational Filter Bar (Single Search Input) --}}
    <x-ui.filter-bar
        id="prFilterBar"
        mode="live"
        :sticky="true"
        reset-id="resetFilter"
        :reset-label="__('purchasing.copy.reset')"
    >
        <x-slot:search>
            <label for="filter_pr_search" class="tw:sr-only">{{ __('purchasing.copy.search') }}</label>
            <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
            <input
                type="search"
                id="filter_pr_search"
                name="search"
                class="ui-input ui-input--sm ui-filter-bar__search-input"
                placeholder="{{ __('exports.advanced.filters.placeholders.pr_search') }}"
                autocomplete="off"
                aria-label="{{ __('purchasing.copy.search') }}"
                value="{{ request('search') }}"
            >
        </x-slot:search>

        <x-slot:filters>
            <label for="period_id" class="tw:sr-only">{{ __('purchasing.copy.filter_by_period') }}</label>
            <select name="period_id" id="period_id" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-52" aria-label="{{ __('purchasing.copy.filter_by_period') }}">
                <option value="">{{ __('purchasing.copy.all_periods') }}</option>
                @foreach($periods as $period)
                    <option value="{{ $period->id }}" @selected((string) request('period_id') === (string) $period->id)>{{ $period->display_label }}</option>
                @endforeach
            </select>

            <label for="status" class="tw:sr-only">{{ __('purchasing.copy.filter_by_status') }}</label>
            <select name="status" id="status" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-44" aria-label="{{ __('purchasing.copy.filter_by_status') }}">
                <option value="">{{ __('purchasing.copy.all_statuses') }}</option>
                <option value="draft" @selected(request('status') === 'draft')>{{ __('purchasing.copy.draft') }}</option>
                <option value="submitted" @selected(request('status') === 'submitted')>{{ __('purchasing.copy.submitted') }}</option>
                <option value="rejected" @selected(request('status') === 'rejected')>{{ __('purchasing.copy.rejected') }}</option>
                <option value="bidding" @selected(request('status') === 'bidding')>{{ __('purchasing.copy.bidding') }}</option>
                <option value="completed" @selected(request('status') === 'completed')>{{ __('purchasing.copy.completed') }}</option>
                <option value="cancelled" @selected(request('status') === 'cancelled')>{{ __('status.pr.cancelled') }}</option>
            </select>
        </x-slot:filters>

        <x-slot:chips>
            <x-ui.filter-chips id="filterChips" />
        </x-slot:chips>
    </x-ui.filter-bar>

    {{-- 3. ADASI AG Grid --}}
    <x-ui.ag-grid
        id="prGrid"
        variant="index"
        mode="paginated"
        table-key="purchasing.purchase_requisitions"
        :aria-label="__('purchasing.copy.purchase_requisitions')"
        :data-url="route('purchasing.requisitions.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        filter-bar-selector="#prFilterBar"
        filter-chips-selector="#filterChips"
    />

    {{-- 4. Accessible PR Items Preview Slide-Over Drawer --}}
    <dialog
        id="prItemsPreviewDrawer"
        class="ui-pr-preview-dialog"
        data-pr-items-preview-drawer
        data-pr-preview-grid-id="prGrid"
        aria-labelledby="prItemsPreviewTitle"
        aria-busy="false"
    >
        <header class="ui-pr-preview-dialog__header">
            <div class="tw:min-w-0 tw:flex-1">
                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <h2 id="prItemsPreviewTitle" class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface" data-pr-preview-title>
                        {{ __('table.pr_preview.title') }}
                    </h2>
                    <div class="tw:hidden" data-pr-preview-status hidden></div>
                </div>
                <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant tw:hidden" data-pr-preview-subtitle hidden></p>
            </div>
            <x-ui.icon-button
                icon="x"
                variant="ghost"
                size="sm"
                :label="__('table.toolbar.close')"
                data-pr-preview-close
            />
        </header>

        <div class="ui-pr-preview-dialog__summary tw:hidden" data-pr-preview-summary hidden></div>

        <div class="ui-pr-preview-dialog__body">
            <div class="tw:hidden tw:flex tw:items-center tw:gap-2 tw:py-8 tw:justify-center tw:text-ui-xs tw:text-on-surface-variant" role="status" data-pr-preview-loading hidden>
                <span class="tw:inline-block tw:h-4 tw:w-4 tw:animate-spin tw:rounded-full tw:border-2 tw:border-outline-strong tw:border-t-primary" aria-hidden="true"></span>
                <span>{{ __('table.pr_preview.loading') }}</span>
            </div>

            <div class="tw:hidden tw:rounded-ui-md tw:border tw:border-error/40 tw:bg-error-container tw:px-3.5 tw:py-3 tw:text-error-container-foreground" role="alert" data-pr-preview-error hidden>
                <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
                    <div class="tw:min-w-0">
                        <p class="tw:m-0 tw:text-ui-xs tw:font-bold">{{ __('table.pr_preview.error_title') }}</p>
                        <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs" data-pr-preview-error-message>{{ __('table.pr_preview.error_message') }}</p>
                    </div>
                    <button type="button" class="ui-data-action ui-data-action--danger ui-motion ui-focus-ring" data-pr-preview-retry>
                        <x-ui.icon name="refresh-cw" size="xs" aria-hidden="true" />
                        <span>{{ __('table.toolbar.retry') }}</span>
                    </button>
                </div>
            </div>

            <div class="tw:hidden tw:flex tw:flex-col tw:items-center tw:justify-center tw:gap-1.5 tw:py-10 tw:text-center" data-pr-preview-empty hidden>
                <x-ui.icon name="inbox" size="lg" class="tw:text-on-surface-variant" aria-hidden="true" />
                <p class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ __('table.pr_preview.empty_title') }}</p>
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('table.pr_preview.empty_description') }}</p>
            </div>

            <div class="tw:hidden" data-pr-preview-content hidden></div>
        </div>

        <footer class="ui-pr-preview-dialog__footer">
            <a
                href="#"
                class="ui-data-action ui-data-action--primary ui-motion ui-focus-ring tw:hidden"
                data-pr-preview-detail-link
                hidden
            >
                <x-ui.icon name="external-link" size="xs" aria-hidden="true" />
                <span>{{ __('table.pr_preview.open_detail') }}</span>
            </a>
            <button
                type="button"
                class="ui-data-action ui-motion ui-focus-ring tw:ms-auto"
                data-pr-preview-close
            >
                <span>{{ __('table.toolbar.close') }}</span>
            </button>
        </footer>
    </dialog>
</div>
@endsection

@push('scripts')
<script>
(() => {
    const bootPurchasingPrFilterChips = () => {
        if (typeof window.AdasiFilterBar?.bindLive !== 'function') return;

        window.AdasiFilterBar.bindLive('#prFilterBar', {
            fields: [
                { key: 'search', label: @json(__('purchasing.copy.search')), selector: '#filter_pr_search', type: 'search' },
                { key: 'period_id', label: @json(__('purchasing.copy.period')), selector: '#period_id', type: 'select' },
                { key: 'status', label: @json(__('purchasing.copy.status')), selector: '#status', type: 'select' },
            ],
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootPurchasingPrFilterChips, { once: true });
    } else {
        bootPurchasingPrFilterChips();
    }
})();
</script>
@endpush
