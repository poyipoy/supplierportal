@extends('layouts.app')
@section('title', __($rp.'.title'))
@section('page-title', __($rp.'.title'))

@php
    $rp = $rp ?? 'materials.reference_prices';
    $prefix = $prefix ?? (request()->user()?->role === 'admin' ? 'admin.reference-prices' : 'purchasing.master-data.reference-prices');
@endphp

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header :title="__($rp.'.title')" :description="__($rp.'.description')" :eyebrow="__('navigation.master_data')">
        <x-slot:actions>
            <span data-reference-prices-rules-action @if($activeTab !== 'rules') hidden @endif class="tw:inline-flex tw:items-center tw:gap-2">
                <x-ui.button type="button" size="sm" variant="outline" data-ui-modal-open="#referencePriceAddCategoryModal">
                    <x-ui.icon name="plus" size="sm" />
                    <span>{{ __($rp.'.rules.add_category') }}</span>
                </x-ui.button>
                <x-ui.button type="button" size="sm" variant="primary" @click="$dispatch('open-ui-dialog', 'referencePriceImportDialog')">
                    <x-ui.icon name="upload" size="sm" />
                    <span>{{ __($rp.'.rules.import_excel') }}</span>
                </x-ui.button>
            </span>
            <span data-reference-prices-benchmark-action @if($activeTab !== 'benchmark' && $activeTab !== 'historical') hidden @endif class="tw:inline-flex tw:items-center tw:gap-2">
                <x-ui.button variant="outline" size="sm" :href="route($prefix.'.benchmark.template')" download data-no-loader>
                    <x-ui.icon name="download" size="sm" />
                    <span>{{ __($rp.'.historical_import.download_template') }}</span>
                </x-ui.button>
                <x-ui.button type="button" size="sm" variant="primary" data-ui-modal-open="#benchmarkImportModal">
                    <x-ui.icon name="upload" size="sm" />
                    <span>{{ __($rp.'.historical_import.import_button') }}</span>
                </x-ui.button>
            </span>
            <span data-reference-prices-legacy-action @if($activeTab !== 'legacy') hidden @endif>
                <x-ui.button type="button" size="sm" variant="primary" data-ui-modal-open="#referencePriceCreateModal">
                    <x-ui.icon name="plus" size="sm" />
                    <span>{{ __($rp.'.add') }}</span>
                </x-ui.button>
            </span>
        </x-slot:actions>
    </x-ui.page-header>

    <div id="referencePricesWorkspace" class="tw:grid tw:min-w-0 tw:gap-6" data-server-tabs-container>
        <nav class="tw:inline-flex tw:w-full tw:sm:w-auto tw:gap-1.5 tw:overflow-x-auto tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface-container tw:p-1.5 tw:shadow-ui-surface" data-server-tabs-nav aria-label="{{ __($rp.'.title') }}">
            @include('purchasing.reference-prices._tabs')
        </nav>
        <div class="tw:min-w-0 tw:max-w-full" data-server-tabs-content>
            @include('purchasing.reference-prices._content')
        </div>
    </div>
</div>

{{-- DIALOG: Import Excel (Shared Component) --}}
<x-ui.dialog name="referencePriceImportDialog" maxWidth="lg" :title="__($rp.'.rules.dialog_title')" :description="__($rp.'.rules.dialog_description')">
    <form method="POST" action="{{ route($prefix.'.rules.import-preview') }}" enctype="multipart/form-data" class="tw:grid tw:gap-4">
        @csrf
        <x-ui.select name="import_mode" :label="__($rp.'.rules.import_mode')" required>
            <option value="{{ \App\Models\ReferencePriceImport::MODE_REPLACE }}">{{ __($rp.'.rules.mode_replace') }}</option>
            <option value="{{ \App\Models\ReferencePriceImport::MODE_MERGE }}">{{ __($rp.'.rules.mode_merge') }}</option>
        </x-ui.select>
        <x-ui.input name="sheet_name" :label="'Worksheet Name'" value="Kategori" required />
        <x-ui.file-upload
            name="file"
            id="referencePriceUploadFile"
            :label="__($rp.'.rules.upload_file')"
            :max-size-mb="10"
            accept=".xlsx"
            required
        />
        <div class="tw:flex tw:items-center tw:justify-end tw:gap-2 tw:pt-2">
            <x-ui.button type="button" variant="outline" size="sm" @click="closeDialog()">{{ __($rp.'.cancel') }}</x-ui.button>
            <x-ui.button type="submit" variant="primary" size="sm">
                <x-ui.icon name="file-search" size="sm" />
                <span>{{ __($rp.'.rules.preview_button') }}</span>
            </x-ui.button>
        </div>
    </form>
