/**
 * Supplier quotation entry form (`supplier/quotations/create.blade.php`).
 *
 * Moved out of the Blade view unchanged in behaviour: paired Requested/Offer rows,
 * Excel import preview/apply, client preview totals (the server recomputes every
 * amount with BCMath on save), session-scoped draft autosave, MTC copy, the
 * all-unavailable commercial-terms state and the confirm/submit flow that hands
 * off to `data-async-submit`. Keyboard navigation, sticky offsets, validation
 * popovers and the notes popover come from AdasiMatrixGrid.
 *
 * Server copy and URLs arrive through the JSON island
 * `script[type="application/json"][data-quotation-entry-config]`.
 */
import { bootAdasiMatrixGrids } from './grid/adasi-matrix-grid.js';

const CONFIG_SELECTOR = 'script[type="application/json"][data-quotation-entry-config]';

export function readQuotationEntryConfig(doc = document) {
    const node = doc.querySelector(CONFIG_SELECTOR);
    if (!node) return null;
    try {
        const parsed = JSON.parse(node.textContent || '{}');
        return parsed && typeof parsed === 'object' ? parsed : null;
    } catch {
        return null;
    }
}

function createQuotationEntryForm(config, document) {
    const i18n = config.i18n || {};
    const qt = (key) => (typeof i18n[key] === 'string' ? i18n[key] : key);
    const submitCopy = config.submitCopy || {};

    const currencyRates = config.currencyRates || {};
    const quotationImportPreviewUrl = config.quotationImportPreviewUrl || '';
    const quotationCsrfToken = config.csrfToken || '';
    // UI hint only; the server enforces the effective surplus flag.
    const quotationSurplusOffersAllowed = config.surplusOffersAllowed === true;
    let quotationImportRows = [];
    let quotationImportRequestInFlight = false;

    const quotationImportFieldSelectors = {
        price_per_kg: '.price-input',
        available_qty: '[data-availability-field="qty"]',
        available_thickness: '[data-availability-field="thickness"]',
        available_width: '[data-availability-field="width"]',
        available_d_outer: '[data-availability-field="d_outer"]',
        available_d_inner: '[data-availability-field="d_inner"]',
        available_length_input: '[data-availability-field="length"]',
        offered_weight_per_unit: '.offered-weight-input',
        notes: '.quotation-item-notes',
    };

    function cloneTemplate(name) {
        const template = document.querySelector(`template[data-quotation-template="${name}"]`);
        const node = template?.content?.firstElementChild;
        return node ? node.cloneNode(true) : null;
    }

    function resolveQuotationGroup(group) {
        if (group instanceof Element) {
            return group;
        }
        if (group && !(group instanceof Element) && group[0] instanceof Element) {
            return group[0];
        }
        return null;
    }

    function dispatchFieldInputAndChange(input) {
        if (!input) return;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function quotationRowForPrItem(prItemId) {
        return document.querySelector(`.quotation-item-group[data-pr-item-id="${CSS.escape(String(prItemId))}"]`);
    }

    function importedLengthValue(row) {
        if (row.available_length !== null && row.available_length !== undefined && row.available_length !== '') {
            return row.available_length;
        }

        if (row.available_length_min !== null && row.available_length_min !== undefined
            && row.available_length_max !== null && row.available_length_max !== undefined) {
            return `${row.available_length_min}-${row.available_length_max}`;
        }

        return '';
    }

    function formatQuotationImportMessage(entry) {
        const location = entry.row
            ? (entry.column
                ? window.AdasiI18n.t('js.import.row_column', { row: entry.row, column: entry.column })
                : window.AdasiI18n.t('js.import.row', { row: entry.row }))
            : (entry.column || window.AdasiI18n.t('js.import.file'));

        return `${location}: ${entry.message}`;
    }

    function renderQuotationImportResult(payload) {
        const summary = payload.summary || { total: 0, valid: 0, invalid: 0 };
        const warnings = Array.isArray(payload.warnings) ? payload.warnings : [];
        const errors = Array.isArray(payload.errors) ? payload.errors : [];
        const rows = Array.isArray(payload.rows) ? payload.rows : [];

        document.getElementById('quotationImportResult')?.classList.remove('tw:hidden');
        const summaryEl = document.getElementById('quotationImportSummary');
        if (summaryEl) {
            summaryEl.textContent = window.AdasiI18n.t('supplier.js.import_summary', {
                total: summary.total || 0,
                valid: summary.valid || 0,
                invalid: summary.invalid || 0,
            });
        }

        const warningsEl = document.getElementById('quotationImportWarnings');
        if (warningsEl) {
            warningsEl.replaceChildren();
            warnings.forEach((warning) => {
                const li = document.createElement('li');
                li.textContent = formatQuotationImportMessage(warning);
                warningsEl.appendChild(li);
            });
        }
        document.getElementById('quotationImportWarningsPanel')?.classList.toggle('tw:hidden', warnings.length === 0);

        const errorsEl = document.getElementById('quotationImportErrors');
        if (errorsEl) {
            errorsEl.replaceChildren();
            errors.forEach((error) => {
                const li = document.createElement('li');
                li.textContent = formatQuotationImportMessage(error);
                errorsEl.appendChild(li);
            });
        }
        document.getElementById('quotationImportErrorsPanel')?.classList.toggle('tw:hidden', errors.length === 0);

        const previewEl = document.getElementById('quotationImportPreviewBody');
        // Material comes from this form's own PR rows, never from the uploaded file.
        const materialFor = (prItemId) => {
            const matchingInput = Array.from(document.querySelectorAll('input[name$="[pr_item_id]"]'))
                .find((input) => String(input.value) === String(prItemId));
            const label = matchingInput
                ?.closest('.quotation-sticky-material')
                ?.querySelector('[data-quotation-material-label], .tw\\:font-bold')
                ?.textContent
                ?.trim();
            return label || '-';
        };

        if (previewEl) {
            previewEl.replaceChildren();
            rows.forEach((row) => {
                const tableRow = document.createElement('tr');
                [
                    row.pr_item_id,
                    materialFor(row.pr_item_id),
                    row.available_thickness ?? '-',
                    row.available_width ?? '-',
                    row.available_d_outer ?? '-',
                    row.available_d_inner ?? '-',
                    importedLengthValue(row) || '-',
                    row.available_qty ?? '-',
                    row.offered_weight_per_unit ?? '-',
                    row.price_per_kg ?? '-',
                    row.notes ?? '-',
                    row.is_available === false ? qt('supplier.copy.not_available') : qt('supplier.copy.available'),
                ].forEach((value) => {
                    const td = document.createElement('td');
                    td.textContent = value;
                    tableRow.appendChild(td);
                });
                previewEl.appendChild(tableRow);
            });
        }
        document.getElementById('quotationImportPreviewPanel')?.classList.toggle('tw:hidden', rows.length === 0);

        quotationImportRows = payload.success === true ? rows : [];
        const applyBtn = document.getElementById('btnApplyQuotationImport');
        if (applyBtn) applyBtn.disabled = payload.success !== true || rows.length === 0;
    }

    function setQuotationImportBusy(isBusy) {
        quotationImportRequestInFlight = isBusy;
        const parseBtn = document.getElementById('btnParseQuotationImport');
        const fileEl = document.getElementById('quotationImportFile');
        const modeEl = document.getElementById('quotationImportMode');
        if (parseBtn) parseBtn.disabled = isBusy;
        if (fileEl) fileEl.disabled = isBusy;
        if (modeEl) modeEl.disabled = isBusy;
        document.getElementById('quotationImportSpinner')?.classList.toggle('tw:hidden', !isBusy);
    }

    async function parseQuotationImport() {
        if (quotationImportRequestInFlight) {
            return;
        }

        const fileInput = document.getElementById('quotationImportFile');
        const file = fileInput?.files[0];
        if (!file) {
            fileInput?.setCustomValidity(qt('supplier.copy.select_an_xlsx_xls_or_csv_file_before_continuing'));
            fileInput?.reportValidity();
            return;
        }
        fileInput.setCustomValidity('');

        const formData = new FormData();
        formData.append('_token', quotationCsrfToken);
        formData.append('import_file', file);
        quotationImportRows = [];
        const applyBtn = document.getElementById('btnApplyQuotationImport');
        if (applyBtn) applyBtn.disabled = true;
        setQuotationImportBusy(true);

        const fallbackErrorPayload = {
            success: false,
            rows: [],
            warnings: [],
            summary: { total: 0, valid: 0, invalid: 0 },
            errors: [{ row: null, column: 'import_file', message: qt('supplier.copy.the_spreadsheet_could_not_be_processed') }],
        };

        try {
            const response = await fetch(quotationImportPreviewUrl, {
                method: 'POST',
                body: formData,
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': quotationCsrfToken,
                },
            });
            const payload = await response.json().catch(() => null);

            if (response.status === 409) {
                const formEl = document.getElementById('quotationForm');
                formEl?.dispatchEvent(new CustomEvent('adasi:form-conflict', {
                    bubbles: true,
                    cancelable: true,
                    detail: { status: 409, data: payload || {}, form: formEl },
                }));
                return;
            }

            renderQuotationImportResult((response.ok && payload) ? payload : (payload || fallbackErrorPayload));
        } catch {
            renderQuotationImportResult(fallbackErrorPayload);
        } finally {
            setQuotationImportBusy(false);
        }
    }

    function quotationImportWouldOverwrite() {
        return quotationImportRows.some((row) => {
            const formRow = quotationRowForPrItem(row.pr_item_id);
            if (!formRow) {
                return false;
            }

            const fieldWouldChange = Object.entries(quotationImportFieldSelectors).some(([field, selector]) => {
                if (field === 'offered_weight_per_unit') {
                    const incomingWeight = row.offered_weight_per_unit;
                    if (incomingWeight === null || incomingWeight === undefined || String(incomingWeight).trim() === '') {
                        return false;
                    }
                }

                const input = formRow.querySelector(selector);
                if (!input) {
                    return false;
                }

                const current = String(input.value ?? '').trim();
                const incomingValue = field === 'available_length_input' ? importedLengthValue(row) : row[field];
                const incoming = String(incomingValue ?? '').trim();
                return current !== '' && current !== incoming;
            });

            const importedAvailable = row.is_available !== false;
            const currentAvailable = formRow.querySelector('.item-availability-input')?.value !== '0';

            return fieldWouldChange || importedAvailable !== currentAvailable;
        });
    }

    function quotationGroupHasOfferValues(group) {
        const groupEl = resolveQuotationGroup(group);
        if (!groupEl) return false;

        return Object.values(quotationImportFieldSelectors).some((selector) => {
            const value = groupEl.querySelector(selector)?.value;
            return value !== undefined && String(value).trim() !== '';
        });
    }

    function performQuotationImportApply(mode) {
        let changedFields = 0;
        const importedItems = quotationImportRows.length;

        quotationImportRows.forEach((row) => {
            const formRow = quotationRowForPrItem(row.pr_item_id);
            if (!formRow) {
                return;
            }

            const importedAvailable = row.is_available !== false;
            const canApplyAvailability = mode === 'replace' || !quotationGroupHasOfferValues(formRow);
            if (canApplyAvailability) {
                setItemUnavailable(formRow, !importedAvailable);
                changedFields++;
            }

            // Apply all fields except offered_weight_per_unit which is handled explicitly below
            Object.entries(quotationImportFieldSelectors).forEach(([field, selector]) => {
                if (field === 'offered_weight_per_unit') {
                    return;
                }

                const inputs = formRow.querySelectorAll(selector);
                if (inputs.length === 0) {
                    return;
                }

                const incoming = field === 'available_length_input'
                    ? importedLengthValue(row)
                    : (row[field] ?? '');
                const current = String(inputs[0].value ?? '').trim();
                const incomingText = String(incoming).trim();
                const shouldApply = mode === 'replace'
                    || (current === '' && incomingText !== '');

                if (!shouldApply || current === incomingText) {
                    return;
                }

                inputs.forEach((input) => {
                    input.value = incoming;
                    dispatchFieldInputAndChange(input);
                });
                changedFields++;
            });

            // Explicitly handle offered_weight_per_unit without wiping out auto-calculated weight
            const rawImportedWeight = row.offered_weight_per_unit;
            const hasExplicitWeight = rawImportedWeight !== null && rawImportedWeight !== undefined && String(rawImportedWeight).trim() !== '';
            const weightInput = formRow.querySelector('.offered-weight-input');

            if (hasExplicitWeight) {
                const incomingWeight = String(rawImportedWeight).trim();
                const currentWeight = String(weightInput?.value ?? '').trim();
                if (mode === 'replace' || currentWeight === '') {
                    if (weightInput) weightInput.value = incomingWeight;
                    setFieldValidity(weightInput, true);
                    const manualOverrideEl = formRow.querySelector('.offered-weight-manual-override');
                    if (manualOverrideEl) manualOverrideEl.value = '1';
                    changedFields++;
                }
            } else if (importedAvailable) {
                const currentWeight = String(weightInput?.value ?? '').trim();
                if (mode === 'replace' || currentWeight === '') {
                    autoCalculateOfferWeight(formRow);
                }
            }

            updateOfferRowState(formRow);
            updateOfferWeightState(formRow);
            recalculateQuotationRow(formRow);
        });

        recalculateQuotationTotals();
        updateCommercialTermsState();
        window.AdasiModal?.getOrCreateInstance?.(document.getElementById('quotationImportModal'))?.hide();
        const changedFieldCount = window.AdasiI18n.choice('supplier.js.field_change_count', changedFields);
        window.AdasiToast?.show?.({
            type: 'success',
            title: qt('supplier.copy.import_applied'),
            message: window.AdasiI18n.choice('supplier.js.import_result', importedItems, { field_count: changedFieldCount }),
            autoClose: 2400,
        });
    }

    function applyQuotationImport() {
        if (quotationImportRows.length === 0) {
            return;
        }

        const mode = document.getElementById('quotationImportMode')?.value || 'fill_empty';
        if (mode === 'replace' && quotationImportWouldOverwrite()) {
            window.AdasiAlert.confirmDanger({
                title: qt('supplier.copy.replace_existing_item_values'),
                text: qt('supplier.copy.imported_values_will_replace_values_currently_entered_for_matching_items'),
                confirmText: qt('supplier.copy.yes_replace_fields'),
                cancelText: qt('supplier.copy.cancel'),
            }).then((result) => {
                if (result.isConfirmed) {
                    performQuotationImportApply(mode);
                }
            });
            return;
        }

        performQuotationImportApply(mode);
    }

    function selectedCurrency() {
        return document.getElementById('quotationCurrency')?.value || '';
    }

    function selectedRate() {
        return parseFloat(currencyRates[selectedCurrency()]) || 0;
    }

    function formatMaxTwo(value) {
        if (value === null || value === undefined || value === '' || !Number.isFinite(Number(value))) {
            return '—';
        }

        return Number(value).toLocaleString('en-US', {
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
        });
    }

    function normalizeEditableNumber(value) {
        const numeric = Number(value);
        return Number.isFinite(numeric) ? String(numeric) : String(value ?? '').trim();
    }

    function itemIsUnavailable(group) {
        const groupEl = resolveQuotationGroup(group);
        return groupEl?.querySelector('.item-availability-input')?.value === '0';
    }

    function setFieldValidity(input, valid, message = '') {
        const inputEl = input instanceof Element ? input : (input?.[0] instanceof Element ? input[0] : null);
        if (!inputEl) return;
        inputEl.setCustomValidity(valid ? '' : message);
        inputEl.classList.toggle('is-invalid', !valid);
    }

    function validateOfferQuantity(group, requireValue = false) {
        const groupEl = resolveQuotationGroup(group);
        if (!groupEl) return true;

        const inputEl = groupEl.querySelector('[data-availability-field="qty"]');
        if (!inputEl || itemIsUnavailable(groupEl)) {
            setFieldValidity(inputEl, true);
            return true;
        }

        const raw = String(inputEl.value ?? '').trim();
        const requested = Number(groupEl.dataset.requestedQty);
        const value = Number(raw);
        let message = '';

        if (raw === '' && requireValue) {
            message = qt('supplier.copy.offer_qty_is_required_for_an_available_item');
        } else if (raw !== '' && (!Number.isInteger(value) || value < 1)) {
            message = qt('supplier.copy.offer_qty_must_be_a_whole_number_of_at_least_1');
        } else if (raw !== '' && !quotationSurplusOffersAllowed && value > requested) {
            message = window.AdasiI18n.t('supplier.js.offer_limit', { requested });
        }

        setFieldValidity(inputEl, message === '', message);
        const feedbackEl = groupEl.querySelector('.offer-qty-feedback');
        if (feedbackEl) feedbackEl.textContent = message;
        return message === '';
    }

    function autoCalculateOfferWeight(group) {
        const groupEl = resolveQuotationGroup(group);
        if (!groupEl || itemIsUnavailable(groupEl)) return;

        const shape = groupEl.dataset.shape;
        const densityProfile = groupEl.dataset.densityProfile || 'steel';
        const isAluminium = densityProfile === 'aluminium';
        const flatFactor = isAluminium ? 0.00273 : 0.00785;
        const roundFactor = 0.006167;

        const thickness = Number(groupEl.querySelector('[data-availability-field="thickness"]')?.value) || 0;
        const width = Number(groupEl.querySelector('[data-availability-field="width"]')?.value) || 0;
        const dOuter = Number(groupEl.querySelector('[data-availability-field="d_outer"]')?.value) || 0;
        const dInner = Number(groupEl.querySelector('[data-availability-field="d_inner"]')?.value) || 0;

        const parsedLength = parseOfferLength(groupEl.querySelector('.offer-length-input')?.value);
        let length = 0;
        let isRange = false;

        if (parsedLength.valid && !parsedLength.empty) {
            if (parsedLength.isRange) {
                length = (parsedLength.min + parsedLength.max) / 2;
                isRange = true;
            } else {
                length = parsedLength.exact;
            }
        }

        if (length <= 0) return;

        let calculatedWeight = null;

        if (shape === 'Flat') {
            if (thickness > 0 && width > 0) {
                calculatedWeight = (thickness * width * length * flatFactor) / 1000;
            }
        } else if (shape === 'Round') {
            if (dOuter > 0) {
                calculatedWeight = (dOuter * dOuter * length * roundFactor) / 1000;
            }
        } else if (shape === 'Hollow') {
            if (dOuter > 0 && dInner > 0 && dOuter > dInner) {
                calculatedWeight = (((dOuter * dOuter) - (dInner * dInner)) * length * roundFactor) / 1000;
            }
        }

        if (calculatedWeight !== null && Number.isFinite(calculatedWeight) && calculatedWeight > 0) {
            const rounded = Number(calculatedWeight.toFixed(4));
            const weightInput = groupEl.querySelector('.offered-weight-input');
            if (weightInput) weightInput.value = String(rounded);
            setFieldValidity(weightInput, true);
            const manualOverrideEl = groupEl.querySelector('.offered-weight-manual-override');
            if (manualOverrideEl) manualOverrideEl.value = isRange ? '1' : '0';
            updateOfferWeightState(groupEl);
            recalculateQuotationRow(groupEl);
        }
    }

    function updateOfferWeightState(group) {
        const groupEl = resolveQuotationGroup(group);
        if (!groupEl) return false;

        const parsedLength = parseOfferLength(groupEl.querySelector('.offer-length-input')?.value);
        const isEstimated = parsedLength.isRange
            || groupEl.querySelector('.offered-weight-manual-override')?.value === '1';

        groupEl.querySelector('.offer-weight-indicator')?.classList.toggle('tw:hidden', itemIsUnavailable(groupEl) || !isEstimated);
        return isEstimated;
    }

    function validateOfferLength(group) {
        const groupEl = resolveQuotationGroup(group);
        if (!groupEl) return true;

        const inputEl = groupEl.querySelector('.offer-length-input');
        if (!inputEl || itemIsUnavailable(groupEl)) {
            setFieldValidity(inputEl, true);
            updateOfferWeightState(groupEl);
            return true;
        }

        const parsed = parseOfferLength(inputEl.value);
        let message = '';
        if (!parsed.valid) {
            message = parsed.reason === 'reversed'
                ? qt('supplier.copy.the_minimum_offer_length_cannot_exceed_the_maximum_length')
                : qt('supplier.copy.enter_one_length_e_g_2300_or_a_range_from_minimum_to_maximum_e_g_2300_2500');
        }

        setFieldValidity(inputEl, parsed.valid, message);
        const feedbackEl = groupEl.querySelector('.offer-length-feedback');
        if (feedbackEl) feedbackEl.textContent = message;
        if (parsed.valid && parsed.isRange) {
            const manualOverrideEl = groupEl.querySelector('.offered-weight-manual-override');
            if (manualOverrideEl) manualOverrideEl.value = '1';
        }
        updateOfferWeightState(groupEl);
        return parsed.valid;
    }

    function isAllItemsUnavailable() {
        const groups = document.querySelectorAll('.quotation-item-group');
        return groups.length > 0 && Array.from(groups).every((groupEl) => itemIsUnavailable(groupEl));
    }

    function refreshCurrencyState() {
        const currency = selectedCurrency();
        document.querySelectorAll('.currency-label').forEach((el) => {
            el.textContent = currency || '-';
        });
        const warningLabelEl = document.getElementById('currencyWarningLabel');
        if (warningLabelEl) warningLabelEl.textContent = currency || '-';
        const allUnavailable = isAllItemsUnavailable();
        document.getElementById('currencyRateWarning')?.classList.toggle('tw:hidden', allUnavailable || !currency || selectedRate() > 0);
        calculateTotal();
    }

    function setQuotationPickerState(pickerEl, inputEls, disabled, restoreRequired = false) {
        inputEls.forEach((inputEl) => {
            if (disabled) {
                inputEl.removeAttribute('required');
                inputEl.classList.remove('is-invalid');
                inputEl.disabled = true;
                inputEl.setAttribute('aria-disabled', 'true');
            } else {
                if (restoreRequired) {
                    inputEl.setAttribute('required', 'required');
                }
                inputEl.disabled = false;
                inputEl.removeAttribute('aria-disabled');
            }
        });

        pickerEl?.querySelectorAll('[data-calendar-trigger]').forEach((triggerEl) => {
            triggerEl.disabled = disabled;
            if (disabled) {
                triggerEl.setAttribute('aria-disabled', 'true');
                triggerEl.setAttribute('tabindex', '-1');
            } else {
                triggerEl.removeAttribute('aria-disabled');
                triggerEl.removeAttribute('tabindex');
            }
        });

        if (pickerEl) {
            if (disabled) {
                pickerEl.setAttribute('data-calendar-required', 'false');
                pickerEl.setAttribute('data-calendar-disabled', 'true');
                pickerEl.classList.add('is-disabled');
                pickerEl.dispatchEvent(new CustomEvent('adasi:calendar-close'));
            } else {
                if (restoreRequired) {
                    pickerEl.setAttribute('data-calendar-required', 'true');
                }
                pickerEl.setAttribute('data-calendar-disabled', 'false');
                pickerEl.classList.remove('is-disabled');
            }
            pickerEl.querySelectorAll('[class~="tw:text-error"]').forEach((errEl) => {
                errEl.classList.toggle('tw:hidden', disabled);
            });
        }
    }

    function updateCommercialTermsState() {
        const allUnavailable = isAllItemsUnavailable();
        const currencyEl = document.getElementById('quotationCurrency');
        const deliveryInputs = Array.from(document.querySelectorAll('[name="estimated_delivery"]'));
        const deliveryPicker = deliveryInputs[0]?.closest('[data-adasi-date-picker]') || null;
        const paymentTermsEls = Array.from(document.querySelectorAll('[name="payment_terms"]'));
        const paymentTermsGroup = paymentTermsEls[0]?.closest('div') || null;
        const validityInputs = Array.from(document.querySelectorAll('#validityPeriod, [name="validity_period"]'));
        const validityPicker = validityInputs[0]?.closest('[data-adasi-date-picker]') || null;
        const rateWarningEl = document.getElementById('currencyRateWarning');
        const termsNoticeEl = document.getElementById('allUnavailableTermsNotice');

        if (allUnavailable) {
            if (currencyEl) {
                currencyEl.removeAttribute('required');
                currencyEl.classList.remove('is-invalid');
            }

            // Estimated Delivery & Validity Period pickers
            setQuotationPickerState(deliveryPicker, deliveryInputs, true);
            setQuotationPickerState(validityPicker, validityInputs, true);
            validityPicker?.querySelector('#validityPeriod-help')?.classList.add('tw:opacity-40');

            // Payment Terms: disable textarea, remove validation, hide asterisks
            paymentTermsEls.forEach((el) => {
                el.removeAttribute('required');
                el.classList.remove('is-invalid');
                el.disabled = true;
                el.setAttribute('aria-disabled', 'true');
                el.classList.add('tw:bg-surface-container', 'tw:opacity-50', 'tw:cursor-not-allowed');
            });
            paymentTermsGroup?.querySelectorAll('[class~="tw:text-error"]').forEach((errEl) => {
                errEl.classList.add('tw:hidden');
            });

            rateWarningEl?.classList.add('tw:hidden');
            termsNoticeEl?.classList.remove('tw:hidden');
        } else {
            currencyEl?.setAttribute('required', 'required');

            // Estimated Delivery & Validity Period pickers
            setQuotationPickerState(deliveryPicker, deliveryInputs, false, true);
            setQuotationPickerState(validityPicker, validityInputs, false, false);
            validityPicker?.querySelector('#validityPeriod-help')?.classList.remove('tw:opacity-40');

            // Payment Terms: enable textarea, restore validation, show asterisks
            paymentTermsEls.forEach((el) => {
                el.setAttribute('required', 'required');
                el.disabled = false;
                el.removeAttribute('aria-disabled');
                el.classList.remove('tw:bg-surface-container', 'tw:opacity-50', 'tw:cursor-not-allowed');
            });
            paymentTermsGroup?.querySelectorAll('[class~="tw:text-error"]').forEach((errEl) => {
                errEl.classList.remove('tw:hidden');
            });

            termsNoticeEl?.classList.add('tw:hidden');
            refreshCurrencyState();
        }
    }

    function setItemUnavailable(group, unavailable) {
        const groupEl = resolveQuotationGroup(group);
        if (!groupEl) return;

        groupEl.querySelectorAll('.item-availability-input').forEach((el) => {
            el.value = unavailable ? '0' : '1';
        });
        groupEl.querySelectorAll('.item-not-available-toggle').forEach((el) => {
            el.checked = unavailable;
        });
        groupEl.querySelectorAll('.quotation-offer-row').forEach((el) => {
            el.classList.toggle('is-unavailable', unavailable);
        });
        groupEl.querySelectorAll('.offer-disable-when-unavailable').forEach((el) => {
            el.disabled = unavailable;
            el.setAttribute('aria-disabled', unavailable ? 'true' : 'false');
        });
        groupEl.querySelectorAll('.mtc-file-label').forEach((el) => {
            el.setAttribute('aria-disabled', unavailable ? 'true' : 'false');
        });

        groupEl.querySelectorAll('.availability-toggle').forEach((toggleBtn) => {
            toggleBtn.classList.toggle('is-available', !unavailable);
            toggleBtn.classList.toggle('is-unavailable', unavailable);
            toggleBtn.setAttribute('aria-checked', unavailable ? 'false' : 'true');
            const labelEl = toggleBtn.querySelector('.item-availability-label');
            if (labelEl) {
                labelEl.textContent = unavailable ? qt('supplier.copy.not_available') : qt('supplier.copy.available');
            }
            const iconWrap = toggleBtn.querySelector('.availability-toggle__icon');
            const icon = cloneTemplate(unavailable ? 'availability-icon-unavailable' : 'availability-icon-available');
            if (iconWrap && icon) iconWrap.replaceChildren(icon);
        });

        const placeholderText = unavailable
            ? qt('supplier.copy.e_g_out_of_stock_earliest_rolling_schedule_next_quarter')
            : qt('supplier.copy.e_g_mill_tolerance_0_5mm_prime_grade_mtc_included');

        groupEl.querySelectorAll('.quotation-item-notes, .quotation-notes-draft').forEach((el) => {
            el.setAttribute('placeholder', placeholderText);
        });
        groupEl.querySelectorAll('.quotation-notes-trigger').forEach((el) => {
            el.disabled = unavailable;
            el.setAttribute('aria-disabled', unavailable ? 'true' : 'false');
        });

        if (unavailable) {
            groupEl.querySelectorAll('.offer-disable-when-unavailable').forEach((el) => {
                el.setCustomValidity?.('');
                el.classList.remove('is-invalid');
            });
            groupEl.querySelectorAll('.offer-qty-feedback, .offer-length-feedback').forEach((el) => {
                el.textContent = '';
            });
        }

        updateOfferWeightState(groupEl);
        recalculateQuotationRow(groupEl);
        updateCommercialTermsState();
    }

    function updateOfferRowState(group) {
        const groupEl = resolveQuotationGroup(group);
        if (!groupEl) return;
        setItemUnavailable(groupEl, itemIsUnavailable(groupEl));
        validateOfferQuantity(groupEl);
        validateOfferLength(groupEl);
    }

    function recalculateQuotationRow(group) {
        const groupEl = resolveQuotationGroup(group);
        if (!groupEl) return { amount: 0, idr: 0 };

        const unavailable = itemIsUnavailable(groupEl);
        const price = Number(groupEl.querySelector('.price-input')?.value);
        const requestedTotalWeight = Number(groupEl.dataset.requestedTotalWeight) || 0;
        const offeredQty = Number(groupEl.querySelector('[data-availability-field="qty"]')?.value);
        const offeredWeight = Number(groupEl.querySelector('.offered-weight-input')?.value);
        const rate = selectedRate();

        const setGroupDisplay = (selector, text) => {
            groupEl.querySelectorAll(selector).forEach((el) => {
                el.textContent = text;
            });
        };

        if (unavailable) {
            setGroupDisplay('.requested-price-display, .requested-amount-display, .offer-total-weight-display, .offer-amount-display', '—');
            setGroupDisplay('.requested-idr-display, .offer-idr-display', '');
            return { amount: 0, idr: 0 };
        }

        const hasPrice = Number.isFinite(price) && price > 0;
        const offerTotalWeight = Number.isFinite(offeredQty) && offeredQty > 0
            && Number.isFinite(offeredWeight) && offeredWeight > 0
            ? offeredQty * offeredWeight
            : null;
        const requestedAmount = hasPrice ? requestedTotalWeight * price : null;
        const offerAmount = hasPrice && offerTotalWeight !== null ? offerTotalWeight * price : null;

        setGroupDisplay('.requested-price-display', hasPrice ? formatMaxTwo(price) : '—');
        setGroupDisplay('.requested-amount-display', requestedAmount === null ? '—' : formatMaxTwo(requestedAmount));
        setGroupDisplay('.offer-total-weight-display', offerTotalWeight === null ? '—' : formatMaxTwo(offerTotalWeight));
        setGroupDisplay('.offer-amount-display', offerAmount === null ? '—' : formatMaxTwo(offerAmount));

        return {
            qty: Number.isInteger(offeredQty) && offeredQty > 0 ? offeredQty : 0,
            kg: offerTotalWeight ?? 0,
            amount: offerAmount ?? 0,
            idr: offerAmount !== null && rate > 0 ? offerAmount * rate : 0,
        };
    }

    // Preview only: the server recomputes every amount on save (Decision 06).
    function recalculateQuotationTotals() {
        let totalQty = 0;
        let totalKg = 0;
        let totalAmount = 0;
        let totalIdr = 0;
        document.querySelectorAll('.quotation-item-group').forEach((groupEl) => {
            const totals = recalculateQuotationRow(groupEl);
            totalQty += totals.qty ?? 0;
            totalKg += totals.kg ?? 0;
            totalAmount += totals.amount;
            totalIdr += totals.idr;
        });

        const totalQtyEl = document.getElementById('totalOfferedQty');
        const totalKgEl = document.getElementById('totalOfferedKg');
        const totalAmountEl = document.getElementById('totalAmount');
        if (totalQtyEl) totalQtyEl.textContent = formatMaxTwo(totalQty);
        if (totalKgEl) totalKgEl.textContent = formatMaxTwo(totalKg);
        if (totalAmountEl) totalAmountEl.textContent = formatMaxTwo(totalAmount);
        return totalIdr;
    }

    function calculateTotal() {
        recalculateQuotationTotals();
    }

    const requestedValueAttributes = {
        qty: 'data-requested-qty',
        thickness: 'data-requested-thickness',
        d_outer: 'data-requested-d-outer',
        d_inner: 'data-requested-d-inner',
        width: 'data-requested-width',
        length: 'data-requested-length',
        weight: 'data-requested-weight',
    };

    function copyButtonElement(candidate) {
        const button = candidate?.currentTarget || candidate;
        const resolved = button instanceof Element ? button : (button?.[0] instanceof Element ? button[0] : null);

        return resolved && typeof resolved.closest === 'function' ? resolved : null;
    }

    function copyRequestedValues(candidate) {
        const button = copyButtonElement(candidate);
        const row = button?.closest('.quotation-item-group');

        if (!row) {
            return false;
        }

        setItemUnavailable(row, false);
        let copied = false;

        Object.entries(requestedValueAttributes).forEach(([field, attribute]) => {
            const value = normalizedRequestedValue(button.getAttribute(attribute));

            if (value === '') {
                return;
            }

            const input = field === 'weight'
                ? row.querySelector('.offered-weight-input')
                : row.querySelector(`[data-availability-field="${field}"]`);

            if (!input) {
                return;
            }

            input.value = value;
            dispatchFieldInputAndChange(input);
            copied = true;
        });

        if (copied) {
            const overrideInput = row.querySelector('.offered-weight-manual-override');
            if (overrideInput) overrideInput.value = '0';
            validateOfferQuantity(row);
            validateOfferLength(row);
            updateOfferWeightState(row);
            recalculateQuotationRow(row);
            row.classList.add('availability-copied');
            setTimeout(() => row.classList.remove('availability-copied'), 900);
        }

        return copied;
    }

    function copyAllRequestedValues() {
        let copiedRows = 0;

        document.querySelectorAll('.copy-from-pr-btn').forEach((button) => {
            if (copyRequestedValues(button)) {
                copiedRows++;
            }
        });

        if (copiedRows > 0) {
            showCopyFeedback(window.AdasiI18n.choice('supplier.js.requested_copied', copiedRows));
        }

        return copiedRows;
    }

    function showCopyFeedback(message) {
        if (window.AdasiToast && typeof window.AdasiToast.success === 'function') {
            window.AdasiToast.success(message, {
                title: qt('supplier.copy.values_copied'),
                autoClose: 2000,
            });
        } else if (window.AdasiToast && typeof window.AdasiToast.show === 'function') {
            window.AdasiToast.show({
                type: 'success',
                title: qt('supplier.copy.values_copied'),
                message,
                autoClose: 2000,
            });
        }
    }

    function syncQuotationNotesTriggerUi(cell, val) {
        if (!cell) return;
        const trigger = cell.querySelector('[data-notes-trigger]');
        const triggerText = trigger?.querySelector('.quotation-notes-trigger__text');
        if (!trigger) return;

        if (val) {
            if (triggerText) triggerText.textContent = val;
            trigger.classList.add('has-notes');
            trigger.setAttribute('title', val);
            if (!trigger.querySelector('.quotation-notes-trigger__badge')) {
                const badge = document.createElement('span');
                badge.className = 'quotation-notes-trigger__badge';
                badge.setAttribute('aria-hidden', 'true');
                badge.setAttribute('title', qt('common.final_review.note_entered'));
                trigger.appendChild(badge);
            }
        } else {
            if (triggerText) triggerText.textContent = qt('supplier.copy.add_note');
            trigger.classList.remove('has-notes');
            trigger.setAttribute('title', qt('supplier.copy.click_to_add_notes'));
            trigger.querySelector('.quotation-notes-trigger__badge')?.remove();
        }
    }

    function validateQuotationRows(requireCompleteOffer) {
        let valid = true;
        let firstInvalid = null;

        document.querySelectorAll('.quotation-item-group').forEach((groupEl) => {
            if (itemIsUnavailable(groupEl)) return;

            if (!validateOfferQuantity(groupEl, requireCompleteOffer)) valid = false;
            if (!validateOfferLength(groupEl)) valid = false;

            const priceEl = groupEl.querySelector('.price-input');
            const price = Number(priceEl?.value);
            const priceValid = String(priceEl?.value ?? '').trim() !== '' && Number.isFinite(price) && price > 0;
            setFieldValidity(priceEl, priceValid, qt('supplier.copy.price_kg_must_be_greater_than_zero_for_an_available_item'));
            if (!priceValid) valid = false;

            const weightEl = groupEl.querySelector('.offered-weight-input');
            const weightRaw = String(weightEl?.value ?? '').trim();
            const weight = Number(weightRaw);
            const weightValid = !requireCompleteOffer || (weightRaw !== '' && Number.isFinite(weight) && weight > 0);
            setFieldValidity(weightEl, weightValid, qt('supplier.copy.offer_kg_unit_is_required_and_must_be_greater_than_zero_for_a_final_available_offer'));
            if (!weightValid) valid = false;

            if (!firstInvalid) {
                firstInvalid = groupEl.querySelector('.is-invalid') || null;
            }
        });

        if (!valid) {
            firstInvalid?.focus();
            firstInvalid?.reportValidity?.();
        }

        return valid;
    }

    function submitForm(action) {
        if (action === 'submitted') {
            confirmSubmit();
            return;
        }

        if (!validateQuotationRows(false)) {
            return;
        }

        const form = document.getElementById('quotationForm');
        const activeBtn = document.getElementById('btnSaveDraft');
        if (form && activeBtn) {
            form._lastClickedButton = activeBtn;
        }
        const actionEl = document.getElementById('formAction');
        if (actionEl) actionEl.value = action;
        if (form && typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form?.submit();
        }
    }

    function confirmSubmit() {
        const allUnavailable = isAllItemsUnavailable();
        const formEl = document.getElementById('quotationForm');

        if (!allUnavailable && formEl) {
            let isValid = true;
            formEl.querySelectorAll('input[required], select[required], [data-calendar-required="true"] [data-calendar-native-input], #validityPeriod').forEach((el) => {
                if (!el.value) {
                    isValid = false;
                    el.classList.add('is-invalid');
                } else {
                    el.classList.remove('is-invalid');
                }
            });

            if (!isValid || !validateQuotationRows(true)) {
                const firstInvalid = formEl.querySelector('.is-invalid');
                const calendarTrigger = firstInvalid?.closest('[data-adasi-date-picker], [data-adasi-date-range]')?.querySelector('[data-calendar-trigger], [data-calendar-boundary]');
                (calendarTrigger || firstInvalid)?.focus();
                firstInvalid?.reportValidity?.();
                return;
            }

            if (!formEl.checkValidity()) {
                formEl.reportValidity();
                return;
            }
        }

        window.AdasiAlert.confirm({
            title: allUnavailable
                ? qt('supplier.copy.submit_quotation_with_all_requested_items_marked_not_available')
                : (submitCopy.title || ''),
            text: allUnavailable
                ? qt('supplier.copy.requested_rows_remain_visible_but_this_quotation_contains_no_available_commercial_offer_lines')
                : (submitCopy.text || ''),
            type: 'warning',
            confirmText: submitCopy.confirmText || '',
            cancelText: qt('supplier.copy.cancel'),
        }).then((result) => {
            if (result.isConfirmed) {
                const submitBtn = document.getElementById('btnSubmitQuotation');
                if (formEl && submitBtn) {
                    formEl._lastClickedButton = submitBtn;
                }
                const actionEl = document.getElementById('formAction');
                if (actionEl) actionEl.value = 'submitted';
                if (formEl && typeof formEl.requestSubmit === 'function') {
                    formEl.requestSubmit();
                } else {
                    formEl?.submit();
                }
            }
        });
    }

    // Auto-save logic (session-scoped to prevent persistent localStorage residue on shared devices)
    const prId = String(config.prHash || '');
    const draftUserId = Number(config.draftUserId) || 0;
    const draftKey = 'quotation_draft_' + draftUserId + '_' + prId;
    let quotationAvailabilityLocked = false;

    function clearQuotationDraftStorage() {
        try { sessionStorage.removeItem(draftKey); } catch { /* Storage may be blocked. */ }
        try { localStorage.removeItem(draftKey); } catch { /* Storage may be blocked. */ }
    }

    function saveDraft() {
        if (quotationAvailabilityLocked) {
            return;
        }
        const badgeEl = document.getElementById('autoSaveBadge');
        if (badgeEl) {
            badgeEl.classList.remove('tw:hidden', 'ui-status-chip--success', 'ui-status-chip--error');
            badgeEl.classList.add('ui-status-chip--neutral');
            const spinner = document.createElement('span');
            spinner.className = 'ui-spinner tw:me-1';
            spinner.setAttribute('aria-hidden', 'true');
            badgeEl.replaceChildren(spinner, document.createTextNode(qt('supplier.audit_ui.saving')));
        }

        try {
            const formEl = document.getElementById('quotationForm');
            const data = {};
            if (formEl) {
                for (const [name, value] of new FormData(formEl).entries()) {
                    if (typeof value === 'string' && name !== '_token' && name !== 'action') {
                        data[name] = value;
                    }
                }
            }
            if (config.revisionDraftVersion) data.revisionDraftVersion = config.revisionDraftVersion;
            sessionStorage.setItem(draftKey, JSON.stringify(data));
            try { localStorage.removeItem(draftKey); } catch { /* Storage may be blocked. */ }

            setTimeout(() => {
                if (!badgeEl) return;
                badgeEl.classList.remove('ui-status-chip--neutral');
                badgeEl.classList.add('ui-status-chip--success');
                badgeEl.textContent = qt('supplier.copy.draft_saved');
                setTimeout(() => {
                    badgeEl.classList.add('tw:hidden');
                }, 2000);
            }, 300);
        } catch {
            if (!badgeEl) return;
            badgeEl.classList.remove('ui-status-chip--neutral', 'ui-status-chip--success');
            badgeEl.classList.add('ui-status-chip--error');
            badgeEl.textContent = qt('supplier.copy.save_failed');
        }
    }

    function loadDraft() {
        let saved;
        try { localStorage.removeItem(draftKey); } catch { /* Purge legacy persistent draft. */ }
        try { saved = sessionStorage.getItem(draftKey); } catch { return; }
        if (!saved) {
            return;
        }

        let data;
        try { data = JSON.parse(saved); } catch { return; }
        if (config.revisionDraftVersion && data?.revisionDraftVersion !== config.revisionDraftVersion) return;
        for (const key in data) {
            const val = data[key];
            if (typeof val !== 'string') continue;
            document.querySelectorAll(`[name="${CSS.escape(key)}"]`).forEach((element) => {
                if (element.type !== 'file' && !element.value) {
                    element.value = val;
                }
            });
        }

        document.querySelectorAll('.quotation-item-group').forEach((groupEl) => {
            setItemUnavailable(groupEl, itemIsUnavailable(groupEl));
            validateOfferQuantity(groupEl);
            validateOfferLength(groupEl);
        });
        recalculateQuotationTotals();
        document.querySelectorAll('.quotation-notes-cell').forEach((cell) => {
            syncQuotationNotesTriggerUi(cell, String(cell.querySelector('.quotation-item-notes')?.value || '').trim());
        });

        const badgeEl = document.getElementById('autoSaveBadge');
        if (badgeEl) {
            badgeEl.classList.remove('tw:hidden', 'ui-status-chip--error', 'ui-status-chip--neutral');
            badgeEl.classList.add('ui-status-chip--success');
            badgeEl.textContent = qt('supplier.copy.draft_restored');
            setTimeout(() => badgeEl.classList.add('tw:hidden'), 3000);
        }
    }

    function applyMtcToTargets(mtcApplyBtn) {
        const mode = mtcApplyBtn.dataset.mtcApply; // 'same_material' or 'all_available'
        const sourceContainer = mtcApplyBtn.closest('[data-mtc-container]');
        const sourceGroup = sourceContainer?.closest('.quotation-item-group');
        const sourceMaterialName = String(sourceGroup?.dataset.materialName || '').trim();
        const sourceInput = sourceContainer?.querySelector('.mtc-file-input');
        const sourceFile = sourceInput?.files?.[0] || null;
        const sourceAttachmentId = sourceContainer?.querySelector('.mtc-copy-attachment-id')?.value
            || sourceContainer?.getAttribute('data-existing-attachment-id')
            || null;
        const sourceFileName = String(sourceContainer?.querySelector('.mtc-file-name')?.textContent || '').trim();
        const sourceServerLink = sourceContainer?.querySelector('[data-mtc-server-link]')?.getAttribute('href') || null;

        if (!sourceFile && !sourceAttachmentId) {
            window.AdasiToast?.error?.(qt('supplier.copy.please_upload_or_select_an_mtc_file_first_before_copying'));
            return;
        }

        const targetList = [];
        document.querySelectorAll('.quotation-item-group').forEach((targetGroup) => {
            if (targetGroup === sourceGroup) return;

            const isAvailable = targetGroup.querySelector('.item-availability-input')?.value === '1'
                && !targetGroup.classList.contains('is-unavailable');
            if (!isAvailable) return;

            const targetMaterialName = String(targetGroup.dataset.materialName || '').trim();
            if (mode === 'same_material' && targetMaterialName.toLowerCase() !== sourceMaterialName.toLowerCase()) {
                return;
            }

            const targetContainer = targetGroup.querySelector('[data-mtc-container]');
            const targetInput = targetContainer?.querySelector('.mtc-file-input') || null;
            const hasExistingFile = (targetInput?.files && targetInput.files.length > 0)
                || (targetContainer?.querySelector('.mtc-copy-attachment-id')?.value || '') !== ''
                || (!targetContainer?.querySelector('[data-mtc-card]')?.classList.contains('tw:hidden')
                    && String(targetContainer?.querySelector('.mtc-file-name')?.textContent || '').trim() !== '');

            targetList.push({
                group: targetGroup,
                container: targetContainer,
                input: targetInput,
                hasExistingFile,
            });
        });

        if (targetList.length === 0) {
            const msg = mode === 'same_material'
                ? qt('common.final_review.no_same_material').replace(':material', sourceMaterialName)
                : qt('supplier.copy.no_other_available_items_found');
            window.AdasiToast?.info?.(msg);
            return;
        }

        const overwriteTargets = targetList.filter((t) => t.hasExistingFile);

        const executeApply = () => {
            let appliedCount = 0;
            targetList.forEach((itemTarget) => {
                const tCont = itemTarget.container;
                const tInput = itemTarget.input;

                if (sourceFile && tInput) {
                    try {
                        const dt = new DataTransfer();
                        dt.items.add(sourceFile);
                        tInput.files = dt.files;
                        const copyInput = tCont?.querySelector('.mtc-copy-attachment-id');
                        const keepInput = tCont?.querySelector('.mtc-keep-existing-attachment');
                        if (copyInput) copyInput.value = '';
                        if (keepInput) keepInput.value = '0';
                        tInput.dispatchEvent(new Event('change', { bubbles: true }));
                        appliedCount++;
                    } catch (err) {
                        window.AdasiDebug?.error('DataTransfer copy failed:', err);
                    }
                } else if (sourceAttachmentId) {
                    if (tInput) tInput.value = '';
                    const copyInput = tCont?.querySelector('.mtc-copy-attachment-id');
                    const keepInput = tCont?.querySelector('.mtc-keep-existing-attachment');
                    if (copyInput) copyInput.value = sourceAttachmentId;
                    if (keepInput) keepInput.value = '0';

                    const tFileName = tCont?.querySelector('.mtc-file-name');
                    if (tFileName) {
                        tFileName.textContent = sourceFileName;
                        tFileName.setAttribute('title', sourceFileName);
                    }
                    tCont?.querySelector('[data-mtc-empty]')?.classList.add('tw:hidden');
                    tCont?.querySelector('[data-mtc-card]')?.classList.remove('tw:hidden');

                    const tServerLink = tCont?.querySelector('[data-mtc-server-link]');
                    if (sourceServerLink) {
                        if (tServerLink) {
                            tServerLink.setAttribute('href', sourceServerLink);
                            tServerLink.classList.remove('tw:hidden');
                        } else {
                            const actionsEl = tCont?.querySelector('.mtc-file-card__actions');
                            const linkEl = actionsEl ? cloneTemplate('mtc-view-link') : null;
                            if (linkEl) {
                                linkEl.setAttribute('href', sourceServerLink);
                                actionsEl.prepend(linkEl);
                            }
                        }
                    }
                    appliedCount++;
                }
            });

            window.AdasiToast?.success?.(window.AdasiI18n.choice('supplier.js.mtc_applied', appliedCount));
        };

        if (overwriteTargets.length > 0) {
            if (window.AdasiAlert && typeof window.AdasiAlert.confirm === 'function') {
                window.AdasiAlert.confirm({
                    title: qt('supplier.copy.overwrite_existing_mtc_files'),
                    text: window.AdasiI18n.t('supplier.js.mtc_overwrite_file', { count: overwriteTargets.length, file: sourceFileName }),
                    type: 'warning',
                    confirmText: window.AdasiI18n.t('supplier.js.overwrite_confirm'),
                    cancelText: qt('supplier.copy.cancel'),
                }).then((result) => {
                    if (result.isConfirmed) {
                        executeApply();
                    }
                });
            } else if (window.confirm(window.AdasiI18n.t('supplier.js.mtc_overwrite', { count: overwriteTargets.length }))) {
                executeApply();
            }
        } else {
            executeApply();
        }
    }

    function removeMtcFile(mtcRemoveBtn) {
        const container = mtcRemoveBtn.closest('[data-mtc-container]');
        const input = container?.querySelector('.mtc-file-input');
        const fileNameEl = container?.querySelector('.mtc-file-name');
        const copyInput = container?.querySelector('.mtc-copy-attachment-id');
        const keepInput = container?.querySelector('.mtc-keep-existing-attachment');
        if (input) input.value = '';
        if (copyInput) copyInput.value = '';
        if (keepInput) keepInput.value = '0';
        if (fileNameEl) {
            delete fileNameEl.dataset.defaultName;
            fileNameEl.removeAttribute('data-default-name');
            fileNameEl.textContent = '';
            fileNameEl.removeAttribute('title');
        }
        container?.querySelector('[data-mtc-card]')?.classList.add('tw:hidden');
        container?.querySelector('[data-mtc-empty]')?.classList.remove('tw:hidden');
    }

    function syncMtcInput(mtcInput) {
        const fileName = mtcInput.files?.[0]?.name;
        const container = mtcInput.closest('[data-mtc-container]');
        const card = container?.querySelector('[data-mtc-card]');
        const empty = container?.querySelector('[data-mtc-empty]');
        const fileNameEl = container?.querySelector('.mtc-file-name');
        const defaultName = fileNameEl?.dataset.defaultName;
        const copyInput = container?.querySelector('.mtc-copy-attachment-id');
        const keepInput = container?.querySelector('.mtc-keep-existing-attachment');
        const serverLinkEl = container?.querySelector('[data-mtc-server-link]');

        if (fileName) {
            if (copyInput) copyInput.value = '';
            if (keepInput) keepInput.value = '0';
            if (fileNameEl) {
                fileNameEl.textContent = fileName;
                fileNameEl.setAttribute('title', fileName);
            }
            empty?.classList.add('tw:hidden');
            card?.classList.remove('tw:hidden');
            serverLinkEl?.classList.add('tw:hidden');
        } else if (copyInput?.value) {
            // If a copy attachment ID was set, keep card visible
            empty?.classList.add('tw:hidden');
            card?.classList.remove('tw:hidden');
        } else if (defaultName && keepInput?.value === '1') {
            if (fileNameEl) {
                fileNameEl.textContent = defaultName;
                fileNameEl.setAttribute('title', defaultName);
            }
            empty?.classList.add('tw:hidden');
            card?.classList.remove('tw:hidden');
            serverLinkEl?.classList.remove('tw:hidden');
        } else {
            if (fileNameEl) {
                fileNameEl.textContent = '';
                fileNameEl.removeAttribute('title');
            }
            card?.classList.add('tw:hidden');
            empty?.classList.remove('tw:hidden');
        }
    }

    function bindDragToScroll(qScroll) {
        if (!qScroll) return;
        let isDown = false;
        let startX = 0;
        let startScrollLeft = 0;

        qScroll.addEventListener('mousedown', (e) => {
            if (e.button !== 0) return;
            if (e.target.closest('input, select, textarea, button, a, label, [role="button"], .dropdown-menu, dialog, .ui-native-dialog')) {
                return;
            }
            isDown = true;
            startX = e.pageX;
            startScrollLeft = qScroll.scrollLeft;
            qScroll.style.cursor = 'grabbing';
            qScroll.style.userSelect = 'none';
        });

        window.addEventListener('mousemove', (e) => {
            if (!isDown) return;
            e.preventDefault();
            const walk = e.pageX - startX;
            qScroll.scrollLeft = startScrollLeft - walk;
        });

        window.addEventListener('mouseup', () => {
            if (isDown) {
                isDown = false;
                qScroll.style.cursor = '';
                qScroll.style.removeProperty('user-select');
            }
        });
    }

    function boot() {
        const importModeDescriptions = {
            fill_empty: qt('supplier.copy.only_fills_offer_fields_that_are_still_empty_existing_values_entered_in_the_form_are_preserved'),
            replace: qt('supplier.copy.replaces_the_matching_offer_fields_for_the_same_pr_items_using_values_from_the_spreadsheet_it_does_n'),
        };
        const importModeEl = document.getElementById('quotationImportMode');
        const importModeHelpEl = document.getElementById('quotationImportModeHelp');
        const updateQuotationImportModeHelp = () => {
            if (importModeHelpEl && importModeEl) {
                importModeHelpEl.textContent = importModeDescriptions[importModeEl.value] || '';
            }
        };

        document.getElementById('btnParseQuotationImport')?.addEventListener('click', parseQuotationImport);
        document.getElementById('btnApplyQuotationImport')?.addEventListener('click', applyQuotationImport);
        importModeEl?.addEventListener('change', updateQuotationImportModeHelp);
        updateQuotationImportModeHelp();

        document.addEventListener('click', (event) => {
            const target = event.target;
            const button = target && typeof target.closest === 'function'
                ? target.closest('#copyAllRequested, .copy-from-pr-btn')
                : null;

            if (!button) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();

            if (button.id === 'copyAllRequested') {
                copyAllRequestedValues();
                return;
            }

            if (copyRequestedValues(button)) {
                showCopyFeedback(qt('supplier.copy.requested_values_copied_to_row'));
            }
        });

        document.addEventListener('click', (e) => {
            const target = e.target;
            if (!(target instanceof Element)) return;

            const submitTrigger = target.closest('[data-quotation-submit]');
            if (submitTrigger) {
                e.preventDefault();
                if (submitTrigger.dataset.quotationSubmit === 'final') {
                    confirmSubmit();
                } else {
                    submitForm('draft');
                }
                return;
            }

            const mtcTriggerBtn = target.closest('[data-mtc-trigger-input]');
            if (mtcTriggerBtn) {
                e.preventDefault();
                const inputId = mtcTriggerBtn.getAttribute('data-mtc-trigger-input');
                const fileInput = (inputId ? document.getElementById(inputId) : null)
                    || mtcTriggerBtn.closest('[data-mtc-container]')?.querySelector('.mtc-file-input');
                if (fileInput && !fileInput.disabled) {
                    fileInput.click();
                }
                return;
            }

            const mtcRemoveBtn = target.closest('[data-mtc-remove]');
            if (mtcRemoveBtn) {
                e.preventDefault();
                removeMtcFile(mtcRemoveBtn);
                return;
            }

            const mtcApplyBtn = target.closest('[data-mtc-apply]');
            if (mtcApplyBtn) {
                e.preventDefault();
                applyMtcToTargets(mtcApplyBtn);
                return;
            }

            const availabilityToggle = target.closest('[data-availability-toggle]');
            if (availabilityToggle) {
                e.preventDefault();
                const groupEl = availabilityToggle.closest('.quotation-item-group');
                const checkbox = groupEl?.querySelector('.item-not-available-toggle');
                const newUnavailable = !checkbox?.checked;
                if (checkbox) checkbox.checked = newUnavailable;
                setItemUnavailable(groupEl, newUnavailable);
                recalculateQuotationTotals();
                updateCommercialTermsState();
            }
        });

        // Notes popover open/save/cancel is owned by AdasiMatrixGrid; keep the trigger label in sync.
        document.addEventListener('adasi:matrix-note-commit', (event) => {
            const cell = event.detail?.cell;
            if (!cell?.classList?.contains('quotation-notes-cell')) return;
            syncQuotationNotesTriggerUi(cell, String(event.detail.value || '').trim());
        });

        document.addEventListener('change', (e) => {
            const target = e.target;
            if (!(target instanceof Element)) return;

            const mtcInput = target.closest('.mtc-file-input');
            if (mtcInput) {
                syncMtcInput(mtcInput);
                return;
            }

            if (target.closest('.quotation-item-notes')) {
                syncQuotationNotesTriggerUi(target.closest('td'), String(target.value || '').trim());
                return;
            }

            if (target.closest('.price-input, [data-availability-field="qty"]')) {
                const groupEl = target.closest('.quotation-item-group');
                validateOfferQuantity(groupEl);
                recalculateQuotationTotals();
                return;
            }

            if (target.closest('[data-availability-field="thickness"], [data-availability-field="width"], [data-availability-field="d_outer"], [data-availability-field="d_inner"]')) {
                const groupEl = target.closest('.quotation-item-group');
                autoCalculateOfferWeight(groupEl);
                recalculateQuotationTotals();
                return;
            }

            if (target.closest('.item-not-available-toggle')) {
                setItemUnavailable(target.closest('.quotation-item-group'), target.checked);
                recalculateQuotationTotals();
                updateCommercialTermsState();
            }
        });

        document.addEventListener('input', (e) => {
            const target = e.target;
            if (!(target instanceof Element)) return;

            if (target.closest('.quotation-item-notes')) {
                syncQuotationNotesTriggerUi(target.closest('td'), String(target.value || '').trim());
                return;
            }

            if (target.closest('.price-input, [data-availability-field="qty"]')) {
                const groupEl = target.closest('.quotation-item-group');
                validateOfferQuantity(groupEl);
                recalculateQuotationTotals();
                return;
            }

            if (target.closest('[data-availability-field="thickness"], [data-availability-field="width"], [data-availability-field="d_outer"], [data-availability-field="d_inner"]')) {
                const groupEl = target.closest('.quotation-item-group');
                autoCalculateOfferWeight(groupEl);
                recalculateQuotationTotals();
                return;
            }

            if (target.closest('.offered-weight-input')) {
                const groupEl = target.closest('.quotation-item-group');
                const overrideEl = groupEl?.querySelector('.offered-weight-manual-override');
                if (overrideEl) overrideEl.value = '1';
                updateOfferWeightState(groupEl);
                recalculateQuotationTotals();
                return;
            }

            if (target.closest('.offer-length-input')) {
                const groupEl = target.closest('.quotation-item-group');
                validateOfferLength(groupEl);
                autoCalculateOfferWeight(groupEl);
                recalculateQuotationTotals();
            }
        });

        document.addEventListener('focusout', (e) => {
            const lengthInput = e.target?.closest?.('.offer-length-input');
            if (!lengthInput) return;
            const groupEl = lengthInput.closest('.quotation-item-group');
            const parsed = parseOfferLength(lengthInput.value);
            if (parsed.valid && !parsed.empty) {
                lengthInput.value = formatOfferLength(parsed);
            }
            validateOfferLength(groupEl);
            autoCalculateOfferWeight(groupEl);
            recalculateQuotationTotals();
        });

        document.getElementById('quotationImportModal')?.addEventListener('adasi:modal-hidden', () => {
            if (quotationImportRequestInFlight) {
                return;
            }

            const fileInput = document.getElementById('quotationImportFile');
            if (fileInput) fileInput.value = '';
            if (importModeEl) importModeEl.value = 'fill_empty';
            updateQuotationImportModeHelp();
            document.getElementById('quotationImportResult')?.classList.add('tw:hidden');
            document.getElementById('quotationImportWarnings')?.replaceChildren();
            document.getElementById('quotationImportErrors')?.replaceChildren();
            document.getElementById('quotationImportPreviewBody')?.replaceChildren();
            const applyBtn = document.getElementById('btnApplyQuotationImport');
            if (applyBtn) applyBtn.disabled = true;
            quotationImportRows = [];
        });

        document.getElementById('quotationCurrency')?.addEventListener('change', refreshCurrencyState);

        refreshCurrencyState();
        document.querySelectorAll('.quotation-item-group').forEach((groupEl) => {
            setItemUnavailable(groupEl, itemIsUnavailable(groupEl));
            validateOfferQuantity(groupEl);
            validateOfferLength(groupEl);
        });
        recalculateQuotationTotals();
        updateCommercialTermsState();

        // Horizontal drag-to-scroll for table
        bindDragToScroll(document.querySelector('.quotation-table-scroll'));

        loadDraft();

        let autoSaveTimer;
        const quotationFormEl = document.getElementById('quotationForm');
        // The module loads lazily: fold the programmatic initial state (and any restored
        // session draft) into the unsaved-changes baseline unless the user already typed.
        if (quotationFormEl && !window.AdasiUnsaved?.hasUserInteracted?.(quotationFormEl)) {
            window.AdasiUnsaved?.resetSnapshot?.(quotationFormEl);
        }
        quotationFormEl?.addEventListener('adasi:quotation-cancelled', () => {
            quotationAvailabilityLocked = true;
            clearTimeout(autoSaveTimer);
            clearQuotationDraftStorage();
        });
        quotationFormEl?.addEventListener('adasi:form-success', () => {
            clearTimeout(autoSaveTimer);
            clearQuotationDraftStorage();
        });

        const handleQuotationDraftDirty = (e) => {
            if (!e.target?.matches('input, select, textarea') || quotationAvailabilityLocked) {
                return;
            }
            window.AdasiUnsaved?.markDirty?.();
            clearTimeout(autoSaveTimer);
            autoSaveTimer = setTimeout(saveDraft, 1200);
        };
        quotationFormEl?.addEventListener('input', handleQuotationDraftDirty);
        quotationFormEl?.addEventListener('change', handleQuotationDraftDirty);

        quotationFormEl?.addEventListener('submit', () => {
            clearTimeout(autoSaveTimer);
            window.AdasiUnsaved?.markClean?.();
            if (!window.AdasiAsyncForm) {
                clearQuotationDraftStorage();
            }
        });
    }

    return {
        boot,
        isAllItemsUnavailable,
        refreshCurrencyState,
        updateCommercialTermsState,
        copyRequestedValues,
        copyAllRequestedValues,
        submitForm,
        confirmSubmit,
    };
}

