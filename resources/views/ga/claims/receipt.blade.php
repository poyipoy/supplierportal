@extends('layouts.app')
@section('title', __('ga.receipt.page_title', ['number' => $claim->receipt?->receipt_number]))
@section('page-title', __('ga.receipt.title'))

@section('content')
@php
    $resolvedDetailUrl = $detailUrl ?? route('finance.ga-claims.show', $claim);
    $resolvedIndexUrl = $indexUrl ?? route('finance.payment-vouchers.index', ['tab' => 'claims']);
    $claimBank = $claim->resolvedBankDetails();
    $receiptNumber = $claim->receipt?->receipt_number;
    $receiptTabs = [['id' => 'ga-receipt-general', 'label' => __('ga.receipt.tab_receipt')]];
@endphp

<x-ui.record-workspace
    id="ga-receipt-ws"
    storage-key="ga.claim.receipt"
    variant="single"
    :top-tabs="$receiptTabs"
    top-active="ga-receipt-general"
    class="local-invoice-receipt"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="ga-receipt-menu"
            :title="__('ga.receipt.heading')"
            :description="$receiptNumber"
            :breadcrumbs="[
                ['label' => __('ga.receipt.back_claims'), 'url' => $resolvedIndexUrl],
                ['label' => $claim->claim_number, 'url' => $resolvedDetailUrl],
                ['label' => __('ga.receipt.tab_receipt')],
            ]"
        >
            <x-slot:status>
                <x-ui.status-chip tone="info" size="sm">{{ __('ga.receipt.registered') }}</x-ui.status-chip>
            </x-slot:status>
            <x-slot:references>
                <x-ui.grid-command-item :href="$resolvedDetailUrl" icon="file-text">{{ __('ga.actions.back_detail') }}</x-ui.grid-command-item>
                <x-ui.grid-command-item :href="$resolvedIndexUrl" icon="list">{{ __('ga.receipt.back_claims') }}</x-ui.grid-command-item>
            </x-slot:references>
            <x-slot:actions>
                <x-ui.button :href="$resolvedDetailUrl" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('ga.actions.back_detail') }}</span>
                </x-ui.button>
                <x-ui.button :href="route('ga.claims.receipt.print', $claim)" variant="outline" size="sm" data-download-pdf data-no-loader>
                    <x-ui.icon name="download" size="sm" />
                    <span>{{ __('local_invoice.actions.download') }}</span>
                </x-ui.button>
                <x-ui.button :href="route('ga.claims.receipt.print', $claim)" variant="primary" size="sm" data-pdf-preview>
                    <x-ui.icon name="printer" size="sm" />
                    <span>{{ __('local_invoice.actions.print_receipt') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>

        <aside class="ui-record-line-context" aria-label="{{ __('ga.receipt.context_label') }}">
            <span class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('local_invoice.receipt.number') }}:</span>
                <span class="ui-record-line-context__value ui-tabular-nums"><strong class="tw:text-primary-text">{{ $receiptNumber ?? '-' }}</strong></span>
            </span>
            <span class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('ga.receipt.claim_number') }}:</span>
                <span class="ui-record-line-context__value ui-tabular-nums">{{ $claim->claim_number }}</span>
            </span>
            <span class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('local_invoice.receipt.entity_label') }}:</span>
                <span class="ui-record-line-context__value">{{ __('ga.receipt.company_title') }}</span>
            </span>
        </aside>

        @if(session('success'))
            <x-ui.alert tone="success" :band="true" class="ui-receipt-status-alert" :title="__('ga.receipt.registered')">
                {{ session('success') }}
            </x-ui.alert>
        @endif
    </x-slot:header>

    <x-ui.record-pane id="ga-receipt-general" :active="true">
        <x-ui.record-columns :count="2" class="ui-record-columns--receipt">
            <x-ui.record-fields :title="__('ga.receipt.details_heading')">
                <x-ui.record-field :label="__('local_invoice.receipt.number')" :numeric="true">
                    @if(filled($receiptNumber))
                        <strong class="tw:text-primary-text">{{ $receiptNumber }}</strong>
                    @endif
                </x-ui.record-field>
                <x-ui.record-field :label="__('ga.receipt.claim_number')" :value="$claim->claim_number" :numeric="true" />
                <x-ui.record-field :label="__('ga.labels.employee_name')">
                    <strong>{{ $claim->employee?->name }}</strong> ({{ $claim->employee?->department }})
                </x-ui.record-field>
                <x-ui.record-field :label="__('ga.labels.claim_type')" :value="\App\Models\GaClaim::claimTypeLabel($claim->claim_type)" />
                <x-ui.record-field :label="__('ga.labels.claim_date')" :value="$regionalFormatter->fixedDate($claim->claim_date, 'd M Y')" :numeric="true" />
                <x-ui.record-field :label="__('ga.labels.claim_amount')" :numeric="true">
                    <strong>Rp {{ number_format($claim->amount, 0, ',', '.') }}</strong>
                </x-ui.record-field>
                <x-ui.record-field :label="__('ga.receipt.bank_account')">
                    {{ $claimBank['bank_name'] }} - {{ $claimBank['account_number'] }} {{ __('finance.drp_surface.account_holder') }} {{ $claimBank['account_holder_name'] }}
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_invoice.labels.submitted_time')" :value="$regionalFormatter->businessTime($claim->created_at, 'd M Y H:i')" :numeric="true" />
            </x-ui.record-fields>

            @if(isset($qrCode))
                <section class="ui-record-group" aria-labelledby="ga-receipt-qr-heading">
                    <h2 id="ga-receipt-qr-heading" class="ui-record-group__title">{{ __('local_invoice.receipt.qr_alt') }}</h2>
                    <div class="ui-receipt-qr">
                        <div class="ui-receipt-qr__frame">
                            <img src="{{ $qrCode }}" alt="{{ __('local_invoice.receipt.qr_alt') }}" class="ui-receipt-qr__img" width="160" height="160">
                        </div>
                        <p class="ui-receipt-qr__caption">{{ __('local_invoice.receipt.scan_valid') }}</p>
                        <p class="ui-receipt-qr__meta">{{ __('ga.receipt.registered') }}</p>
                    </div>
                </section>
            @endif
        </x-ui.record-columns>

        <x-ui.record-columns :count="1">
            <section class="ui-record-group" aria-labelledby="ga-receipt-notes-heading">
                <h2 id="ga-receipt-notes-heading" class="ui-record-group__title">{{ __('local_invoice.receipt.notes_heading') }}</h2>
                <div class="ui-receipt-notes">
                    <p class="ui-receipt-notes__body">{{ __('ga.receipt.instruction') }}</p>
                </div>
            </section>
        </x-ui.record-columns>
    </x-ui.record-pane>
</x-ui.record-workspace>
@endsection
