@extends('layouts.app')
@section('title', __('local_invoice.receipt.page_title', ['number' => $invoice->receipt->receipt_number]))
@section('page-title', __('local_invoice.labels.invoice_receipt'))
@section('content')
@php
    $user = auth()->user();
    $resolvedDetailUrl = $detailUrl ?? (function() use ($invoice, $user) {
        if (request()->routeIs('purchasing.*') || ($user && $user->isPurchasing())) {
            return route('purchasing.local-invoices.show', $invoice);
        }
        if (request()->routeIs('accounting.*') || ($user && $user->role === 'accounting')) {
            return route('accounting.invoices.show', $invoice);
        }
        if (request()->routeIs('finance.*') || ($user && ($user->isFinance() || $user->isAdmin()))) {
            return route('finance.invoices.show', $invoice);
        }
        return route('local-supplier.invoices.show', $invoice);
    })();

    $resolvedIndexUrl = $indexUrl ?? (function() use ($user) {
        if (request()->routeIs('purchasing.*') || ($user && $user->isPurchasing())) {
            return route('purchasing.local-vendors.index');
        }
        if (request()->routeIs('accounting.*') || ($user && $user->role === 'accounting')) {
            return route('accounting.invoices.index');
        }
        if (request()->routeIs('finance.*') || ($user && ($user->isFinance() || $user->isAdmin()))) {
            return route('finance.invoices.index');
        }
        return route('local-supplier.invoices.index');
    })();

    $resolvedIndexLabel = $indexLabel ?? ($user?->isPurchasing() ? __('local_procurement.labels.vendor_register') : __('local_invoice.list.title'));
    $receiptTabs = [['id' => 'invoice-receipt-general', 'label' => __('local_invoice.labels.receipt')]];
@endphp

