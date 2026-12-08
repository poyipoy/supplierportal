{{-- Area yang diganti server tabs: filter + tabel AG Grid + empty state untuk satu antrean. --}}
@php
    $baseQuery = array_filter(['period' => $filters['period'] ?? null, 'supplier' => $filters['supplier'] ?? null]);
    $auditResetUrl = route('purchasing.supplier-audits.index', ['queue' => $queue]);
    $auditChips = [];
    if (! empty($filters['period'])) {
        $auditChips[] = [
            'key' => 'period',
            'label' => __('supplier_audit.fields.period'),
            'value' => $periodOptions[$filters['period']] ?? (string) $filters['period'],
            'removeUrl' => route('purchasing.supplier-audits.index', array_filter(['queue' => $queue, 'supplier' => $filters['supplier'] ?? null])),
        ];
    }
    if (! empty($filters['supplier'])) {
        $auditChips[] = [
            'key' => 'supplier',
            'label' => __('supplier_audit.fields.supplier'),
            'value' => $supplierOptions[$filters['supplier']] ?? (string) $filters['supplier'],
            'removeUrl' => route('purchasing.supplier-audits.index', array_filter(['queue' => $queue, 'period' => $filters['period'] ?? null])),
        ];
    }
    $auditInitialExtraParams = array_filter([
        'queue' => $queue,
        'period' => $filters['period'] ?? null,
        'supplier' => $filters['supplier'] ?? null,
    ], static fn ($value) => $value !== null && $value !== '');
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
    mode="paginated"
    table-key="purchasing.supplier_audits"
    :data-url="route('purchasing.supplier-audits.grid-data')"
    filter-bar-selector="#supplierAuditFilterForm"
    :columns="$gridColumns"
    :initial-rows="$gridInitialRows"
    :initial-pagination="$gridInitialPagination"
    :initial-extra-params="$auditInitialExtraParams"
    :page-size="$gridPageSize"
    :views-endpoint="$tableViewPayload['views_endpoint']"
    :initial-view="$tableViewPayload['initial_view']"
    :saved-views="$tableViewPayload['saved_views']"
    :can-share-team-views="$tableViewPayload['can_share_team_views']"
    :empty-title="$queue === 'review' ? __('supplier_audit.queues.empty_review') : __('supplier_audit.queues.empty_other')"
    :empty-description="$queue === 'review' ? __('supplier_audit.queues.empty_review_hint') : null"
>
    <x-slot:filters>
        <x-ui.filter-bar
            id="supplierAuditFilterForm"
            :action="route('purchasing.supplier-audits.index')"
            variant="embedded"
            :server-tabs="true"
            :has-active-filters="(bool) $baseQuery"
            :reset-url="$auditResetUrl"
            :reset-label="__('supplier_audit.actions.reset')"
            :submit-label="__('supplier_audit.actions.filter')"
        >
            <x-slot:hidden>
                <input type="hidden" name="queue" value="{{ $queue }}">
            </x-slot:hidden>

            <x-slot:filters>
                <label for="supplierAuditPeriodFilter" class="tw:sr-only">{{ __('supplier_audit.fields.period') }}</label>
                <select name="period" id="supplierAuditPeriodFilter" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-44">
                    <option value="">{{ __('supplier_audit.filters.period_all') }}</option>
                    @foreach($periodOptions as $periodValue => $periodLabel)
                        <option value="{{ $periodValue }}" @selected((string) ($filters['period'] ?? '') === (string) $periodValue)>{{ $periodLabel }}</option>
                    @endforeach
                </select>

                <label for="supplierAuditSupplierFilter" class="tw:sr-only">{{ __('supplier_audit.fields.supplier') }}</label>
                <select name="supplier" id="supplierAuditSupplierFilter" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-56">
                    <option value="">{{ __('supplier_audit.filters.supplier_all') }}</option>
                    @foreach($supplierOptions as $supplierValue => $supplierLabel)
                        <option value="{{ $supplierValue }}" @selected((string) ($filters['supplier'] ?? '') === (string) $supplierValue)>{{ $supplierLabel }}</option>
                    @endforeach
                </select>
            </x-slot:filters>

            <x-slot:chips>
                <x-ui.filter-chips :items="$auditChips" :clear-url="$auditResetUrl" :server-tabs="true" />
            </x-slot:chips>
        </x-ui.filter-bar>
    </x-slot:filters>
</x-ui.ag-grid>
