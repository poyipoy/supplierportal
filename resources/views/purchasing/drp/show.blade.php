@extends('layouts.app')
@section('title', __('finance.closure.batch_title', ['number' => $batch->batch_number, 'audience' => 'Purchasing']))
@section('page-title', __('finance.drp.payment_plan_detail'))

@section('content')
@php
    $isPartiallyPaid = $batch->status === \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID;
    $drpLinesLocal = \App\Support\Grid\FinanceDetailLocalGrids::purchasingDrpBatchLines($batch, $regionalFormatter, request());
    $drpGroupsLocal = \App\Support\Grid\FinanceDetailLocalGrids::purchasingDrpBatchGroups($batch, $voucherService, $regionalFormatter, request());
    $bottomTabs = [
        ['id' => 'drp-lines', 'label' => __('finance.drp_record.tab_payment_lines'), 'count' => $drpLinesLocal['total']],
        ['id' => 'drp-groups', 'label' => __('finance.drp.group_payee'), 'count' => $drpGroupsLocal['total']],
    ];
@endphp

<x-ui.record-workspace
    id="purchasing-drp-ws"
    storage-key="purchasing.drp"
    variant="split"
    :default-ratio="34"
    :min-ratio="22"
    :max-ratio="58"
    :bottom-tabs="$bottomTabs"
    bottom-active="drp-lines"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="purchasing-drp-menu"
            :title="__('finance.closure.batch_heading', ['number' => $batch->batch_number])"
            :description="__('finance.closure.batch_description', ['type' => __('finance.closure.batch_type_'.strtolower($batch->batch_type)), 'date' => $regionalFormatter->timestamp($batch->created_at, 'datetime'), 'name' => $batch->creator?->name ?? __('common.final_copy.system')])"
            :eyebrow="__('finance.drp_surface.purchasing_audience')"
            :breadcrumbs="[
                __('finance.drp.payment_plan_detail') => null,
                $batch->batch_number => null,
            ]"
            :record-nav="$recordNav ?? null"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::paymentBatchTone($batch->status)" size="md">
                    {{ \App\Support\StatusHelper::localFinanceLabel($batch->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="\App\Support\PurchasingNavigation::backUrl($batch->batch_type === 'SUPPLIER' ? 'purchasing.drp.supplier' : 'purchasing.drp.ga')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('common.labels_review.back_list') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    <x-ui.record-columns :count="2">
        <x-ui.record-fields :title="__('common.record_workspace.group_general')">
            <x-ui.record-field :label="__('finance.drp_surface.batch_number')" :value="$batch->batch_number" :numeric="true" />
            <x-ui.record-field :label="__('finance.drp.batch_type')" :value="__('finance.closure.batch_type_'.strtolower($batch->batch_type))" />
            <x-ui.record-field :label="__('common.record_workspace.created')" :value="$regionalFormatter->timestamp($batch->created_at, 'datetime')" :numeric="true" />
            <x-ui.record-field :label="__('finance.drp_record.created_by')" :value="$batch->creator?->name ?? __('common.final_copy.system')" />
            @if($batch->finalized_at)
                <x-ui.record-field :label="__('finance.drp_record.finalized_at')" :value="$regionalFormatter->timestamp($batch->finalized_at, 'datetime')" :numeric="true" />
                <x-ui.record-field :label="__('finance.drp_record.finalized_by')" :value="$batch->finalizer?->name" />
            @endif
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_control')">
            <x-ui.record-field :label="__('finance.drp.batch_status')">
                <x-ui.status-chip :tone="\App\Support\StatusHelper::paymentBatchTone($batch->status)" size="sm">
                    {{ \App\Support\StatusHelper::localFinanceLabel($batch->status) }}
                </x-ui.status-chip>
            </x-ui.record-field>
            <x-ui.record-field :label="__('finance.drp.total_gross')" :value="'Rp '.$regionalFormatter->money($batch->total_subtotal, 0)" :numeric="true" />
            <x-ui.record-field :label="__('finance.drp.total_bank_fee')" :value="'Rp '.$regionalFormatter->money($batch->total_bank_fee, 0)" :numeric="true" />
            <x-ui.record-field :label="__('finance.drp.total_net')" :value="'Rp '.$regionalFormatter->money($batch->total_net_amount, 0)" :numeric="true" />
            @if($isPartiallyPaid)
                <x-ui.record-field :label="__('local_invoice.labels.paid')" :value="'Rp '.$regionalFormatter->money($batch->actual_paid_amount, 0)" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.labels.remaining')" :value="'Rp '.$regionalFormatter->money($batch->remaining_amount, 0)" :numeric="true" />
            @endif
        </x-ui.record-fields>
    </x-ui.record-columns>

    <x-slot:bottom>
        <x-ui.record-pane id="drp-lines" :active="true" :fill="true">
            <x-ui.ag-grid
                id="purchasingDrpLinesGrid"
                variant="detail"
                mode="local"
                drill-action="detail"
                height="var(--ui-record-grid-height, 24rem)"
                :columns="$drpLinesLocal['columns']"
                :initial-rows="$drpLinesLocal['rows']"
                :local-total="$drpLinesLocal['total']"
                :local-truncated="$drpLinesLocal['truncated']"
                :aria-label="__('finance.drp_record.tab_payment_lines')"
                :qbe-open="false"
            />
        </x-ui.record-pane>

        <x-ui.record-pane id="drp-groups" :fill="true">
            <x-ui.ag-grid
                id="purchasingDrpGroupsGrid"
                variant="detail"
                mode="local"
                height="var(--ui-record-grid-height, 24rem)"
                :columns="$drpGroupsLocal['columns']"
                :initial-rows="$drpGroupsLocal['rows']"
                :local-total="$drpGroupsLocal['total']"
                :local-truncated="$drpGroupsLocal['truncated']"
                :aria-label="__('finance.drp.group_payee')"
                :qbe-open="false"
            />
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>
@endsection
