/**
 * Infor LN-style command bar behaviour for ADASI AG Grid: record navigation (First / Previous /
 * Next / Last), Bookmark and Favorite (bridged to the parent workspace shell), Enter = open the
 * focused record, and the action map behind the Infor keyboard shortcuts.
 *
 * Single-key shortcuts can be switched off per user (WCAG 2.1.4 Character Key Shortcuts); the
 * preference lives in localStorage and is toggled from the grid help dialog.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

const SINGLE_KEY_STORAGE_KEY = 'adasi:grid:single-key-shortcuts';
const NAV_SELECTOR = '[data-adasi-grid-nav]';
const COMMAND_FOCUS_SELECTOR = '[data-adasi-grid-commands] :is(a, button):not([hidden]):not([aria-disabled="true"]):not([disabled])';

export function areSingleKeyShortcutsEnabled(win) {
    try {
        return win?.localStorage?.getItem?.(SINGLE_KEY_STORAGE_KEY) !== 'off';
    } catch {
        return true;
    }
}

export function setSingleKeyShortcutsEnabled(win, enabled) {
    try {
        if (enabled) win?.localStorage?.removeItem?.(SINGLE_KEY_STORAGE_KEY);
        else win?.localStorage?.setItem?.(SINGLE_KEY_STORAGE_KEY, 'off');
    } catch {
        // Storage can be unavailable (private mode); the toggle then lasts for this page only.
    }
}

/** The workspace shell lives in the parent window when this page is an embedded tab. */
export function resolveWorkspaceShell(win) {
    try {
        const parentWin = win?.parent;
        if (!parentWin || parentWin === win) return null;
        const shell = parentWin.AdasiWorkspaceShell;
        return shell && typeof shell.getFrameShortcutState === 'function' ? shell : null;
    } catch {
        return null; // cross-origin parent
    }
}

function safeFocus(el) {
    if (!el || typeof el.focus !== 'function') return false;
    try {
        el.focus({ preventScroll: false });
    } catch {
        el.focus();
    }
    return true;
}

function clickEnabled(el) {
    if (!el || el.hidden || el.disabled || el.getAttribute?.('aria-disabled') === 'true') return false;
    el.click?.();
    return true;
}

/**
 * Record navigation that works in every grid mode:
 * - records: server windows (First / Previous set / Next set / Last, j/k per record);
 * - paginated: server pages, j/k crossing a page edge loads the neighbouring page;
 * - infinite (legacy): scrolls the loaded block cache.
 */
export function createGridNavigator({ mode, state, transport, records = null, getGridApi, announce = () => {}, i18n = {} }) {
    const api = () => getGridApi?.();

    const focusRow = (rowIndex, column = null) => {
        const gridApi = api();
        const count = Number(gridApi?.getDisplayedRowCount?.()) || 0;
        const col = column || gridApi?.getAllDisplayedColumns?.()?.[0];
        if (!gridApi || count === 0 || !col) return;
        const idx = Math.min(count - 1, Math.max(0, rowIndex));
        gridApi.ensureIndexVisible?.(idx);
        gridApi.setFocusedCell?.(idx, col);
    };

    const goToPage = async (page, focusEdge = null, column = null) => {
        const target = Math.min(Math.max(1, state.lastPage || 1), Math.max(1, page));
        if (target === state.page) return false;
        state.page = target;
        await transport.fetchPaginatedPage({ announcePage: true });
        if (focusEdge) focusRow(focusEdge === 'last' ? Number.MAX_SAFE_INTEGER : 0, column);
        return true;
    };

    const scrollInfinite = (dir) => {
        const gridApi = api();
        if (!gridApi) return false;
        const firstIdx = Number(gridApi.getFirstDisplayedRowIndex?.()) || 0;
        const lastIdx = Number(gridApi.getLastDisplayedRowIndex?.()) || 0;
        const span = Math.max(1, lastIdx - firstIdx);
        const total = Math.max(0, Number(state.total) || 0);
        let target = 0;
        if (dir === 'last') target = Math.max(0, total - 1);
        else if (dir === 'next') target = Math.min(Math.max(0, total - 1), lastIdx + span);
        else if (dir === 'previous') target = Math.max(0, firstIdx - span);
        gridApi.ensureIndexVisible?.(target, dir === 'next' || dir === 'last' ? 'bottom' : 'top');
        return true;
    };

    const canGo = (kind) => {
        if (mode === 'records') return records ? records.canGo(kind === 'first' || kind === 'previous' ? -1 : 1) : false;
        if (mode === 'paginated') {
            return kind === 'first' || kind === 'previous' ? state.page > 1 : state.page < (state.lastPage || 1);
        }
        return Number(state.total) > 0;
    };

    const go = (kind) => {
        if (!canGo(kind)) return false;
        const opts = { announceWindow: true };
        if (mode === 'records' && records) {
            if (kind === 'first') return records.first(opts);
            if (kind === 'last') return records.last(opts);
            return records.page(kind === 'previous' ? -1 : 1, opts);
        }
        if (mode === 'paginated') {
            const target = kind === 'first' ? 1 : kind === 'last' ? state.lastPage : state.page + (kind === 'previous' ? -1 : 1);
            void goToPage(target);
            return true;
        }
        return scrollInfinite(kind);
    };

    const moveRecord = (delta) => {
        if (mode === 'records' && records) {
            records.moveRecord(delta);
            return;
        }
        const gridApi = api();
        const focused = gridApi?.getFocusedCell?.();
        if (!focused || focused.rowPinned) {
            focusRow(0);
            return;
        }
        const count = Number(gridApi.getDisplayedRowCount?.()) || 0;
        const next = focused.rowIndex + delta;
        if (next >= 0 && next < count) {
            focusRow(next, focused.column);
            return;
        }
        if (mode === 'paginated') {
            void goToPage(state.page + delta, delta > 0 ? 'first' : 'last', focused.column).then((moved) => {
                if (!moved) announce(i18n?.records?.no_more_records || 'No more records');
            });
        }
    };

    return Object.freeze({ go, canGo, moveRecord, focusRow });
}

