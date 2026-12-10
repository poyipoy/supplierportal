@extends('layouts.app')

@section('title', __('purchasing.titles.po_detail', ['number' => $po->po_number]))
@section('page-title', __('supplier.copy.purchase_order_details'))

@section('content')
<div class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:min-w-0 tw:gap-4">
    {{-- Breadcrumb & Compact Page Header --}}
    <x-ui.breadcrumb :items="[
        __('purchasing.breadcrumbs.dashboard') => route('supplier.dashboard'),
        __('purchasing.breadcrumbs.purchase_orders') => route('supplier.purchase-orders.index'),
        $po->po_number => null,
    ]" />

    <x-ui.page-header
        :title="$po->po_number"
        :eyebrow="__('supplier.copy.supplier_purchase_order')"
        :description="__('supplier.copy.review_commercial_parameters_ordered_material_lines_customs_documentation_progress_and_quality_claim')"
    >
        <x-slot:status>
            <x-status-badge type="po" :status="$po->status" :is-overdue="$po->is_overdue" :has-active-shipments="$po->hasActiveShipments()" />
        </x-slot:status>
        <x-slot:actions>
            <x-ui.button :href="route('supplier.purchase-orders.index')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" />
                <span>{{ __('supplier.copy.back_to_pos') }}</span>
            </x-ui.button>
            <x-ui.button
                type="button"
                variant="outline"
                size="sm"
                data-smart-panel-trigger
                data-entity-type="import-po"
                :data-entity-hash="$po->hashid"
                :data-smart-panel-url="\App\Support\PortalPath::routePath('context-panel.show', ['entityType' => 'import-po', 'hash' => $po->hashid])"
            >
                <x-ui.icon name="git-branch" size="sm" />
                <span>{{ __('smart_panel.trigger') }}</span>
            </x-ui.button>
            @if(! \App\Support\Ui\Surface::flush())
                <x-ui.button :href="route('supplier.export.purchase-orders.detail', $po)" variant="outline" size="sm" data-async-export data-export-source-singular="{{ __('exports.sources.purchase_order') }}" data-export-source-plural="{{ __('exports.sources.purchase_orders') }}" data-export-source-count="1" data-export-filtered="false" data-export-row-label="{{ __('supplier.copy.ordered_material_rows') }}" data-export-row-explanation="{{ __('supplier.copy.each_ordered_material_item_will_be_written_as_a_separate_excel_row') }}">
                    <x-ui.icon name="file-spreadsheet" />
                    <span>{{ __('supplier.copy.export_excel') }}</span>
                </x-ui.button>
                <x-ui.button :href="route('shared.pdf.purchase-order', $po)" variant="outline" size="sm" target="_blank" :title="__('supplier.copy.print_purchase_order')" data-pdf-confirm>
                    <x-ui.icon name="printer" />
                    <span>{{ __('supplier.copy.print_pdf') }}</span>
                </x-ui.button>
            @endif
        </x-slot:actions>
        @if(\App\Support\Ui\Surface::flush())
            <x-slot:menu>
                <x-ui.grid-command-item :href="route('supplier.export.purchase-orders.detail', $po)" icon="file-spreadsheet" data-async-export data-export-source-singular="{{ __('exports.sources.purchase_order') }}" data-export-source-plural="{{ __('exports.sources.purchase_orders') }}" data-export-source-count="1" data-export-filtered="false" data-export-row-label="{{ __('supplier.copy.ordered_material_rows') }}" data-export-row-explanation="{{ __('supplier.copy.each_ordered_material_item_will_be_written_as_a_separate_excel_row') }}">
                    {{ __('supplier.copy.export_excel') }}
                </x-ui.grid-command-item>
                <x-ui.grid-command-item :href="route('shared.pdf.purchase-order', $po)" icon="printer" target="_blank" rel="noopener" :title="__('supplier.copy.print_purchase_order')" data-pdf-confirm>
                    {{ __('supplier.copy.print_pdf') }}
                </x-ui.grid-command-item>
            </x-slot:menu>
        @endif
    </x-ui.page-header>

    {{-- PO logistics snapshot (Q1/Q7). --}}
    @include('partials.procurement-logistics', ['port' => $po->port_of_discharge, 'incoterm' => $po->incoterm])

    {{-- 4-Key Tracking Dates Strip --}}
    <div @class(\App\Support\Ui\Surface::flush() ? [
        'ui-surface--flush ui-flush-edge tw:grid tw:gap-px tw:bg-outline-variant tw:sm:grid-cols-2 tw:lg:grid-cols-4',
    ] : [
        'tw:grid tw:gap-px tw:overflow-hidden tw:rounded-ui-md tw:border tw:border-outline tw:bg-outline-variant tw:sm:grid-cols-2 tw:lg:grid-cols-4',
    ])>
        @php
            $firstPr = $po->quotations->map(fn($q) => $q->purchaseRequisition)->filter()->first();
        @endphp
        <div class="tw:flex tw:items-center tw:gap-3 tw:bg-surface-container tw:p-3">
            <x-ui.icon name="file-plus" size="sm" class="tw:shrink-0 tw:text-on-surface-variant" />
            <div>
                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('supplier.copy.1_pr_issued') }}</div>
                <div class="tw:font-bold tw:text-on-surface tw:text-ui-xs tw:mt-0.5">
                    {{ $firstPr?->created_at ? $regionalFormatter->timestamp($firstPr->created_at, 'date') : '-' }}
                </div>
            </div>
        </div>

        <div class="tw:flex tw:items-center tw:gap-3 tw:bg-surface-container tw:p-3">
            <x-ui.icon name="receipt" size="sm" class="tw:shrink-0 tw:text-primary" />
            <div>
                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('supplier.copy.2_po_created') }}</div>
                <div class="tw:font-bold tw:text-on-surface tw:text-ui-xs tw:mt-0.5">
                    {{ $regionalFormatter->timestamp($po->created_at, 'date') }}
                </div>
            </div>
        </div>

        <div class="tw:flex tw:items-center tw:gap-3 tw:bg-surface-container tw:p-3">
            <x-ui.icon name="calendar" size="sm" class="tw:shrink-0 {{ $po->is_overdue ? 'tw:text-error' : 'tw:text-on-surface-variant' }}" />
            <div>
                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('supplier.copy.3_po_target_arrival_date') }}</div>
                <div class="tw:font-bold {{ $po->is_overdue ? 'tw:text-error' : 'tw:text-on-surface' }} tw:text-ui-xs tw:mt-0.5">
                    {{ $po->estimated_arrival ? $regionalFormatter->date($po->estimated_arrival) : '-' }}
                    @if($po->is_overdue) <span class="ui-status-chip ui-status-chip--error tw:ms-1">{{ __('supplier.copy.overdue') }}</span> @endif
                </div>
                <div class="tw:text-on-surface-variant tw:text-ui-xs">{{ __('supplier.copy.purchasing_target_at_adsi') }}</div>
            </div>
        </div>

        <div class="tw:flex tw:items-center tw:gap-3 tw:bg-surface-container tw:p-3">
            <x-ui.icon name="{{ $po->actual_arrival ? 'circle-check' : 'clock' }}" size="sm" class="tw:shrink-0 {{ $po->actual_arrival ? 'tw:text-success' : 'tw:text-on-surface-variant' }}" />
            <div>
                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('supplier.copy.4_actual_arrival') }}</div>
                <div class="tw:font-bold {{ $po->actual_arrival ? 'tw:text-success' : 'tw:text-on-surface-variant' }} tw:text-ui-xs tw:mt-0.5">
                    {{ $po->actual_arrival ? $regionalFormatter->date($po->actual_arrival) : __('supplier.copy.in_transit') }}
                </div>
            </div>
        </div>
    </div>

    {{-- D4/E1: Sales Contract handshake (upload first; acknowledgement and shipments unlock after Purchasing countersigns) --}}
    @include('partials.po-sales-contract-panel', ['po' => $po, 'viewer' => 'supplier'])

    {{-- PO Acknowledgement & Promise Date Handshake Card (A1) --}}
    <x-ui.card
        :title="__('purchasing.po_ack.card_title')"
        :description="__('purchasing.po_ack.card_subtitle')"
        id="sec-po-acknowledgement"
    >
        <x-slot:actions>
            <x-ui.status-chip :tone="\App\Support\StatusHelper::poAcknowledgementTone($po->acknowledgement_status)">
                {{ \App\Support\StatusHelper::poAcknowledgementLabel($po->acknowledgement_status) }}
            </x-ui.status-chip>
        </x-slot:actions>

        <div class="tw:grid tw:gap-4 tw:md:grid-cols-3 tw:text-ui-xs">
            <div>
                <span class="tw:text-on-surface-variant tw:block">{{ __('purchasing.po_ack.fields.target_date') }}</span>
                <strong class="ui-tabular-nums tw:text-on-surface">{{ $po->estimated_arrival ? $regionalFormatter->date($po->estimated_arrival) : '-' }}</strong>
            </div>
            <div>
                <span class="tw:text-on-surface-variant tw:block">{{ __('purchasing.po_ack.fields.promised_date') }}</span>
                <strong class="ui-tabular-nums tw:text-on-surface">{{ $po->supplier_promised_date ? $regionalFormatter->date($po->supplier_promised_date) : '-' }}</strong>
            </div>
            <div>
                <span class="tw:text-on-surface-variant tw:block">{{ __('purchasing.po_ack.fields.acknowledged_at') }}</span>
                <strong class="ui-tabular-nums tw:text-on-surface">{{ $po->acknowledged_at ? $regionalFormatter->timestamp($po->acknowledged_at, 'datetime') : '-' }}</strong>
            </div>
            @if($po->acknowledgement_notes)
                <div class="tw:md:col-span-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3">
                    <span class="tw:text-on-surface-variant tw:font-semibold tw:block">{{ __('purchasing.po_ack.fields.notes') }}</span>
                    <p class="tw:mb-0 tw:mt-1 tw:text-on-surface">{{ $po->acknowledgement_notes }}</p>
                </div>
            @endif
        </div>

        @include('partials.po-acknowledgement-form', [
            'po' => $po,
            'action' => route('supplier.purchase-orders.acknowledge', $po),
            'idPrefix' => 'po-ack',
            'dateFieldId' => 'supplier_promised_date',
            'candidateProposedDate' => $po->supplier_promised_date ?? $po->estimated_arrival,
        ])
    </x-ui.card>

    {{-- Main Content & Sidebar --}}
    <div class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:items-start tw:gap-4 tw:xl:grid-cols-[minmax(0,1fr)_16rem]">
        {{-- Main Column: Materials Table --}}
        <div class="tw:grid tw:min-w-0 tw:gap-4">
            {{-- Supplier Material Progress Section --}}
            @if(isset($itemProjections) && $itemProjections->isNotEmpty())
                @php
                    $updatableProjectionCount = $itemProjections->where('can_update', true)->count();
                @endphp
                <x-ui.data-table
                    :title="__('supplier.copy.supplier_material_progress')"
                    :description="__('supplier.copy.update_operational_manufacturing_and_preparation_status_per_awarded_item_before_shipment_dispatch')"
                    id="sec-material-progress"
                >
                    <x-slot:actions>
                        @if(isset($poSummary))
                            <span class="ui-status-chip ui-status-chip--info tw:whitespace-nowrap">
                                {{ $poSummary['text'] }}
                            </span>
                        @endif
                        @if($updatableProjectionCount > 0)
                            <x-ui.button
                                type="button"
                                variant="primary"
                                size="sm"
                                id="btnBulkUpdateProgress"
                                disabled
                                data-ui-modal-open="#bulkUpdateProgressModal"
                            >
                                <x-ui.icon name="list-checks" size="sm" />
                                <span>{{ __('supplier.copy.update_selected') }} (<span id="bulkUpdateSelectedCount">0</span>)</span>
                            </x-ui.button>
                        @endif
                    </x-slot:actions>

                    <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full">
                            <thead class="tw:text-center">
                                <tr>
                                    @if($updatableProjectionCount > 0)
                                        <th scope="col" class="tw:text-center" style="width: 44px;">
                                            <label class="tw:inline-flex tw:min-w-[28px] tw:min-h-[28px] tw:items-center tw:justify-center tw:cursor-pointer tw:mb-0">
                                                <input
                                                    type="checkbox"
                                                    class="ui-check tw:m-0 ui-focus-ring"
                                                    id="bulkProgressSelectAll"
                                                    aria-label="{{ __('supplier.copy.select_all_updatable_items') }}"
                                                >
                                            </label>
                                        </th>
                                    @endif
                                    <th scope="col" style="width: 35px;">{{ __('supplier.copy.no') }}</th>
                                    <th scope="col" class="tw:text-start">{{ __('supplier.copy.material') }}</th>
                                    <th scope="col">{{ __('supplier.copy.ordered') }}</th>
                                    <th scope="col">{{ __('supplier.copy.accepted') }}</th>
                                    <th scope="col">{{ __('supplier.copy.in_transit') }}</th>
                                    <th scope="col">{{ __('supplier.copy.supplier_controlled') }}</th>
                                    <th scope="col">{{ __('supplier.copy.current_progress') }}</th>
                                    <th scope="col">{{ __('supplier.copy.original_ready_date') }}</th>
                                    <th scope="col">{{ __('supplier.copy.current_estimated_ready') }}</th>
                                    <th scope="col">{{ __('supplier.copy.last_update') }}</th>
                                    <th scope="col" class="tw:text-end ui-sticky-col-right">{{ __('supplier.copy.actions') }}</th>
                                </tr>
                            </thead>
                            {{-- Shift+Click selects the range between two progress checkboxes (checkbox-range-select.js). --}}
                            <tbody data-range-select=".bulk-progress-checkbox">
                                @foreach($itemProjections as $idx => $p)
                                    <tr>
                                        @if($updatableProjectionCount > 0)
                                            <td class="tw:text-center">
                                                @if($p['can_update'])
                                                    <label class="tw:inline-flex tw:min-w-[28px] tw:min-h-[28px] tw:items-center tw:justify-center tw:cursor-pointer tw:mb-0">
                                                        <input
                                                            type="checkbox"
                                                            class="ui-check tw:m-0 ui-focus-ring bulk-progress-checkbox"
                                                            value="{{ $p['award_id'] }}"
                                                            data-material-name="{{ $p['material_name'] }}"
                                                            data-current-rank="{{ \App\Models\PoItemProgressUpdate::STAGE_RANKS[$p['manual_progress_status']] ?? 10 }}"
                                                            aria-label="{{ __('supplier.copy.select_item_for_progress_update', ['material' => $p['material_name']]) }}"
                                                        >
                                                    </label>
                                                @else
                                                    <span class="tw:text-on-surface-variant" aria-hidden="true">—</span>
                                                @endif
                                            </td>
                                        @endif
                                        <td class="tw:text-center tw:text-on-surface-variant ui-tabular-nums">{{ $idx + 1 }}</td>
                                        <td class="tw:text-start ui-col-data-name">
                                            <div class="tw:font-bold tw:text-on-surface">{{ $p['material_name'] }}</div>
                                            @if($p['hs_code'])
                                                <div class="tw:text-on-surface-variant tw:text-ui-xs">{{ __('common.fields.hs_code') }}: {{ $p['hs_code'] }}</div>
                                            @endif
                                        </td>
                                        <td class="tw:text-center ui-tabular-nums tw:font-semibold">{{ $p['ordered_qty'] }} pcs</td>
                                        <td class="tw:text-center ui-tabular-nums tw:text-success tw:font-semibold">{{ $p['accepted_qty'] }} pcs</td>
                                        <td class="tw:text-center ui-tabular-nums tw:text-primary tw:font-semibold">{{ $p['in_transit_qty'] }} pcs</td>
                                        <td class="tw:text-center ui-tabular-nums tw:font-bold">
                                            <x-ui.status-chip :tone="$p['supplier_controlled_qty'] > 0 ? 'info' : 'neutral'" size="sm">
                                                {{ $p['supplier_controlled_qty'] }} pcs
                                            </x-ui.status-chip>
                                        </td>
                                        <td class="tw:text-center">
                                            <span class="ui-status-chip ui-status-chip--{{ $p['progress_tone'] }}">
                                                {{ $p['progress_label'] }}
                                            </span>
                                        </td>
                                        <td class="tw:text-center ui-tabular-nums tw:text-on-surface-variant" title="{{ __('supplier.copy.original_quotation_ready_dispatch_commitment') }}">
                                            {{ $p['original_supplier_ready_date'] ? $regionalFormatter->date(\Carbon\Carbon::parse($p['original_supplier_ready_date'])) : '-' }}
                                        </td>
                                        <td class="tw:text-center ui-tabular-nums tw:font-semibold {{ $p['current_estimated_ready_date'] ? 'tw:text-primary' : 'tw:text-on-surface-variant' }}">
                                            {{ $p['current_estimated_ready_date'] ? $regionalFormatter->date($p['current_estimated_ready_date']) : '-' }}
                                        </td>
                                        <td class="tw:text-center tw:text-on-surface-variant" style="font-size: 0.75rem;">
                                            @if($p['last_progress_update_at'])
                                                <div>{{ $regionalFormatter->timestamp($p['last_progress_update_at'], 'datetime') }}</div>
                                                <div class="tw:text-on-surface-variant">{{ $p['last_updated_by'] ?? __('supplier.copy.supplier') }}</div>
                                            @else
                                                <span class="tw:text-on-surface-variant">{{ __('supplier.copy.no_updates') }}</span>
                                            @endif
                                        </td>
                                        <td class="tw:text-end ui-sticky-col-right">
                                            <div class="tw:inline-flex tw:gap-1 tw:justify-end">
                                                @if($p['can_update'])
                                                    <x-ui.button type="button"
                                                            variant="outline-primary"
                                                            size="sm"
                                                            data-ui-modal-open="#updateProgressModal{{ $p['award_id'] }}">
                                                        {{ __('supplier.copy.update') }}
                                                    </x-ui.button>
                                                @else
                                                    <span class="ui-status-chip ui-status-chip--neutral tw:text-ui-xs" title="{{ __('supplier.copy.all_quantity_is_already_allocated_to_shipment_or_po_is_closed') }}">
                                                        {{ __('supplier.copy.fully_dispatched') }}
                                                    </span>
                                                @endif
                                                <x-ui.button type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        class="btn-view-progress-history"
                                                        data-award-id="{{ $p['award_hashid'] }}"
                                                        data-material-name="{{ $p['material_name'] }}"
                                                        data-history-url="{{ route('supplier.purchase-orders.item-progress.history', ['po_id' => $po, 'award_id' => $p['award']]) }}">
                                                    {{ __('supplier.copy.history') }}
                                                </x-ui.button>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                </x-ui.data-table>
            @endif

            <x-ui.data-table
                :title="__('supplier.copy.ordered_material_breakdown')"
                :description="__('supplier.copy.line_items_consolidated_from_your_accepted_quotation_offers')"
            >
                <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full">
                    <thead class="tw:text-center">
                        <tr>
                            <th scope="col" class="tw:w-10">{{ __('supplier.copy.no') }}</th>
                            <th scope="col" class="tw:text-start">{{ __('supplier.copy.material') }}</th>
                            <th scope="col">{{ __('supplier.copy.reference_no_pr') }}</th>
                            <th scope="col">{{ __('supplier.copy.remark') }}</th>
                            <th scope="col">{{ __('supplier.copy.qty') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('supplier.copy.weight_unit') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('supplier.copy.total_weight') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('supplier.copy.price_kg_c55926') }} ({{ $po->currency }})</th>
                            <th scope="col" class="tw:text-end">{{ __('supplier.copy.amount_plain') }} ({{ $po->currency }})</th>
                            <th scope="col" class="tw:text-end">{{ __('supplier.copy.amount_idr') }}</th>
                        </tr>
                    </thead>
                    @php
                        $totalAmount = 0;
                        $totalIdr = 0;
                        // I-15: ordered qty/KG/amount per line from the single resolver.
                        $orderedLinesByItem = $po->orderedLines()->keyBy(fn ($line) => $line->quotationItem->id);
                        $totalIdrUnavailable = false;
                        $no = 1;
                        $poRemark = trim((string) $po->notes);
                    @endphp
                    @foreach($po->commercialQuotations() as $quotation)
                        @php
                            $rate = $quotationRates[$quotation->id] ?? null;
                            // Q4C: IDR identity or snapshot rate; never an invented 1.
                            $lineRate = strtoupper((string) $quotation->currency) === 'IDR' ? 1.0 : ($rate && (float) $rate->rate_to_idr > 0 ? (float) $rate->rate_to_idr : null);
                            // Line figures once per group: the rows and the PR subtotal read the same values.
                            $groupLines = $quotation->items->mapWithKeys(function ($item) use ($orderedLinesByItem, $lineRate) {
                                $orderedLine = $orderedLinesByItem->get($item->id);
                                $amount = $orderedLine ? (float) $orderedLine->amount : $item->resolved_amount;

                                return [$item->id => ['ordered' => $orderedLine, 'amount' => $amount, 'idr' => $lineRate === null ? null : $amount * $lineRate]];
                            });
                            $isGrouped = $po->quotations->count() > 1;
                            $groupBodyId = 'poItemsGroup'.$loop->index;
                        @endphp
                        @if($isGrouped)
                            <tbody class="ui-po-group-banner">
                                @include('procurement._po_group_banner_row', [
                                    'groupBodyId' => $groupBodyId,
                                    'prNumber' => $quotation->purchaseRequisition->pr_number ?? null,
                                    'periodLabel' => null,
                                    'rateText' => $rate ? __('supplier.copy.exchange_rate_value').': 1 '.$quotation->currency.' = Rp '.$regionalFormatter->groupedDecimal($rate->rate_to_idr) : null,
                                    'itemCount' => $quotation->items->count(),
                                    'subtotal' => $groupLines->sum('amount'),
                                    'currency' => $quotation->currency,
                                    'subtotalIdr' => $lineRate === null ? null : $groupLines->sum('idr'),
                                    'leadColspan' => 8,
                                    'trailColspan' => 0,
                                    'rowClass' => 'tw:bg-primary-container tw:text-primary-container-foreground tw:text-ui-xs',
                                ])
                            </tbody>
                        @endif
                        <tbody @if($isGrouped) id="{{ $groupBodyId }}" data-group-body @endif>
                            @foreach($quotation->items as $item)
                                @php
                                    $orderedLine = $groupLines[$item->id]['ordered'];
                                    $amount = $groupLines[$item->id]['amount'];
                                    $idr = $groupLines[$item->id]['idr'];
                                    $totalAmount += $amount;
                                    if ($idr === null) { $totalIdrUnavailable = true; } else { $totalIdr += $idr; }
                                @endphp
                                <tr>
                                    <td class="tw:text-center tw:text-on-surface-variant ui-tabular-nums">{{ $no++ }}</td>
                                    <td class="tw:text-start tw:text-on-surface ui-col-data-name">
                                        <div class="tw:font-bold">{{ $item->prItem->material_name }}</div>
                                        @if($item->is_available)
                                            <div class="tw:text-on-surface-variant tw:text-ui-xs">{{ __('common.final_copy.offer') }} {{ $item->available_dimension_label }}</div>
                                        @else
                                            <span class="ui-status-chip ui-status-chip--error tw:mt-0.5">{{ __('supplier.copy.not_available') }}</span>
                                        @endif
                                    </td>
                                    <td class="tw:text-start">
                                        @if($quotation->purchaseRequisition)
                                            <a href="{{ route('supplier.quotations.show', $quotation) }}" class="tw:text-primary tw:font-semibold tw:no-underline tw:inline-flex tw:items-center tw:gap-1" title="{{ __('supplier.copy.open_related_quotation') }}">
                                                <span>{{ $quotation->purchaseRequisition->pr_number ?? '-' }}</span>
                                            <x-ui.icon name="external-link" size="sm" />
                                            </a>
                                        @else
                                            -
                                        @endif
                                    </td>
                                    <td class="tw:text-start ui-col-data-name">
                                        @if($poRemark !== '')
                                            <span class="tw:inline-block tw:truncate tw:text-on-surface-variant tw:max-w-[180px]" data-ui-tooltip="{{ $poRemark }}" data-ui-tooltip-when="overflow">
                                                {{ \Illuminate\Support\Str::limit($poRemark, 40) }}
                                            </span>
                                        @else
                                            <span class="tw:text-on-surface-variant">-</span>
                                        @endif
                                    </td>
                                    <td class="tw:text-center tw:font-bold ui-tabular-nums">
                                        @if($item->is_available)
                                            {{ $orderedLine?->qty ?? $item->available_qty ?? $item->prItem->quantity_value }}
                                            @include('procurement._ordered_delta', ['ordered' => $orderedLine?->qty, 'requested' => $item->prItem?->quantity_value])
                                        @else
                                            <span class="ui-status-chip ui-status-chip--error">{{ __('supplier.copy.not_available') }}</span>
                                        @endif
                                    </td>
                                    <td class="tw:text-end ui-tabular-nums tw:text-on-surface-variant">
                                        {{ $item->is_available ? $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($item->offered_weight_per_unit ?? $item->prItem->weight_needed), 'decimal') : '—' }}
                                        @if($item->is_available && $item->is_estimated_weight)<span class="ui-status-chip ui-status-chip--warning tw:ms-1">{{ __('supplier.copy.est_weight') }}</span>@endif
                                    </td>
                                    <td class="tw:text-end tw:font-bold tw:text-primary ui-tabular-nums">{{ $item->is_available ? $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($orderedLine?->kg ?? $item->offered_total_weight ?? $item->prItem->total_weight), 'decimal') : '—' }}</td>
                                    <td class="tw:text-end ui-tabular-nums">
                                        {{ $regionalFormatter->groupedDecimal($item->price_per_kg, 4) }}
                                    </td>
                                    <td class="tw:text-end tw:font-semibold ui-tabular-nums">{{ $item->is_available ? $regionalFormatter->groupedDecimal($amount) : '—' }}</td>
                                    <td class="tw:text-end tw:font-bold tw:text-on-surface ui-tabular-nums">{{ ! $item->is_available ? '—' : ($idr === null ? '— ('.__('purchasing.copy.exchange_rate_unavailable').')' : 'Rp '.$regionalFormatter->groupedDecimal($idr)) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                    <tfoot class="tw:bg-surface-container tw:font-bold tw:border-t tw:border-outline-variant">
                        <tr>
                            <td colspan="8" class="tw:text-end tw:text-on-surface">{{ __('common.fields.total') }}</td>
                            <td class="tw:text-end tw:text-on-surface ui-tabular-nums">{{ $regionalFormatter->groupedDecimal($totalAmount) }} {{ $po->currency }}</td>
                            <td class="tw:text-end tw:text-primary ui-tabular-nums tw:text-ui-base">{{ $totalIdrUnavailable ? '— ('.__('purchasing.copy.exchange_rate_unavailable').')' : 'Rp '.$regionalFormatter->groupedDecimal($totalIdr) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </x-ui.data-table>
        </div>

        {{-- Sidebar Column: Details & Claim Notice --}}
        <aside class="tw:grid tw:min-w-0 tw:gap-4" aria-label="{{ __('purchasing.copy.po_operations_and_timeline') }}">
            @php
                $pendingClaim = $po->materialClaims->where('status', 'pending')->sortByDesc('created_at')->first();
                $latestClaim = $po->materialClaims->sortByDesc('created_at')->first();
            @endphp

            @if($pendingClaim || $latestClaim)
                <x-ui.card :title="__('supplier.copy.material_claim_notice')" class="tw:border-error">
                    <x-slot:actions>
                        <span class="ui-status-chip {{ $pendingClaim ? 'ui-status-chip--error' : 'ui-status-chip--neutral' }}">
                            {{ $pendingClaim ? __('supplier.copy.action_required') : __('supplier.copy.claim_logged') }}
                        </span>
                    </x-slot:actions>

                    @if($pendingClaim)
                        <p class="tw:text-on-surface-variant tw:text-ui-xs tw:mb-3">
                            {{ __('supplier.copy.adasi_quality_control_has_submitted_an_ng_defect_claim_for_this_order_please_respond_before_the_dead') }}
                        </p>
                        <x-ui.button :href="route('supplier.claims.show', $pendingClaim)" variant="danger" size="sm" class="tw:w-full">
                            <x-ui.icon name="reply" size="sm" />
                            <span>{{ __('supplier.copy.respond_to_claim') }}</span>
                        </x-ui.button>
                    @else
                        <p class="tw:text-on-surface-variant tw:text-ui-xs tw:mb-3">
                            {{ __('supplier.copy.this_purchase_order_has_historical_claim_resolutions_recorded') }}
                        </p>
                        <x-ui.button :href="route('supplier.claims.show', $latestClaim)" variant="outline" size="sm" class="tw:w-full">
                            <x-ui.icon name="octagon-alert" size="sm" />
                            <span>{{ __('supplier.copy.view_claim_history') }}</span>
                        </x-ui.button>
                    @endif
                </x-ui.card>
            @endif

            {{-- PO Commercial Parameters --}}
            <x-ui.card :title="__('supplier.copy.order_information')">
                <div class="tw:grid tw:gap-2.5">
                    <div class="tw:p-2.5 tw:bg-surface-container tw:border tw:border-outline-variant tw:rounded-ui-md">
                        <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('supplier.copy.reference_no_pr') }}</div>
                        <div class="tw:font-bold tw:text-primary tw:text-ui-sm tw:mt-0.5">{{ $po->pr_reference }}</div>
                    </div>
                    <div class="tw:p-2.5 tw:bg-surface-container tw:border tw:border-outline-variant tw:rounded-ui-md">
                        <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('supplier.copy.currency') }}</div>
                        <div class="tw:font-bold tw:text-on-surface tw:text-ui-sm tw:mt-0.5">{{ $po->currency }}</div>
                    </div>
                    <div class="tw:p-2.5 tw:bg-surface-container tw:border tw:border-outline-variant tw:rounded-ui-md">
                        <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('supplier.copy.order_remarks') }}</div>
                        <div class="tw:text-on-surface tw:text-ui-xs tw:mt-0.5">{{ $po->notes ?: __('supplier.copy.no_special_notes_recorded') }}</div>
                    </div>
                </div>
            </x-ui.card>

            {{-- Read-Only Customs Documents Tracking --}}
            <x-ui.card :title="__('supplier.copy.customs_documentation_progress')" :description="__('supplier.copy.document_status_synchronized_with_your_shipments')">
                @php
                    $customsSummary = $customsSummary ?? $po->customsDocumentationSummary();
                    $docIcons = [
                        'invoice' => 'receipt',
                        'bl' => 'truck',
                        'packing_list' => 'list-checks',
                        'form_e' => 'file-badge',
                    ];
                    $statusLabels = [
                        'pending' => __('supplier.copy.not_available'),
                        'received' => \App\Support\StatusHelper::shipmentDocLabel('received'),
                        'verified' => __('supplier.copy.verified'),
                        'issued' => __('supplier.copy.issued'),
                        'processing' => __('supplier.copy.processing'),
                        'done' => __('supplier.copy.completed')
                    ];
                @endphp
                <div class="tw:grid tw:gap-2.5">
                    @foreach($customsSummary as $docType => $item)
                        @php
                            $chipClasses = match($item['status']) {
                                'pending' => 'ui-status-chip--neutral',
                                'received', 'issued', 'processing' => 'ui-status-chip--info',
                                'verified', 'done' => 'ui-status-chip--success',
                                default => 'ui-status-chip--neutral'
                            };
                            $shipmentDocs = collect($item['shipment_documents'] ?? []);
                            $uploadedShipmentDocs = $shipmentDocs->filter(fn($sd) => !empty($sd['attachment']));
                        @endphp
                        <div class="tw:border tw:border-outline-variant/70 tw:bg-surface tw:rounded-lg tw:p-3 tw:text-ui-xs tw:shadow-2xs">
                            <div class="tw:flex tw:items-center tw:justify-between tw:gap-2">
                                <div class="tw:flex tw:items-center tw:gap-2 tw:min-w-0">
                                    <x-ui.icon :name="$docIcons[$docType] ?? 'file-text'" size="sm" class="{{ $item['status'] === 'pending' ? 'tw:text-on-surface-variant' : 'tw:text-primary' }} tw:shrink-0" />
                                    <span class="tw:font-semibold tw:text-on-surface tw:truncate">{{ $item['label'] }}</span>
                                </div>
                                <span class="ui-status-chip {{ $chipClasses }} tw:shadow-2xs tw:shrink-0">
                                    {{ $statusLabels[$item['status']] ?? \App\Support\StatusHelper::shipmentDocLabel($item['status']) }}
                                </span>
                            </div>

                            @if($uploadedShipmentDocs->isNotEmpty())
                                <div class="tw:mt-2.5 tw:pt-2.5 tw:border-t tw:border-outline-variant/60 tw:grid tw:gap-1.5">
                                    @foreach($uploadedShipmentDocs as $sDoc)
                                        <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:bg-surface-container-low tw:px-2.5 tw:py-1.5 tw:rounded-md tw:border tw:border-outline-variant/70">
                                            <a href="{{ route('supplier.shipments.show', $sDoc['shipment']) }}" class="tw:text-primary tw:font-semibold tw:no-underline tw:inline-flex tw:items-center tw:gap-1.5 tw:truncate tw:min-w-0 tw:hover:underline" data-ui-tooltip="{{ __('common.final_review.open_shipment', ['number' => $sDoc['shipment_number']]) }}" data-ui-tooltip-when="overflow">
                                                <x-ui.icon name="truck" size="sm" class="tw:shrink-0" />
                                                <span class="tw:truncate" data-ui-tooltip-measure>{{ $sDoc['shipment_number'] }}</span>
                                            </a>
                                            <x-ui.button :href="route('attachments.show', $sDoc['attachment'])" target="_blank" variant="outline-primary" size="sm" class="tw:shrink-0" :title="__('common.actions.view').' '.$sDoc['attachment']->file_name">
                                                <x-ui.icon name="file-text" size="sm" />
                                                <span>{{ __('supplier.copy.view') }}</span>
                                            </x-ui.button>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </x-ui.card>
        </aside>
    </div>
