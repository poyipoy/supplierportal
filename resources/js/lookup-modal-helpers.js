/**
 * Pure DOM, URL, CSV, and selection helpers for Infor LN Browse / Zoom Lookup modal.
 * Strictly zero `innerHTML`, zero raw hex colors, < 800 lines.
 */

import { applyProxySelection, seedProxySelection } from './lookup-proxy.js';
import { operatorWordLabel } from './grid/adasi-ag-qbe.js';
import {
    appendLookupFilterParam,
    buildZoomActiveIcon,
    buildZoomOpButton,
    formatZoomRangeDisplay,
    isZoomCriterionActive,
    normalizeZoomCriterion,
    resolveZoomDefaultOp,
    resolveZoomEffectiveOp,
    resolveZoomFilterType,
    syncZoomOpButtonState,
} from './zoom-operator-menu.js';

const FORMULA_PREFIX_RE = /^[=+\-@\t\r]/;

export function parseI18n(modalEl) {
    try {
        const raw = modalEl?.querySelector('script[data-lookup-i18n]')?.textContent;
        return raw ? JSON.parse(raw) : {};
    } catch {
        return {};
    }
}

export function fmt(template, vars = {}) {
    return String(template || '').replace(/:([a-zA-Z0-9_]+)/g, (_, k) => String(vars[k] ?? ''));
}

export function isSafeLookupUrl(raw) {
    if (typeof raw !== 'string') return false;
    const trimmed = raw.trim();
    if (!trimmed) return false;
    if (/^\/(?!\/)/.test(trimmed)) return true;
    try {
        const origin = typeof window !== 'undefined' && window.location?.origin ? window.location.origin : 'http://localhost';
        const parsed = new URL(trimmed, origin);
        return (parsed.protocol === 'http:' || parsed.protocol === 'https:') && parsed.origin === origin;
    } catch {
        return false;
    }
}

function csvCell(value) {
    const str = String(value ?? '').replace(/\r\n|\r|\n/g, ' ');
    const safe = FORMULA_PREFIX_RE.test(str) ? `'${str}` : str;
    return `"${safe.replace(/"/g, '""')}"`;
}

