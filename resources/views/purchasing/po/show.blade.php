@extends('layouts.app')

@section('title', __('purchasing.titles.po_detail', ['number' => $po->po_number]))
@section('page-title', __('purchasing.copy.purchase_order_details'))

@section('content')
@php
    $prs = $po->purchaseRequisitions();
    $primaryPr = $po->quotations->first()?->purchaseRequisition;
    $prDate = $primaryPr?->created_at;
    $periods = $prs->map(fn ($pr) => $pr->period?->display_label ?? '-')->unique();

    $latestInspection = $po->qcInspections->sortByDesc('inspected_at')->first();
    // PUR-08: only an NG inspection without any claim (trashed included) can open one.
    $latestNgInspection = $po->qcInspections->where('status', 'ng')->filter(fn ($inspection) => $inspection->materialClaims->isEmpty())->sortByDesc('inspected_at')->first();
    $activeClaim = $po->materialClaims->whereIn('status', ['pending', 'responded', 'escalated'])->sortByDesc('created_at')->first();
    $isClaimNeeded = $po->status === 'claim_needed';

    $customsSummary = $customsSummary ?? $po->customsDocumentationSummary();
    $customsProgress = $customsProgress ?? $po->customsDocumentationProgress();
    $usesShipmentWorkflow = (bool) ($customsProgress['uses_shipment_workflow'] ?? false);
    $poDocsReadOnly = \App\Support\Procurement\ProcurementFeatures::poDocumentStatusReadOnly();

    $hasMaterialProgress = isset($itemProjections) && $itemProjections->isNotEmpty();
    $poProgressLocal = $hasMaterialProgress
        ? \App\Support\Grid\ProcurementDetailLocalGrids::poMaterialProgress($po, $itemProjections, $regionalFormatter, request())
        : null;
    $canConfirmArrival = in_array($po->status, ['active', 'overdue']) && ! $po->actual_arrival && $po->isLegacyArrivalEligible();
    $canShortClose = $po->canBeShortClosed();
    $ackChangeRequested = $po->acknowledgementStatusEnum() === \App\Enums\PoAcknowledgementStatus::CHANGE_REQUESTED;
    $contractHasErrors = $errors->hasAny(['sales_contract_file', 'signed_sales_contract_file', 'sales_contract_notes', 'response_notes']);

    // Top pane: the PO's own record. Contract opens first while the supplier waits on Purchasing.
    $topTabs = [
        ['id' => 'po-order', 'label' => __('purchasing.po_record.tab_order')],
        ['id' => 'po-contract', 'label' => __('purchasing.po_record.tab_contract')],
    ];
    $topActive = ($ackChangeRequested || $contractHasErrors) ? 'po-contract' : 'po-order';

    // Bottom pane: satellites (1:N collections and history).
    $bottomTabs = [['id' => 'po-materials', 'label' => __('purchasing.copy.materials_commercials')]];
    if ($hasMaterialProgress) {
        $bottomTabs[] = ['id' => 'po-progress', 'label' => __('purchasing.copy.material_progress'), 'count' => $poProgressLocal['total']];
    }
    $bottomTabs[] = ['id' => 'po-documents', 'label' => __('purchasing.copy.import_documents')];
    if ($latestInspection || $isClaimNeeded) {
        $bottomTabs[] = ['id' => 'po-qc', 'label' => __('purchasing.po_record.tab_qc_claims')];
    }
    $bottomTabs[] = ['id' => 'po-reference', 'label' => __('purchasing.po_record.tab_reference')];
    $bottomTabs[] = ['id' => 'po-timeline', 'label' => __('common.record_workspace.tab_timeline')];
    $bottomActive = $isClaimNeeded ? 'po-qc' : 'po-materials';
@endphp