</div>

{{-- Modals for Progress Updates --}}
@if(isset($itemProjections))
    @foreach($itemProjections as $p)
        @if($p['can_update'])
            <dialog class="ui-native-dialog" id="updateProgressModal{{ $p['award_id'] }}" aria-labelledby="updateProgressModalLabel{{ $p['award_id'] }}" closedby="any">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <form method="POST" action="{{ route('supplier.purchase-orders.item-progress.update', ['po_id' => $po, 'award_id' => $p['award']]) }}" class="progress-update-form">
                            @csrf
                            <div class="modal-header">
                                <h2 class="modal-title tw:text-ui-base tw:font-bold" id="updateProgressModalLabel{{ $p['award_id'] }}">
                                    {{ __('common.final_review.update_progress', ['material' => $p['material_name']]) }}
                                </h2>
                                <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('supplier.copy.close') }}"></button>
                            </div>
                            <div class="modal-body">
                                <div class="ui-alert tw:flex tw:items-start tw:gap-2 tw:rounded-ui-md tw:border tw:border-primary/40 tw:bg-primary-container tw:text-primary-container-foreground tw:py-2.5 tw:px-3 tw:text-ui-xs tw:mb-3 tw:text-pretty">
                                    <x-ui.icon name="info" size="sm" class="tw:mt-0.5 tw:shrink-0 tw:text-primary" />
                                    <span>{{ __('supplier.copy.this_update_applies_to') }} <strong>{{ $p['supplier_controlled_qty'] }} pcs</strong> {{ __('supplier.copy.currently_under_supplier_control') }}</span>
                                </div>

                                <div class="tw:mb-3">
                                    <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('supplier.copy.progress_status') }} <span class="tw:text-error">*</span></label>
                                    <select name="status" class="ui-select ui-select--sm progress-status-select" data-current-rank="{{ \App\Models\PoItemProgressUpdate::STAGE_RANKS[$p['manual_progress_status']] ?? 10 }}" required>
                                        {{-- E3: the stage before production is automatic ("Order Confirmed" when the PO is created, incl. legacy awaiting_confirmation rows). --}}
                                        @unless(in_array($p['manual_progress_status'], \App\Models\PoItemProgressUpdate::SUPPLIER_UPDATABLE_STATUSES, true))
                                            <option value="" selected disabled>{{ __('supplier.copy.order_confirmed') }}</option>
                                        @endunless
                                        <option value="material_preparation" {{ $p['manual_progress_status'] === 'material_preparation' ? 'selected' : '' }}>{{ __('supplier.copy.material_preparation') }}</option>
                                        <option value="on_production" {{ $p['manual_progress_status'] === 'on_production' ? 'selected' : '' }}>{{ __('supplier.copy.on_production') }}</option>
                                        <option value="ready_to_ship" {{ $p['manual_progress_status'] === 'ready_to_ship' ? 'selected' : '' }}>{{ __('supplier.copy.ready_to_ship') }}</option>
                                    </select>
                                </div>

                                <div class="tw:mb-3">
                                    <x-ui.date-picker
                                        name="estimated_ready_date"
                                        id="estimated_ready_date_{{ $p['award_id'] }}"
                                        :label="__('supplier.copy.current_estimated_ready_date')"
                                        value="{{ optional($p['current_estimated_ready_date'])->format('Y-m-d') }}"
                                        :helper="__('supplier.copy.estimated_forecast_for_when_outstanding_material_will_be_ready_for_dispatch')"
                                    />
                                </div>

                                <div class="tw:mb-3">
                                    <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                        {{ __('supplier.copy.progress_note_reason') }} <span class="backward-required-marker tw:text-error tw:hidden">*</span>
                                    </label>
                                    <textarea name="note" class="ui-textarea progress-note-input" rows="3" placeholder="{{ __('supplier.copy.provide_details_about_current_stage_or_operational_updates') }}"></textarea>
                                    <div class="backward-notice ui-alert tw:flex tw:items-start tw:gap-2 tw:rounded-ui-md tw:border tw:border-warning/40 tw:bg-warning-container tw:text-warning-container-foreground tw:py-2 tw:px-3 tw:text-ui-xs tw:mt-1.5 tw:text-pretty tw:hidden">
                                        <x-ui.icon name="triangle-alert" size="sm" class="tw:mt-0.5 tw:shrink-0 tw:text-warning" />
                                        <span>{{ __('supplier.copy.a_note_reason_is_required_because_progress_is_moving_backward') }}</span>
                                    </div>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('supplier.copy.cancel') }}</x-ui.button>
                                <x-ui.button type="submit" variant="primary" size="sm">{{ __('supplier.copy.save_progress_update') }}</x-ui.button>
                            </div>
                        </form>
                    </div>
                </div>
            </dialog>
        @endif
    @endforeach
