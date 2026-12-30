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
                    <x-ui.icon name="file-text" size="sm" />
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
<dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="updateDocModal" aria-labelledby="modalDocTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="modalDocTitle">{{ __('purchasing.copy.update_document_status') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('purchasing.copy.close')" data-ui-modal-close />
            </div>
            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="button" id="btnSaveDocStatus" class="ui-ag-command ui-motion ui-focus-ring">
                        <span class="ui-spinner tw:hidden" id="docSpinner" aria-hidden="true"></span>
                        <x-ui.icon name="check" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold">{{ __('purchasing.copy.save_changes') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('purchasing.copy.cancel') }}</span>
                    </button>
                </div>
            </div>
            <div class="modal-body">
                <input type="hidden" id="modalDocId">
                <div class="ui-infor-dialog__fields">
                    <label class="ui-infor-dialog__label" for="modalDocStatus">{{ __('purchasing.copy.select_new_status') }}</label>
                    <div class="ui-infor-dialog__control">
                        <select class="ui-select ui-select--sm" id="modalDocStatus"></select>
                    </div>
                </div>
            </div>
            <div class="ui-infor-dialog__statusbar">
                <span class="ui-tabular-nums">{{ $po->po_number }}</span>
            </div>
        </div>
    </div>
</dialog>

{{-- Shared Progress History Modal --}}
<dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="progressHistoryModal" aria-labelledby="progressHistoryModalLabel" closedby="any">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="progressHistoryModalLabel">
                    {{ __('purchasing.copy.material_progress_history') }}
                </h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('purchasing.copy.close')" data-ui-modal-close />
            </div>
            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('purchasing.copy.close') }}</span>
                    </button>
                </div>
            </div>
            <div class="modal-body" id="progressHistoryModalBody">
                <x-ui.inline-loader :label="__('purchasing.copy.loading_history')" class="tw:py-6" />
            </div>
            <div class="ui-infor-dialog__statusbar">
                <span class="ui-tabular-nums">{{ $po->po_number }}</span>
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
                        <x-ui.icon name="check-check" size="sm" />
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
                        <button class="tw:inline-flex tw:items-center tw:gap-1 tw:px-3 tw:py-1.5 tw:rounded-t-ui-sm tw:border tw:border-b-0 tw:border-outline-strong tw:bg-surface-container-low tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:cursor-pointer tw:transition-colors tw:hover:bg-surface tw:aria-selected:bg-surface tw:aria-selected:text-primary ui-focus-ring {{ $loop->first ? 'active' : '' }}"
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

@php
    $shipmentDocLabels = collect(['received', 'verified', 'issued', 'processing', 'done'])
        ->mapWithKeys(fn (string $status) => [$status => \App\Support\StatusHelper::shipmentDocLabel($status)]);
    $poDetailConfig = [
        'progress' => $customsProgress ?? ['documents' => []],
        'ranks' => \App\Models\PoDocument::STATUS_RANKS,
        'documentStatusLabels' => ['pending' => __('purchasing.copy.not_available'), ...$shipmentDocLabels],
        'shipmentStatusLabels' => collect(['draft', 'submitted', 'arrived', 'cancelled'])
            ->mapWithKeys(fn (string $status) => [$status => \App\Support\StatusHelper::shipmentLabel($status)]),
        'totalDocuments' => $totalDocs,
        'batchUpdateUrl' => route('purchasing.purchase-orders.documents.shipments.batch-update', $po),
        'legacyDocumentUrl' => route('purchasing.po-documents.update', '__DOCUMENT_ID__'),
        'copy' => [
            'success' => __('common.feedback.success'),
            'cancel' => __('purchasing.copy.cancel'),
            'not_available' => __('purchasing.copy.not_available'),
            'history_qty' => __('purchasing.copy.supplier_controlled_qty_snapshot'),
            'history_estimated_ready' => __('purchasing.copy.estimated_ready'),
            'history_updated_by' => __('purchasing.copy.updated_by'),
            'supplier_user' => __('purchasing.copy.supplier_user'),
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
            'update_document' => __('common.final_review.update_document'),
            'document_progress' => __('status.meta.document_progress', ['completed' => '__COMPLETED__', 'total' => '__TOTAL__']),
            'documents_complete' => __('purchasing.copy.all_import_documents_are_complete'),
            'documents_incomplete' => __('purchasing.copy.some_import_documents_still_need_to_be_completed_or_verified'),
            'legacy_failed_title' => __('purchasing.copy.update_failed'),
            'legacy_failed' => __('purchasing.copy.the_document_status_could_not_be_updated'),
            'arrival_title' => __('purchasing.copy.confirm_material_arrival'),
            'arrival_text' => __('purchasing.copy.the_arrival_date_will_be_set_to_today_and_qc_will_be_notified'),
            'arrival_confirm' => __('purchasing.audit_ui.confirm_arrival'),
        ],
    ];
@endphp
<script type="application/json" data-po-detail-config>@json($poDetailConfig)</script>
@endsection
