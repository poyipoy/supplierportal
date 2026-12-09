@extends('layouts.app')
@section('title', __('ga.dept_head.page_title'))
@section('page-title', __('ga.dept_head.heading'))

@section('content')
<div class="tw:grid tw:gap-3 tw:pb-12">
    <x-ui.grid-page-title :title="__('ga.dept_head.heading')" />

    @if(session('success'))
        <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
    @endif

    @if(session('error'))
        <x-ui.alert tone="error">{{ session('error') }}</x-ui.alert>
    @endif

    {{-- Server-navigated section tabs (links + aria-current, not a WAI-ARIA tablist): only the table region below is swapped. --}}
    <div id="deptHeadApprovalsTabsContainer" class="tw:grid tw:min-w-0 tw:gap-3" data-server-tabs-container>
        <div class="tw:flex tw:max-w-full">
            <nav aria-label="{{ __('ga.dept_head.tabs.aria_label') }}" class="tw:flex tw:w-full tw:flex-wrap tw:items-center tw:gap-1.5 tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface-container tw:p-1.5 tw:sm:inline-flex tw:sm:w-auto" data-server-tabs-nav>
                @include('dept-head.approvals._tabs')
            </nav>
        </div>

        <div id="deptHeadApprovalsTabsContent" class="tw:grid tw:min-w-0 tw:max-w-full tw:gap-3" data-server-tabs-content>
            @include('dept-head.approvals._content')
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        const containerSelector = '#deptHeadApprovalsTabsContainer';
        // Queue counts change when claimants submit or approvers decide, so keep cached fragments short-lived.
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
