@extends('layouts.app')
@section('title', __('local_procurement.vendor_ui.profile_title').' - ADASI Portal')
@section('page-title', __('local_procurement.vendor_ui.profile_title'))

@section('content')
@php
    $supplierVendorBanksLocal = \App\Support\Grid\FinanceDetailLocalGrids::vendorBankAccounts($bankAccounts, $regionalFormatter, includeVerifiedAt: false, supplierLabels: true, vendor: auth()->user(), detailRouteName: 'local-supplier.vendor-profile.bank-accounts.show', request: request());
    $supplierBankDocs = $documents->where('document_type', \App\Models\SupplierMasterDocument::TYPE_SURAT_PERNYATAAN_REKENING);

    // A failed upload reopens the Documents tab; any other failed field belongs to the change request form.
    $uploadHasErrors = $errors->hasAny(['document_type', 'document']);
    $changeHasErrors = collect($errors->keys())->diff(['document_type', 'document'])->isNotEmpty();

    // Top pane: the vendor profile record (1:1 attributes) and the change request form.
    $topTabs = [
        ['id' => 'vendor-master', 'label' => __('local_invoice.labels.active_master')],
        ['id' => 'vendor-change', 'label' => __('local_invoice.actions.request_profile_change')],
    ];
    $topActive = $changeHasErrors ? 'vendor-change' : 'vendor-master';

    // Bottom pane: satellites (1:N collections and history).
    $bottomTabs = [
        ['id' => 'vendor-banks', 'label' => __('local_invoice.labels.bank_accounts'), 'count' => $supplierVendorBanksLocal['total']],
        ['id' => 'vendor-documents', 'label' => __('local_invoice.labels.legal_documents'), 'count' => $documents->count()],
        ['id' => 'vendor-history', 'label' => __('local_invoice.labels.change_history'), 'count' => $changeRequests->count()],
    ];
    $bottomActive = $uploadHasErrors ? 'vendor-documents' : 'vendor-banks';

    $changeFieldLabels = [
        'company_name' => __('local_procurement.vendor_ui.company'),
        'vendor_category' => __('local_invoice.labels.vendor_category'),
        'category' => __('local_invoice.labels.vendor_category'),
        'npwp' => 'NPWP',
        'is_pkp' => __('local_invoice.labels.tax_status'),
        'address' => __('local_invoice.labels.company_address'),
        'phone' => __('local_invoice.labels.company_phone'),
        'payment_term_days' => __('local_procurement.change_details.payment_term'),
        'pic_name' => __('local_procurement.vendor_ui.pic_name'),
        'pic_email' => __('local_invoice.labels.pic_email'),
        'pic_phone' => __('local_procurement.vendor_ui.pic_phone'),
        'bank_name' => __('local_procurement.vendor_ui.bank_name'),
        'account_number' => __('local_procurement.vendor_ui.bank_number'),
        'account_holder_name' => __('local_procurement.vendor_ui.account_owner'),
    ];
@endphp

