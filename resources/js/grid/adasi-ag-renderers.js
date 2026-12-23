/**
 * Pure DOM cell renderers for ADASI AG Grid Community.
 *
 * Security & Accessibility Contracts:
 * - ZERO `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 *   100% `document.createElement()` + `textContent` + cloning server-rendered Lucide `<template>` icons.
 * - Client-side defense-in-depth `isSafeGridUrl(url)` mirroring `App\Support\Grid\GridUrl`.
 * - Single-line overflow (`single-line-overflow`): full text always stays in the DOM (never JS-sliced),
 *   visually ellipsized via CSS with `AdasiTooltip` (`data-ui-tooltip-when="overflow"`).
 * - Row action controls & Top-Layer Popover API kebab menus live in `./adasi-ag-actions.js`.
 */

import { cloneGridIcon, isSafeGridUrl, isSameOriginGridUrl } from './adasi-ag-dom.js';
import { classifyPortalDocumentAction } from '../document-url-classifier.js';
import {
    buildContextualActionLabel,
    createActionsCellElement,
    executeMutatingGridAction,
} from './adasi-ag-actions.js';
import { createOrderQtyCellElement } from './adasi-ag-bulk.js';

export {
    buildContextualActionLabel,
    cloneGridIcon,
    executeMutatingGridAction,
    isSafeGridUrl,
};

const VALID_TONES = new Set(['neutral', 'info', 'success', 'warning', 'error']);
const TONE_DEFAULT_ICONS = Object.freeze({
    neutral: 'circle',
    info: 'info',
    success: 'circle-check',
    warning: 'triangle-alert',
    error: 'circle-x',
});

export function normalizeStatusTone(tone) {
    const raw = String(tone || '').trim().toLowerCase();
    if (raw === 'primary') return 'info';
    if (raw === 'danger') return 'error';
    return VALID_TONES.has(raw) ? raw : 'neutral';
}

/**
 * Attach overflow-only `AdasiTooltip` attributes (or an explicit extra tooltip when distinct from visible text).
 * Never truncates text in JS; relies on CSS ellipsis so screen readers and copy-paste retain full text.
 */
export function attachOverflowTooltip(el, visibleText, explicitTooltip = null) {
    if (!el) return;
    const text = String(visibleText ?? '').trim();
    const extra = typeof explicitTooltip === 'string' ? explicitTooltip.trim() : '';

    if (extra && extra !== text) {
        el.setAttribute('data-ui-tooltip', extra);
        el.removeAttribute('data-ui-tooltip-when');
        return;
    }

    if (text && text !== '—') {
        el.setAttribute('data-ui-tooltip', text);
        el.setAttribute('data-ui-tooltip-when', 'overflow');
    }
}

export function resolveCellPayload(params, field) {
    const data = params?.data;
    if (!data || typeof data !== 'object') return null;

    if (data.cells && typeof data.cells === 'object' && Object.prototype.hasOwnProperty.call(data.cells, field)) {
        return data.cells[field];
    }

    if (Object.prototype.hasOwnProperty.call(data, field)) {
        const direct = data[field];
        if (direct && typeof direct === 'object') return direct;
        return {
            type: 'text',
            raw: direct ?? null,
            formatted: direct !== null && direct !== undefined && direct !== '' ? String(direct) : '—',
        };
    }

    return null;
}

function appendCellSubtitle(wrap, cell, doc) {
    if (typeof cell?.subtitle !== 'string' || cell.subtitle.trim() === '') {
        return;
    }
    wrap.classList.add('ui-ag-cell--stacked');
    const subEl = doc.createElement('span');
    const rawTone = typeof cell?.subtitle_tone === 'string' ? cell.subtitle_tone.trim() : '';
    const tone = rawTone ? normalizeStatusTone(rawTone) : null;
    subEl.className = tone && tone !== 'neutral'
        ? `ui-ag-cell__ellipsis ui-ag-cell__subtitle ui-ag-cell__subtitle--${tone}`
        : 'ui-ag-cell__ellipsis ui-ag-cell__subtitle';
    subEl.textContent = cell.subtitle;
    attachOverflowTooltip(subEl, cell.subtitle);
    wrap.appendChild(subEl);
}

