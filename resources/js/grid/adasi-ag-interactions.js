/**
 * Workspace interactions for ADASI AG Grid Community:
 * - MMT Master-Detail satellite sync (180ms debounced + AbortController + AdasiServerTabs)
 * - Smart Panel drillback
 * - External `<x-ui.filter-bar>` binding (single search input; never duplicates quickFilter)
 * - Guarded global keyboard shortcuts (`/`, `f`, `r`, `?`) + shortcuts `<dialog>`
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { isSafeGridUrl, setElHidden } from './adasi-ag-dom.js';
import { readExternalFilterBarState } from './adasi-ag-columns.js';

const GRID_SELECTOR = '[data-adasi-ag-grid]';
const MMT_FOCUS_DEBOUNCE_MS = 180;

/**
 * Guard global single-key shortcuts (`/`, `f`, `r`, `?`) against IME composition,
 * modifier chords, open modals/popovers, and editable inputs/comboboxes.
 */
export function shouldIgnoreGridShortcut(event, doc = typeof document !== 'undefined' ? document : null) {
    if (!event || event.defaultPrevented) return true;
    if (event.isComposing || event.keyCode === 229) return true;
    if (event.ctrlKey || event.metaKey || event.altKey) return true;

    const target = event.target;
    const tag = String(target?.tagName || '').toUpperCase();
    if (tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA') {
        return true;
    }
    if (target?.isContentEditable || target?.getAttribute?.('contenteditable') === 'true') {
        return true;
    }
    if (target?.closest?.('input, select, textarea, [contenteditable="true"], [role="combobox"]')) {
        return true;
    }

    if (doc?.querySelector) {
        if (doc.querySelector('dialog[open]')) return true;
        try {
            if (doc.querySelector('[popover]:popover-open')) return true;
        } catch {
            // Older environments without :popover-open selector support.
        }
        if (doc.querySelector('[data-smart-panel]:not(.tw\\:hidden):not([hidden])')) return true;
    }

    return false;
}

export function openSmartPanelForGrid(url, { container, doc, win, triggerEl = null }) {
    if (!isSafeGridUrl(url)) return;
    if (typeof win?.AdasiSmartPanel?.open === 'function') {
        win.AdasiSmartPanel.open(url, triggerEl);
        return;
    }
    if (doc?.createElement) {
        const proxy = doc.createElement('button');
        proxy.type = 'button';
        proxy.hidden = true;
        proxy.setAttribute('data-smart-panel-trigger', 'true');
        proxy.setAttribute('data-smart-panel-url', url);
        container.appendChild(proxy);
        proxy.click();
        proxy.remove();
    }
}

export function createMmtSatelliteLoader({ container, gridId, mmtWorkspaceEl, state, doc, win, onActiveRowChange = null }) {
    return (rowData) => {
        if (!mmtWorkspaceEl || !rowData?.meta?.mmt_url) return;
        const rawUrl = String(rowData.meta.mmt_url).trim();
        if (!isSafeGridUrl(rawUrl) || rawUrl === state.lastMmtUrl) return;

        if (state.mmtTimer) {
            clearTimeout(state.mmtTimer);
            state.mmtTimer = null;
        }

        state.mmtTimer = setTimeout(() => {
            state.mmtTimer = null;
            if (state.destroyed) return;

            state.lastMmtUrl = rawUrl;
            const prevRowId = state.activeMmtRowId;
            state.activeMmtRowId = rowData.id || null;
            if (prevRowId !== state.activeMmtRowId && typeof onActiveRowChange === 'function') {
                onActiveRowChange(state.activeMmtRowId, prevRowId);
            }

            const refBadge = mmtWorkspaceEl.querySelector('[data-mmt-active-ref]');
            const refBar = mmtWorkspaceEl.querySelector('[data-mmt-ref-bar]');
            const refText = String(rowData.meta?.mmt_ref || '').trim();
            if (refBadge) {
                refBadge.textContent = refText;
                setElHidden(refBadge, !refText);
                if (refBar) refBar.hidden = !refText;
            }

            const targetSelector = mmtWorkspaceEl.dataset?.mmtSatelliteTarget;
            const satellitePane = (targetSelector && doc?.querySelector?.(targetSelector))
                || mmtWorkspaceEl.querySelector('[data-mmt-satellite][data-server-tabs-container]');

            if (satellitePane?.id && typeof win?.AdasiServerTabs?.navigate === 'function') {
                let resolved = rawUrl;
                try {
                    const origin = win?.location?.origin || 'http://localhost';
                    const parsed = new URL(rawUrl, origin);
                    const activeTab = satellitePane.querySelector('[data-server-tab][aria-current="page"]')?.dataset?.tabName;
                    if (activeTab && !parsed.searchParams.has('tab')) {
                        parsed.searchParams.set('tab', activeTab);
                    }
                    resolved = parsed.toString();
                } catch {
                    resolved = rawUrl;
                }
                win.AdasiServerTabs.navigate(`#${satellitePane.id}`, resolved, { pushHistory: false });
            }

            const CustomEvt = win?.CustomEvent || (typeof CustomEvent !== 'undefined' ? CustomEvent : null);
            if (CustomEvt) {
                container.dispatchEvent(new CustomEvt('adasi:ag-grid:mmt-select', {
                    bubbles: true,
                    detail: { gridId, row: rowData, url: rawUrl },
                }));
            }
        }, MMT_FOCUS_DEBOUNCE_MS);
    };
}

