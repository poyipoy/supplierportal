@extends('layouts.app')
@section('title', __('finance.drp_record.line_detail_title', ['reference' => $item->item_reference, 'audience' => $readOnly ? __('finance.drp_surface.purchasing_audience') : __('finance.labels.finance_ap')]))
@section('page-title', __('finance.drp_record.line_heading', ['reference' => $item->item_reference]))

@section('content')
@php
    $isDraft = $batch->status === \App\Models\PaymentBatch::STATUS_DRAFT;
    $isSupplierBatch = $batch->batch_type === \App\Models\PaymentBatch::TYPE_SUPPLIER;
    $isGaBatch = $batch->batch_type === \App\Models\PaymentBatch::TYPE_GA;
    $isClaim = $payable instanceof \App\Models\GaClaim;
    $isInvoice = $payable instanceof \App\Models\LocalInvoice;
    $voucherNumber = $item->localInvoiceVoucher?->voucher_number
        ?? ($isClaim ? $payable->paymentVoucher?->voucher_number : null)
        ?? $group->voucher_number;
    $voucherDate = $item->localInvoiceVoucher?->voucher_date
        ?? ($isClaim ? $payable->paymentVoucher?->voucher_date : null)
        ?? $group->voucher_date;
    $pdfUrl = null;
    if ($item->localInvoiceVoucher) {
        $pdfUrl = \App\Support\PortalPath::routePath($readOnly ? 'purchasing.vouchers.print' : 'finance.vouchers.print', $item->localInvoiceVoucher, request());
    } elseif ($isClaim && $payable->paymentVoucher) {
        $pdfUrl = \App\Support\PortalPath::routePath($readOnly ? 'purchasing.payment-vouchers.claims.voucher.print' : 'finance.ga-claims.voucher.print', $payable, request());
    }
    $canGenerateVoucher = ! $readOnly
        && $isSupplierBatch
        && $item->status === \App\Models\PaymentItem::STATUS_ACTIVE
        && ! $item->localInvoiceVoucher
        && in_array($batch->status, [\App\Models\PaymentBatch::STATUS_FINALIZED, \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID], true);
    $canAssignVoucher = ! $readOnly
        && $isGaBatch
        && $group->status !== \App\Models\PaymentGroup::STATUS_CANCELLED
        && $item->status === \App\Models\PaymentItem::STATUS_ACTIVE
        && (! $isClaim || $payable->paymentVoucher === null);
    $canOverrideFee = ! $readOnly
        && $isDraft
        && $isSupplierBatch
        && $group->status !== \App\Models\PaymentGroup::STATUS_CANCELLED;
    $canRemoveItem = ! $readOnly
        && $isDraft
        && $item->status === \App\Models\PaymentItem::STATUS_ACTIVE
        && ! $item->localInvoiceVoucher;

    $topTabs = [
        ['id' => 'drp-line-doc', 'label' => __('finance.drp_record.tab_line_document')],
        ['id' => 'drp-line-payee', 'label' => __('finance.drp_record.tab_payee_bank')],
        ['id' => 'drp-line-voucher', 'label' => __('finance.drp_record.tab_voucher_transfer')],
    ];
    $sourceActionLabel = match (true) {
        $isClaim => __('finance.drp_record.open_claim'),
        $isInvoice => __('finance.drp_record.open_invoice'),
        default => __('finance.drp_record.open_source_document'),
    };
@endphp

