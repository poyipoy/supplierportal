/**
 * Infor-style QBE active filter indicator (`list-filter` 3-bar icon) and left-aligned operator
 * placement helpers for ADASI AG Grid Community.
 *
 * - Keeps `[A]` operator buttons visually neutral and positioned before QBE inputs (matching DOM Tab order for WCAG 2.4.3).
 * - Shows ONLY the crisp 3-bar `list-filter` indicator when a column filter is active (no `×` clear clutter or teal fill).
 * - Mirrors the 3-bar indicator onto collapsed column headers when `qbeVisible === false`.
 *
 * Leaf module depending only on `adasi-ag-dom.js`. Strictly zero `innerHTML`, `outerHTML`, or `eval`.
 */

import { cloneGridIcon, setElHidden } from './adasi-ag-dom.js';

const SVG_NS = 'http://www.w3.org/2000/svg';
const LIST_FILTER_PATHS = Object.freeze(['M2 5h20', 'M6 12h12', 'M9 19h6']);

function createFallbackListFilterSvg(doc) {
    if (!doc || typeof doc.createElementNS !== 'function') {
        const fallback = doc?.createElement?.('span') || null;
        if (fallback) fallback.setAttribute('aria-hidden', 'true');
        return fallback;
    }

    const svg = doc.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', '14');
    svg.setAttribute('height', '14');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.75');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    svg.classList?.add?.('ui-icon');

    for (const d of LIST_FILTER_PATHS) {
        const path = doc.createElementNS(SVG_NS, 'path');
        path.setAttribute('d', d);
        svg.appendChild(path);
    }

    return svg;
}

/**
 * Create a pure-DOM 3-bar `list-filter` SVG element from the grid's Lucide template bank.
 */
export function createListFilterIcon(hostEl, doc = typeof document !== 'undefined' ? document : null) {
    return cloneGridIcon(hostEl, 'list-filter', doc) || createFallbackListFilterSvg(doc);
}

/**
 * Reorder `.ag-floating-filter-button` before `.ag-floating-filter-body` in DOM so `[A]` renders
 * left of the QBE input and matches native keyboard `Tab` focus order (`WCAG 2.4.3`).
 */
export function placeOperatorButtonBeforeInput(cell, doc = null) {
    if (!cell || typeof cell.querySelector !== 'function') return;

    const ownerDoc = doc || cell.ownerDocument || null;
    const floatingFilterEl = cell.querySelector('.ag-floating-filter') || cell;
    const buttonWrap = cell.querySelector('.ag-floating-filter-button');
    const bodyWrap = cell.querySelector('.ag-floating-filter-full-body, .ag-floating-filter-body');

    floatingFilterEl?.setAttribute?.('data-qbe-op-position', 'start');
    if (!buttonWrap || !bodyWrap) return;

    const parent = buttonWrap.parentNode;
    if (!parent || parent !== bodyWrap.parentNode || typeof parent.insertBefore !== 'function') return;

    const activeEl = ownerDoc?.activeElement || null;
    if (activeEl && floatingFilterEl.contains?.(activeEl)) return;

    if (buttonWrap.nextElementSibling !== bodyWrap) {
        parent.insertBefore(buttonWrap, bodyWrap);
    }
}

function ensureIndicatorInContainer(containerEl, isVisible, { hostEl, doc, className }) {
    if (!containerEl || typeof containerEl.querySelector !== 'function') return null;

    const ownerDoc = doc || containerEl.ownerDocument || (typeof document !== 'undefined' ? document : null);
    let indicator = containerEl.querySelector(`.${className}`);

    if (!indicator && !isVisible) {
        return null;
    }

    if (!indicator && ownerDoc && typeof ownerDoc.createElement === 'function') {
        indicator = ownerDoc.createElement('span');
        indicator.className = className;
        indicator.setAttribute('aria-hidden', 'true');
        const svg = createListFilterIcon(hostEl, ownerDoc);
        if (svg) indicator.appendChild(svg);
        containerEl.appendChild(indicator);
    }

    if (indicator) {
        setElHidden(indicator, !isVisible);
    }

    return indicator;
}

function findSubTarget(root, selector) {
    if (!root) return null;
    if (root.matches?.(selector)) return root;
    return root.querySelector?.(selector) || null;
}

/**
 * Synchronize the Infor-style 3-bar active filter marker across all QBE filter widget types
 * (`text`, `number`, `date`, `select`, `status`) inside one floating-filter `.ag-header-cell`.
 */