<x-ui.record-workspace
    id="po-ws"
    storage-key="purchasing.po"
    :top-tabs="$topTabs"
    :top-active="$topActive"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="$po->po_number"
            :eyebrow="__('purchasing.copy.purchase_order_details')"
            :description="__('purchasing.page.po_help', ['supplier' => $po->supplier->name])"
            :breadcrumbs="[
                __('purchasing.breadcrumbs.dashboard') => route('purchasing.dashboard'),
                __('purchasing.breadcrumbs.purchase_orders') => route('purchasing.purchase-orders.index'),
                $po->po_number => null,
            ]"
            :record-nav="$recordNav ?? null"
            menu-id="po-actions-menu"
        >
            <x-slot:status>
                <x-status-badge type="po" :status="$po->status" :is-overdue="$po->is_overdue" :has-active-shipments="$po->hasActiveShipments()" size="lg" />
            </x-slot:status>
            <x-slot:actions>
                @if($canConfirmArrival)
                    <form action="{{ route('purchasing.purchase-orders.confirm-arrival', $po) }}" method="POST" id="arrivalForm">
                        @csrf
                        <x-ui.button type="button" size="sm" id="btnConfirmArrival">
                            <x-ui.icon name="package-check" size="sm" />
                            <span>{{ __('purchasing.copy.confirm_material_arrival') }}</span>
                        </x-ui.button>
                    </form>
                @endif
                <form action="{{ route('purchasing.conversations.start.po', $po) }}" method="POST" data-chat-start-form data-managed-submit>
                    @csrf
                    <input type="hidden" name="return_url" value="{{ \App\Support\PurchasingNavigation::currentUrlForReturn() }}">
                    <x-ui.button type="submit" variant="outline" size="sm">
                        <x-ui.icon name="message-square" size="sm" />
                        <span>{{ __('purchasing.copy.chat_with_supplier') }}</span>
                    </x-ui.button>
                </form>
                <x-ui.button :href="route('shared.pdf.purchase-order', $po)" variant="outline" size="sm" :title="__('purchasing.copy.print_purchase_order')" data-pdf-preview>
                    <x-ui.icon name="file-text" />
                    <span>{{ __('purchasing.copy.print_pdf') }}</span>
                </x-ui.button>
            </x-slot:actions>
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
                @if($canShortClose)
                    <x-ui.grid-command-item
                        icon="package-check"
                        data-open-ui-dialog="short-close-po"
                    >{{ __('purchasing.short_close.action') }}</x-ui.grid-command-item>
                @endif
                <x-ui.grid-command-item
                    icon="file-spreadsheet"
                    :href="route('purchasing.export.purchase-orders.detail', $po)"
                    data-async-export
                    data-export-source-singular="{{ __('exports.sources.purchase_order') }}"
                    data-export-source-plural="{{ __('exports.sources.purchase_orders') }}"
                    data-export-source-count="1"
                    data-export-filtered="false"
                    data-export-row-label="{{ __('purchasing.copy.ordered_material_rows') }}"
                    data-export-row-explanation="{{ __('purchasing.copy.each_ordered_material_item_will_be_written_as_a_separate_excel_row') }}"
                >{{ __('purchasing.copy.export_excel') }}</x-ui.grid-command-item>
            </x-slot:menu>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Header tab: order record (General | Control | Logistics & Acknowledgement) --}}
    <x-ui.record-pane id="po-order" :active="$topActive === 'po-order'">
        <x-ui.record-columns :count="3" id="sec-info">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('purchasing.copy.supplier')">
                    <span class="tw:font-semibold">{{ $po->supplier->name }}</span>
                    @include('quotations._supplier_pic', ['profile' => $po->supplier->supplier])
                </x-ui.record-field>
                <x-ui.record-field :label="__('purchasing.copy.reference_no_pr')">
                    @if($prs->isNotEmpty())
                        @foreach($prs as $pr)
                            <a href="{{ \App\Support\PurchasingNavigation::toRoute('purchasing.requisitions.show', $pr) }}" class="tw:text-primary tw:underline tw:underline-offset-2 tw:me-1.5">{{ $pr->pr_number ?? '-' }}</a>
                        @endforeach
                        @if($prs->count() > 1)
                            <span class="ui-status-chip ui-status-chip--info">{{ trans_choice('purchasing.copy.pr_count', $prs->count(), ['count' => $prs->count()]) }}</span>
                        @endif
                    @endif
                </x-ui.record-field>
                @include('conversations.partials.po-offer-basis')
                <x-ui.record-field :label="__('purchasing.copy.procurement_period')" :value="$periods->implode(', ')" />
                <x-ui.record-field :label="__('purchasing.copy.locked_currency')">
                    <span class="ui-status-chip ui-status-chip--neutral">{{ $po->currency }}</span>
                </x-ui.record-field>
                <x-ui.record-field :label="__('purchasing.copy.po_notes_remark')" :value="$po->notes" :wide="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('common.fields.status')">
                    <x-status-badge type="po" :status="$po->status" :is-overdue="$po->is_overdue" :has-active-shipments="$po->hasActiveShipments()" />
                </x-ui.record-field>
                <x-ui.record-field :label="__('purchasing.po_record.pr_created')" :numeric="true">
                    @if($prDate)
                        {{ $regionalFormatter->timestamp($prDate, 'date') }}
                        <span class="tw:text-on-surface-variant">· {{ $primaryPr?->pr_number ?? __('terms.purchase_requisition') }}</span>
                    @endif
                </x-ui.record-field>
                <x-ui.record-field :label="__('purchasing.copy.po_created')" :value="$regionalFormatter->zonedTimestamp($po->created_at, 'datetime_comma')" :numeric="true" />
                <x-ui.record-field :label="__('purchasing.po_record.target_arrival')" :numeric="true">
                    @if($po->estimated_arrival)
                        <span @class(['tw:text-error tw:font-semibold' => $po->is_overdue])>{{ $regionalFormatter->date($po->estimated_arrival) }}</span>
                        @if($po->is_overdue)
                            <span class="ui-status-chip ui-status-chip--error">{{ __('purchasing.copy.overdue') }}</span>
                        @endif
                    @endif
                </x-ui.record-field>
                <x-ui.record-field :label="__('purchasing.po_record.actual_arrival')" :numeric="true">
                    @if($po->actual_arrival)
                        {{ $regionalFormatter->date($po->actual_arrival) }}
                    @else
                        <span class="tw:text-on-surface-variant">{{ __('purchasing.audit_ui.pending_delivery') }}</span>
                    @endif
                </x-ui.record-field>
                {{-- PUR-08: actual_arrival is the latest arrival; it means "received" only once completed. --}}
                <x-ui.record-field :label="__('purchasing.po_record.arrival_state')" :value="! $po->actual_arrival ? __('purchasing.copy.waiting_arrival') : ($po->status === 'completed' ? __('purchasing.copy.received_at_plant') : __('purchasing.copy.latest_partial_arrival'))" />
                @if($po->isShortClosed())
                    <x-ui.record-field :label="__('purchasing.short_close.audit_label')" :wide="true">
                        <span class="ui-status-chip ui-status-chip--warning">{{ __('purchasing.short_close.badge') }}</span>
                        <span class="tw:ms-1.5 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">
                            {{ $regionalFormatter->timestamp($po->short_closed_at, 'datetime_comma') }}
                            @if($po->shortClosedBy)
                                · {{ $po->shortClosedBy->name }}
                            @endif
                        </span>
                        @if($po->short_close_reason)
                            <div class="tw:mt-1 tw:text-ui-xs tw:text-on-surface">{{ $po->short_close_reason }}</div>
                        @endif
                    </x-ui.record-field>
                @endif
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
        <div class="tw:grid tw:gap-4">
            @include('partials.po-sales-contract-panel', ['po' => $po, 'viewer' => 'purchasing'])

            <section id="sec-po-acknowledgement" aria-labelledby="po-ack-heading" class="tw:min-w-0">
                <div class="tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-3">
                    <div class="tw:min-w-0">
                        <h2 id="po-ack-heading" class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('purchasing.po_ack.card_title') }}</h2>
                        <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('purchasing.po_ack.purchasing_subtitle') }}</p>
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
                        <x-ui.record-field :label="__('purchasing.po_ack.fields.acknowledged_at')" :value="$po->acknowledged_at ? $regionalFormatter->zonedTimestamp($po->acknowledged_at, 'datetime') : null" :numeric="true" />
                        @if($po->acknowledgement_notes)
                            <x-ui.record-field :label="__('purchasing.po_ack.fields.notes')" :value="$po->acknowledgement_notes" :wide="true" />
                        @endif
                    </x-ui.record-fields>
                </x-ui.record-columns>

                @if($ackChangeRequested)
                    <form method="POST" action="{{ route('purchasing.purchase-orders.respond-promise-change', $po) }}" class="tw:mt-4 tw:border-t tw:border-outline-variant tw:pt-4 tw:grid tw:gap-3 tw:md:grid-cols-12 tw:items-end">
                        @csrf
                        <div class="tw:min-w-0 tw:md:col-span-6">
                            <label for="purchasing-ack-response-notes" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('purchasing.po_ack.fields.response_notes') }}</label>
                            <input type="text" name="response_notes" id="purchasing-ack-response-notes" class="ui-input ui-input--sm" placeholder="{{ __('purchasing.po_ack.placeholders.response_notes') }}">
                        </div>
                        <div class="tw:min-w-0 tw:md:col-span-3">
                            <x-ui.button type="submit" name="decision" value="accept" variant="primary" size="sm" class="tw:w-full tw:justify-center">
                                <x-ui.icon name="check" size="sm" />
                                <span>{{ __('purchasing.po_ack.actions.accept_change') }}</span>
                            </x-ui.button>
                        </div>
                        <div class="tw:min-w-0 tw:md:col-span-3">
                            <x-ui.button type="submit" name="decision" value="reject" variant="danger" size="sm" class="tw:w-full tw:justify-center">
                                <x-ui.icon name="x" size="sm" />
                                <span>{{ __('purchasing.po_ack.actions.reject_change') }}</span>
                            </x-ui.button>
                        </div>
                    </form>
                @endif
            </section>
        </div>
    </x-ui.record-pane>

    <x-slot:bottom>
        {{-- Satellite: materials & commercial breakdown (grouped per quotation; semantic table keeps the group banners) --}}
        <x-ui.record-pane id="po-materials" :active="$bottomActive === 'po-materials'">
            <x-ui.data-table
                sticky
                :scroll-label="__('procurement.tables.po_items')"
                :title="__('purchasing.copy.materials_and_commercial_breakdown')"
                :description="__('purchasing.copy.line_items_grouped_by_quotation_and_reference_pr')"
                id="sec-material"
            >
                <table class="ui-table ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-xs tw:w-full">
                    <thead class="tw:text-center">
                        <tr>
                            <th scope="col" class="ui-sticky-col" style="width: 40px; min-width: 40px;">{{ __('purchasing.copy.no') }}</th>
                            <th scope="col" class="ui-sticky-col" style="--ui-sticky-col-left: 40px;">{{ __('purchasing.copy.material') }}</th>
                            <th scope="col">{{ __('purchasing.copy.specification') }}</th>
                            <th scope="col">{{ __('purchasing.copy.qty') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('purchasing.copy.weight_unit') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('purchasing.copy.total_weight') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('purchasing.copy.price_kg') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('purchasing.copy.amount') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('purchasing.copy.converted_idr') }}</th>
                            <th scope="col">{{ __('purchasing.copy.reference_no_pr') }}</th>
                            <th scope="col">{{ __('purchasing.copy.remark') }}</th>
                        </tr>
                    </thead>
                    @php
                        $globalNo = 1;
                        $grandTotalAmount = 0;
                        $grandTotalIdr = 0;
                        // I-15: ordered qty/KG/amount per line from the single resolver.
                        $orderedLinesByItem = $po->orderedLines()->keyBy(fn ($line) => $line->quotationItem->id);
                        $grandIdrUnavailable = false;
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
                                    'periodLabel' => $quotation->purchaseRequisition->period->display_label ?? $quotation->purchaseRequisition->period->name ?? '-',
                                    'rateText' => $rate ? __('purchasing.copy.locked_exchange_rate').': 1 '.$quotation->currency.' = Rp '.$regionalFormatter->groupedDecimal($rate->rate_to_idr) : null,
                                    'itemCount' => $quotation->items->count(),
                                    'subtotal' => $groupLines->sum('amount'),
                                    'currency' => $quotation->currency,
                                    'subtotalIdr' => $lineRate === null ? null : $groupLines->sum('idr'),
                                    'leadColspan' => 7,
                                    'trailColspan' => 2,
                                    'rowClass' => 'tw:bg-primary/10 tw:text-primary tw:border-y tw:border-outline-variant',
                                ])
                            </tbody>
                        @endif
                        <tbody @if($isGrouped) id="{{ $groupBodyId }}" data-group-body @endif>
                            @foreach($quotation->items as $item)
                                @php
                                    $orderedLine = $groupLines[$item->id]['ordered'];
                                    $amount = $groupLines[$item->id]['amount'];
                                    $idr = $groupLines[$item->id]['idr'];
                                    $grandTotalAmount += $amount;
                                    if ($idr === null) { $grandIdrUnavailable = true; } else { $grandTotalIdr += $idr; }
                                @endphp
                                <tr>
                                    <td class="tw:text-center tw:text-on-surface-variant ui-tabular-nums ui-sticky-col" style="width: 40px; min-width: 40px;">{{ $globalNo++ }}</td>
                                    <td class="tw:font-bold tw:text-on-surface ui-sticky-col ui-col-data-name" style="--ui-sticky-col-left: 40px;">{{ $item->prItem->material_name }}</td>
                                    <td class="tw:text-center ui-col-data-name">
                                        @if(!$item->is_available)
                                            <span class="ui-status-chip ui-status-chip--error">{{ __('purchasing.copy.not_available') }}</span>
                                        @elseif($item->prItem->shape)
                                            <div class="tw:text-on-surface-variant tw:text-ui-xs">{{ __('common.final_copy.requested') }} {{ $item->prItem->dimension_label }}</div>
                                            <div class="tw:font-semibold tw:text-ui-xs tw:mt-0.5">{{ __('common.final_copy.offer') }} {{ $item->available_dimension_label }}</div>
                                        @else
                                            <span class="tw:text-on-surface-variant">-</span>
                                        @endif
                                    </td>
                                    <td class="tw:text-center ui-tabular-nums">{{ $item->is_available ? ($orderedLine?->qty ?? $item->available_qty ?? $item->prItem->quantity_value) : '—' }}
                                        @if($item->is_available)@include('procurement._ordered_delta', ['ordered' => $orderedLine?->qty, 'requested' => $item->prItem?->quantity_value])@endif
                                    </td>
                                    <td class="tw:text-end ui-tabular-nums tw:text-on-surface-variant">
                                        {{ $item->is_available ? $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($item->offered_weight_per_unit ?? $item->prItem->weight_needed), 'decimal') : '—' }}
                                        @if($item->is_available && $item->is_estimated_weight)<span class="ui-status-chip ui-status-chip--warning tw:ms-1">{{ __('purchasing.copy.est_weight') }}</span>@endif
                                    </td>
                                    <td class="tw:text-end tw:font-bold tw:text-primary ui-tabular-nums">{{ $item->is_available ? $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($orderedLine?->kg ?? $item->offered_total_weight ?? $item->prItem->total_weight), 'decimal') : '—' }}</td>
                                    <td class="tw:text-end ui-tabular-nums tw:text-on-surface-variant">
                                        {{ $regionalFormatter->groupedDecimal($item->price_per_kg, 4) }}
                                    </td>
                                    <td class="tw:text-end tw:font-semibold ui-tabular-nums">{{ $item->is_available ? $regionalFormatter->groupedDecimal($amount) : '—' }}</td>
                                    <td class="tw:text-end tw:font-bold tw:text-on-surface ui-tabular-nums">{{ ! $item->is_available ? '—' : ($idr === null ? '— ('.__('purchasing.copy.exchange_rate_unavailable').')' : 'Rp '.$regionalFormatter->groupedDecimal($idr)) }}</td>
                                    <td class="tw:whitespace-nowrap">
                                        @if($quotation->purchaseRequisition)
                                            <a href="{{ \App\Support\PurchasingNavigation::toRoute('purchasing.requisitions.show', $quotation->purchaseRequisition) }}" class="tw:text-primary tw:no-underline tw:font-semibold" title="{{ __('purchasing.copy.open_pr_detail') }}">
                                                {{ $quotation->purchaseRequisition->pr_number ?? '-' }}
                                            </a>
                                        @else
                                            <span class="tw:text-on-surface-variant">-</span>
                                        @endif
                                    </td>
                                    <td class="ui-col-data-name">
                                        @if($poRemark !== '')
                                            <span class="tw:inline-block tw:truncate tw:max-w-[220px]" data-ui-tooltip="{{ $poRemark }}" data-ui-tooltip-when="overflow">
                                                {{ \Illuminate\Support\Str::limit($poRemark, 80) }}
                                            </span>
                                        @else
                                            -
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                    <tfoot class="tw:bg-surface-low tw:font-bold tw:border-t tw:border-outline">
                        <tr>
                            <td colspan="7" class="tw:text-end tw:text-on-surface">{{ __('purchasing.copy.grand_total') }}</td>
                            <td class="tw:text-end tw:text-on-surface ui-tabular-nums">{{ $regionalFormatter->groupedDecimal($grandTotalAmount) }} {{ $po->currency }}</td>
                            <td class="tw:text-end tw:text-primary ui-tabular-nums tw:text-ui-base">{{ $grandIdrUnavailable ? '— ('.__('purchasing.copy.exchange_rate_unavailable').')' : 'Rp '.$regionalFormatter->groupedDecimal($grandTotalIdr) }}</td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                </table>
            </x-ui.data-table>
        </x-ui.record-pane>

        @if($hasMaterialProgress)
            {{-- Satellite: supplier material progress --}}
            <x-ui.record-pane id="po-progress" :fill="true">
                <div id="sec-material-progress" class="tw:min-w-0">
                    @if(isset($poProgressSummary))
                        <p class="tw:m-0 tw:mb-2 tw:text-ui-xs tw:text-on-surface-variant">
                            <span class="ui-status-chip ui-status-chip--info">{{ $poProgressSummary['text'] }}</span>
                            {{ __('purchasing.copy.live_tracking_of_supplier_manufacturing_and_dispatch_preparation_per_awarded_item') }}
                        </p>
                    @endif
                    <x-ui.ag-grid
                        id="poMaterialProgressGrid"
                        variant="detail"
                        mode="local"
                        drill-action="detail"
                        height="var(--ui-record-grid-height, 24rem)"
                        :columns="$poProgressLocal['columns']"
                        :initial-rows="$poProgressLocal['rows']"
                        :local-total="$poProgressLocal['total']"
                        :local-truncated="$poProgressLocal['truncated']"
                        :aria-label="__('purchasing.copy.supplier_material_progress')"
                    />
                </div>
            </x-ui.record-pane>
        @endif

        {{-- Satellite: import documents & shipment MTC tracking (Infor LN Flush bands) --}}
        <x-ui.record-pane id="po-documents">
            @include('partials.po-import-documents-and-mtc', [
                'portal' => 'purchasing',
                'po' => $po,
                'customsSummary' => $customsSummary,
                'customsProgress' => $customsProgress,
                'docProgress' => $docProgress,
                'regionalFormatter' => $regionalFormatter,
            ])
        </x-ui.record-pane>

        @if($latestInspection || $isClaimNeeded)
            {{-- Satellite: latest QC inspection + material claim follow-up --}}
            <x-ui.record-pane id="po-qc" :active="$bottomActive === 'po-qc'">
                <div class="tw:grid tw:gap-4">
                    @if($isClaimNeeded)
                        <section id="sec-claim" aria-labelledby="po-claim-heading" class="tw:min-w-0 tw:border tw:border-error/40 tw:p-3">
                            <div class="tw:flex tw:items-center tw:justify-between tw:gap-3 tw:mb-2">
                                <h2 id="po-claim-heading" class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('purchasing.copy.defect_claim_follow_up') }}</h2>
                                <span class="ui-status-chip ui-status-chip--error">NG</span>
                            </div>
                            <p class="tw:text-error tw:text-ui-xs tw:font-semibold tw:mb-3">
                                {{ __('purchasing.copy.quality_inspection_failed_status_ng_immediate_claim_action_is_required') }}
                            </p>
                            @if($activeClaim)
                                <x-ui.button :href="\App\Support\PurchasingNavigation::toRoute('purchasing.claims.show', $activeClaim)" variant="danger" size="sm">
                                    <x-ui.icon name="octagon-alert" size="sm" />
                                    <span>{{ __('purchasing.copy.view_active_claim') }}</span>
                                </x-ui.button>
                            @elseif($latestNgInspection)
                                <x-ui.button :href="\App\Support\PurchasingNavigation::toRoute('purchasing.claims.create', $latestNgInspection)" variant="danger" size="sm">
                                    <x-ui.icon name="plus-circle" size="sm" />
                                    <span>{{ __('purchasing.copy.submit_material_claim') }}</span>
                                </x-ui.button>
                            @else
                                <x-ui.button :href="\App\Support\PurchasingNavigation::toRoute('purchasing.claims.index')" variant="outline" size="sm">
                                    <x-ui.icon name="folder-open" size="sm" />
                                    <span>{{ __('purchasing.copy.open_claim_list') }}</span>
                                </x-ui.button>
                            @endif
                        </section>
                    @endif

                    @if($latestInspection)
                        <section id="sec-inspection" aria-labelledby="po-qc-heading" class="tw:min-w-0">
                            <div class="tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-3 tw:mb-3">
                                <div class="tw:min-w-0">
                                    <h2 id="po-qc-heading" class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('purchasing.copy.qc_inspection_report') }}</h2>
                                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('purchasing.copy.incoming_quality_verification_by_adasi_qc_team') }}</p>
                                </div>
                                <span class="ui-status-chip {{ $latestInspection->status === 'ng' ? 'ui-status-chip--error' : 'ui-status-chip--success' }}">
                                    {{ __('common.final_copy.status') }} {{ \App\Support\StatusHelper::qcLabel($latestInspection->status) }}
                                </span>
                            </div>
                            <div class="tw:grid tw:gap-3 tw:md:grid-cols-3 tw:mb-3">
                                <div>
                                    <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('purchasing.copy.inspection_date') }}</div>
                                    <div class="tw:font-semibold tw:text-on-surface tw:text-ui-sm tw:mt-0.5">{{ $latestInspection->inspected_at ? $regionalFormatter->zonedTimestamp($latestInspection->inspected_at, 'datetime_comma') : '-' }}</div>
                                </div>
                                <div>
                                    <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('purchasing.copy.inspected_by') }}</div>
                                    <div class="tw:font-semibold tw:text-on-surface tw:text-ui-sm tw:mt-0.5">{{ $latestInspection->inspector->name ?? '-' }}</div>
                                </div>
                                <div>
                                    <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('purchasing.copy.defective_ng_items') }}</div>
                                    <div class="tw:font-bold {{ $latestInspection->items->where('status', 'ng')->count() > 0 ? 'tw:text-error' : 'tw:text-success' }} tw:text-ui-sm tw:mt-0.5">
                                        {{ trans_choice('purchasing.copy.item_count', $latestInspection->items->where('status', 'ng')->count(), ['count' => $latestInspection->items->where('status', 'ng')->count()]) }}
                                    </div>
                                </div>
                            </div>

                            @if($latestInspection->items->where('status', 'ng')->count() > 0)
                                <div class="tw:mb-3">
                                    <div class="tw:font-bold tw:text-error tw:text-ui-xs tw:uppercase tw:mb-1.5">{{ __('purchasing.copy.problematic_materials_ng') }}</div>
                                    <ul class="tw:list-none tw:m-0 tw:p-0 tw:divide-y tw:divide-outline-variant tw:border tw:border-outline-variant tw:rounded-ui-sm tw:overflow-hidden">
                                        @foreach($latestInspection->items->where('status', 'ng') as $item)
                                            <li class="tw:py-2 tw:px-3 tw:bg-surface tw:text-ui-xs">
                                                <span class="tw:font-bold tw:text-on-surface tw:block">{{ $item->prItem->material_name }}</span>
                                                @if($item->notes)
                                                    <span class="tw:text-on-surface-variant tw:italic">{{ __('common.final_copy.qc_remarks') }} {{ $item->notes }}</span>
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif

                            @if($latestInspection->attachments->count() > 0)
                                <div>
                                    <div class="tw:font-bold tw:text-on-surface-variant tw:text-ui-xs tw:uppercase tw:mb-1.5">{{ __('purchasing.copy.qc_photo_evidence') }}</div>
                                    <div class="tw:grid tw:grid-cols-3 tw:md:grid-cols-4 tw:gap-2">
                                        @foreach($latestInspection->attachments as $att)
                                            <div>
                                                <a href="{{ route('attachments.show', $att) }}" class="image-preview-trigger tw:block tw:border tw:border-outline-variant tw:rounded-ui-sm tw:overflow-hidden tw:bg-surface-low tw:h-24">
                                                    <img src="{{ route('attachments.show', $att) }}" alt="{{ __('claims.copy.qc_evidence_thumbnail_alt', ['file' => $att->file_name]) }}" width="128" height="96" loading="lazy" decoding="async" class="tw:w-full tw:h-full tw:object-cover">
                                                </a>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                        </section>
                    @endif
                </div>
            </x-ui.record-pane>
        @endif


        <x-ui.record-pane id="po-reference">
            @include('procurement._reference_snapshot_panel', ['po' => $po])
        </x-ui.record-pane>

        {{-- Satellite: order timeline --}}
        <x-ui.record-pane id="po-timeline">
            <section id="sec-timeline" class="tw:flex tw:flex-col tw:gap-4" aria-label="{{ __('purchasing.copy.order_timeline') }}">
                <x-ui.record-fields :title="__('purchasing.copy.order_timeline')">
                    @foreach($po->documents->sortBy('updated_at') as $doc)
                        @if($doc->status !== 'pending')
                            @php
                                $docLabels = [
                                    'invoice' => __('purchasing.copy.invoice_document'),
                                    'bl' => __('purchasing.copy.bill_of_lading'),
                                    'packing_list' => __('purchasing.copy.packing_list'),
                                    'form_e' => 'Form-E',
                                ];
                            @endphp
                            <x-ui.record-field :label="$docLabels[$doc->doc_type] ?? __('purchasing.copy.document')">
                                {{ \App\Support\StatusHelper::shipmentDocLabel($doc->status) }}
                                <time class="ui-tabular-nums tw:ms-2 tw:font-normal tw:text-on-surface-variant" datetime="{{ $doc->updated_at->toIso8601String() }}">{{ $regionalFormatter->zonedTimestamp($doc->updated_at, 'datetime_comma') }}</time>
                            </x-ui.record-field>
                        @endif
                    @endforeach
                    <x-ui.record-field :label="__('purchasing.copy.estimated_arrival')">
                        <span class="ui-tabular-nums">{{ $po->estimated_arrival ? $regionalFormatter->date($po->estimated_arrival) : '-' }}</span>
                        @if($po->is_overdue)
                            <x-ui.status-chip tone="warning" size="sm" class="tw:ms-2">{{ \App\Support\StatusHelper::poLabel('overdue') }}</x-ui.status-chip>
                        @endif
                    </x-ui.record-field>
                    <x-ui.record-field :label="__('purchasing.copy.material_arrival')" :value="$po->actual_arrival ? $regionalFormatter->date($po->actual_arrival) : '-'" :numeric="true" />
                </x-ui.record-fields>
                <h2 class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ __('timeline.label') }}</h2>
                <x-ui.timeline type="po" :document="$po" heading-level="h3" />
            </section>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>

