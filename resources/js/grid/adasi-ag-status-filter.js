/**
 * ADASI multi-select status floating filter (`type: 'status'`, `filter: 'select'`).
 * Fixed Top-Layer popover with Clear Filter, tri-state Select All, ADASI `.ui-status-chip` pills,
 * immediate `OP_IN`/`eq` emission, wheel isolation, and pinned column boundary clamping.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { resolveGridHorizontalBounds } from '../adasi-select.js';
import { cloneGridIcon, formatTemplate, setElHidden } from './adasi-ag-dom.js';
import { syncFloatingFilterActiveIndicator } from './adasi-ag-qbe-indicators.js';
import { buildStatusChipElement, normalizeStatusTone } from './adasi-ag-renderers.js';

const SVG_NS = 'http://www.w3.org/2000/svg';
const SMART_SEARCH_THRESHOLD = 10;
let nextStatusFilterPopoverId = 1;

const STATUS_TONE_FALLBACKS = Object.freeze({
    active: 'success',
    inactive: 'neutral',
    completed: 'success',
    approved: 'success',
    verified: 'success',
    finalized: 'success',
    available: 'success',
    arrived: 'success',
    done: 'success',
    paid: 'success',
    ready_to_pay: 'success',
    result_published: 'success',
    waiting_qc: 'warning',
    pending: 'warning',
    pending_approval: 'warning',
    pending_ga: 'warning',
    processing: 'warning',
    reserved: 'warning',
    revision: 'warning',
    revision_requested: 'warning',
    need_revision: 'warning',
    correction_required: 'warning',
    submitted: 'info',
    issued: 'info',
    in_process: 'info',
    invoiced: 'info',
    processed: 'info',
    under_verification: 'info',
    awaiting_payment: 'info',
    draft: 'neutral',
    cancelled: 'neutral',
    canceled: 'neutral',
    deleted: 'neutral',
    claim_needed: 'error',
    overdue: 'error',
    rejected: 'error',
    unverified: 'error',
    failed: 'error',
    steel: 'neutral',
    aluminium: 'info',
    daido: 'info',
    non_daido: 'neutral',
    barang: 'info',
    goods: 'info',
    jasa: 'info',
    services: 'info',
    pkp: 'success',
    non_pkp: 'neutral',
    '1': 'success',
    '0': 'neutral',
});

function focusWithoutScroll(el) {
    if (!el || typeof el.focus !== 'function') return;
    try {
        el.focus({ preventScroll: true });
    } catch {
        el.focus();
    }
}

function createSvgIcon(hostEl, name, doc) {
    const cloned = cloneGridIcon(hostEl, name, doc);
    if (cloned) return cloned;

    const svg = doc.createElementNS ? doc.createElementNS(SVG_NS, 'svg') : doc.createElement('svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.classList?.add?.('ui-icon', 'ui-icon--xs');

    const appendPath = (tag, attrs) => {
        const node = doc.createElementNS ? doc.createElementNS(SVG_NS, tag) : doc.createElement(tag);
        for (const [k, v] of Object.entries(attrs)) node.setAttribute(k, v);
        svg.appendChild(node);
    };

    if (name === 'check') {
        appendPath('path', { d: 'M20 6 9 17l-5-5' });
    } else if (name === 'minus') {
        appendPath('path', { d: 'M5 12h14' });
    } else if (name === 'ban') {
        appendPath('circle', { cx: '12', cy: '12', r: '10' });
        appendPath('path', { d: 'm4.9 4.9 14.2 14.2' });
    } else if (name === 'search') {
        appendPath('circle', { cx: '11', cy: '11', r: '8' });
        appendPath('path', { d: 'm21 21-4.3-4.3' });
    } else {
        appendPath('path', { d: 'm6 9 6 6 6-6' });
    }

    return svg;
}

function normalizeOptions(rawOptions) {
    if (!Array.isArray(rawOptions)) return [];
    const seen = new Set();
    const out = [];
    for (const raw of rawOptions) {
        const value = typeof raw === 'string' ? raw : String(raw?.value ?? '');
        if (!value || seen.has(value)) continue;
        seen.add(value);
        out.push({
            value,
            label: typeof raw === 'string' ? raw : String(raw?.label ?? value),
            tone: typeof raw === 'object' && raw?.tone ? String(raw.tone) : null,
            icon: typeof raw === 'object' && raw?.icon ? String(raw.icon) : null,
        });
    }
    return out;
}

function normalizeSlug(text) {
    return String(text ?? '').trim().toLowerCase().replace(/[\s-]+/g, '_');
}

function scanRowCellMeta(api, colId, learnedMap) {
    if (!api || typeof api.forEachNode !== 'function' || !colId) return;
    api.forEachNode((node) => {
        const cell = node?.data?.cells?.[colId];
        if (!cell || typeof cell !== 'object') return;
        const meta = {
            tone: cell.tone ? normalizeStatusTone(cell.tone) : null,
            icon: typeof cell.icon === 'string' && cell.icon.trim() ? cell.icon.trim() : null,
        };
        if (!meta.tone && !meta.icon) return;
        if (cell.raw !== undefined && cell.raw !== null && String(cell.raw) !== '') {
            learnedMap.set(String(cell.raw), meta);
        }
        if (cell.label) {
            learnedMap.set(`label:${normalizeSlug(cell.label)}`, meta);
        }
    });
}

function resolveOptionAppearance(option, learnedMap) {
    const learned = learnedMap.get(option.value) || learnedMap.get(`label:${normalizeSlug(option.label)}`);
    const rawTone = option.tone || learned?.tone || STATUS_TONE_FALLBACKS[normalizeSlug(option.value)] || STATUS_TONE_FALLBACKS[normalizeSlug(option.label)] || 'neutral';
    return {
        tone: normalizeStatusTone(rawTone),
        icon: option.icon || learned?.icon || null,
    };
}

function extractSelectedValues(model, optionSet) {
    if (!model || typeof model !== 'object') return [];
    const primary = Array.isArray(model.conditions) && model.conditions.length > 0
        ? model.conditions[0]
        : (model.condition1 || model);
    const type = String(primary?.type || primary?.op || '').trim();
    const collected = [];

    if (type === 'in' && Array.isArray(primary.values)) {
        collected.push(...primary.values.map((v) => String(v ?? '').trim()));
    } else if (type === 'equals' || type === 'eq' || type === '') {
        const single = String(primary?.filter ?? primary?.val ?? '').trim();
        if (single) collected.push(single);
    }

    const seen = new Set();
    return collected.filter((val) => {
        if (!val || seen.has(val) || (optionSet.size > 0 && !optionSet.has(val))) return false;
        seen.add(val);
        return true;
    });
}

function positionStatusPopover({ popoverEl, triggerEl, doc, win, verticalOnly = false }) {
    if (!popoverEl || !triggerEl || typeof triggerEl.getBoundingClientRect !== 'function') return null;

    const vw = Number(win?.innerWidth || doc?.documentElement?.clientWidth || 1280);
    const vh = Number(win?.innerHeight || doc?.documentElement?.clientHeight || 800);
    const triggerRect = triggerEl.getBoundingClientRect();
    const bounds = resolveGridHorizontalBounds(triggerEl, vw);
    const margin = 8;
    const gap = 4;

    if (!verticalOnly) {
        const minLeft = Number.isFinite(bounds?.minLeft) ? bounds.minLeft + 4 : margin;
        const maxRight = Number.isFinite(bounds?.maxRight) ? bounds.maxRight - 4 : vw - margin;
        const availWidth = Math.max(168, maxRight - minLeft);
        const desiredWidth = Math.min(300, Math.max(Math.round(triggerRect.width), 204), availWidth);
        const unclampedLeft = Math.round(triggerRect.left);
        const left = Math.max(minLeft, Math.min(unclampedLeft, maxRight - desiredWidth));
        popoverEl.style.width = `${desiredWidth}px`;
        popoverEl.style.minWidth = `${desiredWidth}px`;
        popoverEl.style.left = `${left}px`;
    }

    const spaceBelow = Math.max(0, vh - triggerRect.bottom - gap - margin);
    const spaceAbove = Math.max(0, triggerRect.top - gap - margin);
    const openAbove = spaceBelow < 210 && spaceAbove > spaceBelow;
    const maxHeight = Math.max(140, Math.min(380, Math.floor(openAbove ? spaceAbove : spaceBelow)));
    popoverEl.style.maxHeight = `${maxHeight}px`;

    const measuredHeight = popoverEl.getBoundingClientRect ? Math.min(popoverEl.getBoundingClientRect().height || maxHeight, maxHeight) : maxHeight;
    const top = openAbove
        ? Math.max(margin, Math.round(triggerRect.top - gap - measuredHeight))
        : Math.max(margin, Math.round(triggerRect.bottom + gap));
    popoverEl.style.top = `${top}px`;

    return { top, maxHeight };
}

export function createAdasiStatusMultiFilterClass({
    hostEl = null,
    i18n = {},
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
} = {}) {
    return class AdasiStatusMultiFilter {
        init(params) {
            const ownerDoc = doc || params.eGridDiv?.ownerDocument || document;
            const ownerWin = win || ownerDoc?.defaultView || (typeof window !== 'undefined' ? window : null);

            this.params = params;
            this.doc = ownerDoc;
            this.win = ownerWin;
            this.colId = String(params.column?.getColId?.() || params.column?.getColDef?.()?.field || 'status');
            this.colName = params.column?.getColDef?.()?.headerName || this.colId;
            this.iconHost = hostEl || params.eGridDiv || ownerDoc.body;
            this.options = normalizeOptions(params.filterParams?.options);
            this.optionSet = new Set(this.options.map((o) => o.value));
            this.optionLabelMap = new Map(this.options.map((o) => [o.value, o.label]));
            this.selectedSet = new Set();
            this.learnedMeta = new Map();
            this.isOpen = false;
            this.destroyed = false;
            this.searchTerm = '';
            this.popoverId = `ui-ag-status-filter-popover-${nextStatusFilterPopoverId++}`;
            this.openCleanups = [];
            this.optionRows = [];
            this.popoverEl = null;

            scanRowCellMeta(params.api, this.colId, this.learnedMeta);

            this.buildTriggerGui();
            this.syncFromModel(params.model);
        }

        buildTriggerGui() {
            const ownerDoc = this.doc;
            const allLabel = i18n?.qbe?.all_option || 'All';

            const wrap = ownerDoc.createElement('div');
            wrap.className = 'ui-ag-status-filter';
            wrap.setAttribute('data-has-value', 'false');
            wrap.setAttribute('data-ui-status-filter-open', 'false');

            const trigger = ownerDoc.createElement('button');
            trigger.type = 'button';
            trigger.className = 'ui-ag-status-filter__trigger ui-focus-ring';
            trigger.setAttribute('aria-haspopup', 'listbox');
            trigger.setAttribute('aria-expanded', 'false');
            trigger.setAttribute('aria-controls', this.popoverId);
            trigger.setAttribute('data-ui-status-filter-open', 'false');
            trigger.setAttribute('data-adasi-base-label', formatTemplate(i18n?.qbe?.filter_column || 'Filter :column', { column: this.colName }));

            const valueWrap = ownerDoc.createElement('span');
            valueWrap.className = 'ui-ag-status-filter__value ui-ag-status-filter__value--placeholder';
            valueWrap.textContent = allLabel;

            const chevron = ownerDoc.createElement('span');
            chevron.className = 'ui-ag-status-filter__chevron';
            chevron.setAttribute('aria-hidden', 'true');
            chevron.appendChild(createSvgIcon(this.iconHost, 'chevron-down', ownerDoc));

            trigger.appendChild(valueWrap);
            trigger.appendChild(chevron);
            wrap.appendChild(trigger);

            this.gui = wrap;
            this.trigger = trigger;
            this.valueWrap = valueWrap;

            this.onTriggerClick = (event) => {
                event.preventDefault?.();
                event.stopPropagation?.();
                if (this.isOpen) this.close();
                else this.open();
            };
            this.onTriggerKeyDown = (event) => {
                if (event.key === 'ArrowDown' || event.key === 'ArrowUp' || event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault?.();
                    event.stopPropagation?.();
                    if (!this.isOpen) this.open({ focusTarget: event.key === 'ArrowUp' ? 'last' : 'first' });
                    else if (event.key === 'Enter' || event.key === ' ') this.close();
                } else if (event.key === 'Escape' && this.isOpen) {
                    event.preventDefault?.();
                    event.stopPropagation?.();
                    this.close({ restoreFocus: true });
                } else if ((event.key === 'Backspace' || event.key === 'Delete') && !this.isOpen && this.selectedSet.size > 0) {
                    event.preventDefault?.();
                    event.stopPropagation?.();
                    this.clearSelection();
                }
            };
            trigger.addEventListener('click', this.onTriggerClick);
            trigger.addEventListener('keydown', this.onTriggerKeyDown);
        }

        ensurePopoverBuilt() {
            if (this.popoverEl) return this.popoverEl;
            const ownerDoc = this.doc;

            const pop = ownerDoc.createElement('div');
            pop.id = this.popoverId;
            pop.className = 'ui-ag-status-filter__popover ui-focus-ring';
            pop.setAttribute('popover', 'manual');
            pop.setAttribute('data-ui-status-filter-open', 'false');
            pop.hidden = true;

            if (this.options.length > SMART_SEARCH_THRESHOLD) {
                const searchWrap = ownerDoc.createElement('div');
                searchWrap.className = 'ui-ag-status-filter__search';
                const searchIcon = createSvgIcon(this.iconHost, 'search', ownerDoc);
                searchIcon.classList?.add?.('ui-ag-status-filter__search-icon');
                const searchInput = ownerDoc.createElement('input');
                searchInput.type = 'search';
                searchInput.className = 'ui-ag-status-filter__search-input ui-focus-ring';
                searchInput.placeholder = i18n?.select?.search_placeholder || i18n?.qbe?.text_placeholder || 'Search options...';
                searchInput.setAttribute('aria-label', searchInput.placeholder);
                searchInput.addEventListener('input', () => {
                    this.searchTerm = String(searchInput.value || '').trim().toLowerCase();
                    this.applySearchFilter();
                });
                searchWrap.appendChild(searchIcon);
                searchWrap.appendChild(searchInput);
                pop.appendChild(searchWrap);
                this.searchInput = searchInput;
            }

            const actions = ownerDoc.createElement('div');
            actions.className = 'ui-ag-status-filter__actions';

            const clearBtn = ownerDoc.createElement('button');
            clearBtn.type = 'button';
            clearBtn.className = 'ui-ag-status-filter__action ui-ag-status-filter__clear';
            clearBtn.setAttribute('data-action', 'clear');
            const clearIconWrap = ownerDoc.createElement('span');
            clearIconWrap.className = 'ui-ag-status-filter__action-icon';
            clearIconWrap.setAttribute('aria-hidden', 'true');
            clearIconWrap.appendChild(createSvgIcon(this.iconHost, 'ban', ownerDoc));
            const clearLabel = ownerDoc.createElement('span');
            clearLabel.className = 'ui-ag-status-filter__action-label';
            clearLabel.textContent = i18n?.qbe?.clear_filter_menu || 'Clear Filter';
            clearBtn.appendChild(clearIconWrap);
            clearBtn.appendChild(clearLabel);
            clearBtn.addEventListener('click', (e) => {
                e.stopPropagation?.();
                this.clearSelection();
            });

            const selectAllBtn = ownerDoc.createElement('button');
            selectAllBtn.type = 'button';
            selectAllBtn.className = 'ui-ag-status-filter__action ui-ag-status-filter__select-all';
            selectAllBtn.setAttribute('role', 'checkbox');
            selectAllBtn.setAttribute('aria-checked', 'false');
            selectAllBtn.setAttribute('data-action', 'select-all');
            const selectAllBox = ownerDoc.createElement('span');
            selectAllBox.className = 'ui-ag-status-filter__checkbox';
            selectAllBox.setAttribute('aria-hidden', 'true');
            const selectAllLabel = ownerDoc.createElement('span');
            selectAllLabel.className = 'ui-ag-status-filter__action-label';
            selectAllLabel.textContent = i18n?.qbe?.select_all || 'Select All';
            selectAllBtn.appendChild(selectAllBox);
            selectAllBtn.appendChild(selectAllLabel);
            selectAllBtn.addEventListener('click', (e) => {
                e.stopPropagation?.();
                this.toggleSelectAll();
            });

            actions.appendChild(clearBtn);
            actions.appendChild(selectAllBtn);
            pop.appendChild(actions);

            const divider = ownerDoc.createElement('hr');
            divider.className = 'ui-ag-status-filter__divider';
            divider.setAttribute('aria-hidden', 'true');
            pop.appendChild(divider);

            const listbox = ownerDoc.createElement('div');
            listbox.className = 'ui-ag-status-filter__list';
            listbox.setAttribute('role', 'listbox');
            listbox.setAttribute('aria-multiselectable', 'true');
            listbox.setAttribute('aria-label', this.colName);
            pop.appendChild(listbox);

            pop.addEventListener('wheel', (event) => this.onPopoverWheel(event), { passive: false });
            pop.addEventListener('keydown', (event) => this.onPopoverKeyDown(event));

            this.popoverEl = pop;
            this.clearBtn = clearBtn;
            this.selectAllBtn = selectAllBtn;
            this.selectAllBox = selectAllBox;
            this.listboxEl = listbox;
            this.renderOptionRows();
            return pop;
        }

        renderOptionRows() {
            if (!this.listboxEl) return;
            const ownerDoc = this.doc;
            scanRowCellMeta(this.params?.api, this.colId, this.learnedMeta);

            this.optionRows = [];
            const fragment = ownerDoc.createDocumentFragment ? ownerDoc.createDocumentFragment() : [];
            for (const opt of this.options) {
                const appearance = resolveOptionAppearance(opt, this.learnedMeta);
                const rowBtn = ownerDoc.createElement('button');
                rowBtn.type = 'button';
                rowBtn.className = 'ui-ag-status-filter__option';
                rowBtn.setAttribute('role', 'option');
                rowBtn.setAttribute('aria-selected', this.selectedSet.has(opt.value) ? 'true' : 'false');
                rowBtn.setAttribute('data-value', opt.value);

                const checkbox = ownerDoc.createElement('span');
                checkbox.className = 'ui-ag-status-filter__checkbox';
                checkbox.setAttribute('aria-hidden', 'true');
                checkbox.appendChild(createSvgIcon(this.iconHost, 'check', ownerDoc));

                const chip = buildStatusChipElement(
                    { label: opt.label, tone: appearance.tone, icon: appearance.icon },
                    this.iconHost,
                    ownerDoc,
                );

                rowBtn.appendChild(checkbox);
                rowBtn.appendChild(chip);
                rowBtn.addEventListener('click', (e) => {
                    e.stopPropagation?.();
                    this.toggleOption(opt.value);
                });

                this.optionRows.push({ option: opt, el: rowBtn });
                if (typeof fragment.appendChild === 'function') fragment.appendChild(rowBtn);
                else fragment.push(rowBtn);
            }

            if (Array.isArray(fragment)) this.listboxEl.replaceChildren(...fragment);
            else this.listboxEl.replaceChildren(fragment);

            this.applySearchFilter();
            this.syncUiState();
        }

        onPopoverWheel(event) {
            event.stopPropagation?.();
            const list = this.listboxEl;
            const canScrollY = Boolean(list && list.scrollHeight > list.clientHeight + 1);
            const isHorizontal = Math.abs(Number(event.deltaX) || 0) > Math.abs(Number(event.deltaY) || 0);
            if ((!canScrollY || isHorizontal) && event.cancelable) {
                event.preventDefault?.();
            }
        }

        getNavigableControls() {
            const controls = [];
            if (this.searchInput && !this.searchInput.hidden) controls.push(this.searchInput);
            if (this.clearBtn) controls.push(this.clearBtn);
            if (this.selectAllBtn) controls.push(this.selectAllBtn);
            for (const row of this.optionRows) {
                if (!row.el.hidden) controls.push(row.el);
            }
            return controls;
        }

        onPopoverKeyDown(event) {
            if (!this.isOpen) return;
            const key = event.key;

            if (key === 'Escape') {
                event.preventDefault?.();
                event.stopPropagation?.();
                this.close({ restoreFocus: true });
                return;
            }
            if (key === 'Tab') {
                this.close({ restoreFocus: true });
                return;
            }

            const controls = this.getNavigableControls();
            if (controls.length === 0) return;

            const active = this.doc?.activeElement;
            const curIdx = controls.indexOf(active);

            if (active === this.searchInput && key !== 'ArrowDown' && key !== 'ArrowUp') {
                event.stopPropagation?.();
                return;
            }

            if (key === 'ArrowDown') {
                event.preventDefault?.();
                event.stopPropagation?.();
                const next = curIdx === -1 ? 0 : Math.min(controls.length - 1, curIdx + 1);
                focusWithoutScroll(controls[next]);
            } else if (key === 'ArrowUp') {
                event.preventDefault?.();
                event.stopPropagation?.();
                const prev = curIdx <= 0 ? 0 : curIdx - 1;
                focusWithoutScroll(controls[prev]);
            } else if (key === 'Home') {
                event.preventDefault?.();
                event.stopPropagation?.();
                focusWithoutScroll(controls[0]);
            } else if (key === 'End') {
                event.preventDefault?.();
                event.stopPropagation?.();
                focusWithoutScroll(controls[controls.length - 1]);
            }
        }

        applySearchFilter() {
            const term = this.searchTerm;
            for (const row of this.optionRows) {
                const matched = !term || row.option.label.toLowerCase().includes(term) || row.option.value.toLowerCase().includes(term);
                setElHidden(row.el, !matched);
            }
        }

        open({ focusTarget = 'first' } = {}) {
            if (this.destroyed || this.isOpen) return;
            const pop = this.ensurePopoverBuilt();
            this.renderOptionRows();

            const layerHost = this.trigger?.closest?.('dialog[open]') || this.doc.body;
            if (pop.parentNode !== layerHost) layerHost?.appendChild?.(pop);

            this.searchTerm = '';
            if (this.searchInput) this.searchInput.value = '';
            this.applySearchFilter();

            pop.hidden = false;
            try {
                pop.showPopover?.();
            } catch {
                // Environments without Top Layer Popover API fall back to fixed positioning.
            }
            positionStatusPopover({ popoverEl: pop, triggerEl: this.trigger, doc: this.doc, win: this.win });

            this.isOpen = true;
            this.gui?.setAttribute?.('data-ui-status-filter-open', 'true');
            this.trigger?.setAttribute?.('data-ui-status-filter-open', 'true');
            this.trigger?.setAttribute?.('aria-expanded', 'true');
            pop.setAttribute('data-ui-status-filter-open', 'true');

            const onDocPointerDown = (evt) => {
                if (this.gui?.contains?.(evt.target) || pop.contains?.(evt.target)) return;
                this.close();
            };
            const onWinResize = () => this.close();
            this.doc.addEventListener('pointerdown', onDocPointerDown, true);
            this.win?.addEventListener?.('resize', onWinResize);
            this.openCleanups.push(
                () => this.doc.removeEventListener('pointerdown', onDocPointerDown, true),
                () => this.win?.removeEventListener?.('resize', onWinResize),
            );

            const controls = this.getNavigableControls();
            if (controls.length > 0) {
                const targetEl = focusTarget === 'last'
                    ? controls[controls.length - 1]
                    : (this.searchInput || this.optionRows.find((r) => !r.el.hidden)?.el || controls[0]);
                focusWithoutScroll(targetEl);
            }
        }

        close({ restoreFocus = false } = {}) {
            if (!this.isOpen) return;
            this.isOpen = false;
            this.openCleanups.splice(0).forEach((fn) => fn());

            if (this.popoverEl) {
                this.popoverEl.setAttribute('data-ui-status-filter-open', 'false');
                try {
                    this.popoverEl.hidePopover?.();
                } catch {
                    // Ignore when popover API is unavailable or already closed.
                }
                this.popoverEl.hidden = true;
            }
            this.gui?.setAttribute?.('data-ui-status-filter-open', 'false');
            this.trigger?.setAttribute?.('data-ui-status-filter-open', 'false');
            this.trigger?.setAttribute?.('aria-expanded', 'false');

            if (restoreFocus) focusWithoutScroll(this.trigger);
        }

        toggleOption(value) {
            if (this.selectedSet.has(value)) this.selectedSet.delete(value);
            else this.selectedSet.add(value);
            this.syncUiState();
            this.emitModel();
        }

        clearSelection() {
            if (this.selectedSet.size === 0) return;
            this.selectedSet.clear();
            this.syncUiState();
            this.emitModel();
        }

        toggleSelectAll() {
            const targetRows = this.searchTerm
                ? this.optionRows.filter((r) => !r.el.hidden).map((r) => r.option.value)
                : this.options.map((o) => o.value);
            const allChecked = targetRows.length > 0 && targetRows.every((val) => this.selectedSet.has(val));
            if (allChecked) {
                targetRows.forEach((val) => this.selectedSet.delete(val));
            } else {
                targetRows.forEach((val) => this.selectedSet.add(val));
            }
            this.syncUiState();
            this.emitModel();
        }

        emitModel() {
            const ordered = this.options.map((o) => o.value).filter((val) => this.selectedSet.has(val));
            let nextModel = null;
            if (ordered.length === 1) {
                nextModel = { filterType: 'text', type: 'equals', filter: ordered[0] };
            } else if (ordered.length > 1) {
                nextModel = { filterType: 'text', type: 'in', values: ordered };
            }

            if (typeof this.params?.onModelChange === 'function') {
                this.params.onModelChange(nextModel);
            } else if (typeof this.params?.parentFilterInstance === 'function') {
                this.params.parentFilterInstance((instance) => {
                    instance?.setModel?.(nextModel);
                    this.params.api?.onFilterChanged?.();
                });
            }

            // Re-dock vertically if toggling filters shows/hides the QBE chip bar above the grid.
            if (this.isOpen && this.popoverEl) {
                const syncY = () => {
                    if (this.isOpen && !this.destroyed && this.popoverEl) {
                        positionStatusPopover({ popoverEl: this.popoverEl, triggerEl: this.trigger, doc: this.doc, win: this.win, verticalOnly: true });
                    }
                };
                if (typeof this.win?.requestAnimationFrame === 'function') this.win.requestAnimationFrame(syncY);
                else syncY();
            }
        }

        syncUiState() {
            const orderedSelected = this.options.filter((o) => this.selectedSet.has(o.value));
            const selectedLabels = orderedSelected.map((o) => this.optionLabelMap.get(o.value) || o.label);
            const count = orderedSelected.length;
            const total = this.options.length;

            this.gui?.setAttribute?.('data-has-value', count > 0 ? 'true' : 'false');
            if (this.valueWrap) {
                this.valueWrap.replaceChildren();
                if (count === 0) {
                    this.valueWrap.className = 'ui-ag-status-filter__value ui-ag-status-filter__value--placeholder';
                    this.valueWrap.textContent = i18n?.qbe?.all_option || 'All';
                } else {
                    this.valueWrap.className = 'ui-ag-status-filter__value';
                    const primaryText = this.doc.createElement('span');
                    primaryText.className = 'ui-ag-status-filter__value-text';
                    primaryText.textContent = selectedLabels[0];
                    this.valueWrap.appendChild(primaryText);
                    if (count > 1) {
                        const badge = this.doc.createElement('span');
                        badge.className = 'ui-ag-status-filter__count';
                        badge.textContent = `+${count - 1}`;
                        this.valueWrap.appendChild(badge);
                    }
                }
            }

            if (this.trigger) {
                const summary = selectedLabels.join(', ');
                this.trigger.setAttribute('data-adasi-summary', summary);
                if (summary) this.trigger.setAttribute('title', summary);
                else this.trigger.removeAttribute('title');
                const baseLabel = this.trigger.getAttribute('data-adasi-base-label')
                    || formatTemplate(i18n?.qbe?.filter_column || 'Filter :column', { column: this.colName });
                this.trigger.setAttribute('aria-label', summary ? `${baseLabel}: ${summary}` : baseLabel);
            }

            if (this.clearBtn) {
                this.clearBtn.setAttribute('data-empty', count === 0 ? 'true' : 'false');
            }

            if (this.selectAllBtn && this.selectAllBox) {
                const state = count === 0 ? 'false' : (count >= total && total > 0 ? 'true' : 'mixed');
                this.selectAllBtn.setAttribute('aria-checked', state);
                this.selectAllBox.replaceChildren();
                if (state === 'true') {
                    this.selectAllBox.appendChild(createSvgIcon(this.iconHost, 'check', this.doc));
                } else if (state === 'mixed') {
                    this.selectAllBox.appendChild(createSvgIcon(this.iconHost, 'minus', this.doc));
                }
            }

            for (const row of this.optionRows) {
                row.el.setAttribute('aria-selected', this.selectedSet.has(row.option.value) ? 'true' : 'false');
            }
            syncFloatingFilterActiveIndicator(this.gui?.closest?.('.ag-header-cell') || this.gui, {
                isActive: count > 0,
                hostEl: this.iconHost,
                doc: this.doc,
            });
        }

        syncFromModel(model) {
            this.selectedSet = new Set(extractSelectedValues(model, this.optionSet));
            this.syncUiState();
        }

        afterGuiAttached() {
            scanRowCellMeta(this.params?.api, this.colId, this.learnedMeta);
            syncFloatingFilterActiveIndicator(this.gui?.closest?.('.ag-header-cell') || this.gui, {
                isActive: this.selectedSet.size > 0,
                hostEl: this.iconHost,
                doc: this.doc,
            });
            if (this.isOpen) this.renderOptionRows();
        }

        onParentModelChanged(parentModel) {
            this.syncFromModel(parentModel);
        }

        refresh(newParams) {
            this.params = newParams;
            this.options = normalizeOptions(newParams.filterParams?.options);
            this.optionSet = new Set(this.options.map((o) => o.value));
            this.optionLabelMap = new Map(this.options.map((o) => [o.value, o.label]));
            scanRowCellMeta(newParams.api, this.colId, this.learnedMeta);
            if (this.popoverEl) this.renderOptionRows();
            this.syncFromModel(newParams.model);
        }

        getGui() {
            return this.gui;
        }

        destroy() {
            if (this.destroyed) return;
            this.close();
            this.destroyed = true;
            if (this.trigger && this.onTriggerClick) {
                this.trigger.removeEventListener('click', this.onTriggerClick);
            }
            if (this.trigger && this.onTriggerKeyDown) {
                this.trigger.removeEventListener('keydown', this.onTriggerKeyDown);
            }
            this.popoverEl?.remove?.();
            this.popoverEl = null;
        }
    };
}
