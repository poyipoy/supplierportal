@extends('layouts.app')

@section('title', __('purchasing.titles.po_detail', ['number' => $po->po_number]))
@section('page-title', __('supplier.copy.purchase_order_details'))

@section('content')
@php
    $firstPr = $po->quotations->map(fn ($q) => $q->purchaseRequisition)->filter()->first();
    $hasMaterialProgress = isset($itemProjections) && $itemProjections->isNotEmpty();
    $updatableProjectionCount = $hasMaterialProgress ? $itemProjections->where('can_update', true)->count() : 0;
    $customsSummary = $customsSummary ?? $po->customsDocumentationSummary();
    $customsProgress = $customsProgress ?? $po->customsDocumentationProgress();
    $pendingClaim = $po->materialClaims->where('status', 'pending')->sortByDesc('created_at')->first();
    $latestClaim = $po->materialClaims->sortByDesc('created_at')->first();
    $hasClaimTab = (bool) ($pendingClaim || $latestClaim);
    $contractHasErrors = $errors->hasAny(['sales_contract_file', 'sales_contract_notes', 'supplier_promised_date', 'acknowledgement_notes', 'mode']);

    // Top pane: the PO's own record. Contract opens first only when a form there failed validation.
    $topTabs = [
        ['id' => 'po-order', 'label' => __('purchasing.po_record.tab_order')],
        ['id' => 'po-contract', 'label' => __('purchasing.po_record.tab_contract')],
    ];
    $topActive = $contractHasErrors ? 'po-contract' : 'po-order';

    // Bottom pane: satellites (1:N collections and history).
    $bottomTabs = [['id' => 'po-materials', 'label' => __('purchasing.copy.materials_commercials')]];
    if ($hasMaterialProgress) {
        $bottomTabs[] = ['id' => 'po-progress', 'label' => __('purchasing.copy.material_progress'), 'count' => $itemProjections->count()];
    }
    $bottomTabs[] = ['id' => 'po-documents', 'label' => __('purchasing.copy.import_documents')];
    if ($hasClaimTab) {
        $bottomTabs[] = ['id' => 'po-claims', 'label' => __('supplier.copy.material_claim_notice'), 'count' => $po->materialClaims->count(), 'tone' => $pendingClaim ? 'error' : null];
    }
    $bottomTabs[] = ['id' => 'po-timeline', 'label' => __('common.record_workspace.tab_timeline')];
    $bottomActive = $pendingClaim ? 'po-claims' : 'po-materials';

    // Timeline: the former 4-key date strip, as label/value rows with a state.
    $arrived = (bool) $po->actual_arrival;
    $stateDone = ['tone' => 'success', 'label' => __('common.record_workspace.step_done')];
    $statePending = ['tone' => 'neutral', 'label' => __('common.record_workspace.step_pending')];
    $timeline = [
        [
            'label' => __('purchasing.po_record.pr_created'),
            'detail' => $firstPr?->created_at ? $regionalFormatter->timestamp($firstPr->created_at, 'date') : '-',
            'state' => $firstPr?->created_at ? $stateDone : $statePending,
        ],
        [
            'label' => __('purchasing.copy.po_created'),
            'detail' => $regionalFormatter->timestamp($po->created_at, 'date'),
            'state' => $stateDone,
        ],
        [
            'label' => __('purchasing.po_record.target_arrival'),
            'detail' => ($po->estimated_arrival ? $regionalFormatter->date($po->estimated_arrival) : '-').' · '.__('supplier.copy.purchasing_target_at_adsi'),
            'state' => $arrived ? $stateDone : ($po->is_overdue ? ['tone' => 'error', 'label' => __('supplier.copy.overdue')] : $statePending),
        ],
        [
            'label' => __('purchasing.po_record.actual_arrival'),
            'detail' => $arrived ? $regionalFormatter->date($po->actual_arrival) : '-',
            'state' => $arrived ? $stateDone : ['tone' => 'info', 'label' => __('supplier.copy.in_transit')],
        ],
    ];
@endphp