function appendExtraBadges(container, badges, hostEl, doc) {
    if (!Array.isArray(badges) || badges.length === 0) {
        return;
    }
    for (const item of badges) {
        if (!item || typeof item !== 'object') continue;
        const chip = buildStatusChipElement(
            { label: item.label, tone: item.tone, icon: item.icon, tooltip: item.tooltip },
            hostEl,
            doc
        );
        container.appendChild(chip);
    }
}

function createTextCell(cell, doc) {
    const wrap = doc.createElement('div');
    wrap.className = 'ui-ag-cell ui-ag-cell--text';

    const primaryText = String(cell?.formatted ?? (cell?.raw !== null && cell?.raw !== undefined && cell?.raw !== '' ? cell.raw : '—'));
    const primaryEl = doc.createElement('span');
    primaryEl.className = 'ui-ag-cell__ellipsis ui-ag-cell__primary';
    primaryEl.textContent = primaryText;
    attachOverflowTooltip(primaryEl, primaryText, cell?.tooltip);
    wrap.appendChild(primaryEl);

    appendCellSubtitle(wrap, cell, doc);

    return wrap;
}

export function shouldDemoteLinkCell(cell, _rowData, { demotePrimaryLink = false } = {}) {
    return Boolean(demotePrimaryLink && cell && typeof cell === 'object');
}

function createLinkCell(cell, hostEl, doc, win, { demoted = false } = {}) {
    const wrap = doc.createElement('div');
    wrap.className = demoted ? 'ui-ag-cell ui-ag-cell--text' : 'ui-ag-cell ui-ag-cell--link';

    const label = String(cell?.formatted ?? (cell?.raw !== null && cell?.raw !== undefined && cell?.raw !== '' ? cell.raw : '—'));
    const href = typeof cell?.href === 'string' ? cell.href.trim() : '';
    const badges = Array.isArray(cell?.badges) ? cell.badges : [];
    const hasSubtitle = typeof cell?.subtitle === 'string' && cell.subtitle.trim() !== '';

    let primaryEl;
    if (demoted || !href || !isSafeGridUrl(href)) {
        primaryEl = doc.createElement('span');
        primaryEl.className = demoted ? 'ui-ag-cell__ellipsis ui-ag-cell__primary' : 'ui-ag-cell__ellipsis';
        primaryEl.textContent = label;
        attachOverflowTooltip(primaryEl, label, cell?.tooltip);
    } else {
        primaryEl = doc.createElement('a');
        primaryEl.className = 'ui-ag-cell-link ui-ag-cell__ellipsis ui-focus-ring';
        primaryEl.setAttribute('href', href);
        primaryEl.textContent = label;

        const sameOrigin = isSameOriginGridUrl(href, win);
        const docActionKind = sameOrigin
            ? classifyPortalDocumentAction(href, { origin: win?.location?.origin })
            : null;
        const target = cell?.target === '_blank' ? '_blank' : null;
        if (docActionKind === 'download') {
            primaryEl.setAttribute('data-download-file', '');
        } else if (docActionKind === 'preview') {
            primaryEl.setAttribute('data-pdf-preview', '');
            primaryEl.setAttribute('data-pdf-title', cell?.tooltip || label);
        } else if (target) {
            primaryEl.setAttribute('target', '_blank');
            primaryEl.setAttribute('rel', 'noopener noreferrer');
        } else if (sameOrigin && typeof win?.AdasiNavigateUrl === 'function') {
            primaryEl.addEventListener('click', (event) => {
                if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                    return;
                }
                event.preventDefault();
                win.AdasiNavigateUrl(href, { label });
            });
        }

        attachOverflowTooltip(primaryEl, label, cell?.tooltip);
    }

    if (badges.length > 0 && hasSubtitle) {
        const primaryRow = doc.createElement('div');
        primaryRow.className = 'ui-ag-cell__link-row';
        primaryRow.appendChild(primaryEl);
        appendExtraBadges(primaryRow, badges, hostEl, doc);
        wrap.appendChild(primaryRow);
    } else {
        wrap.appendChild(primaryEl);
        appendExtraBadges(wrap, badges, hostEl, doc);
    }

    appendCellSubtitle(wrap, cell, doc);
    return wrap;
}

