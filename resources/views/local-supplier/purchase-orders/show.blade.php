@extends('layouts.app')
@section('title', __('local_procurement.closure.po_detail_title', ['number' => $purchaseOrder->po_number]))
@section('page-title', __('local_procurement.list.detail_short'))

@section('content')
@php
    $activeGrCount = $purchaseOrder->active_gr_count;
    $invoicedAmount = \App\Support\Money::sum($purchaseOrder->invoices->whereNotIn('status', [\App\Models\LocalInvoice::STATUS_REJECTED, \App\Models\LocalInvoice::STATUS_CANCELLED])->pluck('invoice_amount'));
    $remainingPoCeiling = \App\Support\Money::atLeastZero(\App\Support\Money::subtract($purchaseOrder->total_amount, $invoicedAmount));
    $latestPoDocument = $purchaseOrder->latestPoDocument();

    // Top pane: the PO's own record (1:1 attributes).
    $topTabs = [['id' => 'local-po-record', 'label' => __('local_procurement.record.tab_order')]];

    // Bottom pane: satellites (1:N collections). Goods Receipts opens first.
    $bottomTabs = [
        ['id' => 'local-po-gr', 'label' => __('local_procurement.record.tab_goods_receipts'), 'count' => $activeGrCount],
        ['id' => 'local-po-invoices', 'label' => __('local_procurement.record.tab_invoices'), 'count' => $purchaseOrder->invoices->count()],
    ];
@endphp

