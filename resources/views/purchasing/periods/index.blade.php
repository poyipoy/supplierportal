@extends('layouts.app')
@section('title', __('purchasing.titles.periods', []))
@section('page-title', __('purchasing.titles.periods_page', []))

@section('content')
    <div class="tw:grid tw:gap-4">
        {{-- 1. Compact Page Header --}}
        <x-ui.page-header
            :title="__('purchasing.copy.quotation_periods')"
            :eyebrow="__('purchasing.copy.purchasing')"
            :description="__('purchasing.copy.open_and_close_annual_procurement_periods_that_control_when_requisitions_and_supplier_quotations_can')"
        >
            <x-slot:actions>
                <x-ui.button type="button" size="sm" data-ui-modal-open="#createModal">
                    <x-ui.icon name="plus-circle" size="sm" />
                    <span>{{ __('purchasing.copy.add_period') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>

        {{-- 2. Periods AG Grid --}}
        <x-ui.ag-grid
            id="periodsTable"
            variant="index"
            mode="paginated"
            table-key="purchasing.periods"
            :aria-label="__('purchasing.copy.quotation_periods')"
            :data-url="route('purchasing.periods.grid-data')"
            :views-endpoint="$tableViewPayload['views_endpoint']"
            :initial-view="$tableViewPayload['initial_view']"
            :saved-views="$tableViewPayload['saved_views']"
            :can-share-team-views="$tableViewPayload['can_share_team_views']"
            :columns="$gridColumns"
            :page-size="$pageSize"
        />
    </div>

    {{-- Create Modal --}}
    <dialog class="ui-native-dialog" id="createModal" aria-labelledby="createPeriodModalTitle" closedby="any">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="{{ route('purchasing.periods.store') }}" method="POST">
                    @csrf
                    <div class="modal-header">
                        <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="createPeriodModalTitle">{{ __('purchasing.copy.add_new_procurement_period') }}</h2>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('purchasing.copy.close') }}"></button>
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
                    <div class="modal-footer tw:bg-surface-low tw:border-t tw:border-outline-variant">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('purchasing.copy.cancel') }}</x-ui.button>
                        <x-ui.button type="submit" size="sm">{{ __('purchasing.copy.save_period') }}</x-ui.button>
                    </div>
                </form>
            </div>
        </div>
    </dialog>

    {{-- Edit Modal (Dynamic) --}}
    <dialog class="ui-native-dialog" id="editModal" aria-labelledby="editPeriodModalTitle" closedby="any">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form id="editForm" method="POST">
                    @csrf
                    @method('PUT')
                    <div class="modal-header">
                        <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="editPeriodModalTitle">{{ __('purchasing.copy.edit_procurement_period') }}</h2>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('purchasing.copy.close') }}"></button>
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
                    <div class="modal-footer tw:bg-surface-low tw:border-t tw:border-outline-variant">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('purchasing.copy.cancel') }}</x-ui.button>
                        <x-ui.button type="submit" size="sm">{{ __('purchasing.copy.save_changes') }}</x-ui.button>
                    </div>
                </form>
            </div>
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
