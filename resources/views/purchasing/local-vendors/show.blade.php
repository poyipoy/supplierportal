@extends('layouts.app')
@section('title', __('purchasing.closure.vendor_title', ['name' => $vendor->supplier?->company_name ?: $vendor->name]))
@section('page-title', __('local_procurement.labels.vendor_detail'))

@section('content')
@php
    $sup = $vendor->supplier;
    $purchasingVendorBanksLocal = \App\Support\Grid\FinanceDetailLocalGrids::vendorBankAccounts($sup?->bankAccounts ?? [], $regionalFormatter, includeVerifiedAt: false, vendor: $vendor ?? null, detailRouteName: 'purchasing.local-vendors.bank-accounts.show', request: request());
    $vendorDocumentsLocal = \App\Support\Grid\MasterRecordLocalGrids::supplierDocuments(
        $sup?->masterDocuments ?? [],
        $regionalFormatter,
        static fn ($md): string => \App\Support\PortalPath::routePath('supplier-master-documents.show', $md),
    );
    $bottomTabs = [
        ['id' => 'purchasing-vendor-banks', 'label' => __('local_invoice.labels.bank_accounts'), 'icon' => 'landmark', 'count' => $purchasingVendorBanksLocal['total']],
        ['id' => 'purchasing-vendor-documents', 'label' => __('local_invoice.labels.legal_master'), 'icon' => 'file-text', 'count' => $vendorDocumentsLocal['total']],
        ['id' => 'purchasing-vendor-scorecard', 'label' => __('scorecard.title'), 'icon' => 'gauge'],
    ];
    // Pending requests are reviewed here as well as on the list; the tab only exists while one waits.
    $vendorReviews = \App\Support\VendorChangeReview::pendingFor($vendor, 'purchasing.local-vendors.change-requests.approve', 'purchasing.local-vendors.change-requests.reject', request());
    if ($vendorReviews !== []) {
        array_unshift($bottomTabs, ['id' => 'purchasing-vendor-review', 'label' => __('local_procurement.vendor_review.pending_tab'), 'icon' => 'clipboard-check', 'count' => count($vendorReviews), 'tone' => 'warning']);
    }
    $bottomActive = $vendorReviews !== [] ? 'purchasing-vendor-review' : 'purchasing-vendor-banks';
@endphp