export function buildStatusChipElement({ label, tone = 'neutral', tooltip = null }, _hostEl, doc) {
    const normalizedTone = normalizeStatusTone(tone);
    const chip = doc.createElement('span');
    chip.className = `ui-status-chip ui-status-chip--${normalizedTone}`;

    const textSpan = doc.createElement('span');
    textSpan.className = 'ui-ag-cell__ellipsis';
    textSpan.textContent = String(label || '—');
    chip.appendChild(textSpan);

    attachOverflowTooltip(chip, label, tooltip);
    return chip;
}

function createStatusCell(cell, hostEl, doc) {
    const wrap = doc.createElement('div');
    wrap.className = 'ui-ag-cell ui-ag-cell--status';

    const label = String(cell?.label ?? cell?.formatted ?? cell?.raw ?? '—');
    const chip = buildStatusChipElement(
        { label, tone: cell?.tone, icon: cell?.icon, tooltip: cell?.tooltip },
        hostEl,
        doc
    );
    wrap.appendChild(chip);
    appendExtraBadges(wrap, cell?.badges, hostEl, doc);
    appendCellSubtitle(wrap, cell, doc);
    return wrap;
}

function createMoneyCell(cell, i18n, doc) {
    const wrap = doc.createElement('div');
    wrap.className = 'ui-ag-cell ui-ag-cell--numeric ui-tabular-nums';

    const isUnavailable = cell?.unavailable === true;
    const text = String(cell?.formatted ?? '—');
    const span = doc.createElement('span');
    span.className = 'ui-ag-cell__ellipsis' + (isUnavailable ? ' ui-ag-cell--unavailable' : '');
    span.textContent = text;

    const tipText = isUnavailable
        ? (cell?.tooltip || i18n?.states?.rate_unavailable || 'Exchange rate unavailable')
        : cell?.tooltip;
    attachOverflowTooltip(span, text, tipText);

    wrap.appendChild(span);
    appendCellSubtitle(wrap, cell, doc);
    return wrap;
}

function createNumberCell(cell, doc) {
    const wrap = doc.createElement('div');
    wrap.className = 'ui-ag-cell ui-ag-cell--numeric ui-tabular-nums';

    const text = String(cell?.formatted ?? (cell?.raw !== null && cell?.raw !== undefined && cell?.raw !== '' ? cell.raw : '—'));
    const span = doc.createElement('span');
    span.className = 'ui-ag-cell__ellipsis';
    span.textContent = text;
    attachOverflowTooltip(span, text, cell?.tooltip);

    wrap.appendChild(span);
    appendCellSubtitle(wrap, cell, doc);
    return wrap;
}

function createDateCell(cell, doc) {
    const wrap = doc.createElement('div');
    wrap.className = 'ui-ag-cell ui-ag-cell--date ui-tabular-nums';

    const text = String(cell?.formatted ?? (cell?.raw || '—'));
    const span = doc.createElement('span');
    span.className = 'ui-ag-cell__ellipsis';
    span.textContent = text;
    attachOverflowTooltip(span, text, cell?.tooltip);

    wrap.appendChild(span);
    appendCellSubtitle(wrap, cell, doc);
    return wrap;
}

function createDateTimeCell(cell, doc) {
    const wrap = doc.createElement('div');
    wrap.className = 'ui-ag-cell ui-ag-cell--datetime ui-tabular-nums';

    const formatted = String(cell?.formatted ?? '—');
    const tz = typeof cell?.tz === 'string' ? cell.tz.trim() : '';
    const displayText = tz && formatted !== '—' && !formatted.endsWith(tz)
        ? `${formatted} ${tz}`
        : formatted;

    const span = doc.createElement('span');
    span.className = 'ui-ag-cell__ellipsis';
    span.textContent = displayText;
    attachOverflowTooltip(span, displayText, cell?.tooltip);

    wrap.appendChild(span);
    appendCellSubtitle(wrap, cell, doc);
    return wrap;
}

function createBadgeListCell(cell, hostEl, doc) {
    const wrap = doc.createElement('div');
    wrap.className = 'ui-ag-cell ui-ag-cell--badge-list';

    const items = Array.isArray(cell?.items) ? cell.items : [];
    if (items.length === 0) {
        const emptySpan = doc.createElement('span');
        emptySpan.className = 'ui-ag-cell__ellipsis ui-ag-cell--unavailable';
        emptySpan.textContent = String(cell?.formatted || '—');
        wrap.appendChild(emptySpan);
        return wrap;
    }

    for (const item of items) {
        if (!item || typeof item !== 'object') continue;
        const chip = buildStatusChipElement(
            { label: item.label, tone: item.tone, icon: item.icon, tooltip: item.tooltip },
            hostEl,
            doc
        );
        wrap.appendChild(chip);
    }

    return wrap;
}

