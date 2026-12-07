@extends('layouts.app')
@section('title', __('accounting.labels.invoice_register'))
@section('page-title', $title)

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header
        :title="$title"
        :description="__('finance.labels.invoice_filter_help')"
        :eyebrow="__('accounting.review.audience')"
    >
        <x-slot:actions>
            <x-ui.button :href="route('accounting.dashboard')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('common.labels_review.dashboard') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @include('local-invoices.filters', ['gridMode' => true, 'statusLocked' => $statusLocked ?? false])

    @include('local-invoices.table', [
        'portal' => 'accounting',
        'gridTitle' => $title,
        'gridDescription' => trans_choice('local_invoice.list.summary', $invoices->total()),
    ])
</div>
@endsection

@push('scripts')
    @include('local-invoices._grid_filter_script')
@endpush
