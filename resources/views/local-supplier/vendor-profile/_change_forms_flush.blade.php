{{--
    Supplier Profile > Request changes, Flush surface (Infor LN field rows). Two forms on the same
    route: profile changes (General | Contact | PIC, mirroring the Master tab) become a "profile"
    request, and the bank form becomes a "bank_account" request carrying only the four bank fields.
    Profile fields carry the active master value in data-change-original; resources/js/vendor-change-form.js
    marks changed rows and keeps Submit disabled until something differs. Both forms submit async
    (a 422 never reloads the page) and confirm first when the other form still holds unsent input,
    because a successful submit reloads the page. Bank fields carry an empty original for that check.
    The card branch keeps the original single form in show.blade.php.
--}}
@php
    $vendorCategories = [
        'Barang' => __('local_procurement.vendor_ui.goods'),
        'Jasa' => __('local_procurement.vendor_ui.services'),
        'Lainnya' => __('local_procurement.vendor_ui.other'),
    ];
    $masterCategory = $supplier?->vendor_category;
    $masterCategory = array_key_exists((string) $masterCategory, $vendorCategories) ? (string) $masterCategory : array_key_first($vendorCategories);

    // Master values exactly as the controls show them before any edit.
    $master = [
        'company_name' => (string) ($supplier?->company_name ?? ''),
        'vendor_category' => $masterCategory,
        'npwp' => (string) ($supplier?->npwp ?? ''),
        'is_pkp' => $supplier?->is_pkp ? '1' : '0',
        'phone' => (string) ($supplier?->phone ?? ''),
        'address' => (string) ($supplier?->address ?? ''),
        'pic_name' => (string) ($supplier?->pic_name ?? ''),
        'pic_email' => (string) ($supplier?->pic_email ?? ''),
        'pic_phone' => (string) ($supplier?->pic_phone ?? ''),
    ];

    $profileGroups = [
        [
            'title' => __('common.record_workspace.group_general'),
            'fields' => [
                ['name' => 'company_name', 'label' => __('local_procurement.vendor_ui.company'), 'type' => 'text', 'maxlength' => 150, 'autocomplete' => 'organization'],
                ['name' => 'vendor_category', 'label' => __('local_invoice.labels.vendor_category'), 'type' => 'select', 'options' => $vendorCategories],
                ['name' => 'is_pkp', 'label' => __('local_invoice.labels.tax_status'), 'type' => 'select', 'options' => ['1' => __('local_procurement.vendor_ui.pkp_required'), '0' => 'Non-PKP']],
                ['name' => 'npwp', 'label' => 'NPWP', 'type' => 'text', 'maxlength' => 30, 'autocomplete' => 'off'],
            ],
        ],
        [
            'title' => __('local_procurement.record.group_contact'),
            'fields' => [
                ['name' => 'phone', 'label' => __('local_invoice.labels.company_phone'), 'type' => 'tel', 'maxlength' => 30, 'autocomplete' => 'tel'],
                ['name' => 'address', 'label' => __('local_invoice.labels.company_address'), 'type' => 'textarea', 'maxlength' => 500, 'autocomplete' => 'street-address'],
            ],
        ],
        [
            'title' => __('local_procurement.vendor_ui.pic_information'),
            'fields' => [
                ['name' => 'pic_name', 'label' => __('local_procurement.vendor_ui.pic_name'), 'type' => 'text', 'maxlength' => 100, 'autocomplete' => 'name'],
                ['name' => 'pic_email', 'label' => __('local_invoice.labels.pic_email'), 'type' => 'email', 'maxlength' => 100, 'autocomplete' => 'email'],
                ['name' => 'pic_phone', 'label' => __('local_procurement.vendor_ui.pic_phone'), 'type' => 'tel', 'maxlength' => 30, 'autocomplete' => 'tel'],
            ],
        ],
    ];

    $hasBankDocuments = $supplierBankDocs->isNotEmpty();
    $changeAction = route('local-supplier.vendor-profile.change-requests.store');
    $errorAttrs = fn (string $field) => $errors->has($field)
        ? 'aria-invalid="true" aria-describedby="'.$field.'-error"'
        : '';
