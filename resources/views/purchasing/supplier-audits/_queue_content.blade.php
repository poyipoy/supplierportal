{{-- Area yang diganti server tabs: command bar + tabel AG Grid + empty state untuk satu antrean. --}}
@php
    $baseQuery = array_filter(['period' => $filters['period'] ?? null, 'supplier' => $filters['supplier'] ?? null]);
    $auditInitialFilters = ! empty($filters['period'])
        ? ['period_label' => ['op' => 'eq', 'val' => (string) $filters['period']]]
        : [];
    $auditScopeChips = [];
    if (! empty($filters['supplier'])) {
        $auditScopeChips[] = [
            'name' => 'supplier',
            'value' => (string) $filters['supplier'],
            'label' => __('supplier_audit.fields.supplier'),
            'valueLabel' => (string) ($supplierOptions[$filters['supplier']] ?? $filters['supplier']),
        ];
    }
@endphp

@if($queue === 'review' && $audits->isEmpty())
    <x-ui.alert tone="info" :title="__('supplier_audit.queues.empty_review')" class="tw:mb-3">
        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
            <span>{{ __('supplier_audit.queues.empty_review_hint') }}</span>
            <x-ui.button
                :href="route('purchasing.supplier-audits.index', [...$baseQuery, 'queue' => 'waiting'])"
                variant="outline"
                size="sm"
                data-server-tab
                data-tab-name="waiting"
            >
                <span>{{ __('supplier_audit.queues.view_waiting') }}</span>
                <x-ui.icon name="arrow-right" size="sm" />
            </x-ui.button>
        </div>
    </x-ui.alert>
@endif

<x-ui.ag-grid
    id="purchasingSupplierAuditsGrid"
    :title="__('supplier_audit.title')"
    variant="index"
    table-key="purchasing.supplier_audits"
    drill-action="open"
    :data-url="route('purchasing.supplier-audits.grid-data')"
    :columns="$gridColumns"
    :initial-rows="$gridInitialRows"
    :initial-pagination="$gridInitialPagination"
    :initial-search="(string) ($filters['search'] ?? request('search', ''))"
    :initial-filters="$auditInitialFilters"
    :scope-chips="$auditScopeChips"
    :page-size="$gridPageSize"
    :views-endpoint="$tableViewPayload['views_endpoint']"
    :initial-view="$tableViewPayload['initial_view']"
    :saved-views="$tableViewPayload['saved_views']"
    :can-share-team-views="$tableViewPayload['can_share_team_views']"
    :empty-title="$queue === 'review' ? __('supplier_audit.queues.empty_review') : __('supplier_audit.queues.empty_other')"
    :empty-description="$queue === 'review' ? __('supplier_audit.queues.empty_review_hint') : null"
    command-bar
    searchable
    search-name="search"
    :search-placeholder="__('table.search.supplier_audits_placeholder')"
    :search-label="__('table.search.supplier_audits_label')"
>
    <x-slot:create>
        <x-ui.grid-command
            create
            :href="route('purchasing.supplier-audits.create')"
            :aria-label="__('supplier_audit.actions.new_command')"
        />
    </x-slot:create>
    <x-slot:scope>
        <input type="hidden" name="queue" value="{{ $queue }}" data-filter-bar-preserve="true">
    </x-slot:scope>
    <x-slot:help>{{ __('supplier_audit.purchasing_description') }}</x-slot:help>
</x-ui.ag-grid>
