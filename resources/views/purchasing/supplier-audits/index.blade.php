@extends('layouts.app')
@section('title', __('supplier_audit.title'))
@section('page-title', __('supplier_audit.title'))

@section('content')
<div id="supplierAuditQueueContainer" class="tw:grid tw:gap-3" data-server-tabs-container>
    <x-ui.grid-page-title :title="__('supplier_audit.title')" />

    {{-- U6: antrean kerja. Isi nav dirender server (lihat _queue_nav) dan ikut dikirim di setiap fragmen server tabs. --}}
    <x-ui.server-tab-nav :label="__('supplier_audit.queues.label')">
        @include('purchasing.supplier-audits._queue_nav')
    </x-ui.server-tab-nav>

    <div id="supplierAuditQueueContent" data-server-tabs-content>
        @include('purchasing.supplier-audits._queue_content')
    </div>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        // Hitungan antrean bisa berubah oleh Purchasing/supplier lain, jadi fragmen disimpan singkat saja.
        const options = { cacheTtlMs: 30000 };
        if (typeof AdasiServerTabs !== 'undefined') {
            AdasiServerTabs.init('#supplierAuditQueueContainer', options);
        } else {
            document.addEventListener('DOMContentLoaded', function () {
                if (typeof AdasiServerTabs !== 'undefined') {
                    AdasiServerTabs.init('#supplierAuditQueueContainer', options);
                }
            });
        }
    })();
</script>
@endpush
