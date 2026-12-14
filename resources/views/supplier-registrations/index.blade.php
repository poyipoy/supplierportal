@extends('layouts.app')
@section('title', __('local_procurement.registration.list_title'))
@section('page-title', __('local_procurement.registration.list_heading'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('navigation.quick.registrations')" />

    @if (session('success'))
        <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
    @endif

    @if (session('error'))
        <x-ui.alert tone="error">{{ session('error') }}</x-ui.alert>
    @endif

    <div id="supplierRegistrationContainer" class="tw:grid tw:min-w-0 tw:gap-3" data-server-tabs-container>
        {{-- STATUS FILTER TABS: isi dirender server (_status_nav) dan ikut dikirim di setiap fragmen server tabs. --}}
        <x-ui.server-tab-nav :label="__('local_procurement.registration.nav_aria')">
            @include('supplier-registrations._status_nav')
        </x-ui.server-tab-nav>

        <div id="supplierRegistrationContent" class="tw:grid tw:min-w-0 tw:max-w-full tw:gap-3" data-server-tabs-content>
            @include('supplier-registrations._attempts_content')
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        // Hitungan status bisa berubah oleh reviewer lain, jadi fragmen disimpan singkat saja.
        const options = { cacheTtlMs: 30000 };
        if (typeof AdasiServerTabs !== 'undefined') {
            AdasiServerTabs.init('#supplierRegistrationContainer', options);
        } else {
            document.addEventListener('DOMContentLoaded', function () {
                if (typeof AdasiServerTabs !== 'undefined') {
                    AdasiServerTabs.init('#supplierRegistrationContainer', options);
                }
            });
        }
    })();
</script>
@endpush
