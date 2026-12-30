@extends('layouts.app')

@section('title', __('admin.copy.purchase_requisition_details').': '.($pr->pr_number ?? __('admin.copy.draft')).' - ADASI Portal')
@section('page-title', __('admin.copy.purchase_requisition_details').': '.($pr->pr_number ?? __('admin.copy.draft')))

@section('content')
@php
    $totalRequestedWeight = $pr->items->sum(fn ($item) => (float) $item->total_weight);
    $itemCount = $pr->items->count();
    // Read-only admin view: no PR passed, so the grid carries no drill actions (Purchasing line pages are out of scope for admin).
    $prItemsLocal = \App\Support\Grid\ProcurementDetailLocalGrids::prItems($pr->items, $regionalFormatter);
    $adminHeaders = [
        'line_no' => __('admin.copy.no'),
        'material_name' => __('admin.copy.material'),
        'qty' => __('admin.copy.qty'),
        'weight_unit' => __('admin.copy.weight_unit_kg'),
        'total_weight' => __('admin.copy.total_weight_kg'),
        'remark' => __('admin.copy.remark'),
    ];
    $prItemsLocal['columns'] = array_map(
        static fn (array $column): array => isset($adminHeaders[$column['field']]) ? ['headerName' => $adminHeaders[$column['field']]] + $column : $column,
        $prItemsLocal['columns'],
    );
    $bottomTabs = [
        ['id' => 'admin-pr-materials', 'label' => trans_choice('admin.audit_ui.material_count', $itemCount, ['count' => $itemCount]), 'icon' => 'package'],
    ];
@endphp

<x-ui.record-workspace
    id="admin-pr-ws"
    storage-key="admin.requisition"
    :bottom-tabs="$bottomTabs"
    bottom-active="admin-pr-materials"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="admin-requisition-menu"
            :title="$pr->pr_number ?? __('admin.copy.purchase_requisition')"
            :description="__('admin.copy.review_the_approved_requisition_context_and_requested_material_lines_without_editing_procurement_dat')"
            :eyebrow="__('admin.copy.purchase_requisition_details')"
            :breadcrumbs="[__('purchasing.breadcrumbs.dashboard') => route('admin.dashboard'), ($pr->pr_number ?? __('terms.purchase_requisition')) => null]"
        >
            <x-slot:status>
                <x-status-badge type="pr" :status="$pr->status" size="lg" />
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="route('admin.dashboard')" variant="outline" size="sm"><x-ui.icon name="arrow-left" size="sm" /> {{ __('admin.copy.back_to_dashboard') }}</x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    @if($pr->isCancelled())
        <x-ui.alert tone="error" :title="__('purchasing.copy.pr_cancelled_banner_title')">
            <p class="tw:m-0">
                {{ __('purchasing.copy.pr_cancelled_by_at', [
                    'actor' => $pr->cancelledBy?->name ?? '-',
                    'date' => $pr->cancelled_at ? $regionalFormatter->timestamp($pr->cancelled_at, 'datetime_comma') : '-',
                ]) }}
            </p>
            @if($pr->cancellation_reason)
                <p class="tw:m-0 tw:mt-2 tw:whitespace-pre-line tw:font-semibold">{{ $pr->cancellation_reason }}</p>
            @endif
        </x-ui.alert>
    @endif

    <x-ui.record-columns :count="3">
        <x-ui.record-fields :title="__('admin.copy.requisition_summary')">
            <x-ui.record-field :label="__('admin.copy.procurement_period')" :value="$pr->period->display_label ?? $pr->period->name ?? '-'" />
            <x-ui.record-field :label="__('admin.copy.total_requested_weight')" :value="$regionalFormatter->number(number_format($totalRequestedWeight, 2)).' kg'" :numeric="true" />
            <x-ui.record-field :label="__('admin.copy.created_by')" :value="$pr->creator->name ?? '-'" />
            <x-ui.record-field :label="__('admin.copy.date_created')" :value="$pr->created_at ? $regionalFormatter->timestamp($pr->created_at, 'datetime_comma') : '-'" :numeric="true" />
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_control')">
            <x-ui.record-field :label="__('admin.record.status')">
                <x-status-badge type="pr" :status="$pr->status" />
            </x-ui.record-field>
            <x-ui.record-field :label="__('admin.record.access')">
                <x-ui.status-chip tone="neutral" icon="lock">{{ __('admin.copy.read_only_admin_view') }}</x-ui.status-chip>
            </x-ui.record-field>
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_text')">
            <x-ui.record-field :label="__('admin.copy.requisition_instructions')" :wide="true">
                <span class="tw:whitespace-pre-line {{ $pr->notes ? 'tw:text-on-surface' : 'tw:text-on-surface-variant' }}">{{ $pr->notes ?: __('admin.copy.no_additional_instructions_were_provided') }}</span>
            </x-ui.record-field>
        </x-ui.record-fields>
    </x-ui.record-columns>

    <x-slot:bottom>
        <x-ui.record-pane id="admin-pr-materials" :active="true" :fill="$itemCount > 0">
            @if($itemCount === 0)
                <x-ui.empty-state icon="package" :title="__('admin.copy.no_material_records')" :description="__('admin.copy.this_requisition_has_no_requested_material_lines')" />
            @else
                {{-- Specification lines; the material column is the grid's name column (`nameColumn`). --}}
                <x-ui.ag-grid
                    id="adminPrItemsGrid"
                    variant="detail"
                    mode="local"
                    height="var(--ui-record-grid-height, 24rem)"
                    :columns="$prItemsLocal['columns']"
                    :initial-rows="$prItemsLocal['rows']"
                    :local-total="$prItemsLocal['total']"
                    :local-truncated="$prItemsLocal['truncated']"
                    :aria-label="__('admin.copy.required_specifications_shapes_quantities_and_computed_weights')"
                />
            @endif
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>
@endsection