function normalizedRequestedValue(rawValue) {
    const value = String(rawValue ?? '').trim();

    if (value === '') {
        return '';
    }

    const numericValue = Number(value);

    if (!Number.isFinite(numericValue)) {
        return value;
    }

    return Number.isInteger(numericValue)
        ? String(numericValue)
        : String(Number(numericValue.toFixed(4)));
}

/** Parses an offer length: one value (`2300`) or a min-max range (`2300-2500`). */
export function parseOfferLength(value) {
    const raw = String(value ?? '').trim().replace(/–/g, '-');
    if (raw === '') {
        return { valid: true, empty: true, isRange: false };
    }

    const match = raw.match(/^([0-9]+(?:\.[0-9]+)?)\s*(?:-\s*([0-9]+(?:\.[0-9]+)?))?$/);
    if (!match) {
        return { valid: false, empty: false, reason: 'format' };
    }

    const first = Number(match[1]);
    const last = match[2] === undefined ? null : Number(match[2]);
    if (!Number.isFinite(first) || first <= 0 || (last !== null && (!Number.isFinite(last) || last <= 0))) {
        return { valid: false, empty: false, reason: 'positive' };
    }

    if (last !== null && first > last) {
        return { valid: false, empty: false, reason: 'reversed' };
    }

    return last === null
        ? { valid: true, empty: false, isRange: false, exact: first }
        : { valid: true, empty: false, isRange: true, min: first, max: last };
}

