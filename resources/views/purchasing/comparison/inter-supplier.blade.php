@extends('layouts.app')
@section('title', __('purchasing.copy.inter_supplier_comparison_adasi_portal'))
@section('page-title', __('purchasing.copy.price_comparison'))

@section('content')
<div id="purchasingComparisonContainer" class="tw:grid tw:gap-6 tw:min-w-0 tw:max-w-full" data-server-tabs-container data-server-tabs-prefetch="false">
{{-- Flush: the toolbar + view tabs render inside the fragment (x-purchasing.comparison-toolbar). --}}
@unless(\App\Support\Ui\Surface::flush())
    <x-ui.page-header
        :title="__('purchasing.copy.price_comparison')"
        :description="__('purchasing.copy.compare_supplier_offers_for_a_pr_inspect_historical_movement_and_benchmark_current_prices')"
        :eyebrow="__('purchasing.copy.purchasing')"
    />
    <x-purchasing.comparison-tabs active="inter-supplier" />
@endunless

    <div id="purchasingComparisonContent" class="tw:min-w-0 tw:max-w-full" data-server-tabs-content>
        @include('purchasing.comparison._inter_supplier_content')
    </div>
</div>
@endsection

{{-- Zoom (Browse) dialog for the comparison tabs; server-tab fragments cannot push to the stack. --}}
@pushOnce('scripts', 'adasi-lookup-modal')
    <x-ui.lookup-modal />
@endPushOnce

@push('scripts')
@include('purchasing.comparison._chartjs_loader')
@include('purchasing.comparison._scripts')
<script>
if (typeof AdasiServerTabs !== 'undefined') {
    AdasiServerTabs.init('#purchasingComparisonContainer', { prefetch: false });
} else {
    document.addEventListener('DOMContentLoaded', function() {
        if (typeof AdasiServerTabs !== 'undefined') {
            AdasiServerTabs.init('#purchasingComparisonContainer', { prefetch: false });
        }
    });
}
</script>
@endpush
