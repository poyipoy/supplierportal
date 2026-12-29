@extends('layouts.app')
@section('title', __($rp.'.title'))
@section('page-title', __($rp.'.title'))

@php
    $rp = $rp ?? 'materials.reference_prices';
    $prefix = $prefix ?? (request()->user()?->role === 'admin' ? 'admin.reference-prices' : 'purchasing.master-data.reference-prices');
@endphp

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__($rp.'.title')" />

    <div id="referencePricesWorkspace" class="tw:grid tw:min-w-0 tw:gap-3" data-server-tabs-container>
        <x-ui.server-tab-nav layout="scroll" :label="__($rp.'.title')">
            @include('purchasing.reference-prices._tabs')
        </x-ui.server-tab-nav>
        <div class="tw:min-w-0 tw:max-w-full" data-server-tabs-content>
            @include('purchasing.reference-prices._content')
        </div>
    </div>
</div>

{{-- DIALOG: Import Rule Excel (Infor LN dialog) --}}
@php
    $ruleHelpId = 'referencePriceImportDialogHelp';
    $benchmarkHelpId = 'benchmarkImportModalHelp';
    $supersedeHelpId = 'referencePriceSupersedeHelp';
@endphp
<dialog class="ui-native-dialog ui-infor-dialog" id="referencePriceImportDialog" aria-labelledby="referencePriceImportDialogLabel" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route($prefix.'.rules.import-preview') }}" enctype="multipart/form-data" class="modal-content" id="referencePriceImportForm">
            @csrf
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="referencePriceImportDialogLabel">
                    {{ __($rp.'.rules.dialog_title') }}
                </h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('common.actions.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="file-search" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold">{{ __($rp.'.rules.preview_button') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __($rp.'.cancel') }}</span>
                    </button>
                </div>
                <div class="ui-infor-dialog__commands-group">
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.help') }}"
                        aria-expanded="false"
                        aria-controls="{{ $ruleHelpId }}"
                        data-ui-tooltip="{{ __('table.toolbar.help') }}"
                        data-infor-help-toggle
                    >
                        <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                    </button>
                </div>
            </div>

            <p id="{{ $ruleHelpId }}" class="ui-infor-dialog__help" hidden>{{ __($rp.'.rules.dialog_description') }}</p>

            <div class="modal-body tw:space-y-4">
                <div class="ui-infor-dialog__fields">
                    <label for="ruleImportMode" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __($rp.'.rules.import_mode') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <select name="import_mode" id="ruleImportMode" class="ui-select ui-select--sm" required>
                            <option value="{{ \App\Models\ReferencePriceImport::MODE_REPLACE }}">{{ __($rp.'.rules.mode_replace') }}</option>
                            <option value="{{ \App\Models\ReferencePriceImport::MODE_MERGE }}">{{ __($rp.'.rules.mode_merge') }}</option>
                        </select>
                    </div>

                    <label for="ruleSheetName" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __($rp.'.rules.sheet_name') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <input type="text" name="sheet_name" id="ruleSheetName" value="Kategori" class="ui-input ui-input--sm" required>
                    </div>

                    <label for="referencePriceUploadFile" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __($rp.'.rules.upload_file') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.file-upload
                            variant="infor"
                            name="file"
                            id="referencePriceUploadFile"
                            :label="__($rp.'.rules.upload_file')"
                            :max-size-mb="10"
                            accept=".xlsx"
                            required
                        />
                    </div>
                </div>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __($rp.'.rules.upload_file') }}</span>
                <span>XLSX (10 MB)</span>
            </div>
        </form>
    </div>
</dialog>

{{-- MODAL: Import Historical Benchmark Prices (Infor LN dialog) --}}
<dialog
    class="ui-native-dialog ui-infor-dialog"
    id="benchmarkImportModal"
    aria-labelledby="benchmarkImportModalLabel"
    closedby="any"
    style="--ui-dialog-max-width: 42rem;"