<x-ui.record-workspace
    id="drp-line-ws"
    storage-key="drp.line"
    variant="single"
    :top-tabs="$topTabs"
    top-active="drp-line-doc"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="drp-line-menu"
            :title="__('finance.drp_record.line_heading', ['reference' => $item->item_reference])"
            :eyebrow="__('finance.drp_ui.batch_title', ['number' => $batch->batch_number])"
            :breadcrumbs="[
                __('finance.drp.payment_plan_detail') => $batchUrl,
                $item->item_reference => null,
            ]"
            :record-nav="$recordNav"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($item->status)" size="md">
                    {{ \App\Support\StatusHelper::localFinanceLabel($item->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="$batchUrl" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('finance.drp_record.back_to_batch') }}</span>
                </x-ui.button>
                @if($payableDetailUrl)
                    <x-ui.button :href="$payableDetailUrl" variant="primary" size="sm" data-drill-link>
                        <x-ui.icon name="external-link" size="sm" />
                        <span>{{ $sourceActionLabel }}</span>
                    </x-ui.button>
                @endif
                @if($pdfUrl)
                    <x-ui.button :href="$pdfUrl" data-pdf-preview variant="outline" size="sm">
                        <x-ui.icon name="printer" size="sm" />
                        <span>{{ __('finance.voucher.print_pdf') }}</span>
                    </x-ui.button>
                @endif
                @if(! $readOnly && $item->localInvoiceVoucher)
                    <x-ui.button :href="\App\Support\PortalPath::routePath('finance.vouchers.show', $item->localInvoiceVoucher, request())" variant="outline" size="sm" data-drill-link>
                        <x-ui.icon name="receipt" size="sm" />
                        <span>{{ __('common.labels_review.settlement') }}</span>
                    </x-ui.button>
                @endif
                @if($canGenerateVoucher)
                    <form method="POST" action="{{ \App\Support\PortalPath::routePath('finance.vouchers.generate', $item, request()) }}" class="tw:inline">
                        @csrf
                        <input type="hidden" name="voucher_date" value="{{ now()->format('Y-m-d') }}">
                        <input type="hidden" name="payment_method" value="BANK">
                        <x-ui.button type="submit" variant="outline" size="sm">
                            <x-ui.icon name="file-text" size="sm" />
                            <span>{{ __('finance.voucher.create') }}</span>
                        </x-ui.button>
                    </form>
                @endif
            </x-slot:actions>
            @if($canAssignVoucher || $canOverrideFee || $canRemoveItem)
                <x-slot:menu>
                    @if($canAssignVoucher)
                        <x-ui.grid-command-item icon="receipt" modal="#lineVoucherModal">{{ __('finance.drp_ui.voucher_issue') }}</x-ui.grid-command-item>
                    @endif
                    @if($canOverrideFee)
                        <x-ui.grid-command-item icon="pencil" modal="#lineFeeModal">{{ __('finance.payment.review_fee') }}</x-ui.grid-command-item>
                    @endif
                    @if($canRemoveItem)
                        <x-ui.grid-command-item icon="trash-2" modal="#lineRemoveItemModal">{{ __('finance.drp_ui.remove') }}</x-ui.grid-command-item>
                    @endif
                </x-slot:menu>
            @endif
        </x-ui.page-header>

        <aside class="ui-record-line-context" aria-label="{{ __('finance.drp_record.batch_context') }}">
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('finance.drp_surface.batch_number') }}</span>
                <span class="ui-record-line-context__value ui-tabular-nums">{{ $batch->batch_number }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('finance.drp.batch_type') }}</span>
                <span class="ui-record-line-context__value">{{ __('finance.closure.batch_type_'.strtolower($batch->batch_type)) }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('finance.drp.batch_status') }}</span>
                <span class="ui-record-line-context__value">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::paymentBatchTone($batch->status)" size="sm">
                        {{ \App\Support\StatusHelper::localFinanceLabel($batch->status) }}
                    </x-ui.status-chip>
                </span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('finance.drp_record.payee') }}</span>
                <span class="ui-record-line-context__value">{{ $group->payee_name }}</span>
            </div>
        </aside>
    </x-slot:header>

    <x-ui.record-pane id="drp-line-doc" :active="true">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('finance.drp_surface.document_reference')" :value="$item->item_reference" :numeric="true" />
                <x-ui.record-field :label="__('finance.drp.item_status')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($item->status)" size="sm">
                        {{ \App\Support\StatusHelper::localFinanceLabel($item->status) }}
                    </x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('finance.drp_ui.dpp_amount')" :value="'Rp '.$regionalFormatter->money($item->subtotal_amount, 0)" :numeric="true" />
                <x-ui.record-field :label="__('finance.drp_ui.ppn_amount')" :value="'Rp '.$regionalFormatter->money($item->tax_amount, 0)" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.labels.total_amount')" :value="'Rp '.$regionalFormatter->money($item->total_amount, 0)" :numeric="true" />
                @if($item->status === \App\Models\PaymentItem::STATUS_REMOVED)
                    <x-ui.record-field :label="__('finance.drp_record.removed_at')" :value="$item->removed_at ? $regionalFormatter->timestamp($item->removed_at, 'datetime') : '-'" :numeric="true" />
                    <x-ui.record-field :label="__('finance.drp_record.removed_by')" :value="$item->remover?->name ?? '-'" />
                    <x-ui.record-field :label="__('finance.drp_record.removal_reason')" :value="$item->removal_reason ?: '-'" :wide="true" />
                @endif
            </x-ui.record-fields>

            <x-ui.record-fields :title="$isClaim ? __('finance.ga.claim_number') : __('common.record_workspace.group_control')">
                @if($isClaim)
                    <x-ui.record-field :label="__('finance.ga.claim_number')" :value="$payable->claim_number" :numeric="true" />
                    <x-ui.record-field :label="__('ga.labels.claim_type')" :value="\App\Models\GaClaim::claimTypeLabel($payable->claim_type)" />
                    <x-ui.record-field :label="__('ga.labels.employee_name')" :value="$payable->employee?->name ?? '-'" />
                    <x-ui.record-field :label="__('local_invoice.labels.department')" :value="$payable->resolvedDepartmentName() ?? '-'" />
                    <x-ui.record-field :label="__('local_invoice.labels.date')" :value="$payable->claim_date ? $regionalFormatter->date($payable->claim_date, 'human') : '-'" :numeric="true" />
                    @if(filled($payable->description))
                        <x-ui.record-field :label="__('local_procurement.labels.po_description')" :value="$payable->description" :wide="true" />
                    @endif
                @elseif($isInvoice)
                    <x-ui.record-field :label="__('local_invoice.labels.invoice_number')" :value="$payable->invoice_number" :numeric="true" />
                    <x-ui.record-field :label="__('local_procurement.record.po_number')" :value="$payable->po_number" :numeric="true" />
                    <x-ui.record-field :label="__('local_invoice.labels.supplier')" :value="$payable->supplier?->supplier?->company_name ?? $payable->supplier?->name ?? '-'" />
                    <x-ui.record-field :label="__('local_invoice.labels.due_date')" :value="$payable->due_date ? $regionalFormatter->date($payable->due_date, 'human') : '-'" :numeric="true" />
                    @if($item->localInvoicePayment?->overpayment)
                        <x-ui.record-field :label="__('finance.refund.status')">
                            <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($item->localInvoicePayment->overpayment->status)" size="sm">
                                {{ \App\Support\StatusHelper::localFinanceLabel($item->localInvoicePayment->overpayment->status) }}
                            </x-ui.status-chip>
                        </x-ui.record-field>
                    @endif
                @endif
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-ui.record-pane id="drp-line-payee">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('finance.drp_record.tab_payee_bank')">
                <x-ui.record-field :label="__('finance.drp_record.payee')" :value="$group->payee_name" />
                <x-ui.record-field :label="__('finance.drp_record.bank')" :value="$group->bank_name ?: '-'" />
                <x-ui.record-field :label="__('finance.drp_record.account_number')" :value="$group->account_number ?: '-'" :numeric="true" />
                <x-ui.record-field :label="__('finance.drp_record.account_holder')" :value="$group->account_holder_name ?: '-'" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('finance.drp_record.group_status')">
                <x-ui.record-field :label="__('finance.drp_record.group_status')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($group->status)" size="sm">
                        {{ \App\Support\StatusHelper::localFinanceLabel($group->status) }}
                    </x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('finance.drp_record.group_subtotal')" :value="'Rp '.$regionalFormatter->money($group->subtotal_amount, 0)" :numeric="true" />
                <x-ui.record-field :label="__('finance.drp_record.bank_fee')" :value="'Rp '.$regionalFormatter->money($group->bank_fee, 0)" :numeric="true" />
                <x-ui.record-field :label="__('finance.drp_surface.net_transfer')" :value="'Rp '.$regionalFormatter->money($group->net_payment_amount, 0)" :numeric="true" />
                <x-ui.record-field :label="__('finance.drp_record.amount_in_words')" :value="__('finance.drp_ui.amount_words', ['words' => $voucherService->terbilang($group->net_payment_amount)])" :wide="true" />
                @if(filled($group->fee_override_reason))
                    <x-ui.record-field :label="__('finance.payment.actual_reason')" :value="$group->fee_override_reason" :wide="true" />
                @endif
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-ui.record-pane id="drp-line-voucher">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('common.labels_review.voucher')">
                <x-ui.record-field :label="__('finance.drp_ui.voucher_number')" :value="$voucherNumber ?: '-'" :numeric="true" />
                <x-ui.record-field :label="__('finance.drp_record.voucher_date')" :value="$voucherDate ? $regionalFormatter->date($voucherDate, 'human') : '-'" :numeric="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('finance.drp_record.transfer_details')">
                <x-ui.record-field :label="__('finance.drp_surface.transfer_reference')" :value="$group->transfer_reference ?: '-'" :numeric="true" />
                <x-ui.record-field :label="__('finance.payment.transfer_date')" :value="$group->transfer_date ? $regionalFormatter->date($group->transfer_date, 'human') : '-'" :numeric="true" />
                <x-ui.record-field :label="__('finance.drp_record.transfer_notes')" :value="$group->payment_notes ?: '-'" :wide="true" />
                @if($item->localInvoicePayment)
                    <x-ui.record-field :label="__('local_invoice.labels.paid')" :value="'Rp '.$regionalFormatter->money($item->localInvoicePayment->actual_paid_total, 0)" :numeric="true" />
                @endif
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>
</x-ui.record-workspace>