<x-ui.record-workspace
    id="invoice-receipt-ws"
    storage-key="local.invoice.receipt"
    variant="single"
    :top-tabs="$receiptTabs"
    top-active="invoice-receipt-general"
    class="local-invoice-receipt"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="invoice-receipt-menu"
            :title="__('local_invoice.labels.submission_receipt')"
            :description="$invoice->receipt->receipt_number"
            :breadcrumbs="[
                ['label' => $resolvedIndexLabel, 'url' => $resolvedIndexUrl],
                ['label' => $invoice->invoice_number, 'url' => $resolvedDetailUrl],
                ['label' => __('local_invoice.labels.receipt')],
            ]"
        >
            <x-slot:status>
                <x-ui.status-chip tone="info" size="sm">{{ __('local_invoice.receipt.registered') }}</x-ui.status-chip>
            </x-slot:status>
            <x-slot:references>
                <x-ui.grid-command-item :href="$resolvedDetailUrl" icon="file-text">{{ __('local_invoice.actions.view_detail') }}</x-ui.grid-command-item>
                <x-ui.grid-command-item :href="$resolvedIndexUrl" icon="list">{{ $resolvedIndexLabel }}</x-ui.grid-command-item>
            </x-slot:references>
            <x-slot:actions>
                <x-ui.button :href="$resolvedDetailUrl" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('local_invoice.actions.view_detail') }}</span>
                </x-ui.button>
                @if(! empty($pdfUrl))
                    <x-ui.button :href="$pdfUrl" variant="outline" size="sm" data-download-pdf data-no-loader>
                        <x-ui.icon name="download" size="sm" />
                        <span>{{ __('local_invoice.actions.download') }}</span>
                    </x-ui.button>
                    <x-ui.button :href="$pdfUrl" variant="primary" size="sm" data-pdf-preview>
                        <x-ui.icon name="printer" size="sm" />
                        <span>{{ __('local_invoice.actions.print_receipt') }}</span>
                    </x-ui.button>
                @else
                    <x-ui.button type="button" variant="primary" size="sm" data-print-receipt>
                        <x-ui.icon name="printer" size="sm" />
                        <span>{{ __('local_invoice.actions.print_receipt') }}</span>
                    </x-ui.button>
                @endif
            </x-slot:actions>
        </x-ui.page-header>

        <aside class="ui-record-line-context" aria-label="{{ __('local_invoice.receipt.context_label') }}">
            <span class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('local_invoice.receipt.number') }}:</span>
                <span class="ui-record-line-context__value ui-tabular-nums"><strong class="tw:text-primary-text">{{ $invoice->receipt->receipt_number }}</strong></span>
            </span>
            <span class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('local_invoice.receipt.submission_number') }}:</span>
                <span class="ui-record-line-context__value ui-tabular-nums">{{ $invoice->submission_number }}</span>
            </span>
            <span class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('local_invoice.receipt.entity_label') }}:</span>
                <span class="ui-record-line-context__value">{{ __('local_invoice.receipt.company_title') }}</span>
            </span>
        </aside>

        @if(session('success'))
            <x-ui.alert tone="success" :band="true" class="ui-receipt-status-alert" :title="__('local_invoice.receipt.recorded')">
                {{ session('success') }}
            </x-ui.alert>
        @endif
    </x-slot:header>

    <x-ui.record-pane id="invoice-receipt-general" :active="true">
        <x-ui.record-columns :count="2" class="ui-record-columns--receipt">
            <x-ui.record-fields :title="__('local_invoice.receipt.details_heading')">
                <x-ui.record-field :label="__('local_invoice.receipt.number')" :numeric="true">
                    <strong class="tw:text-primary-text">{{ $invoice->receipt->receipt_number }}</strong>
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_invoice.receipt.submission_number')" :value="$invoice->submission_number" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.receipt.invoice_number')" :value="$invoice->invoice_number" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.receipt.po_number')" :value="$invoice->po_number ?? '-'" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.receipt.supplier_name')" :value="$invoice->supplier->supplier?->company_name ?: $invoice->supplier->name" />
                <x-ui.record-field :label="__('local_invoice.receipt.invoice_ppn')" :numeric="true">
                    <strong>Rp {{ number_format($invoice->invoice_amount, 0, ',', '.') }}</strong>
                    <span class="tw:font-normal tw:text-on-surface-variant">(PPN: Rp {{ number_format($invoice->tax_amount, 0, ',', '.') }})</span>
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_invoice.labels.submitted_time')" :numeric="true">
                    @bizdt($invoice->submitted_at ?? $invoice->created_at)
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_invoice.labels.revision')" :value="$invoice->revision_number ?? 0" :numeric="true" />
            </x-ui.record-fields>

            @if(isset($qrCode))
                <section class="ui-record-group" aria-labelledby="invoice-receipt-qr-heading">
                    <h2 id="invoice-receipt-qr-heading" class="ui-record-group__title">{{ __('local_invoice.receipt.qr_alt') }}</h2>
                    <div class="ui-receipt-qr">
                        <div class="ui-receipt-qr__frame">
                            <img src="{{ $qrCode }}" alt="{{ __('local_invoice.receipt.qr_alt') }}" class="ui-receipt-qr__img" width="160" height="160">
                        </div>
                        <p class="ui-receipt-qr__caption">{{ __('local_invoice.receipt.scan_valid') }}</p>
                        <p class="ui-receipt-qr__meta">{{ __('local_invoice.receipt.registered') }}</p>
                    </div>
                </section>
            @endif
        </x-ui.record-columns>

        <x-ui.record-columns :count="1">
            <section class="ui-record-group" aria-labelledby="invoice-receipt-notes-heading">
                <h2 id="invoice-receipt-notes-heading" class="ui-record-group__title">{{ __('local_invoice.receipt.notes_heading') }}</h2>
                <div class="ui-receipt-notes">
                    <p class="ui-receipt-notes__body">{{ __('local_invoice.receipt.instruction') }}</p>
                </div>
            </section>
        </x-ui.record-columns>
    </x-ui.record-pane>
</x-ui.record-workspace>

@include('local-invoices.scripts')
@endsection
