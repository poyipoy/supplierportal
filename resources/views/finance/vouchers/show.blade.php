@extends('layouts.app')
@section('title', __('finance.voucher.title').': '.$voucher->voucher_number.' - ADASI Portal')
@section('page-title', __('finance.voucher.title'))
@section('content')
@php
    $payment = $voucher->payment;
    $paymentMethod = $voucher->payment_method === 'KAS' ? __('finance.voucher.cash') : $voucher->payment_method;
@endphp

{{-- One-pane record: a voucher has no satellite collection of its own (its settlement transfers belong to the record). --}}
<x-ui.record-workspace id="finance-voucher-ws" storage-key="finance.voucher" variant="single">
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="finance-voucher-menu"
            :title="$voucher->voucher_number"
            :description="$voucher->supplier_name_snapshot.' · '.$voucher->invoice_number_snapshot"
            :eyebrow="__('finance.voucher.final')"
            :breadcrumbs="[
                __('finance.voucher.title') => null,
                $voucher->voucher_number => null,
            ]"
            :record-nav="$recordNav ?? null"
        >
            <x-slot:actions>
                <x-ui.button :href="route('finance.drp.show', $voucher->batch)" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('finance.voucher.back_drp') }}</span>
                </x-ui.button>
                <x-ui.button :href="route('finance.vouchers.print', $voucher)" variant="outline" size="sm" data-pdf-preview>
                    <x-ui.icon name="printer" size="sm" />
                    <span>{{ __('finance.voucher.print_pdf') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Record: the voucher's own snapshot (General | Control). --}}
    <x-ui.record-columns :count="2">
        <x-ui.record-fields :title="__('finance.voucher.snapshot')">
            <x-ui.record-field :label="__('finance.voucher.date')" :value="$regionalFormatter->date($voucher->voucher_date, 'human')" :numeric="true" />
            <x-ui.record-field label="Invoice" :value="$voucher->invoice_number_snapshot" :numeric="true" />
            <x-ui.record-field label="PO" :value="$voucher->po_number_snapshot" :numeric="true" />
            <x-ui.record-field label="GR" :value="$voucher->gr_references_snapshot" />
            <x-ui.record-field :label="__('finance.voucher.payment_method')" :value="$paymentMethod" />
            <x-ui.record-field :label="__('common.labels_review.bank')" :value="trim(($voucher->bank_name_snapshot ?? '').' · '.($voucher->bank_account_snapshot ?? ''), ' ·')" :numeric="true" />
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_control')">
            <x-ui.record-field label="DPP" :value="'Rp '.$regionalFormatter->money($voucher->dpp_snapshot, 2)" :numeric="true" />
            <x-ui.record-field label="PPN" :value="'Rp '.$regionalFormatter->money($voucher->ppn_snapshot, 2)" :numeric="true" />
            <x-ui.record-field :label="__('finance.voucher.withholding_label')" :value="'Rp '.$regionalFormatter->money($voucher->pph_snapshot, 2)" :numeric="true" />
            <x-ui.record-field :label="__('finance.voucher.total_amount')" :numeric="true">
                <strong>Rp {{ $regionalFormatter->money($voucher->amount, 2) }}</strong>
            </x-ui.record-field>
        </x-ui.record-fields>
    </x-ui.record-columns>

    {{-- Settlement: one payment per voucher, with its primary and correction transfers. --}}
    <x-ui.record-columns :count="1">
        <x-ui.record-fields :title="__('finance.voucher.settlement_title')">
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.voucher.settlement_help') }}</p>
            @if(! $payment)
                <x-ui.alert tone="info" :title="__('finance.voucher.awaiting_payment')">
                    <span class="tw:flex tw:flex-wrap tw:items-center tw:gap-3">
                        <span>{{ __('finance.voucher.awaiting_help', ['menu' => __('navigation.drp_paid')]) }}</span>
                        <x-ui.button :href="route('finance.drp.paid.index', ['q' => $voucher->batch?->batch_number])" size="sm" variant="primary">
                            <x-ui.icon name="external-link" size="sm" /> {{ __('finance.drp.open_paid_menu') }}
                        </x-ui.button>
                    </span>
                </x-ui.alert>
            @else
                <x-ui.record-field :label="__('finance.voucher.settlement_title')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($payment->status)" size="sm">{{ \App\Support\StatusHelper::localFinanceLabel($payment->status) }}</x-ui.status-chip>
                    <span class="tw:ms-2 tw:font-normal ui-tabular-nums">{{ __('finance.voucher.target_actual', ['expected' => $regionalFormatter->money($payment->expected_amount, 2), 'actual' => $regionalFormatter->money($payment->actual_paid_total, 2)]) }}</span>
                </x-ui.record-field>
                @foreach($payment->transfers as $transfer)
                    <x-ui.record-field :label="match($transfer->transfer_type) { 'PRIMARY' => __('local_invoice.labels.primary_transfer'), 'CORRECTION' => __('local_invoice.labels.correction_transfer'), default => $transfer->transfer_type }.' #'.$transfer->sequence_no" :numeric="true">
                        {{ $transfer->transfer_reference ?: '-' }} · {{ $regionalFormatter->date($transfer->transfer_date, 'human') ?? '?' }} · Rp {{ $regionalFormatter->money($transfer->amount, 2) }}
                        @if($transfer->correction_reason)
                            <span class="tw:block tw:font-normal tw:text-on-surface-variant">{{ $transfer->correction_reason }}</span>
                        @endif
                    </x-ui.record-field>
                @endforeach
            @endif
        </x-ui.record-fields>
    </x-ui.record-columns>

    @if($payment && $payment->status === 'CORRECTION_REQUIRED')
        <form method="POST" action="{{ route('finance.settlements.correction', $payment) }}" class="tw:grid tw:max-w-xl tw:gap-3">
            @csrf
            <input name="amount" type="number" step="0.01" min="0.01" class="ui-input" placeholder="{{ __('finance.voucher.correction_amount') }}" required>
            <input name="transfer_reference" class="ui-input" placeholder="{{ __('local_invoice.labels.bank_reference') }}" required>
            <x-ui.date-picker id="voucher_correction_transfer_date" name="transfer_date" :value="now()->format('Y-m-d')" required />
            <textarea name="correction_reason" class="ui-textarea" placeholder="{{ __('finance.payment.correction_reason') }}" required></textarea>
            <div><x-ui.button type="submit">{{ __('finance.payment.save_correction') }}</x-ui.button></div>
        </form>
    @endif
</x-ui.record-workspace>
@endsection