</x-ui.dialog>

{{-- MODAL: Import Historical Benchmark Prices --}}
<dialog
    class="ui-native-dialog"
    id="benchmarkImportModal"
    aria-labelledby="benchmarkImportModalLabel"
    closedby="any"
    style="--ui-dialog-max-width: 38rem;"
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
            <div class="modal-header tw:items-start">
                <div class="tw:min-w-0">
                    <h2 class="modal-title tw:m-0 tw:text-ui-base tw:font-bold tw:leading-snug" id="benchmarkImportModalLabel">{{ __($rp.'.historical_import.dialog_title') }}</h2>
                    <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">{{ __($rp.'.historical_import.dialog_description') }}</p>
                </div>
                <button type="button" class="btn-close tw:mt-0.5 tw:shrink-0" data-ui-modal-close aria-label="{{ __($rp.'.cancel') }}"></button>
            </div>
            <div class="modal-body tw:grid tw:gap-3">
                <div data-async-error-summary hidden></div>

                <div class="tw:flex tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:px-3 tw:py-2">
                    <span class="tw:min-w-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __($rp.'.historical_import.template_callout') }}</span>
                    <x-ui.button variant="outline" size="sm" :href="route($prefix.'.benchmark.template')" download data-no-loader class="tw:shrink-0">
                        <x-ui.icon name="download" size="sm" />
                        <span>{{ __($rp.'.historical_import.download_template') }}</span>
                    </x-ui.button>
                </div>

                <div class="tw:grid tw:grid-cols-1 tw:gap-3 tw:sm:grid-cols-12 tw:items-start">
                    <div class="tw:min-w-0 tw:sm:col-span-7">
                        <x-ui.select name="import_mode" id="benchmarkImportMode" :label="__($rp.'.historical_import.import_mode')" required>
                            <option value="{{ \App\Models\ReferencePriceImport::MODE_MERGE }}">{{ __($rp.'.historical_import.mode_merge') }}</option>
                            <option value="{{ \App\Models\ReferencePriceImport::MODE_REPLACE }}">{{ __($rp.'.historical_import.mode_replace') }}</option>
                        </x-ui.select>
                    </div>
                    <div class="tw:min-w-0 tw:sm:col-span-5">
                        <x-ui.input
                            name="sheet_name"
                            id="benchmarkSheetName"
                            :label="__($rp.'.historical_import.sheet_name')"
                            :placeholder="__($rp.'.historical_import.sheet_name_placeholder')"
                            :helper="__($rp.'.historical_import.sheet_name_help')"
                            maxlength="50"
                            autocorrect="off"
                            autocapitalize="none"
                            spellcheck="false"
                        />
                    </div>
                </div>

                <x-ui.file-upload
                    name="file"
                    id="benchmarkUploadFile"
                    class="tw:h-auto"
                    :label="__($rp.'.historical_import.upload_file')"
                    :helper="__($rp.'.historical_import.upload_helper')"
                    :max-size-mb="10"
                    accept=".xlsx,.csv"
                    :allowed-extensions="['xlsx', 'csv']"
                    required
                />
            </div>
            <div class="modal-footer">
                <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-close>{{ __($rp.'.cancel') }}</x-ui.button>
                <x-ui.button type="submit" variant="primary" size="sm">
                    <x-ui.icon name="file-search" size="sm" />
                    <span>{{ __($rp.'.historical_import.preview_button') }}</span>
                </x-ui.button>
            </div>
        </form>
    </div>
</dialog>