export function downloadVisibleCsv(entity, columns, rows) {
    if (typeof document === 'undefined' || !columns.length || !rows.length) return;
    const lines = [
        columns.map((c) => csvCell(c.label)).join(','),
        ...rows.map((r) => columns.map((c) => csvCell(r.cells?.[c.key] ?? '')).join(',')),
    ];
    const blob = new Blob([`\uFEFF${lines.join('\r\n')}`], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `${String(entity || 'lookup').replace(/[^a-z0-9_-]/gi, '-')}.csv`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

export function buildLookupQueryUrl(baseUrl, { search = '', filters = {}, exactCols = null, sortCol = '', sortDir = 'asc', page = 1, perPage = 20, context = 'all', valueKey = 'hash', exclude = '' } = {}) {
    const origin = typeof window !== 'undefined' && window.location?.origin ? window.location.origin : 'http://localhost';
    const url = new URL(baseUrl, origin);
    if (search.trim() !== '') url.searchParams.set('search', search.trim());
    if (sortCol) {
        url.searchParams.set('sort_col', sortCol);
        url.searchParams.set('sort_dir', sortDir === 'desc' ? 'desc' : 'asc');
    }
    url.searchParams.set('page', String(Math.max(1, Number(page) || 1)));
    url.searchParams.set('per_page', String(Math.min(50, Math.max(10, Number(perPage) || 20))));
    if (context && context !== 'all') url.searchParams.set('context', context);
    if (valueKey) url.searchParams.set('value_key', valueKey);
    if (exclude) url.searchParams.set('exclude', exclude);
    Object.entries(filters || {}).forEach(([col, val]) => appendLookupFilterParam(url.searchParams, col, val));
    if (exactCols) {
        const list = exactCols instanceof Set ? [...exactCols] : (Array.isArray(exactCols) ? exactCols : []);
        list.forEach((col) => {
            const cleanCol = String(col ?? '').trim();
            const rawFilter = filters?.[cleanCol];
            if (cleanCol !== '' && typeof rawFilter !== 'object' && String(rawFilter ?? '').trim() !== '') {
                url.searchParams.append('exact_cols[]', cleanCol);
            }
        });
    }
    return url.toString();
}

export function cloneTemplateEl(template) {
    const first = template?.content?.firstElementChild;
    return first ? first.cloneNode(true) : null;
}

export function queryModalRefs(modalEl) {
    const q = (sel) => modalEl.querySelector(sel);
    return {
        titleEl: q('[data-lookup-title-el]'),
        okBtn: q('[data-lookup-ok]'),
        cancelBtn: q('[data-lookup-cancel]'),
        clearSelBtn: q('[data-lookup-clear-selection]'),
        closeBtn: q('[data-lookup-close]'),
        openBtn: q('[data-lookup-open]'),
        newBtn: q('[data-lookup-new]'),
        dupBtn: q('[data-lookup-duplicate]'),
        printBtn: q('[data-lookup-print]'),
        sortTrigger: q('[data-lookup-sort-trigger]'),
        sortMenu: q('[data-lookup-sort-menu]'),
        searchToggle: q('[data-lookup-search-toggle]'),
        searchDialogEl: q('[data-adasi-search-dialog]') || (modalEl.ownerDocument || document).getElementById('adasiLookupSearchDialog'),
        searchChipsEl: q('[data-lookup-search-chips]'),
        refreshBtn: q('[data-lookup-refresh]'),
        helpBtn: q('[data-lookup-help]'),
        toggleFilterBtn: q('[data-lookup-toggle-filter]'),
        clearFiltersBtn: q('[data-lookup-clear-filters]'),
        resetSortBtn: q('[data-lookup-reset-sort]'),
        exportCsvBtn: q('[data-lookup-export-csv]'),
        cornerFilterBtn: q('[data-lookup-corner-filter]'),
        cornerDot: q('[data-lookup-corner-dot]'),
        contextBarEl: q('[data-lookup-context-bar]'),
        gridWrap: q('[data-lookup-grid-wrap]'),
        tableScroll: q('[data-lookup-table-scroll]'),
        tableEl: q('[data-lookup-table]'),
        colgroupEl: q('[data-lookup-colgroup]'),
        theadEl: q('[data-lookup-thead]'),
        tbodyEl: q('[data-lookup-tbody]'),
        filterStatusEl: q('[data-lookup-filter-status]'),
        summaryEl: q('[data-lookup-summary]'),
        entityTagEl: q('[data-lookup-entity-tag]'),
        scopeTagEl: q('[data-lookup-scope-tag]'),
        liveEl: q('[data-lookup-live]'),
        railEl: q('[data-lookup-rail]'),
        railTrack: q('[data-lookup-rail-track]'),
        railThumb: q('[data-lookup-rail-thumb]'),
        railButtons: [...modalEl.querySelectorAll('[data-lookup-rail-nav]')],
        pickTemplate: q('template[data-lookup-pick-icon]'),
        checkTemplate: q('template[data-lookup-check-icon]'),
    };
}

export function splitMultiTextTokens(raw) {
    const seen = new Set();
    const tokens = [];
    String(raw ?? '').split(',').forEach((part) => {
        const clean = part.trim();
        if (!clean || seen.has(clean)) return;
        seen.add(clean);
        tokens.push(clean);
    });
    return tokens;
}

export function applyRangeSelection(rows, selectedMap, anchorIndex, targetIndex, targetChecked) {
    if (!Array.isArray(rows) || rows.length === 0) return 0;
    const start = anchorIndex >= 0 ? Math.min(anchorIndex, targetIndex) : targetIndex;
    const end = anchorIndex >= 0 ? Math.max(anchorIndex, targetIndex) : targetIndex;
    let changed = 0;
    for (let i = Math.max(0, start); i <= Math.min(rows.length - 1, end); i += 1) {
        const row = rows[i];
        if (!row) continue;
        const key = String(row.value);
        if (targetChecked) {
            if (!selectedMap.has(key)) changed += 1;
            selectedMap.set(key, row);
        } else if (selectedMap.delete(key)) {
            changed += 1;
        }
    }
    return changed;
}

function parseJsonObject(raw) {
    try {
        const parsed = raw ? JSON.parse(raw) : {};
        return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
    } catch {
        return {};
    }
}

export function formatMultiSummary(items, labelMap = {}, summaryMoreTpl = ':first (+:count more)') {
    const labels = (items || []).map((item) => {
        const key = String(item?.value ?? '');
        const resolved = item?.label && item.label !== key ? item.label : (labelMap[key] || item?.label || key);
        return String(resolved ?? '').trim() || key;
    }).filter(Boolean);

    if (labels.length === 0) return { summaryText: '', fullTooltip: '' };
    if (labels.length === 1) return { summaryText: labels[0], fullTooltip: '' };
    return {
        summaryText: fmt(summaryMoreTpl || ':first (+:count more)', { first: labels[0], count: labels.length - 1 }),
        fullTooltip: labels.join(', '),
    };
}

export function seedSelectionFromField(fieldEl, fieldMode, isMultiPick, selectedMap) {
    if (seedProxySelection(fieldEl, selectedMap)) return;
    selectedMap.clear();
    if (!fieldEl) return;

    if (fieldMode === 'multi') {
        const labelMap = parseJsonObject(fieldEl.dataset.lookupMultiLabels);
        let values = [];
        const hiddenInputs = fieldEl.querySelectorAll?.('[data-ui-browse-hidden-bag] input[data-ui-browse-value]');
        if (hiddenInputs && hiddenInputs.length > 0) {
            values = [...hiddenInputs].map((el) => String(el.value ?? '').trim()).filter(Boolean);
        } else {
            try {
                const raw = JSON.parse(fieldEl.dataset.lookupMultiValues || '[]');
                if (Array.isArray(raw)) values = raw.map((v) => String(v ?? '').trim()).filter(Boolean);
            } catch { /* ignore */ }
        }
        values.forEach((v) => {
            const label = String(labelMap[v] || v);
            selectedMap.set(v, { value: v, label, code: v, cells: {}, meta: {} });
        });
        return;
    }

    const curVal = String(fieldEl.querySelector('[data-ui-browse-value]')?.value || '').trim();
    if (!curVal) return;

    if (fieldMode === 'text' && isMultiPick) {
        splitMultiTextTokens(curVal).forEach((token) => {
            selectedMap.set(token, { value: token, label: token, code: token, cells: {}, meta: {} });
        });
        return;
    }

    const curLbl = String(fieldEl.querySelector('[data-ui-browse-display]')?.value || '').trim();
    selectedMap.set(curVal, { value: curVal, label: curLbl || curVal, code: curVal, cells: {}, meta: {} });
}

export function syncLookupRail({ tableScroll, railEl, railTrack, railThumb, railButtons, page, lastPage }) {
    if (!tableScroll || !railEl) return;
    const scrollH = tableScroll.scrollHeight || 0;
    const clientH = tableScroll.clientHeight || 0;
    const maxTop = Math.max(0, scrollH - clientH);
    const top = Math.min(maxTop, Math.max(0, tableScroll.scrollTop || 0));
    const hasPages = lastPage > 1;
    const atStart = top <= 1 && page <= 1;
    const atEnd = top >= maxTop - 1 && page >= lastPage;

    railButtons.forEach((btn) => {
        const nav = btn.getAttribute('data-lookup-rail-nav');
        const isStartNav = nav === 'first' || nav === 'prev-page' || nav === 'up';
        btn.setAttribute('aria-disabled', (isStartNav ? atStart : atEnd) ? 'true' : 'false');
    });

    const trackH = railTrack?.clientHeight || 0;
    if (trackH > 0 && railThumb) {
        let thumbH = 22;
        let ratio = 0;
        if (maxTop > 2) {
            thumbH = Math.max(22, Math.round(trackH * Math.min(1, clientH / Math.max(1, scrollH))));
            ratio = top / maxTop;
        } else if (hasPages) {
            thumbH = Math.max(22, Math.round(trackH / lastPage));
            ratio = (page - 1) / Math.max(1, lastPage - 1);
        }
        const span = Math.max(0, trackH - thumbH);
        railThumb.style.setProperty('--ui-ag-records-thumb-size', `${thumbH}px`);
        railThumb.style.setProperty('--ui-ag-records-thumb-offset', `${Math.round(span * ratio)}px`);
    }
}

export function renderLookupSortMenu({ sortMenu, sortTrigger, columns, sortCol, sortDir, checkTemplate, i18n, onPick, doc = globalThis.document }) {
    if (!sortMenu || !doc) return;
    sortMenu.replaceChildren();
    const sortableCols = columns.filter((c) => c.sortable);
    if (sortTrigger) sortTrigger.hidden = sortableCols.length === 0;
    if (sortableCols.length === 0) return;

    sortableCols.forEach((col) => {
        [
            { dir: 'asc', tpl: i18n.sort_asc || ':column (A-Z)' },
            { dir: 'desc', tpl: i18n.sort_desc || ':column (Z-A)' },
        ].forEach(({ dir, tpl }) => {
            const isActive = sortCol === col.key && sortDir === dir;
            const li = doc.createElement('li');
            li.setAttribute('role', 'presentation');

            const item = doc.createElement('button');
            item.type = 'button';
            item.className = 'dropdown-item ui-ag-command-menu__item';
            item.setAttribute('role', 'menuitemradio');
            item.setAttribute('aria-checked', isActive ? 'true' : 'false');

            const checkWrap = doc.createElement('span');
            checkWrap.className = 'ui-lookup-modal__menu-check';
            checkWrap.setAttribute('aria-hidden', 'true');
            if (isActive) {
                const icon = cloneTemplateEl(checkTemplate);
                if (icon) checkWrap.appendChild(icon);
            }

            const labelSpan = doc.createElement('span');
            labelSpan.textContent = fmt(tpl, { column: col.aria_label || col.label || col.key });

            item.append(checkWrap, labelSpan);
            item.addEventListener('click', () => onPick(col.key, dir));
            li.appendChild(item);
            sortMenu.appendChild(li);
        });
    });
}

export function renderLookupContextBar(contextBarEl, contextBar) {
    if (!contextBarEl) return;
    contextBarEl.replaceChildren();
    if (!contextBar || typeof contextBar !== 'object' || (!contextBar.code && !contextBar.name)) {
        contextBarEl.hidden = true;
        return;
    }

    const doc = contextBarEl.ownerDocument || document;
    const labelSpan = doc.createElement('span');
    labelSpan.className = 'ui-lookup-modal__context-label';
    labelSpan.textContent = `${String(contextBar.label || '').replace(/:+$/, '')}:`;

    const codeSpan = doc.createElement('span');
    codeSpan.className = 'ui-lookup-modal__context-code ui-tabular-nums';
    codeSpan.textContent = String(contextBar.code || '');

    const nameSpan = doc.createElement('span');
    nameSpan.className = 'ui-lookup-modal__context-name';
    nameSpan.textContent = String(contextBar.name || '');

    contextBarEl.append(labelSpan, codeSpan, nameSpan);
    contextBarEl.hidden = false;
}

export function buildLookupQbeCell(col, value, i18n, { pendingOp = null, hostDialogEl = null, onInput, onEnter, doc = globalThis.document }) {
    const wrap = doc.createElement('div');
    wrap.className = 'ui-lookup-modal__qbe-cell';

    const colLabel = String(col.aria_label || col.label || col.key || '');
    const crit = normalizeZoomCriterion(value, col, pendingOp);
    const pendingMap = pendingOp ? { [col.key]: pendingOp } : null;
    const effectiveOp = resolveZoomEffectiveOp(col, value, pendingMap);
    const isPending = !crit && Boolean(pendingOp);
    const isActive = isZoomCriterionActive(value, col);

    if (col.filter_type === 'select' && Array.isArray(col.filter_options)) {
        const op = doc.createElement('span');
        op.className = 'ui-lookup-modal__qbe-op ui-lookup-modal__qbe-op--static';
        op.setAttribute('aria-hidden', 'true');
        op.textContent = '=';
        const select = doc.createElement('select');
        select.className = 'ui-lookup-modal__qbe-input ui-lookup-modal__qbe-select ui-focus-ring';
        const filterAriaTpl = String(i18n.filter_column_aria || ':column filter');
        select.setAttribute('aria-label', filterAriaTpl.replace(':column', colLabel));
        select.setAttribute('data-zoom-qbe-col', String(col.key || ''));

        const blankOpt = doc.createElement('option');
        blankOpt.value = '';
        blankOpt.textContent = String(i18n.all_option || 'All');
        select.appendChild(blankOpt);

        col.filter_options.forEach((optMeta) => {
            const optVal = typeof optMeta === 'object' ? String(optMeta.value ?? '') : String(optMeta);
            const optText = typeof optMeta === 'object' ? String(optMeta.label ?? optVal) : optVal;
            const opt = doc.createElement('option');
            opt.value = optVal;
            opt.textContent = optText;
            select.appendChild(opt);
        });
        select.value = crit?.val || '';
        const activeIcon = buildZoomActiveIcon(hostDialogEl, Boolean(select.value), doc);
        wrap.dataset.qbeActive = select.value ? 'true' : 'false';
        select.addEventListener('change', () => {
            const active = Boolean(select.value);
            wrap.dataset.qbeActive = active ? 'true' : 'false';
            activeIcon.hidden = !active;
            onEnter(select.value);
        });

        wrap.append(op, select, activeIcon);
        return wrap;
    }

    const filterType = resolveZoomFilterType(col);
    const op = buildZoomOpButton({ col, effectiveOp, isPending, i18n, doc });
    const input = doc.createElement('input');
    input.type = 'text';
    input.className = 'ui-lookup-modal__qbe-input ui-focus-ring';
    const filterAriaTpl = String(i18n.filter_column_aria || ':column filter');
    input.setAttribute('aria-label', filterAriaTpl.replace(':column', colLabel));
    input.setAttribute('data-zoom-qbe-col', String(col.key || ''));
    input.maxLength = 120;
    input.autocomplete = 'off';

    if (crit?.op === 'empty' || crit?.op === 'not_empty') {
        input.disabled = true;
        input.value = '';
        input.placeholder = operatorWordLabel(crit.op, i18n, { filterType });
    } else if (crit?.op === 'between') {
        input.readOnly = true;
        input.value = formatZoomRangeDisplay(crit, col, i18n);
    } else {
        input.value = crit?.val || '';
    }

    const activeIcon = buildZoomActiveIcon(hostDialogEl, isActive, doc);
    wrap.dataset.qbeActive = isActive ? 'true' : 'false';

    const syncLive = () => {
        const currentOp = op.getAttribute('data-qbe-op-symbol') || effectiveOp;
        const hasVal = String(input.value || '').trim() !== '';
        wrap.dataset.qbeActive = hasVal ? 'true' : 'false';
        activeIcon.hidden = !hasVal;
        syncZoomOpButtonState({
            opBtn: op,
            col,
            effectiveOp: currentOp,
            isPending: !hasVal && Boolean(pendingOp || currentOp !== resolveZoomDefaultOp(col)),
            i18n,
        });
    };

    input.addEventListener('input', () => {
        syncLive();
        onInput(input.value);
    });
    input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            onEnter(input.value);
        }
    });

    wrap.append(op, input, activeIcon);
    return wrap;
}

