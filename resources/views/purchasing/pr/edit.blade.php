@extends('layouts.app')

@section('title', __('purchasing.copy.edit_purchase_requisition_adasi_portal'))
@section('page-title', __('purchasing.copy.edit_purchase_requisition'))

@section('content')
@php
    $isFlush = \App\Support\Ui\Surface::flush();
    $selectedSupplierIds = collect(session()->hasOldInput() ? old('supplier_ids', []) : $pr->invitedSuppliers->pluck('id')->all());
    if (old('supplier_id')) {
        $selectedSupplierIds->push(old('supplier_id'));
    }
@endphp

@if($isFlush)
<div class="ui-infor-form ui-flush-edge" data-pr-infor-form>
    <h1 class="tw:sr-only">{{ __('purchasing.copy.edit_purchase_requisition') }}</h1>

    <form id="prForm" action="{{ route('purchasing.requisitions.update', $pr) }}" method="POST">
        @csrf
        @method('PUT')
        <input type="hidden" name="return_url" value="{{ request('return_url') }}">
        <input type="hidden" name="action" id="formAction" value="draft">
        <input type="hidden" name="save_mode" id="saveMode" value="exit">
        <input type="hidden" name="supplier_selection_present" value="1">
        <input type="hidden" name="pr_number" value="{{ $pr->pr_number }}">

        @include('purchasing.pr._infor_form_header', [
            'pr' => $pr,
            'duplicatePr' => null,
            'supplierModalId' => 'editSupplierPickerModal',
            'selectedSupplierIds' => $selectedSupplierIds,
        ])

        <div class="ui-infor-form__lines-pane">
            {{-- Mobile Material Cards & Modal Editor --}}
            <div class="tw:p-3 tw:md:hidden">
                @include('purchasing.pr._mobile_item_editor')
            </div>

            @include('purchasing.pr._infor_line_detail_bar')
            <div class="ui-infor-form__lines-table-wrap tw:hidden tw:md:block" data-pr-lines-wrap>
                <button
                    type="button"
                    class="ui-ag-corner-filter ui-infor-form__lines-corner-filter ui-focus-ring"
                    data-pr-line-filter-toggle
                    aria-pressed="true"
                    data-ui-tooltip="{{ __('table.toolbar.filter_corner_tooltip') }}"
                    data-ui-tooltip-placement="left"
                    aria-label="{{ __('table.toolbar.filter_row') }}"
                >
                    <x-ui.icon name="list-filter" size="xs" class="ui-filter-icon-on" aria-hidden="true" />
                    <x-ui.icon name="list-filter-off" size="xs" class="ui-filter-icon-off" hidden aria-hidden="true" />
                </button>

                <div id="prTableContainer" class="ui-table-responsive pr-form-table-scroll ui-table-sticky" role="region" tabindex="0" aria-label="{{ __('procurement.tables.pr_items') }}">
                    <table class="ui-table ui-table--hover ui-table--sm tw:align-middle pr-items-table tw:mb-0 tw:text-ui-xs" id="itemsTable" data-adasi-matrix>
                        <caption class="tw:sr-only">{{ __('purchasing.copy.required_material_entry_table_with_shape_aware_dimension_columns') }}</caption>
                        @include('purchasing.pr._infor_lines_thead')
                        <tbody id="itemsBody">
                            @if(old('items'))
                                @foreach(old('items') as $index => $item)
                                    @include('purchasing.pr._item_row', ['index' => $index, 'item' => $item])
                                @endforeach
                            @else
                                @foreach($pr->items as $index => $item)
                                    @include('purchasing.pr._item_row', ['index' => $index, 'item' => $item])
                                @endforeach
                            @endif
                        </tbody>
                        @include('purchasing.pr._form_totals')
                    </table>
                </div>
                @include('purchasing.pr._infor_lines_scroll')
            </div>

            <div class="ui-infor-form__statusbar">
                <p id="prFormTotalsStatus" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant" role="note" data-default-text="{{ __('procurement.totals.server_calculated_hint') }}">
                    {{ __('procurement.totals.server_calculated_hint') }}
                </p>
                <div class="tw:flex tw:items-center tw:gap-3 ui-tabular-nums">
                    <span>{{ __('procurement.totals.total_qty') }}: <strong data-pr-summary-qty>0</strong></span>
                    <span>{{ __('procurement.totals.total_kg') }}: <strong data-pr-summary-kg>0 kg</strong></span>
                </div>
            </div>

            @error('items') <div class="tw:text-error tw:text-ui-xs tw:px-4 tw:py-1.5">{{ $message }}</div> @enderror
            <div id="noItemAlert" class="tw:text-error tw:text-ui-xs tw:px-4 tw:py-1.5 tw:hidden" role="alert" aria-live="assertive">{{ __('purchasing.copy.at_least_1_material_row_is_required_before_saving_or_submitting') }}</div>
        </div>
    </form>

    @if(in_array($pr->status, ['draft', 'rejected'], true))
        <form id="prDeleteForm" action="{{ route('purchasing.requisitions.destroy', $pr) }}" method="POST" hidden>
            @csrf
            @method('DELETE')
        </form>
    @endif