>
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form
            method="POST"
            action="{{ route($prefix.'.benchmark.import-preview') }}"
            enctype="multipart/form-data"
            class="modal-content"
            id="benchmarkImportForm"
            aria-labelledby="benchmarkImportModalLabel"
            data-async-submit
            data-async-summary-skip-file-errors="true"
        >
            @csrf
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="benchmarkImportModalLabel">{{ __($rp.'.historical_import.dialog_title') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__($rp.'.cancel')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="file-search" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold">{{ __($rp.'.historical_import.preview_button') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __($rp.'.cancel') }}</span>
                    </button>
                </div>
                <div class="ui-infor-dialog__commands-group">
                    <a href="{{ route($prefix.'.benchmark.template') }}" download data-no-loader class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="download" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label">{{ __($rp.'.historical_import.download_template') }}</span>
                    </a>
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.help') }}"
                        aria-expanded="false"
                        aria-controls="{{ $benchmarkHelpId }}"
                        data-ui-tooltip="{{ __('table.toolbar.help') }}"
                        data-infor-help-toggle
                    >
                        <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                    </button>
                </div>
            </div>

            <p id="{{ $benchmarkHelpId }}" class="ui-infor-dialog__help" hidden>{{ __($rp.'.historical_import.dialog_description') }} {{ __($rp.'.historical_import.template_callout') }}</p>

            <div class="modal-body tw:space-y-4">
                <div data-async-error-summary hidden></div>

                <div class="ui-infor-dialog__fields">
                    <label for="benchmarkImportMode" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __($rp.'.historical_import.import_mode') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <select name="import_mode" id="benchmarkImportMode" class="ui-select ui-select--sm" required>
                            <option value="{{ \App\Models\ReferencePriceImport::MODE_MERGE }}">{{ __($rp.'.historical_import.mode_merge') }}</option>
                            <option value="{{ \App\Models\ReferencePriceImport::MODE_REPLACE }}">{{ __($rp.'.historical_import.mode_replace') }}</option>
                        </select>
                    </div>

                    <label for="benchmarkSheetName" class="ui-infor-dialog__label">
                        {{ __($rp.'.historical_import.sheet_name') }}:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <input
                            type="text"
                            name="sheet_name"
                            id="benchmarkSheetName"
                            class="ui-input ui-input--sm"
                            placeholder="{{ __($rp.'.historical_import.sheet_name_placeholder') }}"
                            aria-describedby="benchmarkSheetNameHelp"
                            maxlength="50"
                            autocorrect="off"
                            autocapitalize="none"
                            spellcheck="false"
                        >
                        <p id="benchmarkSheetNameHelp" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __($rp.'.historical_import.sheet_name_help') }}</p>
                    </div>

                    <label for="benchmarkUploadFile" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __($rp.'.historical_import.upload_file') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.file-upload
                            variant="infor"
                            name="file"
                            id="benchmarkUploadFile"
                            :label="__($rp.'.historical_import.upload_file')"
                            :helper="__($rp.'.historical_import.upload_helper')"
                            :max-size-mb="10"
                            accept=".xlsx,.csv"
                            :allowed-extensions="['xlsx', 'csv']"
                            required
                        />
                    </div>
                </div>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __($rp.'.historical_import.upload_file') }}</span>
                <span>XLSX / CSV (10 MB)</span>
            </div>
        </form>
    </div>
</dialog>