export function buildLookupSearchFields(columns = []) {
    return (Array.isArray(columns) ? columns : [])
        .filter((col) => col && col.filterable)
        .map((col) => ({
            key: String(col.key || ''),
            label: String(col.label || col.aria_label || col.key || ''),
            type: col.filter_type === 'select' && Array.isArray(col.filter_options) ? 'select' : 'text',
            options: Array.isArray(col.filter_options) ? col.filter_options : [],
            supportsExact: true,
        }))
        .filter((f) => f.key !== '');
}

export function renderLookupSearchChip(chipsEl, search, i18n, onClear) {
    if (!chipsEl) return;
    const doc = chipsEl.ownerDocument ?? globalThis.document;
    const term = String(search ?? '').trim();
    if (!term || !doc?.createElement) {
        chipsEl.replaceChildren();
        chipsEl.hidden = true;
        return;
    }
    const chip = doc.createElement('span');
    chip.className = 'ui-filter-chip';

    const keySpan = doc.createElement('span');
    keySpan.className = 'ui-filter-chip__key';
    keySpan.textContent = `${i18n?.search_chip_key || 'Search'}:`;

    const valSpan = doc.createElement('span');
    valSpan.className = 'ui-filter-chip__value';
    valSpan.textContent = term;

    const rmBtn = doc.createElement('button');
    rmBtn.type = 'button';
    rmBtn.className = 'ui-filter-chip__remove ui-focus-ring';
    rmBtn.setAttribute('data-lookup-search-chip-remove', 'true');
    rmBtn.setAttribute('aria-label', fmt(i18n?.clear_active_search || 'Clear active search: :value', { value: term }));
    rmBtn.textContent = '×';
    rmBtn.addEventListener('click', () => onClear?.());

    chip.append(keySpan, valSpan, rmBtn);
    chipsEl.replaceChildren(chip);
    chipsEl.hidden = false;
}