@if($canRemoveItem)
<dialog class="ui-native-dialog" id="lineRemoveItemModal" aria-labelledby="lineRemoveItemModalTitle" closedby="any">
    <div class="modal-dialog">
        <form method="POST" action="{{ route('finance.drp.remove-item', $item) }}">
            @csrf
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="lineRemoveItemModalTitle">{{ __('finance.drp_ui.remove_title') }}</h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
                </div>
                <div class="modal-body">
                    <p class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.drp_ui.remove_help', ['reference' => $item->item_reference]) }}</p>
                    <div class="tw:mb-3">
                        <label for="line-remove-reason" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.drp_ui.remove_reason') }} <span class="tw:text-error">*</span></label>
                        <textarea id="line-remove-reason" name="reason" class="ui-textarea" rows="2" required placeholder="{{ __('finance.drp_ui.remove_example') }}"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                    <x-ui.button type="submit" variant="danger" size="sm">{{ __('finance.drp_ui.remove') }}</x-ui.button>
                </div>
            </div>
        </form>
    </div>
</dialog>
@endif

@if($canAssignVoucher)
<dialog class="ui-native-dialog" id="lineVoucherModal" aria-labelledby="lineVoucherModalTitle" closedby="any">
    <div class="modal-dialog">
        <form method="POST" action="{{ route('finance.drp.assign-voucher', $group) }}">
            @csrf
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="lineVoucherModalTitle">{{ __('finance.drp_ui.voucher_issue') }}</h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
                </div>
                <div class="modal-body">
                    <div class="tw:mb-3">
                        <label for="line_voucher_number" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.drp_ui.voucher_number') }} <span class="tw:text-error">*</span></label>
                        <input id="line_voucher_number" type="text" name="voucher_number" class="ui-input ui-input--sm" value="{{ $group->voucher_number ?? 'VC/'.now()->format('ym').'/'.str_pad((string) $group->id, 4, '0', STR_PAD_LEFT) }}" required>
                    </div>
                    <div class="tw:mb-3">
                        <label for="line_voucher_date" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.voucher.date') }} <span class="tw:text-error">*</span></label>
                        <x-ui.date-picker
                            id="line_voucher_date"
                            name="voucher_date"
                            :value="$group->voucher_date?->format('Y-m-d') ?? now()->format('Y-m-d')"
                            size="sm"
                            required
                        />
                    </div>
                </div>
                <div class="modal-footer">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.close') }}</x-ui.button>
                    <x-ui.button type="submit" variant="primary" size="sm">{{ __('finance.voucher.save') }}</x-ui.button>
                </div>
            </div>
        </form>
    </div>
