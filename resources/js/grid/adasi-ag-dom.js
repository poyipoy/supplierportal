/**
 * Shared pure DOM, URL security, focus, and template helpers for ADASI AG Grid.
 *
 * Leaf module (zero internal grid imports) to keep the module graph strictly acyclic.
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

const VALID_ICON_NAME_RE = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
const UNSAFE_URL_CHARS_RE = /[\u0000-\u001F\u007F]|\p{Cc}|\p{Cf}|\s/u;

const FOCUSABLE_SELECTOR = [
    'a[href]',
    'button:not([disabled])',
    'input:not([disabled]):not([type="hidden"])',
    'select:not([disabled])',
    'textarea:not([disabled])',
    '[tabindex]:not([tabindex="-1"])',
].join(', ');

/**
 * Interpolate `:placeholder` tokens safely into a plain-text string.
 */
export function formatTemplate(template, replacements = {}) {
    let output = String(template || '');
    for (const [key, value] of Object.entries(replacements)) {
        output = output.replace(new RegExp(`:${key}\\b`, 'g'), String(value ?? ''));
    }
    return output;
}

/**
 * Safely parse JSON content from a `<script type="application/json">` element.
 */
export function parseJsonScript(el) {
    if (!el || typeof el.textContent !== 'string') return null;
    const raw = el.textContent.trim();
    if (!raw) return null;
    try {
        return JSON.parse(raw);
    } catch {
        return null;
    }
}

/**
 * Toggle visibility consistently across HTML `hidden` attribute and Tailwind `tw:hidden`.
 */
export function setElHidden(el, hidden) {
    if (!el) return;
    el.hidden = Boolean(hidden);
    el.classList?.toggle?.('tw:hidden', Boolean(hidden));
}

/**
 * Show the grid footer only when it carries active interactive controls
 * (multi-page pagination, local truncation notice, checked-row selection,
 * or inline-edit status). Passive record/filtered counts stay hidden.
 */
export function syncGridFooterVisibility(footerEl) {
    if (!footerEl) return;
    const hasPager = Boolean(footerEl._adasiHasPagerContent);
    const contentHost = footerEl.querySelector?.('[data-adasi-grid-footer-content]');
    if (contentHost && contentHost !== footerEl) {
        setElHidden(contentHost, !hasPager);
    }
    const selEl = footerEl.querySelector?.('[data-adasi-grid-status-selection]');
    const inlineEl = footerEl.querySelector?.('[data-adasi-grid-inline-status]');
    const hasSelection = Boolean(selEl && !selEl.hidden && !selEl.classList?.contains?.('tw:hidden'));
    const hasInline = Boolean(inlineEl && !inlineEl.hidden && !inlineEl.classList?.contains?.('tw:hidden'));
    setElHidden(footerEl, !(hasPager || hasSelection || hasInline));
}

/**
 * Client-side defense-in-depth URL validator mirroring `App\Support\Grid\GridUrl::isSafe()`.
 *
 * Allows only:
 * - safe root-relative paths starting with a single `/` (never `//`, never `\`, never control/whitespace)
 * - explicit `http://` or `https://` URLs with a valid hostname and no embedded credentials.
 *
 * Strictly rejects `javascript:`, `data:`, `vbscript:`, protocol-relative `//evil.com`,
 * control-character obfuscation, and embedded userinfo.
 */
export function isSafeGridUrl(url) {
    if (typeof url !== 'string') return false;
    const trimmed = url.trim();
    if (!trimmed) return false;

    if (UNSAFE_URL_CHARS_RE.test(trimmed) || trimmed.includes('\\')) {
        return false;
    }

    if (trimmed.startsWith('/')) {
        return !trimmed.startsWith('//');
    }

    if (!/^https?:\/\//i.test(trimmed)) {
        return false;
    }

    let parsed;
    try {
        parsed = new URL(trimmed);
    } catch {
        return false;
    }

    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
        return false;
    }

    if (!parsed.hostname) {
        return false;
    }

    if (parsed.username !== '' || parsed.password !== '') {
        return false;
    }

    if (parsed.port) {
        const portNum = Number(parsed.port);
        if (!Number.isInteger(portNum) || portNum < 1 || portNum > 65535) {
            return false;
        }
    }

    return true;
}

/**
 * Determine whether a validated grid URL targets the same origin as `win`
 * (or is a safe root-relative path `/...` without protocol-relative `//`).
 */