<x-ui.record-workspace
    id="supplier-po-ws"
    storage-key="supplier.po"
    :top-tabs="$topTabs"
    :top-active="$topActive"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="$po->po_number"
            :eyebrow="__('supplier.copy.supplier_purchase_order')"
            :description="__('supplier.copy.review_commercial_parameters_ordered_material_lines_customs_documentation_progress_and_quality_claim')"
            :breadcrumbs="[
                __('purchasing.breadcrumbs.dashboard') => route('supplier.dashboard'),
                __('purchasing.breadcrumbs.purchase_orders') => route('supplier.purchase-orders.index'),
                $po->po_number => null,
            ]"
            :record-nav="$recordNav ?? null"
            menu-id="supplier-po-menu"
        >
            <x-slot:status>
                <x-status-badge type="po" :status="$po->status" :is-overdue="$po->is_overdue" :has-active-shipments="$po->hasActiveShipments()" />
            </x-slot:status>
            <x-slot:references>
                <x-ui.grid-command-item
                    icon="git-branch"
                    data-smart-panel-trigger
                    data-entity-type="import-po"
                    :data-entity-hash="$po->hashid"
                    :data-smart-panel-url="\App\Support\PortalPath::routePath('context-panel.show', ['entityType' => 'import-po', 'hash' => $po->hashid])"
                >{{ __('smart_panel.trigger') }}</x-ui.grid-command-item>
            </x-slot:references>
            <x-slot:menu>
                <x-ui.grid-command-item :href="route('supplier.export.purchase-orders.detail', $po)" icon="file-spreadsheet" data-async-export data-export-source-singular="{{ __('exports.sources.purchase_order') }}" data-export-source-plural="{{ __('exports.sources.purchase_orders') }}" data-export-source-count="1" data-export-filtered="false" data-export-row-label="{{ __('supplier.copy.ordered_material_rows') }}" data-export-row-explanation="{{ __('supplier.copy.each_ordered_material_item_will_be_written_as_a_separate_excel_row') }}">
                    {{ __('supplier.copy.export_excel') }}
                </x-ui.grid-command-item>
                <x-ui.grid-command-item :href="route('shared.pdf.purchase-order', $po)" icon="printer" :title="__('supplier.copy.print_purchase_order')" data-pdf-preview>
                    {{ __('supplier.copy.print_pdf') }}
                </x-ui.grid-command-item>
            </x-slot:menu>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Header tab: order record (General | Control | Logistics & Acknowledgement) --}}
    <x-ui.record-pane id="po-order" :active="$topActive === 'po-order'">
        <x-ui.record-columns :count="3">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('supplier.copy.reference_no_pr')" :value="$po->pr_reference" />
                <x-ui.record-field :label="__('supplier.copy.currency')" :value="$po->currency" />
                <x-ui.record-field :label="__('supplier.copy.order_remarks')" :value="$po->notes ?: __('supplier.copy.no_special_notes_recorded')" :wide="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('common.fields.status')">
                    <x-status-badge type="po" :status="$po->status" :is-overdue="$po->is_overdue" :has-active-shipments="$po->hasActiveShipments()" />
                </x-ui.record-field>
                <x-ui.record-field :label="__('purchasing.po_record.pr_created')" :value="$firstPr?->created_at ? $regionalFormatter->timestamp($firstPr->created_at, 'date') : null" :numeric="true" />
                @include('conversations.partials.po-offer-basis')
                <x-ui.record-field :label="__('purchasing.copy.po_created')" :value="$regionalFormatter->timestamp($po->created_at, 'date')" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.po_record.target_arrival')" :numeric="true">
                    @if($po->estimated_arrival)
                        <span @class(['tw:text-error tw:font-semibold' => $po->is_overdue])>{{ $regionalFormatter->date($po->estimated_arrival) }}</span>
                        @if($po->is_overdue)
                            <span class="ui-status-chip ui-status-chip--error tw:ms-1">{{ __('supplier.copy.overdue') }}</span>
                        @endif
                    @endif
                </x-ui.record-field>
                <x-ui.record-field :label="__('purchasing.po_record.actual_arrival')" :numeric="true">
                    @if($po->actual_arrival)
                        {{ $regionalFormatter->date($po->actual_arrival) }}
                    @else
                        <span class="tw:text-on-surface-variant">{{ __('supplier.copy.in_transit') }}</span>
                    @endif
                </x-ui.record-field>
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('purchasing.po_record.group_logistics')">
                {{-- PO logistics snapshot (Q1/Q7); "Not set" for POs created before it existed. --}}
                <x-ui.record-field :label="__('procurement.logistics.port_of_discharge')" :value="\App\Support\Procurement\LogisticsTerms::portLabel($po->port_of_discharge)" />
                <x-ui.record-field :label="__('procurement.logistics.incoterm')" :value="\App\Support\Procurement\LogisticsTerms::incotermLabel($po->incoterm)" />
                <x-ui.record-field :label="__('purchasing.po_ack.card_title')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::poAcknowledgementTone($po->acknowledgement_status)">
                        {{ \App\Support\StatusHelper::poAcknowledgementLabel($po->acknowledgement_status) }}
                    </x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('purchasing.po_ack.fields.promised_date')" :value="$po->supplier_promised_date ? $regionalFormatter->date($po->supplier_promised_date) : null" :numeric="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    {{-- Header tab: Sales Contract handshake (D4/E1) + supplier acknowledgement (A1) --}}
    <x-ui.record-pane id="po-contract" :active="$topActive === 'po-contract'">
        {{-- D4/E1: upload first; acknowledgement and shipments unlock after Purchasing countersigns --}}
        @include('partials.po-sales-contract-panel', ['po' => $po, 'viewer' => 'supplier'])

        {{-- PO Acknowledgement & Promise Date Handshake (A1) --}}
        <section id="sec-po-acknowledgement" aria-labelledby="po-ack-heading" class="tw:min-w-0">
            <div class="tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-3">
                <div class="tw:min-w-0">
                    <h2 id="po-ack-heading" class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('purchasing.po_ack.card_title') }}</h2>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('purchasing.po_ack.card_subtitle') }}</p>
                </div>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::poAcknowledgementTone($po->acknowledgement_status)">
                    {{ \App\Support\StatusHelper::poAcknowledgementLabel($po->acknowledgement_status) }}
                </x-ui.status-chip>
            </div>

            <x-ui.record-columns :count="2" class="tw:mt-3">
                <x-ui.record-fields>
                    <x-ui.record-field :label="__('purchasing.po_ack.fields.target_date')" :value="$po->estimated_arrival ? $regionalFormatter->date($po->estimated_arrival) : null" :numeric="true" />
                    <x-ui.record-field :label="__('purchasing.po_ack.fields.promised_date')" :value="$po->supplier_promised_date ? $regionalFormatter->date($po->supplier_promised_date) : null" :numeric="true" />
                </x-ui.record-fields>
                <x-ui.record-fields>
                    <x-ui.record-field :label="__('purchasing.po_ack.fields.acknowledged_at')" :value="$po->acknowledged_at ? $regionalFormatter->timestamp($po->acknowledged_at, 'datetime') : null" :numeric="true" />
                    @if($po->acknowledgement_notes)
                        <x-ui.record-field :label="__('purchasing.po_ack.fields.notes')" :value="$po->acknowledgement_notes" :wide="true" />
                    @endif
                </x-ui.record-fields>
            </x-ui.record-columns>

            @include('partials.po-acknowledgement-form', [
                'po' => $po,
                'action' => route('supplier.purchase-orders.acknowledge', $po),
                'idPrefix' => 'po-ack',
                'dateFieldId' => 'supplier_promised_date',
                'candidateProposedDate' => $po->supplier_promised_date ?? $po->estimated_arrival,
            ])
        </section>
    </x-ui.record-pane>

    <x-slot:bottom>
        {{-- Satellite: ordered material breakdown (grouped per quotation; the semantic table keeps the group banners) --}}
        <x-ui.record-pane id="po-materials" :active="$bottomActive === 'po-materials'">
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
        </x-ui.record-pane>

        {{-- Satellite: supplier material progress (per-row update forms and bulk selection stay a semantic table) --}}
        @if($hasMaterialProgress)
            <x-ui.record-pane id="po-progress">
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
            </x-ui.record-pane>
        @endif

        {{-- Satellite: import documents & shipment MTC tracking (read-only, synchronized with shipments) --}}
        <x-ui.record-pane id="po-documents">
            @include('partials.po-import-documents-and-mtc', [
                'portal' => 'supplier',
                'po' => $po,
                'customsSummary' => $customsSummary,
                'customsProgress' => $customsProgress,
                'docProgress' => $docProgress ?? null,
                'regionalFormatter' => $regionalFormatter,
            ])
        </x-ui.record-pane>

        {{-- Satellite: material claim notice --}}
        @if($hasClaimTab)
            <x-ui.record-pane id="po-claims" :active="$bottomActive === 'po-claims'">
                <section id="sec-claims" aria-labelledby="po-claims-heading" class="tw:min-w-0">
                    <div class="tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-3 tw:mb-3">
                        <h2 id="po-claims-heading" class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('supplier.copy.material_claim_notice') }}</h2>
                        <span class="ui-status-chip {{ $pendingClaim ? 'ui-status-chip--error' : 'ui-status-chip--neutral' }}">
                            {{ $pendingClaim ? __('supplier.copy.action_required') : __('supplier.copy.claim_logged') }}
                        </span>
                    </div>

                    @if($pendingClaim)
                        <p class="tw:text-on-surface-variant tw:text-ui-xs tw:mb-3">
                            {{ __('supplier.copy.adasi_quality_control_has_submitted_an_ng_defect_claim_for_this_order_please_respond_before_the_dead') }}
                        </p>
                        <x-ui.button :href="route('supplier.claims.show', $pendingClaim)" variant="danger" size="sm">
                            <x-ui.icon name="reply" size="sm" />
                            <span>{{ __('supplier.copy.respond_to_claim') }}</span>
                        </x-ui.button>
                    @else
                        <p class="tw:text-on-surface-variant tw:text-ui-xs tw:mb-3">
                            {{ __('supplier.copy.this_purchase_order_has_historical_claim_resolutions_recorded') }}
                        </p>
                        <x-ui.button :href="route('supplier.claims.show', $latestClaim)" variant="outline" size="sm">
                            <x-ui.icon name="octagon-alert" size="sm" />
                            <span>{{ __('supplier.copy.view_claim_history') }}</span>
                        </x-ui.button>
                    @endif
                </section>
            </x-ui.record-pane>
        @endif

        {{-- Satellite: order timeline (replaces the former 4-key date strip) --}}
        <x-ui.record-pane id="po-timeline">
            <x-ui.record-fields :title="__('common.record_workspace.tab_timeline')">
                @foreach($timeline as $step)
                    <x-ui.record-field :label="$step['label']">
                        <x-ui.status-chip :tone="$step['state']['tone']" size="sm">{{ $step['state']['label'] }}</x-ui.status-chip>
                        <span class="tw:ms-2 tw:font-normal tw:text-on-surface-variant ui-tabular-nums">{{ $step['detail'] }}</span>
                    </x-ui.record-field>
                @endforeach
            </x-ui.record-fields>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>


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
