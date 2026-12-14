/**
 * Shared Infor LN "<Title> - Search" modal controller (`<x-ui.infor-search-dialog>`).
 *
 * Design & security contracts:
 * - Native `<dialog.ui-native-dialog>` opened via `showModal()` (or `AdasiModal`), NO redundant
 *   `role="dialog"` / `aria-modal="true"`.
 * - Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 * - Works cleanly inside or outside forms (no nested `<form method="dialog">`).
 * - Supports `All Fields (Keyword)` + per-column search (`text`, `number`, `date`, `select`),
 *   dynamic Exact Match availability, inline Modal Zoom (`Ctrl+B` / zoom button on freetext fields),
 *   `OK` (submit & close), `Cancel` / `Escape` (discard & close),
 *   and `Clear Fields` (clear modal inputs only & retain focus).
 */

import { openSearchZoomModal } from './infor-search-zoom.js';

function parseSearchI18n(dialogEl) {
    try {
        const raw = dialogEl?.querySelector?.('script[data-search-i18n]')?.textContent;
        return raw ? JSON.parse(raw) : {};
    } catch {
        return {};
    }
}

function safeFocus(el) {
    if (!el || el.isConnected === false || typeof el.focus !== 'function') return;
    try {
        el.focus({ preventScroll: true });
    } catch {
        el.focus();
    }
}

function showNativeDialog(dialogEl, triggerEl, win) {
    const AdasiModal = win?.AdasiModal;
    if (AdasiModal?.getOrCreateInstance) {
        AdasiModal.getOrCreateInstance(dialogEl)?.show?.(triggerEl);
        return;
    }
    try {
        dialogEl.returnValue = '';
    } catch {
        // Ignore read-only shims.
    }
    if (typeof dialogEl.showModal === 'function' && !dialogEl.open) {
        dialogEl.showModal();
    } else {
        dialogEl.setAttribute?.('open', '');
        try {
            dialogEl.open = true;
        } catch {
            // Ignore read-only open getter in minimal shims.
        }
    }
}

function hideNativeDialog(dialogEl, win, reason = 'dismiss') {
    const AdasiModal = win?.AdasiModal;
    if (AdasiModal?.getOrCreateInstance) {
        AdasiModal.getOrCreateInstance(dialogEl)?.hide?.(reason);
        return;
    }
    if (typeof dialogEl.close === 'function' && dialogEl.open) {
        dialogEl.close(reason);
    } else {
        dialogEl.removeAttribute?.('open');
        try {
            dialogEl.open = false;
        } catch {
            // Ignore read-only open getter.
        }
    }
    try {
        dialogEl.returnValue = '';
    } catch {
        // Ignore read-only returnValue.
    }
}

function formatSearchTitle(rawTitle, t) {
    const clean = String(rawTitle || '').trim();
    if (!clean) return t.title_generic || 'Search';
    const tpl = t.title || ':title - Search';
    return String(tpl).replace(':title', clean);
}

/**
 * Normalize raw field descriptors into safe `{ key, label, type, options, supportsExact }` objects.
 */
export function normalizeSearchFields(fields = [], allFieldsLabel = 'All Fields (Keyword)') {
    const list = [{
        key: '__all__',
        label: allFieldsLabel,
        type: 'text',
        options: [],
        supportsExact: false,
    }];
    const seen = new Set(['__all__']);

    for (const entry of Array.isArray(fields) ? fields : []) {
        if (!entry || typeof entry !== 'object') continue;
        const key = String(entry.key || entry.field || '').trim();
        if (!key || seen.has(key)) continue;
        seen.add(key);

        const rawType = String(entry.type || 'text').toLowerCase();
        const type = rawType === 'select' || rawType === 'enum'
            ? 'select'
            : (rawType === 'date' || rawType === 'datetime'
                ? 'date'
                : (rawType === 'number' || rawType === 'money' ? 'number' : 'text'));

        const options = Array.isArray(entry.options)
            ? entry.options
                .map((opt) => {
                    if (typeof opt === 'string') return { value: opt, label: opt };
                    if (opt && typeof opt === 'object' && opt.value !== undefined) {
                        return { value: String(opt.value), label: String(opt.label ?? opt.value) };
                    }
                    return null;
                })
                .filter((opt) => opt && opt.value !== '')
            : [];

        list.push({
            key,
            label: String(entry.label || key).trim() || key,
            type: options.length > 0 ? 'select' : (type === 'select' ? 'text' : type),
            options,
            supportsExact: entry.supportsExact !== false,
        });
    }

    return list;
}

/**
 * Create a reusable Infor LN Search Modal controller attached to `<x-ui.infor-search-dialog>`.
 */