<x-ui.record-workspace
    id="local-supplier-vendor-profile-ws"
    storage-key="local-supplier.vendor-profile"
    :top-tabs="$topTabs"
    :top-active="$topActive"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="__('local_procurement.vendor_ui.profile_title')"
            :description="__('local_procurement.vendor_ui.profile_help')"
            :record-nav="$recordNav ?? null"
            menu-id="local-supplier-vendor-profile-menu"
        >
            <x-slot:actions>
                <x-ui.button :href="route('local-supplier.dashboard')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('navigation.back_dashboard') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>

        @if(session('success'))
            <x-ui.alert tone="success" :band="true">{{ session('success') }}</x-ui.alert>
        @endif

        @if($errors->any())
            <x-ui.alert tone="error" :band="true" :title="__('local_invoice.labels.errors')">
                <ul class="tw:m-0 tw:list-disc tw:list-inside tw:text-ui-xs">
                    @foreach($errors->all() as $err)
                        <li>{{ $err }}</li>
                    @endforeach
                </ul>
            </x-ui.alert>
        @endif
    </x-slot:header>

    {{-- Header tab: active master data (General | Contact | PIC) --}}
    <x-ui.record-pane id="vendor-master" :active="$topActive === 'vendor-master'">
        <x-ui.record-columns :count="3">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('local_procurement.vendor_ui.company')" :value="$supplier?->company_name ?: $user->name" />
                <x-ui.record-field :label="__('local_invoice.labels.vendor_category')" :value="\App\Support\StatusHelper::vendorCategoryLabel($supplier?->vendor_category ?? 'Barang')" />
                <x-ui.record-field :label="__('local_invoice.labels.tax_status')">
                    <span @class(['tw:text-success tw:font-semibold' => $supplier?->is_pkp])>{{ $supplier?->is_pkp ? 'PKP' : 'Non-PKP' }}</span>
                </x-ui.record-field>
                <x-ui.record-field label="NPWP" :value="$supplier?->npwp" :numeric="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('local_procurement.record.group_contact')">
                <x-ui.record-field :label="__('local_invoice.labels.company_phone')" :value="$supplier?->phone" />
                <x-ui.record-field :label="__('local_invoice.labels.company_address')" :value="$supplier?->address" :wide="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('local_procurement.vendor_ui.pic_information')">
                <x-ui.record-field :label="__('local_procurement.vendor_ui.pic_name')" :value="$supplier?->pic_name" />
                <x-ui.record-field :label="__('local_invoice.labels.pic_email')" :value="$supplier?->pic_email" />
                <x-ui.record-field :label="__('local_procurement.vendor_ui.pic_phone')" :value="$supplier?->pic_phone" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    {{-- Header tab: profile change request form --}}
    <x-ui.record-pane id="vendor-change" :active="$topActive === 'vendor-change'">
        @if(\App\Support\Ui\Surface::flush())
        @include('local-supplier.vendor-profile._change_forms_flush')
        @else
        <x-ui.alert tone="info">{{ __('local_procurement.vendor_ui.changes_help') }}</x-ui.alert>

        <form action="{{ route('local-supplier.vendor-profile.change-requests.store') }}" method="POST" class="tw:space-y-4">
            @csrf

            <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-4">
                <div>
                    <label for="company_name" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_procurement.vendor_ui.company') }}</label>
                    <input type="text" id="company_name" name="company_name" class="ui-input ui-input--sm" value="{{ old('company_name', $supplier?->company_name) }}">
                </div>
                <div>
                    <label for="vendor_category" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_invoice.labels.vendor_category') }}</label>
                    <select id="vendor_category" name="vendor_category" class="ui-select ui-select--sm">
                        <option value="Barang" @selected(old('vendor_category', $supplier?->vendor_category) === 'Barang')>{{ __('local_procurement.vendor_ui.goods') }}</option>
                        <option value="Jasa" @selected(old('vendor_category', $supplier?->vendor_category) === 'Jasa')>{{ __('local_procurement.vendor_ui.services') }}</option>
                        <option value="Lainnya" @selected(old('vendor_category', $supplier?->vendor_category) === 'Lainnya')>{{ __('local_procurement.vendor_ui.other') }}</option>
                    </select>
                </div>
                <div>
                    <label for="npwp" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">NPWP</label>
                    <input type="text" id="npwp" name="npwp" class="ui-input ui-input--sm" value="{{ old('npwp', $supplier?->npwp) }}">
                </div>
                <div>
                    <label for="is_pkp" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_invoice.labels.tax_status') }}</label>
                    <select id="is_pkp" name="is_pkp" class="ui-select ui-select--sm">
                        <option value="1" @selected(old('is_pkp', $supplier?->is_pkp) == 1)>{{ __('local_procurement.vendor_ui.pkp_required') }}</option>
                        <option value="0" @selected(old('is_pkp', $supplier?->is_pkp) == 0)>Non-PKP</option>
                    </select>
                </div>
                <div>
                    <label for="phone" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_invoice.labels.company_phone') }}</label>
                    <input type="text" id="phone" name="phone" class="ui-input ui-input--sm" value="{{ old('phone', $supplier?->phone) }}">
                </div>
                <div class="tw:min-w-0 tw:sm:col-span-2">
                    <label for="address" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_invoice.labels.company_address') }}</label>
                    <textarea id="address" name="address" rows="2" class="ui-textarea">{{ old('address', $supplier?->address) }}</textarea>
                </div>
            </div>

            <hr class="tw:border-outline-variant tw:my-4">
            <h2 class="tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-3">{{ __('local_procurement.vendor_ui.pic_information') }}</h2>

            <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:gap-4">
                <div>
                    <label for="pic_name" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_procurement.vendor_ui.pic_name') }}</label>
                    <input type="text" id="pic_name" name="pic_name" class="ui-input ui-input--sm" value="{{ old('pic_name', $supplier?->pic_name) }}">
                </div>
                <div>
                    <label for="pic_email" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_invoice.labels.pic_email') }}</label>
                    <input type="email" id="pic_email" name="pic_email" class="ui-input ui-input--sm" value="{{ old('pic_email', $supplier?->pic_email) }}">
                </div>
                <div>
                    <label for="pic_phone" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_procurement.vendor_ui.pic_phone') }}</label>
                    <input type="text" id="pic_phone" name="pic_phone" class="ui-input ui-input--sm" value="{{ old('pic_phone', $supplier?->pic_phone) }}">
                </div>
            </div>

            <hr class="tw:border-outline-variant tw:my-4">
            <h2 class="tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-3">{{ __('local_invoice.labels.proposed_bank') }}</h2>
            <p class="tw:text-ui-xs tw:text-on-surface-variant tw:mb-3">{{ __('local_invoice.labels.bank_change_help') }}</p>

            @if($supplierBankDocs->isEmpty())
                <x-ui.alert tone="warning">{{ __('finance_controls.bank_document_must_upload_first') }}</x-ui.alert>
            @endif

            <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:gap-4">
                <div>
                    <x-ui.searchable-select
                        name="bank_name"
                        id="bank_name"
                        :label="__('local_procurement.vendor_ui.bank_name')"
                        :placeholder="__('local_procurement.vendor_ui.bank_select')"
                        :search-placeholder="__('local_procurement.vendor_ui.bank_search')"
                        :options="\App\Support\BankList::options(old('bank_name'))"
                        :value="old('bank_name')"
                        size="sm"
                    />
                    @error('bank_name')
                        <div class="tw:text-error tw:text-ui-xs tw:mt-1">{{ $message }}</div>
                    @enderror
                </div>
                <div>
                    <label for="account_number" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_procurement.vendor_ui.bank_number') }}</label>
                    <input type="text" id="account_number" name="account_number" class="ui-input ui-input--sm @error('account_number') is-invalid @enderror" placeholder="{{ __('local_procurement.vendor_ui.bank_number') }}" value="{{ old('account_number') }}">
                    @error('account_number')
                        <div class="ui-field-error tw:text-ui-xs">{{ $message }}</div>
                    @enderror
                </div>
                <div>
                    <label for="account_holder_name" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_procurement.vendor_ui.account_owner') }}</label>
                    <input type="text" id="account_holder_name" name="account_holder_name" class="ui-input ui-input--sm @error('account_holder_name') is-invalid @enderror" placeholder="{{ __('local_invoice.labels.account_book_name') }}" value="{{ old('account_holder_name') }}">
                    @error('account_holder_name')
                        <div class="ui-field-error tw:text-ui-xs">{{ $message }}</div>
                    @enderror
                </div>
            </div>

            <div class="tw:pt-2 tw:flex tw:flex-wrap tw:items-end tw:justify-end tw:gap-3">
                <div class="tw:min-w-0">
                    <label for="bank_confirmation_document_id" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance_controls.bank_document_label') }}</label>
                    <select id="bank_confirmation_document_id" name="bank_confirmation_document_id" class="ui-select ui-select--sm @error('bank_confirmation_document_id') is-invalid @enderror">
                        <option value="">{{ __('finance_controls.bank_document_label') }}</option>
                        @foreach($supplierBankDocs as $bankDocument)
                            <option value="{{ $bankDocument->hash }}" @selected(old('bank_confirmation_document_id') === $bankDocument->hash)>{{ $bankDocument->original_filename }}</option>
                        @endforeach
                    </select>
                    @error('bank_confirmation_document_id')
                        <div class="ui-field-error tw:text-ui-xs">{{ $message }}</div>
                    @enderror
                </div>
                <x-ui.button type="submit" variant="primary" size="sm">
                    <x-ui.icon name="send" size="sm" />
                    <span>{{ __('local_procurement.vendor_ui.submit_change') }}</span>
                </x-ui.button>
            </div>
        </form>
        @endif
    </x-ui.record-pane>

    <x-slot:bottom>
        {{-- Satellite: registered bank accounts (read-only local AG Grid) --}}
        <x-ui.record-pane id="vendor-banks" :active="$bottomActive === 'vendor-banks'">
            @if($supplierVendorBanksLocal['total'] === 0)
                <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('local_invoice.empty.bank') }}</p>
            @else
                <x-ui.ag-grid
                    id="supplierVendorBankAccountsGrid"
                    variant="detail"
                    mode="local"
                    drill-action="detail"
                    :columns="$supplierVendorBanksLocal['columns']"
                    :initial-rows="$supplierVendorBanksLocal['rows']"
                    :local-total="$supplierVendorBanksLocal['total']"
                    :local-truncated="$supplierVendorBanksLocal['truncated']"
                    :aria-label="__('local_invoice.labels.bank_accounts')"
                />
            @endif
        </x-ui.record-pane>

        {{-- Satellite: legal documents (upload form and stored files) --}}
        <x-ui.record-pane id="vendor-documents" :active="$bottomActive === 'vendor-documents'">
            <x-ui.record-columns :count="2">
                <section class="tw:min-w-0" aria-labelledby="vendor-upload-heading">
                    <h2 id="vendor-upload-heading" class="tw:m-0 tw:mb-3 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('local_invoice.actions.upload_legal') }}</h2>
                    <form action="{{ route('local-supplier.vendor-profile.documents.upload') }}" method="POST" enctype="multipart/form-data" data-async-submit class="tw:space-y-3">
                        @csrf
                        <div>
                            <label for="document_type" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_invoice.labels.document_type') }}</label>
                            <select id="document_type" name="document_type" class="ui-select ui-select--sm" required>
                                <option value="">{{ __('local_procurement.vendor_ui.document_select') }}</option>
                                <option value="NIB">{{ __('local_procurement.vendor_ui.document_types.nib') }}</option>
                                <option value="NPWP">{{ __('local_procurement.vendor_ui.company_npwp') }}</option>
                                <option value="SPPKP">{{ __('local_procurement.vendor_ui.document_types.sppkp') }}</option>
                                <option value="SURAT_PERNYATAAN_REKENING">{{ __('local_procurement.vendor_ui.bank_declaration') }}</option>
                                <option value="OTHER">{{ __('local_invoice.labels.other_legal') }}</option>
                            </select>
                        </div>

                        <div>
                            <label for="document" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_procurement.vendor_ui.file_limit') }}</label>
                            <input type="file" id="document" name="document" class="ui-input ui-input--sm" accept=".pdf,.jpg,.jpeg,.png" required>
                        </div>

                        <div class="tw:pt-1">
                            <x-ui.button type="submit" variant="primary" size="sm">
                                <x-ui.icon name="upload" size="sm" />
                                <span>{{ __('local_invoice.actions.upload') }}</span>
                            </x-ui.button>
                        </div>
                    </form>
                </section>

                <section class="tw:min-w-0" aria-labelledby="vendor-documents-heading">
                    <h2 id="vendor-documents-heading" class="tw:m-0 tw:mb-3 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('local_invoice.labels.legal_documents') }}</h2>
                    @if($documents->isEmpty())
                        <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('local_invoice.empty.legal') }}</p>
                    @else
                        <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full">
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('local_invoice.labels.document_type') }}</th>
                                    <th scope="col">{{ __('local_procurement.record.document_file') }}</th>
                                    <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($documents as $doc)
                                    <tr>
                                        <td class="ui-col-data-name tw:font-semibold tw:text-on-surface">{{ __('local_procurement.vendor_ui.document_types.'.strtolower($doc->document_type)) }}</td>
                                        <td class="tw:min-w-0">
                                            <span class="tw:block tw:truncate tw:max-w-[18rem]" data-ui-tooltip="{{ $doc->original_filename }}" data-ui-tooltip-when="overflow">{{ $doc->original_filename }}</span>
                                            <span class="tw:text-on-surface-variant ui-tabular-nums">{{ number_format($doc->file_size / 1024, 1) }} KB · {{ $regionalFormatter->date($doc->created_at) }}</span>
                                        </td>
                                        <td class="tw:text-end">
                                            <x-ui.button :href="route('supplier-master-documents.show', $doc)" data-pdf-preview variant="outline-primary" size="sm" class="tw:shrink-0">
                                                {{ __('local_invoice.actions.download') }}
                                            </x-ui.button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </section>
            </x-ui.record-columns>
        </x-ui.record-pane>

        {{-- Satellite: profile change request history --}}
        <x-ui.record-pane id="vendor-history" :active="$bottomActive === 'vendor-history'">
            <div class="ui-table-responsive">
                <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('local_invoice.labels.date') }}</th>
                            <th scope="col">{{ __('local_invoice.labels.type') }}</th>
                            <th scope="col">{{ __('local_invoice.labels.status') }}</th>
                            <th scope="col">{{ __('local_procurement.vendor_ui.proposed') }}</th>
                            <th scope="col">{{ __('local_invoice.labels.review_notes') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($changeRequests as $cr)
                            <tr>
                                <td class="tw:whitespace-nowrap">{{ $regionalFormatter->timestamp($cr->requested_at, 'datetime') ?: $regionalFormatter->timestamp($cr->created_at, 'datetime') }}</td>
                                <td class="ui-col-data-name"><span>{{ match($cr->change_type) { 'profile' => __('local_procurement.vendor_ui.change_profile'), 'bank_account' => __('local_procurement.vendor_ui.change_bank'), default => ucwords(str_replace('_', ' ', $cr->change_type)) } }}</span></td>
                                <td>
                                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($cr->status)">
                                        {{ \App\Support\StatusHelper::localFinanceLabel($cr->status) }}
                                    </x-ui.status-chip>
                                </td>
                                <td>
                                    <div class="tw:text-ui-xs tw:space-y-0.5 tw:max-w-xs">
                                        @foreach($cr->proposed_data ?? [] as $key => $val)
                                            @php
                                                $displayVal = is_bool($val) ? ($val ? __('local_procurement.change_details.yes') : __('local_procurement.change_details.no')) : $val;
                                                if ($key === 'is_pkp') {
                                                    $displayVal = ((string) $val === '1' || $val === true || $val === 'true') ? 'PKP' : 'Non-PKP';
                                                }
                                            @endphp
                                            <div><span class="tw:text-on-surface-variant">{{ $changeFieldLabels[$key] ?? ucwords(str_replace('_', ' ', $key)) }}:</span> <strong>{{ $displayVal }}</strong></div>
                                        @endforeach
                                    </div>
                                </td>
                                <td>
                                    @if($cr->review_notes)
                                        <span class="tw:text-ui-xs tw:text-on-surface">{{ $cr->review_notes }}</span>
                                    @else
                                        <span class="tw:text-on-surface-variant">—</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="tw:text-center tw:py-4 tw:text-on-surface-variant">{{ __('local_invoice.empty.change_history') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>
@endsection
