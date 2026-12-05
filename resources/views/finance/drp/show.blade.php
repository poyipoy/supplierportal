@extends('layouts.app')
@section('title', __('finance.drp_ui.detail_title', ['number' => $batch->batch_number]))
@section('page-title', __('finance.drp.payment_plan_detail'))

@section('content')
<div class="drp-batch-detail tw:grid tw:grid-cols-1 tw:min-w-0 tw:max-w-full tw:gap-6">
    <x-ui.page-header
        :title="__('finance.drp_ui.batch_title', ['number' => $batch->batch_number])"
        :description="__('finance.closure.batch_description', ['type' => __('finance.closure.batch_type_'.strtolower($batch->batch_type)), 'date' => $regionalFormatter->timestamp($batch->created_at, 'datetime'), 'name' => $batch->creator?->name ?? __('common.final_copy.system')])"
        :eyebrow="__('finance.drp_ui.engine')"
    >
        <x-slot:actions>
            <x-ui.button :href="$batch->batch_type === 'SUPPLIER' ? route('finance.drp.supplier') : route('finance.drp.ga')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('local_invoice.form.back_list') }}</span>
            </x-ui.button>
            <x-ui.button
                type="button"
                variant="outline"
                size="sm"
                data-smart-panel-trigger
                data-entity-type="payment-batch"
                :data-entity-hash="$batch->hashid"
                :data-smart-panel-url="\App\Support\PortalPath::routePath('context-panel.show', ['entityType' => 'payment-batch', 'hash' => $batch->hashid])"
            >
                <x-ui.icon name="git-branch" size="sm" />
                <span>{{ __('smart_panel.trigger') }}</span>
            </x-ui.button>
            @if($batch->batch_type === \App\Models\PaymentBatch::TYPE_SUPPLIER && $batch->status !== \App\Models\PaymentBatch::STATUS_CANCELLED)
                <x-ui.button
                    :href="route('finance.drp.export', $batch)"
                    variant="outline"
                    size="sm"
                    data-async-export
                    data-export-source-singular="{{ __('exports.sources.batch') }}"
                    data-export-source-plural="{{ __('exports.sources.batches') }}"
                    data-export-source-count="1"
                    data-export-filtered="false"
                    data-export-row-label="{{ __('finance.copy_review.batch_rows') }}"
                    data-export-row-explanation="{{ __('finance.copy_review.batch_rows_help') }}"
                >
                    <x-ui.icon name="download" size="sm" />
                    <span>{{ __('exports.actions.recap') }}</span>
                </x-ui.button>
            @endif
            @if($batch->status === \App\Models\PaymentBatch::STATUS_DRAFT)
                <x-ui.button
                    type="button"
                    variant="danger-outline"
                    size="sm"
                    data-ui-modal-open="#cancelBatchModal"
                >
                    <x-ui.icon name="x-circle" size="sm" />
                    <span>{{ __('finance.drp.cancel') }}</span>
                </x-ui.button>

                <form id="finalizeBatchForm" method="POST" action="{{ route('finance.drp.finalize', $batch) }}" class="tw:inline">
                    @csrf
                    <x-ui.button type="button" id="btnFinalizeBatch" variant="primary" size="sm">
                        <x-ui.icon name="lock" size="sm" />
                        <span>{{ __('finance.drp.finalize') }}</span>
                    </x-ui.button>
                </form>
            @elseif(in_array($batch->batch_type, \App\Services\Payment\PaymentTransferGuard::ELIGIBLE_BATCH_TYPES, true) && in_array($batch->status, \App\Services\Payment\PaymentTransferGuard::ELIGIBLE_STATUSES, true))
                <x-ui.button
                    type="button"
                    id="btnExportTransferSingle"
                    variant="primary"
                    size="sm"
                >
                    <x-ui.icon name="file-spreadsheet" size="sm" />
                    <span>{{ __('exports.actions.transfer') }}</span>
                </x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Batch Summary Cards --}}
    <div class="tw:grid tw:grid-cols-2 tw:sm:grid-cols-3 {{ $batch->status === \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID ? 'tw:lg:grid-cols-6' : 'tw:md:grid-cols-4' }} tw:gap-4">
        <x-ui.card class="tw:min-w-0 tw:wrap-break-word">
            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">{{ __('finance.drp.batch_status') }}</span>
            <div class="tw:mt-1">
                <x-ui.status-chip :tone="\App\Support\StatusHelper::paymentBatchTone($batch->status)">
                    {{ \App\Support\StatusHelper::localFinanceLabel($batch->status) }}
                </x-ui.status-chip>
            </div>
        </x-ui.card>
        <x-ui.card class="tw:min-w-0 tw:wrap-break-word">
            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">{{ __('finance.drp.total_gross') }}</span>
            <span class="ui-tabular-nums tw:font-bold tw:text-ui-base tw:text-on-surface tw:block tw:mt-1">
                Rp {{ $regionalFormatter->money($batch->total_subtotal, 0) }}
            </span>
        </x-ui.card>
        <x-ui.card class="tw:min-w-0 tw:wrap-break-word">
            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">{{ __('finance.drp.total_bank_fee') }}</span>
            <span class="ui-tabular-nums tw:font-bold tw:text-ui-base tw:text-error tw:block tw:mt-1">
                Rp {{ $regionalFormatter->money($batch->total_bank_fee, 0) }}
            </span>
        </x-ui.card>
        <x-ui.card class="tw:min-w-0 tw:wrap-break-word">
            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">{{ __('finance.drp.total_net') }}</span>
            <span class="ui-tabular-nums tw:font-bold tw:text-ui-base tw:text-on-surface tw:block tw:mt-1">
                Rp {{ $regionalFormatter->money($batch->total_net_amount, 0) }}
            </span>
        </x-ui.card>
        @if($batch->status === \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID)
            <x-ui.card class="tw:min-w-0 tw:wrap-break-word">
                <span class="tw:text-ui-xs tw:text-success tw:font-semibold tw:block">{{ __('local_invoice.labels.paid') }}</span>
                <span class="ui-tabular-nums tw:font-bold tw:text-ui-base tw:text-success tw:block tw:mt-1">
                    Rp {{ $regionalFormatter->money($batch->actual_paid_amount, 0) }}
                </span>
            </x-ui.card>
            <x-ui.card class="tw:min-w-0 tw:wrap-break-word">
                <span class="tw:text-ui-xs tw:text-warning-container-foreground tw:font-semibold tw:block">{{ __('local_invoice.labels.remaining') }}</span>
                <span class="ui-tabular-nums tw:font-bold tw:text-ui-base tw:text-warning-container-foreground tw:block tw:mt-1">
                    Rp {{ $regionalFormatter->money($batch->remaining_amount, 0) }}
                </span>
            </x-ui.card>
        @endif
    </div>

    {{-- Centralized Payment Callout --}}
    @if(in_array($batch->status, [\App\Models\PaymentBatch::STATUS_FINALIZED, \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID]))
        @php
            $unvoucheredCount = $batch->unvoucheredSupplierItemsCount();
        @endphp
        @if($unvoucheredCount > 0)
            <div class="tw:rounded-ui-md tw:border tw:border-warning/30 tw:bg-warning/10 tw:p-4">
                <div class="tw:flex tw:flex-col tw:sm:flex-row tw:items-start tw:sm:items-center tw:gap-3">
                    <div class="tw:flex tw:items-center tw:gap-2 tw:flex-1">
                        <x-ui.icon name="alert-triangle" size="sm" class="tw:text-warning-container-foreground tw:shrink-0" />
                        <span class="tw:text-ui-xs tw:text-on-surface">
                            {{ __('finance.drp_ui.missing_vouchers_help', ['count' => $unvoucheredCount]) }}
                        </span>
                    </div>
                </div>
            </div>
        @else
            <div class="tw:rounded-ui-md tw:border tw:border-primary/20 tw:bg-primary/5 tw:p-4">
                <div class="tw:flex tw:flex-col tw:sm:flex-row tw:items-start tw:sm:items-center tw:gap-3">
                    <div class="tw:flex tw:items-center tw:gap-2 tw:flex-1">
                        <x-ui.icon name="info" size="sm" class="tw:text-primary tw:shrink-0" />
                        <span class="tw:text-ui-xs tw:text-on-surface">{{ __('finance.drp_ui.vouchers_ready', ['menu' => __('navigation.drp_paid')]) }}</span>
                    </div>
                    <x-ui.button :href="route('finance.drp.paid.index', ['q' => $batch->batch_number])" size="sm" variant="primary">
                        <x-ui.icon name="external-link" size="sm" /> {{ __('finance.drp.open_paid') }}
                    </x-ui.button>
                </div>
            </div>
        @endif
    @endif

    {{-- Groups & Items --}}
    <div class="tw:min-w-0 tw:max-w-full tw:space-y-6">
        @foreach($batch->groups as $groupIndex => $group)
            <x-ui.card class="tw:min-w-0 tw:max-w-full">
                <div class="tw:flex tw:flex-col tw:md:flex-row tw:md:items-center tw:md:justify-between tw:gap-4 tw:border-b tw:border-outline-variant tw:pb-4 tw:mb-4">
                    <div class="tw:min-w-0 tw:flex-1 tw:wrap-break-word">
                        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2.5">
                            <h3 class="tw:text-ui-base tw:font-bold tw:text-on-surface tw:m-0">
                                {{ $group->payee_name }}
                            </h3>
                            <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($group->status)">
                                {{ \App\Support\StatusHelper::localFinanceLabel($group->status) }}
                            </x-ui.status-chip>
                        </div>
                        <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block tw:mt-1">
                            {{ __('finance.drp_ui.bank_details', ['bank' => $group->bank_name, 'account' => $group->account_number, 'holder' => $group->account_holder_name]) }}
                        </span>
                        @if($group->voucher_number)
                            <span class="tw:text-ui-xs tw:text-primary tw:block tw:mt-0.5">
                                {{ __('finance.drp_ui.voucher_details', ['number' => $group->voucher_number, 'date' => $regionalFormatter->date($group->voucher_date, 'human')]) }}
                            </span>
                        @endif
                    </div>

                    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-4 tw:text-end">
                        <div>
                            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">{{ __('finance.drp_surface.net_transfer') }}</span>
                            <span class="ui-tabular-nums tw:font-bold tw:text-ui-base tw:text-primary">
                                Rp {{ $regionalFormatter->money($group->net_payment_amount, 0) }}
                            </span>
                            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">{{ __('finance.drp_ui.fee_amount', ['amount' => $regionalFormatter->money($group->bank_fee, 0)]) }}</span>
                        </div>

                        {{-- Action Buttons per Group --}}
                        @if($group->status !== \App\Models\PaymentGroup::STATUS_CANCELLED)
                            <div class="tw:flex tw:items-center tw:gap-2">
                                @if($batch->batch_type === \App\Models\PaymentBatch::TYPE_GA)
                                    @php
                                        $groupHasUnvoucheredClaim = $group->items->contains(
                                            fn ($itm) => $itm->status === \App\Models\PaymentItem::STATUS_ACTIVE
                                                && (! ($itm->payable instanceof \App\Models\GaClaim) || $itm->payable->paymentVoucher === null)
                                        );
                                    @endphp
                                    @if($groupHasUnvoucheredClaim)
                                        {{-- Legacy Assign Voucher Button (only when claim has no auto-issued VC voucher) --}}
                                        <x-ui.button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            data-ui-modal-open="#voucherModal-{{ $group->id }}"
                                        >
                                            <x-ui.icon name="receipt" size="sm" />
                                            <span>{{ __('common.labels_review.voucher') }}</span>
                                        </x-ui.button>
                                    @endif
                                @endif

                                {{-- Fee Override (Draft only) --}}
                                @if($batch->status === \App\Models\PaymentBatch::STATUS_DRAFT && $batch->batch_type === \App\Models\PaymentBatch::TYPE_SUPPLIER)
                                    <x-ui.button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        data-ui-modal-open="#feeModal-{{ $group->id }}"
                                    >
                                        <x-ui.icon name="edit-3" size="sm" />
                                        <span>{{ __('finance.payment.review_fee') }}</span>
                                    </x-ui.button>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Terbilang info --}}
                <div class="tw:bg-surface-low tw:border tw:border-outline-variant tw:p-2.5 tw:rounded-ui-sm tw:text-ui-xs tw:text-on-surface tw:mb-4 tw:italic">
                    {{ __('finance.drp_ui.amount_words', ['words' => $voucherService->terbilang($group->net_payment_amount)]) }}
                </div>

                @if($group->status === 'PAID')
                    <div class="tw:bg-success/10 tw:border tw:border-success/20 tw:p-3 tw:rounded-sm tw:text-ui-xs tw:mb-4">
                        <strong class="tw:text-success">{{ __('finance.drp_ui.payment_completed') }}</strong>
                        @if(filled($group->transfer_reference))
                            {{ __('finance.drp_ui.transfer_details', ['reference' => $group->transfer_reference, 'date' => $regionalFormatter->date($group->transfer_date, 'human')]) }}
                        @else
                            {{ __('finance.drp_ui.transfer_details_no_reference', ['date' => $regionalFormatter->date($group->transfer_date, 'human')]) }}
                        @endif
                        @if($group->payment_notes)
                            <em>{{ __('finance.drp_ui.payment_note', ['notes' => $group->payment_notes]) }}</em>
                        @endif
                    </div>
                @endif

                {{-- Group Items Table --}}
                <div class="ui-table-responsive tw:w-full tw:min-w-0 tw:max-w-full">
                    <table class="ui-table ui-table--sm ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('finance.drp_ui.document_reference') }}</th>
                                <th scope="col">{{ __('local_procurement.labels.po_description') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('finance.drp_ui.dpp_amount') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('finance.drp_ui.ppn_amount') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('local_invoice.labels.total_amount') }}</th>
                                <th scope="col">{{ __('finance.drp.item_status') }}</th>
                                <th scope="col" class="tw:text-end">{{ __('local_invoice.labels.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($group->items as $item)
                                <tr>
                                    <td class="tw:max-w-[20rem] tw:break-all">
                                        <strong class="ui-tabular-nums">{{ $item->item_reference }}</strong>
                                        @if($item->payable instanceof \App\Models\GaClaim && $item->payable->paymentVoucher)
                                            <span class="tw:block tw:text-ui-xs ui-tabular-nums tw:text-primary tw:font-semibold">
                                                {{ $item->payable->paymentVoucher->voucher_number }}
                                            </span>
                                        @endif
                                    </td>
                                    <td class="ui-col-data-name">
                                        @if($batch->batch_type === 'SUPPLIER' && $item->payable)
                                            {{ __('finance.drp_ui.invoice_reference', ['invoice' => $item->payable->invoice_number, 'po' => $item->payable->po_number]) }}
                                        @elseif($batch->batch_type === 'GA' && $item->payable)
                                            {{ __('finance.drp_ui.claim_reference', ['type' => \App\Models\GaClaim::claimTypeLabel($item->payable->claim_type), 'employee' => $item->payable->employee?->name]) }}
                                        @else
                                            {{ $item->item_reference }}
                                        @endif
                                    </td>
                                    <td class="tw:text-end ui-tabular-nums">Rp {{ $regionalFormatter->money($item->subtotal_amount, 0) }}</td>
                                    <td class="tw:text-end ui-tabular-nums">Rp {{ $regionalFormatter->money($item->tax_amount, 0) }}</td>
                                    <td class="tw:text-end ui-tabular-nums tw:font-bold tw:text-on-surface">
                                        Rp {{ $regionalFormatter->money($item->total_amount, 0) }}
                                    </td>
                                    <td>
                                        @if($item->status === 'ACTIVE')
                                            @if($item->localInvoicePayment)
                                                @if($item->localInvoicePayment->status === \App\Models\LocalInvoicePayment::STATUS_FINALIZED)
                                                    <div class="tw:flex tw:flex-col tw:gap-1">
                                                        <span class="tw:inline-flex tw:px-1.5 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-success/10 tw:text-success tw:w-fit">
                                                            {{ __('finance.drp_ui.settled_amount', ['amount' => $regionalFormatter->money($item->localInvoicePayment->actual_paid_total, 0)]) }}
                                                        </span>
                                                        @if($item->localInvoicePayment->overpayment)
                                                            @if($item->localInvoicePayment->overpayment->status === \App\Models\SupplierOverpaymentRefund::STATUS_OPEN)
                                                                <a href="{{ route('finance.overpayments.index', ['q' => $item->payable?->invoice_number ?? $item->item_reference]) }}"
                                                                   class="tw:inline-flex tw:items-center tw:gap-1 tw:px-1.5 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-warning-container tw:text-warning-container-foreground tw:w-fit tw:no-underline tw:hover:underline"
                                                                   title="{{ __('finance.drp_surface.not_refunded') }}">
                                                                    <x-ui.icon name="alert-circle" size="xs" />
                                                                    <span>{{ __('finance.paid_ui.overpayment', ['amount' => $regionalFormatter->money($item->localInvoicePayment->overpayment->overpayment_amount, 0)]) }}</span>
                                                                </a>
                                                            @elseif($item->localInvoicePayment->overpayment->status === \App\Models\SupplierOverpaymentRefund::STATUS_SETTLED)
                                                                <a href="{{ route('finance.overpayments.index', ['q' => $item->payable?->invoice_number ?? $item->item_reference]) }}"
                                                                   class="tw:inline-flex tw:items-center tw:gap-1 tw:px-1.5 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-success-container tw:text-success-container-foreground tw:w-fit tw:no-underline tw:hover:underline"
                                                                   title="{{ __('finance.drp_surface.refund_completed') }}">
                                                                    <x-ui.icon name="check-circle" size="xs" />
                                                                    <span>{{ __('finance.paid_ui.overpayment_settled', ['amount' => $regionalFormatter->money($item->localInvoicePayment->overpayment->overpayment_amount, 0)]) }}</span>
                                                                </a>
                                                            @endif
                                                        @endif
                                                    </div>
                                                @elseif($item->localInvoicePayment->status === \App\Models\LocalInvoicePayment::STATUS_CORRECTION_REQUIRED)
                                                    <div class="tw:flex tw:flex-col tw:gap-0.5">
                                                        <span class="tw:inline-flex tw:px-1.5 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-warning/10 tw:text-warning-container-foreground tw:w-fit">
                                                            {{ __('finance.drp_ui.underpaid') }}
                                                        </span>
                                                        <span class="tw:text-ui-xs ui-tabular-nums tw:text-on-surface-variant">
                                                            {{ __('finance.paid_ui.paid_amount', ['amount' => $regionalFormatter->money($item->localInvoicePayment->actual_paid_total, 0)]) }}
                                                        </span>
                                                        <span class="tw:text-ui-xs ui-tabular-nums tw:text-warning-container-foreground tw:font-semibold">
                                                            {{ __('finance.paid_ui.remaining', ['amount' => $regionalFormatter->money(max(0, (float)$item->localInvoicePayment->expected_amount - (float)$item->localInvoicePayment->actual_paid_total), 0)]) }}
                                                        </span>
                                                    </div>
                                                @else
                                                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($item->localInvoicePayment->status)">
                                                        {{ \App\Support\StatusHelper::localFinanceLabel($item->localInvoicePayment->status) }}
                                                    </x-ui.status-chip>
                                                @endif
                                            @else
                                                <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($item->status)">
                                                    {{ \App\Support\StatusHelper::localFinanceLabel($item->status) }}
                                                </x-ui.status-chip>
                                            @endif
                                        @else
                                            <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($item->status)">
                                                {{ \App\Support\StatusHelper::localFinanceLabel($item->status) }}
                                            </x-ui.status-chip>
                                        @endif
                                    </td>
                                    <td class="tw:text-end">
                                        @if($batch->batch_type === \App\Models\PaymentBatch::TYPE_SUPPLIER && $item->status === \App\Models\PaymentItem::STATUS_ACTIVE)
                                            @if($item->localInvoiceVoucher)
                                                <div class="tw:inline-flex tw:items-center tw:gap-1.5">
                                                    @if($item->localInvoicePayment?->overpayment)
                                                        <x-ui.button :href="route('finance.overpayments.index', ['q' => $item->payable?->invoice_number ?? $item->item_reference])" variant="outline" size="sm" :title="__('finance.refund.open_refund')">
                                                            <x-ui.icon name="corner-up-left" size="sm" class="tw:text-warning" />
                                                            <span>{{ __('terms.refund') }}</span>
                                                        </x-ui.button>
                                                    @endif
                                                    <x-ui.button :href="route('finance.vouchers.print', $item->localInvoiceVoucher)" variant="outline" size="sm" target="_blank" :title="__('finance.voucher.print')">
                                                        <x-ui.icon name="printer" size="sm" />
                                                        <span>{{ __('finance.voucher.print_pdf') }}</span>
                                                    </x-ui.button>
                                                    <x-ui.button :href="route('finance.vouchers.show', $item->localInvoiceVoucher)" variant="outline" size="sm" :title="__('finance.drp_surface.voucher_detail')">
                                                        <x-ui.icon name="receipt" size="sm" />
                                                        <span>{{ __('common.labels_review.settlement') }}</span>
                                                    </x-ui.button>
                                                </div>
                                            @elseif(in_array($batch->status, [\App\Models\PaymentBatch::STATUS_FINALIZED, \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID]))
                                                <form method="POST" action="{{ route('finance.vouchers.generate', $item) }}" class="tw:inline-flex tw:items-center tw:gap-2">
                                                    @csrf
                                                    <input type="hidden" name="voucher_date" value="{{ now()->format('Y-m-d') }}">
                                                    <input type="hidden" name="payment_method" value="BANK">
                                                    <x-ui.button type="submit" size="sm" variant="primary">
                                                        <x-ui.icon name="file-text" size="sm" />
                                                        <span>{{ __('finance.voucher.create') }}</span>
                                                    </x-ui.button>
                                                </form>
                                            @endif
                                        @elseif($batch->batch_type === \App\Models\PaymentBatch::TYPE_GA && $item->status === \App\Models\PaymentItem::STATUS_ACTIVE)
                                            <div class="tw:inline-flex tw:items-center tw:gap-1.5">
                                                @if($item->payable instanceof \App\Models\GaClaim && $item->payable->paymentVoucher)
                                                    <x-ui.button :href="route('finance.ga-claims.voucher.print', $item->payable)" variant="outline" size="sm" target="_blank" rel="noopener" :title="__('finance.voucher.print')">
                                                        <x-ui.icon name="printer" size="sm" />
                                                        <span>{{ __('finance.voucher.print_pdf') }}</span>
                                                    </x-ui.button>
                                                @endif
                                                @if($batch->status === \App\Models\PaymentBatch::STATUS_DRAFT)
                                                    <x-ui.button type="button" variant="danger-outline" size="sm" data-ui-modal-open="#removeItemModal-{{ $item->id }}">{{ __('common.actions.remove') }}</x-ui.button>
                                                @endif
                                            </div>
                                        @elseif($batch->status === \App\Models\PaymentBatch::STATUS_DRAFT)
                                            <x-ui.button type="button" variant="danger-outline" size="sm" data-ui-modal-open="#removeItemModal-{{ $item->id }}">{{ __('common.actions.remove') }}</x-ui.button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if($batch->status === \App\Models\PaymentBatch::STATUS_DRAFT)
                    {{-- Remove Item Modals (placed outside table for valid DOM & stacking) --}}
                    @foreach($group->items as $item)
                        <dialog class="ui-native-dialog" id="removeItemModal-{{ $item->id }}" aria-labelledby="removeItemModalTitle-{{ $item->id }}" closedby="any">
                            <div class="modal-dialog">
                                <form method="POST" action="{{ route('finance.drp.remove-item', $item) }}">
                                    @csrf
                                    <div class="modal-content">
                                        <div class="modal-header">
                                            <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="removeItemModalTitle-{{ $item->id }}">{{ __('finance.drp_ui.remove_title') }}</h2>
                                            <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                                        </div>
                                        <div class="modal-body">
                                            <p class="tw:text-ui-xs tw:text-on-surface-variant">
                                                {{ __('finance.drp_ui.remove_help', ['reference' => $item->item_reference]) }}
                                            </p>
                                            <div class="tw:mb-3">
                                                <label for="remove-reason-{{ $item->id }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.drp_ui.remove_reason') }} <span class="tw:text-error">*</span></label>
                                                <textarea id="remove-reason-{{ $item->id }}" name="reason" class="ui-textarea" rows="2" required placeholder="{{ __('finance.drp_ui.remove_example') }}"></textarea>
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
                    @endforeach
                @endif

                {{-- Modals for this Group: Assign Voucher, Mark Paid, Override Fee --}}
                {{-- 1. Voucher Modal --}}
                @if($batch->batch_type === \App\Models\PaymentBatch::TYPE_GA)
                <dialog class="ui-native-dialog" id="voucherModal-{{ $group->id }}" aria-labelledby="voucherModalTitle-{{ $group->id }}" closedby="any">
                    <div class="modal-dialog">
                        <form method="POST" action="{{ route('finance.drp.assign-voucher', $group) }}">
                            @csrf
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="voucherModalTitle-{{ $group->id }}">{{ __('finance.drp_ui.voucher_issue') }}</h2>
                                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                                </div>
                                <div class="modal-body">
                                    <div class="tw:mb-3">
                                        <label for="voucher_number_{{ $group->id }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.drp_ui.voucher_number') }} <span class="tw:text-error">*</span></label>
                                        <input id="voucher_number_{{ $group->id }}" type="text" name="voucher_number" class="ui-input ui-input--sm" value="{{ $group->voucher_number ?? 'VC/'.now()->format('ym').'/'.str_pad($group->id, 4, '0', STR_PAD_LEFT) }}" required>
                                    </div>
                                    <div class="tw:mb-3">
                                        <label for="voucher_date_{{ $group->id }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.voucher.date') }} <span class="tw:text-error">*</span></label>
                                        <x-ui.date-picker
                                            id="voucher_date_{{ $group->id }}"
                                            name="voucher_date"
                                            :value="$group->voucher_date?->format('Y-m-d') ?? now()->format('Y-m-d')"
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

                {{-- Mark Paid Modal removed — settlement centralized via DRP Paid --}}
                @endif

                {{-- 3. Override Fee Modal --}}
                @if($batch->status === \App\Models\PaymentBatch::STATUS_DRAFT && $batch->batch_type === \App\Models\PaymentBatch::TYPE_SUPPLIER)
                    <dialog class="ui-native-dialog" id="feeModal-{{ $group->id }}" aria-labelledby="feeModalTitle-{{ $group->id }}" closedby="any">
                        <div class="modal-dialog">
                            <form method="POST" action="{{ route('finance.drp.override-fee', $group) }}">
                                @csrf
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="feeModalTitle-{{ $group->id }}">{{ __('finance.drp_ui.fee_adjustment') }}</h2>
                                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                                    </div>
                                    <div class="modal-body">
                                        <div class="tw:mb-3">
                                            <label for="fee-value-{{ $group->id }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.drp_ui.fee_value') }} <span class="tw:text-error">*</span></label>
                                            <input id="fee-value-{{ $group->id }}" type="number" step="0.01" name="bank_fee" class="ui-input ui-input--sm" value="{{ $group->bank_fee }}" required>
                                        </div>
                                        <div class="tw:mb-3">
                                            <label for="fee-reason-{{ $group->id }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.payment.actual_reason') }} <span class="tw:text-error">*</span></label>
                                            <textarea id="fee-reason-{{ $group->id }}" name="reason" class="ui-textarea" rows="2" required placeholder="{{ __('finance.drp_surface.fee_example') }}"></textarea>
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
            </x-ui.card>
        @endforeach
    </div>

    {{-- Cancel Batch Modal --}}
    @if($batch->status === \App\Models\PaymentBatch::STATUS_DRAFT)
        <dialog class="ui-native-dialog" id="cancelBatchModal" aria-labelledby="cancelBatchModalTitle" closedby="any">
            <div class="modal-dialog">
                <form method="POST" action="{{ route('finance.drp.cancel', $batch) }}">
                    @csrf
                    <div class="modal-content">
                        <div class="modal-header">
                            <h2 class="modal-title tw:text-ui-lg tw:font-bold tw:text-error" id="cancelBatchModalTitle">{{ __('finance.drp.cancel_full') }}</h2>
                            <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                        </div>
                        <div class="modal-body">
                            <p class="tw:text-ui-xs tw:text-on-surface-variant">
                                {{ __('finance.drp_ui.cancel_help', ['number' => $batch->batch_number]) }}
                            </p>
                            <div class="tw:mb-3">
                                <label for="cancel-batch-reason" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.drp.cancel_reason') }} <span class="tw:text-error">*</span></label>
                                <textarea id="cancel-batch-reason" name="reason" class="ui-textarea" rows="3" required placeholder="{{ __('finance.drp_ui.cancel_example') }}"></textarea>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                            <x-ui.button type="submit" variant="danger" size="sm">{{ __('finance.drp_ui.cancel_yes') }}</x-ui.button>
                        </div>
                    </div>
                </form>
            </div>
        </dialog>
    @endif
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const btnFinalize = document.getElementById('btnFinalizeBatch');
    const formFinalize = document.getElementById('finalizeBatchForm');

    if (btnFinalize && formFinalize) {
        btnFinalize.addEventListener('click', function (e) {
            e.preventDefault();

            const title = @js(__('finance.drp_ui.finalize_title'));
            const text = @js(__('finance.drp_ui.finalize_help'));
            const confirmText = @js(__('finance.drp_ui.finalize_yes'));
            const cancelText = @js(__('local_invoice.actions.cancel'));

            const proceedSubmit = () => {
                if (window.AdasiButton && typeof window.AdasiButton.startLoading === 'function') {
                    window.AdasiButton.startLoading(btnFinalize, { text: @js(__('finance.drp_ui.finalizing')) });
                } else {
                    btnFinalize.disabled = true;
                    btnFinalize.classList.add('disabled', 'tw:opacity-75');
                    btnFinalize.innerHTML = '<span class="ui-spinner tw:mr-1.5" aria-hidden="true"></span><span></span>';
                    btnFinalize.lastElementChild.textContent = @js(__('finance.drp_ui.finalizing'));
                }
                formFinalize.submit();
            };

            if (window.AdasiAlert && typeof window.AdasiAlert.confirm === 'function') {
                window.AdasiAlert.confirm({
                    title: title,
                    text: text,
                    confirmTone: 'primary',
                    confirmText: confirmText,
                    cancelText: cancelText,
                    type: 'warning',
                }).then((result) => {
                    if (result.isConfirmed) {
                        proceedSubmit();
                    }
                });
            } else if (confirm(`${title}\n\n${text}`)) {
                proceedSubmit();
            }
        });
    }

    const btnExportTransferSingle = document.getElementById('btnExportTransferSingle');
    if (btnExportTransferSingle) {
        btnExportTransferSingle.addEventListener('click', function () {
            const doExport = () => {
                btnExportTransferSingle.disabled = true;

                fetch("{{ route('finance.drp.export-transfer') }}", {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '{{ csrf_token() }}',
                    },
                    body: JSON.stringify({ batch_ids: ['{{ $batch->hash }}'] }),
                })
                .then(res => {
                    if (!res.ok) return res.json().then(e => { throw e; });
                    return res.json();
                })
                .then(data => {
                    if (window.AdasiToast && typeof window.AdasiToast.success === 'function') {
                        AdasiToast.success(data.message || @js(__('finance.drp_ui.export_started')));
                    }

                    if (data.status_url) {
                        let attempts = 0;
                        const poll = () => {
                            attempts++;
                            if (attempts > 120) return;
                            fetch(data.status_url, { headers: { 'Accept': 'application/json' } })
                                .then(r => r.json())
                                .then(job => {
                                    if (job.status === 'completed' && job.download_url) {
                                        if (window.AdasiToast && typeof window.AdasiToast.success === 'function') {
                                            AdasiToast.success(@js(__('finance.drp_ui.export_finished')));
                                        }
                                        const a = document.createElement('a');
                                        a.href = job.download_url;
                                        a.download = job.file_name || 'DRP_TRANSFER.xlsx';
                                        document.body.appendChild(a);
                                        a.click();
                                        a.remove();
                                        btnExportTransferSingle.disabled = false;
                                    } else if (job.status === 'failed') {
                                        if (window.AdasiToast && typeof window.AdasiToast.error === 'function') {
                                            AdasiToast.error(job.message || @js(__('finance.drp_ui.export_failed')));
                                        }
                                        btnExportTransferSingle.disabled = false;
                                    } else if (job.status === 'queued' || job.status === 'processing') {
                                        setTimeout(poll, 1500);
                                    }
                                })
                                .catch(() => { btnExportTransferSingle.disabled = false; });
                        };
                        setTimeout(poll, 1500);
                    } else {
                        btnExportTransferSingle.disabled = false;
                    }
                })
                .catch(err => {
                    const msg = err.message || err.error || @js(__('finance.drp_ui.transfer_error'));
                    if (window.AdasiToast && typeof window.AdasiToast.error === 'function') {
                        AdasiToast.error(msg);
                    } else {
                        alert(msg);
                    }
                    btnExportTransferSingle.disabled = false;
                });
            };

            const confirmMsg = @js(__('finance.drp_ui.transfer_confirm', ['number' => $batch->batch_number]));
            if (window.AdasiAlert && typeof window.AdasiAlert.confirm === 'function') {
                AdasiAlert.confirm({
                    title: @js(__('finance.drp_ui.transfer_title')),
                    text: confirmMsg,
                    message: confirmMsg,
                    confirmText: @js(__('finance.drp_ui.export_yes')),
                    cancelText: @js(__('local_invoice.actions.cancel')),
                }).then(result => {
                    if (result === true || Boolean(result?.isConfirmed)) doExport();
                });
            } else if (confirm(confirmMsg)) {
                doExport();
            }
        });
    }
});
</script>
@endpush
