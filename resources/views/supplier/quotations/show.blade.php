@extends('layouts.app')

@section('title', __('supplier.titles.quotation', ['number' => $quotation->purchaseRequisition->pr_number ?? '-']))
@section('page-title', __('supplier.copy.quotation_details'))

@section('content')
@php
    $requisition = $quotation->purchaseRequisition;
    $relatedPos = collect();
    $awardedCount = 0;
    $isPartial = false;
    if ($quotation->status === 'accepted') {
        $awardedCount = $quotation->items->filter(fn ($i) => $i->award && $i->award->purchase_order_id)->count();
        $isPartial = $awardedCount > 0 && $awardedCount < $quotation->items->count();
        $relatedPos = $quotation->items
            ->map(fn ($i) => $i->award?->purchaseOrder)
            ->filter()
            ->merge($quotation->purchaseOrders)
            ->unique('id')
            ->values();
    }
    $bottomTabs = [
        ['id' => 'quotation-items', 'label' => __('procurement.quotation.detail_title'), 'count' => $quotation->items->count()],
    ];
@endphp

<x-ui.record-workspace
    id="supplier-quotation-ws"
    storage-key="supplier.quotation"
    :bottom-tabs="$bottomTabs"
    bottom-active="quotation-items"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="supplier-quotation-menu"
            :record-nav="$recordNav ?? null"
            :title="__('purchasing.closure.quotation_title', ['number' => $requisition->pr_number ?? '-'])"
            :eyebrow="__('supplier.copy.submitted_quotation')"
            :description="__('supplier.copy.review_your_submitted_prices_availability_parameters_supporting_mtc_files_and_purchasing_evaluation')"
            :breadcrumbs="[
                __('purchasing.breadcrumbs.dashboard') => route('supplier.dashboard'),
                __('purchasing.breadcrumbs.quotation_periods') => route('supplier.quotations.index'),
                ($requisition->period->display_label ?? __('purchasing.breadcrumbs.requisitions')) => route('supplier.quotations.period', $requisition->period_id),
                __('purchasing.breadcrumbs.quotation_details') => null,
            ]"
        >
            <x-slot:status>
                <x-status-badge type="quotation" :status="$quotation->status" size="lg" />
            </x-slot:status>
            <x-slot:actions>
                @if(!$conversation && in_array($quotation->status, \App\Models\Quotation::CHAT_STATUSES, true))
                    <form action="{{ route('supplier.conversations.start', $quotation) }}" method="POST" data-chat-start-form data-managed-submit>
                        @csrf
                        <x-ui.button type="submit" variant="outline" size="sm">
                            <x-ui.icon name="message-square" size="sm" />
                            <span>{{ __('common.chat.title') }}</span>
                        </x-ui.button>
                    </form>
                @endif
                @if($quotation->status === 'revision_requested')
                    <x-ui.button :href="route('supplier.quotations.create', $requisition)" variant="primary" size="sm">
                        <x-ui.icon name="square-pen" size="sm" />
                        <span>{{ __('supplier.copy.revise_quotation') }}</span>
                    </x-ui.button>
                @endif
            </x-slot:actions>
            @if($relatedPos->isNotEmpty())
                <x-slot:references>
                    @foreach($relatedPos as $po)
                        <x-ui.grid-command-item
                            icon="receipt"
                            :href="route('supplier.purchase-orders.show', $po)"
                        >{{ __('supplier.copy.view_purchase_order', ['po' => $po->po_number]) }}</x-ui.grid-command-item>
                    @endforeach
                </x-slot:references>
            @endif
            <x-slot:menu>
                @if($conversation)
                    <x-ui.grid-command-item
                        icon="message-square"
                        :href="route('supplier.conversations.show', $conversation)"
                        data-open-chat-conversation="{{ $conversation->getRouteKey() }}"
                    >{{ $quotation->status === 'revision_requested' ? __('supplier.copy.open_revision_chat') : __('common.chat.title') }}</x-ui.grid-command-item>
                    <x-ui.grid-command-item :separator="true" />
                @endif
                <x-ui.grid-command-item
                    icon="file-spreadsheet"
                    :href="route('supplier.export.quotations.detail', $quotation)"
                    data-async-export
                    data-export-source-singular="{{ __('exports.sources.quotation') }}"
                    data-export-source-plural="{{ __('exports.sources.quotations') }}"
                    data-export-source-count="1"
                    data-export-filtered="false"
                    data-export-row-label="{{ __('supplier.copy.quotation_item_rows') }}"
                    data-export-row-explanation="{{ __('supplier.copy.each_quotation_item_will_be_written_as_a_separate_excel_row') }}"
                >{{ __('supplier.copy.export_excel') }}</x-ui.grid-command-item>
            </x-slot:menu>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Top pane (Decision 24 order): Procurement Context | Commercial Terms and Status | Text and Follow-up. --}}
    <x-ui.record-columns :count="3">
        <x-ui.record-fields :title="__('common.record_workspace.group_general')" data-quotation-section="context">
            <x-ui.record-field :label="__('supplier.copy.procurement_period')" :value="$requisition->period->display_label ?? null" />
            <x-ui.record-field :label="__('supplier.copy.requisition_reference')" :value="$requisition->pr_number" />
            <x-ui.record-field :label="__('procurement.logistics.port_of_discharge')" :value="\App\Support\Procurement\LogisticsTerms::portLabel($requisition->port_of_discharge)" />
            <x-ui.record-field :label="__('procurement.logistics.incoterm')" :value="\App\Support\Procurement\LogisticsTerms::incotermLabel($requisition->incoterm)" />
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_control')" data-quotation-section="terms">
            <x-ui.record-field :label="__('common.fields.status')" data-quotation-section="status">
                <x-status-badge type="quotation" :status="$quotation->status" />
            </x-ui.record-field>
            <x-ui.record-field :label="__('supplier.copy.date_submitted')" :value="$quotation->submitted_at ? $regionalFormatter->timestamp($quotation->submitted_at, 'datetime_comma') : null" :numeric="true" />
            <x-ui.record-field :label="__('supplier.copy.exchange_rate_snapshot')" :numeric="true">
                @if($quotation->exchange_rate)
                    1 {{ $quotation->currency }} = Rp {{ $regionalFormatter->groupedDecimal($quotation->exchange_rate->rate_to_idr) }}
                @endif
            </x-ui.record-field>
            <x-ui.record-field :label="__('supplier.copy.supplier_estimate_delivery')" :value="$quotation->estimated_delivery ? $regionalFormatter->date(\Carbon\Carbon::parse($quotation->estimated_delivery), 'full_human') : null" :numeric="true" />
            <x-ui.record-field :label="__('supplier.copy.valid_until')" :value="$quotation->validity_period ? $regionalFormatter->date(\Carbon\Carbon::parse($quotation->validity_period), 'full_human') : null" :numeric="true" />
        </x-ui.record-fields>

        <div class="tw:grid tw:min-w-0 tw:content-start tw:gap-3">
            <x-ui.record-fields :title="__('common.record_workspace.group_text')">
                <x-ui.record-field :label="__('supplier.copy.purchasing_instructions')" :value="$requisition->notes ?: __('supplier.copy.no_additional_notes_provided')" :wide="true" />
                <x-ui.record-field :label="__('supplier.copy.payment_terms')" :value="$quotation->payment_terms ?: __('supplier.copy.standard_terms')" :wide="true" />
                @if($quotation->general_notes)
                    <x-ui.record-field :label="__('supplier.copy.general_notes')" :value="$quotation->general_notes" :wide="true" />
                @endif
                @if($quotation->reviewer_notes)
                    <x-ui.record-field :label="__('supplier.copy.purchasing_reviewer_notes')" :value="$quotation->reviewer_notes" :wide="true" />
                @endif
            </x-ui.record-fields>

            {{-- Follow-up: one notice for the current state; the per-item award sits in the item table. --}}
            @if($quotation->status === 'revision_requested')
                <x-ui.alert tone="warning" :title="__('supplier.copy.revision_requested')">{{ __('supplier.copy.purchasing_requested_a_revision_update_unit_prices_estimated_delivery_and_validity_date_before_resub') }}</x-ui.alert>
            @elseif($quotation->status === 'rejected')
                <x-ui.alert tone="error" :title="__('supplier.copy.quotation_not_selected')">{{ __('supplier.copy.this_quotation_was_not_selected_for_an_order_by_adasi_purchasing') }}</x-ui.alert>
            @elseif($quotation->status === 'accepted')
                @if($isPartial)
                    <x-ui.alert tone="warning" :title="__('supplier.copy.partial_award')">
                        {{ trans_choice('common.final_review.awarded_items', $quotation->items->count(), ['awarded' => $awardedCount, 'total' => $quotation->items->count()]) }}
                    </x-ui.alert>
                @else
                    <x-ui.alert tone="success" :title="__('supplier.copy.quotation_selected')">{{ __('supplier.copy.an_official_po_will_be_issued_through_the_procurement_workflow') }}</x-ui.alert>
                @endif
            @else
                <x-ui.alert tone="info" :title="__('supplier.copy.commercial_evaluation_pending')">{{ __('supplier.copy.your_quotation_has_been_recorded_and_is_waiting_for_evaluation_by_purchasing') }}</x-ui.alert>
            @endif
        </div>
    </x-ui.record-columns>

    <x-slot:bottom>
        {{-- Detail Quotation: the id keeps the former #quotation-items hash target opening this tab. --}}
        <x-ui.record-pane id="quotation-items" :active="true">
            <div class="tw:min-w-0" data-quotation-section="detail">
                @include('quotations._items_readonly_table', ['quotation' => $quotation, 'showAward' => $quotation->status === 'accepted'])
            </div>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>
@endsection
