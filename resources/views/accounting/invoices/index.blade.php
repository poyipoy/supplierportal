@extends('layouts.app')
@section('title', __('accounting.labels.invoice_register'))
@section('page-title', $title)

@section('content')
<div class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:gap-3 tw:min-w-0">
    <x-ui.grid-page-title :title="$title" />

    {{-- Filter bar kept: `overdue`/`history` have no QBE column or chip yet (Wave E allowlist candidate). --}}
    @include('local-invoices.filters', ['gridMode' => true, 'statusLocked' => $statusLocked ?? false])

    @include('local-invoices.table', [
        'portal' => 'accounting',
        'gridTitle' => $title,
        'gridCommandBar' => true,
        'gridReferences' => [
            ['icon' => 'layout-dashboard', 'href' => route('accounting.dashboard'), 'label' => __('common.labels_review.dashboard')],
        ],
        'gridHelp' => __('finance.labels.invoice_filter_help'),
    ])
</div>
@endsection

@push('scripts')
    @include('local-invoices._grid_filter_script')
@endpush