</dialog>
@endif

@if($canOverrideFee)
<dialog class="ui-native-dialog" id="lineFeeModal" aria-labelledby="lineFeeModalTitle" closedby="any">
    <div class="modal-dialog">
        <form method="POST" action="{{ route('finance.drp.override-fee', $group) }}">
            @csrf
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="lineFeeModalTitle">{{ __('finance.drp_ui.fee_adjustment') }}</h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
                </div>
                <div class="modal-body">
                    <div class="tw:mb-3">
                        <label for="line_fee_value" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.drp_ui.fee_value') }} <span class="tw:text-error">*</span></label>
                        <input id="line_fee_value" type="number" step="0.01" name="bank_fee" class="ui-input ui-input--sm" value="{{ $group->bank_fee }}" required>
                    </div>
                    <div class="tw:mb-3">
                        <label for="line_fee_reason" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.payment.actual_reason') }} <span class="tw:text-error">*</span></label>
                        <textarea id="line_fee_reason" name="reason" class="ui-textarea" rows="2" required placeholder="{{ __('finance.drp_surface.fee_example') }}"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                    <x-ui.button type="submit" variant="primary" size="sm">{{ __('finance.payment.save_fee') }}</x-ui.button>
                </div>
            </div>
        </form>
    </div>
</dialog>
@endif
@endsection
