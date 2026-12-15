@extends('layouts.app')
@section('title', __('local_procurement.vendor_ui.detail_title', ['company' => $vendor->supplier?->company_name ?: $vendor->name]).' - '.__('finance.labels.finance_ap'))
@section('page-title', __('local_procurement.labels.vendor_master_detail'))

@section('content')
@php
    $sup = $vendor->supplier;
    $financeVendorBanksLocal = \App\Support\Grid\FinanceDetailLocalGrids::vendorBankAccounts($sup?->bankAccounts ?? [], $regionalFormatter, includeVerifiedAt: true, vendor: $vendor ?? null, detailRouteName: 'finance.vendor-master.bank-accounts.show', request: request());
    $vendorDocumentsLocal = \App\Support\Grid\MasterRecordLocalGrids::supplierDocuments(
        $sup?->masterDocuments ?? [],
        $regionalFormatter,
        static fn ($md): string => \App\Support\PortalPath::routePath('supplier-master-documents.show', $md),
    );
    $vendorChangesLocal = \App\Support\Grid\MasterRecordLocalGrids::vendorChangeRequests($sup?->changeRequests ?? [], $regionalFormatter);
    $bottomTabs = [
        ['id' => 'finance-vendor-banks', 'label' => __('local_invoice.labels.bank_history'), 'icon' => 'landmark', 'count' => $financeVendorBanksLocal['total']],
        ['id' => 'finance-vendor-documents', 'label' => __('local_invoice.labels.legal_master'), 'icon' => 'file-text', 'count' => $vendorDocumentsLocal['total']],
        ['id' => 'finance-vendor-changes', 'label' => __('local_invoice.labels.change_history'), 'icon' => 'history', 'count' => $vendorChangesLocal['total']],
        ['id' => 'finance-vendor-scorecard', 'label' => __('scorecard.title'), 'icon' => 'gauge'],
    ];
    // Pending requests are reviewed here as well as on the list; the tab only exists while one waits.
    $vendorReviews = \App\Support\VendorChangeReview::pendingFor($vendor, 'finance.vendor-change-requests.approve', 'finance.vendor-change-requests.reject', request());
    if ($vendorReviews !== []) {
        array_unshift($bottomTabs, ['id' => 'finance-vendor-review', 'label' => __('local_procurement.vendor_review.pending_tab'), 'icon' => 'clipboard-check', 'count' => count($vendorReviews), 'tone' => 'warning']);
    }
    $bottomActive = $vendorReviews !== [] ? 'finance-vendor-review' : 'finance-vendor-banks';
@endphp