function createBooleanCell(cell, hostEl, doc) {
    const wrap = doc.createElement('div');
    wrap.className = 'ui-ag-cell ui-ag-cell--boolean';

    if (cell?.raw === null || cell?.raw === undefined) {
        const span = doc.createElement('span');
        span.className = 'ui-ag-cell__ellipsis ui-ag-cell--unavailable';
        span.textContent = String(cell?.formatted || '—');
        wrap.appendChild(span);
        return wrap;
    }

    const isTrue = cell.raw === true;
    const chip = buildStatusChipElement(
        {
            label: cell?.formatted || (isTrue ? 'Yes' : 'No'),
            tone: cell?.tone || (isTrue ? 'success' : 'neutral'),
            icon: isTrue ? 'circle-check' : 'minus',
            tooltip: cell?.tooltip,
        },
        hostEl,
        doc
    );
    wrap.appendChild(chip);
    return wrap;
}

/**
 * Pure DOM cell renderer factory for AG Grid Community.
 */
export function renderTypedCellElement({
    type = 'text',
    cell = null,
    rowData = null,
    isPinnedTotals = false,
    hostEl = null,
    gridId = 'adasi-grid',
    i18n = {},
    onActionComplete = null,
    onOpenSmartPanel = null,
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    fetchImpl = null,
    skipActionKeys = [],
    demotePrimaryLink = false,
    drillKey = null,
} = {}) {
    if (!doc) return { el: null, cleanup: () => {} };

    if (type === 'actions') {
        if (isPinnedTotals) {
            const emptyTotals = doc.createElement('div');
            emptyTotals.className = 'ui-ag-cell ui-ag-cell--actions';
            return { el: emptyTotals, cleanup: () => {} };
        }
        return createActionsCellElement({
            rowData,
            hostEl,
            gridId,
            i18n,
            onActionComplete,
            onOpenSmartPanel,
            doc,
            win,
            fetchImpl,
            skipKeys: skipActionKeys,
        });
    }

    const resolvedType = String(cell?.type || type || 'text').toLowerCase();
    if (resolvedType === 'order_qty') {
        if (isPinnedTotals) {
            const emptyTotals = doc.createElement('div');
            emptyTotals.className = 'ui-ag-cell ui-ag-cell--numeric';
            return { el: emptyTotals, cleanup: () => {} };
        }
        return createOrderQtyCellElement({ cell, rowData, hostEl, gridId, doc, win });
    }

    if (isPinnedTotals) {
        if (!cell) {
            const emptyTotals = doc.createElement('div');
            emptyTotals.className = 'ui-ag-cell ui-ag-cell--totals-empty';
            return { el: emptyTotals, cleanup: () => {} };
        }
        if (
            (resolvedType === 'status' && !cell.raw && (!cell.label || cell.label === '—') && (!cell.formatted || cell.formatted === '—'))
            || ((resolvedType === 'badge_list' || resolvedType === 'badgelist') && (!Array.isArray(cell.items) || cell.items.length === 0))
            || (resolvedType === 'boolean' && (cell.raw === null || cell.raw === undefined))
        ) {
            const emptyTotals = doc.createElement('div');
            emptyTotals.className = 'ui-ag-cell ui-ag-cell--totals-empty';
            return { el: emptyTotals, cleanup: () => {} };
        }
    }

    let el;
    switch (resolvedType) {
        case 'link':
            el = createLinkCell(cell, hostEl, doc, win, {
                demoted: shouldDemoteLinkCell(cell, rowData, { demotePrimaryLink, drillKey }),
            });
            break;
        case 'status':
            el = createStatusCell(cell, hostEl, doc);
            break;
        case 'money':
            el = createMoneyCell(cell, i18n, doc);
            break;
        case 'number':
            el = createNumberCell(cell, doc);
            break;
        case 'date':
            el = createDateCell(cell, doc);
            break;
        case 'datetime':
            el = createDateTimeCell(cell, doc);
            break;
        case 'badge_list':
        case 'badgelist':
            el = createBadgeListCell(cell, hostEl, doc);
            break;
        case 'boolean':
            el = createBooleanCell(cell, hostEl, doc);
            break;
        case 'text':
        default:
            el = createTextCell(cell, doc);
            break;
    }

    return { el, cleanup: () => {} };
}

