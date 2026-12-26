@extends('layouts.app')

@section('title', __('supplier_requests.detail.title', ['number' => $pr->pr_number ?? '-']))
@section('page-title', __('supplier_requests.detail.title', ['number' => $pr->pr_number ?? '-']))

@php
    $isCancelledForSupplier = (bool) ($isCancelledForSupplier ?? false);
    $quotation = $action['quotation'];
    $statusChipTones = [
        'draft' => 'neutral',
        'revision_requested' => 'warning',
        'submitted' => 'success',
        'accepted' => 'info',
        'rejected' => 'error',
        'all_unavailable' => 'neutral',
    ];
    $dimensionOrder = \App\Models\PrItem::FIXED_DIMENSION_ORDER;
    $quotationTone = $quotation ? ($statusChipTones[$quotation->status] ?? 'neutral') : 'error';
    $quotationLabel = $quotation ? \App\Support\StatusHelper::quotationLabel($quotation->status) : __('supplier_requests.not_responded');
    $bottomTabs = $isCancelledForSupplier ? null : [
        ['id' => 'request-items', 'label' => __('supplier_requests.detail.items'), 'count' => $pr->items->count()],
    ];
@endphp

@section('content')
<x-ui.record-workspace
    id="request-ws"
    storage-key="supplier.request"
    :variant="$isCancelledForSupplier ? 'single' : 'split'"
    :bottom-tabs="$bottomTabs"
    bottom-active="request-items"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="__('supplier_requests.detail.title', ['number' => $pr->pr_number ?? '-'])"
            :eyebrow="__('supplier_requests.eyebrow')"
            :breadcrumbs="[
                __('purchasing.breadcrumbs.dashboard') => route('supplier.dashboard'),
                __('supplier_requests.title') => route('supplier.requests.index'),
                ($pr->pr_number ?? '-') => null,
            ]"
            :record-nav="$recordNav ?? null"
            menu-id="supplier-request-menu"
        >
            @if($isCancelledForSupplier)
                <x-slot:status>
                    <x-ui.status-chip tone="error" icon="x-circle" size="md">{{ __('status.pr.cancelled') }}</x-ui.status-chip>
                </x-slot:status>
            @endif
            <x-slot:actions>
                <x-ui.button :href="route('supplier.requests.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('supplier_requests.detail.back') }}</span>
                </x-ui.button>
                @if(! $isCancelledForSupplier && $action['url'])
                    <x-ui.button :href="$action['url']" size="sm" data-supplier-request-action="{{ $action['type'] }}">
                        <span>{{ __('supplier_requests.actions.'.$action['type']) }}</span>
                    </x-ui.button>
                @endif
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Top pane: the purchase requisition record as the supplier may see it (General | Control | Text). --}}
    @if($isCancelledForSupplier)
        <x-ui.alert tone="error" :title="__('supplier_requests.detail.cancelled_summary_title')">
            {{ __('supplier_requests.detail.cancelled_summary_body') }}
        </x-ui.alert>

        <x-ui.record-columns :count="2" id="request-info">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('supplier.copy.requisition_reference')" :value="$pr->pr_number ?? '-'" />
                <x-ui.record-field :label="__('supplier.copy.procurement_period')" :value="$pr->period?->display_label ?? '-'" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('supplier_requests.detail.cancelled_at')" :value="$cancelledAt ? $regionalFormatter->zonedTimestamp($cancelledAt, 'datetime_comma') : '-'" :numeric="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    @else
        @unless($action['url'])
            <x-ui.alert tone="info">{{ __('supplier_requests.no_action') }}</x-ui.alert>
        @endunless

        <x-ui.record-columns :count="3" id="request-info">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('supplier.copy.requisition_reference')" :value="$pr->pr_number ?? '-'" />
                <x-ui.record-field :label="__('supplier.copy.procurement_period')" :value="$pr->period?->display_label ?? '-'" />
                <x-ui.record-field :label="__('procurement.logistics.port_of_discharge')" :value="\App\Support\Procurement\LogisticsTerms::portLabel($pr->port_of_discharge)" />
                <x-ui.record-field :label="__('procurement.logistics.incoterm')" :value="\App\Support\Procurement\LogisticsTerms::incotermLabel($pr->incoterm)" />
                <x-ui.record-field :label="__('procurement.deadline.label')">
                    <x-procurement.quotation-deadline :pr="$pr" />
                </x-ui.record-field>
                @if($pr->hasSealedOffers())
                    <x-ui.record-field :label="__('procurement.sealed.label')" :value="__('procurement.sealed.supplier_notice')" />
                @endif
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('supplier.copy.my_quotation_status')">
                    <x-ui.status-chip :tone="$quotationTone" size="sm">{{ $quotationLabel }}</x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('supplier_requests.columns.estimated_delivery')" :value="$quotation?->estimated_delivery ? $regionalFormatter->date($quotation->estimated_delivery) : '-'" :numeric="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_text')">
                <x-ui.record-field :label="__('supplier.copy.purchasing_instructions')" :value="$pr->notes ?: __('supplier.copy.no_additional_notes_provided')" :wide="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    @endif

    @unless($isCancelledForSupplier)
        <x-slot:bottom>
            {{-- Requested items: wide per-shape dimension matrix, kept as a semantic table. --}}
            <x-ui.record-pane id="request-items" :active="true">
                <div>
                    <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('supplier_requests.detail.items') }}</h2>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('supplier_requests.detail.items_description') }}</p>
                </div>
                <div class="ui-table-responsive">
                    <table class="ui-table tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full" id="supplierRequestItemsTable">
                        <thead>
                            <tr>
                                <th scope="col" class="tw:text-center">{{ __('supplier.copy.no') }}</th>
                                <th scope="col">{{ __('supplier.copy.material') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('supplier.copy.qty') }}</th>
                                @foreach($dimensionOrder as $dimension)
                                    <th scope="col" class="tw:text-end">{{ \App\Models\PrItem::dimensionLabel($dimension) }}</th>
                                @endforeach
                                <th scope="col" class="tw:text-end">{{ __('supplier.copy.kg_per_unit') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('supplier.copy.total_kg') }}</th>
                                <th scope="col">{{ __('supplier.copy.notes') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($pr->items as $index => $item)
                                @php
                                    $relevant = \App\Models\PrItem::relevantDimensionFields($item->shape);
                                @endphp
                                <tr>
                                    <td class="tw:text-center ui-tabular-nums tw:text-on-surface-variant">{{ $index + 1 }}</td>
                                    <td class="ui-col-data-name">
                                        <div class="tw:font-bold tw:text-on-surface">{{ $item->material_name }}</div>
                                        <div class="tw:text-on-surface-variant tw:text-ui-xs tw:mt-0.5">{{ $item->hs_code ? 'HS '.$item->hs_code.' · ' : '' }}{{ $item->shape ?: '-' }}</div>
                                    </td>
                                    <td class="tw:text-end ui-tabular-nums tw:font-semibold">{{ $item->quantity_value }}</td>
                                    @foreach($dimensionOrder as $dimension)
                                        <td class="tw:text-end ui-tabular-nums">{{ in_array($dimension, $relevant, true) ? \App\Support\NumberFormat::maxDecimals($item->{$dimension}) : '-' }}</td>
                                    @endforeach
                                    <td class="tw:text-end ui-tabular-nums">{{ \App\Support\NumberFormat::maxDecimals($item->weight_needed) }}</td>
                                    <td class="tw:text-end ui-tabular-nums tw:font-semibold">{{ \App\Support\NumberFormat::maxDecimals($item->total_weight) }}</td>
                                    <td class="tw:text-on-surface-variant ui-col-data-name">{{ $item->remark ?: '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-ui.record-pane>
        </x-slot:bottom>
    @endunless
</x-ui.record-workspace>
@endsection
