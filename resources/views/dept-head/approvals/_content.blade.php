{{-- Swapped by server tabs: command bar, AG Grid queue table, and empty state. --}}
@php
    use App\Models\GaClaim;

    $activeTab = ($tab ?? 'pending') === 'history' ? 'history' : 'pending';
    $isHistory = $activeTab === 'history';
    $deptNames = isset($headedDepartments) ? $headedDepartments->pluck('name')->implode(', ') : '';
    $deptHelpDescription = match (true) {
        $deptNames !== '' && ($isEscalationRole ?? false) => __('ga.dept_head.description_combined', ['departments' => $deptNames]),
        $deptNames !== '' => __('ga.dept_head.description_departments', ['departments' => $deptNames]),
        default => __('ga.dept_head.description_escalation'),
    };

    $dhInitialFilters = filled($filters['claim_type'] ?? null)
        ? ['claim_type' => ['op' => 'eq', 'val' => (string) $filters['claim_type']]]
        : [];

    $dhScopeChips = [];
    if ($selectedDepartment !== null) {
        $dhScopeChips[] = [
            'name' => 'department',
            'value' => (string) $selectedDepartment->hash,
            'label' => __('departments.filters.department_label'),
            'valueLabel' => (string) $selectedDepartment->name,
        ];
    }
    if (! empty($filters['category'])) {
        $dhScopeChips[] = [
            'name' => 'category',
            'value' => (string) $filters['category'],
            'label' => __('ga.advance.category'),
            'valueLabel' => GaClaim::advanceCategoryLabel((string) $filters['category']),
        ];
    }
@endphp

<x-ui.ag-grid
    id="deptHeadApprovalsGrid"
    :title="$isHistory ? __('ga.dept_head.table.history_title') : __('ga.dept_head.table.title')"
    variant="index"
    table-key="dept_head.approvals"
    drill-action="review"
    :data-url="route('dept-head.approvals.grid-data')"
    :columns="$gridColumns"
    :initial-rows="$gridInitialRows"
    :initial-pagination="$gridInitialPagination"
    :initial-totals="$gridInitialTotals"
    :initial-search="(string) ($filters['q'] ?? '')"
    :initial-filters="$dhInitialFilters"
    :scope-chips="$dhScopeChips"
    :page-size="$gridPageSize"
    :views-endpoint="$tableViewPayload['views_endpoint']"
    :initial-view="$tableViewPayload['initial_view']"
    :saved-views="$tableViewPayload['saved_views']"
    :can-share-team-views="$tableViewPayload['can_share_team_views']"
    :empty-title="$isHistory ? __('ga.dept_head.table.empty_history') : __('ga.dept_head.table.empty_pending')"
    command-bar
    searchable
    search-name="q"
    :search-placeholder="__('ga.dept_head.filters.search')"
    :search-label="__('table.search.dept_head_approvals_label')"
>
    <x-slot:scope>
        <input type="hidden" name="tab" value="{{ $activeTab }}" data-filter-bar-preserve="true">
    </x-slot:scope>
    <x-slot:help>{{ $deptHelpDescription }}</x-slot:help>
</x-ui.ag-grid>