{{-- MODAL: Add Category --}}
<dialog class="ui-native-dialog" id="referencePriceAddCategoryModal" aria-labelledby="addCatModalLabel" closedby="any">
    <div class="modal-dialog">
        <form method="POST" action="{{ route($prefix.'.rules.category.save') }}" class="modal-content" id="referencePriceAddCategoryForm">
            @csrf
            <input type="hidden" name="form_mode" value="create">
            <div class="modal-header">
                <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="addCatModalLabel">{{ __($rp.'.rules.add_category') }}</h2>
                <button type="button" class="btn-close" data-ui-modal-close aria-label="Close"></button>
            </div>
            <div class="modal-body tw:grid tw:gap-3">
                @if(session('error') && old('form_mode') === 'create')
                    <x-ui.alert tone="error" class="tw:mb-0">{{ session('error') }}</x-ui.alert>
                @endif
                <x-ui.input name="category_key" id="addCatKey" :label="__($rp.'.rules.category_key')" :value="old('form_mode') === 'create' ? old('category_key') : ''" placeholder="e.g. 701-800" required />
                <x-ui.input name="category_name" id="addCatName" :label="__($rp.'.rules.category_name')" :value="old('form_mode') === 'create' ? old('category_name') : ''" placeholder="e.g. 701-800" required />
                <div class="tw:grid tw:grid-cols-2 tw:gap-2">
                    <x-ui.input type="number" name="dimension_min" id="addCatMin" :label="__($rp.'.rules.dimension_min')" :value="old('form_mode') === 'create' ? old('dimension_min') : ''" min="1" required />
                    <x-ui.input type="number" name="dimension_max" id="addCatMax" :label="__($rp.'.rules.dimension_max')" :value="old('form_mode') === 'create' ? old('dimension_max') : ''" min="1" required />
                </div>
            </div>
            <div class="modal-footer">
                <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-close>{{ __($rp.'.cancel') }}</x-ui.button>
                <x-ui.button type="submit" variant="primary" size="sm">{{ __($rp.'.save') }}</x-ui.button>
            </div>
        </form>
    </div>
</dialog>

{{-- MODAL: Edit Category --}}
<dialog class="ui-native-dialog" id="referencePriceEditCategoryModal" aria-labelledby="editCatModalLabel" closedby="any">
    <div class="modal-dialog">
        <form method="POST" action="{{ route($prefix.'.rules.category.save') }}" class="modal-content" id="referencePriceEditCategoryForm">
            @csrf
            <input type="hidden" name="form_mode" value="edit">
            <input type="hidden" name="rule_id" id="editRuleId" value="{{ old('form_mode') === 'edit' ? old('rule_id') : '' }}">
            <div class="modal-header">
                <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="editCatModalLabel">{{ __($rp.'.rules.edit_category') }}</h2>
                <button type="button" class="btn-close" data-ui-modal-close aria-label="Close"></button>
            </div>
            <div class="modal-body tw:grid tw:gap-3">
                @if(session('error') && old('form_mode') === 'edit')
                    <x-ui.alert tone="error" class="tw:mb-0">{{ session('error') }}</x-ui.alert>
                @endif
                <x-ui.input name="category_key" id="editCatKey" :label="__($rp.'.rules.category_key')" :value="old('form_mode') === 'edit' ? old('category_key') : ''" required />
                <x-ui.input name="category_name" id="editCatName" :label="__($rp.'.rules.category_name')" :value="old('form_mode') === 'edit' ? old('category_name') : ''" required />
                <div class="tw:grid tw:grid-cols-2 tw:gap-2">
                    <x-ui.input type="number" name="dimension_min" id="editCatMin" :label="__($rp.'.rules.dimension_min')" :value="old('form_mode') === 'edit' ? old('dimension_min') : ''" min="1" required />
                    <x-ui.input type="number" name="dimension_max" id="editCatMax" :label="__($rp.'.rules.dimension_max')" :value="old('form_mode') === 'edit' ? old('dimension_max') : ''" min="1" required />
                </div>
            </div>
            <div class="modal-footer">
                <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-close>{{ __($rp.'.cancel') }}</x-ui.button>
                <x-ui.button type="submit" variant="primary" size="sm">{{ __($rp.'.save') }}</x-ui.button>
            </div>
        </form>
    </div>
