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
    storage-key="finance.invoice"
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
                    <form method="POST" action="{{ route('finance.invoices.approve-ready-to-pay', $invoice) }}">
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
                    <x-ui.button :href="route('finance.invoices.receipt', $invoice)" variant="outline" size="sm" target="_blank">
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

    {{-- Header tab: cashier receipt, Section A and Section B (forms and ids kept for the page script) --}}
    @if($isWaitingPhysical || $showSections)
        <x-ui.record-pane id="invoice-verification" :active="$topActive === 'invoice-verification'">
        @if($invoice->status === \App\Models\LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT)
            <x-ui.card
                :title="__('common.final_review.cashier_receipt')"
                :description="__('finance.labels.physical_received_help')"
            >
                <form method="POST" action="{{ route('finance.invoices.receive-physical', $invoice) }}">
                    @csrf
                    <div class="ui-density-list">
                        <div>
                            <label for="receipt_qr" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.labels.scan_receipt') }}</label>
                            <input type="text" name="receipt_qr" id="receipt_qr" class="ui-input ui-input--sm" inputmode="none" autocomplete="off" autofocus required maxlength="2048" placeholder="{{ __('finance.labels.scan_instruction') }}">
                            <p class="tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.invoice_ui.qr_help') }}</p>
                            @error('receipt_qr')
                                <div class="tw:text-error tw:text-ui-xs" role="alert">{{ $message }}</div>
                            @enderror
                        </div>
                        <div>
                            <label for="cashier-notes" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.labels.cashier_notes') }}</label>
                            <input type="text" name="notes" id="cashier-notes" class="ui-input ui-input--sm" placeholder="{{ __('finance.copy_review.cashier_example') }}">
                        </div>
                        <x-ui.button type="submit" variant="primary" size="sm">
                            <x-ui.icon name="inbox" size="sm" />
                            <span>{{ __('finance.invoice_ui.receive') }}</span>
                        </x-ui.button>
                    </div>
                </form>
            </x-ui.card>
        @endif
            @if($showSections)
            <x-ui.card
                id="section-a"
                class="tw:scroll-mt-20"
                :title="__('finance.labels.document_checks')"
                :description="__('finance.invoice_ui.section_a_help')"
            >
                <x-slot:actions>
                    @if($isLocked)
                        <x-ui.status-chip tone="neutral">
                            <x-ui.icon name="lock" size="xs" />
                            <span>{{ __('local_invoice.labels.read_only') }}</span>
                        </x-ui.status-chip>
                    @elseif($verification?->is_section_a_passed)
                        <x-ui.status-chip tone="success">
                            <x-ui.icon name="check" size="xs" />
                            <span>{{ __('finance.invoice_ui.passed') }}</span>
                        </x-ui.status-chip>
                    @endif
                </x-slot:actions>

                @if($isLocked)
                    <div class="tw:mb-4 tw:p-3 tw:rounded-ui-md tw:bg-surface-container tw:border tw:border-outline-variant tw:flex tw:items-center tw:gap-2.5 tw:text-ui-xs tw:text-on-surface-variant">
                        <x-ui.icon name="lock" size="sm" class="tw:text-primary tw:shrink-0" />
                        <span>
                            {{ __('finance.invoice_ui.section_a_locked') }}
                            {{ __('finance.invoice_ui.locked_details', ['name' => $verification?->verifier?->name ?? '—', 'date' => $verification?->verified_at ? $regionalFormatter->businessTime($verification->verified_at) : '—']) }}
                        </span>
                    </div>
                @endif

                <form id="form-verify-section-a" method="POST" action="{{ route('finance.invoices.verify-section-a', $invoice) }}">
                    @csrf
                    <fieldset @disabled($isLocked) class="tw:m-0 tw:p-0 tw:border-0 tw:space-y-4">
                        {{-- 1. Invoice Check --}}
                        <div class="tw:p-3 tw:rounded-ui-sm tw:bg-surface-container tw:border tw:border-outline-variant">
                            <div class="tw:flex tw:items-center tw:justify-between tw:mb-2">
                                <span class="tw:font-semibold tw:text-ui-xs">{{ __('finance.labels.doc_invoice_stamp') }}</span>
                                <div class="tw:flex tw:gap-3">
                                    <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs">
                                        <input type="radio" class="ui-check tw:mt-0" name="invoice_check" value="OK" @checked(($verification->invoice_check ?? '') === 'OK') required> OK
                                    </label>
                                    <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs">
                                        <input type="radio" class="ui-check tw:mt-0" name="invoice_check" value="NOT_OK" @checked(($verification->invoice_check ?? '') === 'NOT_OK')> {{ __('finance.invoice_ui.not_ok') }}
                                    </label>
                                </div>
                            </div>
                            <input type="text" name="invoice_notes" class="ui-input ui-input--sm" placeholder="{{ __('finance.invoice_ui.check_notes') }}" value="{{ $verification->invoice_notes ?? '' }}">
                        </div>

                        {{-- 2. Faktur Pajak Check --}}
                        <div class="tw:p-3 tw:rounded-ui-sm tw:bg-surface-container tw:border tw:border-outline-variant">
                            <div class="tw:flex tw:items-center tw:justify-between tw:mb-2">
                                <div>
                                    <span class="tw:font-semibold tw:text-ui-xs tw:block">{{ __('finance.labels.doc_tax_required') }}</span>
                                    @if($invoice->tax_invoice_number)
                                        <span class="tw:text-ui-xs ui-tabular-nums tw:text-primary tw:block tw:mt-0.5">
                                            NSFP: {{ $invoice->tax_invoice_number }}
                                        </span>
                                    @endif
                                </div>
                                <div class="tw:flex tw:gap-3">
                                    <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs">
                                        <input type="radio" class="ui-check tw:mt-0" name="tax_invoice_check" value="OK" @checked(($verification->tax_invoice_check ?? '') === 'OK') required> OK
                                    </label>
                                    <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs">
                                        <input type="radio" class="ui-check tw:mt-0" name="tax_invoice_check" value="NOT_OK" @checked(($verification->tax_invoice_check ?? '') === 'NOT_OK')> {{ __('finance.invoice_ui.not_ok') }}
                                    </label>
                                    <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs">
                                        <input type="radio" class="ui-check tw:mt-0" name="tax_invoice_check" value="NOT_APPLICABLE" @checked(($verification->tax_invoice_check ?? '') === 'NOT_APPLICABLE' || !$invoice->supplier->supplier?->is_pkp)> {{ __('finance.invoice_ui.not_applicable_pkp') }}
                                    </label>
                                </div>
                            </div>
                            <input type="text" name="tax_invoice_notes" class="ui-input ui-input--sm" placeholder="{{ __('finance.copy_review.tax_notes') }}" value="{{ $verification->tax_invoice_notes ?? '' }}">
                        </div>

                        {{-- 3. PO Check --}}
                        <div class="tw:p-3 tw:rounded-ui-sm tw:bg-surface-container tw:border tw:border-outline-variant">
                            <div class="tw:flex tw:items-center tw:justify-between tw:mb-2">
                                <span class="tw:font-semibold tw:text-ui-xs">{{ __('finance.labels.doc_po_match') }}</span>
                                <div class="tw:flex tw:gap-3">
                                    <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs">
                                        <input type="radio" class="ui-check tw:mt-0" name="po_check" value="OK" @checked(($verification->po_check ?? '') === 'OK') required> OK
                                    </label>
                                    <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs">
                                        <input type="radio" class="ui-check tw:mt-0" name="po_check" value="NOT_OK" @checked(($verification->po_check ?? '') === 'NOT_OK')> {{ __('finance.invoice_ui.not_ok') }}
                                    </label>
                                </div>
                            </div>
                            <input type="text" name="po_notes" class="ui-input ui-input--sm" placeholder="{{ __('local_procurement.labels.po_notes') }}" value="{{ $verification->po_notes ?? '' }}">
                        </div>

                        {{-- 4. Surat Jalan Check --}}
                        <div class="tw:p-3 tw:rounded-ui-sm tw:bg-surface-container tw:border tw:border-outline-variant">
                            <div class="tw:flex tw:items-center tw:justify-between tw:mb-2">
                                <span class="tw:font-semibold tw:text-ui-xs">{{ __('finance.labels.doc_dn_required') }}</span>
                                <div class="tw:flex tw:gap-3">
                                    <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs">
                                        <input type="radio" class="ui-check tw:mt-0" name="delivery_note_check" value="OK" @checked(($verification->delivery_note_check ?? '') === 'OK') required> OK
                                    </label>
                                    <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs">
                                        <input type="radio" class="ui-check tw:mt-0" name="delivery_note_check" value="NOT_OK" @checked(($verification->delivery_note_check ?? '') === 'NOT_OK')> {{ __('finance.invoice_ui.not_ok') }}
                                    </label>
                                    <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs">
                                        <input type="radio" class="ui-check tw:mt-0" name="delivery_note_check" value="NOT_APPLICABLE" @checked(($verification->delivery_note_check ?? '') === 'NOT_APPLICABLE' || $invoice->supplier->supplier?->vendor_category === 'Jasa')> {{ __('finance.invoice_ui.not_applicable_services') }}
                                    </label>
                                </div>
                            </div>
                            <input type="text" name="delivery_note_notes" class="ui-input ui-input--sm" placeholder="{{ __('finance.copy_review.delivery_notes') }}" value="{{ $verification->delivery_note_notes ?? '' }}">
                        </div>

                        {{-- 5. GR Check --}}
                        <div class="tw:p-3 tw:rounded-ui-sm tw:bg-surface-container tw:border tw:border-outline-variant">
                            <div class="tw:flex tw:items-center tw:justify-between tw:mb-2">
                                <span class="tw:font-semibold tw:text-ui-xs">{{ __('finance.labels.doc_gr_confirm') }}</span>
                                <div class="tw:flex tw:gap-3">
                                    <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs">
                                        <input type="radio" class="ui-check tw:mt-0" name="gr_check" value="OK" @checked(($verification->gr_check ?? '') === 'OK') required> OK
                                    </label>
                                    <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs">
                                        <input type="radio" class="ui-check tw:mt-0" name="gr_check" value="NOT_OK" @checked(($verification->gr_check ?? '') === 'NOT_OK')> {{ __('finance.invoice_ui.not_ok') }}
                                    </label>
                                </div>
                            </div>
                            <input type="text" name="gr_notes" class="ui-input ui-input--sm @error('gr_notes') is-invalid @enderror" placeholder="{{ __('local_procurement.labels.gr_notes') }}" value="{{ old('gr_notes', $verification->gr_notes ?? '') }}">
                            @error('gr_notes')
                                <div class="ui-field-error tw:text-ui-xs">{{ $message }}</div>
                            @enderror
                        </div>

                        @if(!$isLocked)
                            <div class="tw:flex tw:justify-end">
                                <x-ui.button id="btn-submit-section-a" type="submit" variant="primary" size="sm">
                                    <x-ui.icon name="save" size="sm" />
                                    <span>{{ __('finance.actions.save_a') }}</span>
                                </x-ui.button>
                            </div>
                        @endif
                    </fieldset>
                </form>
            </x-ui.card>

            {{-- Step 3: SECTION B — Tax Verification --}}
            <x-ui.card
                id="section-b"
                class="tw:scroll-mt-20"
                :title="__('finance.labels.tax_checks')"
                :description="__('finance.labels.tax_help')"
            >
                <x-slot:actions>
                    @if($isLocked)
                        <x-ui.status-chip tone="neutral">
                            <x-ui.icon name="lock" size="xs" />
                            <span>{{ __('local_invoice.labels.read_only') }}</span>
                        </x-ui.status-chip>
                    @elseif($verification?->is_section_b_passed)
                        <x-ui.status-chip tone="success">
                            <x-ui.icon name="check" size="xs" />
                            <span>{{ __('finance.invoice_ui.passed') }}</span>
                        </x-ui.status-chip>
                    @endif
                </x-slot:actions>

                @if($isLocked)
                    <div class="tw:mb-4 tw:p-3 tw:rounded-ui-md tw:bg-surface-container tw:border tw:border-outline-variant tw:flex tw:items-center tw:gap-2.5 tw:text-ui-xs tw:text-on-surface-variant">
                        <x-ui.icon name="lock" size="sm" class="tw:text-primary tw:shrink-0" />
                        <span>
                            {{ __('finance.labels.tax_locked') }}
                        </span>
                    </div>
                @endif

                <form id="form-verify-section-b" method="POST" action="{{ route('finance.invoices.verify-section-b', $invoice) }}">
                    @csrf
                    <fieldset @disabled($isLocked) class="tw:m-0 tw:p-0 tw:border-0 tw:space-y-4">
                        @if($invoice->tax_invoice_number)
                            <div class="tw:p-2.5 tw:rounded-ui-sm tw:bg-surface-container tw:border tw:border-outline-variant tw:flex tw:items-center tw:justify-between">
                                <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_invoice.detail.tax_number') }}:</span>
                                <span class="ui-tabular-nums tw:font-bold tw:text-ui-xs tw:text-primary">{{ $invoice->tax_invoice_number }}</span>
                            </div>
                        @endif
                        <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-4">
                            <div>
                                <label for="ppn-status" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.invoice_ui.ppn_match') }}</label>
                                <select id="ppn-status" name="ppn_status" class="ui-select ui-select--sm" required>
                                    <option value="SESUAI" @selected(($verification->ppn_status ?? 'SESUAI') === 'SESUAI')>{{ __('finance.labels.tax_conform') }}</option>
                                    <option value="TIDAK_SESUAI" @selected(($verification->ppn_status ?? '') === 'TIDAK_SESUAI')>{{ __('finance.labels.tax_mismatch') }}</option>
                                </select>
                            </div>
                            <div>
                                <label for="verified-ppn" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.invoice_ui.verified_ppn') }}</label>
                                <input id="verified-ppn" type="number" step="0.01" name="verified_ppn" class="ui-input ui-input--sm" value="{{ $verification->verified_ppn ?? $invoice->tax_amount }}">
                            </div>
                        </div>

                        <div class="tw:border-t tw:border-outline-variant tw:pt-3">
                            <span class="tw:text-ui-sm tw:font-bold tw:text-on-surface tw:block tw:mb-2">{{ __('finance.invoice_ui.pph23') }}</span>
                            <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-4 tw:gap-3">
                                <div class="tw:flex tw:items-center tw:gap-2">
                                    <input type="checkbox" class="ui-check tw:mt-0" name="pph_23_applicable" id="pph23-app" value="1" @checked($verification->pph_23_applicable ?? false)>
                                    <label for="pph23-app" class="tw:text-ui-sm tw:text-on-surface">{{ __('finance.invoice_ui.deduct_pph23') }}</label>
                                </div>
                                <div>
                                    <label for="pph23-base" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">DPP PPh 23</label>
                                    <input type="number" step="0.01" id="pph23-base" name="pph_23_base" class="ui-input ui-input--sm" value="{{ $verification->pph_23_base ?? $invoice->invoice_amount }}">
                                </div>
                                <div>
                                    <label for="pph23-rate" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.invoice_ui.pph23_rate') }}</label>
                                    <input type="number" step="0.01" id="pph23-rate" name="pph_23_rate" class="ui-input ui-input--sm" value="{{ $verification->pph_23_rate ?? 2 }}">
                                </div>
                                <div>
                                    <label for="pph23-amount" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.invoice_ui.pph23_amount') }}</label>
                                    <input type="number" step="0.01" id="pph23-amount" name="pph_23_amount" class="ui-input ui-input--sm" value="{{ $verification->pph_23_amount ?? 0 }}">
                                    <span id="pph23-calc-hint" class="tw:text-ui-xs tw:text-primary ui-tabular-nums tw:mt-1 tw:block"></span>
                                </div>
                            </div>
                        </div>

                        <div class="tw:border-t tw:border-outline-variant tw:pt-3">
                            <span class="tw:text-ui-sm tw:font-bold tw:text-on-surface tw:block tw:mb-2">{{ __('finance.invoice_ui.other_pph') }}</span>
                            <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-4">
                                <div class="tw:flex tw:items-center tw:gap-3">
                                    <input type="checkbox" class="ui-check tw:mt-0" name="pph_4_2_applicable" id="pph42-app" value="1" @checked($verification->pph_4_2_applicable ?? false)>
                                    <label for="pph42-app" class="tw:text-ui-sm tw:text-on-surface tw:shrink-0">PPh 4(2)</label>
                                    <input type="number" step="0.01" name="pph_4_2_amount" class="ui-input ui-input--sm" placeholder="{{ __('finance.invoice_ui.amount_rp') }}" value="{{ $verification->pph_4_2_amount ?? 0 }}">
                                </div>
                                <div class="tw:flex tw:items-center tw:gap-3">
                                    <input type="checkbox" class="ui-check tw:mt-0" name="pph_21_applicable" id="pph21-app" value="1" @checked($verification->pph_21_applicable ?? false)>
                                    <label for="pph21-app" class="tw:text-ui-sm tw:text-on-surface tw:shrink-0">PPh 21</label>
                                    <input type="number" step="0.01" name="pph_21_amount" class="ui-input ui-input--sm" placeholder="{{ __('finance.invoice_ui.amount_rp') }}" value="{{ $verification->pph_21_amount ?? 0 }}">
                                </div>
                            </div>
                        </div>

                        <div>
                            <label for="tax-notes" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_invoice.labels.tax_notes') }}</label>
                            <textarea id="tax-notes" name="tax_notes" class="ui-textarea" rows="2" placeholder="{{ __('finance.invoice_ui.tax_notes') }}">{{ $verification->tax_notes ?? '' }}</textarea>
                        </div>

                        @if(!$isLocked)
                            <div class="tw:flex tw:justify-end">
                                <x-ui.button id="btn-submit-section-b" type="submit" variant="primary" size="sm">
                                    <x-ui.icon name="save" size="sm" />
                                    <span>{{ __('finance.actions.save_b') }}</span>
                                </x-ui.button>
                            </div>
                        @endif
                    </fieldset>
                </form>
            </x-ui.card>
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

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    // 1. Restore scroll position if previously stored before full page reload/redirect
    const savedScroll = sessionStorage.getItem('finance_invoice_verify_scroll');
    if (savedScroll !== null) {
        sessionStorage.removeItem('finance_invoice_verify_scroll');
        window.scrollTo({
            top: parseInt(savedScroll, 10),
            behavior: 'instant'
        });
    } else if (window.location.hash) {
        const target = document.querySelector(window.location.hash);
        if (target) {
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    // Helper to toggle button loading state
    function setBtnLoading(btn, isLoading, loadingText) {
        if (!btn) return;
        if (window.AdasiButton && typeof window.AdasiButton.startLoading === 'function') {
            if (isLoading) {
                window.AdasiButton.startLoading(btn, { text: loadingText });
            } else {
                window.AdasiButton.stopLoading(btn);
            }
            return;
        }
        if (isLoading) {
            btn.dataset.originalHtml = btn.innerHTML;
            btn.disabled = true;
            btn.classList.add('disabled', 'tw:opacity-75');
            btn.innerHTML = '<span class="ui-spinner tw:mr-1.5" aria-hidden="true"></span><span></span>';
            btn.lastElementChild.textContent = loadingText;
        } else {
            if (btn.dataset.originalHtml) {
                btn.innerHTML = btn.dataset.originalHtml;
            }
            btn.disabled = false;
            btn.classList.remove('disabled', 'tw:opacity-75');
        }
    }

    @if(!$isLocked)
    // Helper to update approval button state
    function updateApprovalButton(canApprove) {
        const approveBtn = document.getElementById('btn-approve-ready-to-pay');
        if (!approveBtn) return;
        if (canApprove) {
            approveBtn.removeAttribute('disabled');
            approveBtn.disabled = false;
            approveBtn.classList.remove('disabled', 'tw:cursor-not-allowed', 'tw:opacity-50');
        } else {
            approveBtn.setAttribute('disabled', 'disabled');
            approveBtn.disabled = true;
            approveBtn.classList.add('disabled', 'tw:cursor-not-allowed', 'tw:opacity-50');
        }
    }
    // 2. AJAX Submission for Section A
    const formSectionA = document.getElementById('form-verify-section-a');
    if (formSectionA) {
        formSectionA.addEventListener('submit', async function (e) {
            e.preventDefault();
            const submitBtn = document.getElementById('btn-submit-section-a') || formSectionA.querySelector('button[type="submit"]');
            setBtnLoading(submitBtn, true, @js(__('finance.verification_ui.saving_a')));

            try {
                const response = await fetch(formSectionA.action, {
                    method: 'POST',
                    body: new FormData(formSectionA),
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    }
                });

                const data = await response.json();

                if (response.ok && data.success) {
                    if (window.AdasiToast) {
                        window.AdasiToast.success(data.message || @js(__('local_invoice.feedback.section_a_saved')));
                    }
                    updateApprovalButton(data.can_approve);

                    // Smoothly guide user to Section B if section A passed
                    if (data.is_section_a_passed) {
                        const secB = document.getElementById('section-b');
                        if (secB) {
                            secB.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        }
                    }
                } else {
                    let errMsg = data.message || @js(__('finance.verification_ui.error_a'));
                    if (data.errors) {
                        const firstKey = Object.keys(data.errors)[0];
                        if (firstKey && data.errors[firstKey][0]) {
                            errMsg = data.errors[firstKey][0];
                        }
                    }
                    if (window.AdasiToast) {
                        window.AdasiToast.error(errMsg);
                    } else {
                        alert(errMsg);
                    }
                }
            } catch (err) {
                window.AdasiDebug?.error('Section A save error:', err);
                sessionStorage.setItem('finance_invoice_verify_scroll', window.scrollY.toString());
                formSectionA.submit();
                return;
            } finally {
                setBtnLoading(submitBtn, false);
            }
        });
    }

    // 3. AJAX Submission for Section B
    const formSectionB = document.getElementById('form-verify-section-b');
    if (formSectionB) {
        formSectionB.addEventListener('submit', async function (e) {
            e.preventDefault();
            const submitBtn = document.getElementById('btn-submit-section-b') || formSectionB.querySelector('button[type="submit"]');
            setBtnLoading(submitBtn, true, @js(__('finance.verification_ui.saving_b')));

            try {
                const response = await fetch(formSectionB.action, {
                    method: 'POST',
                    body: new FormData(formSectionB),
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    }
                });

                const data = await response.json();

                if (response.ok && data.success) {
                    if (window.AdasiToast) {
                        window.AdasiToast.success(data.message || @js(__('local_invoice.feedback.section_b_saved')));
                    }
                    updateApprovalButton(data.can_approve);
                } else {
                    let errMsg = data.message || @js(__('finance.verification_ui.error_b'));
                    if (data.errors) {
                        const firstKey = Object.keys(data.errors)[0];
                        if (firstKey && data.errors[firstKey][0]) {
                            errMsg = data.errors[firstKey][0];
                        }
                    }
                    if (window.AdasiToast) {
                        window.AdasiToast.error(errMsg);
                    } else {
                        alert(errMsg);
                    }
                }
            } catch (err) {
                window.AdasiDebug?.error('Section B save error:', err);
                sessionStorage.setItem('finance_invoice_verify_scroll', window.scrollY.toString());
                formSectionB.submit();
                return;
            } finally {
                setBtnLoading(submitBtn, false);
            }
        });
    }
    @endif

    // 4. Auto-calculation for PPh 23
    const pph23App = document.getElementById('pph23-app');
    const pph23Base = document.getElementById('pph23-base');
    const pph23Rate = document.getElementById('pph23-rate');
    const pph23Amount = document.getElementById('pph23-amount');
    const pph23Hint = document.getElementById('pph23-calc-hint');

    if (pph23App && pph23Base && pph23Rate && pph23Amount) {
        function formatRupiah(num) {
            const raw = new Intl.NumberFormat('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(num);
            return window.AdasiPreferences?.displayNumber ? window.AdasiPreferences.displayNumber(raw, 'indonesian') : raw;
        }

        @if(!$isLocked)
        function calculatePph23() {
            if (!pph23App.checked) {
                pph23Amount.value = '0.00';
                if (pph23Hint) pph23Hint.textContent = '';
                return;
            }

            const base = parseFloat(pph23Base.value) || 0;
            const rate = parseFloat(pph23Rate.value) || 0;
            const calculated = Math.round(base * (rate / 100) * 100) / 100;

            pph23Amount.value = calculated.toFixed(2);
        }

        pph23App.addEventListener('change', function () {
            if (pph23App.checked) {
                if (!parseFloat(pph23Base.value)) {
                    pph23Base.value = '{{ (float) $invoice->invoice_amount }}';
                }
                if (!parseFloat(pph23Rate.value)) {
                    pph23Rate.value = '2';
                }
            }
            calculatePph23();
        });

        pph23Base.addEventListener('input', calculatePph23);
        pph23Rate.addEventListener('input', calculatePph23);

        // Initial setup on load if checked
        if (pph23App.checked) {
            const currentAmt = parseFloat(pph23Amount.value) || 0;
            if (currentAmt === 0) {
                calculatePph23();
            } else {
                const base = parseFloat(pph23Base.value) || 0;
                const rate = parseFloat(pph23Rate.value) || 0;
                if (pph23Hint && base > 0 && rate > 0) {
                    pph23Hint.textContent = @js(__('finance.verification_ui.automatic_pph')).replace(':rate', () => String(rate)).replace(':base', () => formatRupiah(base)).replace(':amount', () => formatRupiah(currentAmt));
                }
            }
        }
        @else
        // Read-only calculation hint display
        if (pph23App.checked) {
            const currentAmt = parseFloat(pph23Amount.value) || 0;
            const base = parseFloat(pph23Base.value) || 0;
            const rate = parseFloat(pph23Rate.value) || 0;
            if (pph23Hint && base > 0 && rate > 0) {
                pph23Hint.textContent = @js(__('finance.verification_ui.applied_pph')).replace(':rate', () => String(rate)).replace(':base', () => formatRupiah(base)).replace(':amount', () => formatRupiah(currentAmt));
            }
        }
        @endif
    }
});
</script>
@endpush
