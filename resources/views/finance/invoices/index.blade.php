@extends('layouts.app')
@section('title', __('finance.closure.invoice_register_title'))
@section('page-title', $title ?? __('local_invoice.list.title'))

@section('content')
<div class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:gap-3 tw:min-w-0">
    <x-ui.grid-page-title :title="$title ?? __('local_invoice.list.title')" />

    {{-- Filter bar kept: `overdue` has no QBE column or chip yet (Wave E allowlist candidate). --}}
    @include('local-invoices.filters', ['gridMode' => true])

    @include('local-invoices.table', [
        'invoices' => $invoices,
        'portal' => 'finance',
        'gridTitle' => $title ?? __('local_invoice.list.title'),
        'gridCommandBar' => true,
        'gridReferences' => [
            ['icon' => 'layout-dashboard', 'href' => route('finance.dashboard'), 'label' => __('common.labels_review.dashboard')],
            ['icon' => 'wallet', 'href' => route('finance.drp.supplier'), 'label' => __('finance.copy_review.manage_drp')],
        ],
        'gridHelp' => __('finance.labels.invoice_list_help'),
    ])
</div>
@endsection

@push('scripts')
    @include('local-invoices._grid_filter_script')
@endpush
