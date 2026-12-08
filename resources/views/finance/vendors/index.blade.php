@extends('layouts.app')
@section('title', __('finance.closure.vendor_master_title'))
@section('page-title', __('local_procurement.labels.vendor_data'))

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header
        :title="__('local_procurement.labels.vendor_data')"
        :description="__('local_procurement.vendor_ui.index_help')"
        :eyebrow="__('finance.labels.finance_ap')"
    >
        <x-slot:actions>
            <x-ui.button :href="route('finance.dashboard')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('common.labels_review.dashboard') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Pending Change Requests Card --}}
    @if($pendingRequests->isNotEmpty())
        <x-ui.card
            :title="__('local_procurement.vendor_ui.requests_title')"
            :description="__('local_procurement.vendor_ui.requests_help')"
        >
            <div class="tw:space-y-4">
                @foreach($pendingRequests as $req)
                    <div class="tw:p-4 tw:rounded-ui-sm tw:border tw:border-warning/30 tw:bg-warning-container/20">
                        <div class="tw:flex tw:flex-col tw:sm:flex-row tw:sm:items-center tw:sm:justify-between tw:gap-3">
                            <div>
                                <div class="tw:flex tw:items-center tw:gap-2">
                                    <strong class="tw:text-ui-sm tw:text-on-surface">
                                        {{ $req->supplier->supplier?->company_name ?: $req->supplier->name }}
                                    </strong>
                                    <span class="tw:inline-flex tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-warning tw:text-warning-foreground">
                                        {{ __('local_procurement.vendor_ui.type', ['type' => match($req->change_type) { 'profile' => __('local_procurement.vendor_ui.change_profile'), 'bank_account' => __('local_procurement.vendor_ui.change_bank'), default => ucwords(str_replace('_', ' ', $req->change_type)) }]) }}
                                    </span>
                                </div>
                                <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block tw:mt-1">
                                    {{ __('local_procurement.vendor_ui.requested_by_date', ['name' => $req->requester?->name ?? __('local_invoice.labels.supplier'), 'date' => $regionalFormatter->timestamp($req->created_at, 'datetime')]) }}
                                </span>
                            </div>

                            @php
                                $proposal = $req->proposed_data ?? [];
                                $hasBankChange = ! empty($proposal['bank_name']) || ! empty($proposal['account_number']) || ! empty($proposal['account_holder_name']);
                                $supplierBankDocs = $req->supplier?->supplier?->masterDocuments
                                    ?->where('document_type', \App\Models\SupplierMasterDocument::TYPE_SURAT_PERNYATAAN_REKENING) ?? collect();
                                $hasValidDocAttached = $supplierBankDocs->contains(fn ($d) => (int) $d->id === (int) ($proposal['bank_confirmation_document_id'] ?? 0));
                                $canApproveDirectly = ! $hasBankChange || $hasValidDocAttached;
                                $canSelectDocToApprove = $hasBankChange && ! $hasValidDocAttached && $supplierBankDocs->isNotEmpty();
                                $isBlockedNoDoc = $hasBankChange && ! $hasValidDocAttached && $supplierBankDocs->isEmpty();
                            @endphp

                            <x-finance.vendor-bank-proposal :change-request="$req" />
                            {{-- Approve & Reject Actions --}}
                            <div class="tw:flex tw:items-center tw:gap-2">
                                @if($canApproveDirectly)
                                    <form method="POST" action="{{ route('finance.vendor-change-requests.approve', $req) }}" onsubmit="event.preventDefault(); window.AdasiAlert.confirm({title: {{ json_encode(__('local_procurement.vendor_ui.approve_title'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}, text: {{ json_encode(__('local_procurement.vendor_ui.approve_help'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}, confirmText: {{ json_encode(__('local_procurement.vendor_ui.approve_yes'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}, cancelText: {{ json_encode(__('local_invoice.actions.cancel'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}}).then(r => { if (r.isConfirmed) { window.AdasiButton?.submitForm ? window.AdasiButton.submitForm(this) : this.submit(); } });">
                                        @csrf
                                        <x-ui.button type="submit" variant="primary" size="sm">
                                            <x-ui.icon name="check" size="sm" />
                                            <span>{{ __('local_procurement.vendor_ui.approve') }}</span>
                                        </x-ui.button>
                                    </form>
                                @elseif($canSelectDocToApprove)
                                    <x-ui.button
                                        type="button"
                                        variant="primary"
                                        size="sm"
                                        data-ui-modal-open="#approveReqModal-{{ $req->id }}"
                                    >
                                        <x-ui.icon name="check" size="sm" />
                                        <span>{{ __('local_procurement.vendor_ui.approve') }}</span>
                                    </x-ui.button>
                                @else
                                    <x-ui.button
                                        type="button"
                                        variant="secondary"
                                        size="sm"
                                        disabled
                                        title="{{ __('finance_controls.bank_document_missing_for_approval') }}"
                                    >
                                        <x-ui.icon name="check" size="sm" />
                                        <span>{{ __('local_procurement.vendor_ui.approve') }}</span>
                                    </x-ui.button>
                                @endif

                                <x-ui.button
                                    type="button"
                                    variant="danger-outline"
                                    size="sm"
                                    data-ui-modal-open="#rejectReqModal-{{ $req->id }}"
                                >
                                    <x-ui.icon name="x" size="sm" />
                                    <span>{{ __('local_procurement.vendor_ui.reject') }}</span>
                                </x-ui.button>
                            </div>
                        </div>

                        {{-- Proposed changes comparison summary --}}
                        @include('partials.vendor-change-request-details', ['changeRequest' => $req])
                    </div>

                    @if($canSelectDocToApprove)
                        {{-- Approve with Document Selection Modal --}}
                        <dialog class="ui-native-dialog" id="approveReqModal-{{ $req->id }}" aria-labelledby="approveReqModalTitle-{{ $req->id }}" closedby="any">
                            <div class="modal-dialog">
                                <form method="POST" action="{{ route('finance.vendor-change-requests.approve', $req) }}">
                                    @csrf
                                    <div class="modal-content">
                                        <div class="modal-header">
                                            <h5 id="approveReqModalTitle-{{ $req->id }}" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('local_procurement.vendor_ui.approve_title') }}</h5>
                                            <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                                        </div>
                                        <div class="modal-body tw:space-y-3">
                                            <div class="tw:p-2.5 tw:rounded-sm tw:bg-info/10 tw:border tw:border-info/20 tw:text-info tw:text-ui-xs">
                                                {{ __('finance_controls.bank_document_select_for_approval') }}
                                            </div>
                                            <div>
                                                <label for="approve-bank-doc-{{ $req->id }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance_controls.bank_document_label') }} <span class="tw:text-error">*</span></label>
                                                <select id="approve-bank-doc-{{ $req->id }}" name="bank_confirmation_document_id" class="ui-select ui-select--sm" required>
                                                    <option value="">{{ __('local_procurement.vendor_ui.document_select') }}</option>
                                                    @foreach($supplierBankDocs as $doc)
                                                        <option value="{{ $doc->id }}">{{ $doc->original_filename }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div>
                                                <label for="approve-notes-{{ $req->id }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_invoice.labels.review_notes') }}</label>
                                                <textarea id="approve-notes-{{ $req->id }}" name="notes" class="ui-textarea" rows="2" placeholder="{{ __('local_procurement.vendor_ui.approve_help') }}"></textarea>
                                            </div>
                                        </div>
                                        <div class="modal-footer">
                                            <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                                            <x-ui.button type="submit" variant="primary" size="sm">{{ __('local_procurement.vendor_ui.approve') }}</x-ui.button>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </dialog>
                    @endif

                    {{-- Reject Modal --}}
                    <dialog class="ui-native-dialog" id="rejectReqModal-{{ $req->id }}" aria-labelledby="rejectReqModalTitle-{{ $req->id }}" closedby="any">
                        <div class="modal-dialog">
                            <form method="POST" action="{{ route('finance.vendor-change-requests.reject', $req) }}">
                                @csrf
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h5 id="rejectReqModalTitle-{{ $req->id }}" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('local_procurement.vendor_ui.reject_title') }}</h5>
                                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                                    </div>
                                    <div class="modal-body">
                                        <div class="tw:mb-3">
                                            <label for="reject-notes-{{ $req->id }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.labels.rejection_required') }} <span class="tw:text-error">*</span></label>
                                            <textarea id="reject-notes-{{ $req->id }}" name="notes" class="ui-textarea" rows="3" required placeholder="{{ __('local_procurement.vendor_ui.reject_example') }}"></textarea>
                                        </div>
                                    </div>
                                    <div class="modal-footer">
                                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                                        <x-ui.button type="submit" variant="danger" size="sm">{{ __('local_procurement.vendor_ui.reject_submit') }}</x-ui.button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </dialog>
                @endforeach
            </div>
        </x-ui.card>
    @endif

    {{-- Daftar Master Supplier Lokal --}}
    @php
        $vendorResetUrl = route('finance.vendor-master.index');
        $vendorCategory = request('vendor_category');
        $vendorPkp = request('is_pkp');
        $vendorSearch = (string) request('q', '');
        $vendorHasActive = filled($vendorSearch) || filled($vendorCategory) || ($vendorPkp === '1' || $vendorPkp === '0');
        $vendorInitialExtraParams = array_filter([
            'vendor_category' => $vendorCategory,
            'is_pkp' => ($vendorPkp === '1' || $vendorPkp === '0') ? $vendorPkp : null,
        ], static fn ($value) => $value !== null && $value !== '');
    @endphp

    <x-ui.ag-grid
        id="financeVendorsGrid"
        :title="__('local_procurement.labels.vendor_register_old')"
        :description="__('local_invoice.labels.company_data')"
        variant="index"
        mode="paginated"
        table-key="finance.vendors"
        :data-url="route('finance.vendor-master.grid-data')"
        filter-bar-selector="#financeVendorFilterForm"
        :columns="$gridColumns"
        :initial-rows="$gridInitialRows"
        :initial-pagination="$gridInitialPagination"
        :initial-search="$vendorSearch"
        :initial-extra-params="$vendorInitialExtraParams"
        :page-size="$gridPageSize"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :empty-description="__('local_procurement.vendor_ui.empty')"
    >
        <x-slot:filters>
            <x-ui.filter-bar
                id="financeVendorFilterForm"
                :action="$vendorResetUrl"
                variant="embedded"
                :aria-label="__('local_procurement.labels.vendor_register_old')"
                :has-active-filters="$vendorHasActive"
                :reset-url="$vendorResetUrl"
                :reset-label="__('common.actions.reset')"
                :submit-label="__('common.filters.apply')"
            >
                <x-slot:search>
                    <label for="financeVendorSearch" class="tw:sr-only">{{ __('local_invoice.actions.search') }}</label>
                    <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                    <input
                        id="financeVendorSearch"
                        type="search"
                        name="q"
                        value="{{ $vendorSearch }}"
                        placeholder="{{ __('local_procurement.vendor_ui.company_vendor') }}"
                        maxlength="120"
                        autocomplete="off"
                        class="ui-input ui-input--sm ui-filter-bar__search-input"
                    >
                </x-slot:search>

                <x-slot:filters>
                    <label for="financeVendorCategoryFilter" class="tw:sr-only">{{ __('common.fields.category') }}</label>
                    <select id="financeVendorCategoryFilter" name="vendor_category" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-40">
                        <option value="">{{ __('common.filters.all') }}</option>
                        <option value="Barang" @selected($vendorCategory === 'Barang')>{{ __('local_procurement.vendor_ui.goods') }}</option>
                        <option value="Jasa" @selected($vendorCategory === 'Jasa')>{{ __('local_procurement.vendor_ui.services') }}</option>
                        <option value="Lainnya" @selected($vendorCategory === 'Lainnya')>{{ __('local_procurement.vendor_ui.other') }}</option>
                    </select>

                    <label for="financeVendorPkpFilter" class="tw:sr-only">{{ __('local_invoice.labels.tax_status') }}</label>
                    <select id="financeVendorPkpFilter" name="is_pkp" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-36">
                        <option value="">{{ __('local_invoice.labels.tax_status') }}</option>
                        <option value="1" @selected($vendorPkp === '1')>PKP</option>
                        <option value="0" @selected($vendorPkp === '0')>Non-PKP</option>
                    </select>
                </x-slot:filters>
            </x-ui.filter-bar>
        </x-slot:filters>
    </x-ui.ag-grid>
</div>
@endsection
