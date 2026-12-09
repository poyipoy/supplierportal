@extends('layouts.app')
@section('title', __('local_invoice.list.page_title'))
@section('page-title', __('local_invoice.list.title'))

@section('content')
<div class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:gap-3 tw:min-w-0">
    <x-ui.grid-page-title :title="__('local_invoice.list.all')">
        <x-slot:status>
            @include('local-supplier.supplier-audits._invoice-block-banner', ['supplierAuditBlockMessageId' => 'supplierAuditInvoiceBlockMessage'])
        </x-slot:status>
    </x-ui.grid-page-title>

    @include('local-invoices.table', [
        'portal' => 'local-supplier',
        'gridTitle' => __('local_invoice.list.mine'),
        'gridCommandBar' => true,
        'gridSearchable' => true,
        'gridInitialSearch' => $initialSearch ?? '',
        'gridInitialFilters' => $initialFilters ?? [],
        'gridScopeChips' => $scopeChips ?? [],
        'gridCreate' => [
            'href' => route('local-supplier.invoices.create'),
            'label' => __('local_invoice.actions.new_invoice_command'),
            'disabled' => (bool) ($supplierAuditInvoiceBlock ?? null),
            'tooltip' => __('supplier_audit.invoice_block.short'),
            // Persistent reason for AT (the tooltip only describes while shown).
            'describedby' => 'supplierAuditInvoiceBlockMessage',
        ],
        'gridReferences' => [
            ['icon' => 'arrow-left', 'href' => route('local-supplier.dashboard'), 'label' => __('common.labels_review.dashboard')],
        ],
        'gridHelp' => __('local_invoice.list.description'),
    ])
</div>
@endsection
