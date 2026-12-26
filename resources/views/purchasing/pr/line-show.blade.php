@extends('layouts.app')
@section('title', __('procurement.line_detail.pr_line_title', ['material' => $prItem->material_name, 'number' => $pr->pr_number ?? __('purchasing.copy.draft')]))
@section('page-title', __('procurement.line_detail.pr_line_heading'))

@section('content')
@php
    $topTabs = [
        ['id' => 'pr-line-item', 'label' => __('procurement.line_detail.tab_item')],
        ['id' => 'pr-line-qty', 'label' => __('procurement.line_detail.tab_qty_weight')],
        ['id' => 'pr-line-quotes', 'label' => __('procurement.line_detail.tab_quotations'), 'count' => $quotationItems->count()],
    ];
    $hsStatusLabel = match (true) {
        $prItem->hs_code_source === 'manual' => __('purchasing.copy.manual_selection'),
        $prItem->hs_code_resolution_status === 'matched' => __('purchasing.copy.auto_matched'),
        $prItem->hs_code_source === 'legacy' => __('purchasing.copy.legacy_source'),
        $prItem->hs_code_resolution_status === 'no_rule' => __('purchasing.copy.no_rule'),
        $prItem->hs_code_resolution_status === 'ambiguous' => __('purchasing.copy.ambiguous'),
        $prItem->hs_code_resolution_status === 'unmapped_material' => __('purchasing.copy.unmapped_material'),
        default => __('purchasing.copy.unresolved'),
    };
    $hsStatusTone = match (true) {
        $prItem->hs_code_source === 'manual' => 'warning',
        $prItem->hs_code_resolution_status === 'matched' => 'success',
        default => 'neutral',
    };
@endphp

<x-ui.record-workspace
    id="pr-line-ws"
    storage-key="purchasing.pr.line"
    variant="single"
    :top-tabs="$topTabs"
    top-active="pr-line-item"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="pr-line-menu"
            :title="$prItem->material_name"
            :eyebrow="$pr->pr_number ?? __('purchasing.copy.draft')"
            :breadcrumbs="[
                __('purchasing.copy.purchase_requisition') => $prUrl,
                $prItem->material_name => null,
            ]"
            :record-nav="$recordNav"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="$hsStatusTone" size="md">{{ $hsStatusLabel }}</x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="$prUrl" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('procurement.line_detail.back_to_pr') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>

        <aside class="ui-record-line-context" aria-label="{{ __('procurement.line_detail.pr_context') }}">
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('purchasing.copy.purchase_requisition') }}</span>
                <span class="ui-record-line-context__value ui-tabular-nums">{{ $pr->pr_number ?? __('purchasing.copy.draft') }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('purchasing.copy.period') }}</span>
                <span class="ui-record-line-context__value">{{ $pr->period?->name ?? '-' }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('purchasing.copy.status') }}</span>
                <span class="ui-record-line-context__value">
                    <x-status-badge type="pr" :status="$pr->status" size="sm" />
                </span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('purchasing.copy.material') }}</span>
                <span class="ui-record-line-context__value">{{ $prItem->material_name }}</span>
            </div>
        </aside>
    </x-slot:header>

    <x-ui.record-pane id="pr-line-item" :active="true">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('purchasing.copy.material')" :value="$prItem->material_name" />
                <x-ui.record-field :label="__('purchasing.copy.grade')" :value="$prItem->grade_label ?: '-'" />
                <x-ui.record-field label="HS Code" :value="$prItem->hs_code ?: '-'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.hs_status')">
                    <x-ui.status-chip :tone="$hsStatusTone" size="sm">{{ $hsStatusLabel }}</x-ui.status-chip>
                </x-ui.record-field>
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('purchasing.copy.specification')">
                <x-ui.record-field :label="__('purchasing.copy.shape')" :value="$prItem->shape ? \App\Models\PrItem::shapeLabel($prItem->shape) : '-'" />
                <x-ui.record-field :label="__('purchasing.copy.dimensions_mm')" :value="$prItem->dimension_label ?: '-'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.remark')" :value="$prItem->remark ?: '-'" :wide="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-ui.record-pane id="pr-line-qty">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('procurement.line_detail.tab_qty_weight')">
                <x-ui.record-field :label="__('purchasing.copy.order_quantity')" :value="number_format((float) $prItem->quantity_value, 0).' '.($prItem->unit ?: \App\Models\PrItem::DEFAULT_UNIT)" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.weight_unit_kg_e8ab70')" :value="\App\Support\NumberFormat::maxDecimals($prItem->weight_needed).' kg'" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.copy.total_weight')" :value="\App\Support\NumberFormat::maxDecimals($prItem->total_weight).' kg'" :numeric="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-ui.record-pane id="pr-line-quotes">
        @if($quotationItems->isEmpty())
            <x-ui.empty-state icon="inbox" :title="__('procurement.line_detail.empty_quotations')" />
        @else
            <div class="ui-table-responsive">
                <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('purchasing.copy.supplier') }}</th>
                            <th scope="col">{{ __('purchasing.copy.status') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('procurement.line_detail.offered_qty') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('procurement.line_detail.unit_price_kg') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('procurement.line_detail.offered_amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($quotationItems as $qi)
                            @php
                                $q = $qi->quotation;
                                // While sealed the row only says who answered.
                                $isSealed = $pr->hasSealedOffers();
                                $supName = $q?->supplier?->supplier?->company_name ?: ($q?->supplier?->name ?? '-');
                                $qUrl = $q ? \App\Support\PortalPath::routePath('purchasing.quotations.show', $q, request()) : null;
                            @endphp
                            <tr>
                                <td class="ui-col-data-name tw:font-semibold">
                                    @if($qUrl)
                                        <a href="{{ $qUrl }}" class="tw:text-primary tw:no-underline hover:tw:underline" data-drill-link>{{ $supName }}</a>
                                    @else
                                        {{ $supName }}
                                    @endif
                                </td>
                                <td>
                                    @if($q)
                                        @php $rowStatus = $isSealed && $q->status !== \App\Models\Quotation::STATUS_DRAFT ? \App\Models\Quotation::STATUS_SUBMITTED : $q->status; @endphp
                                        <x-ui.status-chip :tone="\App\Support\StatusHelper::quotationTone($rowStatus)" size="sm">
                                            {{ \App\Support\StatusHelper::quotationLabel($rowStatus) }}
                                        </x-ui.status-chip>
                                    @endif
                                </td>
                                @if($isSealed)
                                    <td class="tw:text-end">{{ __('purchasing.sealed.status') }}</td>
                                    <td class="tw:text-end">{{ __('purchasing.sealed.status') }}</td>
                                    <td class="tw:text-end">{{ __('purchasing.sealed.status') }}</td>
                                @else
                                    <td class="tw:text-end ui-tabular-nums">{{ $qi->is_available ? ($qi->available_qty ?? $prItem->quantity_value).' '.($prItem->unit ?: \App\Models\PrItem::DEFAULT_UNIT) : __('procurement.quotation.not_available') }}</td>
                                    <td class="tw:text-end ui-tabular-nums">{{ $qi->price_per_kg !== null ? ($q?->currency ?? '').' '.\App\Support\NumberFormat::maxDecimals($qi->price_per_kg) : '-' }}</td>
                                    <td class="tw:text-end ui-tabular-nums">{{ $qi->amount !== null ? ($q?->currency ?? '').' '.\App\Support\NumberFormat::maxDecimals($qi->amount) : '-' }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-ui.record-pane>
</x-ui.record-workspace>
@endsection