export function syncSelectAllCheckbox(theadEl, rows, selectedMap) {
    const allBox = theadEl?.querySelector?.('[data-lookup-select-all]');
    if (!allBox) return;
    const total = Array.isArray(rows) ? rows.length : 0;
    const selectedVisible = total > 0 ? rows.filter((r) => selectedMap.has(String(r.value))).length : 0;
    allBox.checked = total > 0 && selectedVisible === total;
    allBox.indeterminate = selectedVisible > 0 && selectedVisible < total;
}

export function applyFieldSelection(fieldEl, items, mode, i18n = {}) {
    if (applyProxySelection(fieldEl, items, mode || fieldEl.dataset.lookupMode || 'select')) return;
    const entity = fieldEl.dataset.lookupEntity || '';
    const fieldMode = mode || fieldEl.dataset.lookupMode || 'select';
    const isMultiPick = fieldMode === 'multi' || fieldEl.dataset.lookupMultiPick === 'true';
    const clearBtn = fieldEl.querySelector('[data-ui-browse-clear]');
    const scope = fieldEl.closest('tr, form, dialog') || document;
    const targetSel = fieldEl.dataset.lookupTarget;

    if (fieldMode === 'multi') {
        const deduped = [];
        const seen = new Set();
        (items || []).forEach((r) => {
            const key = String(r?.value ?? '').trim();
            if (!key || seen.has(key)) return;
            seen.add(key);
            deduped.push(r);
        });
        const values = deduped.map((r) => String(r.value));
        const prevLabels = parseJsonObject(fieldEl.dataset.lookupMultiLabels);
        const nextLabels = {};
        deduped.forEach((r) => {
            const k = String(r.value);
            const resolved = r.label && r.label !== k ? r.label : (prevLabels[k] || r.label || r.code || k);
            nextLabels[k] = String(resolved);
        });

        fieldEl.dataset.lookupMultiValues = JSON.stringify(values);
        fieldEl.dataset.lookupMultiLabels = JSON.stringify(nextLabels);

        const hiddenBag = fieldEl.querySelector('[data-ui-browse-hidden-bag]');
        const displayInput = fieldEl.querySelector('[data-ui-browse-display]');
        const hiddenName = fieldEl.dataset.uiBrowseMultiName || '';
        const { summaryText, fullTooltip } = formatMultiSummary(deduped, nextLabels, i18n.selected_summary_more);

        if (hiddenBag && typeof document !== 'undefined') {
            const isDisabled = fieldEl.classList.contains('is-disabled');
            const nodes = hiddenName
                ? values.map((v) => {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = hiddenName;
                    input.value = v;
                    input.setAttribute('data-ui-browse-value', '');
                    if (isDisabled) input.disabled = true;
                    return input;
                })
                : [];
            hiddenBag.replaceChildren(...nodes);
        }

        if (displayInput) {
            displayInput.value = summaryText;
            if (fullTooltip) {
                displayInput.title = fullTooltip;
                displayInput.setAttribute('data-ui-tooltip', fullTooltip);
            } else {
                displayInput.removeAttribute?.('title');
                displayInput.removeAttribute?.('data-ui-tooltip');
            }
        }
        if (clearBtn) clearBtn.hidden = values.length === 0;

        const targetHost = targetSel ? (scope.querySelector(targetSel) || document.querySelector(targetSel)) : null;
        targetHost?.dispatchEvent(new CustomEvent('adasi:lookup-multi-picked', {
            bubbles: true, detail: { entity, values, items: deduped },
        }));
        const pickedEvent = new CustomEvent('adasi:lookup-picked', {
            bubbles: true, cancelable: true, detail: { entity, mode: 'multi', values, items: deduped, label: summaryText },
        });
        if (fieldEl.dispatchEvent(pickedEvent) && hiddenBag) {
            (displayInput || fieldEl).dispatchEvent(new Event('change', { bubbles: true }));
        }
        return;
    }

    const picked = items[0] || null;
    const valInput = fieldEl.querySelector('[data-ui-browse-value]');
    const displayInput = fieldEl.querySelector('[data-ui-browse-display]');
    const nextValue = fieldMode === 'text' && isMultiPick
        ? [...new Set((items || []).map((r) => String(r?.value ?? '').trim()).filter(Boolean))].join(', ')
        : (picked ? String(picked.value ?? '') : '');
    const nextLabel = fieldMode === 'text' && isMultiPick
        ? nextValue
        : (picked ? String(picked.label ?? picked.value ?? '') : '');

    if (valInput) {
        valInput.value = nextValue;
        if (fieldMode === 'text' && isMultiPick) {
            if (items.length > 1) {
                valInput.title = nextValue;
                valInput.setAttribute('data-ui-tooltip', nextValue);
            } else {
                valInput.removeAttribute?.('title');
                valInput.removeAttribute?.('data-ui-tooltip');
            }
        }
    }
    if (displayInput && displayInput !== valInput) displayInput.value = nextLabel;
    if (clearBtn) clearBtn.hidden = nextValue === '';

    if (targetSel) {
        const targetEl = scope.querySelector(targetSel) || document.querySelector(targetSel);
        if (targetEl) {
            targetEl.value = nextValue;
            if (targetEl.tagName === 'SELECT') window.AdasiSelect?.sync?.(targetEl);
            targetEl.dispatchEvent(new Event('input', { bubbles: true }));
            targetEl.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    const extraSel = fieldEl.dataset.lookupExtraTarget;
    const extraKey = fieldEl.dataset.lookupExtraMetaKey;
    if (extraSel && extraKey) {
        const extraEl = scope.querySelector(extraSel) || document.querySelector(extraSel);
        if (extraEl) {
            extraEl.value = picked?.meta?.[extraKey] !== undefined ? String(picked.meta[extraKey]) : '';
            extraEl.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    const emitTarget = valInput || displayInput || fieldEl;
    const pickedEvent = new CustomEvent('adasi:lookup-picked', {
        bubbles: true, cancelable: true,
        detail: { entity, mode: fieldMode, value: nextValue, label: nextLabel, code: picked?.code || '', meta: picked?.meta || {}, item: picked, items },
    });
    if (fieldEl.dispatchEvent(pickedEvent)) {
        emitTarget.dispatchEvent(new Event('input', { bubbles: true }));
        emitTarget.dispatchEvent(new Event('change', { bubbles: true }));
    }
}

/**
 * Parse a column width specification (e.g. '120px', '7.5rem', 120) to integer pixels.
 *
 * @param {string|number|null|undefined} raw
 * @param {number} fallback
 * @returns {number}
 */
export function parseLookupColPx(raw, fallback = 160) {
    if (typeof raw === 'number' && Number.isFinite(raw) && raw > 0) return Math.round(raw);
    const str = String(raw ?? '').trim().toLowerCase();
    if (!str) return fallback;
    if (str.endsWith('rem')) {
        const val = Number.parseFloat(str.slice(0, -3));
        return Number.isFinite(val) && val > 0 ? Math.round(val * 16) : fallback;
    }
    const match = /^(\d+(?:\.\d+)?)(?:px)?$/.exec(str);
    if (!match) return fallback;
    const val = Number.parseFloat(match[1]);
    return Number.isFinite(val) && val > 0 ? Math.round(val) : fallback;
}

/**
 * Compute fixed-table-layout column pixel widths without ever shrinking columns below their calibrated base.
 * Extra container space is given only to columns marked `grow: true`.
 *
 * @param {Array<{ width?: string|number, grow?: boolean }>} columns
 * @param {number} containerWidth
 * @param {{ pickWidth?: number, checkWidth?: number }} [utilityWidths]
 * @returns {{ pickWidth: number, checkWidth: number, colWidths: number[], totalWidth: number, overflows: boolean }}
 */
export function computeLookupColumnLayout(columns, containerWidth = 0, { pickWidth = 30, checkWidth = 36 } = {}) {
    const safeList = Array.isArray(columns) ? columns : [];
    const pickPx = Number.isFinite(Number(pickWidth)) ? Math.max(0, Math.round(Number(pickWidth))) : 30;
    const checkPx = Number.isFinite(Number(checkWidth)) ? Math.max(0, Math.round(Number(checkWidth))) : 36;
    const baseWidths = safeList.map((col) => parseLookupColPx(col?.width, 160));
    const totalBase = pickPx + checkPx + baseWidths.reduce((sum, w) => sum + w, 0);
    const safeContainer = Number.isFinite(Number(containerWidth)) ? Math.max(0, Math.floor(Number(containerWidth))) : 0;

    const colWidths = [...baseWidths];
    const extra = safeContainer > totalBase ? safeContainer - totalBase : 0;
    const growIndices = [];
    safeList.forEach((col, idx) => {
        if (col?.grow) growIndices.push(idx);
    });

    let totalWidth = totalBase;
    if (extra > 0 && growIndices.length > 0) {
        const growBaseSum = growIndices.reduce((sum, idx) => sum + baseWidths[idx], 0);
        let distributed = 0;
        growIndices.forEach((idx) => {
            const share = growBaseSum > 0
                ? Math.floor((extra * baseWidths[idx]) / growBaseSum)
                : Math.floor(extra / growIndices.length);
            colWidths[idx] += share;
            distributed += share;
        });
        let remainder = extra - distributed;
        let cursor = 0;
        while (remainder > 0) {
            colWidths[growIndices[cursor % growIndices.length]] += 1;
            remainder -= 1;
            cursor += 1;
        }
        totalWidth = safeContainer;
    }

    return {
        pickWidth: pickPx,
        checkWidth: checkPx,
        colWidths,
        totalWidth,
        overflows: safeContainer > 0 && totalBase > safeContainer,
    };
}

/**
 * Populate the lookup modal `<colgroup>` and pin table width so vertical scrolling never shifts columns.
 *
 * @param {{ tableEl: HTMLTableElement|null, colgroupEl: HTMLTableColElement|null, columns: Array, tableScroll: HTMLElement|null, theadEl?: HTMLElement|null }} params
 */
export function syncLookupColumnGroup({ tableEl, colgroupEl, columns, tableScroll, theadEl = null }) {
    if (!tableEl || !colgroupEl) return null;
    const doc = colgroupEl.ownerDocument ?? globalThis.document;
    if (!doc) return null;

    const readUtilityPx = (selector, fallback) => {
        const el = theadEl?.querySelector(selector);
        const win = doc.defaultView ?? globalThis.window;
        if (!el || typeof win?.getComputedStyle !== 'function') return fallback;
        const cs = win.getComputedStyle(el);
        return parseLookupColPx(cs.minWidth, parseLookupColPx(cs.width, fallback));
    };

    const pickWidth = readUtilityPx('.ui-lookup-modal__col-pick', 30);
    const checkWidth = readUtilityPx('.ui-lookup-modal__col-check', 36);
    const containerWidth = tableScroll?.clientWidth || 0;
    const layout = computeLookupColumnLayout(columns, containerWidth, { pickWidth, checkWidth });
    const nextWidths = [layout.pickWidth, layout.checkWidth, ...layout.colWidths];
    const layoutKey = `${layout.totalWidth}|${nextWidths.join(',')}`;
    if (colgroupEl.dataset?.lookupLayoutKey === layoutKey && tableEl.style.width === `${layout.totalWidth}px`) {
        return layout;
    }

    const cols = [];
    const pickCol = doc.createElement('col');
    pickCol.className = 'ui-lookup-modal__col-pick';
    pickCol.style.width = `${layout.pickWidth}px`;
    cols.push(pickCol);

    const checkCol = doc.createElement('col');
    checkCol.className = 'ui-lookup-modal__col-check';
    checkCol.style.width = `${layout.checkWidth}px`;
    cols.push(checkCol);

    layout.colWidths.forEach((px) => {
        const col = doc.createElement('col');
        col.style.width = `${px}px`;
        cols.push(col);
    });

    colgroupEl.replaceChildren(...cols);
    tableEl.style.width = `${layout.totalWidth}px`;
    tableEl.style.minWidth = `${layout.totalWidth}px`;
    if (colgroupEl.dataset) colgroupEl.dataset.lookupLayoutKey = layoutKey;
    return layout;
}

/**
 * Set `title` tooltips on lookup body cells when text truncates under single-line ellipsis.
 *
 * @param {HTMLElement|null} tbodyEl
 */
export function syncLookupCellTitles(tbodyEl) {
    if (!tbodyEl) return;
    tbodyEl.querySelectorAll('tr.ui-lookup-modal__row td').forEach((td) => {
        if (td.classList.contains('ui-lookup-modal__col-pick') || td.classList.contains('ui-lookup-modal__col-check')) {
            return;
        }
        const text = (td.textContent ?? '').trim();
        if (!text) {
            td.removeAttribute('title');
            return;
        }
        const truncated = td.clientWidth > 0 ? td.scrollWidth > td.clientWidth + 1 : text.length > 28;
        if (truncated) {
            td.title = text;
        } else {
            td.removeAttribute('title');
        }
    });
}