{{-- Update Document Modal --}}
<dialog class="ui-native-dialog" id="updateDocModal" aria-labelledby="modalDocTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="modalDocTitle">{{ __('purchasing.copy.update_document_status') }}</h2>
                <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('purchasing.copy.close') }}"></button>
            </div>
            <div class="modal-body tw:p-3.5">
                <input type="hidden" id="modalDocId">
                <div>
                    <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="modalDocStatus">{{ __('purchasing.copy.select_new_status') }}</label>
                    <select class="ui-select ui-select--sm" id="modalDocStatus"></select>
                </div>
            </div>
            <div class="modal-footer tw:bg-surface-low tw:border-t tw:border-outline-variant">
                <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('purchasing.copy.cancel') }}</x-ui.button>
                <x-ui.button type="button" size="sm" id="btnSaveDocStatus">
                    <span class="ui-spinner tw:hidden tw:me-1" id="docSpinner" aria-hidden="true"></span>
                    {{ __('purchasing.copy.save_changes') }}
                </x-ui.button>
            </div>
        </div>
    </div>
</dialog>

{{-- Shared Progress History Modal --}}
<dialog class="ui-native-dialog" id="progressHistoryModal" aria-labelledby="progressHistoryModalLabel" closedby="any">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title tw:text-ui-base tw:font-bold" id="progressHistoryModalLabel">
                    {{ __('purchasing.copy.material_progress_history') }}
                </h2>
                <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('purchasing.copy.close') }}"></button>
            </div>
            <div class="modal-body" id="progressHistoryModalBody">
                <x-ui.inline-loader :label="__('purchasing.copy.loading_history')" class="tw:py-6" />
            </div>
            <div class="modal-footer">
                <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('purchasing.copy.close') }}</x-ui.button>
            </div>
        </div>
    </div>
</dialog>

{{-- Gate 2 (Decision B): Shipment-Scoped Customs Document Status Dialog --}}
<x-ui.dialog
    name="update-shipment-docs"
    maxWidth="2xl"
    :title="__('documents.sync.dialog_title')"
    :description="__('documents.sync.dialog_subtitle', ['document' => ''])"
>
    <div id="shipmentDocDialogRoot" class="tw:space-y-4">
        <div id="shipmentDocDialogFeedback" class="tw:hidden" role="status" aria-live="polite"></div>

        <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:rounded-lg tw:border tw:border-outline-variant/80 tw:bg-surface-container-low tw:px-3 tw:py-2">
            <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface ui-tabular-nums" id="shipmentDocSelectionSummary">
                {{ __('documents.sync.selection_summary', ['count' => 0]) }}
            </span>
            <span class="tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums" id="shipmentDocCountersSummary"></span>
        </div>

        <div id="shipmentDocRowsContainer" class="tw:space-y-2.5" role="group" aria-labelledby="update-shipment-docs-title"></div>

        <div class="tw:grid tw:gap-3 tw:pt-2 tw:border-t tw:border-outline-variant/80">
            <div>
                <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="shipmentDocTargetStatus">
                    {{ __('purchasing.copy.select_new_status') }}
                </label>
                <select class="ui-select ui-select--sm" id="shipmentDocTargetStatus">
                    <option value="" selected disabled>{{ __('documents.sync.select_target_placeholder') }}</option>
                </select>
            </div>

            <div>
                <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="shipmentDocReason">
                    {{ __('documents.sync.reason_label') }}
                </label>
                <textarea
                    class="ui-textarea"
                    id="shipmentDocReason"
                    rows="2"
                    maxlength="1000"
                    placeholder="{{ __('documents.sync.reason_placeholder') }}"
                ></textarea>
                <p id="shipmentDocReasonHint" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant tw:hidden">
                    {{ __('documents.sync.reason_required_hint') }}
                </p>
            </div>
        </div>
    </div>

    <x-slot:actions>
        <x-ui.button type="button" variant="ghost" size="sm" id="btnCancelShipmentDocDialog" data-close-ui-dialog="update-shipment-docs">
            {{ __('purchasing.copy.cancel') }}
        </x-ui.button>
        <x-ui.button type="button" size="sm" id="btnSubmitShipmentDocStatus" disabled>
            <span class="ui-spinner tw:hidden tw:me-1" id="shipmentDocSpinner" aria-hidden="true"></span>
            <span>{{ __('documents.sync.submit_button') }}</span>
        </x-ui.button>
    </x-slot:actions>