export function formatOfferLength(parsed) {
    if (!parsed?.valid || parsed.empty) return '';
    const normalize = (value) => {
        const numeric = Number(value);
        return Number.isFinite(numeric) ? String(numeric) : String(value ?? '').trim();
    };
    return parsed.isRange
        ? `${normalize(parsed.min)}-${normalize(parsed.max)}`
        : normalize(parsed.exact);
}

export function bootQuotationEntryForm(doc = document) {
    const form = doc.getElementById('quotationForm');
    if (!form || form.dataset.quotationEntryReady === 'true') return null;
    const config = readQuotationEntryConfig(doc);
    if (!config) return null;
    form.dataset.quotationEntryReady = 'true';

    bootAdasiMatrixGrids(form);
    const api = createQuotationEntryForm(config, doc);

    // Public hooks kept from the inline script (other scripts and tests rely on them).
    window.isAllItemsUnavailable = api.isAllItemsUnavailable;
    window.refreshCurrencyState = api.refreshCurrencyState;
    window.updateCommercialTermsState = api.updateCommercialTermsState;
    window.copyRequestedValues = api.copyRequestedValues;
    window.copyAllRequestedValues = api.copyAllRequestedValues;
    window.submitForm = api.submitForm;
    window.confirmSubmit = api.confirmSubmit;

    api.boot();
    return api;
}