</dialog>

{{-- Legacy Modals (Create, Supersede, Void, Notes) --}}
<dialog class="ui-native-dialog" id="referencePriceCreateModal" aria-labelledby="referencePriceCreateTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="{{ route($prefix.'.store') }}" class="modal-content">
            @csrf
            <div class="modal-header">
                <h2 class="modal-title tw:text-ui-base tw:font-bold" id="referencePriceCreateTitle">{{ __($rp.'.add') }}</h2>
                <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __($rp.'.cancel') }}"></button>
            </div>
            <div class="modal-body tw:grid tw:gap-3">
                <x-ui.searchable-select name="material_code" id="referencePriceMaterialCode" :label="__($rp.'.material_code')" :options="$materialOptions" required :placeholder="__($rp.'.search_placeholder')" />
                <x-ui.select name="shape" id="referencePriceShape" :label="__($rp.'.shape')" required>
                    <option value="">{{ __($rp.'.all_shapes') }}</option>
                    @foreach($shapes as $shape)<option value="{{ $shape }}" @selected(old('shape') === $shape)>{{ $shape }}</option>@endforeach
                </x-ui.select>
                <div class="tw:grid tw:grid-cols-2 tw:gap-2">
                    <x-ui.input name="dimension_min" id="referencePriceDimMin" type="number" step="1" min="1" :label="__($rp.'.dimension_min')" :value="old('dimension_min')" required />
                    <x-ui.input name="dimension_max" id="referencePriceDimMax" type="number" step="1" min="1" :label="__($rp.'.dimension_max')" :value="old('dimension_max')" required />
                </div>
                <div class="tw:grid tw:grid-cols-2 tw:gap-2">
                    <x-ui.select name="currency" id="referencePriceCurrency" :label="__($rp.'.currency')" required>
                        @foreach($currencies as $currency)<option value="{{ $currency }}" @selected(old('currency', 'USD') === $currency)>{{ $currency }}</option>@endforeach
                    </x-ui.select>
                    <x-ui.input name="price_per_kg" id="referencePricePerKg" type="number" step="0.0001" min="0.0001" :label="__($rp.'.price_per_kg')" :value="old('price_per_kg')" required />
                </div>
                <div class="tw:grid tw:grid-cols-2 tw:gap-2">
                    <x-ui.date-picker name="valid_from" id="referencePriceValidFrom" :label="__($rp.'.valid_from')" :value="old('valid_from', now()->toDateString())" required />
                    <x-ui.date-picker name="valid_until" id="referencePriceValidUntil" :label="__($rp.'.valid_until')" :value="old('valid_until')" :helper="__($rp.'.open_ended')" />
                </div>
                <x-ui.textarea name="notes" id="referencePriceNotes" :label="__($rp.'.notes')" rows="2" maxlength="1000">{{ old('notes') }}</x-ui.textarea>
            </div>
            <div class="modal-footer">
                <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-close>{{ __($rp.'.cancel') }}</x-ui.button>
                <x-ui.button type="submit" variant="primary" size="sm">{{ __($rp.'.save') }}</x-ui.button>
            </div>
        </form>
    </div>
</dialog>

