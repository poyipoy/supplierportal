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
const STANDALONE_BOOKMARKS_KEY = 'adasi:grid:standalone-bookmarks';
const STANDALONE_FAVORITES_KEY = 'adasi:grid:standalone-favorites';
const NAV_SELECTOR = '[data-adasi-grid-nav]';
const COMMAND_FOCUS_SELECTOR = '[data-adasi-grid-commands] :is(a, button):not([hidden]):not([aria-disabled="true"]):not([disabled])';
const SKIP_CSV_COL_IDS = new Set(['ag-Grid-SelectionColumn', '__drill', 'actions']);

function readStandaloneSet(win, key) {
    try {
        const raw = win?.localStorage?.getItem?.(key);
        const parsed = raw ? JSON.parse(raw) : [];
        return new Set(Array.isArray(parsed) ? parsed.filter((v) => typeof v === 'string') : []);
    } catch {
        return new Set();
    }
}

function writeStandaloneSet(win, key, set) {
    try {
        win?.localStorage?.setItem?.(key, JSON.stringify([...set].slice(0, 120)));
    } catch {
        // Ignore restricted storage contexts.
    }
}

function currentPageKey(win) {
    const loc = win?.location;
    if (!loc) return '';
    return `${loc.pathname || '/'}${loc.search || ''}`;
}