</div>
@else
<div class="tw:grid tw:gap-4">
    <x-ui.page-header
        :title="__('purchasing.copy.edit_purchase_requisition')"
        :eyebrow="__('purchasing.copy.purchasing_workflow')"
        :description="__('purchasing.copy.modify_procurement_context_adjust_invited_suppliers_and_update_required_material_lines')"
        :breadcrumbs="[
            'Purchase Requisition' => \App\Support\PurchasingNavigation::backUrl('purchasing.requisitions.index'),
            __('purchasing.breadcrumbs.edit') => null,
        ]"
    >
        <x-slot:meta>
            @if($pr->status === 'rejected')
                <span class="ui-status-chip ui-status-chip--error">{{ __('purchasing.copy.rejected_revision_required') }}</span>
            @else
                <span class="ui-status-chip ui-status-chip--neutral">{{ __('purchasing.copy.draft') }}</span>
            @endif
        </x-slot:meta>
    </x-ui.page-header>

    <form id="prForm" action="{{ route('purchasing.requisitions.update', $pr) }}" method="POST">
        @csrf
        @method('PUT')
        <input type="hidden" name="return_url" value="{{ request('return_url') }}">
        <input type="hidden" name="action" id="formAction" value="draft">
        <input type="hidden" name="save_mode" id="saveMode" value="exit">
        <input type="hidden" name="supplier_selection_present" value="1">
        <input type="hidden" name="pr_number" value="{{ $pr->pr_number }}">

        <div class="tw:grid tw:gap-5">
            <x-ui.form-section
                :title="__('purchasing.copy.general_information')"
                :description="__('purchasing.copy.set_the_procurement_period_specify_invited_suppliers_and_update_requisition_instructions')"
            >
                <div class="tw:grid tw:gap-4 tw:sm:grid-cols-2 tw:lg:grid-cols-3">
                    <x-ui.select name="period_id" id="period_id" :label="__('purchasing.copy.quotation_period')" class="pr-period-field" required>
                        <option value="">{{ __('purchasing.copy.select_period') }}</option>
                        @foreach($periods as $period)
                            <option value="{{ $period->id }}" {{ (old('period_id', $pr->period_id) == $period->id) ? 'selected' : '' }}>
                                {{ $period->display_label }}
                            </option>
                        @endforeach
                    </x-ui.select>

                    <div class="tw:min-w-0">
                        @include('purchasing.pr._supplier_picker_modal', [
                            'modalId' => 'editSupplierPickerModal',
                            'suppliers' => $suppliers,
                            'selectedSupplierIds' => $selectedSupplierIds,
                        ])
                    </div>

                    <div class="tw:sm:col-span-2 tw:lg:col-span-1">
                        <x-ui.textarea
                            name="notes"
                            id="notes"
                            :label="__('purchasing.copy.additional_remarks_notes')"
                            :value="old('notes', $pr->notes)"
                            rows="2"
                            :placeholder="__('purchasing.copy.e_g_required_delivery_cikarang_plant_strict_thickness_tolerance')"
                        />
                    </div>

                    @include('purchasing.pr._logistics_fields', ['pr' => $pr])
                </div>
            </x-ui.form-section>

            <x-ui.form-section
                :title="__('purchasing.copy.material_requirements')"
                :description="__('purchasing.copy.maintain_items_from_master_data_adjust_dimensions_and_inspect_auto_computed_weights')"
                class="pr-material-section"
            >
                <x-slot:actions>
                    <div class="tw:flex tw:items-center tw:gap-2">
                        @if($pr->status === 'draft')
                            @include('purchasing.pr._import_controls')
                        @endif
                        <x-ui.button type="button" variant="outline" size="sm" id="btnAddRow" class="tw:hidden tw:md:inline-flex">
                            <x-ui.icon name="plus" size="sm" />
                            <span>{{ __('purchasing.copy.add_material') }}</span>
                        </x-ui.button>
                    </div>
                </x-slot:actions>

                @include('purchasing.pr._mobile_item_editor')

                <div id="prTableContainer" class="ui-table-responsive pr-form-table-scroll ui-table-sticky tw:border tw:border-outline-variant tw:rounded-ui-sm tw:hidden tw:md:block" role="region" tabindex="0" aria-label="{{ __('procurement.tables.pr_items') }}">
                    <table class="ui-table ui-table--bordered ui-table--hover ui-table--sm tw:align-middle pr-items-table tw:mb-0 tw:text-ui-xs" id="itemsTable" data-adasi-matrix>
                        <caption class="tw:sr-only">{{ __('purchasing.copy.required_material_entry_table_with_shape_aware_dimension_columns') }}</caption>
                        @include('purchasing.pr._infor_lines_thead')
                        <tbody id="itemsBody">
                            @if(old('items'))
                                @foreach(old('items') as $index => $item)
                                    @include('purchasing.pr._item_row', ['index' => $index, 'item' => $item])
                                @endforeach
                            @else
                                @foreach($pr->items as $index => $item)
                                    @include('purchasing.pr._item_row', ['index' => $index, 'item' => $item])
                                @endforeach
                            @endif
                        </tbody>
                        @include('purchasing.pr._form_totals')
                    </table>
                </div>
                <p id="prFormTotalsStatus" class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-1.5 tw:mb-0" role="note" data-default-text="{{ __('procurement.totals.server_calculated_hint') }}">
                    {{ __('procurement.totals.server_calculated_hint') }}
                </p>

                @error('items') <div class="tw:text-error tw:text-ui-xs tw:mt-1.5">{{ $message }}</div> @enderror
                <div id="noItemAlert" class="tw:text-error tw:text-ui-xs tw:mt-1.5 tw:hidden" role="alert" aria-live="assertive">{{ __('purchasing.copy.at_least_1_material_row_is_required_before_saving_or_submitting') }}</div>
            </x-ui.form-section>
        </div>

        <x-ui.action-bar class="tw:mt-6">
            <x-slot:left>
                <x-ui.button :href="\App\Support\PurchasingNavigation::backUrl('purchasing.requisitions.index')" variant="ghost" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('purchasing.copy.cancel') }}</span>
                </x-ui.button>
            </x-slot:left>

            <x-slot:right>
                <x-ui.button type="button" variant="outline" size="sm" id="btnSaveDraft">
                    <span>{{ __('purchasing.copy.save_draft') }}</span>
                </x-ui.button>
                <x-ui.button type="button" size="sm" id="btnSubmitPr">
                    <x-ui.icon name="send" size="sm" />
                    <span>{{ __('purchasing.copy.submit_requisition') }}</span>
                </x-ui.button>
            </x-slot:right>
        </x-ui.action-bar>
    </form>
