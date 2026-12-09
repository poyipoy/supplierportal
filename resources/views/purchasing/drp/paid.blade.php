@extends('layouts.app')
@section('title', __('finance.closure.paid_title', ['audience' => 'Purchasing']))
@section('page-title', __('finance.drp.paid_monitoring'))

@section('content')
<div id="purchasingDrpPaidContainer" class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:gap-3 tw:w-full tw:min-w-0 tw:max-w-full" data-server-tabs-container>
    <x-ui.grid-page-title :title="__('finance.drp.paid_monitoring')">
        @if(($openOverpaymentsCount ?? 0) > 0)
            <x-slot:status>
                <x-ui.alert tone="warning" data-overpayment-alert>
                    {{ trans_choice('finance.drp_surface.open_overpayments_alert', $openOverpaymentsCount, ['count' => $openOverpaymentsCount]) }}
                    <a href="{{ route('purchasing.drp.paid.index', ['tab' => 'all', 'overpayment_status' => 'open']) }}" class="ui-focus-ring tw:font-semibold tw:text-current tw:underline tw:underline-offset-2">{{ __('finance.drp_surface.review_open_overpayments') }}</a>
                </x-ui.alert>
            </x-slot:status>
        @endif
    </x-ui.grid-page-title>

    <div class="tw:flex tw:max-w-full">
        <nav aria-label="{{ __('finance.drp_surface.settlement_tabs') }}" class="tw:flex tw:w-full tw:flex-wrap tw:items-center tw:gap-1.5 tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface-container tw:p-1.5 tw:sm:inline-flex tw:sm:w-auto" data-server-tabs-nav>
            @include('finance.drp._paid_status_nav', ['paidRoute' => 'purchasing.drp.paid.index'])
        </nav>
    </div>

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
