@extends('layouts.app')
@section('title', __('finance.invoice_ui.page_title', ['number' => $invoice->invoice_number]))
@section('page-title', __('finance.labels.verification'))

@section('content')
@php
    $isLocked = (bool) ($verification?->is_locked || in_array($invoice->status, [
        \App\Models\LocalInvoice::STATUS_READY_TO_PAY,
        \App\Models\LocalInvoice::STATUS_PAID,
        \App\Models\LocalInvoice::STATUS_REJECTED,
        \App\Models\LocalInvoice::STATUS_CANCELLED,
    ], true));
    $isWaitingPhysical = $invoice->status === \App\Models\LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT;
    $showSections = in_array($invoice->status, [\App\Models\LocalInvoice::STATUS_UNDER_VERIFICATION, \App\Models\LocalInvoice::STATUS_READY_TO_PAY, \App\Models\LocalInvoice::STATUS_PAID]);
    $canDecide = ! $isLocked && $invoice->status === \App\Models\LocalInvoice::STATUS_UNDER_VERIFICATION;
    $canReject = in_array($invoice->status, [\App\Models\LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, \App\Models\LocalInvoice::STATUS_UNDER_VERIFICATION, \App\Models\LocalInvoice::STATUS_NEED_REVISION], true);
    $bank = $invoice->supplier->supplier?->activeBankAccount;
    $latestRev = $invoice->revisions->last();
    $financeGrHistoryLocal = $invoice->local_purchase_order_id
        ? \App\Support\Grid\FinanceDetailLocalGrids::invoiceGrHistories($invoice->goodsReceiptHistories->sortBy('id'), $regionalFormatter, includeAmount: true, invoice: $invoice, detailRouteName: 'finance.invoices.gr-history.show', request: request())
        : null;

    // Top pane: the invoice's own record (header tabs). Verification opens first while Finance has work to do.
    $topTabs = [['id' => 'invoice-info', 'label' => __('finance.record.tab_invoice')]];
    if ($isWaitingPhysical || $showSections) {
        $topTabs[] = ['id' => 'invoice-verification', 'label' => __('finance.record.tab_verification')];
    }
    if ($invoice->voucher) {
        $topTabs[] = ['id' => 'invoice-payment', 'label' => __('finance.record.tab_payment')];
    }
    $topActive = ($isWaitingPhysical || $canDecide) ? 'invoice-verification' : 'invoice-info';

    // Bottom pane: satellites.
    $bottomTabs = [];
    if ($financeGrHistoryLocal !== null) {
        $bottomTabs[] = ['id' => 'invoice-po-gr', 'label' => __('finance.record.tab_po_gr'), 'count' => $financeGrHistoryLocal['total']];
    }
    $bottomTabs[] = ['id' => 'invoice-documents', 'label' => __('common.record_workspace.tab_documents'), 'count' => $latestRev ? $latestRev->documents->count() : 0];
    $bottomTabs[] = ['id' => 'invoice-timeline', 'label' => __('common.record_workspace.tab_timeline'), 'count' => $invoice->statusHistories->count()];
    $bottomActive = $bottomTabs[0]['id'];

    $rupiah = fn ($amount, int $decimals = 0) => 'Rp '.$regionalFormatter->number(number_format($amount, $decimals, ',', '.'), 'indonesian');
@endphp