@endif

@if(isset($itemProjections) && $itemProjections->where('can_update', true)->isNotEmpty())
    {{-- Bulk Progress Update Modal --}}
    <dialog class="ui-native-dialog" id="bulkUpdateProgressModal" aria-labelledby="bulkUpdateProgressModalLabel" closedby="any">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" action="{{ route('supplier.purchase-orders.item-progress.bulk-update', ['po_id' => $po]) }}" id="bulkProgressUpdateForm">
                    @csrf
                    <div id="bulkUpdateAwardInputs"></div>
                    <div class="modal-header">
                        <h2 class="modal-title tw:text-ui-base tw:font-bold" id="bulkUpdateProgressModalLabel">
                            {{ __('supplier.copy.bulk_update_material_progress') }}
                        </h2>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('supplier.copy.close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <div class="ui-alert tw:rounded-ui-md tw:border tw:border-primary/40 tw:bg-primary-container tw:text-primary-container-foreground tw:py-2.5 tw:px-3 tw:text-ui-xs tw:mb-3" role="status" aria-live="polite">
                            <div class="tw:flex tw:items-start tw:gap-2">
                                <x-ui.icon name="info" size="sm" class="tw:mt-0.5 tw:shrink-0 tw:text-primary" />
                                <div>
                                    <div id="bulkUpdateSummaryText" class="tw:font-semibold tw:text-pretty"></div>
                                    <ul id="bulkUpdateSelectedList" class="tw:mb-0 tw:mt-1 tw:ps-3"></ul>
                                </div>
                            </div>
                        </div>

                        <div class="tw:mb-3">
                            <label for="bulkProgressStatus" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('supplier.copy.progress_status') }} <span class="tw:text-error" aria-hidden="true">*</span>
                            </label>
                            <select name="status" id="bulkProgressStatus" class="ui-select ui-select--sm" required>
                                <option value="" selected disabled>{{ __('supplier.copy.select_progress_status') }}</option>
                                <option value="material_preparation">{{ __('supplier.copy.material_preparation') }}</option>
                                <option value="on_production">{{ __('supplier.copy.on_production') }}</option>
                                <option value="ready_to_ship">{{ __('supplier.copy.ready_to_ship') }}</option>
                            </select>
                        </div>

                        <div class="tw:mb-3">
                            <x-ui.date-picker
                                name="estimated_ready_date"
                                id="bulk_estimated_ready_date"
                                :label="__('supplier.copy.current_estimated_ready_date')"
                                value=""
                                :helper="__('supplier.copy.leave_blank_to_keep_existing_estimated_ready_date')"
                            />
                        </div>

                        <div class="tw:mb-3">
                            <label for="bulkProgressNote" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('supplier.copy.progress_note_reason') }} <span id="bulkBackwardRequiredMarker" class="tw:text-error tw:hidden" aria-hidden="true">*</span>
                            </label>
                            <textarea name="note" id="bulkProgressNote" class="ui-textarea" rows="3" placeholder="{{ __('supplier.copy.provide_details_about_current_stage_or_operational_updates') }}"></textarea>
                            <div id="bulkBackwardNotice" class="ui-alert tw:flex tw:items-start tw:gap-2 tw:rounded-ui-md tw:border tw:border-warning/40 tw:bg-warning-container tw:text-warning-container-foreground tw:py-2 tw:px-3 tw:text-ui-xs tw:mt-1.5 tw:text-pretty tw:hidden" role="status" aria-live="polite">
                                <x-ui.icon name="triangle-alert" size="sm" class="tw:mt-0.5 tw:shrink-0 tw:text-warning" />
                                <span>{{ __('supplier.copy.backward_bulk_progress_notice') }}</span>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('supplier.copy.cancel') }}</x-ui.button>
                        <x-ui.button type="submit" variant="primary" size="sm" id="bulkProgressSubmitBtn">{{ __('supplier.copy.save_progress_update') }}</x-ui.button>
                    </div>
                </form>
            </div>
        </div>
    </dialog>
