@extends('layouts.app')
@section('title', __('ga.ga_approval.page_title'))
@section('page-title', __('ga.ga_approval.heading'))

@section('content')
<div class="tw:grid tw:gap-6 tw:pb-12">
    <x-ui.page-header
        :title="__('ga.ga_approval.heading')"
        :description="__('ga.ga_approval.description')"
        :eyebrow="__('ga.ga_approval.eyebrow')"
    />

    @if(session('success'))
        <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
    @endif

    @if(session('error'))
        <x-ui.alert tone="error">{{ session('error') }}</x-ui.alert>
    @endif

    {{-- Server-navigated section tabs (links + aria-current, not a WAI-ARIA tablist): only the table region below is swapped. --}}
    <div id="gaApprovalsTabsContainer" class="tw:grid tw:min-w-0 tw:gap-6" data-server-tabs-container>
        <div class="tw:flex tw:max-w-full">
            <nav aria-label="{{ __('ga.ga_approval.tabs.aria_label') }}" class="tw:flex tw:w-full tw:flex-wrap tw:items-center tw:gap-1.5 tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface-container tw:p-1.5 tw:sm:inline-flex tw:sm:w-auto" data-server-tabs-nav>
                @include('ga.approvals._tabs')
            </nav>
        </div>

        <div id="gaApprovalsTabsContent" class="tw:grid tw:min-w-0 tw:max-w-full tw:gap-6" data-server-tabs-content>
            @include('ga.approvals._content')
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        const containerSelector = '#gaApprovalsTabsContainer';
        // Queue counts change when claimants submit or GA decides, so keep cached fragments short-lived.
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