<x-ui.record-workspace
    id="invoice-ws"
    :storage-key="($isWaitingPhysical || $canDecide) ? 'finance.invoice.verify' : 'finance.invoice'"
    :default-ratio="($isWaitingPhysical || $canDecide) ? 70 : 40"
    :top-tabs="$topTabs"
    :top-active="$topActive"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="__('terms.invoice').' '.$invoice->invoice_number"
            :description="__('finance.invoice_ui.reference', ['number' => $invoice->submission_number, 'supplier' => $invoice->supplier->supplier?->company_name ?: $invoice->supplier->name])"
            :eyebrow="__('finance.labels.workflow')"
            :record-nav="$recordNav ?? null"
            menu-id="invoice-actions-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::localInvoiceTone($invoice->status)" size="md">
                    {{ \App\Support\StatusHelper::localInvoiceLabel($invoice->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                @if($canDecide)
                    <form id="form-approve-ready-to-pay" method="POST" action="{{ route('finance.invoices.approve-ready-to-pay', $invoice) }}">
                        @csrf
                        <x-ui.button
                            id="btn-approve-ready-to-pay"
                            type="submit"
                            variant="primary"
                            size="sm"
                            :disabled="!$verification || !$verification->is_section_a_passed || !$verification->is_section_b_passed"
                        >
                            <x-ui.icon name="check-circle" size="sm" />
                            <span>{{ __('finance.invoice_ui.approve') }}</span>
                        </x-ui.button>
                    </form>
                @endif
                @if($invoice->receipt)
                    <x-ui.button :href="route('finance.invoices.receipt', $invoice)" variant="outline" size="sm">
                        <x-ui.icon name="printer" size="sm" />
                        <span>{{ __('local_invoice.actions.print_receipt') }}</span>
                    </x-ui.button>
                @endif
                <x-ui.button :href="route('finance.invoices.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('ga.detail.back') }}</span>
                </x-ui.button>
            </x-slot:actions>
            <x-slot:references>
                <x-ui.grid-command-item
                    icon="git-branch"
                    data-smart-panel-trigger
                    data-entity-type="local-invoice"
                    :data-entity-hash="$invoice->hashid"
                    :data-smart-panel-url="\App\Support\PortalPath::routePath('context-panel.show', ['entityType' => 'local-invoice', 'hash' => $invoice->hashid])"
                >{{ __('smart_panel.trigger') }}</x-ui.grid-command-item>
            </x-slot:references>
            <x-slot:menu>
                @if($canDecide)
                    <x-ui.grid-command-item icon="rotate-ccw" modal="#revisionModal">{{ __('finance.invoice_ui.request_revision') }}…</x-ui.grid-command-item>
                @endif
                @if($canReject)
                    <x-ui.grid-command-item icon="x-circle" modal="#rejectModal">{{ __('finance.actions.reject_invoice') }}…</x-ui.grid-command-item>
                @endif
            </x-slot:menu>
        </x-ui.page-header>

        @if($invoice->has_po_discrepancy)
            <x-ui.alert tone="warning" :band="true" :title="__('finance.invoice_ui.discrepancy')">
                {{ __('finance.invoice_ui.discrepancy_help', ['invoice' => $regionalFormatter->number(number_format($invoice->invoice_amount, 0, ',', '.'), 'indonesian'), 'remaining' => $regionalFormatter->number(number_format($invoice->po_remaining_snapshot ?? 0, 0, ',', '.'), 'indonesian')]) }}
            </x-ui.alert>
        @endif
    </x-slot:header>

    {{-- Header tab: invoice record (General | Control | Supplier account) --}}
    <x-ui.record-pane id="invoice-info" :active="$topActive === 'invoice-info'">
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
                <x-ui.record-field :label="__('local_invoice.labels.delivery_date')">
                    @if($invoice->scheduled_physical_delivery_date)
                        {{ $invoice->scheduled_physical_delivery_date->format('d M Y (l)') }}
                        @if($invoice->missed_delivery_count > 0)
                            <span class="tw:text-error">{{ __('finance.invoice_ui.missed', ['count' => $invoice->missed_delivery_count]) }}</span>
                        @endif
                    @endif
                </x-ui.record-field>
                @if($invoice->tax_invoice_number)
                    <x-ui.record-field :label="__('local_invoice.detail.tax_number')" :value="$invoice->tax_invoice_number" :numeric="true" />
                @endif
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('local_invoice.detail.dpp')" :value="$rupiah($invoice->invoice_amount)" :numeric="true" />
                <x-ui.record-field :label="'PPN ('.($invoice->ppn_scheme ?? '11%').')'" :value="$rupiah($invoice->tax_amount)" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.form.total_summary')" :value="$rupiah($invoice->invoice_amount + $invoice->tax_amount)" :numeric="true" />
                <x-ui.record-field :label="__('finance.invoice_ui.cashier_date')" :value="$invoice->cashier_received_at ? $regionalFormatter->timestamp($invoice->cashier_received_at, 'datetime') : __('local_invoice.detail.await_physical')" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.change_details.payment_term')" :value="trans_choice('local_invoice.table.term_days', $invoice->payment_term_days_snapshot ?? 30)" />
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

            <x-ui.record-fields :title="__('finance.copy_review.supplier_account')">
                @if($bank)
                    <x-ui.record-field :label="__('common.labels_review.bank_label')" :value="$bank->bank_name" />
                    <x-ui.record-field :label="__('ga.detail.bank_number')" :value="$bank->account_number" :numeric="true" />
                    <x-ui.record-field :label="__('local_invoice.labels.account_name')" :value="$bank->account_holder_name" />
                @else
                    <x-ui.alert tone="error">{{ __('finance.invoice_ui.bank_missing') }}</x-ui.alert>
                @endif
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    {{-- Header tab: cashier receipt, Section A and Section B (partials + lazy finance-invoice-verification module) --}}
    @if($isWaitingPhysical || $showSections)
        <x-ui.record-pane id="invoice-verification" :active="$topActive === 'invoice-verification'">
            @if($invoice->status === \App\Models\LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT)
                @include('finance.invoices.partials._verification_cashier', [
                    'invoice' => $invoice,
                    'rupiah' => $rupiah,
                    'regionalFormatter' => $regionalFormatter,
                ])
            @endif

            @if($showSections)
                @include('finance.invoices.partials._verification_workspace', [
                    'invoice' => $invoice,
                    'verification' => $verification,
                    'isLocked' => $isLocked,
                    'canDecide' => $canDecide,
                    'canReject' => $canReject,
                    'bank' => $bank,
                    'latestRev' => $latestRev,
                    'rupiah' => $rupiah,
                    'regionalFormatter' => $regionalFormatter,
                ])
            @endif
        </x-ui.record-pane>
    @endif

    {{-- Header tab: voucher & settlement --}}
    @if($invoice->voucher)
        <x-ui.record-pane id="invoice-payment">
            <x-ui.record-fields :title="__('finance.voucher.settlement')">
                <x-ui.record-field :label="__('common.labels_review.voucher')" :numeric="true">
                    <a href="{{ route('finance.vouchers.show', $invoice->voucher) }}" class="tw:text-primary tw:underline tw:underline-offset-2">{{ $invoice->voucher->voucher_number }}</a>
                </x-ui.record-field>
                @if($invoice->voucher->payment)
                    <x-ui.record-field :label="__('common.labels_review.settlement')">
                        <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($invoice->voucher->payment->status)" size="sm">{{ \App\Support\StatusHelper::localFinanceLabel($invoice->voucher->payment->status) }}</x-ui.status-chip>
                    </x-ui.record-field>
                    <x-ui.record-field :label="__('finance.payment.expected_actual')" :value="$rupiah($invoice->voucher->payment->expected_amount, 2).' / '.$rupiah($invoice->voucher->payment->actual_paid_total, 2)" :numeric="true" />
                @endif
            </x-ui.record-fields>
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.voucher.notes') }}</p>
        </x-ui.record-pane>
    @endif

    <x-slot:bottom>
        @if($financeGrHistoryLocal !== null)
            <x-ui.record-pane id="invoice-po-gr" :active="$bottomActive === 'invoice-po-gr'">
                <x-ui.record-columns :count="2">
                    <x-ui.record-fields :title="__('finance.invoice_ui.po_gr_title')">
                        <x-ui.record-field :label="__('local_invoice.receipt.po_number')" :value="$invoice->localPurchaseOrder?->po_number ?? $invoice->po_number" :numeric="true" />
                        <x-ui.record-field :label="__('local_procurement.labels.po_date')" :value="$invoice->localPurchaseOrder?->po_date ? $regionalFormatter->date($invoice->localPurchaseOrder->po_date, 'human') : null" :numeric="true" />
                        <x-ui.record-field :label="__('local_procurement.labels.po_total')" :value="$rupiah($invoice->localPurchaseOrder?->total_amount ?? $invoice->po_value_snapshot ?? 0, 2)" :numeric="true" />
                    </x-ui.record-fields>
                    <x-ui.record-fields :title="__('local_invoice.three_way_match.title')">
                        <x-ui.record-field :label="__('common.fields.status')">
                            <x-ui.status-chip :tone="\App\Support\StatusHelper::threeWayMatchTone($invoice->three_way_match_status)" size="sm">
                                {{ \App\Support\StatusHelper::threeWayMatchLabel($invoice->three_way_match_status) }}
                            </x-ui.status-chip>
                        </x-ui.record-field>
                        <x-ui.record-field :label="__('local_invoice.three_way_match.expected_gr_dpp')" :value="$invoice->expected_gr_dpp_amount !== null ? 'Rp '.$regionalFormatter->money($invoice->expected_gr_dpp_amount) : null" :numeric="true" />
                        <x-ui.record-field :label="__('local_invoice.three_way_match.submitted_dpp')" :value="'Rp '.$regionalFormatter->money($invoice->invoice_amount)" :numeric="true" />
                        <x-ui.record-field :label="__('local_invoice.three_way_match.dpp_variance')" :numeric="true">
                            @if($invoice->gr_dpp_variance_amount !== null)
                                <span @class(['tw:text-warning' => $invoice->hasThreeWayVariance()])>{{ \App\Support\Money::compare((string) $invoice->gr_dpp_variance_amount, '0.00') < 0 ? '-' : '+' }}Rp {{ $regionalFormatter->money(ltrim((string) $invoice->gr_dpp_variance_amount, '+-')) }}</span>
                            @endif
                        </x-ui.record-field>
                    </x-ui.record-fields>
                </x-ui.record-columns>
                @if($invoice->hasThreeWayVariance())
                    <p class="tw:m-0 tw:text-ui-xs tw:text-warning">{{ __('local_invoice.three_way_match.variance_note_required') }}</p>
                @endif

                @if($financeGrHistoryLocal['total'] === 0)
                    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.empty.authoritative_history') }}</p>
                @else
                    <x-ui.ag-grid
                        id="financeInvoiceGrHistoryGrid"
                        variant="detail"
                        mode="local"
                        drill-action="detail"
                        :columns="$financeGrHistoryLocal['columns']"
                        :initial-rows="$financeGrHistoryLocal['rows']"
                        :local-total="$financeGrHistoryLocal['total']"
                        :local-truncated="$financeGrHistoryLocal['truncated']"
                        :aria-label="__('finance.invoice_ui.po_gr_title')"
                    />
                @endif
            </x-ui.record-pane>
        @endif

        {{-- Supplier documents (latest revision) --}}
        <x-ui.record-pane id="invoice-documents" :active="$bottomActive === 'invoice-documents'">
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.invoice_ui.documents_help') }}</p>
            @include('local-invoices.partials._documents_grid', [
                'documents' => $latestRev ? $latestRev->documents : collect()
            ])
        </x-ui.record-pane>

        {{-- Status history --}}
        <x-ui.record-pane id="invoice-timeline">
            <div class="ui-density-list tw:text-ui-xs">
                @forelse($invoice->statusHistories as $hist)
                    <div class="tw:p-2 tw:rounded-ui-sm tw:bg-surface-container">
                        <div class="tw:flex tw:justify-between tw:gap-3">
                            <strong>{{ \App\Models\LocalInvoice::eventLabel($hist->event) }}</strong>
                            <span class="tw:text-on-surface-variant ui-tabular-nums">{{ $regionalFormatter->timestamp($hist->created_at, 'short_datetime') }}</span>
                        </div>
                        <div class="tw:text-on-surface-variant">{{ __('ga.detail.actor', ['name' => $hist->actor?->name ?? __('ga.detail.system')]) }}</div>
                        @if($hist->notes)
                            <div class="tw:mt-1 tw:text-ui-xs tw:italic">{{ $hist->notes }}</div>
                        @endif
                    </div>
                @empty
                    <div class="tw:text-on-surface-variant">{{ __('local_invoice.empty.history') }}</div>
                @endforelse
            </div>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>

{{-- Request Revision Modal --}}
<dialog class="ui-native-dialog" id="revisionModal" aria-labelledby="revisionModalLabel" closedby="any">
    <div class="modal-dialog">
        <form method="POST" action="{{ route('finance.invoices.request-revision', $invoice) }}">
            @csrf
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="revisionModalLabel">{{ __('finance.invoice_ui.revision_title') }}</h2>
                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                </div>
                <div class="modal-body">
                    <p class="tw:text-ui-xs tw:text-on-surface-variant tw:mb-3">
                        {{ __('finance.invoice_ui.revision_help') }}
                    </p>
                    <div class="tw:mb-3">
                        <label for="rev-notes" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.verification.reason') }} <span class="tw:text-error">*</span></label>
                        <textarea name="notes" id="rev-notes" class="ui-textarea" rows="3" required placeholder="{{ __('finance.invoice_ui.revision_example') }}"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                    <x-ui.button type="submit" variant="danger" size="sm">{{ __('ga.verification.send_revision') }}</x-ui.button>
                </div>
            </div>
        </form>
    </div>
</dialog>

@if(in_array($invoice->status, [\App\Models\LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, \App\Models\LocalInvoice::STATUS_UNDER_VERIFICATION, \App\Models\LocalInvoice::STATUS_NEED_REVISION], true))
<dialog class="ui-native-dialog" id="rejectModal" aria-labelledby="rejectModalLabel" closedby="any">
    <div class="modal-dialog">
        <form method="POST" action="{{ route('finance.invoices.reject', $invoice) }}">
            @csrf
            <div class="modal-content">
                <div class="modal-header"><h2 class="modal-title tw:text-ui-lg tw:font-bold" id="rejectModalLabel">{{ __('finance.actions.reject_invoice') }}</h2><button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button></div>
                <div class="modal-body"><label for="reject-notes" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.labels.rejection_reason') }} <span class="tw:text-error">*</span></label><textarea name="notes" id="reject-notes" class="ui-textarea" rows="3" maxlength="2000" required></textarea></div>
                <div class="modal-footer"><x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button><x-ui.button type="submit" variant="danger" size="sm">{{ __('finance.actions.reject_release') }}</x-ui.button></div>
            </div>
        </form>
    </div>
</dialog>
@endif
@endsection