export function isSameOriginGridUrl(url, win = (typeof window !== 'undefined' ? window : null)) {
    if (!isSafeGridUrl(url)) return false;
    const trimmed = url.trim();
    if (trimmed.startsWith('/')) {
        return !trimmed.startsWith('//');
    }

    let currentOrigin = '';
    try {
        if (typeof win?.location?.origin === 'string' && win.location.origin !== '' && win.location.origin !== 'null') {
            currentOrigin = win.location.origin;
        } else if (typeof win?.location?.href === 'string' && win.location.href !== '') {
            currentOrigin = new URL(win.location.href).origin;
        }
    } catch {
        return false;
    }

    if (!currentOrigin || currentOrigin === 'null') {
        return false;
    }

    try {
        return new URL(trimmed).origin === currentOrigin;
    } catch {
        return false;
    }
}

/**
 * Normalize a safe same-origin grid URL to a root-relative path (`pathname + search + hash`),
 * or return `null` when it is unsafe or points to another origin.
 */
export function toSameOriginGridPath(url, win = (typeof window !== 'undefined' ? window : null)) {
    if (!isSameOriginGridUrl(url, win)) return null;
    const trimmed = url.trim();
    if (trimmed.startsWith('/')) return trimmed;
    try {
        const parsed = new URL(trimmed);
        return `${parsed.pathname}${parsed.search}${parsed.hash}`;
    } catch {
        return null;
    }
}

/**
 * Safely clone a server-rendered Lucide icon `<template data-adasi-grid-icon="...">` without innerHTML.
 */
export function cloneGridIcon(hostEl, iconName, doc = typeof document !== 'undefined' ? document : null) {
    const safeName = typeof iconName === 'string' ? iconName.trim().toLowerCase() : '';
    if (!safeName || !VALID_ICON_NAME_RE.test(safeName)) {
        return null;
    }

    const selector = `template[data-adasi-grid-icon="${safeName}"]`;
    const tpl = hostEl?.querySelector?.(selector) || doc?.querySelector?.(selector);
    const svg = tpl?.content?.firstElementChild;
    if (svg && typeof svg.cloneNode === 'function') {
        const clone = svg.cloneNode(true);
        clone.setAttribute?.('aria-hidden', 'true');
        return clone;
    }

    return null;
}

/**
 * Sync paired `.ui-filter-icon-on` / `.ui-filter-icon-off` elements inside a Filter Row toggle.
 */
export function syncFilterToggleIcons(el, isOpen) {
    if (!el) return;
    const onIcon = el.querySelector?.('.ui-filter-icon-on');
    const offIcon = el.querySelector?.('.ui-filter-icon-off');
    if (onIcon) setElHidden(onIcon, !isOpen);
    if (offIcon) setElHidden(offIcon, Boolean(isOpen));
}

function isElementVisibleForFocus(el) {
    if (!el || typeof el.focus !== 'function') return false;
    if (el.hidden || el.disabled) return false;
    if (el.closest?.('[hidden], [inert], dialog:not([open])')) return false;
    const popoverAncestor = el.closest?.('[popover]');
    if (popoverAncestor) {
        try {
            if (!popoverAncestor.matches(':popover-open')) return false;
        } catch {
            return false;
        }
    }
    if (typeof el.getClientRects === 'function' && el.getClientRects().length === 0) {
        return false;
    }
    return true;
}

/**
 * Find visible focusable controls inside a single AG Grid cell (excluding closed popovers).
 */
export function getFocusableControlsInCell(cellEl) {
    if (!cellEl || typeof cellEl.querySelectorAll !== 'function') return [];
    return [...cellEl.querySelectorAll(FOCUSABLE_SELECTOR)].filter((el) => isElementVisibleForFocus(el));
}

/**
 * Locate the nearest visible focusable element immediately before or after the grid viewport
 * so `Tab` / `Shift+Tab` exits the grid cleanly in one keypress without trapping across rows.
 */
export function findFocusableOutsideViewport(viewportEl, direction = 'after', doc = viewportEl?.ownerDocument) {
    if (!viewportEl || !doc || typeof doc.querySelectorAll !== 'function') return null;

    const NodeConst = doc.defaultView?.Node || (typeof Node !== 'undefined' ? Node : null);
    const FOLLOWING = NodeConst?.DOCUMENT_POSITION_FOLLOWING ?? 4;
    const PRECEDING = NodeConst?.DOCUMENT_POSITION_PRECEDING ?? 2;

    const candidates = [...doc.querySelectorAll(FOCUSABLE_SELECTOR)].filter((el) => {
        if (viewportEl.contains?.(el)) return false;
        return isElementVisibleForFocus(el);
    });

    if (direction === 'before') {
        const before = candidates.filter((el) => (viewportEl.compareDocumentPosition(el) & PRECEDING) !== 0);
        return before.length > 0 ? before[before.length - 1] : null;
    }

    const after = candidates.filter((el) => (viewportEl.compareDocumentPosition(el) & FOLLOWING) !== 0);
    return after.length > 0 ? after[0] : null;
}