</x-ui.dialog>

{{-- Batch Multi-Doc PO Tracking Dialog --}}
<x-ui.dialog
    name="batch-update-po-docs"
    maxWidth="4xl"
    :title="__('purchasing.copy.batch_update_po_docs')"
    :description="__('purchasing.copy.status_tracking_for_4_mandatory_import_customs_documents_invoice_bill_of_lading_packing_list_and_for')"
>
    <div id="batchPoDocDialogRoot" class="tw:space-y-4">
        {{-- Batch Feedback Alert --}}
        <div id="batchPoDocDialogFeedback" class="tw:hidden" role="status" aria-live="polite"></div>

        {{-- Global Apply / Quick Batch Controls --}}
        <div class="tw:rounded-lg tw:border tw:border-outline-variant/80 tw:bg-surface-container-low tw:p-3 tw:space-y-2.5">
            <div class="tw:flex tw:items-center tw:justify-between tw:gap-2">
                <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                    {{ __('purchasing.copy.apply_to_all_tabs') }}
                </span>
                <span class="tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums" id="batchPoGlobalCounterSummary"></span>
            </div>
            <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-12 tw:gap-2 tw:items-end">
                <div class="tw:min-w-0 tw:sm:col-span-4">
                    <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-1" for="batchPoGlobalTargetStatus">
                        {{ __('purchasing.copy.select_new_status') }}
                    </label>
                    <select class="ui-select ui-select--sm" id="batchPoGlobalTargetStatus">
                        <option value="" selected disabled>{{ __('documents.sync.select_target_placeholder') }}</option>
                        <option value="received">{{ \App\Support\StatusHelper::shipmentDocLabel('received') }}</option>
                        <option value="verified">{{ \App\Support\StatusHelper::shipmentDocLabel('verified') }}</option>
                    </select>
                </div>
                <div class="tw:min-w-0 tw:sm:col-span-5">
                    <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-1" for="batchPoGlobalReason">
                        {{ __('documents.sync.reason_label') }}
                    </label>
                    <input type="text" class="ui-input ui-input--sm" id="batchPoGlobalReason" maxlength="1000" placeholder="{{ __('documents.sync.reason_placeholder') }}">
                </div>
                <div class="tw:min-w-0 tw:sm:col-span-3">
                    <x-ui.button type="button" variant="outline" size="sm" class="tw:w-full" id="btnApplyGlobalToAllTabs">
                        <x-ui.icon name="check-check" size="sm" class="tw:me-1" />
                        <span>{{ __('purchasing.copy.apply_to_all_tabs') }}</span>
                    </x-ui.button>
                </div>
            </div>
        </div>

        {{-- Tabs Navigation --}}
        <div class="tw:border-b tw:border-outline-variant/80">
            <ul class="tw:flex tw:flex-wrap tw:list-none tw:m-0 tw:p-0 tw:gap-1" id="batchPoDocNavTabs" role="tablist">
                @php
                    $batchTabDefinitions = [
                        'invoice' => ['label' => __('purchasing.copy.invoice_document'), 'icon' => 'receipt'],
                        'packing_list' => ['label' => __('purchasing.copy.packing_list'), 'icon' => 'list-checks'],
                        'bl' => ['label' => __('purchasing.copy.bill_of_lading'), 'icon' => 'truck'],
                        'form_e' => ['label' => 'Form-E', 'icon' => 'file-badge'],
                    ];
                @endphp
                @foreach($batchTabDefinitions as $docType => $def)
                    <li class="tw:shrink-0" role="presentation">
                        <button class="tw:inline-flex tw:items-center tw:gap-1 tw:px-3 tw:py-1.5 tw:rounded-t-ui-sm tw:border tw:border-b-0 tw:border-outline-variant/80 tw:bg-surface-container-low tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:cursor-pointer tw:transition-colors tw:hover:bg-surface tw:aria-selected:bg-surface tw:aria-selected:text-primary ui-focus-ring {{ $loop->first ? 'active' : '' }}"
                                id="batch-tab-{{ $docType }}"
                                data-ui-tab
                                data-ui-tab-target="#batch-pane-{{ $docType }}"
                                type="button"
                                role="tab"
                                aria-controls="batch-pane-{{ $docType }}"
                                @unless($loop->first) tabindex="-1" @endunless
                                aria-selected="{{ $loop->first ? 'true' : 'false' }}">
                            <x-ui.icon name="{{ $def['icon'] }}" size="sm" class="tw:me-1" />
                            <span>{{ $def['label'] }}</span>
                            <span class="ui-status-chip tw:bg-surface-container-high tw:text-on-surface-variant tw:ms-1" id="batchPoTabBadge_{{ $docType }}">0</span>
                        </button>
                    </li>
                @endforeach
            </ul>
        </div>

        {{-- Tab Panes Content --}}
        <div id="batchPoDocTabContent">
            @foreach($batchTabDefinitions as $docType => $def)
                <div class="{{ $loop->first ? 'active' : '' }}"
                     id="batch-pane-{{ $docType }}"
                     role="tabpanel"
                     aria-labelledby="batch-tab-{{ $docType }}"
                     tabindex="0"
                     @unless($loop->first) hidden @endunless>
                    <div class="tw:space-y-3">
                        <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:rounded-lg tw:border tw:border-outline-variant/80 tw:bg-surface-container-low tw:px-3 tw:py-2">
                            <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface ui-tabular-nums" id="batchPoDocSelectionSummary_{{ $docType }}">
                                {{ __('documents.sync.selection_summary', ['count' => 0]) }}
                            </span>
                            <div class="tw:flex tw:items-center tw:gap-1.5">
                                <x-ui.button type="button" variant="outline" size="sm" class="btn-select-all-tab" data-doc-type="{{ $docType }}">
                                    {{ __('purchasing.copy.select_all') }}
                                </x-ui.button>
                                <x-ui.button type="button" variant="outline" size="sm" class="btn-clear-tab" data-doc-type="{{ $docType }}">
                                    {{ __('purchasing.copy.clear_all') }}
                                </x-ui.button>
                            </div>
                        </div>

                        <div id="batchPoDocRowsContainer_{{ $docType }}" class="tw:space-y-2.5 tw:max-h-64 tw:overflow-y-auto tw:p-0.5" role="group" aria-label="{{ $def['label'] }}"></div>

                        <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-12 tw:gap-2 tw:pt-2 tw:border-t tw:border-outline-variant/80 tw:items-start">
                            <div class="tw:min-w-0 tw:sm:col-span-4">
                                <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-1" for="batchPoTabTarget_{{ $docType }}">
                                    {{ __('purchasing.copy.select_new_status') }}
                                </label>
                                <select class="ui-select ui-select--sm batch-po-tab-target" id="batchPoTabTarget_{{ $docType }}" data-doc-type="{{ $docType }}">
                                    <option value="" selected disabled>{{ __('documents.sync.select_target_placeholder') }}</option>
                                    <option value="received">{{ \App\Support\StatusHelper::shipmentDocLabel('received') }}</option>
                                    <option value="verified">{{ \App\Support\StatusHelper::shipmentDocLabel('verified') }}</option>
                                </select>
                            </div>
                            <div class="tw:min-w-0 tw:sm:col-span-8">
                                <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-1" for="batchPoTabReason_{{ $docType }}">
                                    {{ __('documents.sync.reason_label') }}
                                </label>
                                <input type="text" class="ui-input ui-input--sm batch-po-tab-reason" id="batchPoTabReason_{{ $docType }}" data-doc-type="{{ $docType }}" maxlength="1000" placeholder="{{ __('documents.sync.reason_placeholder') }}">
                                <p id="batchPoTabReasonHint_{{ $docType }}" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant tw:hidden">
                                    {{ __('documents.sync.reason_required_hint') }}
                                </p>
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </div>

    <x-slot:actions>
        <x-ui.button type="button" variant="ghost" size="sm" id="btnCancelBatchPoDocDialog" data-close-ui-dialog="batch-update-po-docs">
            {{ __('purchasing.copy.cancel') }}
        </x-ui.button>
        <x-ui.button type="button" size="sm" id="btnSubmitBatchPoDocStatus" disabled>
            <span class="ui-spinner tw:hidden tw:me-1" id="batchPoDocSpinner" aria-hidden="true"></span>
            <span>{{ __('purchasing.copy.save_all_po_doc_statuses') }}</span>
        </x-ui.button>
    </x-slot:actions>
</x-ui.dialog>

