@extends('layouts.app')
@section('title', __('finance.closure.master_invoice_title'))
@section('page-title', __('common.final_review.master_reporting'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('common.final_review.master_reporting')" />

    <div id="masterInvoicesContainer" class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:gap-3 tw:min-w-0" data-server-tabs-container>
        {{-- Filter Quick Tabs: All, Unpaid, Paid --}}
        <x-ui.server-tab-nav :label="__('common.final_review.master_reporting')">
            @include('finance.master-invoices._status_nav')
        </x-ui.server-tab-nav>

        <div id="masterInvoicesContent" class="tw:grid tw:min-w-0 tw:max-w-full tw:gap-3" data-server-tabs-content>
            @include('finance.master-invoices._content')
        </div>
    </div>
</div>
@endsection

@push('scripts')
@include('local-invoices._grid_filter_script')
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (window.AdasiServerTabs) {
        window.AdasiServerTabs.init('#masterInvoicesContainer', {
            cacheTtlMs: 30000,
            onUpdated: function () {
                const root = document.getElementById('masterInvoicesContent') || document;
                window.bootLocalInvoiceFilterBar?.(root);
            },
        });
    }
});
</script>
@endpush