export function bindExternalFilterBar({ filterBarEl, state, listen, scheduleDebouncedReload, reload }) {
    if (!filterBarEl) return;

    const handleExternalFilterChange = () => {
        const next = readExternalFilterBarState(filterBarEl);
        state.search = next.search;
        state.extraParams = next.extraParams;
        scheduleDebouncedReload();
    };

    listen(filterBarEl, 'input', (e) => {
        const tag = String(e.target?.tagName || '').toUpperCase();
        if (tag === 'INPUT' || tag === 'TEXTAREA') {
            handleExternalFilterChange();
        }
    });

    listen(filterBarEl, 'search', () => handleExternalFilterChange());
    listen(filterBarEl, 'change', () => handleExternalFilterChange());

    listen(filterBarEl, 'submit', (e) => {
        e.preventDefault();
        const next = readExternalFilterBarState(filterBarEl);
        state.search = next.search;
        state.extraParams = next.extraParams;
        if (state.qbeTimer) {
            clearTimeout(state.qbeTimer);
            state.qbeTimer = null;
        }
        void reload({ resetPage: true });
    });

    const extResetBtn = filterBarEl.querySelector('[data-filter-bar-reset]');
    listen(extResetBtn, 'click', () => {
        setTimeout(() => {
            const next = readExternalFilterBarState(filterBarEl);
            state.search = next.search;
            state.extraParams = next.extraParams;
            void reload({ resetPage: true });
        }, 0);
    });
}

export function resetExternalFilterBarFields(filterBarEl, win) {
    if (!filterBarEl) return;
    win?.AdasiFilterBar?.reset?.(filterBarEl);
    filterBarEl.querySelectorAll('input, select, textarea').forEach((el) => {
        const type = String(el.getAttribute?.('type') || '').toLowerCase();
        if (type === 'button' || type === 'submit' || type === 'reset' || type === 'file' || el.getAttribute?.('name') === '_token') {
            return;
        }
        if (type === 'checkbox' || type === 'radio') {
            el.checked = false;
        } else {
            el.value = '';
        }
        if (String(el.tagName || '').toUpperCase() === 'SELECT') {
            win?.AdasiSelect?.sync?.(el);
        }
    });
}

/**
 * Preserve active QBE chips whenever an external `<x-ui.filter-bar>` re-renders shared `[data-filter-bar-chips]`.
 */
export function observeExternalFilterChips({ externalChipsEl, state, win, isSyncing, onResync }) {
    if (!externalChipsEl) return () => {};
    const ObserverCtor = win?.MutationObserver || (typeof MutationObserver !== 'undefined' ? MutationObserver : null);
    if (typeof ObserverCtor !== 'function') return () => {};

    const observer = new ObserverCtor(() => {
        if (isSyncing() || state.destroyed) return;
        if (Object.keys(state.filters).length === 0) return;
        const missingQbe = !externalChipsEl.querySelector?.('[data-ag-qbe-chip]');
        const hiddenWithQbe = externalChipsEl.hidden || externalChipsEl.classList?.contains?.('tw:hidden');
        if (missingQbe || hiddenWithQbe) {
            onResync();
        }
    });
    observer.observe(externalChipsEl, {
        childList: true,
        attributes: true,
        attributeFilter: ['class', 'hidden'],
    });
    return () => observer.disconnect();
}

export function createShortcutsDialogController(shortcutsDialogEl, win) {
    return {
        open() {
            if (!shortcutsDialogEl) return;
            if (typeof win?.AdasiModal?.show === 'function') {
                win.AdasiModal.show(shortcutsDialogEl);
            } else if (typeof shortcutsDialogEl.showModal === 'function') {
                if (!shortcutsDialogEl.open) shortcutsDialogEl.showModal();
            } else {
                shortcutsDialogEl.setAttribute('open', '');
            }
        },
        close() {
            if (!shortcutsDialogEl) return;
            if (typeof win?.AdasiModal?.hide === 'function') {
                win.AdasiModal.hide(shortcutsDialogEl);
            } else if (typeof shortcutsDialogEl.close === 'function' && shortcutsDialogEl.open) {
                shortcutsDialogEl.close();
            } else {
                shortcutsDialogEl.removeAttribute('open');
            }
        },
    };
}

export function bindGlobalGridShortcuts({
    doc,
    container,
    gridId,
    state,
    qbeEnabled,
    filterBarEl,
    shortcutsDialogEl,
    shortcutsDialog,
    getPrimaryGridId,
    listen,
    toggleQbe,
    reload,
}) {
    if (!doc) return;

    listen(doc, 'keydown', (event) => {
        if (state.destroyed) return;

        const focusedGrid = event.target?.closest?.(GRID_SELECTOR);
        if (focusedGrid && focusedGrid !== container) return;
        if (!focusedGrid && getPrimaryGridId() !== gridId) return;

        if (event.key === '?' && shortcutsDialogEl?.open) {
            event.preventDefault();
            shortcutsDialog.close();
            return;
        }

        if (shouldIgnoreGridShortcut(event, doc)) return;

        if (event.key === '/') {
            const searchInput = filterBarEl?.querySelector?.('input[type="search"], input[name="search"], input[name="q"]')
                || doc.querySelector('[data-adasi-filter-bar] input[type="search"], [data-adasi-filter-bar] input[name="search"]');
            if (searchInput && typeof searchInput.focus === 'function') {
                event.preventDefault();
                searchInput.focus();
            }
        } else if (event.key === 'f' && qbeEnabled) {
            event.preventDefault();
            toggleQbe();
        } else if (event.key === 'r') {
            event.preventDefault();
            void reload({ resetPage: false });
        } else if (event.key === '?') {
            event.preventDefault();
            shortcutsDialog.open();
        }
    });
}
