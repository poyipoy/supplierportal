@extends('layouts.app')

@section('title', __('purchasing.copy.material_requisition_list_adasi_portal'))
@section('page-title', __('purchasing.copy.purchase_requisitions'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('purchasing.copy.purchase_requisitions')" />

    {{-- Grid-First Workspace: the grid command bar carries New, search and export; the Status filter
         cell and the period scope chip replace the former filter bar. --}}
    <x-ui.ag-grid
        drill-action="detail"
        id="prGrid"
        variant="index"
        table-key="purchasing.purchase_requisitions"
        :title="__('purchasing.copy.purchase_requisitions')"
        :data-url="route('purchasing.requisitions.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :scope-chips="$scopeChips"
        command-bar
        searchable
        :search-placeholder="__('exports.advanced.filters.placeholders.pr_search')"
        :search-label="__('purchasing.copy.search')"
    >
        <x-slot:create>
            <x-ui.grid-command create :href="\App\Support\PurchasingNavigation::toRoute('purchasing.requisitions.create')" :aria-label="__('purchasing.copy.new_requisition_command')" />
        </x-slot:create>
        <x-slot:export>
            <x-export.grid-menu export-key="purchasing.pr" />
        </x-slot:export>
        <x-slot:help>{{ __('purchasing.copy.create_filter_and_monitor_material_requisitions_across_active_procurement_periods') }}</x-slot:help>
    </x-ui.ag-grid>

    {{-- Rendered outside the grid section so grid shortcuts never fire from inside the dialogs. --}}
    <x-export.advanced-modal
        export-key="purchasing.pr"
        :action="route('purchasing.export.requisitions')"
        :periods="$periods"
        triggers="external"
        grid-source="#prGrid"
        :grid-map="['status' => 'status']"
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
