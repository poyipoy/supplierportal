@extends('layouts.app')
@section('title', __('finance.closure.paid_title', ['audience' => 'Finance AP']))
@section('page-title', __('finance.drp.paid_monitor_title'))

@section('content')
<div id="drpPaidContainer" class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:gap-3 tw:w-full tw:min-w-0 tw:max-w-full" data-server-tabs-container>
    <x-ui.grid-page-title :title="__('finance.drp.paid_title')">
        @if(($openOverpaymentsCount ?? 0) > 0)
            <x-slot:status>
                <x-ui.alert tone="warning" data-overpayment-alert>
                    {{ trans_choice('finance.drp_surface.open_overpayments_alert', $openOverpaymentsCount, ['count' => $openOverpaymentsCount]) }}
                    <a href="{{ route('finance.drp.paid.index', ['tab' => 'all', 'overpayment_status' => 'open']) }}" class="ui-focus-ring tw:font-semibold tw:text-current tw:underline tw:underline-offset-2">{{ __('finance.drp_surface.review_open_overpayments') }}</a>
                </x-ui.alert>
            </x-slot:status>
        @endif
    </x-ui.grid-page-title>

    <div class="tw:flex tw:max-w-full">
        <nav aria-label="{{ __('finance.drp_surface.settlement_tabs') }}" class="tw:flex tw:w-full tw:flex-wrap tw:items-center tw:gap-1.5 tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface-container tw:p-1.5 tw:sm:inline-flex tw:sm:w-auto" data-server-tabs-nav>
            @include('finance.drp._paid_status_nav', ['paidRoute' => 'finance.drp.paid.index'])
        </nav>
    </div>

    <div id="drpPaidTableContent" class="tw:grid tw:min-w-0 tw:max-w-full" data-server-tabs-content>
        @include('finance.drp._paid_table_content')
    </div>

    {{-- Modal Konfirmasi Bayar Batch (SSR initial page modals + lazy host for later pages) --}}
    <div id="drpPaidDynamicModals">
        @foreach($batches as $batch)
            @if(in_array($batch->status, [\App\Models\PaymentBatch::STATUS_FINALIZED, \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID]) && ! $batch->hasUnvoucheredSupplierItems())
                @include('finance.drp._mark_paid_modal', ['batch' => $batch])
            @endif
        @endforeach
    </div>
</div>
@endsection

@push('scripts')
<script>
(() => {
    const bootDrpPaid = () => {
        const container = document.getElementById('drpPaidContainer');
        if (container && !container.dataset.drpPaidActionBound) {
            container.dataset.drpPaidActionBound = '1';
            container.addEventListener('adasi:ag-grid:action', (event) => {
                if (event.detail?.action?.key !== 'mark_paid') return;
                event.preventDefault();
                const rowData = event.detail?.rowData || {};
                const modalUrl = rowData.meta?.mark_paid_modal_url || null;
                const modalId = rowData.id ? `markPaidModal-${rowData.id}` : null;
                window.AdasiAgBulk?.openDynamicMarkPaidModal?.({
                    modalId,
                    modalUrl,
                    hostEl: document.getElementById('drpPaidDynamicModals'),
                    triggerEl: event.detail?.buttonEl || null,
                });
            });
        }

        if (typeof AdasiServerTabs !== 'undefined') {
            // Counts move as batches are paid elsewhere, so cached fragments stay short-lived.
            AdasiServerTabs.init('#drpPaidContainer', { cacheTtlMs: 30000 });
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootDrpPaid, { once: true });
    } else {
        bootDrpPaid();
    }
})();
</script>
@endpush