<dialog class="ui-native-dialog" id="referencePriceSupersedeModal" aria-labelledby="referencePriceSupersedeTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="" class="modal-content" data-reference-price-form>
            @csrf
            <div class="modal-header">
                <h2 class="modal-title tw:text-ui-base tw:font-bold" id="referencePriceSupersedeTitle" data-title-template="{{ __($rp.'.supersede_title', ['material' => '__MATERIAL__']) }}">{{ __($rp.'.supersede') }}</h2>
                <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __($rp.'.cancel') }}"></button>
            </div>
            <div class="modal-body tw:grid tw:gap-3">
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __($rp.'.supersede_help') }}</p>
                <x-ui.input name="price_per_kg" id="supersedePrice" type="number" step="0.0001" min="0.0001" :label="__($rp.'.price_per_kg')" required />
                <x-ui.date-picker name="valid_from" id="supersedeValidFrom" :label="__($rp.'.valid_from')" required />
                <x-ui.date-picker name="valid_until" id="supersedeValidUntil" :label="__($rp.'.valid_until')" :helper="__($rp.'.open_ended')" />
                <x-ui.textarea name="notes" id="supersedeNotes" :label="__($rp.'.notes')" rows="2" maxlength="1000" />
            </div>
            <div class="modal-footer">
                <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-close>{{ __($rp.'.cancel') }}</x-ui.button>
                <x-ui.button type="submit" variant="primary" size="sm">{{ __($rp.'.save') }}</x-ui.button>
            </div>
        </form>
    </div>
</dialog>

<dialog class="ui-native-dialog" id="referencePriceVoidModal" aria-labelledby="referencePriceVoidTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="" class="modal-content" data-reference-price-form>
            @csrf
            <div class="modal-header">
                <h2 class="modal-title tw:text-ui-base tw:font-bold" id="referencePriceVoidTitle" data-title-template="{{ __($rp.'.void_title', ['material' => '__MATERIAL__']) }}">{{ __($rp.'.void') }}</h2>
                <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __($rp.'.cancel') }}"></button>
            </div>
            <div class="modal-body">
                <x-ui.textarea name="void_reason" id="voidReason" :label="__($rp.'.void_reason')" rows="3" required minlength="3" maxlength="1000" />
            </div>
            <div class="modal-footer">
                <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-close>{{ __($rp.'.cancel') }}</x-ui.button>
                <x-ui.button type="submit" variant="danger" size="sm">{{ __($rp.'.void') }}</x-ui.button>
            </div>
        </form>
    </div>
</dialog>

<dialog class="ui-native-dialog" id="referencePriceNotesModal" aria-labelledby="referencePriceNotesTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="" class="modal-content" data-reference-price-form>
            @csrf
            @method('PATCH')
            <div class="modal-header">
                <h2 class="modal-title tw:text-ui-base tw:font-bold" id="referencePriceNotesTitle">{{ __($rp.'.edit_notes') }}</h2>
                <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __($rp.'.cancel') }}"></button>
            </div>
            <div class="modal-body">
                <x-ui.textarea name="notes" id="notesValue" :label="__($rp.'.notes')" rows="3" maxlength="1000" />
            </div>
            <div class="modal-footer">
                <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-close>{{ __($rp.'.cancel') }}</x-ui.button>
                <x-ui.button type="submit" variant="primary" size="sm">{{ __($rp.'.save') }}</x-ui.button>
            </div>
        </form>
    </div>
</dialog>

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
                    if (modal) window.AdasiModal?.getOrCreateInstance?.(modal)?.show();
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
                    window.AdasiModal?.getOrCreateInstance?.(modal)?.show();
                }
            });
        }

        // React to server-tabs update to toggle action buttons in header
        document.addEventListener('adasi:server-tabs:updated', function (event) {
            const tab = event.detail?.tab;
            const rulesAction = document.querySelector('[data-reference-prices-rules-action]');
            const benchmarkAction = document.querySelector('[data-reference-prices-benchmark-action]');
            const legacyAction = document.querySelector('[data-reference-prices-legacy-action]');
            if (rulesAction) rulesAction.hidden = (tab !== 'rules');
            if (benchmarkAction) benchmarkAction.hidden = (tab !== 'benchmark' && tab !== 'historical');
            if (legacyAction) legacyAction.hidden = (tab !== 'legacy');
        });

        @if(($errors->any() || session('error')) && old('form_mode') === 'create')
        window.AdasiModal?.getOrCreateInstance?.(document.getElementById('referencePriceAddCategoryModal'))?.show();
        @elseif(($errors->any() || session('error')) && old('form_mode') === 'edit')
        window.AdasiModal?.getOrCreateInstance?.(document.getElementById('referencePriceEditCategoryModal'))?.show();
        @elseif($errors->any() && old('material_code') !== null)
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