<x-ui.record-workspace
    id="purchasing-vendor-ws"
    storage-key="purchasing.local-vendor"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="purchasing-local-vendor-menu"
            :title="$vendor->supplier?->company_name ?: $vendor->name"
            :description="__('common.closure.email_tax', ['email' => $vendor->email, 'tax' => $vendor->supplier?->npwp ?? '—'])"
            :eyebrow="__('finance.copy_review.purchasing')"
            :record-nav="$recordNav ?? null"
        >
            <x-slot:actions>
                <x-ui.button :href="route('purchasing.local-vendors.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('local_invoice.form.back_list') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    <x-ui.record-columns :count="3">
        <x-ui.record-fields :title="__('local_invoice.labels.company_profile')">
            <x-ui.record-field :label="__('local_procurement.vendor_ui.company')" :value="$sup?->company_name ?: $vendor->name" />
            <x-ui.record-field :label="__('local_invoice.labels.vendor_category')" :value="match($sup?->vendor_category ?? 'Barang') { 'Barang' => __('local_procurement.vendor_ui.goods'), 'Jasa' => __('local_procurement.vendor_ui.services'), 'Lainnya' => __('local_procurement.vendor_ui.other'), default => $sup?->vendor_category }" />
            <x-ui.record-field :label="__('local_invoice.labels.company_phone')" :value="$sup?->phone ?? '—'" :numeric="true" />
            <x-ui.record-field :label="__('local_invoice.labels.company_address')" :value="$sup?->address ?? '—'" :wide="true" />
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_control')">
            <x-ui.record-field :label="__('local_invoice.labels.tax_status')">
                <x-ui.status-chip :tone="$sup?->is_pkp ? 'success' : 'neutral'">{{ $sup?->is_pkp ? 'PKP' : 'Non-PKP' }}</x-ui.status-chip>
            </x-ui.record-field>
            <x-ui.record-field label="NPWP" :value="$sup?->npwp ?? '—'" :numeric="true" />
            <x-ui.record-field :label="__('local_invoice.detail.payment_term')" :value="trans_choice('local_invoice.table.term_days', $sup?->payment_term_days ?? 30)" :numeric="true" />
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('local_procurement.vendor_ui.pic_name')">
            <x-ui.record-field :label="__('local_procurement.vendor_ui.pic_name')" :value="$sup?->pic_name ?? '—'" />
            <x-ui.record-field :label="__('local_invoice.labels.pic_email')" :value="$sup?->pic_email ?? '—'" />
            <x-ui.record-field :label="__('local_procurement.vendor_ui.pic_phone')" :value="$sup?->pic_phone ?? '—'" :numeric="true" />
        </x-ui.record-fields>
    </x-ui.record-columns>

    <x-slot:bottom>
        {{-- Bank accounts history --}}
        @if($vendorReviews !== [])
            <x-ui.record-pane id="purchasing-vendor-review" :active="$bottomActive === 'purchasing-vendor-review'">
                @include('partials.vendor-change-review', ['reviews' => $vendorReviews, 'idPrefix' => 'purchasing-vendor'])
            </x-ui.record-pane>
        @endif

        <x-ui.record-pane id="purchasing-vendor-banks" :active="$bottomActive === 'purchasing-vendor-banks'" :fill="$purchasingVendorBanksLocal['total'] > 0">
            @if($purchasingVendorBanksLocal['total'] === 0)
                <x-ui.empty-state icon="landmark" :title="__('local_invoice.empty.bank')" />
            @else
                <x-ui.ag-grid
                    id="purchasingVendorBankAccountsGrid"
                    variant="detail"
                    mode="local"
                    drill-action="detail"
                    height="var(--ui-record-grid-height, 24rem)"
                    :columns="$purchasingVendorBanksLocal['columns']"
                    :initial-rows="$purchasingVendorBanksLocal['rows']"
                    :local-total="$purchasingVendorBanksLocal['total']"
                    :local-truncated="$purchasingVendorBanksLocal['truncated']"
                    :aria-label="__('local_invoice.labels.bank_accounts')"
                />
            @endif
        </x-ui.record-pane>

        {{-- Supplier master (legal) documents --}}
        <x-ui.record-pane id="purchasing-vendor-documents" :fill="$vendorDocumentsLocal['total'] > 0">
            @if($vendorDocumentsLocal['total'] === 0)
                <x-ui.empty-state icon="file-text" :title="__('local_invoice.empty.legal')" />
            @else
                <x-ui.ag-grid
                    id="purchasingVendorDocumentsGrid"
                    variant="detail"
                    mode="local"
                    drill-action="detail"
                    height="var(--ui-record-grid-height, 24rem)"
                    :columns="$vendorDocumentsLocal['columns']"
                    :initial-rows="$vendorDocumentsLocal['rows']"
                    :local-total="$vendorDocumentsLocal['total']"
                    :local-truncated="$vendorDocumentsLocal['truncated']"
                    :aria-label="__('local_invoice.labels.legal_master')"
                />
            @endif
        </x-ui.record-pane>

        {{-- Supplier scorecard (Local scope) --}}
        <x-ui.record-pane id="purchasing-vendor-scorecard">
            <x-ui.supplier-scorecard :supplier="$vendor" scope="local" />
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>

@if($vendorReviews !== [])
    @include('partials.vendor-change-review-dialogs', ['reviews' => $vendorReviews, 'idPrefix' => 'purchasing-vendor'])
@endif
@endsection
