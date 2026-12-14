@php
    $prDialogId = 'prImportModal';
    $prHelpId = $prDialogId.'Help';
@endphp

<dialog class="ui-native-dialog ui-infor-dialog ui-infor-dialog--xl" id="{{ $prDialogId }}" aria-labelledby="prImportModalLabel" closedby="any">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="prImportModalLabel">{{ __('purchasing.copy.import_pr_materials_from_spreadsheet') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('purchasing.copy.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('purchasing.copy.import_commands_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" id="btnParsePrImport">
                        <span class="ui-spinner tw:hidden" id="prImportSpinner" aria-hidden="true"></span>
                        <span class="ui-ag-command__label tw:font-bold">{{ __('purchasing.copy.parse_validate') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" id="btnApplyPrImport" disabled>
                        <x-ui.icon name="circle-check" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold">{{ __('purchasing.copy.apply_to_form') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('purchasing.copy.close') }}</span>
                    </button>
                </div>

                <div class="ui-infor-dialog__commands-group">
                    <a href="{{ route('purchasing.requisitions.import-template') }}" download class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="download" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label">{{ __('purchasing.copy.import_template_download') }}</span>
                    </a>
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.help') }}"
                        aria-expanded="false"
                        aria-controls="{{ $prHelpId }}"
                        data-ui-tooltip="{{ __('table.toolbar.help') }}"
                        data-infor-help-toggle
                    >
                        <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                    </button>
                </div>
            </div>

            <p id="{{ $prHelpId }}" class="ui-infor-dialog__help" hidden>{{ __('purchasing.copy.validate_your_excel_spreadsheet_xlsx_xls_csv_before_inserting_into_the_requisition') }}</p>

            <div class="modal-body tw:space-y-4">
                <div class="ui-infor-dialog__fields">
                    <label for="prImportFile" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __('purchasing.copy.spreadsheet_file') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.file-upload
                            variant="infor"
                            name="import_file"
                            id="prImportFile"
                            :label="__('purchasing.copy.spreadsheet_file')"
                            :helper="__('purchasing.copy.xlsx_xls_or_csv_format_maximum_10_mb_and_up_to_1_000_rows')"
                            accept=".xlsx,.xls,.csv"
                        />
                    </div>

                    <label for="prImportMode" class="ui-infor-dialog__label">
                        {{ __('purchasing.copy.import_mode') }}
                    </label>
                    <div class="ui-infor-dialog__control">
                        <select
                            name="import_mode"
                            id="prImportMode"
                            aria-describedby="prImportModeHelp"
                            class="ui-select ui-motion tw:cursor-pointer tw:min-h-[var(--ui-control-height-sm)] tw:w-full tw:max-w-sm tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-2.5 tw:py-1 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary tw:disabled:cursor-not-allowed tw:disabled:opacity-50"
                        >
                            <option value="replace" selected>{{ __('purchasing.copy.replace_current_rows') }}</option>
                            <option value="append">{{ __('purchasing.copy.append_to_current_rows') }}</option>
                        </select>
                        <p id="prImportModeHelp" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant" aria-live="polite"></p>
                    </div>
                </div>

                <div id="prImportResult" class="tw:hidden tw:space-y-3">
                    <div id="prImportSummary" class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container-low tw:px-3 tw:py-2 tw:text-ui-xs tw:font-semibold tw:text-on-surface" role="status"></div>

                    <div id="prImportWarningsPanel" class="ui-alert tw:hidden tw:rounded-ui-sm tw:border tw:border-warning/40 tw:bg-warning-container tw:px-3 tw:py-2.5 tw:text-ui-xs tw:text-warning-container-foreground" role="status">
                        <div class="tw:font-bold tw:mb-1 tw:flex tw:items-center tw:gap-1.5"><x-ui.icon name="triangle-alert" size="sm" class="tw:shrink-0 tw:text-warning" /> {{ __('purchasing.copy.warnings') }}</div>
                        <ul id="prImportWarnings" class="tw:mb-0 tw:ps-3"></ul>
                    </div>

                    <div id="prImportErrorsPanel" class="ui-alert tw:hidden tw:rounded-ui-sm tw:border tw:border-error/40 tw:bg-error-container tw:px-3 tw:py-2.5 tw:text-ui-xs tw:text-error-container-foreground" role="alert">
                        <div class="tw:font-bold tw:mb-1 tw:flex tw:items-center tw:gap-1.5"><x-ui.icon name="circle-x" size="sm" class="tw:shrink-0 tw:text-error" /> {{ __('purchasing.copy.import_errors') }}</div>
                        <ul id="prImportErrors" class="tw:mb-0 tw:ps-3"></ul>
                    </div>

                    <div id="prImportPreviewPanel" class="tw:hidden tw:space-y-2">
                        <div class="tw:font-bold tw:text-on-surface tw:text-ui-sm">{{ __('purchasing.copy.parsed_materials_preview') }}</div>
                        <div class="pr-import-preview ui-table-responsive tw:border tw:border-outline-variant tw:rounded-ui-sm">
                            <table class="ui-table ui-table--sm ui-table--striped ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-xs">
                                <thead class="tw:sticky tw:top-0">
                                    <tr>
                                        <th scope="col" style="width: 40px;" class="tw:text-center">{{ __('purchasing.copy.row') }}</th>
                                        <th scope="col">{{ __('purchasing.copy.material') }}</th>
                                        <th scope="col">{{ __('purchasing.copy.hs_code_result') }}</th>
                                        <th scope="col" class="tw:text-center">{{ __('purchasing.copy.shape') }}</th>
                                        @foreach(\App\Models\PrItem::FIXED_DIMENSION_ORDER as $dimensionField)
                                            <th scope="col" class="tw:text-end">{{ \App\Models\PrItem::dimensionLabel($dimensionField) }}</th>
                                        @endforeach
                                        <th scope="col" class="tw:text-center">{{ __('purchasing.copy.qty') }}</th>
                                        <th scope="col" class="tw:text-end">KG/Unit</th>
                                        <th scope="col" class="tw:text-end">{{ __('procurement.totals.total_kg') }}</th>
                                        <th scope="col">{{ __('purchasing.copy.remark') }}</th>
                                    </tr>
                                </thead>
                                <tbody id="prImportPreviewBody"></tbody>
                                <tfoot class="tw:bg-surface-container-low tw:font-bold">
                                    <tr>
                                        <th scope="row" colspan="9" class="tw:text-end">{{ __('procurement.totals.total') }}</th>
                                        <td class="tw:text-center ui-tabular-nums">
                                            <span class="tw:sr-only">{{ __('procurement.totals.total_qty') }}:</span>
                                            <output id="prImportTotalQty">0</output>
                                        </td>
                                        <td class="tw:text-end tw:text-on-surface-variant">{{ __('procurement.totals.total_kg') }}</td>
                                        <td class="tw:text-end ui-tabular-nums"><output id="prImportTotalKg">0</output></td>
                                        <td></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span id="prImportStatusNote" aria-live="polite">{{ __('purchasing.copy.import_ready_status') }}</span>
                <span class="ui-tabular-nums">{{ __('purchasing.copy.xlsx_xls_or_csv_format_maximum_10_mb_and_up_to_1_000_rows') }}</span>
            </div>
        </div>
    </div>
</dialog>

@once
    @push('styles')
        <style>
            .pr-import-preview {
                max-height: 20.625rem;
            }
        </style>
    @endpush
@endonce

@push('scripts')
<script>
    let prImportRows = [];
    let prImportRequestInFlight = false;
    const prImportPreviewUrl = @json(route('purchasing.requisitions.import-preview'));
    const prImportCsrfToken = @json(csrf_token());

    const prImportCopy = {
        selectFileBeforeContinuing: @json(__('purchasing.copy.select_an_xlsx_xls_or_csv_file_before_continuing')),
        spreadsheetProcessingFailed: @json(__('purchasing.copy.the_spreadsheet_could_not_be_processed')),
        importApplied: @json(__('purchasing.copy.import_applied')),
        replaceCurrentRowsTitle: @json(__('purchasing.copy.replace_current_material_rows')),
        replaceCurrentRowsText: @json(__('purchasing.copy.material_values_currently_entered_in_the_form_will_be_replaced_by_the_validated_import')),
        yesReplaceRows: @json(__('purchasing.copy.yes_replace_rows')),
        cancel: @json(__('purchasing.copy.cancel')),
    };

    function prRowHasMeaningfulData(row) {
        const rowEl = row instanceof Element ? row : (row?.[0] instanceof Element ? row[0] : null);
        if (!rowEl) return false;

        const fields = [
            'material_master_id', 'material_name', 'shape', 'thickness', 'd_inner',
            'd_outer', 'width', 'length', 'manual_hs_code', 'remark'
        ];

        return fields.some((field) => {
            const value = rowEl.querySelector(`[name$="[${field}]"]`)?.value;
            return value !== undefined && String(value).trim() !== '';
        });
    }

    function appendImportedPrRow(data) {
        const rowIndex = itemIndex;
        const templateHtml = document.getElementById('rowTemplate').innerHTML.replace(/{INDEX}/g, String(rowIndex));
        const tpl = document.createElement('template');
        tpl.innerHTML = templateHtml.trim();
        const rowEl = tpl.content.firstElementChild;
        if (!rowEl) return null;

        document.getElementById('itemsBody')?.appendChild(rowEl);

        const values = {
            material_master_id: data.material_master_id ?? '',
            material_name: data.material_name ?? '',
            hs_code: data.hs_code ?? '',
            shape: data.shape ?? '',
            quantity: data.quantity ?? 1,
            unit: data.unit ?? 'pcs',
            thickness: data.thickness ?? '',
            d_inner: data.d_inner ?? '',
            d_outer: data.d_outer ?? '',
            width: data.width ?? '',
            length: data.length ?? '',
            weight_needed: data.weight_needed ?? '',
            manual_hs_code: data.manual_hs_code ?? '',
            remark: data.remark ?? ''
        };

        Object.entries(values).forEach(([field, value]) => {
            const input = rowEl.querySelector(`[name="items[${rowIndex}][${field}]"]`);
            if (input) input.value = value;
        });

        applyMaterialShapeRules(rowEl, true);
        rowEl.dataset.selectedMaterialName = data.material_name ?? '';

        const hsCodeInput = rowEl.querySelector('.hs-code-display');
        if (hsCodeInput) hsCodeInput.value = data.hs_code ?? '';

        const gradeLabel = data.grade_label ?? '';
        const gradeInput = rowEl.querySelector('.material-grade-display');
        if (gradeInput) {
            gradeInput.value = gradeLabel;
            gradeInput.setAttribute('title', gradeLabel);
        }

        const weight = Number(data.weight_needed || 0);
        const weightInput = rowEl.querySelector('.weight-unit-display');
        if (weightInput) weightInput.value = weight.toFixed(4);

        if (data.remark) {
            const triggerText = rowEl.querySelector('.pr-remark-trigger__text');
            const trigger = rowEl.querySelector('.pr-remark-trigger');
            const draftInput = rowEl.querySelector('.pr-remark-draft');
            if (triggerText) triggerText.textContent = data.remark;
            if (trigger) {
                trigger.classList.add('has-remark');
                trigger.setAttribute('title', data.remark);
                if (!trigger.querySelector('.pr-remark-trigger__badge')) {
                    const remarkBadge = document.createElement('span');
                    remarkBadge.className = 'pr-remark-trigger__badge';
                    remarkBadge.title = @json(__('purchasing.copy.remark_entered'));
                    remarkBadge.setAttribute('aria-hidden', 'true');
                    trigger.appendChild(remarkBadge);
                }
            }
            if (draftInput) draftInput.value = data.remark;
        }
        if (data.material_name) {
            const remarkMatName = rowEl.querySelector('.pr-remark-material-name');
            if (remarkMatName) remarkMatName.textContent = data.material_name;
        }

        itemIndex++;

        return rowEl;
    }

    function formatPrImportMessage(entry) {
        const location = entry.row
            ? (entry.column
                ? window.AdasiI18n.t('js.import.row_column', { row: entry.row, column: entry.column })
                : window.AdasiI18n.t('js.import.row', { row: entry.row }))
            : (entry.column || window.AdasiI18n.t('js.import.file'));

        return `${location}: ${entry.message}`;
    }

    function renderPrImportResult(payload) {
        const summary = payload.summary || { total: 0, valid: 0, invalid: 0 };
        const warnings = Array.isArray(payload.warnings) ? payload.warnings : [];
        const errors = Array.isArray(payload.errors) ? payload.errors : [];
        const rows = Array.isArray(payload.rows) ? payload.rows : [];

        document.getElementById('prImportResult')?.classList.remove('tw:hidden');
        const summaryEl = document.getElementById('prImportSummary');
        const statusNoteEl = document.getElementById('prImportStatusNote');
        const summaryText = window.AdasiI18n.t('js.import.summary', {
            total: summary.total || 0,
            valid: summary.valid || 0,
            invalid: summary.invalid || 0,
        });
        if (summaryEl) summaryEl.textContent = summaryText;
        if (statusNoteEl) statusNoteEl.textContent = summaryText;

        const warningsEl = document.getElementById('prImportWarnings');
        if (warningsEl) {
            warningsEl.replaceChildren();
            warnings.forEach((warning) => {
                const li = document.createElement('li');
                li.textContent = formatPrImportMessage(warning);
                warningsEl.appendChild(li);
            });
        }
        document.getElementById('prImportWarningsPanel')?.classList.toggle('tw:hidden', warnings.length === 0);

        const errorsEl = document.getElementById('prImportErrors');
        if (errorsEl) {
            errorsEl.replaceChildren();
            errors.forEach((error) => {
                const li = document.createElement('li');
                li.textContent = formatPrImportMessage(error);
                errorsEl.appendChild(li);
            });
        }
        document.getElementById('prImportErrorsPanel')?.classList.toggle('tw:hidden', errors.length === 0);

        const previewEl = document.getElementById('prImportPreviewBody');
        const kgFormat = new Intl.NumberFormat(document.documentElement.lang || undefined, { maximumFractionDigits: 4 });
        const kg = (value) => value === null || value === undefined || value === '' ? '-' : kgFormat.format(Number(value));
        // PUR-01: every PR dimension in its own column; a dimension the shape does not use is null → '-'.
        const dimensionOrder = @json(\App\Models\PrItem::FIXED_DIMENSION_ORDER);
        if (previewEl) {
            previewEl.replaceChildren();
            rows.forEach((row, index) => {
                const tableRow = document.createElement('tr');
                [
                    index + 1,
                    row.material_name ?? '-',
                    `${row.hs_code ?? '-'} (${row.hs_code_resolution_status ?? 'unresolved'})`,
                    row.shape ?? '-',
                    ...dimensionOrder.map((field) => row[field] ?? '-'),
                    row.quantity ?? '-',
                    kg(row.weight_needed),
                    kg(row.total_weight),
                    row.remark ?? '-'
                ].forEach((value, column) => {
                    const td = document.createElement('td');
                    td.textContent = value;
                    if (column === 0 || column === 3 || column === 9) {
                        td.classList.add('tw:text-center');
                    }
                    if (column === 9) {
                        td.classList.add('ui-tabular-nums');
                    }
                    if ((column >= 4 && column <= 8) || column === 10 || column === 11) {
                        td.classList.add('tw:text-end', 'ui-tabular-nums');
                    }
                    tableRow.appendChild(td);
                });
                previewEl.appendChild(tableRow);
            });
        }

        const totalQtyEl = document.getElementById('prImportTotalQty');
        if (totalQtyEl) totalQtyEl.textContent = String(summary.total_quantity ?? 0);

        const totalKgEl = document.getElementById('prImportTotalKg');
        if (totalKgEl) totalKgEl.textContent = kg(summary.total_weight_kg ?? 0);

        document.getElementById('prImportPreviewPanel')?.classList.toggle('tw:hidden', rows.length === 0);

        prImportRows = payload.success === true ? rows : [];
        const applyBtn = document.getElementById('btnApplyPrImport');
        if (applyBtn) applyBtn.disabled = payload.success !== true || rows.length === 0;
    }

    function setPrImportBusy(isBusy) {
        prImportRequestInFlight = isBusy;
        const parseBtn = document.getElementById('btnParsePrImport');
        const fileEl = document.getElementById('prImportFile');
        const modeEl = document.getElementById('prImportMode');
        if (parseBtn) parseBtn.disabled = isBusy;
        if (fileEl) fileEl.disabled = isBusy;
        fileEl?.closest('[x-data]')?.querySelectorAll('[data-file-upload-trigger]').forEach((btn) => {
            btn.disabled = isBusy;
        });
        if (modeEl) modeEl.disabled = isBusy;
        document.getElementById('prImportSpinner')?.classList.toggle('tw:hidden', !isBusy);
    }

    async function parsePrImport() {
        if (prImportRequestInFlight) {
            return;
        }

        const fileInput = document.getElementById('prImportFile');
        const file = fileInput?.files[0];
        if (!file) {
            if (fileInput) {
                fileInput.setCustomValidity(prImportCopy.selectFileBeforeContinuing);
                fileInput.dispatchEvent(new Event('invalid'));
                fileInput.closest('[x-data]')?.querySelector('[data-file-upload-trigger]')?.focus();
            }
            return;
        }
        fileInput.setCustomValidity('');

        const formData = new FormData();
        formData.append('_token', prImportCsrfToken);
        formData.append('import_file', file);
        prImportRows = [];
        const applyBtn = document.getElementById('btnApplyPrImport');
        if (applyBtn) applyBtn.disabled = true;
        setPrImportBusy(true);

        const fallbackErrorPayload = {
            success: false,
            rows: [],
            warnings: [],
            summary: { total: 0, valid: 0, invalid: 0 },
            errors: [{ row: null, column: 'import_file', message: prImportCopy.spreadsheetProcessingFailed }]
        };

        try {
            const response = await fetch(prImportPreviewUrl, {
                method: 'POST',
                body: formData,
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': prImportCsrfToken,
                },
            });
            const payload = await response.json().catch(() => null);
            renderPrImportResult((response.ok && payload) ? payload : (payload || fallbackErrorPayload));
        } catch (error) {
            renderPrImportResult(fallbackErrorPayload);
        } finally {
            setPrImportBusy(false);
        }
    }

    function performPrImportApply(mode) {
        const itemsBody = document.getElementById('itemsBody');
        if (mode === 'replace') {
            itemsBody?.replaceChildren();
        } else {
            document.querySelectorAll('#itemsBody tr.item-row').forEach((row) => {
                if (!prRowHasMeaningfulData(row)) {
                    row.remove();
                }
            });
        }

        prImportRows.forEach(appendImportedPrRow);
        renumberPrRows();
        checkRowCount();
        window.AdasiModal?.getOrCreateInstance?.(document.getElementById('prImportModal'))?.hide();
        AdasiToast.show({
            type: 'success',
            title: prImportCopy.importApplied,
            message: window.AdasiI18n.choice('purchasing.js.import_added', prImportRows.length),
            autoClose: 2200
        });
    }

    function applyPrImport() {
        if (prImportRows.length === 0) {
            return;
        }

        const mode = document.getElementById('prImportMode')?.value || 'replace';
        const hasCurrentData = Array.from(document.querySelectorAll('#itemsBody tr.item-row')).some(prRowHasMeaningfulData);

        if (mode === 'replace' && hasCurrentData) {
            AdasiAlert.confirmDanger({
                title: prImportCopy.replaceCurrentRowsTitle,
                text: prImportCopy.replaceCurrentRowsText,
                confirmText: prImportCopy.yesReplaceRows,
                cancelText: prImportCopy.cancel
            }).then((result) => {
                if (result.isConfirmed) {
                    performPrImportApply(mode);
                }
            });
            return;
        }

        performPrImportApply(mode);
    }

    function initPrImportControls() {
        const importModeDescriptions = {
            replace: @json(__('purchasing.copy.removes_the_material_rows_currently_shown_in_this_form_and_replaces_them_with_the_validated_rows_fro')),
            append: @json(__('purchasing.copy.keeps_the_material_rows_currently_shown_and_adds_validated_spreadsheet_rows_below_them')),
        };
        const modeSelect = document.getElementById('prImportMode');
        const modeHelp = document.getElementById('prImportModeHelp');
        const updateImportModeHelp = () => {
            if (modeHelp && modeSelect) {
                modeHelp.textContent = importModeDescriptions[modeSelect.value] || '';
            }
        };

        document.getElementById('btnParsePrImport')?.addEventListener('click', parsePrImport);
        document.getElementById('btnApplyPrImport')?.addEventListener('click', applyPrImport);
        modeSelect?.addEventListener('change', updateImportModeHelp);
        updateImportModeHelp();

        document.getElementById('prImportModal')?.addEventListener('adasi:modal-hidden', () => {
            if (prImportRequestInFlight) {
                return;
            }

            const fileInput = document.getElementById('prImportFile');
            const dropzone = fileInput?.closest('[x-data]');
            if (dropzone && window.Alpine?.$data) window.Alpine.$data(dropzone).clearAll?.();
            if (fileInput) fileInput.value = '';
            const statusNoteEl = document.getElementById('prImportStatusNote');
            if (statusNoteEl) statusNoteEl.textContent = @json(__('purchasing.copy.import_ready_status'));
            if (modeSelect) modeSelect.value = 'replace';
            updateImportModeHelp();
            document.getElementById('prImportResult')?.classList.add('tw:hidden');
            document.getElementById('prImportWarnings')?.replaceChildren();
            document.getElementById('prImportErrors')?.replaceChildren();
            document.getElementById('prImportPreviewBody')?.replaceChildren();
            const applyBtn = document.getElementById('btnApplyPrImport');
            if (applyBtn) applyBtn.disabled = true;
            prImportRows = [];
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPrImportControls);
    } else {
        initPrImportControls();
    }
</script>
@endpush