{{-- MODAL: Add Category --}}
<dialog class="ui-native-dialog ui-infor-dialog" id="referencePriceAddCategoryModal" aria-labelledby="addCatModalLabel" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route($prefix.'.rules.category.save') }}" class="modal-content" id="referencePriceAddCategoryForm">
            @csrf
            <input type="hidden" name="form_mode" value="create">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="addCatModalLabel">{{ __($rp.'.rules.add_category') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('common.actions.close')" data-ui-modal-close />
            </div>
            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <span class="ui-ag-command__label tw:font-bold">{{ __($rp.'.save') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __($rp.'.cancel') }}</span>
                    </button>
                </div>
            </div>
            <div class="modal-body tw:space-y-4">
                @if(session('error') && old('form_mode') === 'create')
                    <x-ui.alert tone="error" class="tw:mb-0">{{ session('error') }}</x-ui.alert>
                @endif
                <div class="ui-infor-dialog__fields">
                    <label for="addCatKey" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __($rp.'.rules.category_key') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control"><input type="text" name="category_key" id="addCatKey" class="ui-input ui-input--sm" value="{{ old('form_mode') === 'create' ? old('category_key') : '' }}" placeholder="{{ __($rp.'.rules.category_example_placeholder') }}" required></div>

                    <label for="addCatName" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __($rp.'.rules.category_name') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control"><input type="text" name="category_name" id="addCatName" class="ui-input ui-input--sm" value="{{ old('form_mode') === 'create' ? old('category_name') : '' }}" placeholder="{{ __($rp.'.rules.category_example_placeholder') }}" required></div>

                    <label for="addCatMin" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __($rp.'.rules.dimension_min') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control"><input type="number" name="dimension_min" id="addCatMin" class="ui-input ui-input--sm ui-tabular-nums" value="{{ old('form_mode') === 'create' ? old('dimension_min') : '' }}" min="1" required></div>

                    <label for="addCatMax" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __($rp.'.rules.dimension_max') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control"><input type="number" name="dimension_max" id="addCatMax" class="ui-input ui-input--sm ui-tabular-nums" value="{{ old('form_mode') === 'create' ? old('dimension_max') : '' }}" min="1" required></div>
                </div>
            </div>
            <div class="ui-infor-dialog__statusbar">
                <span>{{ __($rp.'.rules.add_category') }}</span>
                <span>{{ __($rp.'.rules.category_key') }}</span>
            </div>
        </form>
    </div>
</dialog>

{{-- MODAL: Edit Category --}}
<dialog class="ui-native-dialog ui-infor-dialog" id="referencePriceEditCategoryModal" aria-labelledby="editCatModalLabel" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route($prefix.'.rules.category.save') }}" class="modal-content" id="referencePriceEditCategoryForm">
            @csrf
            <input type="hidden" name="form_mode" value="edit">
            <input type="hidden" name="rule_id" id="editRuleId" value="{{ old('form_mode') === 'edit' ? old('rule_id') : '' }}">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="editCatModalLabel">{{ __($rp.'.rules.edit_category') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('common.actions.close')" data-ui-modal-close />
            </div>
            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <span class="ui-ag-command__label tw:font-bold">{{ __($rp.'.save') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __($rp.'.cancel') }}</span>
                    </button>
                </div>
            </div>
            <div class="modal-body tw:space-y-4">
                @if(session('error') && old('form_mode') === 'edit')
                    <x-ui.alert tone="error" class="tw:mb-0">{{ session('error') }}</x-ui.alert>
                @endif
                <div class="ui-infor-dialog__fields">
                    <label for="editCatKey" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __($rp.'.rules.category_key') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control"><input type="text" name="category_key" id="editCatKey" class="ui-input ui-input--sm" value="{{ old('form_mode') === 'edit' ? old('category_key') : '' }}" required></div>

                    <label for="editCatName" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __($rp.'.rules.category_name') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control"><input type="text" name="category_name" id="editCatName" class="ui-input ui-input--sm" value="{{ old('form_mode') === 'edit' ? old('category_name') : '' }}" required></div>

                    <label for="editCatMin" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __($rp.'.rules.dimension_min') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control"><input type="number" name="dimension_min" id="editCatMin" class="ui-input ui-input--sm ui-tabular-nums" value="{{ old('form_mode') === 'edit' ? old('dimension_min') : '' }}" min="1" required></div>

                    <label for="editCatMax" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __($rp.'.rules.dimension_max') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control"><input type="number" name="dimension_max" id="editCatMax" class="ui-input ui-input--sm ui-tabular-nums" value="{{ old('form_mode') === 'edit' ? old('dimension_max') : '' }}" min="1" required></div>
                </div>
            </div>
            <div class="ui-infor-dialog__statusbar">
                <span>{{ __($rp.'.rules.edit_category') }}</span>
                <span>{{ __($rp.'.rules.category_key') }}</span>
            </div>
        </form>
    </div>
</dialog>

@if(\App\Support\Procurement\ProcurementFeatures::legacyReferencePriceWritesEnabled())
{{-- Legacy Modals (Create, Supersede, Void, Notes) --}}
<dialog class="ui-native-dialog ui-infor-dialog" id="referencePriceCreateModal" aria-labelledby="referencePriceCreateTitle" closedby="any" style="--ui-dialog-max-width: 42rem;">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route($prefix.'.store') }}" class="modal-content">
            @csrf
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="referencePriceCreateTitle">{{ __($rp.'.add') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__($rp.'.cancel')" data-ui-modal-close />
            </div>
            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <span class="ui-ag-command__label tw:font-bold">{{ __($rp.'.save') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __($rp.'.cancel') }}</span>
                    </button>
                </div>
            </div>
            <div class="modal-body tw:space-y-4">
                <div class="ui-infor-dialog__fields">
                    <label id="referencePriceMaterialCode-label" for="referencePriceMaterialCode" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __($rp.'.material_code') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.browse-field
                            entity="materials"
                            name="material_code"
                            id="referencePriceMaterialCode"
                            mode="select"
                            value-key="code"
                            :value="old('material_code', '')"
                            :display-value="old('material_code', '')"
                            :placeholder="__($rp.'.search_placeholder')"
                            :required="true"
                            :input-class="$errors->has('material_code') ? 'is-invalid' : ''"
                        />
                    </div>

                    <label for="referencePriceShape" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __($rp.'.shape') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <select name="shape" id="referencePriceShape" class="ui-select ui-select--sm" required>
                            <option value="">{{ __($rp.'.all_shapes') }}</option>
                            @foreach($shapes as $shape)<option value="{{ $shape }}" @selected(old('shape') === $shape)>{{ $shape }}</option>@endforeach
                        </select>
                    </div>

                    <label for="referencePriceDimMin" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __($rp.'.dimension_min') }} <span class="tw:text-error" aria-hidden="true">*</span>:
                    </label>
                    <div class="ui-infor-dialog__control tw:grid tw:grid-cols-2 tw:gap-2">
                        <input name="dimension_min" id="referencePriceDimMin" type="number" step="1" min="1" class="ui-input ui-input--sm ui-tabular-nums" value="{{ old('dimension_min') }}" aria-label="{{ __($rp.'.dimension_min') }}" required>
                        <input name="dimension_max" id="referencePriceDimMax" type="number" step="1" min="1" class="ui-input ui-input--sm ui-tabular-nums" value="{{ old('dimension_max') }}" aria-label="{{ __($rp.'.dimension_max') }}" placeholder="{{ __($rp.'.dimension_max') }}" required>
                    </div>

                    <label for="referencePriceCurrency" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __($rp.'.price_per_kg') }} <span class="tw:text-error" aria-hidden="true">*</span>:
                    </label>
                    <div class="ui-infor-dialog__control tw:grid tw:grid-cols-[7rem_minmax(0,1fr)] tw:gap-2">
                        <select name="currency" id="referencePriceCurrency" class="ui-select ui-select--sm" aria-label="{{ __($rp.'.currency') }}" required>
                            @foreach($currencies as $currency)<option value="{{ $currency }}" @selected(old('currency', 'USD') === $currency)>{{ $currency }}</option>@endforeach
                        </select>
                        <input name="price_per_kg" id="referencePricePerKg" type="number" step="0.0001" min="0.0001" class="ui-input ui-input--sm ui-tabular-nums" value="{{ old('price_per_kg') }}" aria-label="{{ __($rp.'.price_per_kg') }}" required>
                    </div>

                    <label for="referencePriceValidFrom" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __($rp.'.valid_from') }} <span class="tw:text-error" aria-hidden="true">*</span>:
                    </label>
                    <div class="ui-infor-dialog__control tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-2">
                        <x-ui.date-picker name="valid_from" id="referencePriceValidFrom" :value="old('valid_from', now()->toDateString())" required size="sm" />
                        <x-ui.date-picker name="valid_until" id="referencePriceValidUntil" :value="old('valid_until')" :helper="__($rp.'.open_ended')" size="sm" />
                    </div>

                    <label for="referencePriceNotes" class="ui-infor-dialog__label">{{ __($rp.'.notes') }}:</label>
                    <div class="ui-infor-dialog__control">
                        <textarea name="notes" id="referencePriceNotes" class="ui-textarea" rows="2" maxlength="1000">{{ old('notes') }}</textarea>
                    </div>
                </div>
            </div>
            <div class="ui-infor-dialog__statusbar">
                <span>{{ __($rp.'.add') }}</span>
                <span>{{ __($rp.'.material_code') }}</span>
            </div>
        </form>
    </div>
