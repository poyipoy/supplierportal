@extends('layouts.app')
@section('title', __('payment_voucher.page_title'))
@section('page-title', __('payment_voucher.title'))

@section('content')
<div class="tw:grid tw:gap-3 tw:pb-12">
    <x-ui.grid-page-title :title="__('payment_voucher.list.heading')" />

    @if(isset($errors) && $errors->any())
        <x-ui.alert tone="error">
            {{ $errors->first() }}
        </x-ui.alert>
    @endif

    @if(isset($drafts) && $drafts->isNotEmpty())
        <x-ui.card :title="__('ga.drafts.title')" padding="sm">
            <ul class="tw:m-0 tw:p-0 tw:list-none tw:grid tw:gap-2 tw:text-ui-xs">
                @foreach($drafts as $draftItem)
                    <li class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:py-1.5 tw:border-b tw:border-outline-variant">
                        <span class="tw:text-on-surface">
                            <strong>{{ $draftItem->summary ?: __('ga.drafts.untitled') }}</strong>
                            <span class="tw:text-on-surface-variant"> · {{ __('ga.drafts.last_updated') }} {{ $regionalFormatter->timestamp($draftItem->updated_at) }}</span>
                        </span>
                        <x-ui.button :href="route($routePrefix.'.drafts.edit', $draftItem)" variant="outline" size="sm">{{ __('ga.drafts.continue') }}</x-ui.button>
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    @endif

    {{-- Server-navigated section tabs (links + aria-current, not a WAI-ARIA tablist): only the region below is swapped. --}}
    <div id="paymentVoucherTabsContainer" class="tw:grid tw:min-w-0 tw:gap-3" data-server-tabs-container>
        <div class="tw:flex tw:max-w-full">
            <nav aria-label="{{ __('payment_voucher.tabs.aria_label') }}" class="tw:flex tw:w-full tw:flex-wrap tw:items-center tw:gap-1.5 tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface-container tw:p-1.5 tw:sm:inline-flex tw:sm:w-auto" data-server-tabs-nav>
                @include('payment-vouchers._tabs')
            </nav>
        </div>

        <div id="paymentVoucherTabsContent" class="tw:grid tw:min-w-0 tw:max-w-full tw:gap-3" data-server-tabs-content>
            @include('payment-vouchers._content')
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        const containerSelector = '#paymentVoucherTabsContainer';
        // Claim counts change when employees submit or Finance verifies, so cached fragments stay short-lived.
        const options = { cacheTtlMs: 30000 };

        const start = function () {
            if (typeof AdasiServerTabs === 'undefined') {
                return;
            }
            AdasiServerTabs.init(containerSelector, options);
        };

        if (typeof AdasiServerTabs !== 'undefined') {
            start();
        } else {
            document.addEventListener('DOMContentLoaded', start, { once: true });
        }
    })();
</script>
@endpush
