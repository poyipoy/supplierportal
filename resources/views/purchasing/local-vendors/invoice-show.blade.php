@extends('layouts.app')
@section('title', __('finance.invoice_ui.audit_title', ['number' => $invoice->invoice_number]))
@section('page-title', __('accounting.labels.read_only'))

@section('content')
@php
    $latestRev = $invoice->revisions->last();
    $rupiah = fn ($amount, int $decimals = 0) => 'Rp '.$regionalFormatter->number(number_format($amount, $decimals, ',', '.'), 'indonesian');

    // Top pane: the invoice's own record (1:1 attributes) and the read-only verification results.
    $topTabs = [
        ['id' => 'invoice-info', 'label' => __('finance.record.tab_invoice')],
        ['id' => 'invoice-verification', 'label' => __('finance.record.tab_verification')],
    ];

    // Bottom pane: satellites (supplier documents and the audit timeline).
    $bottomTabs = [
        ['id' => 'invoice-documents', 'label' => __('common.record_workspace.tab_documents'), 'count' => $latestRev ? $latestRev->documents->count() : 0],
        ['id' => 'invoice-timeline', 'label' => __('common.record_workspace.tab_timeline'), 'count' => $invoice->statusHistories->count()],
    ];
@endphp

<x-ui.record-workspace
    id="invoice-ws"
    storage-key="purchasing.local-vendor-invoice"
    :top-tabs="$topTabs"
    top-active="invoice-info"
    :bottom-tabs="$bottomTabs"
    bottom-active="invoice-documents"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="__('finance.invoice_ui.audit_heading', ['number' => $invoice->invoice_number])"
            :description="__('finance.invoice_ui.reference', ['number' => $invoice->submission_number, 'supplier' => $invoice->supplier->supplier?->company_name ?: $invoice->supplier->name])"
            :eyebrow="__('finance.invoice_ui.audit_eyebrow')"
            menu-id="purchasing-local-vendor-invoice-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::localInvoiceTone($invoice->status)" size="md">
                    {{ \App\Support\StatusHelper::localInvoiceLabel($invoice->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="route('purchasing.local-vendors.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('finance.invoice_ui.back_vendor') }}</span>
                </x-ui.button>
                @if($invoice->receipt)
                    <x-ui.button :href="route('finance.invoices.receipt', $invoice)" variant="outline" size="sm">
                        <x-ui.icon name="printer" size="sm" />
                        <span>{{ __('finance.invoice_ui.receipt_view') }}</span>
                    </x-ui.button>
                @endif
                @if($invoice->hasPaymentAdvice())
                    <x-ui.button :href="route('finance.invoices.payment-advice.print', $invoice)" variant="outline" size="sm" data-pdf-preview>
                        <x-ui.icon name="file-text" size="sm" />
                        <span>{{ __('local_invoice.actions.payment_advice') }}</span>
                    </x-ui.button>
                @endif
            </x-slot:actions>
            <x-slot:references>
                @if(app(\App\Services\MenuAccess\MenuAccessService::class)->canAccessSlug(auth()->user(), 'purchasing.local-vendors'))
                    <x-ui.grid-command-item
                        icon="git-branch"
                        data-smart-panel-trigger
                        data-entity-type="local-invoice"
                        :data-entity-hash="$invoice->hashid"
                        :data-smart-panel-url="\App\Support\PortalPath::routePath('context-panel.show', ['entityType' => 'local-invoice', 'hash' => $invoice->hashid])"
                    >{{ __('smart_panel.trigger') }}</x-ui.grid-command-item>
                @endif
            </x-slot:references>
        </x-ui.page-header>

        @if($invoice->has_po_discrepancy)
            <x-ui.alert tone="warning" :band="true" :title="__('finance.invoice_ui.discrepancy')">
                {{ __('finance.invoice_ui.discrepancy_help', ['invoice' => $regionalFormatter->number(number_format($invoice->invoice_amount, 0, ',', '.'), 'indonesian'), 'remaining' => $regionalFormatter->number(number_format($invoice->po_remaining_snapshot ?? 0, 0, ',', '.'), 'indonesian')]) }}
            </x-ui.alert>
        @endif
    </x-slot:header>

    {{-- Header tab: invoice record (Billing | Amounts | Payment and due date) --}}
    <x-ui.record-pane id="invoice-info" :active="true">
        <x-ui.record-columns :count="3">
            <x-ui.record-fields :title="__('local_invoice.labels.billing_information')">
                <x-ui.record-field :label="__('local_invoice.receipt.invoice_number')" :value="$invoice->invoice_number" />
                <x-ui.record-field :label="__('local_invoice.labels.invoice_date')" :value="$invoice->invoice_date ? $regionalFormatter->date($invoice->invoice_date, 'human') : null" :numeric="true" />
                <x-ui.record-field :label="__('finance.invoice_ui.invoice_status')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localInvoiceTone($invoice->status)" size="sm">
                        {{ \App\Support\StatusHelper::localInvoiceLabel($invoice->status) }}
                    </x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('finance.invoice_ui.po_source', ['source' => $invoice->po_source])" :value="$invoice->po_number" :numeric="true" />
                <x-ui.record-field :label="__('finance.invoice_ui.gr_reference')" :value="$invoice->gr_reference" />
                <x-ui.record-field :label="__('local_invoice.labels.delivery_date_short')" :value="$regionalFormatter->date($invoice->physical_delivery_date, 'human')" :numeric="true" />
                @if($invoice->tax_invoice_number)
                    <x-ui.record-field :label="__('local_invoice.detail.tax_number')" :value="$invoice->tax_invoice_number" :numeric="true" />
                @endif
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('local_invoice.detail.dpp')" :value="$rupiah($invoice->invoice_amount)" :numeric="true" />
                <x-ui.record-field :label="'PPN ('.($invoice->ppn_scheme ?? '11%').')'" :value="$rupiah($invoice->tax_amount)" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.form.total_summary')" :value="$rupiah($invoice->invoice_amount + $invoice->tax_amount)" :numeric="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('local_invoice.labels.payment_and_due')">
                <x-ui.record-field :label="__('finance.invoice_ui.cashier_date')" :value="$invoice->cashier_received_at ? $regionalFormatter->timestamp($invoice->cashier_received_at, 'datetime') : __('local_invoice.detail.await_physical')" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.detail.payment_term')" :value="trans_choice('local_invoice.table.term_days', $invoice->payment_term_days_snapshot ?? 30)" />
                <x-ui.record-field :label="__('local_invoice.labels.due_date')" :numeric="true">
                    <span @class(['tw:text-error' => $invoice->isOverdue()])>{{ $invoice->due_date ? $regionalFormatter->date($invoice->due_date, 'human') : __('finance.waiting_cashier') }}</span>
                </x-ui.record-field>
                @if($invoice->due_date)
                    <x-ui.record-field :label="__('finance.record.due_status')">
                        <x-ui.status-chip :tone="$invoice->isOverdue() ? 'error' : 'success'" size="sm">
                            {{ $invoice->remainingDays() < 0 ? trans_choice('local_invoice.table.overdue_days', abs($invoice->remainingDays())) : trans_choice('local_invoice.table.remaining_days', $invoice->remainingDays()) }}
                        </x-ui.status-chip>
                    </x-ui.record-field>
                @endif
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    {{-- Header tab: read-only Section A (documents) and Section B (tax) results --}}
    <x-ui.record-pane id="invoice-verification">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('finance.labels.document_results')">
                @if($verification)
                    <x-ui.record-field :label="__('finance.labels.doc_invoice')" :value="$verification->invoice_check" />
                    <x-ui.record-field :label="__('finance.labels.doc_tax')" :value="$verification->tax_invoice_check" />
                    <x-ui.record-field :label="__('finance.labels.doc_po')" :value="$verification->po_check" />
                    <x-ui.record-field :label="__('finance.labels.doc_dn')" :value="$verification->delivery_note_check" />
                    <x-ui.record-field :label="__('finance.labels.doc_gr')" :value="$verification->gr_check" />
                @else
                    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.invoice_ui.section_a_empty') }}</p>
                @endif
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('finance.labels.tax_results')">
                @if($verification)
                    <x-ui.record-field :label="rtrim(__('finance.labels.ppn_status'), ':')" :value="$verification->ppn_status" />
                    <x-ui.record-field :label="__('finance.invoice_ui.ppn_verified')" :value="$rupiah($verification->verified_ppn ?? $invoice->tax_amount)" :numeric="true" />
                    <x-ui.record-field :label="__('finance.invoice_ui.pph23_verified')" :value="$verification->pph_23_applicable ? __('finance.invoice_ui.tax_rate_amount', ['amount' => $regionalFormatter->number(number_format($verification->pph_23_amount, 0, ',', '.'), 'indonesian'), 'rate' => $verification->pph_23_rate]) : __('local_invoice.labels.none')" :numeric="true" />
                    @if($verification->pph_4_2_applicable)
                        <x-ui.record-field label="PPh 4(2)" :value="$rupiah($verification->pph_4_2_amount)" :numeric="true" />
                    @endif
                    @if($verification->pph_21_applicable)
                        <x-ui.record-field label="PPh 21" :value="$rupiah($verification->pph_21_amount)" :numeric="true" />
                    @endif
                    @if($verification->tax_notes)
                        <x-ui.record-field :label="__('local_invoice.labels.tax_notes')" :wide="true">
                            <em>{{ $verification->tax_notes }}</em>
                        </x-ui.record-field>
                    @endif
                @else
                    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.invoice_ui.section_b_empty') }}</p>
                @endif
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-slot:bottom>
        {{-- Supplier documents (latest revision) --}}
        <x-ui.record-pane id="invoice-documents" :active="true">
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.copy_review.vendor_docs') }}</p>
            @include('local-invoices.partials._documents_grid', [
                'documents' => $latestRev ? $latestRev->documents : collect()
            ])
        </x-ui.record-pane>

        {{-- Audit timeline: status history --}}
        <x-ui.record-pane id="invoice-timeline">
            <x-ui.timeline type="local-invoice" :document="$invoice" />
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>
@endsection