</dialog>

<dialog class="ui-native-dialog ui-infor-dialog" id="referencePriceSupersedeModal" aria-labelledby="referencePriceSupersedeTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="" class="modal-content" data-reference-price-form>
            @csrf
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="referencePriceSupersedeTitle" data-title-template="{{ __($rp.'.supersede_title', ['material' => '__MATERIAL__']) }}">{{ __($rp.'.supersede') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__($rp.'.cancel')" data-ui-modal-close />
            </div>
            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <span class="ui-ag-command__label tw:font-bold">{{ __($rp.'.save') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __($rp.'.cancel') }}</span>
                    </button>
                </div>
                <div class="ui-infor-dialog__commands-group">
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.help') }}"
                        aria-expanded="false"
                        aria-controls="{{ $supersedeHelpId }}"
                        data-ui-tooltip="{{ __('table.toolbar.help') }}"
                        data-infor-help-toggle
                    >
                        <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                    </button>
                </div>
            </div>
            <p id="{{ $supersedeHelpId }}" class="ui-infor-dialog__help" hidden>{{ __($rp.'.supersede_help') }}</p>
            <div class="modal-body tw:space-y-4">
                <div class="ui-infor-dialog__fields">
                    <label for="supersedePrice" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __($rp.'.price_per_kg') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control"><input name="price_per_kg" id="supersedePrice" type="number" step="0.0001" min="0.0001" class="ui-input ui-input--sm ui-tabular-nums" required></div>

                    <label for="supersedeValidFrom" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __($rp.'.valid_from') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control"><x-ui.date-picker name="valid_from" id="supersedeValidFrom" required size="sm" /></div>

                    <label for="supersedeValidUntil" class="ui-infor-dialog__label">{{ __($rp.'.valid_until') }}:</label>
                    <div class="ui-infor-dialog__control"><x-ui.date-picker name="valid_until" id="supersedeValidUntil" :helper="__($rp.'.open_ended')" size="sm" /></div>

                    <label for="supersedeNotes" class="ui-infor-dialog__label">{{ __($rp.'.notes') }}:</label>
                    <div class="ui-infor-dialog__control"><textarea name="notes" id="supersedeNotes" class="ui-textarea" rows="2" maxlength="1000"></textarea></div>
                </div>
            </div>
            <div class="ui-infor-dialog__statusbar">
                <span>{{ __($rp.'.supersede') }}</span>
                <span>{{ __($rp.'.price_per_kg') }}</span>
            </div>
        </form>
    </div>
</dialog>

<dialog class="ui-native-dialog ui-infor-dialog" id="referencePriceVoidModal" aria-labelledby="referencePriceVoidTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="" class="modal-content" data-reference-price-form>
            @csrf
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="referencePriceVoidTitle" data-title-template="{{ __($rp.'.void_title', ['material' => '__MATERIAL__']) }}">{{ __($rp.'.void') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__($rp.'.cancel')" data-ui-modal-close />
            </div>
            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="ban" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold">{{ __($rp.'.void') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __($rp.'.cancel') }}</span>
                    </button>
                </div>
            </div>
            <div class="modal-body tw:space-y-4">
                <div class="ui-infor-dialog__fields">
                    <label for="voidReason" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __($rp.'.void_reason') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control"><textarea name="void_reason" id="voidReason" class="ui-textarea" rows="3" required minlength="3" maxlength="1000"></textarea></div>
                </div>
            </div>
            <div class="ui-infor-dialog__statusbar">
                <span>{{ __($rp.'.void') }}</span>
                <span>{{ __($rp.'.void_reason') }}</span>
            </div>
        </form>
    </div>
</dialog>

<dialog class="ui-native-dialog ui-infor-dialog" id="referencePriceNotesModal" aria-labelledby="referencePriceNotesTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="" class="modal-content" data-reference-price-form>
            @csrf
            @method('PATCH')
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="referencePriceNotesTitle">{{ __($rp.'.edit_notes') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__($rp.'.cancel')" data-ui-modal-close />
            </div>
            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <span class="ui-ag-command__label tw:font-bold">{{ __($rp.'.save') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __($rp.'.cancel') }}</span>
                    </button>
                </div>
            </div>
            <div class="modal-body tw:space-y-4">
                <div class="ui-infor-dialog__fields">
                    <label for="notesValue" class="ui-infor-dialog__label">{{ __($rp.'.notes') }}:</label>
                    <div class="ui-infor-dialog__control"><textarea name="notes" id="notesValue" class="ui-textarea" rows="3" maxlength="1000"></textarea></div>
                </div>
            </div>
            <div class="ui-infor-dialog__statusbar">
                <span>{{ __($rp.'.edit_notes') }}</span>
                <span>{{ __($rp.'.notes') }}</span>
            </div>
        </form>
    </div>
</dialog>
@endif

@push('scripts')
<script>
(function () {
    const boot = function () {
        // Prevent old() values from bleeding across Add Category, Edit Category, and Legacy modals
        const oldFormMode = @js(old('form_mode'));
        const hasLegacyMaterialOld = @js(old('material_code') !== null);
        if (oldFormMode !== 'create') {
            ['addCatKey', 'addCatName', 'addCatMin', 'addCatMax'].forEach(function (id) {
                const el = document.getElementById(id);
                if (el) el.value = '';
            });
        }
        if (!hasLegacyMaterialOld) {
            ['referencePriceDimMin', 'referencePriceDimMax'].forEach(function (id) {
                const el = document.getElementById(id);
                if (el) el.value = '';
            });
        }

        // Populate Edit Category modal cleanly on adasi:modal-show (supports click, keyboard, and programmatic opens)
        const editCategoryModal = document.getElementById('referencePriceEditCategoryModal');
        if (editCategoryModal) {
            editCategoryModal.addEventListener('adasi:modal-show', function (event) {
                const btn = event.relatedTarget || event.detail?.relatedTarget;
                if (!btn) return;
                const ruleIdInput = document.getElementById('editRuleId');
                const keyInput = document.getElementById('editCatKey');
                const nameInput = document.getElementById('editCatName');
                const minInput = document.getElementById('editCatMin');
                const maxInput = document.getElementById('editCatMax');
                if (ruleIdInput) ruleIdInput.value = btn.getAttribute('data-rule-id') || '';
                if (keyInput) keyInput.value = btn.getAttribute('data-category-key') || '';
                if (nameInput) nameInput.value = btn.getAttribute('data-category-name') || '';
                if (minInput) minInput.value = btn.getAttribute('data-dimension-min') || '';
                if (maxInput) maxInput.value = btn.getAttribute('data-dimension-max') || '';
            });
        }

        // Event delegation for Toggle Category status trigger
        document.addEventListener('click', function (event) {
            const trigger = event.target.closest('[data-toggle-category-trigger]');
            if (!trigger) return;
            event.preventDefault();

            const form = trigger.closest('form');
            if (!form) return;

            const actionType = form.dataset.toggleConfirm;
            const key = form.dataset.categoryKey || '';
            const isDeactivate = actionType === 'deactivate';

            const title = isDeactivate
                ? @js(__('materials.reference_prices.rules.action_deactivate', ['key' => '__KEY__'])).replace('__KEY__', key)
                : @js(__('materials.reference_prices.rules.action_activate', ['key' => '__KEY__'])).replace('__KEY__', key);

            const text = isDeactivate
                ? @js(__('materials.reference_prices.rules.toggle_confirm_deactivate', ['key' => '__KEY__'])).replace('__KEY__', key)
                : @js(__('materials.reference_prices.rules.toggle_confirm_activate', ['key' => '__KEY__'])).replace('__KEY__', key);

            const confirmText = isDeactivate
                ? @js(__('materials.reference_prices.rules.status_inactive'))
                : @js(__('materials.reference_prices.rules.status_active'));

            const cancelText = @js(__('common.actions.cancel'));

            const submitToggleForm = function () {
                if (window.AdasiButton && typeof window.AdasiButton.startLoading === 'function') {
                    window.AdasiButton.startLoading(trigger);
                }
                try {
                    if (window.parent !== window && window.parent?.location?.origin === window.location.origin) {
                        window.parent.AdasiWorkspaceShell?.notifyMutation?.(window);
                    }
                } catch {}
                HTMLFormElement.prototype.submit.call(form);
            };

            if (window.AdasiAlert && typeof window.AdasiAlert.confirm === 'function') {
                const ask = isDeactivate ? window.AdasiAlert.confirmDanger : window.AdasiAlert.confirm;
                ask({
                    title: title,
                    text: text,
                    confirmText: confirmText,
                    cancelText: cancelText,
                }).then(function (result) {
                    if (result && result.isConfirmed) {
                        submitToggleForm();
                    }
                });
            } else if (window.confirm(title + '\n\n' + text)) {
                submitToggleForm();
            }
        });

        // Event delegation for Delete Category trigger
        document.addEventListener('click', function (event) {
            const trigger = event.target.closest('[data-delete-category-trigger]');
            if (!trigger) return;
            event.preventDefault();

            const form = trigger.closest('form[data-delete-category-form]');
            if (!form) return;

            const key = form.dataset.categoryKey || '';
            const name = form.dataset.categoryName || key;
            const title = @js(__('materials.reference_prices.rules.delete_confirm_title', ['key' => '__KEY__'])).replace('__KEY__', key);
            const text = @js(__('materials.reference_prices.rules.delete_confirm_text', ['key' => '__KEY__', 'name' => '__NAME__']))
                .replace('__KEY__', key)
                .replace('__NAME__', name);
            const confirmText = @js(__('purchasing.audit_ui.confirm_delete'));
            const cancelText = @js(__('common.actions.cancel'));

            const submitDeleteForm = function () {
                if (window.AdasiButton && typeof window.AdasiButton.startLoading === 'function') {
                    window.AdasiButton.startLoading(trigger);
                }
                try {
                    if (window.parent !== window && window.parent?.location?.origin === window.location.origin) {
                        window.parent.AdasiWorkspaceShell?.notifyMutation?.(window);
                    }
                } catch {}
                HTMLFormElement.prototype.submit.call(form);
            };

            if (window.AdasiAlert && typeof window.AdasiAlert.confirmDanger === 'function') {
                window.AdasiAlert.confirmDanger({
                    title: title,
                    text: text,
                    confirmText: confirmText,
                    cancelText: cancelText,
                }).then(function (result) {
                    if (result && result.isConfirmed) {
                        submitDeleteForm();
                    }
                });
            } else if (window.confirm(title + '\n\n' + text)) {
                submitDeleteForm();
            }
        });

        // Event delegation for Legacy modals (supersede, void, notes)
        document.addEventListener('adasi:modal-show', function (event) {
            const trigger = event.relatedTarget || event.detail?.relatedTarget;
            const modal = event.target;
            const form = modal ? modal.querySelector('[data-reference-price-form]') : null;
            if (!trigger || !form) return;

            if (trigger.dataset.action) {
                form.action = trigger.dataset.action;
            }
            const title = modal.querySelector('[data-title-template]');
            if (title && trigger.dataset.material) {
                title.textContent = title.dataset.titleTemplate.replace('__MATERIAL__', trigger.dataset.material);
            }
            const notes = form.querySelector('#notesValue');
            if (notes && trigger.dataset.notes !== undefined) {
                notes.value = trigger.dataset.notes || '';
            }
        });

        // Event delegation for Delete Imported Historical Benchmark line trigger
        document.addEventListener('click', function (event) {
            const trigger = event.target.closest('[data-delete-benchmark-trigger]');
            if (!trigger) return;
            event.preventDefault();

            const form = trigger.closest('form[data-delete-benchmark-form]');
            if (!form) return;

            const po = form.dataset.poNumber || '';
            const material = form.dataset.materialName || '';
            const title = @js(__('materials.reference_prices.historical_import.delete_confirm_title', ['po' => '__PO__'])).replace('__PO__', po);
            const text = @js(__('materials.reference_prices.historical_import.delete_confirm_text', ['po' => '__PO__', 'material' => '__MATERIAL__']))
                .replace('__PO__', po)
                .replace('__MATERIAL__', material);
            const confirmText = @js(__('purchasing.audit_ui.confirm_delete'));
            const cancelText = @js(__('common.actions.cancel'));

            const submitDeleteBenchmarkForm = function () {
                if (window.AdasiButton && typeof window.AdasiButton.startLoading === 'function') {
                    window.AdasiButton.startLoading(trigger);
                }
                try {
                    if (window.parent !== window && window.parent?.location?.origin === window.location.origin) {
                        window.parent.AdasiWorkspaceShell?.notifyMutation?.(window);
                    }
                } catch {}
                HTMLFormElement.prototype.submit.call(form);
            };

            if (window.AdasiAlert && typeof window.AdasiAlert.confirmDanger === 'function') {
                window.AdasiAlert.confirmDanger({
                    title: title,
                    text: text,
                    confirmText: confirmText,
                    cancelText: cancelText,
                }).then(function (result) {
                    if (result && result.isConfirmed) {
                        submitDeleteBenchmarkForm();
                    }
                });
            } else if (window.confirm(title + '\n\n' + text)) {
                submitDeleteBenchmarkForm();
            }
        });

        // Handle AG Grid modal-based row actions (Edit Rule, Edit Notes, Supersede, Void)
        const workspace = document.getElementById('referencePricesWorkspace');
        if (workspace && !workspace.dataset.rpGridActionBound) {
            workspace.dataset.rpGridActionBound = '1';
            workspace.addEventListener('adasi:ag-grid:action', function (event) {
                const actionKey = event.detail?.action?.key;
                const meta = event.detail?.rowData?.meta || {};
                const triggerEl = event.detail?.triggerEl || event.detail?.buttonEl || null;
                if (actionKey === 'edit_rule') {
                    event.preventDefault();
                    const ruleIdInput = document.getElementById('editRuleId');
                    const keyInput = document.getElementById('editCatKey');
                    const nameInput = document.getElementById('editCatName');
                    const minInput = document.getElementById('editCatMin');
                    const maxInput = document.getElementById('editCatMax');
                    if (ruleIdInput) ruleIdInput.value = meta.rule_id ?? '';
                    if (keyInput) keyInput.value = meta.category_key ?? '';
                    if (nameInput) nameInput.value = meta.category_name ?? '';
                    if (minInput) minInput.value = meta.dimension_min ?? '';
                    if (maxInput) maxInput.value = meta.dimension_max ?? '';
                    const modal = document.getElementById('referencePriceEditCategoryModal');
                    if (modal) window.AdasiModal?.getOrCreateInstance?.(modal)?.show(triggerEl);
                    return;
                }
                if (actionKey === 'edit_notes' || actionKey === 'supersede_price' || actionKey === 'void_price') {
                    event.preventDefault();
                    const modalId = actionKey === 'edit_notes'
                        ? 'referencePriceNotesModal'
                        : (actionKey === 'supersede_price' ? 'referencePriceSupersedeModal' : 'referencePriceVoidModal');
                    const modal = document.getElementById(modalId);
                    if (!modal) return;
                    const form = modal.querySelector('[data-reference-price-form]');
                    const targetUrl = actionKey === 'edit_notes'
                        ? meta.notes_url
                        : (actionKey === 'supersede_price' ? meta.supersede_url : meta.void_url);
                    if (form && targetUrl) form.action = targetUrl;
                    const title = modal.querySelector('[data-title-template]');
                    if (title && meta.material_code) {
                        title.textContent = title.dataset.titleTemplate.replace('__MATERIAL__', meta.material_code);
                    }
                    const notesInput = modal.querySelector('#notesValue');
                    if (notesInput && actionKey === 'edit_notes') {
                        notesInput.value = meta.notes || '';
                    }
                    window.AdasiModal?.getOrCreateInstance?.(modal)?.show(triggerEl);
                }
            });
            workspace.addEventListener('click', function (event) {
                const dialogTrigger = event.target.closest('[data-open-ui-dialog]');
                if (!dialogTrigger) return;
                const dialogName = dialogTrigger.getAttribute('data-open-ui-dialog');
                if (!dialogName) return;
                const targetDialog = document.getElementById(dialogName);
                if (targetDialog?.tagName === 'DIALOG') {
                    window.AdasiModal?.getOrCreateInstance?.(targetDialog)?.show(dialogTrigger);
                } else {
                    window.dispatchEvent(new CustomEvent('open-ui-dialog', { detail: dialogName }));
                }
            });
        }

        @if(($errors->any() || session('error')) && old('form_mode') === 'create')
        window.AdasiModal?.getOrCreateInstance?.(document.getElementById('referencePriceAddCategoryModal'))?.show();
        @elseif(($errors->any() || session('error')) && old('form_mode') === 'edit')
        window.AdasiModal?.getOrCreateInstance?.(document.getElementById('referencePriceEditCategoryModal'))?.show();
        @elseif($errors->any() && old('material_code') !== null && \App\Support\Procurement\ProcurementFeatures::legacyReferencePriceWritesEnabled())
        window.AdasiModal?.getOrCreateInstance?.(document.getElementById('referencePriceCreateModal'))?.show();
        @endif
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot, { once: true });
    } else {
        boot();
    }
})();
</script>
@endpush
@endsection