export function createGridToolbar({
    container, viewportEl, doc, win, i18n = {}, mode, state, transport, records = null,
    getGridApi, setQbeVisible = () => {}, toggleQbe = () => {}, reload = () => {}, shortcutsDialog = null,
    announce = () => {}, listen,
}) {
    const t = i18n?.toolbar || {};
    const navigator = createGridNavigator({ mode, state, transport, records, getGridApi, announce, i18n });
    const navButtons = Array.from(container.querySelectorAll?.(NAV_SELECTOR) || []);
    const navGroup = container.querySelector?.('[data-command-group="navigate"]') || null;

    // ---- Record navigation buttons -----------------------------------------------------------
    const syncNav = () => {
        if (navGroup) navGroup.hidden = !(Number(state.total) > 0) || state.isEmpty === true;
        for (const btn of navButtons) {
            btn.setAttribute('aria-disabled', navigator.canGo(btn.dataset.adasiGridNav) ? 'false' : 'true');
        }
    };
    for (const btn of navButtons) {
        listen(btn, 'click', (event) => {
            event.preventDefault();
            if (btn.getAttribute('aria-disabled') === 'true') return;
            navigator.go(btn.dataset.adasiGridNav);
            syncNav();
        });
    }
    listen(container, 'adasi:ag-grid:loaded', syncNav);
    listen(container, 'adasi:ag-grid:records-sync', syncNav);
    syncNav();

    // ---- Bookmark / Favorite through the workspace shell -------------------------------------
    const personalGroup = container.querySelector?.('[data-command-group="personal"]') || null;
    const bookmarkBtn = container.querySelector?.('[data-adasi-grid-bookmark]') || null;
    const favoriteBtn = container.querySelector?.('[data-adasi-grid-favorite]') || null;
    const shell = resolveWorkspaceShell(win);
    const syncPersonal = () => {
        const shortcutState = shell ? shell.getFrameShortcutState(win) : null;
        if (bookmarkBtn) {
            bookmarkBtn.hidden = !shortcutState?.canBookmark;
            bookmarkBtn.setAttribute('aria-pressed', shortcutState?.bookmarked ? 'true' : 'false');
        }
        if (favoriteBtn) {
            favoriteBtn.hidden = !shortcutState?.canFavorite;
            favoriteBtn.setAttribute('aria-pressed', shortcutState?.favorite ? 'true' : 'false');
        }
        if (personalGroup) personalGroup.hidden = !(shortcutState?.canBookmark || shortcutState?.canFavorite);
    };
    const toggleBookmark = () => {
        if (!shell || !bookmarkBtn || bookmarkBtn.hidden) return false;
        const added = shell.toggleFrameBookmark(win);
        if (added === null || added === undefined) return false;
        syncPersonal();
        announce(added ? (t.bookmark_added || 'Bookmark added') : (t.bookmark_removed || 'Bookmark removed'));
        return true;
    };
    const toggleFavorite = () => {
        if (!shell || !favoriteBtn || favoriteBtn.hidden) return false;
        const added = shell.toggleFrameFavorite(win);
        if (added === null || added === undefined) return false;
        syncPersonal();
        announce(added ? (t.favorite_added || 'Added to Favorites') : (t.favorite_removed || 'Removed from Favorites'));
        return true;
    };
    listen(bookmarkBtn, 'click', () => toggleBookmark());
    listen(favoriteBtn, 'click', () => toggleFavorite());
    // The tab context menu can change the same entries; re-read before the user looks at them.
    listen(personalGroup, 'pointerenter', syncPersonal);
    listen(personalGroup, 'focusin', syncPersonal);
    listen(win, 'focus', syncPersonal);
    syncPersonal();

    // ---- Enter opens the focused record (Infor "Open") --------------------------------------
    listen(viewportEl, 'keydown', (event) => {
        if (event.key !== 'Enter' || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
        const cell = event.target;
        if (!cell?.classList?.contains?.('ag-cell')) return; // a control inside the cell handles its own Enter
        const rowIndex = String(cell.closest?.('.ag-row')?.getAttribute?.('row-index') ?? '');
        if (!/^\d+$/.test(rowIndex) || cell.closest?.('.ag-row-pinned')) return;
        // The Actions column may sit in a pinned container: every part of the row shares row-index.
        const rowEls = viewportEl.querySelectorAll?.(`.ag-row[row-index="${rowIndex}"]`) || [];
        let primary = null;
        let fallback = null;
        for (const rowEl of rowEls) {
            primary = primary || rowEl.querySelector?.('a.ui-data-action--primary, button.ui-data-action--primary:not([disabled])');
            fallback = fallback || rowEl.querySelector?.('a.ui-data-action[data-ag-action-key]');
        }
        const target = primary || fallback;
        if (target) {
            event.preventDefault();
            target.click();
        }
    });

    // ---- Single-key shortcut switch in the help dialog (WCAG 2.1.4) -------------------------
    const shortcutSwitch = container.querySelector?.('[data-adasi-grid-shortcuts-enabled]') || null;
    const syncSwitch = () => {
        if (shortcutSwitch) shortcutSwitch.checked = areSingleKeyShortcutsEnabled(win);
    };
    listen(shortcutSwitch, 'change', () => {
        setSingleKeyShortcutsEnabled(win, Boolean(shortcutSwitch.checked));
        announce(shortcutSwitch.checked ? (t.shortcuts_on || 'Single-key shortcuts on') : (t.shortcuts_off || 'Single-key shortcuts off'));
    });
    listen(container, 'adasi:modal-show', syncSwitch);
    syncSwitch();

    // ---- Actions behind the keyboard shortcuts ----------------------------------------------
    const focusFilterRow = () => {
        // Infor "/" lands in the first filter cell ready to type: its value input, not the operator
        // button that the QBE indicators move in front of it; cells without an input fall back to it.
        const focusFirst = () => {
            const cell = viewportEl?.querySelector?.('.ag-floating-filter:has(:is(input:not([type="hidden"]), button, [tabindex="0"]):not([disabled]))')
                || viewportEl?.querySelector?.('.ag-floating-filter');
            const valueArea = ':is(.ag-floating-filter-input, .ag-floating-filter-full-body, .ag-floating-filter-body)';
            return safeFocus(cell?.querySelector?.(`${valueArea} input:not([type="hidden"]):not([disabled])`)
                || cell?.querySelector?.(`${valueArea} :is(button, [tabindex="0"]):not([disabled])`)
                || cell?.querySelector?.(':is(input:not([type="hidden"]), button, [tabindex="0"]):not([disabled])'));
        };
        if (state.qbeVisible) return focusFirst();
        setQbeVisible(true);
        const later = () => focusFirst();
        if (typeof win?.requestAnimationFrame === 'function') win.requestAnimationFrame(() => setTimeout(later, 0));
        else setTimeout(later, 0);
        return true;
    };
    const openFind = () => {
        if (container.querySelector?.('[data-adasi-grid-find-toggle]')) {
            const Evt = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
            if (Evt) container.dispatchEvent?.(new Evt('adasi:grid:open-find'));
            return true;
        }
        return false;
    };
    const actions = Object.freeze({
        refresh: () => void reload({ resetPage: false }),
        create: () => clickEnabled(container.querySelector?.('[data-adasi-grid-create]')),
        find: () => openFind(),
        toggleFilterRow: () => toggleQbe(),
        focusFilterRow,
        print: () => clickEnabled(container.querySelector?.('[data-export-menu-for] [data-ui-dropdown-trigger]')),
        bookmark: () => toggleBookmark(),
        favorite: () => toggleFavorite(),
        nextRecord: () => navigator.moveRecord(1),
        previousRecord: () => navigator.moveRecord(-1),
        firstSet: () => navigator.go('first'),
        previousSet: () => navigator.go('previous'),
        nextSet: () => navigator.go('next'),
        lastSet: () => navigator.go('last'),
        focusToolbar: () => safeFocus(container.querySelector?.(COMMAND_FOCUS_SELECTOR)),
        openHelp: () => shortcutsDialog?.open?.(),
    });

    return Object.freeze({ actions, navigator, syncNav, syncPersonal });
}
