@extends('layouts.app')

@section('title', __('supplier_contact.directory.title'))
@section('page-title', __('supplier_contact.directory.title'))

@section('content')
<div id="importSupplierQueueContainer" class="tw:grid tw:gap-3" data-server-tabs-container>
    <x-ui.grid-page-title :title="__('supplier_contact.directory.title')" />

    <x-ui.server-tab-nav :label="__('supplier_contact.directory.filter_label')" layout="scroll">
        @include('purchasing.import-suppliers._queue_nav')
    </x-ui.server-tab-nav>

    <div id="importSupplierQueueContent" data-server-tabs-content>
        @include('purchasing.import-suppliers._queue_content')
    </div>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        // Counts change when suppliers submit or another reviewer decides, so cached fragments stay short-lived.
        const options = { cacheTtlMs: 30000 };
        const start = () => AdasiServerTabs.init('#importSupplierQueueContainer', options);
        if (typeof AdasiServerTabs !== 'undefined') {
            start();
        } else {
            document.addEventListener('DOMContentLoaded', function () {
                if (typeof AdasiServerTabs !== 'undefined') {
                    start();
                }
            });
        }
    })();
</script>
@endpush