<x-ui.record-workspace
    id="finance-vendor-ws"
    storage-key="finance.vendor"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="finance-vendor-menu"
            :title="$vendor->supplier?->company_name ?: $vendor->name"
            :description="__('common.closure.email_tax', ['email' => $vendor->email, 'tax' => $vendor->supplier?->npwp ?? '—'])"
            :eyebrow="__('finance.copy_review.vendor_v2')"
            :record-nav="$recordNav ?? null"
        >
            <x-slot:actions>
                <x-ui.button :href="route('finance.vendor-master.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('local_procurement.vendor_ui.back_master') }}</span>
                </x-ui.button>
                @if($sup)
                    @can('updatePaymentTerm', $sup)
                        <x-ui.button
                            :href="route('finance.vendor-master.payment-term.edit', $vendor)"
                            variant="outline"
                            size="sm"
                            aria-label="{{ __('local_procurement.payment_term.edit_label', ['company' => $sup->company_name ?: $vendor->name]) }}"
                        >
                            <x-ui.icon name="pencil" size="sm" />
                            <span>{{ __('local_procurement.payment_term.edit') }}</span>
                        </x-ui.button>
                    @endcan
                @endif
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    <x-ui.record-columns :count="3">
        <x-ui.record-fields :title="__('local_invoice.labels.company_profile')">
            <x-ui.record-field :label="__('local_procurement.change_details.company')" :value="$sup?->company_name ?: $vendor->name" />
            <x-ui.record-field :label="__('local_invoice.labels.vendor_category')" :value="match($sup?->vendor_category ?? 'Barang') { 'Barang' => __('local_procurement.vendor_ui.goods'), 'Jasa' => __('local_procurement.vendor_ui.services'), 'Lainnya' => __('local_procurement.vendor_ui.other'), default => $sup?->vendor_category }" />
            <x-ui.record-field :label="__('local_invoice.labels.company_phone')" :value="$sup?->phone ?? '—'" :numeric="true" />
            <x-ui.record-field :label="__('local_invoice.labels.company_address')" :value="$sup?->address ?? '—'" :wide="true" />
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_control')">
            <x-ui.record-field :label="__('local_invoice.labels.tax_status')">
                <x-ui.status-chip :tone="$sup?->is_pkp ? 'success' : 'neutral'">{{ $sup?->is_pkp ? __('local_procurement.vendor_ui.pkp_required') : 'Non-PKP' }}</x-ui.status-chip>
            </x-ui.record-field>
            <x-ui.record-field :label="__('finance.copy_review.npwp_number')" :value="$sup?->npwp ?? '—'" :numeric="true" />
            <x-ui.record-field :label="__('local_procurement.vendor_ui.default_term')" :value="trans_choice('local_invoice.table.term_days', $sup?->payment_term_days ?? 30)" :numeric="true" />
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('local_procurement.change_details.pic')">
            <x-ui.record-field :label="__('local_procurement.change_details.pic')" :value="$sup?->pic_name ?? '—'" />
            <x-ui.record-field :label="__('local_invoice.labels.pic_email')" :value="$sup?->pic_email ?? '—'" />
            <x-ui.record-field :label="__('local_procurement.vendor_ui.pic_phone')" :value="$sup?->pic_phone ?? '—'" :numeric="true" />
        </x-ui.record-fields>
    </x-ui.record-columns>

    <x-slot:bottom>
        @if($vendorReviews !== [])
            <x-ui.record-pane id="finance-vendor-review" :active="$bottomActive === 'finance-vendor-review'">
                @include('partials.vendor-change-review', ['reviews' => $vendorReviews, 'idPrefix' => 'finance-vendor'])
            </x-ui.record-pane>
        @endif

        {{-- Bank accounts history (Requirement 5) --}}
        <x-ui.record-pane id="finance-vendor-banks" :active="$bottomActive === 'finance-vendor-banks'" :fill="$financeVendorBanksLocal['total'] > 0">
            @if($financeVendorBanksLocal['total'] === 0)
                <x-ui.empty-state icon="landmark" :title="__('local_invoice.empty.bank')" :description="__('local_procurement.vendor_ui.bank_history_help')" />
            @else
                <x-ui.ag-grid
                    id="financeVendorBankAccountsGrid"
                    variant="detail"
                    mode="local"
                    drill-action="detail"
                    height="var(--ui-record-grid-height, 24rem)"
                    :title="__('local_invoice.labels.bank_history')"
                    :description="__('local_procurement.vendor_ui.bank_history_help')"
                    :columns="$financeVendorBanksLocal['columns']"
                    :initial-rows="$financeVendorBanksLocal['rows']"
                    :local-total="$financeVendorBanksLocal['total']"
                    :local-truncated="$financeVendorBanksLocal['truncated']"
                    :aria-label="__('local_invoice.labels.bank_history')"
                />
            @endif
        </x-ui.record-pane>

        {{-- Supplier master (legal) documents (Requirement 6) --}}
        <x-ui.record-pane id="finance-vendor-documents" :fill="$vendorDocumentsLocal['total'] > 0">
            @if($vendorDocumentsLocal['total'] === 0)
                <x-ui.empty-state icon="file-text" :title="__('local_invoice.empty.legal_upload')" :description="__('local_procurement.vendor_ui.legal_help')" />
            @else
                <x-ui.ag-grid
                    id="financeVendorDocumentsGrid"
                    variant="detail"
                    mode="local"
                    drill-action="detail"
                    height="var(--ui-record-grid-height, 24rem)"
                    :title="__('local_invoice.labels.legal_master')"
                    :description="__('local_procurement.vendor_ui.legal_help')"
                    :columns="$vendorDocumentsLocal['columns']"
                    :initial-rows="$vendorDocumentsLocal['rows']"
                    :local-total="$vendorDocumentsLocal['total']"
                    :local-truncated="$vendorDocumentsLocal['truncated']"
                    :aria-label="__('local_invoice.labels.legal_master')"
                />
            @endif
        </x-ui.record-pane>

        {{-- Change request history --}}
        <x-ui.record-pane id="finance-vendor-changes" :fill="$vendorChangesLocal['total'] > 0">
            @if($vendorChangesLocal['total'] === 0)
                <x-ui.empty-state icon="history" :title="__('local_invoice.empty.change_history')" :description="__('local_procurement.vendor_ui.history_help')" />
            @else
                <x-ui.ag-grid
                    id="financeVendorChangesGrid"
                    variant="detail"
                    mode="local"
                    height="var(--ui-record-grid-height, 24rem)"
                    :title="__('local_invoice.labels.change_history')"
                    :description="__('local_procurement.vendor_ui.history_help')"
                    :columns="$vendorChangesLocal['columns']"
                    :initial-rows="$vendorChangesLocal['rows']"
                    :local-total="$vendorChangesLocal['total']"
                    :local-truncated="$vendorChangesLocal['truncated']"
                    :aria-label="__('local_invoice.labels.change_history')"
                />
            @endif
        </x-ui.record-pane>

        {{-- Supplier scorecard (Local scope) --}}
        <x-ui.record-pane id="finance-vendor-scorecard">
            <x-ui.supplier-scorecard :supplier="$vendor" scope="local" />
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>

@if($vendorReviews !== [])
    @include('partials.vendor-change-review-dialogs', ['reviews' => $vendorReviews, 'idPrefix' => 'finance-vendor'])
@endif
@endsection