/**
 * Create an AG Grid Vanilla JS ICellRenderer class bound to a column type and grid context.
 */
export function createAgCellRendererClass({
    type = 'text',
    field = '',
    hostEl = null,
    gridId = 'adasi-grid',
    i18n = {},
    onActionComplete = null,
    onOpenSmartPanel = null,
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    fetchImpl = null,
    skipActionKeys = [],
    demotePrimaryLink = false,
    drillKey = null,
    inlineController = null,
} = {}) {
    return class AdasiAgCellRenderer {
        init(params) {
            this.ownerDoc = doc || params?.eGridDiv?.ownerDocument || document;
            this.ownerWin = win || this.ownerDoc?.defaultView || (typeof window !== 'undefined' ? window : null);
            this.gui = this.ownerDoc.createElement('div');
            this.gui.className = 'ui-ag-cell-host';
            this.cleanup = null;
            this.render(params);
        }

        render(params) {
            if (typeof this.cleanup === 'function') {
                this.cleanup();
                this.cleanup = null;
            }
            const colField = field || params?.colDef?.field || params?.colDef?.colId || '';
            const isPinnedTotals = params?.node?.rowPinned === 'bottom';
            const rawPayload = resolveCellPayload(params, colField);
            const rowId = params?.data?.id !== undefined && params?.data?.id !== null ? String(params.data.id) : '';
            const overlay = (!isPinnedTotals && inlineController && rowId)
                ? inlineController.buildDraftCellOverlay(rowId, colField, rawPayload)
                : null;
            const cellPayload = overlay ? overlay.cell : rawPayload;

            const rendered = renderTypedCellElement({
                type,
                cell: cellPayload,
                rowData: params?.data || null,
                isPinnedTotals,
                hostEl,
                gridId,
                i18n,
                onActionComplete,
                onOpenSmartPanel,
                doc: this.ownerDoc,
                win: this.ownerWin,
                fetchImpl,
                skipActionKeys,
                demotePrimaryLink,
                drillKey,
            });

            const nodes = [];
            if (rendered.el) {
                nodes.push(rendered.el);
            }
            if (overlay?.dirty) {
                this.gui.setAttribute('data-inline-dirty', 'true');
            } else {
                this.gui.removeAttribute('data-inline-dirty');
            }
            if (overlay?.error) {
                this.gui.setAttribute('aria-invalid', 'true');
                this.gui.setAttribute('aria-description', String(overlay.error));
                const errBadge = this.ownerDoc.createElement('span');
                errBadge.className = 'ui-ag-inline-error-badge';
                errBadge.setAttribute('aria-hidden', 'true');
                errBadge.setAttribute('data-ui-tooltip', String(overlay.error));
                const errIcon = cloneGridIcon(hostEl, 'inline-error', this.ownerDoc) || cloneGridIcon(hostEl, 'triangle-alert', this.ownerDoc);
                if (errIcon) errBadge.appendChild(errIcon);
                nodes.push(errBadge);
            } else {
                this.gui.removeAttribute('aria-invalid');
                if (overlay?.dirty) {
                    this.gui.setAttribute('aria-description', String(i18n?.inline?.cell_dirty_a11y || 'Modified, unsaved'));
                } else {
                    this.gui.removeAttribute('aria-description');
                }
            }

            if (typeof this.gui.replaceChildren === 'function') {
                this.gui.replaceChildren(...nodes);
            } else {
                while (this.gui.firstChild) {
                    this.gui.removeChild(this.gui.firstChild);
                }
                for (const node of nodes) {
                    this.gui.appendChild(node);
                }
            }

            this.cleanup = rendered.cleanup;
        }

        getGui() {
            return this.gui;
        }

        refresh(params) {
            this.render(params);
            return true;
        }

        destroy() {
            if (typeof this.cleanup === 'function') {
                this.cleanup();
                this.cleanup = null;
            }
        }
    };
}