@endif

{{-- Shared Progress History Modal --}}
<dialog class="ui-native-dialog" id="progressHistoryModal" aria-labelledby="progressHistoryModalLabel" closedby="any">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title tw:text-ui-base tw:font-bold" id="progressHistoryModalLabel">
                    {{ __('supplier.copy.material_progress_history') }}
                </h2>
                <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('supplier.copy.close') }}"></button>
            </div>
            <div class="modal-body" id="progressHistoryModalBody">
                <x-ui.inline-loader :label="__('supplier.copy.loading_history')" class="tw:py-6" />
            </div>
            <div class="modal-footer">
                <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('supplier.copy.close') }}</x-ui.button>
            </div>
        </div>
    </div>
</dialog>

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function() {
    const STAGE_RANKS = {
        'awaiting_confirmation': 10,
        'order_confirmed': 20,
        'material_preparation': 30,
        'on_production': 40,
        'ready_to_ship': 50,
    };

    document.querySelectorAll('.progress-status-select').forEach(select => {
        select.addEventListener('change', function() {
            const form = this.closest('form');
            const currentRank = parseInt(this.dataset.currentRank, 10) || 10;
            const newRank = STAGE_RANKS[this.value] || 10;
            const isBackward = newRank < currentRank;

            const noteInput = form.querySelector('.progress-note-input');
            const notice = form.querySelector('.backward-notice');
            const marker = form.querySelector('.backward-required-marker');

            if (isBackward) {
                notice?.classList.remove('tw:hidden');
                marker?.classList.remove('tw:hidden');
                noteInput?.setAttribute('required', 'required');
            } else {
                notice?.classList.add('tw:hidden');
                marker?.classList.add('tw:hidden');
                noteInput?.removeAttribute('required');
            }
        });
    });

    const bulkSelectAll = document.getElementById('bulkProgressSelectAll');
    const bulkCheckboxes = Array.from(document.querySelectorAll('.bulk-progress-checkbox'));
    const bulkTriggerBtn = document.getElementById('btnBulkUpdateProgress');
    const bulkSelectedCountEl = document.getElementById('bulkUpdateSelectedCount');
    const bulkModalEl = document.getElementById('bulkUpdateProgressModal');
    const bulkAwardInputsEl = document.getElementById('bulkUpdateAwardInputs');
    const bulkSummaryTextEl = document.getElementById('bulkUpdateSummaryText');
    const bulkSelectedListEl = document.getElementById('bulkUpdateSelectedList');
    const bulkStatusSelect = document.getElementById('bulkProgressStatus');
    const bulkNoteInput = document.getElementById('bulkProgressNote');
    const bulkBackwardNotice = document.getElementById('bulkBackwardNotice');
    const bulkBackwardMarker = document.getElementById('bulkBackwardRequiredMarker');
    const bulkSummaryTemplate = @json(__('supplier.copy.bulk_update_applies_to_items'));

    function getCheckedBulkItems() {
        return bulkCheckboxes.filter(cb => cb.checked);
    }

    function syncBulkBackwardState() {
        if (!bulkStatusSelect) return;
        const selectedStatus = bulkStatusSelect.value;
        const checked = getCheckedBulkItems();
        if (!selectedStatus || checked.length === 0) {
            bulkBackwardNotice?.classList.add('tw:hidden');
            bulkBackwardMarker?.classList.add('tw:hidden');
            bulkNoteInput?.removeAttribute('required');
            return;
        }

        const newRank = STAGE_RANKS[selectedStatus] || 10;
        const isAnyBackward = checked.some(cb => (parseInt(cb.dataset.currentRank, 10) || 10) > newRank);

        if (isAnyBackward) {
            bulkBackwardNotice?.classList.remove('tw:hidden');
            bulkBackwardMarker?.classList.remove('tw:hidden');
            bulkNoteInput?.setAttribute('required', 'required');
        } else {
            bulkBackwardNotice?.classList.add('tw:hidden');
            bulkBackwardMarker?.classList.add('tw:hidden');
            bulkNoteInput?.removeAttribute('required');
        }
    }

    function syncBulkSelectionState() {
        const checked = getCheckedBulkItems();
        const count = checked.length;

        if (bulkSelectedCountEl) {
            bulkSelectedCountEl.textContent = String(count);
        }
        if (bulkTriggerBtn) {
            bulkTriggerBtn.disabled = count === 0;
        }
        if (bulkSelectAll && bulkCheckboxes.length > 0) {
            bulkSelectAll.checked = count === bulkCheckboxes.length;
            bulkSelectAll.indeterminate = count > 0 && count < bulkCheckboxes.length;
        }

        if (bulkAwardInputsEl) {
            bulkAwardInputsEl.replaceChildren(...checked.map(cb => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'award_ids[]';
                input.value = cb.value;
                return input;
            }));
        }

        if (bulkSummaryTextEl) {
            bulkSummaryTextEl.textContent = bulkSummaryTemplate.replace(':count', String(count));
        }

        if (bulkSelectedListEl) {
            bulkSelectedListEl.replaceChildren(...checked.map(cb => {
                const li = document.createElement('li');
                li.textContent = cb.dataset.materialName || '';
                return li;
            }));
        }

        syncBulkBackwardState();
    }

    if (bulkSelectAll) {
        bulkSelectAll.addEventListener('change', function() {
            const shouldCheck = this.checked;
            bulkCheckboxes.forEach(cb => {
                cb.checked = shouldCheck;
            });
            syncBulkSelectionState();
        });
    }

    bulkCheckboxes.forEach(cb => {
        cb.addEventListener('change', syncBulkSelectionState);
    });

    if (bulkStatusSelect) {
        bulkStatusSelect.addEventListener('change', syncBulkBackwardState);
    }

    if (bulkModalEl) {
        bulkModalEl.addEventListener('adasi:modal-show', syncBulkSelectionState);
    }

    syncBulkSelectionState();

    function renderProgressHistoryRows(history) {
        const allowedTones = ['success', 'info', 'warning', 'neutral'];
        const wrapper = document.createElement('div');
        wrapper.className = 'tw:space-y-3';

        function textElement(tagName, className, value) {
            const element = document.createElement(tagName);
            if (className) element.className = className;
            element.textContent = value === null || value === undefined ? '' : String(value);
            return element;
        }

        function appendText(parent, value) {
            parent.appendChild(textElement('span', '', value));
        }

        history.forEach(item => {
            const row = textElement('div', 'tw:p-3 tw:rounded-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:text-ui-xs', '');
            const header = textElement('div', 'tw:flex tw:justify-between tw:items-center tw:mb-1', '');
            const tone = allowedTones.includes(item.status_tone) ? item.status_tone : 'neutral';
            const status = textElement('span', `ui-status-chip ui-status-chip--${tone} tw:font-bold`, item.status_label);
            const timestamp = textElement('span', 'tw:text-on-surface-variant', item.created_at_display || '-');
            header.append(status, timestamp);

            const details = textElement('div', 'tw:text-on-surface-variant tw:mb-1', '');
            details.appendChild(textElement('strong', '', @json(__('supplier.copy.supplier_controlled_qty_snapshot'))));
            appendText(details, ` ${item.supplier_controlled_qty_snapshot} pcs`);
            if (item.estimated_ready_date_display) {
                appendText(details, ' • ');
                details.appendChild(textElement('strong', '', @json(__('supplier.copy.estimated_ready'))));
                appendText(details, ` ${item.estimated_ready_date_display}`);
            }
            appendText(details, ' • ');
            details.appendChild(textElement('strong', '', @json(__('supplier.copy.updated_by'))));
            appendText(details, ` ${item.updated_by ?? @json(__('supplier.copy.supplier_user'))}`);

            row.append(header, details);
            if (item.note) {
                const note = textElement('div', 'tw:p-2 tw:rounded-sm tw:bg-surface tw:border tw:border-outline-variant tw:text-on-surface tw:mt-1', '');
                note.appendChild(textElement('em', '', `"${item.note}"`));
                row.appendChild(note);
            }
            wrapper.appendChild(row);
        });

        return wrapper;
    }

    document.querySelectorAll('.btn-view-progress-history').forEach(btn => {
        btn.addEventListener('click', function() {
            const materialName = this.dataset.materialName;
            const historyUrl = this.dataset.historyUrl;
            const modalEl = document.getElementById('progressHistoryModal');
            const titleEl = document.getElementById('progressHistoryModalLabel');
            const bodyEl = document.getElementById('progressHistoryModalBody');

            titleEl.textContent = window.AdasiI18n.t('purchasing.js.progress_history', { material: materialName });
            const loadingLabel = window.AdasiI18n.t('purchasing.js.loading_history');
            const inlineLoader = window.AdasiLoader?.createInlineLoader?.(loadingLabel);
            if (inlineLoader) {
                bodyEl.replaceChildren(inlineLoader);
            } else {
                bodyEl.innerHTML = '<div class="ui-inline-loading" role="status" aria-live="polite"><div class="ui-inline-loading__pill"><span class="ui-spinner" aria-hidden="true"></span><span class="ui-inline-loading__text"></span></div></div>';
                bodyEl.querySelector('.ui-inline-loading__text').textContent = loadingLabel;
            }

            window.AdasiModal?.getOrCreateInstance?.(modalEl)?.show(this);

            fetch(historyUrl, {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(res => res.json())
            .then(data => {
                if (!data.history || data.history.length === 0) {
                    bodyEl.innerHTML = '<div class="tw:text-center tw:py-4 tw:text-on-surface-variant">' + window.AdasiI18n.t('purchasing.js.no_progress') + '</div>';
                    return;
                }

                bodyEl.replaceChildren(renderProgressHistoryRows(data.history));
            })
            .catch(() => {
                bodyEl.innerHTML = '<div class="tw:rounded-ui-sm tw:border tw:border-error tw:bg-error-container tw:text-on-error-container tw:text-ui-xs tw:py-2 tw:px-3">' + window.AdasiI18n.t('purchasing.js.history_failed') + '</div>';
            });
        });
    });
});
</script>
@endpush
@endsection