</div>
@endif

@if($pr->status === 'draft')
    @include('purchasing.pr._import')
@endif

@once('adasi-lookup-modal')
    <x-ui.lookup-modal />
@endonce

<template id="rowTemplate">
    @include('purchasing.pr._item_row', ['index' => '{INDEX}', 'item' => null])
</template>

@endsection

@push('scripts')
<script>
    let itemIndex = {{ old('items') ? count(old('items')) : $pr->items->count() }};

    @include('purchasing.pr._material_shape_script')

    function addRow(options = {}) {
        const templateEl = document.getElementById('rowTemplate');
        const itemsBody = document.getElementById('itemsBody');
        if (!templateEl || !itemsBody) return null;

        const html = templateEl.innerHTML.replace(/{INDEX}/g, String(itemIndex));
        const tempTemplate = document.createElement('template');
        tempTemplate.innerHTML = html.trim();
        const newRow = tempTemplate.content.firstElementChild;
        if (!newRow) return null;

        const after = options?.after instanceof Element && options.after.parentElement === itemsBody ? options.after : null;
        if (after) {
            after.after(newRow);
        } else {
            itemsBody.appendChild(newRow);
        }
        applyMaterialShapeRules(newRow, true);
        resetMaterialPreview(newRow);
        itemIndex++;
        renumberPrRows();
        checkRowCount();
        return newRow;
    }

    function removeRow(btn) {
        AdasiAlert.confirmDanger({
            title: @json(__('purchasing.copy.delete_this_row')),
            confirmText: @json(__('purchasing.audit_ui.confirm_delete')),
            cancelText: @json(__('purchasing.copy.cancel'))
        }).then((result) => {
            if (result.isConfirmed) {
                btn?.closest('tr')?.remove();
                renumberPrRows();
                checkRowCount();
            }
        });
    }

    function checkRowCount() {
        const noItemAlert = document.getElementById('noItemAlert');
        const hasRows = document.querySelector('#itemsBody tr') !== null;
        if (noItemAlert) {
            noItemAlert.classList.toggle('tw:hidden', hasRows);
        }
    }

    function pruneBlankPrRows() {
        const itemsBody = document.getElementById('itemsBody');
        if (!itemsBody) return;

        Array.from(itemsBody.querySelectorAll('tr.item-row')).forEach((row) => {
            const matName = String(row.querySelector('.material-master-search')?.value || '').trim();
            const matId = String(row.querySelector('.material-master-id')?.value || '').trim();
            if (!matName && !matId && itemsBody.querySelectorAll('tr.item-row').length > 1) {
                row.remove();
            }
        });
        renumberPrRows();
    }

    function submitForm(action) {
        if (!document.querySelector('#itemsBody tr')) {
            document.getElementById('noItemAlert')?.classList.remove('tw:hidden');
            const targetBtn = window.innerWidth < 768 ? document.getElementById('btnOpenMobileMaterialModal') : document.getElementById('btnAddRow');
            targetBtn?.focus();
            return;
        }

        pruneBlankPrRows();

        const form = document.getElementById('prForm');
        if (form && !form.checkValidity()) {
            form.reportValidity();
            return;
        }

        const activeBtn = action === 'submitted' ? document.getElementById('btnSubmitPr') : document.getElementById('btnSaveDraft');
        if (form && activeBtn) {
            form._lastClickedButton = activeBtn;
        }
        window.AdasiUnsaved?.markClean?.();
        const formAction = document.getElementById('formAction');
        if (formAction) formAction.value = action;
        if (form && typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form?.submit();
        }
    }

    function confirmSubmit() {
        if (!document.querySelector('#itemsBody tr')) {
            document.getElementById('noItemAlert')?.classList.remove('tw:hidden');
            const targetBtn = window.innerWidth < 768 ? document.getElementById('btnOpenMobileMaterialModal') : document.getElementById('btnAddRow');
            targetBtn?.focus();
            return;
        }

        pruneBlankPrRows();

        const form = document.getElementById('prForm');
        if (form && !form.checkValidity()) {
            form.reportValidity();
            return;
        }

        AdasiAlert.confirm({
            title: @json(__('purchasing.copy.submit_requisition')),
            text: @json(__('purchasing.copy.status_will_change_to_submitted_and_will_be_open_for_quotation_bidding')),
            confirmText: @json(__('purchasing.copy.yes_submit')),
            cancelText: @json(__('purchasing.copy.cancel'))
        }).then((result) => {
            if (result.isConfirmed) {
                const submitBtn = document.getElementById('btnSubmitPr');
                if (form && submitBtn) {
                    form._lastClickedButton = submitBtn;
                }
                window.AdasiUnsaved?.markClean?.();
                const formAction = document.getElementById('formAction');
                if (formAction) formAction.value = 'submitted';
                if (form && typeof form.requestSubmit === 'function') {
                    form.requestSubmit();
                } else {
                    form?.submit();
                }
            }
        });
    }

    (function() {
        function bootPrEdit() {
            document.getElementById('btnAddRow')?.addEventListener('click', () => addRow());
            document.getElementById('btnSaveDraft')?.addEventListener('click', () => submitForm('draft'));
            document.getElementById('btnSubmitPr')?.addEventListener('click', () => confirmSubmit());
            document.getElementById('itemsBody')?.addEventListener('click', (event) => {
                const actionBtn = event.target instanceof Element ? event.target.closest('[data-pr-row-action]') : null;
                if (!actionBtn) return;
                if (actionBtn.dataset.prRowAction === 'duplicate') {
                    duplicateRow(actionBtn);
                } else if (actionBtn.dataset.prRowAction === 'remove') {
                    removeRow(actionBtn);
                }
            });
            initializeMaterialShapeRows();
            renderMobileMaterialCards();

            document.getElementById('prForm')?.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' && event.target instanceof Element && event.target.matches('input, select')) {
                    event.preventDefault();
                }
            });

            const prScroll = document.querySelector('.pr-form-table-scroll');
            if (prScroll) {
                let isDown = false;
                let startX = 0;
                let startScrollLeft = 0;

                prScroll.addEventListener('mousedown', function(e) {
                    if (e.button !== 0) return;
                    if (e.target.closest('input, select, textarea, button, a, label, [role="button"], .dropdown-menu, dialog, .ui-native-dialog, .material-search-results')) {
                        return;
                    }
                    isDown = true;
                    startX = e.pageX;
                    startScrollLeft = prScroll.scrollLeft;
                    prScroll.style.cursor = 'grabbing';
                    prScroll.style.userSelect = 'none';
                });

                window.addEventListener('mousemove', function(e) {
                    if (!isDown) return;
                    e.preventDefault();
                    const walk = e.pageX - startX;
                    prScroll.scrollLeft = startScrollLeft - walk;
                });

                window.addEventListener('mouseup', function() {
                    if (isDown) {
                        isDown = false;
                        prScroll.style.cursor = '';
                        prScroll.style.removeProperty('user-select');
                    }
                });
            }
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', bootPrEdit);
        } else {
            bootPrEdit();
        }
    })();
</script>
@endpush