function escapeCsvCell(value) {
    const raw = String(value ?? '').replace(/\r\n|\r|\n/g, ' ');
    const safe = /^[=+\-@\t]/.test(raw) ? `'${raw}` : raw;
    return /[",]/.test(safe) ? `"${safe.replace(/"/g, '""')}"` : safe;
}

export function exportVisibleGridCsv({ gridApi, container, doc, win }) {
    if (!gridApi || !doc || !win) return false;
    const displayedCols = (gridApi.getAllDisplayedColumns?.() || []).filter((col) => {
        const id = String(col?.getColId?.() || col?.colId || '');
        return id && !SKIP_CSV_COL_IDS.has(id);
    });
    if (displayedCols.length === 0) return false;

    const headers = displayedCols.map((col) => escapeCsvCell(col?.getColDef?.()?.headerName || col?.getColId?.() || ''));
    const lines = [headers.join(',')];
    const rowCount = Number(gridApi.getDisplayedRowCount?.()) || 0;
    for (let i = 0; i < rowCount; i += 1) {
        const node = gridApi.getDisplayedRowAtIndex?.(i);
        if (!node || node.rowPinned || !node.data) continue;
        const vals = displayedCols.map((col) => {
            const field = String(col?.getColDef?.()?.field || col?.getColId?.() || '');
            const cell = node.data?.cells?.[field];
            const txt = cell && typeof cell === 'object'
                ? (cell.formatted ?? cell.label ?? cell.raw ?? '')
                : (node.data?.[field] ?? '');
            return escapeCsvCell(txt);
        });
        lines.push(vals.join(','));
    }

    if (typeof win.Blob !== 'function' || typeof win.URL?.createObjectURL !== 'function') return false;
    const blob = new win.Blob([`\uFEFF${lines.join('\r\n')}`], { type: 'text/csv;charset=utf-8;' });
    const url = win.URL.createObjectURL(blob);
    const link = doc.createElement('a');
    link.href = url;
    const slug = String(container?.id || 'grid').replace(/[^a-zA-Z0-9_-]/g, '-');
    link.download = `${slug}-visible.csv`;
    doc.body?.appendChild?.(link);
    link.click?.();
    link.remove?.();
    setTimeout(() => win.URL?.revokeObjectURL?.(url), 1000);
    return true;
}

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
        if (mode === 'local') {
            const gridApi = api();
            const count = Number(gridApi?.getDisplayedRowCount?.()) || 0;
            if (count <= 1) return false;
            const firstIdx = Number(gridApi?.getFirstDisplayedRowIndex?.()) || 0;
            const lastIdx = Number(gridApi?.getLastDisplayedRowIndex?.()) || 0;
            return kind === 'first' || kind === 'previous' ? firstIdx > 0 : lastIdx < count - 1;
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
        if (mode === 'local') {
            const gridApi = api();
            const count = Number(gridApi?.getDisplayedRowCount?.()) || 0;
            if (!gridApi || count === 0) return false;
            const firstIdx = Number(gridApi.getFirstDisplayedRowIndex?.()) || 0;
            const lastIdx = Number(gridApi.getLastDisplayedRowIndex?.()) || 0;
            const span = Math.max(1, lastIdx - firstIdx + 1);
            let target = 0;
            if (kind === 'last') target = count - 1;
            else if (kind === 'next') target = Math.min(count - 1, lastIdx + span);
            else if (kind === 'previous') target = Math.max(0, firstIdx - span);
            gridApi.ensureIndexVisible?.(target, kind === 'next' || kind === 'last' ? 'bottom' : 'top');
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
    announce = () => {}, listen, rowCommandsActions = {}, onAutofit = null, onResetCols = null, onClearSelection = null, onCopySelected = null, shouldYieldToInlineEdit = null,
}) {
    const t = i18n?.toolbar || {};
    const keepVisible = container.dataset?.gridInforUnified === 'true';
    const isMainInfor = container.dataset?.gridInforMain === 'true';
    const navigator = createGridNavigator({ mode, state, transport, records, getGridApi, announce, i18n });
    const navButtons = Array.from(container.querySelectorAll?.(NAV_SELECTOR) || []);
    const navGroup = container.querySelector?.('[data-command-group="navigate"]') || null;

    // ---- Record navigation buttons -----------------------------------------------------------
    const syncNav = () => {
        if (navGroup && !keepVisible) navGroup.hidden = !(Number(state.total) > 0) || state.isEmpty === true;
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

    // ---- Bookmark / Favorite (Workspace Shell bridge + standalone localStorage fallback) -----
    const personalGroup = container.querySelector?.('[data-command-group="personal"]') || null;
    const bookmarkBtn = container.querySelector?.('[data-adasi-grid-bookmark]') || null;
    const favoriteBtn = container.querySelector?.('[data-adasi-grid-favorite]') || null;
    const shell = resolveWorkspaceShell(win);
    const syncPersonal = () => {
        if (shell) {
            const shortcutState = shell.getFrameShortcutState(win);
            if (bookmarkBtn) {
                bookmarkBtn.hidden = !isMainInfor && !shortcutState?.canBookmark;
                bookmarkBtn.setAttribute('aria-pressed', shortcutState?.bookmarked ? 'true' : 'false');
            }
            if (favoriteBtn) {
                favoriteBtn.hidden = !isMainInfor && !shortcutState?.canFavorite;
                favoriteBtn.setAttribute('aria-pressed', shortcutState?.favorite ? 'true' : 'false');
            }
            if (personalGroup && !keepVisible) personalGroup.hidden = !(shortcutState?.canBookmark || shortcutState?.canFavorite);
            return;
        }
        if (isMainInfor) {
            const pageKey = currentPageKey(win);
            const isBookmarked = pageKey !== '' && readStandaloneSet(win, STANDALONE_BOOKMARKS_KEY).has(pageKey);
            const isFavorited = pageKey !== '' && readStandaloneSet(win, STANDALONE_FAVORITES_KEY).has(pageKey);
            if (bookmarkBtn) {
                bookmarkBtn.hidden = false;
                bookmarkBtn.setAttribute('aria-pressed', isBookmarked ? 'true' : 'false');
            }
            if (favoriteBtn) {
                favoriteBtn.hidden = false;
                favoriteBtn.setAttribute('aria-pressed', isFavorited ? 'true' : 'false');
            }
            if (personalGroup) personalGroup.hidden = false;
            return;
        }
        if (bookmarkBtn) bookmarkBtn.hidden = true;
        if (favoriteBtn) favoriteBtn.hidden = true;
        if (personalGroup && !keepVisible) personalGroup.hidden = true;
    };
    const toggleBookmark = () => {
        if (!bookmarkBtn || bookmarkBtn.hidden) return false;
        let added = null;
        if (shell) {
            added = shell.toggleFrameBookmark(win);
        } else {
            const pageKey = currentPageKey(win);
            if (!pageKey) return false;
            const set = readStandaloneSet(win, STANDALONE_BOOKMARKS_KEY);
            if (set.has(pageKey)) { set.delete(pageKey); added = false; } else { set.add(pageKey); added = true; }
            writeStandaloneSet(win, STANDALONE_BOOKMARKS_KEY, set);
        }
        if (added === null || added === undefined) return false;
        syncPersonal();
        const msg = added ? (t.bookmark_added || 'Bookmark added') : (t.bookmark_removed || 'Bookmark removed');
        announce(msg);
        win?.AdasiToast?.info?.(msg);
        return true;
    };
    const toggleFavorite = () => {
        if (!favoriteBtn || favoriteBtn.hidden) return false;
        let added = null;
        if (shell) {
            added = shell.toggleFrameFavorite(win);
        } else {
            const pageKey = currentPageKey(win);
            if (!pageKey) return false;
            const set = readStandaloneSet(win, STANDALONE_FAVORITES_KEY);
            if (set.has(pageKey)) { set.delete(pageKey); added = false; } else { set.add(pageKey); added = true; }
            writeStandaloneSet(win, STANDALONE_FAVORITES_KEY, set);
        }
        if (added === null || added === undefined) return false;
        syncPersonal();
        const msg = added ? (t.favorite_added || 'Added to Favorites') : (t.favorite_removed || 'Removed from Favorites');
        announce(msg);
        win?.AdasiToast?.info?.(msg);
        return true;
    };
    listen(bookmarkBtn, 'click', () => toggleBookmark());
    listen(favoriteBtn, 'click', () => toggleFavorite());
    listen(personalGroup, 'pointerenter', syncPersonal);
    listen(personalGroup, 'focusin', syncPersonal);
    listen(win, 'focus', syncPersonal);
    syncPersonal();

    // ---- Universal Actions / Help / Settings menu items --------------------------------------
    container.querySelectorAll?.('[data-adasi-grid-select-all]')?.forEach?.((btn) => {
        listen(btn, 'click', () => { getGridApi?.()?.selectAll?.('currentPage'); });
    });
    container.querySelectorAll?.('[data-adasi-grid-clear-selection]')?.forEach?.((btn) => {
        listen(btn, 'click', () => { onClearSelection?.(); });
    });
    container.querySelectorAll?.('[data-adasi-grid-copy-selected]')?.forEach?.((btn) => {
        listen(btn, 'click', () => { void onCopySelected?.(); });
    });
    container.querySelectorAll?.('[data-adasi-grid-autofit]')?.forEach?.((btn) => {
        listen(btn, 'click', () => {
            onAutofit?.();
            announce(t.autofit_done || 'Columns fitted to content');
        });
    });
    container.querySelectorAll?.('[data-adasi-grid-reset-cols]')?.forEach?.((btn) => {
        listen(btn, 'click', () => {
            onResetCols?.();
            announce(t.layout_reset || 'Column layout reset');
        });
    });
    container.querySelectorAll?.('[data-adasi-grid-csv-export]')?.forEach?.((btn) => {
        listen(btn, 'click', () => {
            if (exportVisibleGridCsv({ gridApi: getGridApi?.(), container, doc, win })) {
                announce(t.csv_exported || 'Visible rows exported to CSV');
            }
        });
    });
    container.querySelectorAll?.('[data-adasi-grid-page-help]')?.forEach?.((btn) => {
        listen(btn, 'click', () => {
            const helpText = container.querySelector?.('.ui-ag-help__about > div')?.textContent?.trim()
                || t.session_help_fallback
                || 'Use the filter row, column sorting, and toolbar menus to browse and manage records.';
            if (typeof win?.AdasiAlert?.info === 'function') {
                void win.AdasiAlert.info({ title: t.session_help || 'Session Help', text: helpText });
            } else {
                shortcutsDialog?.open?.();
            }
        });
    });
    container.querySelectorAll?.('[data-adasi-grid-about]')?.forEach?.((btn) => {
        listen(btn, 'click', () => {
            const total = Number(state.total) || Number(getGridApi?.()?.getDisplayedRowCount?.()) || 0;
            const filterCount = Object.keys(state.filters || {}).length;
            const gridTitle = container.dataset?.adasiGridTitle
                || container.getAttribute?.('aria-label')
                || t.about_session
                || 'About This Session';
            const tpl = t.about_summary || ':title | Records: :total | Active filters: :filters';
            const infoText = String(tpl)
                .replace(':title', gridTitle)
                .replace(':total', String(total))
                .replace(':filters', String(filterCount));
            if (typeof win?.AdasiAlert?.info === 'function') {
                void win.AdasiAlert.info({ title: t.about_session || 'About This Session', text: infoText });
            } else {
                announce(infoText);
            }
        });
    });

    // ---- Enter opens the focused record (Infor "Open") --------------------------------------
    listen(viewportEl, 'keydown', (event) => {
        if (event.key !== 'Enter' || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
        if (shouldYieldToInlineEdit?.(event)) return;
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
        duplicate: () => (typeof rowCommandsActions?.duplicate === 'function' ? rowCommandsActions.duplicate() : false),
        deleteSelected: () => (typeof rowCommandsActions?.deleteSelected === 'function' ? rowCommandsActions.deleteSelected() : false),
        find: () => openFind(),
        toggleFilterRow: () => toggleQbe(),
        focusFilterRow,
        print: () => clickEnabled(container.querySelector?.('[data-export-menu-for] [data-ui-dropdown-trigger]'))
            || (typeof rowCommandsActions?.printSelected === 'function' ? rowCommandsActions.printSelected() : false),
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
