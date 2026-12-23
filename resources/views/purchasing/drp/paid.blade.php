@extends('layouts.app')
@section('title', __('finance.closure.paid_title', ['audience' => 'Purchasing']))
@section('page-title', __('finance.drp.paid_monitoring'))

@section('content')
<div id="purchasingDrpPaidContainer" class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:gap-3 tw:w-full tw:min-w-0 tw:max-w-full" data-server-tabs-container>
    <x-ui.grid-page-title :title="__('finance.drp.paid_monitoring')" />

    <x-ui.server-tab-nav :label="__('finance.drp_surface.settlement_tabs')">
        @include('finance.drp._paid_status_nav', ['paidRoute' => 'purchasing.drp.paid.index'])
    </x-ui.server-tab-nav>

    <div id="purchasingDrpPaidTableContent" class="tw:grid tw:min-w-0 tw:max-w-full" data-server-tabs-content>
        @include('purchasing.drp._paid_table_content')
    </div>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (typeof AdasiServerTabs !== 'undefined') {
        AdasiServerTabs.init('#purchasingDrpPaidContainer', { cacheTtlMs: 30000 });
    }
});
</script>
@endpush