export function syncFloatingFilterActiveIndicator(cell, {
    isActive = false,
    hostEl = null,
    doc = null,
} = {}) {
    if (!cell || typeof cell.setAttribute !== 'function') return;

    const activeFlag = Boolean(isActive);
    const ownerDoc = doc || cell.ownerDocument || null;
    cell.setAttribute('data-qbe-active', activeFlag ? 'true' : 'false');

    const statusWrap = findSubTarget(cell, '.ui-ag-status-filter');
    if (statusWrap) {
        statusWrap.setAttribute('data-qbe-active', activeFlag ? 'true' : 'false');
        const trigger = statusWrap.querySelector?.('.ui-ag-status-filter__trigger') || statusWrap;
        ensureIndicatorInContainer(trigger, activeFlag, { hostEl, doc: ownerDoc, className: 'ui-ag-qbe-active-icon' });
        return;
    }

    const selectWrap = findSubTarget(cell, '.ui-ag-select-filter');
    if (selectWrap) {
        selectWrap.setAttribute('data-qbe-active', activeFlag ? 'true' : 'false');
        const enhancedTrigger = selectWrap.querySelector?.('.ui-custom-select__trigger') || selectWrap;
        ensureIndicatorInContainer(enhancedTrigger, activeFlag, { hostEl, doc: ownerDoc, className: 'ui-ag-qbe-active-icon' });
        return;
    }

    const dateWrap = findSubTarget(cell, '.ui-ag-date-input');
    const dateVisible = Boolean(dateWrap && !dateWrap.hidden && !dateWrap.closest?.('.ag-hidden'));
    if (dateWrap) {
        const dateActive = dateVisible && activeFlag;
        dateWrap.setAttribute('data-qbe-active', dateActive ? 'true' : 'false');
        const trigger = dateWrap.querySelector?.('.ui-ag-date-input__trigger') || dateWrap;
        ensureIndicatorInContainer(trigger, dateActive, { hostEl, doc: ownerDoc, className: 'ui-ag-qbe-active-icon' });
    }

    const inputWrap = findSubTarget(cell, '.ag-floating-filter-input');
    if (inputWrap && (!dateWrap || !dateVisible)) {
        const inputHidden = Boolean(inputWrap.closest?.('.ag-hidden'));
        const inputActive = !inputHidden && activeFlag;
        inputWrap.setAttribute('data-qbe-active', inputActive ? 'true' : 'false');
        const box = inputWrap.querySelector?.('.ag-input-wrapper') || inputWrap;
        ensureIndicatorInContainer(box, inputActive, { hostEl, doc: ownerDoc, className: 'ui-ag-qbe-active-icon' });
    } else if (inputWrap && dateWrap && dateVisible) {
        inputWrap.setAttribute('data-qbe-active', 'false');
        const box = inputWrap.querySelector?.('.ag-input-wrapper') || inputWrap;
        ensureIndicatorInContainer(box, false, { hostEl, doc: ownerDoc, className: 'ui-ag-qbe-active-icon' });
    }
}

/**
 * Render/hide the 3-bar active filter marker in column header labels strictly when the QBE row is collapsed.
 */
export function syncHeaderFilterIndicators(gridRootEl, {
    qbeVisible = false,
    activeFilters = {},
    hostEl = null,
    i18n = {},
    doc = null,
} = {}) {
    if (!gridRootEl || typeof gridRootEl.querySelectorAll !== 'function') return;

    const ownerDoc = doc || gridRootEl.ownerDocument || null;
    const filteredText = i18n?.qbe?.filtered_column || 'Filtered';
    const headerCells = gridRootEl.querySelectorAll(
        '.ag-header-row-column .ag-header-cell[col-id]'
    );

    headerCells.forEach((cell) => {
        const colId = cell.getAttribute('col-id') || '';
        const isFiltered = Boolean(colId && Object.prototype.hasOwnProperty.call(activeFilters || {}, colId));
        const showMarker = !qbeVisible && isFiltered;

        cell.setAttribute('data-qbe-col-active', showMarker ? 'true' : 'false');
        const labelEl = cell.querySelector?.('.ag-header-cell-label')
            || cell.querySelector?.('.ag-header-cell-comp-wrapper')
            || null;
        if (!labelEl) return;

        ensureIndicatorInContainer(labelEl, showMarker, {
            hostEl,
            doc: ownerDoc,
            className: 'ui-ag-header-filter-indicator',
        });

        let srEl = labelEl.querySelector?.('.ui-ag-header-filter-sr') || null;
        if (!srEl && showMarker && ownerDoc && typeof ownerDoc.createElement === 'function') {
            srEl = ownerDoc.createElement('span');
            srEl.className = 'tw:sr-only ui-ag-header-filter-sr';
            labelEl.appendChild(srEl);
        }
        if (srEl) {
            srEl.textContent = showMarker ? `, ${filteredText}` : '';
        }
    });
}

/**
 * Decorate editable column headers with a quiet Lucide `pencil` cue right beside the title text
 * so operators can scan which columns allow quick inline editing without cluttering body rows.
 */
export function syncHeaderEditableIndicators(gridRootEl, {
    columnMetaMap = {},
    hostEl = null,
    doc = null,
} = {}) {
    if (!gridRootEl || typeof gridRootEl.querySelectorAll !== 'function') return;

    const ownerDoc = doc || gridRootEl.ownerDocument || (typeof document !== 'undefined' ? document : null);
    const headerCells = gridRootEl.querySelectorAll('.ag-header-row-column .ag-header-cell[col-id]');

    headerCells.forEach((cell) => {
        const colId = cell.getAttribute('col-id') || '';
        const isEditableCol = Boolean(
            cell.classList?.contains?.('ui-ag-header--inline-editable')
            || (colId && columnMetaMap?.[colId]?.inline?.editable === true),
        );
        const labelEl = cell.querySelector?.('.ag-header-cell-label')
            || cell.querySelector?.('.ag-header-cell-comp-wrapper')
            || null;
        if (!labelEl) return;

        let badge = labelEl.querySelector?.('.ui-ag-header-edit-icon') || null;
        if (!badge && !isEditableCol) return;

        if (!badge && ownerDoc && typeof ownerDoc.createElement === 'function') {
            badge = ownerDoc.createElement('span');
            badge.className = 'ui-ag-header-edit-icon';
            badge.setAttribute('aria-hidden', 'true');
            const svg = cloneGridIcon(hostEl, 'pencil', ownerDoc);
            if (svg) badge.appendChild(svg);

            const textEl = labelEl.querySelector?.('.ag-header-cell-text');
            if (textEl && textEl.nextElementSibling && typeof labelEl.insertBefore === 'function') {
                labelEl.insertBefore(badge, textEl.nextElementSibling);
            } else {
                labelEl.appendChild(badge);
            }
        }

        if (badge) {
            setElHidden(badge, !isEditableCol);
        }
    });
}