const DEFAULT_GRID_HEIGHT = 'clamp(22rem, 62dvh, 46rem)';
const SAFE_CSS_LENGTH_RE = /^[0-9a-zA-Z.%(),+\-/*\s]+$/;

/**
 * Apply a custom grid height via CSSOM (strict-CSP safe; avoids inline `style="..."` attributes in Blade).
 */
export function applyViewportHeight(viewportEl, height) {
    if (!viewportEl?.style?.setProperty || typeof height !== 'string') return;
    const trimmed = height.trim();
    if (!trimmed || trimmed === 'auto' || trimmed === DEFAULT_GRID_HEIGHT || !SAFE_CSS_LENGTH_RE.test(trimmed)) {
        return;
    }
    viewportEl.style.setProperty('--ui-ag-grid-height', trimmed);
}

/**
 * Create the pure-DOM UI state controller (loading, error, empty, bulk bar, live announcements)
 * for an ADASI AG Grid container.
 */
export function createGridUiController({
    container,
    viewportEl,
    liveRegionEl,
    progressEl,
    errorEl,
    errorMsgEl,
    emptyEl,
    emptyTitleEl,
    emptyDescEl,
    clearFiltersBtnEl,
    refreshBtnEl,
    bulkBarEl,
    bulkCountEl,
    config,
    mode = 'paginated',
    state,
    i18n,
    win,
    getGridApi,
}) {
    const announce = (message) => {
        if (!liveRegionEl || !message) return;
        liveRegionEl.textContent = '';
        const text = String(message);
        const schedule = typeof win?.requestAnimationFrame === 'function'
            ? win.requestAnimationFrame.bind(win)
            : (fn) => fn();
        schedule(() => {
            if (!state.destroyed && liveRegionEl) {
                liveRegionEl.textContent = text;
            }
        });
    };

    const isBlank = (value) => (Array.isArray(value) ? value.length === 0 : String(value ?? '').trim() === '');

    const preservedExtraNames = () => {
        const names = new Set();
        const doc = container?.ownerDocument || win?.document;
        const scopeHost = config?.filterBarSelector
            ? doc?.querySelector?.(config.filterBarSelector)
            : container?.querySelector?.('[data-adasi-grid-find]');
        scopeHost?.querySelectorAll?.('[data-filter-bar-preserve="true"]')?.forEach((input) => {
            const name = String(input.getAttribute?.('name') || '').replace(/\[\]$/, '');
            if (name) names.add(name);
        });
        return names;
    };

    const hasActiveFiltering = () => {
        if (state.search || Object.keys(state.filters).length > 0) return true;
        const extra = state.extraParams || {};
        const extraKeys = Object.keys(extra);
        if (extraKeys.length === 0) return false;
        const preserved = preservedExtraNames();
        return extraKeys.some((key) => !preserved.has(key) && !isBlank(extra[key]));
    };

    const setLoadingState = (isLoading) => {
        state.loading = Boolean(isLoading);
        container.setAttribute('aria-busy', state.loading ? 'true' : 'false');
        container.classList?.toggle?.('is-loading', state.loading);
        setElHidden(progressEl, !state.loading);
        if (refreshBtnEl) {
            refreshBtnEl.disabled = state.loading;
        }
    };

    const showErrorState = (message) => {
        setElHidden(emptyEl, true);
        if (errorMsgEl) {
            errorMsgEl.textContent = String(message || i18n?.states?.error_message || 'Unable to load table data.');
        }
        setElHidden(errorEl, false);
    };

    const clearErrorState = () => setElHidden(errorEl, true);

    // While the QBE filter row is open the header must stay on screen: hiding the viewport on an
    // empty result would remove the very filter inputs the user needs to correct the query.
    // The viewport collapses to the measured header height (+ horizontal scrollbar) instead.
    const collapseViewportToHeader = () => {
        if (!viewportEl) return;
        const header = viewportEl.querySelector?.('.ag-header');
        const hScroll = viewportEl.querySelector?.('.ag-body-horizontal-scroll');
        const headerHeight = Number(header?.offsetHeight) || 0;
        if (headerHeight > 0) {
            const scrollHeight = Number(hScroll?.offsetHeight) || 0;
            viewportEl.style?.setProperty?.('--ui-ag-grid-empty-height', `${headerHeight + scrollHeight + 2}px`);
        }
    };

    const syncEmptyState = (isEmpty) => {
        if (!emptyEl) return;
        state.isEmpty = Boolean(isEmpty);
        if (!isEmpty) {
            if (container?.dataset) delete container.dataset.gridEmpty;
            setElHidden(emptyEl, true);
            setElHidden(viewportEl, false);
            return;
        }
        const filtered = hasActiveFiltering();
        if (emptyTitleEl) {
            emptyTitleEl.textContent = filtered
                ? ((mode === 'local' ? i18n?.local?.no_match : null) || i18n?.states?.empty_filtered_title || 'No matching records')
                : (config.emptyTitle || i18n?.states?.empty_title || 'No records yet');
        }
        if (emptyDescEl) {
            emptyDescEl.textContent = filtered
                ? (i18n?.states?.empty_filtered_description || 'Try adjusting or clearing your active filters.')
                : (config.emptyDescription || i18n?.states?.empty_description || 'This list is empty and no filter is active.');
        }
        setElHidden(clearFiltersBtnEl, !filtered);
        setElHidden(emptyEl, false);
        const keepEmptyHeader = Boolean(
            state.qbeVisible
            || state.hasCornerFilter
            || viewportEl?.classList?.contains?.('ui-ag-grid__viewport--corner-filter')
        );
        if (keepEmptyHeader) {
            if (container?.dataset) container.dataset.gridEmpty = 'true';
            setElHidden(viewportEl, false);
            collapseViewportToHeader();
            const schedule = typeof win?.requestAnimationFrame === 'function' ? win.requestAnimationFrame.bind(win) : null;
            schedule?.(() => { if (!state.destroyed && state.isEmpty) collapseViewportToHeader(); });
        } else {
            if (container?.dataset) delete container.dataset.gridEmpty;
            setElHidden(viewportEl, true);
        }
    };

    const syncBulkBar = () => {
        const gridApi = getGridApi?.();
        if (!bulkBarEl || !gridApi) return;
        const selected = typeof gridApi.getSelectedRows === 'function' ? gridApi.getSelectedRows() : [];
        if (selected.length === 0) {
            setElHidden(bulkBarEl, true);
            return;
        }
        if (bulkCountEl) {
            bulkCountEl.textContent = formatTemplate(i18n?.selection?.selected_count || ':count selected', { count: selected.length });
        }
        setElHidden(bulkBarEl, false);
    };

    return {
        announce,
        setLoadingState,
        showErrorState,
        clearErrorState,
        syncEmptyState,
        syncBulkBar,
    };
}

/**
 * Query declarative DOM slots inside an `[data-adasi-ag-grid]` host once during bootstrap.
 */
export function queryGridContainerRefs(container, config = {}, doc = null) {
    const q = (sel) => container.querySelector(sel);
    const localQbeChipsEl = q('[data-adasi-grid-qbe-chips]');
    const filterBarEl = config.filterBarSelector ? doc?.querySelector?.(config.filterBarSelector) : q('[data-adasi-grid-find]');
    const externalChipsEl = config.filterChipsSelector
        ? doc?.querySelector?.(config.filterChipsSelector)
        : filterBarEl?.querySelector?.('[data-filter-bar-chips]') || null;

    return {
        viewportEl: q('[data-adasi-ag-grid-viewport]'),
        footerEl: q('[data-adasi-grid-footer]'),
        liveRegionEl: q('[data-adasi-grid-live]'),
        progressEl: q('[data-adasi-grid-progress]'),
        errorEl: q('[data-adasi-grid-error]'),
        errorMsgEl: q('[data-adasi-grid-error-message]'),
        retryBtnEl: q('[data-adasi-grid-retry]'),
        emptyEl: q('[data-adasi-grid-empty]'),
        emptyTitleEl: q('[data-adasi-grid-empty-title]'),
        emptyDescEl: q('[data-adasi-grid-empty-description]'),
        clearFiltersBtnEl: q('[data-adasi-grid-clear-filters]'),
        qbeToggleBtnEl: q('[data-adasi-grid-qbe-toggle]'),
        refreshBtnEl: q('[data-adasi-grid-refresh]'),
        shortcutsBtnEl: q('[data-adasi-grid-shortcuts-trigger]'),
        shortcutsDialogEl: q('[data-adasi-grid-shortcuts-dialog]'),
        bulkBarEl: q('[data-adasi-grid-bulk-bar]'),
        bulkCountEl: q('[data-adasi-grid-bulk-count]'),
        bulkTotalEl: q('[data-adasi-grid-bulk-total]'),
        bulkClearBtnEl: q('[data-adasi-grid-bulk-clear]'),
        statusSelectionEl: q('[data-adasi-grid-status-selection]'),
        filterBarEl,
        externalChipsEl,
        chipsHostEl: externalChipsEl || localQbeChipsEl,
        mmtWorkspaceEl: config.mmtWorkspaceSelector
            ? doc?.querySelector?.(config.mmtWorkspaceSelector)
            : container.closest?.('[data-mmt-workspace]') || null,
    };
}