@if($canShortClose)
    <x-ui.dialog
        name="short-close-po"
        maxWidth="lg"
        :title="__('purchasing.short_close.dialog_title')"
        :description="__('purchasing.short_close.dialog_description')"
        :show="$errors->has('short_close_reason')"
    >
        <form
            method="POST"
            action="{{ route('purchasing.purchase-orders.short-close', $po) }}"
            id="shortClosePoForm"
            class="tw:grid tw:gap-3"
            data-async-submit
            novalidate
        >
            @csrf
            <x-ui.alert tone="warning">
                {{ __('purchasing.short_close.dialog_warning', ['po' => $po->po_number]) }}
            </x-ui.alert>
            <x-ui.textarea
                name="short_close_reason"
                id="short-close-reason"
                :label="__('purchasing.short_close.reason_label')"
                :placeholder="__('purchasing.short_close.reason_placeholder')"
                rows="3"
                maxlength="1000"
                required
            />
        </form>
        <x-slot:actions>
            <x-ui.button type="button" variant="ghost" size="sm" data-close-ui-dialog="short-close-po">
                {{ __('purchasing.copy.cancel') }}
            </x-ui.button>
            <x-ui.button type="submit" form="shortClosePoForm" variant="primary" size="sm">
                <x-ui.icon name="package-check" size="sm" />
                <span>{{ __('purchasing.short_close.confirm_button') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.dialog>
@endif
@endsection

@push('scripts')
<script>
    (function() {
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';

        function parseJsonAttr(el, attrName, fallback = {}) {
            const raw = el?.getAttribute(attrName);
            if (!raw) return fallback;
            try {
                const parsed = JSON.parse(raw);
                return parsed !== null && typeof parsed === 'object' ? parsed : fallback;
            } catch {
                return fallback;
            }
        }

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
            details.appendChild(textElement('strong', '', @json(__('purchasing.copy.supplier_controlled_qty_snapshot'))));
            appendText(details, ` ${item.supplier_controlled_qty_snapshot} pcs`);
            if (item.estimated_ready_date_display) {
                appendText(details, ' • ');
                details.appendChild(textElement('strong', '', @json(__('purchasing.copy.estimated_ready'))));
                appendText(details, ` ${item.estimated_ready_date_display}`);
            }
            appendText(details, ' • ');
            details.appendChild(textElement('strong', '', @json(__('purchasing.copy.updated_by'))));
            appendText(details, ` ${item.updated_by ?? @json(__('purchasing.copy.supplier_user'))}`);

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

        function bootPoShow() {
            // Gate 2 (Decision B): Shipment-scoped document selection dialog
            const customsProgressData = @js($customsProgress ?? ['documents' => []]);
            const statusRanks = @js(\App\Models\PoDocument::STATUS_RANKS);
            const shipmentDocStatusLabels = {
                pending: @json(__('purchasing.copy.not_available')),
                received: @json(\App\Support\StatusHelper::shipmentDocLabel('received')),
                verified: @json(\App\Support\StatusHelper::shipmentDocLabel('verified')),
                issued: @json(\App\Support\StatusHelper::shipmentDocLabel('issued')),
                processing: @json(\App\Support\StatusHelper::shipmentDocLabel('processing')),
                done: @json(\App\Support\StatusHelper::shipmentDocLabel('done'))
            };
            const shipmentStatusLabels = {
                draft: @json(\App\Support\StatusHelper::shipmentLabel('draft')),
                submitted: @json(\App\Support\StatusHelper::shipmentLabel('submitted')),
                arrived: @json(\App\Support\StatusHelper::shipmentLabel('arrived')),
                cancelled: @json(\App\Support\StatusHelper::shipmentLabel('cancelled'))
            };
            const shipmentDocCopy = @js([
                'dialog_title' => __('documents.sync.dialog_title_for_doc'),
                'dialog_subtitle' => __('documents.sync.dialog_subtitle'),
                'select_target' => __('documents.sync.select_target_placeholder'),
                'selection_summary' => __('documents.sync.selection_summary'),
                'no_file' => __('documents.sync.no_file_uploaded'),
                'view_file' => __('documents.sync.view_file'),
                'legacy_file' => __('documents.sync.legacy_file_badge'),
                'multi_po' => __('documents.sync.multi_po_warning'),
                'ineligible' => __('documents.sync.ineligible_shipment_status'),
                'checkbox_label' => __('documents.sync.checkbox_label'),
                'result_updated' => __('documents.sync.result_updated'),
                'result_skipped' => __('documents.sync.result_skipped'),
                'result_stale' => __('documents.sync.result_stale'),
                'result_rejected' => __('documents.sync.result_rejected'),
                'result_not_applied' => __('documents.sync.result_not_applied'),
                'update_failed' => __('documents.sync.update_failed'),
            ]);

            const shipmentDocDialogState = {
                docType: null,
                docLabel: '',
                updateUrl: '',
                statuses: {},
                rows: [],
                selectedShipments: new Set(),
                rowOutcomes: {}
            };

            function shipmentDocStatusChipClass(status) {
                if (status === 'verified' || status === 'done') return 'ui-status-chip--success';
                if (status === 'received' || status === 'issued' || status === 'processing') return 'ui-status-chip--info';
                return 'ui-status-chip--neutral';
            }

            function shipmentRowStatusChipClass(status) {
                if (status === 'arrived') return 'ui-status-chip--success';
                if (status === 'submitted') return 'ui-status-chip--info';
                if (status === 'cancelled') return 'ui-status-chip--error';
                return 'ui-status-chip--neutral';
            }

            function isReasonRequiredForSelection() {
                const target = document.getElementById('shipmentDocTargetStatus')?.value;
                if (!target) return false;
                const targetRank = statusRanks[target] ?? 0;
                for (const row of shipmentDocDialogState.rows) {
                    if (!row.eligible || !shipmentDocDialogState.selectedShipments.has(row.shipment)) continue;
                    const currentRank = statusRanks[row.status] ?? 0;
                    if (targetRank <= currentRank && row.status !== target) {
                        return true;
                    }
                }
                return false;
            }

            function syncShipmentDocDialogControls() {
                const selectedCount = shipmentDocDialogState.selectedShipments.size;
                const target = document.getElementById('shipmentDocTargetStatus')?.value;
                const reasonEl = document.getElementById('shipmentDocReason');
                const reason = (reasonEl?.value || '').trim();
                const needsReason = isReasonRequiredForSelection();

                const summaryEl = document.getElementById('shipmentDocSelectionSummary');
                if (summaryEl) {
                    summaryEl.textContent = shipmentDocCopy.selection_summary.replace(':count', String(selectedCount));
                }

                const reasonHint = document.getElementById('shipmentDocReasonHint');
                if (needsReason) {
                    if (reasonHint) {
                        reasonHint.classList.remove('tw:hidden');
                        reasonHint.classList.add('tw:text-warning', 'tw:font-semibold');
                    }
                    reasonEl?.setAttribute('required', 'required');
                } else {
                    if (reasonHint) {
                        reasonHint.classList.add('tw:hidden');
                        reasonHint.classList.remove('tw:text-warning', 'tw:font-semibold');
                    }
                    reasonEl?.removeAttribute('required');
                }

                const canSubmit = selectedCount > 0 && Boolean(target) && (!needsReason || reason.length > 0);
                const submitBtn = document.getElementById('btnSubmitShipmentDocStatus');
                if (submitBtn) {
                    submitBtn.disabled = !canSubmit;
                }
            }

            function renderShipmentDocDialogRows() {
                const container = document.getElementById('shipmentDocRowsContainer');
                if (!container) return;
                container.replaceChildren();

                shipmentDocDialogState.rows.forEach((row, index) => {
                    const checkboxId = `shipment-doc-row-${index}`;
                    const isChecked = row.eligible && shipmentDocDialogState.selectedShipments.has(row.shipment);
                    const outcome = shipmentDocDialogState.rowOutcomes[row.shipment] || null;

                    const card = document.createElement('div');
                    card.className = 'tw:rounded-lg tw:border tw:border-outline-variant/80 tw:bg-surface tw:p-3 tw:space-y-2';
                    card.setAttribute('data-shipment-doc-row', row.shipment);

                    const topBar = document.createElement('div');
                    topBar.className = 'tw:flex tw:items-start tw:justify-between tw:gap-3';

                    const leftGroup = document.createElement('div');
                    leftGroup.className = 'tw:flex tw:items-start tw:gap-2.5 tw:min-w-0';

                    const checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.id = checkboxId;
                    checkbox.className = 'ui-check tw:mt-1 shipment-doc-row-checkbox';
                    checkbox.style.minWidth = '1.25rem';
                    checkbox.style.minHeight = '1.25rem';
                    checkbox.value = row.shipment;
                    checkbox.disabled = !row.eligible;
                    checkbox.checked = isChecked;
                    const docStatusLabel = shipmentDocDialogState.statuses[row.status] || shipmentDocStatusLabels[row.status] || row.status;
                    const shpStatusLabel = shipmentStatusLabels[row.shipment_status] || row.shipment_status;
                    checkbox.setAttribute(
                        'aria-label',
                        shipmentDocCopy.checkbox_label
                            .replace(':shipment_status', shpStatusLabel)
                            .replace(':doc_status', docStatusLabel)
                            .replace(':shipment', row.shipment_number)
                    );
                    checkbox.addEventListener('change', function() {
                        if (this.checked) {
                            shipmentDocDialogState.selectedShipments.add(row.shipment);
                        } else {
                            shipmentDocDialogState.selectedShipments.delete(row.shipment);
                        }
                        syncShipmentDocDialogControls();
                    });

                    const labelWrap = document.createElement('div');
                    labelWrap.className = 'tw:min-w-0';

                    const titleRow = document.createElement('div');
                    titleRow.className = 'tw:flex tw:flex-wrap tw:items-center tw:gap-2';

                    const labelEl = document.createElement('label');
                    labelEl.htmlFor = checkboxId;
                    labelEl.className = 'tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:cursor-pointer tw:mb-0';
                    labelEl.textContent = row.shipment_number;

                    const shipmentLink = document.createElement('a');
                    shipmentLink.href = row.shipment_url;
                    shipmentLink.className = 'tw:text-ui-xs tw:text-primary tw:no-underline tw:hover:underline';
                    shipmentLink.textContent = `(${shpStatusLabel})`;

                    const shpBadge = document.createElement('span');
                    shpBadge.className = `ui-status-chip ${shipmentRowStatusChipClass(row.shipment_status)}`;
                    shpBadge.textContent = shpStatusLabel;

                    titleRow.append(labelEl, shpBadge, shipmentLink);
                    labelWrap.appendChild(titleRow);

                    const fileRow = document.createElement('div');
                    fileRow.className = 'tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:mt-1 tw:text-ui-xs';
                    if (row.has_file && row.attachment_url) {
                        const fileNameSpan = document.createElement('span');
                        fileNameSpan.className = 'tw:text-on-surface-variant tw:truncate';
                        fileNameSpan.textContent = row.attachment_name || '';

                        const viewLink = document.createElement('a');
                        viewLink.href = row.attachment_url;
                        viewLink.setAttribute('data-pdf-preview', 'true');
                        viewLink.className = 'tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline';
                        viewLink.textContent = shipmentDocCopy.view_file;

                        fileRow.append(fileNameSpan, viewLink);

                        if (row.is_legacy_evidence) {
                            const legacyChip = document.createElement('span');
                            legacyChip.className = 'ui-status-chip ui-status-chip--warning';
                            legacyChip.textContent = shipmentDocCopy.legacy_file;
                            fileRow.appendChild(legacyChip);
                        }
                    } else {
                        const noFileSpan = document.createElement('span');
                        noFileSpan.className = 'tw:text-on-surface-variant';
                        noFileSpan.textContent = shipmentDocCopy.no_file;
                        fileRow.appendChild(noFileSpan);
                    }
                    labelWrap.appendChild(fileRow);

                    if (!row.eligible) {
                        const ineligibleNote = document.createElement('p');
                        ineligibleNote.className = 'tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant';
                        ineligibleNote.textContent = shipmentDocCopy.ineligible;
                        labelWrap.appendChild(ineligibleNote);
                    }

                    if (row.is_multi_po && Array.isArray(row.shared_po_numbers) && row.shared_po_numbers.length > 0) {
                        const multiPoNote = document.createElement('p');
                        multiPoNote.className = 'tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-warning tw:font-semibold';
                        multiPoNote.textContent = shipmentDocCopy.multi_po.replace(':pos', row.shared_po_numbers.join(', '));
                        labelWrap.appendChild(multiPoNote);
                    }

                    leftGroup.append(checkbox, labelWrap);

                    const rightGroup = document.createElement('div');
                    rightGroup.className = 'tw:flex tw:flex-col tw:items-end tw:gap-1 tw:shrink-0';

                    const docChip = document.createElement('span');
                    docChip.className = `ui-status-chip ${shipmentDocStatusChipClass(row.status)}`;
                    docChip.textContent = docStatusLabel;
                    rightGroup.appendChild(docChip);

                    if (outcome) {
                        const outcomeChip = document.createElement('span');
                        const outcomeTone = outcome.result === 'updated'
                            ? 'ui-status-chip--success'
                            : (outcome.result === 'skipped' ? 'ui-status-chip--neutral' : 'ui-status-chip--error');
                        const outcomeKey = `result_${outcome.result}`;
                        outcomeChip.className = `ui-status-chip ${outcomeTone}`;
                        outcomeChip.textContent = shipmentDocCopy[outcomeKey] || outcome.result;
                        rightGroup.appendChild(outcomeChip);
                    }

                    topBar.append(leftGroup, rightGroup);
                    card.appendChild(topBar);

                    if (outcome && outcome.message) {
                        const outcomeMsg = document.createElement('p');
                        outcomeMsg.className = 'tw:m-0 tw:pt-1 tw:border-t tw:border-outline-variant/60 tw:text-ui-xs tw:text-error';
                        outcomeMsg.textContent = outcome.message;
                        card.appendChild(outcomeMsg);
                    }

                    container.appendChild(card);
                });
            }

            function handleShipmentDocError(payload = {}) {
                const message = payload.message || shipmentDocCopy.update_failed;

                shipmentDocDialogState.rowOutcomes = {};
                if (Array.isArray(payload.rows)) {
                    payload.rows.forEach((r) => {
                        if (r && r.shipment) {
                            shipmentDocDialogState.rowOutcomes[r.shipment] = r;
                        }
                    });
                }

                if (Array.isArray(payload.rows_state)) {
                    shipmentDocDialogState.rows = payload.rows_state.map((r) => ({ ...r }));
                    if (customsProgressData.documents && shipmentDocDialogState.docType && customsProgressData.documents[shipmentDocDialogState.docType]) {
                        customsProgressData.documents[shipmentDocDialogState.docType].rows = payload.rows_state.map((r) => ({ ...r }));
                    }
                    const eligibleSet = new Set(
                        shipmentDocDialogState.rows.filter((r) => r.eligible).map((r) => r.shipment)
                    );
                    for (const selected of Array.from(shipmentDocDialogState.selectedShipments)) {
                        if (!eligibleSet.has(selected)) {
                            shipmentDocDialogState.selectedShipments.delete(selected);
                        }
                    }
                }

                const feedback = document.getElementById('shipmentDocDialogFeedback');
                if (feedback) {
                    feedback.className = 'tw:rounded-lg tw:border tw:border-error/40 tw:bg-error-container/20 tw:p-3 tw:text-ui-xs tw:text-error';
                    feedback.textContent = message;
                }

                renderShipmentDocDialogRows();
                syncShipmentDocDialogControls();
            }

            // Batch PO Multi-Doc Tracking Dialog Controller
            const batchPoDialogState = {
                docTypes: ['invoice', 'packing_list', 'bl', 'form_e'],
                updateUrl: @json(route('purchasing.purchase-orders.documents.shipments.batch-update', $po)),
                dataByDocType: {
                    invoice: { rows: [], selected: new Set(), targetStatus: '', reason: '', rowOutcomes: {} },
                    packing_list: { rows: [], selected: new Set(), targetStatus: '', reason: '', rowOutcomes: {} },
                    bl: { rows: [], selected: new Set(), targetStatus: '', reason: '', rowOutcomes: {} },
                    form_e: { rows: [], selected: new Set(), targetStatus: '', reason: '', rowOutcomes: {} }
                }
            };

            function renderBatchPoTabRows(docType) {
                const container = document.getElementById(`batchPoDocRowsContainer_${docType}`);
                if (!container) return;
                container.replaceChildren();

                const tabData = batchPoDialogState.dataByDocType[docType];

                if (!tabData.rows || tabData.rows.length === 0) {
                    const emptyEl = document.createElement('div');
                    emptyEl.className = 'tw:text-center tw:py-6 tw:text-on-surface-variant tw:text-ui-xs';
                    emptyEl.textContent = @json(__('purchasing.copy.not_available'));
                    container.appendChild(emptyEl);
                    return;
                }

                tabData.rows.forEach((row, index) => {
                    const checkboxId = `batch-po-row-${docType}-${index}`;
                    const isChecked = row.eligible && tabData.selected.has(row.shipment);
                    const outcome = tabData.rowOutcomes[row.shipment] || null;

                    const card = document.createElement('div');
                    card.className = 'tw:rounded-lg tw:border tw:border-outline-variant/80 tw:bg-surface tw:p-3 tw:space-y-2';
                    card.setAttribute('data-shipment-row', row.shipment);

                    const topBar = document.createElement('div');
                    topBar.className = 'tw:flex tw:items-start tw:justify-between tw:gap-3';

                    const leftGroup = document.createElement('div');
                    leftGroup.className = 'tw:flex tw:items-start tw:gap-2.5 tw:min-w-0';

                    const checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.id = checkboxId;
                    checkbox.className = 'ui-check tw:mt-1';
                    checkbox.style.minWidth = '1.25rem';
                    checkbox.style.minHeight = '1.25rem';
                    checkbox.value = row.shipment;
                    checkbox.disabled = !row.eligible;
                    checkbox.checked = isChecked;

                    const docStatusLabel = shipmentDocStatusLabels[row.status] || row.status;
                    const shpStatusLabel = shipmentStatusLabels[row.shipment_status] || row.shipment_status;
                    checkbox.setAttribute(
                        'aria-label',
                        shipmentDocCopy.checkbox_label
                            .replace(':shipment_status', shpStatusLabel)
                            .replace(':doc_status', docStatusLabel)
                            .replace(':shipment', row.shipment_number)
                    );

                    checkbox.addEventListener('change', function() {
                        if (this.checked) {
                            tabData.selected.add(row.shipment);
                        } else {
                            tabData.selected.delete(row.shipment);
                        }
                        syncBatchPoDialogControls();
                    });

                    const labelWrap = document.createElement('div');
                    labelWrap.className = 'tw:min-w-0';

                    const titleRow = document.createElement('div');
                    titleRow.className = 'tw:flex tw:flex-wrap tw:items-center tw:gap-2';

                    const labelEl = document.createElement('label');
                    labelEl.htmlFor = checkboxId;
                    labelEl.className = 'tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:cursor-pointer tw:mb-0';
                    labelEl.textContent = row.shipment_number;

                    const shpBadge = document.createElement('span');
                    shpBadge.className = `ui-status-chip ${shipmentRowStatusChipClass(row.shipment_status)}`;
                    shpBadge.textContent = shpStatusLabel;

                    const shipmentLink = document.createElement('a');
                    shipmentLink.href = row.shipment_url;
                    shipmentLink.className = 'tw:text-ui-xs tw:text-primary tw:no-underline tw:hover:underline';
                    shipmentLink.textContent = `(${shpStatusLabel})`;

                    titleRow.append(labelEl, shpBadge, shipmentLink);
                    labelWrap.appendChild(titleRow);

                    const fileRow = document.createElement('div');
                    fileRow.className = 'tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:mt-1 tw:text-ui-xs';
                    if (row.has_file && row.attachment_url) {
                        const fileNameSpan = document.createElement('span');
                        fileNameSpan.className = 'tw:text-on-surface-variant tw:truncate';
                        fileNameSpan.textContent = row.attachment_name || '';

                        const viewLink = document.createElement('a');
                        viewLink.href = row.attachment_url;
                        viewLink.setAttribute('data-pdf-preview', 'true');
                        viewLink.className = 'tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline';
                        viewLink.textContent = shipmentDocCopy.view_file;

                        fileRow.append(fileNameSpan, viewLink);

                        if (row.is_legacy_evidence) {
                            const legacyChip = document.createElement('span');
                            legacyChip.className = 'ui-status-chip ui-status-chip--warning';
                            legacyChip.textContent = shipmentDocCopy.legacy_file;
                            fileRow.appendChild(legacyChip);
                        }
                    } else {
                        const noFileSpan = document.createElement('span');
                        noFileSpan.className = 'tw:text-on-surface-variant';
                        noFileSpan.textContent = shipmentDocCopy.no_file;
                        fileRow.appendChild(noFileSpan);
                    }
                    labelWrap.appendChild(fileRow);

                    if (!row.eligible) {
                        const ineligibleNote = document.createElement('p');
                        ineligibleNote.className = 'tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant';
                        ineligibleNote.textContent = shipmentDocCopy.ineligible;
                        labelWrap.appendChild(ineligibleNote);
                    }

                    if (row.is_multi_po && Array.isArray(row.shared_po_numbers) && row.shared_po_numbers.length > 0) {
                        const multiPoNote = document.createElement('p');
                        multiPoNote.className = 'tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-warning tw:font-semibold';
                        multiPoNote.textContent = shipmentDocCopy.multi_po.replace(':pos', row.shared_po_numbers.join(', '));
                        labelWrap.appendChild(multiPoNote);
                    }

                    leftGroup.append(checkbox, labelWrap);

                    const rightGroup = document.createElement('div');
                    rightGroup.className = 'tw:flex tw:flex-col tw:items-end tw:gap-1 tw:shrink-0';

                    const docChip = document.createElement('span');
                    docChip.className = `ui-status-chip ${shipmentDocStatusChipClass(row.status)}`;
                    docChip.textContent = docStatusLabel;
                    rightGroup.appendChild(docChip);

                    if (outcome) {
                        const outcomeChip = document.createElement('span');
                        const outcomeTone = outcome.result === 'updated'
                            ? 'ui-status-chip--success'
                            : (outcome.result === 'skipped' ? 'ui-status-chip--neutral' : 'ui-status-chip--error');
                        const outcomeKey = `result_${outcome.result}`;
                        outcomeChip.className = `ui-status-chip ${outcomeTone}`;
                        outcomeChip.textContent = shipmentDocCopy[outcomeKey] || outcome.result;
                        rightGroup.appendChild(outcomeChip);
                    }

                    topBar.append(leftGroup, rightGroup);
                    card.appendChild(topBar);

                    if (outcome && outcome.message) {
                        const outcomeMsg = document.createElement('p');
                        outcomeMsg.className = 'tw:m-0 tw:pt-1 tw:border-t tw:border-outline-variant/60 tw:text-ui-xs tw:text-error';
                        outcomeMsg.textContent = outcome.message;
                        card.appendChild(outcomeMsg);
                    }

                    container.appendChild(card);
                });
            }

            function isReasonRequiredForTab(docType) {
                const tabData = batchPoDialogState.dataByDocType[docType];
                const target = tabData.targetStatus;
                if (!target) return false;
                const targetRank = statusRanks[target] ?? 0;
                for (const row of tabData.rows) {
                    if (!row.eligible || !tabData.selected.has(row.shipment)) continue;
                    const currentRank = statusRanks[row.status] ?? 0;
                    if (targetRank <= currentRank && row.status !== target) {
                        return true;
                    }
                }
                return false;
            }

            function syncBatchPoDialogControls() {
                let totalSelectedAll = 0;
                let anyTabConfigured = false;
                let allConfiguredTabsValid = true;

                batchPoDialogState.docTypes.forEach((docType) => {
                    const tabData = batchPoDialogState.dataByDocType[docType];
                    const selectedCount = tabData.selected.size;
                    totalSelectedAll += selectedCount;

                    const summaryEl = document.getElementById(`batchPoDocSelectionSummary_${docType}`);
                    if (summaryEl) {
                        summaryEl.textContent = shipmentDocCopy.selection_summary.replace(':count', String(selectedCount));
                    }
                    const badgeEl = document.getElementById(`batchPoTabBadge_${docType}`);
                    if (badgeEl) {
                        badgeEl.textContent = String(selectedCount);
                    }

                    const target = tabData.targetStatus;
                    const reason = (tabData.reason || '').trim();
                    const needsReason = isReasonRequiredForTab(docType);

                    const reasonHint = document.getElementById(`batchPoTabReasonHint_${docType}`);
                    if (reasonHint) {
                        if (needsReason) {
                            reasonHint.classList.remove('tw:hidden');
                            reasonHint.classList.add('tw:text-warning', 'tw:font-semibold');
                        } else {
                            reasonHint.classList.add('tw:hidden');
                            reasonHint.classList.remove('tw:text-warning', 'tw:font-semibold');
                        }
                    }

                    if (selectedCount > 0) {
                        anyTabConfigured = true;
                        if (!target || (needsReason && reason.length === 0)) {
                            allConfiguredTabsValid = false;
                        }
                    }
                });

                const globalCounter = document.getElementById('batchPoGlobalCounterSummary');
                if (globalCounter) {
                    globalCounter.textContent = shipmentDocCopy.selection_summary.replace(':count', String(totalSelectedAll));
                }

                const canSubmit = anyTabConfigured && allConfiguredTabsValid;
                const submitBtn = document.getElementById('btnSubmitBatchPoDocStatus');
                if (submitBtn) {
                    submitBtn.disabled = !canSubmit;
                }
            }

            function initBatchPoDocDialog() {
                const feedback = document.getElementById('batchPoDocDialogFeedback');
                if (feedback) {
                    feedback.classList.add('tw:hidden');
                    feedback.replaceChildren();
                }
                const globalTarget = document.getElementById('batchPoGlobalTargetStatus');
                if (globalTarget) globalTarget.value = '';
                const globalReason = document.getElementById('batchPoGlobalReason');
                if (globalReason) globalReason.value = '';

                batchPoDialogState.docTypes.forEach((docType) => {
                    const docProgress = (customsProgressData.documents && customsProgressData.documents[docType]) || { rows: [] };
                    const tabData = batchPoDialogState.dataByDocType[docType];
                    tabData.rows = Array.isArray(docProgress.rows) ? docProgress.rows.map((r) => ({ ...r })) : [];
                    tabData.selected = new Set();
                    tabData.targetStatus = '';
                    tabData.reason = '';
                    tabData.rowOutcomes = {};

                    const targetInput = document.getElementById(`batchPoTabTarget_${docType}`);
                    if (targetInput) targetInput.value = '';
                    const reasonInput = document.getElementById(`batchPoTabReason_${docType}`);
                    if (reasonInput) reasonInput.value = '';
                    document.getElementById(`batchPoTabReasonHint_${docType}`)?.classList.add('tw:hidden');

                    renderBatchPoTabRows(docType);
                });

                syncBatchPoDialogControls();

                const firstTabBtn = document.querySelector('#batchPoDocNavTabs button:first-child');
                if (firstTabBtn) {
                    window.AdasiTabs?.show?.(firstTabBtn);
                }
            }

            function handleBatchPoError(payload = {}) {
                const message = payload.message || shipmentDocCopy.update_failed;

                batchPoDialogState.docTypes.forEach((docType) => {
                    batchPoDialogState.dataByDocType[docType].rowOutcomes = {};
                });

                if (Array.isArray(payload.rows)) {
                    payload.rows.forEach((r) => {
                        if (r && r.doc_type && r.shipment && batchPoDialogState.dataByDocType[r.doc_type]) {
                            batchPoDialogState.dataByDocType[r.doc_type].rowOutcomes[r.shipment] = r;
                        }
                    });
                }

                if (payload.projection && payload.projection.documents) {
                    Object.assign(customsProgressData.documents, payload.projection.documents);
                    batchPoDialogState.docTypes.forEach((docType) => {
                        const docProgress = customsProgressData.documents[docType] || { rows: [] };
                        const tabData = batchPoDialogState.dataByDocType[docType];
                        tabData.rows = Array.isArray(docProgress.rows) ? docProgress.rows.map((r) => ({ ...r })) : [];
                        const eligibleSet = new Set(tabData.rows.filter((r) => r.eligible).map((r) => r.shipment));
                        for (const s of Array.from(tabData.selected)) {
                            if (!eligibleSet.has(s)) {
                                tabData.selected.delete(s);
                            }
                        }
                    });
                }

                const feedback = document.getElementById('batchPoDocDialogFeedback');
                if (feedback) {
                    feedback.className = 'tw:rounded-lg tw:border tw:border-error/40 tw:bg-error-container/20 tw:p-3 tw:text-ui-xs tw:text-error';
                    feedback.textContent = message;
                }

                batchPoDialogState.docTypes.forEach((docType) => {
                    renderBatchPoTabRows(docType);
                });
                syncBatchPoDialogControls();
            }

            // Delegated click handlers across PO page and dialogs
            document.addEventListener('click', async (event) => {
                const target = event.target instanceof Element ? event.target : null;
                if (!target) return;

                const updateDocBtn = target.closest('.btn-update-doc');
                if (updateDocBtn) {
                    const docId = updateDocBtn.dataset.docId;
                    const docLabel = updateDocBtn.dataset.docLabel || '';
                    const currentStatus = updateDocBtn.dataset.docStatus || '';
                    const currentStatusLabel = updateDocBtn.dataset.docStatusLabel || '';
                    const statuses = parseJsonAttr(updateDocBtn, 'data-doc-statuses', {});

                    const modalDocId = document.getElementById('modalDocId');
                    if (modalDocId) modalDocId.value = docId || '';
                    const modalDocTitle = document.getElementById('modalDocTitle');
                    if (modalDocTitle) {
                        modalDocTitle.textContent = @js(__('common.final_review.update_document')).replace(':document', docLabel);
                    }

                    const select = document.getElementById('modalDocStatus');
                    if (select) {
                        select.replaceChildren();
                        if (!Object.prototype.hasOwnProperty.call(statuses, currentStatus)) {
                            // Historical status outside the current list: show it, never preselect another one.
                            const historicalOpt = document.createElement('option');
                            historicalOpt.value = '';
                            historicalOpt.disabled = true;
                            historicalOpt.selected = true;
                            historicalOpt.textContent = currentStatusLabel;
                            select.appendChild(historicalOpt);
                        }
                        for (const [key, label] of Object.entries(statuses)) {
                            const opt = document.createElement('option');
                            opt.value = key;
                            opt.selected = key === currentStatus;
                            opt.textContent = label;
                            select.appendChild(opt);
                        }
                    }

                    const updateModalEl = document.getElementById('updateDocModal');
                    if (updateModalEl) {
                        window.AdasiModal?.getOrCreateInstance?.(updateModalEl)?.show(updateDocBtn);
                    }
                    return;
                }

                const openShipmentDocBtn = target.closest('.btn-open-shipment-doc-dialog');
                if (openShipmentDocBtn) {
                    const docType = openShipmentDocBtn.dataset.docType;
                    const docLabel = openShipmentDocBtn.dataset.docLabel || '';
                    const updateUrl = openShipmentDocBtn.dataset.updateUrl || '';
                    const statuses = parseJsonAttr(openShipmentDocBtn, 'data-doc-statuses', {});
                    const docProgress = (customsProgressData.documents && customsProgressData.documents[docType]) || { rows: [] };

                    shipmentDocDialogState.docType = docType;
                    shipmentDocDialogState.docLabel = docLabel;
                    shipmentDocDialogState.updateUrl = updateUrl;
                    shipmentDocDialogState.statuses = statuses;
                    shipmentDocDialogState.rows = Array.isArray(docProgress.rows) ? docProgress.rows.map((r) => ({ ...r })) : [];
                    shipmentDocDialogState.selectedShipments = new Set();
                    shipmentDocDialogState.rowOutcomes = {};

                    const titleEl = document.getElementById('update-shipment-docs-title');
                    if (titleEl) titleEl.textContent = shipmentDocCopy.dialog_title.replace(':document', docLabel);
                    const descEl = document.getElementById('update-shipment-docs-description');
                    if (descEl) descEl.textContent = shipmentDocCopy.dialog_subtitle.replace(':document', docLabel);

                    const feedback = document.getElementById('shipmentDocDialogFeedback');
                    if (feedback) {
                        feedback.classList.add('tw:hidden');
                        feedback.replaceChildren();
                    }

                    const select = document.getElementById('shipmentDocTargetStatus');
                    if (select) {
                        select.replaceChildren();
                        const placeholderOption = document.createElement('option');
                        placeholderOption.value = '';
                        placeholderOption.disabled = true;
                        placeholderOption.selected = true;
                        placeholderOption.textContent = shipmentDocCopy.select_target;
                        select.appendChild(placeholderOption);

                        for (const [key, label] of Object.entries(statuses)) {
                            const opt = document.createElement('option');
                            opt.value = key;
                            opt.textContent = label;
                            select.appendChild(opt);
                        }
                    }

                    const reasonEl = document.getElementById('shipmentDocReason');
                    if (reasonEl) reasonEl.value = '';
                    renderShipmentDocDialogRows();
                    syncShipmentDocDialogControls();

                    window.dispatchEvent(new CustomEvent('open-ui-dialog', { detail: 'update-shipment-docs' }));
                    return;
                }

                const historyBtn = target.closest('.btn-view-purchasing-history');
                if (historyBtn) {
                    const materialName = historyBtn.dataset.materialName || '';
                    const historyUrl = historyBtn.dataset.historyUrl;
                    const modalEl = document.getElementById('progressHistoryModal');
                    const titleEl = document.getElementById('progressHistoryModalLabel');
                    const bodyEl = document.getElementById('progressHistoryModalBody');
                    if (!modalEl || !titleEl || !bodyEl || !historyUrl) return;

                    titleEl.textContent = window.AdasiI18n.t('purchasing.js.progress_history', { material: materialName });
                    const loadingLabel = window.AdasiI18n.t('purchasing.js.loading_history');
                    const inlineLoader = window.AdasiLoader?.createInlineLoader?.(loadingLabel);
                    if (inlineLoader) {
                        bodyEl.replaceChildren(inlineLoader);
                    } else {
                        bodyEl.innerHTML = '<div class="ui-inline-loading" role="status" aria-live="polite"><div class="ui-inline-loading__pill"><span class="ui-spinner" aria-hidden="true"></span><span class="ui-inline-loading__text"></span></div></div>';
                        bodyEl.querySelector('.ui-inline-loading__text').textContent = loadingLabel;
                    }

                    window.AdasiModal?.getOrCreateInstance?.(modalEl)?.show(historyBtn);

                    fetch(historyUrl, {
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                    })
                        .then((res) => {
                            if (!res.ok) throw new Error('Failed to load history');
                            return res.json();
                        })
                        .then((data) => {
                            if (!data.history || data.history.length === 0) {
                                const emptyEl = document.createElement('div');
                                emptyEl.className = 'tw:text-center tw:py-4 tw:text-on-surface-variant';
                                emptyEl.textContent = window.AdasiI18n.t('purchasing.js.no_progress');
                                bodyEl.replaceChildren(emptyEl);
                                return;
                            }
                            bodyEl.replaceChildren(renderProgressHistoryRows(data.history));
                        })
                        .catch(() => {
                            const errEl = document.createElement('div');
                            errEl.className = 'tw:rounded-ui-sm tw:border tw:border-error/40 tw:bg-error-container tw:text-error-container-foreground tw:py-2 tw:px-3';
                            errEl.textContent = window.AdasiI18n.t('purchasing.js.history_failed');
                            bodyEl.replaceChildren(errEl);
                        });
                    return;
                }

                const selectAllBtn = target.closest('.btn-select-all-tab');
                if (selectAllBtn) {
                    const docType = selectAllBtn.dataset.docType;
                    const tabData = batchPoDialogState.dataByDocType[docType];
                    if (!tabData) return;
                    tabData.rows.forEach((r) => {
                        if (r.eligible) {
                            tabData.selected.add(r.shipment);
                        }
                    });
                    renderBatchPoTabRows(docType);
                    syncBatchPoDialogControls();
                    return;
                }

                const clearTabBtn = target.closest('.btn-clear-tab');
                if (clearTabBtn) {
                    const docType = clearTabBtn.dataset.docType;
                    const tabData = batchPoDialogState.dataByDocType[docType];
                    if (!tabData) return;
                    tabData.selected.clear();
                    renderBatchPoTabRows(docType);
                    syncBatchPoDialogControls();
                }
            });

            document.getElementById('poMaterialProgressGrid')?.addEventListener('adasi:ag-grid:action', (event) => {
                const detail = event.detail || {};
                if (detail.action?.key !== 'history') return;
                event.preventDefault();
                const meta = detail.rowData?.meta || {};
                const materialName = meta.material_name || '';
                const historyUrl = meta.history_url || detail.action?.url;
                const modalEl = document.getElementById('progressHistoryModal');
                const titleEl = document.getElementById('progressHistoryModalLabel');
                const bodyEl = document.getElementById('progressHistoryModalBody');
                if (!modalEl || !titleEl || !bodyEl || !historyUrl) return;

                titleEl.textContent = window.AdasiI18n.t('purchasing.js.progress_history', { material: materialName });
                const loadingLabel = window.AdasiI18n.t('purchasing.js.loading_history');
                const inlineLoader = window.AdasiLoader?.createInlineLoader?.(loadingLabel);
                if (inlineLoader) {
                    bodyEl.replaceChildren(inlineLoader);
                } else {
                    bodyEl.innerHTML = '<div class="ui-inline-loading" role="status" aria-live="polite"><div class="ui-inline-loading__pill"><span class="ui-spinner" aria-hidden="true"></span><span class="ui-inline-loading__text"></span></div></div>';
                    bodyEl.querySelector('.ui-inline-loading__text').textContent = loadingLabel;
                }

                window.AdasiModal?.getOrCreateInstance?.(modalEl)?.show(detail.triggerEl || null);

                fetch(historyUrl, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                })
                    .then((res) => {
                        if (!res.ok) throw new Error('Failed to load history');
                        return res.json();
                    })
                    .then((data) => {
                        if (!data.history || data.history.length === 0) {
                            const emptyEl = document.createElement('div');
                            emptyEl.className = 'tw:text-center tw:py-4 tw:text-on-surface-variant';
                            emptyEl.textContent = window.AdasiI18n.t('purchasing.js.no_progress');
                            bodyEl.replaceChildren(emptyEl);
                            return;
                        }
                        bodyEl.replaceChildren(renderProgressHistoryRows(data.history));
                    })
                    .catch(() => {
                        const errEl = document.createElement('div');
                        errEl.className = 'tw:rounded-ui-sm tw:border tw:border-error/40 tw:bg-error-container tw:text-error-container-foreground tw:py-2 tw:px-3';
                        errEl.textContent = window.AdasiI18n.t('purchasing.js.history_failed');
                        bodyEl.replaceChildren(errEl);
                    });
            });

            document.addEventListener('change', (event) => {
                const target = event.target instanceof Element ? event.target : null;
                if (!target) return;

                if (target.id === 'shipmentDocTargetStatus') {
                    syncShipmentDocDialogControls();
                    return;
                }

                const tabTargetEl = target.closest('.batch-po-tab-target');
                if (tabTargetEl) {
                    const docType = tabTargetEl.dataset.docType;
                    const tabData = batchPoDialogState.dataByDocType[docType];
                    if (!tabData) return;
                    tabData.targetStatus = tabTargetEl.value;
                    syncBatchPoDialogControls();
                }
            });

            document.addEventListener('input', (event) => {
                const target = event.target instanceof Element ? event.target : null;
                if (!target) return;

                if (target.id === 'shipmentDocTargetStatus' || target.id === 'shipmentDocReason') {
                    syncShipmentDocDialogControls();
                    return;
                }

                const tabReasonEl = target.closest('.batch-po-tab-reason');
                if (tabReasonEl) {
                    const docType = tabReasonEl.dataset.docType;
                    const tabData = batchPoDialogState.dataByDocType[docType];
                    if (!tabData) return;
                    tabData.reason = tabReasonEl.value;
                    syncBatchPoDialogControls();
                }
            });

            document.getElementById('btnSaveDocStatus')?.addEventListener('click', async function() {
                const saveBtn = this;
                const docId = document.getElementById('modalDocId')?.value || '';
                const newStatus = document.getElementById('modalDocStatus')?.value || '';
                const spinner = document.getElementById('docSpinner');

                spinner?.classList.remove('tw:hidden');
                saveBtn.disabled = true;

                try {
                    const url = @js(route('purchasing.po-documents.update', '__DOCUMENT_ID__')).replace('__DOCUMENT_ID__', encodeURIComponent(docId));
                    const response = await fetch(url, {
                        method: 'PUT',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                            'Accept': 'application/json'
                        },
                        body: new URLSearchParams({
                            _token: '{{ csrf_token() }}',
                            status: newStatus
                        })
                    });

                    let res = {};
                    try {
                        res = await response.json();
                    } catch {
                        res = {};
                    }

                    if (!response.ok || !res.success) {
                        throw new Error(res.message || 'Update failed');
                    }

                    const statusLabels = {
                        'pending': @json(__('purchasing.copy.not_available')), 'received': @json(\App\Support\StatusHelper::shipmentDocLabel('received')), 'verified': @json(\App\Support\StatusHelper::shipmentDocLabel('verified')),
                        'issued': @json(\App\Support\StatusHelper::shipmentDocLabel('issued')), 'processing': @json(\App\Support\StatusHelper::shipmentDocLabel('processing')), 'done': @json(\App\Support\StatusHelper::shipmentDocLabel('done'))
                    };
                    const statusClasses = {
                        'pending': 'ui-status-chip--neutral', 'received': 'ui-status-chip--info', 'verified': 'ui-status-chip--success',
                        'issued': 'ui-status-chip--info', 'processing': 'ui-status-chip--info', 'done': 'ui-status-chip--success'
                    };

                    const badge = document.getElementById('doc-badge-' + docId);
                    if (badge) {
                        badge.textContent = statusLabels[res.doc.status] || res.doc.status;
                        badge.className = 'ui-status-chip doc-status-badge ' + (statusClasses[res.doc.status] || 'ui-status-chip--neutral');
                        badge.setAttribute('data-status', res.doc.status);
                    }
                    const dateEl = document.getElementById('doc-date-' + docId);
                    if (dateEl) {
                        dateEl.textContent = res.doc.updated_at;
                    }

                    document.querySelectorAll(`.btn-update-doc[data-doc-id="${CSS.escape(String(docId))}"]`).forEach((btnEl) => {
                        btnEl.dataset.docStatus = res.doc.status;
                        btnEl.dataset.docStatusLabel = statusLabels[res.doc.status] || res.doc.status;
                    });

                    const completedStatuses = ['received', 'verified', 'done'];
                    const total = {{ $totalDocs }};
                    const completed = Array.from(document.querySelectorAll('.doc-status-badge'))
                        .filter((el) => completedStatuses.includes(el.getAttribute('data-status')))
                        .length;

                    const docsComplete = completed >= total;
                    const docProgressBadge = document.getElementById('docProgressBadge');
                    if (docProgressBadge) {
                        const progressTemplate = @js(__('status.meta.document_progress', ['completed' => '__COMPLETED__', 'total' => '__TOTAL__']));
                        docProgressBadge.textContent = progressTemplate
                            .replace('__COMPLETED__', String(completed))
                            .replace('__TOTAL__', String(total));
                        docProgressBadge.className = 'ui-status-chip ' + (docsComplete ? 'ui-status-chip--success' : 'ui-status-chip--warning');
                        docProgressBadge.setAttribute('data-ui-tooltip', docsComplete
                            ? @json(__('purchasing.copy.all_import_documents_are_complete'))
                            : @json(__('purchasing.copy.some_import_documents_still_need_to_be_completed_or_verified')));
                    }
                    window.initAdasiTooltips?.(document);

                    const updateModalEl = document.getElementById('updateDocModal');
                    if (updateModalEl) {
                        window.AdasiModal?.getInstance?.(updateModalEl)?.hide();
                    }

                    AdasiToast.show({
                        type: 'success',
                        title: @json(__('common.feedback.success')),
                        message: res.message,
                        autoClose: 1500
                    });
                } catch {
                    AdasiToast.show({
                        type: 'error',
                        title: @json(__('purchasing.copy.update_failed')),
                        message: @json(__('purchasing.copy.the_document_status_could_not_be_updated')),
                        autoClose: 4000
                    });
                } finally {
                    spinner?.classList.add('tw:hidden');
                    saveBtn.disabled = false;
                }
            });

            document.getElementById('btnSubmitShipmentDocStatus')?.addEventListener('click', async function() {
                const submitBtn = this;
                const targetStatus = document.getElementById('shipmentDocTargetStatus')?.value || '';
                const reason = (document.getElementById('shipmentDocReason')?.value || '').trim();
                const selectedRowsPayload = [];

                shipmentDocDialogState.rows.forEach((row) => {
                    if (row.eligible && shipmentDocDialogState.selectedShipments.has(row.shipment)) {
                        selectedRowsPayload.push({
                            shipment: row.shipment,
                            expected_status: row.status,
                            expected_attachment: row.attachment_hash || null
                        });
                    }
                });

                if (!targetStatus || selectedRowsPayload.length === 0) {
                    return;
                }

                const spinner = document.getElementById('shipmentDocSpinner');
                spinner?.classList.remove('tw:hidden');
                submitBtn.disabled = true;

                try {
                    const response = await fetch(shipmentDocDialogState.updateUrl, {
                        method: 'PUT',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                            'Accept': 'application/json'
                        },
                        body: JSON.stringify({
                            target_status: targetStatus,
                            reason: reason !== '' ? reason : null,
                            rows: selectedRowsPayload
                        })
                    });

                    let payload = {};
                    try {
                        payload = await response.json();
                    } catch {
                        payload = {};
                    }

                    if (response.ok && payload && payload.success) {
                        AdasiToast.show({
                            type: 'success',
                            title: @json(__('common.feedback.success')),
                            message: payload.message,
                            autoClose: 1500
                        });
                        window.location.reload();
                        return;
                    }

                    handleShipmentDocError(payload);
                } catch {
                    handleShipmentDocError({});
                } finally {
                    spinner?.classList.add('tw:hidden');
                    syncShipmentDocDialogControls();
                }
            });

            document.getElementById('btnConfirmArrival')?.addEventListener('click', () => {
                AdasiAlert.confirm({
                    title: @json(__('purchasing.copy.confirm_material_arrival')),
                    text: @json(__('purchasing.copy.the_arrival_date_will_be_set_to_today_and_qc_will_be_notified')),
                    confirmTone: 'success',
                    confirmText: @json(__('purchasing.audit_ui.confirm_arrival')),
                    cancelText: @json(__('purchasing.copy.cancel'))
                }).then((result) => {
                    if (result.isConfirmed) {
                        document.getElementById('arrivalForm')?.submit();
                    }
                });
            });

            document.getElementById('btnOpenBatchPoDocDialog')?.addEventListener('click', () => {
                initBatchPoDocDialog();
                window.dispatchEvent(new CustomEvent('open-ui-dialog', { detail: 'batch-update-po-docs' }));
            });

            document.getElementById('btnApplyGlobalToAllTabs')?.addEventListener('click', () => {
                const globalTarget = document.getElementById('batchPoGlobalTargetStatus')?.value || '';
                const globalReason = (document.getElementById('batchPoGlobalReason')?.value || '').trim();

                if (!globalTarget) {
                    return;
                }

                batchPoDialogState.docTypes.forEach((docType) => {
                    const tabData = batchPoDialogState.dataByDocType[docType];
                    tabData.targetStatus = globalTarget;
                    tabData.reason = globalReason;
                    const targetInput = document.getElementById(`batchPoTabTarget_${docType}`);
                    if (targetInput) targetInput.value = globalTarget;
                    const reasonInput = document.getElementById(`batchPoTabReason_${docType}`);
                    if (reasonInput) reasonInput.value = globalReason;

                    if (tabData.selected.size === 0) {
                        tabData.rows.forEach((r) => {
                            if (r.eligible) {
                                tabData.selected.add(r.shipment);
                            }
                        });
                        renderBatchPoTabRows(docType);
                    }
                });

                syncBatchPoDialogControls();
            });

            document.getElementById('btnSubmitBatchPoDocStatus')?.addEventListener('click', async function() {
                const submitBtn = this;
                const documentsPayload = {};

                batchPoDialogState.docTypes.forEach((docType) => {
                    const tabData = batchPoDialogState.dataByDocType[docType];
                    if (tabData.selected.size > 0 && tabData.targetStatus) {
                        const rowsPayload = [];
                        tabData.rows.forEach((row) => {
                            if (row.eligible && tabData.selected.has(row.shipment)) {
                                rowsPayload.push({
                                    shipment: row.shipment,
                                    expected_status: row.status,
                                    expected_attachment: row.attachment_hash || null
                                });
                            }
                        });

                        if (rowsPayload.length > 0) {
                            documentsPayload[docType] = {
                                target_status: tabData.targetStatus,
                                reason: (tabData.reason || '').trim() || null,
                                rows: rowsPayload
                            };
                        }
                    }
                });

                if (Object.keys(documentsPayload).length === 0) {
                    return;
                }

                const spinner = document.getElementById('batchPoDocSpinner');
                spinner?.classList.remove('tw:hidden');
                submitBtn.disabled = true;

                try {
                    const response = await fetch(batchPoDialogState.updateUrl, {
                        method: 'PUT',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                            'Accept': 'application/json'
                        },
                        body: JSON.stringify({
                            documents: documentsPayload
                        })
                    });

                    let payload = {};
                    try {
                        payload = await response.json();
                    } catch {
                        payload = {};
                    }

                    if (response.ok && payload && payload.success) {
                        AdasiToast.show({
                            type: 'success',
                            title: @json(__('common.feedback.success')),
                            message: payload.message,
                            autoClose: 1500
                        });
                        window.location.reload();
                        return;
                    }

                    handleBatchPoError(payload);
                } catch {
                    handleBatchPoError({});
                } finally {
                    spinner?.classList.add('tw:hidden');
                    syncBatchPoDialogControls();
                }
            });
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', bootPoShow);
        } else {
            bootPoShow();
        }
    })();
</script>
@endpush