@endphp

<div class="ui-vendor-change">
    <p class="ui-vendor-change__intro">{{ __('local_procurement.vendor_ui.changes_help') }}</p>

    {{-- Profile changes --}}
    <form
        action="{{ $changeAction }}"
        method="POST"
        id="vendorProfileChangeForm"
        class="ui-vendor-change__form"
        aria-labelledby="vendorProfileChangeTitle"
        x-data="vendorChangeForm"
        x-on:input="track()"
        x-on:change="track()"
        x-on:submit="confirmSubmit($event)"
        data-async-submit
        data-async-files-hint="false"
        data-peer-form="vendorBankChangeForm"
        data-peer-title="{{ __('local_procurement.vendor_ui.peer_unsaved_title') }}"
        data-peer-text="{{ __('local_procurement.vendor_ui.peer_unsaved_bank_text') }}"
        data-peer-continue="{{ __('local_procurement.vendor_ui.peer_unsaved_continue') }}"
        data-peer-back="{{ __('local_procurement.vendor_ui.peer_unsaved_back') }}"
        data-status-none="{{ __('local_procurement.vendor_ui.no_changes') }}"
        data-status-one="{{ __('local_procurement.vendor_ui.changes_count_one') }}"
        data-status-many="{{ __('local_procurement.vendor_ui.changes_count_many') }}"
    >
        @csrf
        <div class="ui-vendor-change__head">
            <h2 id="vendorProfileChangeTitle" class="ui-vendor-change__title">{{ __('local_procurement.vendor_ui.profile_change_title') }}</h2>
            <p class="ui-vendor-change__help">{{ __('local_procurement.vendor_ui.profile_change_help') }}</p>
        </div>
        <div class="ui-vendor-change__summary" data-async-error-summary hidden></div>

        <div class="ui-record-columns ui-record-columns--3">
            @foreach($profileGroups as $group)
                <section class="ui-record-group">
                    <h3 class="ui-vendor-change__group-title">{{ $group['title'] }}</h3>
                    <div class="ui-infor-form__field-rows">
                        @foreach($group['fields'] as $field)
                            @php
                                $name = $field['name'];
                                $value = (string) old($name, $master[$name]);
                            @endphp
                            <div @class(['ui-infor-form__field-row', 'ui-vendor-change__row--top' => $field['type'] === 'textarea'])>
                                <label for="{{ $name }}" class="ui-infor-form__field-label">{{ $field['label'] }}</label>
                                <div class="ui-vendor-change__control">
                                    @if($field['type'] === 'select')
                                        <select id="{{ $name }}" name="{{ $name }}" class="ui-select ui-select--sm ui-vendor-change__input" data-change-original="{{ $master[$name] }}" {!! $errorAttrs($name) !!}>
                                            @foreach($field['options'] as $optionValue => $optionLabel)
                                                <option value="{{ $optionValue }}" @selected($value === (string) $optionValue)>{{ $optionLabel }}</option>
                                            @endforeach
                                        </select>
                                    @elseif($field['type'] === 'textarea')
                                        <textarea id="{{ $name }}" name="{{ $name }}" rows="3" maxlength="{{ $field['maxlength'] }}" autocomplete="{{ $field['autocomplete'] }}" class="ui-textarea ui-vendor-change__input ui-vendor-change__textarea" data-change-original="{{ $master[$name] }}" {!! $errorAttrs($name) !!}>{{ $value }}</textarea>
                                    @else
                                        <input type="{{ $field['type'] }}" id="{{ $name }}" name="{{ $name }}" value="{{ $value }}" maxlength="{{ $field['maxlength'] }}" autocomplete="{{ $field['autocomplete'] }}" class="ui-input ui-input--sm ui-vendor-change__input" data-change-original="{{ $master[$name] }}" {!! $errorAttrs($name) !!}>
                                    @endif
                                    <span class="ui-vendor-change__marker" x-show="isChanged('{{ $name }}')" x-cloak>{{ __('local_procurement.vendor_ui.changed_marker') }}</span>
                                    <x-ui.field-error :messages="$errors->get($name)" :id="$name.'-error'" class="ui-vendor-change__error" />
                                </div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>

        <div class="ui-vendor-change__commands">
            <p class="ui-vendor-change__status" role="status" x-text="statusText">{{ __('local_procurement.vendor_ui.no_changes') }}</p>
            <button type="button" class="ui-infor-form__cmd-btn ui-focus-ring" x-on:click="revert()" x-bind:disabled="!hasChanges" aria-label="{{ __('local_procurement.vendor_ui.revert_changes_label') }}" data-ui-tooltip="{{ __('local_procurement.vendor_ui.revert_changes_label') }}">
                <x-ui.icon name="undo-2" size="sm" aria-hidden="true" />
                <span>{{ __('local_procurement.vendor_ui.revert_changes') }}</span>
            </button>
            <button type="submit" class="ui-infor-form__cmd-btn ui-infor-form__cmd-btn--primary ui-focus-ring" x-bind:disabled="!hasChanges">
                <x-ui.icon name="send" size="sm" aria-hidden="true" />
                <span>{{ __('local_procurement.vendor_ui.submit_profile_change') }}</span>
            </button>
        </div>
    </form>

    {{-- Bank account change --}}
    <form
        action="{{ $changeAction }}"
        method="POST"
        id="vendorBankChangeForm"
        class="ui-vendor-change__form"
        aria-labelledby="vendorBankChangeTitle"
        x-data="vendorBankChangeForm"
        x-on:submit="confirmSubmit($event)"
        data-async-submit
        data-async-files-hint="false"
        data-peer-form="vendorProfileChangeForm"
        data-peer-title="{{ __('local_procurement.vendor_ui.peer_unsaved_title') }}"
        data-peer-text="{{ __('local_procurement.vendor_ui.peer_unsaved_profile_text') }}"
        data-peer-continue="{{ __('local_procurement.vendor_ui.peer_unsaved_continue') }}"
        data-peer-back="{{ __('local_procurement.vendor_ui.peer_unsaved_back') }}"
    >
        @csrf
        <div class="ui-vendor-change__head">
            <h2 id="vendorBankChangeTitle" class="ui-vendor-change__title">{{ __('local_procurement.vendor_ui.bank_change_title') }}</h2>
            <p class="ui-vendor-change__help">{{ __('local_procurement.vendor_ui.bank_change_help') }} {{ __('local_procurement.vendor_ui.required_note') }}</p>
        </div>
        <div class="ui-vendor-change__summary" data-async-error-summary hidden></div>

        @unless($hasBankDocuments)
            <x-ui.alert tone="warning" class="ui-vendor-change__notice">
                <span id="vendorBankDocumentMissing">{{ __('local_procurement.vendor_ui.bank_document_missing') }}</span>
                <span class="ui-vendor-change__notice-action">
                    <x-ui.button type="button" variant="outline" size="sm" x-on:click="openDocuments()">
                        <x-ui.icon name="folder-open" size="sm" aria-hidden="true" />
                        <span>{{ __('local_procurement.vendor_ui.open_documents_tab') }}</span>
                    </x-ui.button>
                </span>
            </x-ui.alert>
        @endunless

        <div class="ui-infor-form__field-rows ui-vendor-change__bank-rows">
            <div class="ui-infor-form__field-row">
                <label id="bank_name-label" for="bank_name" class="ui-infor-form__field-label"><span class="tw:text-error" aria-hidden="true">*</span>{{ __('local_procurement.vendor_ui.bank_name') }}</label>
                <div class="ui-vendor-change__control">
                    <x-ui.searchable-select
                        name="bank_name"
                        id="bank_name"
                        labelled-by="bank_name-label bank_name-trigger"
                        size="sm"
                        :required="true"
                        :placeholder="__('local_procurement.vendor_ui.bank_select')"
                        :search-placeholder="__('local_procurement.vendor_ui.bank_search')"
                        :options="\App\Support\BankList::options(old('bank_name'))"
                        :value="old('bank_name')"
                        :select-attributes="['data-change-original' => '']"
                        class="ui-vendor-change__input"
                    />
                </div>
            </div>
            <div class="ui-infor-form__field-row">
                <label for="account_number" class="ui-infor-form__field-label"><span class="tw:text-error" aria-hidden="true">*</span>{{ __('local_procurement.vendor_ui.bank_number') }}</label>
                <div class="ui-vendor-change__control">
                    <input type="text" id="account_number" name="account_number" value="{{ old('account_number') }}" required maxlength="50" inputmode="numeric" autocomplete="off" data-change-original="" class="ui-input ui-input--sm ui-vendor-change__input" {!! $errorAttrs('account_number') !!}>
                    <x-ui.field-error :messages="$errors->get('account_number')" id="account_number-error" class="ui-vendor-change__error" />
                </div>
            </div>
            <div class="ui-infor-form__field-row">
                <label for="account_holder_name" class="ui-infor-form__field-label"><span class="tw:text-error" aria-hidden="true">*</span>{{ __('local_procurement.vendor_ui.account_owner') }}</label>
                <div class="ui-vendor-change__control">
                    <input type="text" id="account_holder_name" name="account_holder_name" value="{{ old('account_holder_name') }}" required maxlength="150" autocomplete="off" data-change-original="" class="ui-input ui-input--sm ui-vendor-change__input" {!! $errorAttrs('account_holder_name') !!}>
                    <x-ui.field-error :messages="$errors->get('account_holder_name')" id="account_holder_name-error" class="ui-vendor-change__error" />
                </div>
            </div>
            <div class="ui-infor-form__field-row">
                <label for="bank_confirmation_document_id" class="ui-infor-form__field-label"><span class="tw:text-error" aria-hidden="true">*</span>{{ __('finance_controls.bank_document_label') }}</label>
                <div class="ui-vendor-change__control">
                    <select id="bank_confirmation_document_id" name="bank_confirmation_document_id" required data-change-original="" class="ui-select ui-select--sm ui-vendor-change__input" @disabled(! $hasBankDocuments) {!! $errors->has('bank_confirmation_document_id') ? 'aria-invalid="true" aria-describedby="bank_confirmation_document_id-error"' : (! $hasBankDocuments ? 'aria-describedby="vendorBankDocumentMissing"' : '') !!}>
                        <option value="">{{ __('local_procurement.vendor_ui.bank_document_select') }}</option>
                        @foreach($supplierBankDocs as $bankDocument)
                            <option value="{{ $bankDocument->hash }}" @selected(old('bank_confirmation_document_id') === $bankDocument->hash)>{{ $bankDocument->original_filename }}</option>
                        @endforeach
                    </select>
                    <x-ui.field-error :messages="$errors->get('bank_confirmation_document_id')" id="bank_confirmation_document_id-error" class="ui-vendor-change__error" />
                </div>
            </div>
        </div>

        <div class="ui-vendor-change__commands">
            <button type="submit" class="ui-infor-form__cmd-btn ui-infor-form__cmd-btn--primary ui-focus-ring" @disabled(! $hasBankDocuments) @unless($hasBankDocuments) aria-describedby="vendorBankDocumentMissing" @endunless>
                <x-ui.icon name="send" size="sm" aria-hidden="true" />
                <span>{{ __('local_procurement.vendor_ui.submit_bank_change') }}</span>
            </button>
        </div>
    </form>
</div>