<x-ui.record-workspace
    id="local-supplier-po-ws"
    storage-key="local-supplier.po"
    :top-tabs="$topTabs"
    top-active="local-po-record"
    :bottom-tabs="$bottomTabs"
    bottom-active="local-po-gr"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="$purchaseOrder->po_number"
            :description="__('local_procurement.review.po_document', ['date' => $regionalFormatter->date($purchaseOrder->po_date, 'human') ?? '-', 'amount' => $regionalFormatter->money($purchaseOrder->total_amount)])"
            :eyebrow="__('local_procurement.list.detail_short')"
            :record-nav="$recordNav ?? null"
            menu-id="local-supplier-po-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($purchaseOrder->status)">
                    {{ \App\Support\StatusHelper::localFinanceLabel($purchaseOrder->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="route('local-supplier.purchase-orders.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('local_invoice.form.back_list') }}</span>
                </x-ui.button>
                @if($purchaseOrder->status === 'OPEN')
                    <x-ui.button :href="route('local-supplier.invoices.create')" :disabled="(bool) ($supplierAuditInvoiceBlock ?? null)" :title="$supplierAuditInvoiceBlockReason ?? null" :aria-describedby="($supplierAuditInvoiceBlock ?? null) ? 'supplierAuditInvoiceBlockMessage' : null" variant="primary" size="sm">
                        <x-ui.icon name="plus" size="sm" />
                        <span>{{ __('local_invoice.actions.submit') }}</span>
                    </x-ui.button>
                    @include('local-supplier.supplier-audits._invoice-block-banner')
                @endif
            </x-slot:actions>
            <x-slot:references>
                <x-ui.grid-command-item
                    icon="git-branch"
                    data-smart-panel-trigger
                    data-entity-type="local-po"
                    :data-entity-hash="$purchaseOrder->hashid"
                    :data-smart-panel-url="\App\Support\PortalPath::routePath('context-panel.show', ['entityType' => 'local-po', 'hash' => $purchaseOrder->hashid])"
                >{{ __('smart_panel.trigger') }}</x-ui.grid-command-item>
            </x-slot:references>
            @if($latestPoDocument)
                <x-slot:menu>
                    <x-ui.grid-command-item :href="route('attachments.show', $latestPoDocument)" data-pdf-preview icon="file-text">
                        {{ __('local_procurement.actions.download_po') }}
                    </x-ui.grid-command-item>
                </x-slot:menu>
            @endif
        </x-ui.page-header>
    </x-slot:header>

    {{-- Header tab: PO record (General | Amounts | Text) --}}
    <x-ui.record-pane id="local-po-record" :active="true">
        <x-ui.record-columns :count="3">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('local_procurement.record.po_number')" :value="$purchaseOrder->po_number" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.record.po_date')" :value="$regionalFormatter->date($purchaseOrder->po_date, 'human')" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.pr.label')">
                    <span class="ui-tabular-nums" style="overflow-wrap: anywhere;">{{ filled($purchaseOrder->pr_number) ? $purchaseOrder->pr_number : __('local_procurement.pr.empty') }}</span>
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_invoice.labels.status')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($purchaseOrder->status)" size="sm">
                        {{ \App\Support\StatusHelper::localFinanceLabel($purchaseOrder->status) }}
                    </x-ui.status-chip>
                </x-ui.record-field>
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('local_procurement.record.group_amounts')">
                <x-ui.record-field :label="__('local_procurement.review.ceiling_value')" :value="'Rp ' . $regionalFormatter->money($purchaseOrder->total_amount, 0)" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.record.invoiced_amount')" :value="'Rp ' . $regionalFormatter->money($invoicedAmount, 0)" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.labels.remaining_ceiling')" :value="'Rp ' . $regionalFormatter->money($remainingPoCeiling, 0)" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.labels.gr_total')" :value="number_format($activeGrCount)" :numeric="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_text')">
                <x-ui.record-field :label="__('local_procurement.labels.po_description_notes')" :wide="true">
                    {{ $purchaseOrder->description === 'Imported via Infor ERP Purchase Order' ? __('local_procurement.provenance.imported_po') : ($purchaseOrder->description ?: __('local_procurement.closure.po_no_notes')) }}
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_invoice.labels.attached_documents')" :wide="true">
                    @if($latestPoDocument)
                        <a href="{{ route('attachments.show', $latestPoDocument) }}" data-pdf-preview class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-primary tw:font-semibold tw:no-underline tw:hover:underline">
                            <x-ui.icon name="file-text" size="sm" />
                            <span>{{ $latestPoDocument->file_name }}</span>
                        </a>
                    @else
                        <span class="tw:text-on-surface-variant tw:italic">{{ __('local_procurement.empty.po_document') }}</span>
                    @endif
                </x-ui.record-field>
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-slot:bottom>
        {{-- Satellite: goods receipts (read-only AG Grid feed) --}}
        <x-ui.record-pane id="local-po-gr" :active="true" :fill="true">
            @include('finance.local-procurement._gr_table', ['routePrefix' => 'local-supplier.purchase-orders', 'readOnly' => true, 'grHeight' => 'var(--ui-record-grid-height, 24rem)'])
        </x-ui.record-pane>

        {{-- Satellite: invoices linked to this PO --}}
        <x-ui.record-pane id="local-po-invoices">
            @if($purchaseOrder->invoices->isNotEmpty())
                <x-ui.data-table
                    :title="__('local_procurement.labels.invoice_history')"
                    :description="__('local_procurement.review.invoice_po', ['po' => $purchaseOrder->po_number])"
                >
                    <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('local_invoice.receipt.invoice_number') }}</th>
                                <th scope="col">{{ __('local_invoice.labels.invoice_date') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('local_procurement.review.dpp') }}</th>
                                <th scope="col" class="tw:text-center">{{ __('local_invoice.labels.status') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($purchaseOrder->invoices as $inv)
                                <tr>
                                    <td class="ui-tabular-nums tw:font-bold tw:text-on-surface ui-col-data-name">
                                        {{ $inv->invoice_number }}
                                    </td>
                                    <td>
                                        <span class="tw:text-ui-xs tw:text-on-surface-variant">
                                            {{ $regionalFormatter->date($inv->invoice_date, 'human') ?? '—' }}
                                        </span>
                                    </td>
                                    <td class="tw:text-end ui-tabular-nums tw:font-bold tw:text-on-surface">
                                        Rp {{ $regionalFormatter->money($inv->invoice_amount) }}
                                    </td>
                                    <td class="tw:text-center">
                                        <x-ui.status-chip :tone="\App\Support\StatusHelper::localInvoiceTone($inv->status)">
                                            {{ \App\Support\StatusHelper::localInvoiceLabel($inv->status) }}
                                        </x-ui.status-chip>
                                    </td>
                                    <td class="tw:text-end">
                                        <x-ui.row-action
                                            :href="route('local-supplier.invoices.show', $inv)"
                                            :context="$inv->invoice_number"
                                        />
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-ui.data-table>
            @else
                <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('local_procurement.record.no_invoices') }}</p>
            @endif
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>
@endsection
