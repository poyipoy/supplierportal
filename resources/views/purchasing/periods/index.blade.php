@extends('layouts.app')
@section('title', __('purchasing.titles.periods', []))
@section('page-title', __('purchasing.titles.periods_page', []))

@section('content')
    <div class="tw:grid tw:gap-4">
        {{-- 1. Page Title --}}
        <x-ui.grid-page-title :title="__('purchasing.copy.quotation_periods')" />

        {{-- 2. Periods AG Grid --}}
        <x-ui.ag-grid
            id="periodsTable"
            variant="index"
            table-key="purchasing.periods"
            :title="__('purchasing.copy.quotation_periods')"
            :data-url="route('purchasing.periods.grid-data')"
            :inline-edit-url="\App\Support\PortalPath::routePath('purchasing.periods.inline-update', [], request())"
            :views-endpoint="$tableViewPayload['views_endpoint']"
            :initial-view="$tableViewPayload['initial_view']"
            :saved-views="$tableViewPayload['saved_views']"
            :can-share-team-views="$tableViewPayload['can_share_team_views']"
            :columns="$gridColumns"
            :page-size="$pageSize"
            command-bar
            searchable
            search-name="search"
            :search-label="__('table.search.periods_label')"
            :search-placeholder="__('table.search.periods_placeholder')"
        >
            <x-slot:create>
                <x-ui.grid-command
                    create
                    modal="#createModal"
                    :aria-label="__('table.toolbar.new').': '.__('purchasing.copy.add_period')"
                />
            </x-slot:create>
            <x-slot:help>{{ __('purchasing.copy.open_and_close_annual_procurement_periods_that_control_when_requisitions_and_supplier_quotations_can') }}</x-slot:help>
        </x-ui.ag-grid>
    </div>

    {{-- Create Modal --}}
    <dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="createModal" aria-labelledby="createPeriodModalTitle" closedby="any">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form action="{{ route('purchasing.periods.store') }}" method="POST" class="modal-content">
                @csrf
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="createPeriodModalTitle">{{ __('purchasing.copy.add_new_procurement_period') }}</h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('purchasing.copy.close')" data-ui-modal-close />
                </div>
                <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                    <div class="ui-infor-dialog__commands-group">
                        <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                            <x-ui.icon name="plus" size="xs" aria-hidden="true" />
                            <span class="ui-ag-command__label tw:font-bold">{{ __('purchasing.copy.save_period') }}</span>
                        </button>
                        <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                            <span class="ui-ag-command__label">{{ __('purchasing.copy.cancel') }}</span>
                        </button>
                    </div>
                </div>
                <div class="modal-body">
                    <div class="tw:grid tw:gap-3">
                        <x-ui.input name="year" type="number" :label="__('purchasing.copy.year')" :value="now()->year" min="2000" required />
                        <x-ui.select name="status" :label="__('purchasing.copy.status')" :helper="__('purchasing.copy.prs_and_quotations_can_only_be_created_in_open_periods')" required>
                            <option value="open">{{ __('purchasing.copy.open_accepting_quotations') }}</option>
                            <option value="closed">{{ __('purchasing.copy.closed_completed_archived') }}</option>
                        </x-ui.select>
                    </div>
                </div>
                <div class="ui-infor-dialog__statusbar">
                    <span>{{ __('purchasing.copy.quotation_periods') }}</span>
                </div>
            </form>
        </div>
    </dialog>

    {{-- Edit Modal (Dynamic) --}}
    <dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="editModal" aria-labelledby="editPeriodModalTitle" closedby="any">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form id="editForm" method="POST" class="modal-content">
                @csrf
                @method('PUT')
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="editPeriodModalTitle">{{ __('purchasing.copy.edit_procurement_period') }}</h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('purchasing.copy.close')" data-ui-modal-close />
                </div>
                <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                    <div class="ui-infor-dialog__commands-group">
                        <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                            <x-ui.icon name="check" size="xs" aria-hidden="true" />
                            <span class="ui-ag-command__label tw:font-bold">{{ __('purchasing.copy.save_changes') }}</span>
                        </button>
                        <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                            <span class="ui-ag-command__label">{{ __('purchasing.copy.cancel') }}</span>
                        </button>
                    </div>
                </div>
                <div class="modal-body">
                    <div class="tw:grid tw:gap-3">
                        <x-ui.input name="name" id="editName" :label="__('purchasing.copy.period_name_922e05')" required />
                        <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2">
                            <x-ui.select name="month" id="editMonth" :label="__('purchasing.copy.scope_legacy_month_optional')" :helper="__('purchasing.copy.leave_annual_for_a_year_based_procurement_period')">
                                <option value="">{{ __('purchasing.copy.annual') }}</option>
                                @for($m=1; $m<=12; $m++)
                                    <option value="{{ $m }}">{{ date('F', mktime(0, 0, 0, $m, 1)) }}</option>
                                @endfor
                            </x-ui.select>
                            <x-ui.input name="year" id="editYear" type="number" :label="__('purchasing.copy.year')" min="2000" required />
                        </div>
                        <x-ui.select name="status" id="editStatus" :label="__('purchasing.copy.status')" required>
                            <option value="open">{{ __('purchasing.copy.open_accepting_quotations') }}</option>
                            <option value="closed">{{ __('purchasing.copy.closed_completed_archived') }}</option>
                        </x-ui.select>
                    </div>
                </div>
                <div class="ui-infor-dialog__statusbar">
                    <span>{{ __('purchasing.copy.quotation_periods') }}</span>
                </div>
            </form>
        </div>
    </dialog>
@endsection

@push('scripts')
<script>
(() => {
    const bootPeriodsIndex = () => {
        const gridEl = document.getElementById('periodsTable');
        if (!gridEl) return;

        gridEl.addEventListener('adasi:ag-grid:action', (event) => {
            if (event.detail?.action?.key !== 'edit_period') return;
            event.preventDefault();
            const period = event.detail?.rowData?.meta?.period;
            if (!period) return;

            document.getElementById('editForm')?.setAttribute('action', period.update_url || '');
            const editName = document.getElementById('editName');
            const editMonth = document.getElementById('editMonth');
            const editYear = document.getElementById('editYear');
            const editStatus = document.getElementById('editStatus');
            if (editName) editName.value = period.name ?? '';
            if (editMonth) editMonth.value = period.month ?? '';
            if (editYear) editYear.value = period.year ?? '';
            if (editStatus) editStatus.value = period.status ?? '';
            window.AdasiModal?.getOrCreateInstance?.(document.getElementById('editModal'))?.show(event.detail?.buttonEl || null);
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootPeriodsIndex, { once: true });
    } else {
        bootPeriodsIndex();
    }
})();
</script>
@endpush