export function createInforSearchDialog({
    dialogEl,
    getTitle = null,
    getFields = () => [],
    getInitialState = () => ({ field: '__all__', value: '', exact: false }),
    onApply = () => {},
    getZoomItems = null,
    getZoomDialog = null,
    i18n = {},
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
} = {}) {
    if (!dialogEl || !doc) return null;

    const mergedI18n = { ...parseSearchI18n(dialogEl), ...(i18n || {}) };
    const titleEl = dialogEl.querySelector?.('[data-search-title]') || null;
    const okBtn = dialogEl.querySelector?.('[data-search-ok]') || null;
    const clearBtn = dialogEl.querySelector?.('[data-search-clear]') || null;
    const radioListEl = dialogEl.querySelector?.('[data-search-by-list]') || null;
    const fieldLabelEl = dialogEl.querySelector?.('[data-search-field-label]') || null;
    const zoomWrapEl = dialogEl.querySelector?.('[data-search-zoom-wrap]') || null;
    const textInputEl = dialogEl.querySelector?.('[data-search-text-input]') || null;
    const zoomBtnEl = dialogEl.querySelector?.('[data-search-zoom-btn]') || null;
    const selectInputEl = dialogEl.querySelector?.('[data-search-select-input]') || null;
    const dateWrapEl = dialogEl.querySelector?.('[data-search-date-wrap]') || null;
    const datePickerRoot = dateWrapEl?.querySelector?.('[data-adasi-date-picker]') || dateWrapEl;
    const dateNativeInput = dateWrapEl?.querySelector?.('[data-calendar-native-input]')
        || dateWrapEl?.querySelector?.('input[type="date"], input[type="text"]')
        || null;
    const exactCheckboxEl = dialogEl.querySelector?.('[data-search-exact]') || null;
    const exactHintEl = dialogEl.querySelector?.('[data-search-exact-hint]') || null;

    const cleanups = [];
    const listen = (el, type, fn, opts) => {
        if (!el || typeof el.addEventListener !== 'function') return;
        el.addEventListener(type, fn, opts);
        cleanups.push(() => el.removeEventListener(type, fn, opts));
    };

    const radioGroupName = `${dialogEl.id || 'adasi-search'}-by`;
    let fields = [];
    let selectedFieldKey = '__all__';
    let lastTriggerEl = null;

    const currentField = () => fields.find((f) => f.key === selectedFieldKey) || fields[0] || {
        key: '__all__',
        label: mergedI18n.all_fields || 'All Fields (Keyword)',
        type: 'text',
        options: [],
        supportsExact: false,
    };

    const activeControlElement = (field = currentField()) => {
        if (field.type === 'select' && selectInputEl) return selectInputEl;
        if (field.type === 'date' && dateWrapEl) {
            return dateWrapEl.querySelector?.('[data-calendar-trigger]:not([hidden])') || dateNativeInput || textInputEl;
        }
        return textInputEl;
    };

    const readActiveValue = (field = currentField()) => {
        if (field.type === 'select' && selectInputEl) return String(selectInputEl.value ?? '').trim();
        if (field.type === 'date' && dateNativeInput) return String(dateNativeInput.value ?? '').trim();
        return String(textInputEl?.value ?? '').trim();
    };

    const writeValueToControl = (field, rawValue) => {
        const value = String(rawValue ?? '').trim();
        if (field.type === 'select' && selectInputEl) {
            selectInputEl.value = value;
            return;
        }
        if (field.type === 'date' && dateNativeInput) {
            dateNativeInput.value = value;
            win?.AdasiCalendar?.reset?.(datePickerRoot);
            return;
        }
        if (textInputEl) {
            textInputEl.value = value;
        }
    };

    const syncExactState = (field) => {
        if (!exactCheckboxEl) return;
        const allowed = Boolean(field?.supportsExact);
        exactCheckboxEl.disabled = !allowed;
        if (!allowed) {
            exactCheckboxEl.checked = false;
        }
        if (exactHintEl) {
            exactHintEl.hidden = allowed;
        }
    };

    const isZoomAvailable = (field = currentField()) => {
        if (typeof getZoomItems !== 'function' || !zoomBtnEl) return false;
        return field.key === '__all__' || field.type === 'text' || field.type === 'number';
    };

    const syncControlVisibility = (field) => {
        const isSelect = field.type === 'select' && Boolean(selectInputEl);
        const isDate = field.type === 'date' && Boolean(dateWrapEl && dateNativeInput);
        const isText = !isSelect && !isDate;
        const canZoom = isText && isZoomAvailable(field);

        if (zoomWrapEl) {
            zoomWrapEl.hidden = !isText;
            zoomWrapEl.classList?.toggle?.('has-zoom', canZoom);
        }
        if (textInputEl) {
            textInputEl.hidden = !isText;
            textInputEl.disabled = !isText;
            if (isText) {
                textInputEl.setAttribute?.('inputmode', field.type === 'number' ? 'decimal' : 'search');
            }
        }
        if (zoomBtnEl) {
            zoomBtnEl.hidden = !canZoom;
            zoomBtnEl.disabled = !canZoom;
        }
        return { isSelect, isDate, isText };
    };

    const syncActiveControl = (nextValue = '') => {
        const field = currentField();
        const { isSelect, isDate } = syncControlVisibility(field);

        if (fieldLabelEl) {
            fieldLabelEl.textContent = field.label;
            const targetId = isSelect
                ? selectInputEl.id
                : (isDate ? (dateNativeInput.id || '') : (textInputEl?.id || ''));
            if (targetId) fieldLabelEl.setAttribute?.('for', targetId);
        }

        if (selectInputEl) {
            selectInputEl.hidden = !isSelect;
            selectInputEl.disabled = !isSelect;
            if (isSelect) {
                const nodes = [];
                const anyOpt = doc.createElement('option');
                anyOpt.value = '';
                anyOpt.textContent = mergedI18n.any_option || 'All';
                nodes.push(anyOpt);
                for (const opt of field.options) {
                    const optionEl = doc.createElement('option');
                    optionEl.value = opt.value;
                    optionEl.textContent = opt.label;
                    nodes.push(optionEl);
                }
                if (typeof selectInputEl.replaceChildren === 'function') {
                    selectInputEl.replaceChildren(...nodes);
                } else {
                    selectInputEl.children = [];
                    nodes.forEach((n) => selectInputEl.appendChild(n));
                }
            }
        }

        if (dateWrapEl && dateNativeInput) {
            dateWrapEl.hidden = !isDate;
            dateNativeInput.disabled = !isDate;
            if (isDate) {
                win?.AdasiCalendar?.initialize?.(dateWrapEl);
            } else {
                win?.AdasiCalendar?.closeActive?.();
            }
        }

        writeValueToControl(field, nextValue);
        syncExactState(field);
    };

    const renderRadios = () => {
        if (!radioListEl) return;
        const nodes = fields.map((field, index) => {
            const rowLabel = doc.createElement('label');
            rowLabel.className = 'ui-search-dialog__radio-item';

            const radio = doc.createElement('input');
            radio.type = 'radio';
            radio.name = radioGroupName;
            radio.value = field.key;
            radio.id = `${radioGroupName}-${index}`;
            radio.className = 'ui-search-dialog__radio ui-focus-ring';
            radio.checked = field.key === selectedFieldKey;
            radio.setAttribute('data-search-by-radio', field.key);

            const textSpan = doc.createElement('span');
            textSpan.className = 'ui-search-dialog__radio-label';
            textSpan.textContent = field.label;

            rowLabel.append(radio, textSpan);
            return rowLabel;
        });

        if (typeof radioListEl.replaceChildren === 'function') {
            radioListEl.replaceChildren(...nodes);
        } else {
            radioListEl.children = [];
            nodes.forEach((n) => radioListEl.appendChild(n));
        }
    };

    const focusPrimaryInput = () => {
        const target = activeControlElement();
        if (!target) return;
        if (typeof win?.requestAnimationFrame === 'function') {
            win.requestAnimationFrame(() => safeFocus(target));
        } else {
            safeFocus(target);
        }
    };

    const applyAndClose = () => {
        const field = currentField();
        const value = readActiveValue(field);
        const exact = Boolean(field.supportsExact && exactCheckboxEl?.checked);
        win?.AdasiCalendar?.closeActive?.();
        onApply({
            field: field.key,
            fieldMeta: field,
            value,
            exact,
        });
        hideNativeDialog(dialogEl, win, 'ok');
    };

    const clearFields = () => {
        win?.AdasiCalendar?.closeActive?.();
        const field = currentField();
        writeValueToControl(field, '');
        if (textInputEl) textInputEl.value = '';
        if (selectInputEl) selectInputEl.value = '';
        if (dateNativeInput) {
            dateNativeInput.value = '';
            win?.AdasiCalendar?.reset?.(datePickerRoot);
        }
        if (exactCheckboxEl) exactCheckboxEl.checked = false;
        focusPrimaryInput();
    };

    listen(radioListEl, 'change', (event) => {
        const radio = event.target?.closest?.('input[type="radio"][data-search-by-radio]') || event.target;
        const nextKey = String(radio?.value || '').trim();
        if (!nextKey || nextKey === selectedFieldKey) return;
        const prevField = currentField();
        const draftText = prevField.type === 'text' || prevField.type === 'number'
            ? readActiveValue(prevField)
            : '';
        selectedFieldKey = nextKey;
        const nextField = currentField();
        const carryValue = (nextField.type === 'text' || nextField.type === 'number') ? draftText : '';
        syncActiveControl(carryValue);
    });

    listen(okBtn, 'click', () => applyAndClose());
    listen(clearBtn, 'click', () => clearFields());

    const launchZoom = () => {
        const field = currentField();
        if (!isZoomAvailable(field)) return;
        const zoomDialogEl = (typeof getZoomDialog === 'function' ? getZoomDialog() : null)
            || doc.querySelector?.('[data-adasi-search-zoom-dialog]')
            || null;
        if (!zoomDialogEl) return;

        const resolvedTitle = typeof getTitle === 'function'
            ? getTitle()
            : (dialogEl.dataset?.searchTitleBase || '');
        const zoomTitle = field.key === '__all__'
            ? (resolvedTitle || field.label)
            : field.label;

        openSearchZoomModal({
            dialogEl: zoomDialogEl,
            title: zoomTitle,
            valueColumnLabel: field.key === '__all__' ? '' : field.label,
            fieldKey: field.key,
            initialFilter: String(textInputEl?.value ?? '').trim(),
            triggerEl: textInputEl,
            fetchItems: ({ fieldKey, query, filters, search, sortCol, sortDir, signal }) => getZoomItems({
                field: fieldKey,
                fieldMeta: field,
                query,
                filters,
                search,
                sortCol,
                sortDir,
                signal,
            }),
            onPick: (pickedValue) => {
                if (!textInputEl) return;
                textInputEl.value = String(pickedValue ?? '');
                const Evt = win?.Event || (typeof Event === 'function' ? Event : null);
                if (Evt && typeof textInputEl.dispatchEvent === 'function') {
                    textInputEl.dispatchEvent(new Evt('input', { bubbles: true }));
                }
                safeFocus(textInputEl);
            },
            doc,
            win,
        });
    };

    listen(zoomBtnEl, 'click', () => launchZoom());

    listen(dialogEl, 'keydown', (event) => {
        if (
            (event.ctrlKey || event.metaKey)
            && !event.altKey
            && !event.shiftKey
            && String(event.key).toLowerCase() === 'b'
            && textInputEl
            && !textInputEl.disabled
            && isZoomAvailable()
        ) {
            event.preventDefault();
            event.stopPropagation();
            launchZoom();
            return;
        }
        if (event.key !== 'Enter') return;
        if (event.isComposing || event.keyCode === 229) return;
        const target = event.target;
        if (!target) return;
        // Let date picker calendar navigation buttons / command buttons activate cleanly.
        if (target.closest?.('.ui-calendar-panel, .ui-infor-dialog__commands')) return;
        if (target.matches?.('input[type="text"], input[type="search"], select')) {
            event.preventDefault();
            event.stopPropagation();
            applyAndClose();
        }
    });

    listen(dialogEl, 'close', () => {
        win?.AdasiCalendar?.closeActive?.();
        if (lastTriggerEl && (!win?.AdasiModal?.getInstance?.(dialogEl))) {
            safeFocus(lastTriggerEl);
        }
        lastTriggerEl = null;
    });

    const open = (triggerEl = null) => {
        lastTriggerEl = triggerEl;
        const resolvedTitle = typeof getTitle === 'function'
            ? getTitle()
            : (dialogEl.dataset?.searchTitleBase || '');
        if (titleEl) {
            titleEl.textContent = formatSearchTitle(resolvedTitle, mergedI18n);
        }

        const allLabel = mergedI18n.all_fields || 'All Fields (Keyword)';
        fields = normalizeSearchFields(getFields(), allLabel);

        const initial = (typeof getInitialState === 'function' ? getInitialState() : {}) || {};
        const requestedKey = String(initial.field || '__all__');
        selectedFieldKey = fields.some((f) => f.key === requestedKey) ? requestedKey : '__all__';

        renderRadios();
        syncActiveControl(initial.value ?? '');

        if (exactCheckboxEl) {
            const active = currentField();
            exactCheckboxEl.checked = Boolean(active.supportsExact && initial.exact);
        }

        showNativeDialog(dialogEl, triggerEl, win);
        focusPrimaryInput();
    };

    const close = (reason = 'programmatic') => hideNativeDialog(dialogEl, win, reason);

    const syncGlobalInputValue = (value = '') => {
        if (textInputEl && currentField().key === '__all__') {
            textInputEl.value = String(value ?? '');
        } else if (textInputEl && textInputEl.hasAttribute?.('data-adasi-grid-find-input')) {
            textInputEl.value = String(value ?? '');
        }
    };

    const destroy = () => {
        cleanups.splice(0).forEach((fn) => {
            try { fn(); } catch { /* ignore cleanup errors */ }
        });
    };

    return Object.freeze({
        open,
        close,
        clearFields,
        applyAndClose,
        syncGlobalInputValue,
        destroy,
    });
}
