/**
 * Command bar behaviour for <x-ui.ag-grid command-bar> (Grid-First Workspace Contract).
 *
 * - Find: magnifying glass button (`f` / `/`) opens `<x-ui.infor-search-dialog>` (`<Title> - Search`)
 *   instead of expanding an inline input in the command bar. All Fields keyword shows a removable
 *   Search chip; per-column search syncs cleanly with QBE `filters` (`contains` / `eq`).
 * - External scope params (`[data-adasi-grid-find]` hidden host): still drives `extraParams` and
 *   removable scope chips.
 * - Clear filters: resets search, scope, and column filters uniformly; `aria-disabled` preserves layout.
 * - Menus: returns focus to the popover menu trigger before opening dialogs.
 */

import { parseJsonScript } from './adasi-ag-dom.js';
import { createInforSearchDialog } from '../infor-search-dialog.js';
import {
    buildAgGridZoomItemsFetcher,
    buildGridSearchFields,
    resolveGridSearchOperator,
    resolveInitialGridSearchState,
} from './adasi-ag-search-dialog.js';

const FIND_SELECTOR = '[data-adasi-grid-find]';
const SEARCH_DIALOG_SELECTOR = '[data-adasi-search-dialog]';
const COMMAND_ITEM_SELECTOR = '[data-ui-dropdown-menu] .dropdown-item';

export function isCommandBarGrid(container) {
    return Boolean(container?.hasAttribute?.('data-grid-command-bar'));
}

/**
 * D8: with the column-filter row open its criteria are already visible, so only filters on
 * columns the row does not show become chips. Legacy grids keep every chip.
 */
export function chipFiltersFor({ container, state, gridApi }) {
    const filters = state?.filters || {};
    if (!isCommandBarGrid(container) || !state?.qbeVisible) return filters;
    if (!gridApi || typeof gridApi.getColumn !== 'function') return {};
    return Object.fromEntries(
        Object.entries(filters).filter(([key]) => !gridApi.getColumn(key)?.isVisible?.()),
    );
}

const isBlank = (value) => (Array.isArray(value) ? value.length === 0 : String(value ?? '').trim() === '');

function preservedNames(findEl) {
    const names = new Set();
    findEl?.querySelectorAll?.('[data-filter-bar-preserve="true"]')?.forEach((input) => {
        const name = String(input.getAttribute?.('name') || '').replace(/\[\]$/, '');
        if (name) names.add(name);
    });
    return names;
}

/** True when anything the Clear-filters command would reset is active. */
export function hasActiveCriteria(queryState, findEl = null) {
    if (!queryState) return false;
    if (Object.keys(queryState.filters || {}).length > 0) return true;
    if (!isBlank(queryState.search)) return true;
    const preserved = preservedNames(findEl);
    return Object.entries(queryState.extraParams || {})
        .some(([key, value]) => !preserved.has(key) && !isBlank(value));
}

function safeFocus(el) {
    if (!el || typeof el.focus !== 'function') return;
    try { el.focus({ preventScroll: true }); } catch { el.focus(); }
}

function cssEscape(value) {
    const text = String(value ?? '');
    if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') return CSS.escape(text);
    return text.replace(/["\\]/g, '\\$&');
}

export function bindGridCommands({ container, controller, doc, win, i18n = {}, announce = () => {} }) {
    if (!isCommandBarGrid(container) || !controller) return () => {};

    const cleanups = [];
    const listen = (el, type, fn, opts) => {
        if (!el || typeof el.addEventListener !== 'function') return;
        el.addEventListener(type, fn, opts);
        cleanups.push(() => el.removeEventListener(type, fn, opts));
    };
    const CustomEvt = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);

    const findEl = container.querySelector(FIND_SELECTOR);
    const searchDialogEl = container.querySelector(SEARCH_DIALOG_SELECTOR);
    const isLocalFind = findEl?.dataset?.adasiGridLocalFind === 'true'
        || controller.mode === 'local';
    const findToggle = container.querySelector('[data-adasi-grid-find-toggle]');
    const findInput = container.querySelector('[data-adasi-grid-find-input]') || null;
    const clearAllBtns = Array.from(container.querySelectorAll?.('[data-adasi-grid-clear-all]') || []);
    const clearAllBtn = clearAllBtns[0] || null;
    const scopeStrip = container.querySelector('[data-adasi-grid-scope-chips]');

    let lastSearchField = null;
    let activeModalColumn = null;

    const getColumnsMeta = () => {
        const fromController = controller.getSearchMeta?.();
        if (fromController && Array.isArray(fromController.columns)) {
            return fromController;
        }
        const config = parseJsonScript(container.querySelector?.('script[data-adasi-grid-config]')) || {};
        const columns = Array.isArray(config.columns) ? config.columns : [];
        const columnMetaMap = Object.fromEntries(
            columns
                .map((c) => [String(c?.colId || c?.field || ''), c])
                .filter(([k]) => Boolean(k)),
        );
        return { columns, columnMetaMap };
    };

    const getSearchTerm = () => {
        const qs = controller.getQueryState?.();
        if (qs && typeof qs.search === 'string') return qs.search.trim();
        return String(findInput?.value || '').trim();
    };

    const syncFindToggleState = () => {
        if (!findToggle) return;
        const qs = controller.getQueryState?.() || {};
        const hasKeyword = !isBlank(getSearchTerm());
        const hasColFromModal = Boolean(activeModalColumn && qs.filters && Object.prototype.hasOwnProperty.call(qs.filters, activeModalColumn));
        if (!hasColFromModal) activeModalColumn = null;
        findToggle.setAttribute('aria-pressed', (hasKeyword || hasColFromModal) ? 'true' : 'false');
    };

    const ensureSearchChip = () => {
        if (!scopeStrip || !doc?.createElement) return null;
        let chip = scopeStrip.querySelector?.('[data-adasi-grid-search-chip]') || null;
        if (!chip) {
            chip = doc.createElement('span');
            chip.className = 'ui-filter-chip';
            chip.setAttribute('data-adasi-grid-search-chip', 'true');
            chip.hidden = true;

            const keySpan = doc.createElement('span');
            keySpan.className = 'ui-filter-chip__key';
            keySpan.setAttribute('data-adasi-grid-search-chip-key', '');

            const valSpan = doc.createElement('span');
            valSpan.className = 'ui-filter-chip__value';
            valSpan.setAttribute('data-adasi-grid-search-chip-val', '');

            const removeBtn = doc.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'ui-filter-chip__remove ui-focus-ring';
            removeBtn.setAttribute('data-adasi-grid-search-remove', 'true');
            removeBtn.textContent = '×';

            chip.append(keySpan, valSpan, removeBtn);
            scopeStrip.append(chip);
        }
        return chip;
    };

    const syncClearAll = () => {
        if (clearAllBtns.length === 0) return;
        const active = hasActiveCriteria(controller.getQueryState?.(), findEl)
            || !isBlank(getSearchTerm());
        clearAllBtns.forEach((btn) => btn.setAttribute('aria-disabled', active ? 'false' : 'true'));
    };

    const scopeInputs = (name) => [...(findEl?.querySelectorAll?.('[data-adasi-grid-scope-input]') || [])]
        .filter((input) => input.getAttribute?.('name') === name);

    const syncScopeChips = () => {
        if (!scopeStrip) return;
        let visible = 0;
        scopeStrip.querySelectorAll('[data-adasi-grid-scope-chip]').forEach((chip) => {
            const name = chip.getAttribute('data-adasi-grid-scope-chip');
            const active = scopeInputs(name).some((input) => !isBlank(input.value));
            chip.hidden = !active;
            if (active) visible += 1;
        });

        const term = getSearchTerm();
        const searchChip = term !== '' ? ensureSearchChip() : scopeStrip.querySelector?.('[data-adasi-grid-search-chip]');
        if (searchChip) {
            if (term !== '') {
                const keyEl = searchChip.querySelector?.('[data-adasi-grid-search-chip-key]');
                const valEl = searchChip.querySelector?.('[data-adasi-grid-search-chip-val]');
                const rmBtn = searchChip.querySelector?.('[data-adasi-grid-search-remove]');
                const keyText = i18n?.search_dialog?.active_chip_key || 'Search';
                const rmTpl = i18n?.search_dialog?.clear_active_search || 'Clear active search: :value';
                if (keyEl) keyEl.textContent = `${keyText}:`;
                if (valEl) valEl.textContent = term;
                if (rmBtn) rmBtn.setAttribute('aria-label', String(rmTpl).replace(':value', term));
                searchChip.hidden = false;
                visible += 1;
            } else {
                searchChip.hidden = true;
            }
        }

        scopeStrip.hidden = visible === 0;
    };

    const syncSearchUi = () => {
        syncScopeChips();
        syncFindToggleState();
        syncClearAll();
    };

    const dispatchScopeRemove = () => {
        if (!findEl || !CustomEvt) return;
        findEl.dispatchEvent(new CustomEvt('adasi:filter-bar:change', { bubbles: false, detail: { reason: 'remove' } }));
    };

    const applyGlobalSearch = (rawValue) => {
        const term = String(rawValue ?? '').trim();
        lastSearchField = '__all__';
        if (findInput) findInput.value = term;
        if (typeof controller.setSearch === 'function') {
            controller.setSearch(term, { reload: true });
        } else if (isLocalFind) {
            controller.api?.setGridOption?.('quickFilterText', term);
        } else if (findEl && CustomEvt) {
            findEl.dispatchEvent(new CustomEvt('adasi:filter-bar:change', { bubbles: false, detail: { reason: term ? 'enter' : 'reset' } }));
        }
        syncSearchUi();
    };

    const applySearchSelection = ({ field, value, exact }) => {
        if (field === '__all__') {
            applyGlobalSearch(value);
            return;
        }
        const { columnMetaMap } = getColumnsMeta();
        lastSearchField = field;
        activeModalColumn = value !== '' ? field : null;
        if (typeof controller.setColumnSearchFilter === 'function') {
            const op = resolveGridSearchOperator(columnMetaMap[field] || {}, exact);
            controller.setColumnSearchFilter(field, value === '' ? null : { op, val: value });
        }
        syncSearchUi();
    };

    const searchDialog = searchDialogEl
        ? createInforSearchDialog({
            dialogEl: searchDialogEl,
            getTitle: () => {
                const config = parseJsonScript(container.querySelector?.('script[data-adasi-grid-config]')) || {};
                return config.title || searchDialogEl.dataset?.searchTitleBase || '';
            },
            getFields: () => {
                const { columns } = getColumnsMeta();
                return buildGridSearchFields(columns, { localMode: isLocalFind });
            },
            getInitialState: () => {
                const { columns } = getColumnsMeta();
                const fields = buildGridSearchFields(columns, { localMode: isLocalFind });
                return resolveInitialGridSearchState({
                    queryState: { ...(controller.getQueryState?.() || {}), search: getSearchTerm() },
                    fields,
                    lastFieldKey: lastSearchField,
                });
            },
            onApply: applySearchSelection,
            getZoomItems: buildAgGridZoomItemsFetcher({ controller, isLocalFind, win }),
            i18n: i18n?.search_dialog || {},
            doc,
            win,
        })
        : null;

    if (searchDialog) {
        cleanups.push(() => searchDialog.destroy());
    }

    listen(findToggle, 'click', () => searchDialog?.open(findToggle));
    listen(container, 'adasi:grid:open-find', () => searchDialog?.open(findToggle));

    listen(scopeStrip, 'click', (event) => {
        const searchRemove = event.target?.closest?.('[data-adasi-grid-search-remove]');
        if (searchRemove) {
            applyGlobalSearch('');
            const firstVisibleChip = scopeStrip.querySelector?.('[data-adasi-grid-scope-chip]:not([hidden]) [data-adasi-grid-scope-remove]');
            safeFocus(firstVisibleChip || findToggle || clearAllBtn);
            return;
        }

        const button = event.target?.closest?.('[data-adasi-grid-scope-remove]');
        if (!button) return;
        const chip = button.closest('[data-adasi-grid-scope-chip]');
        const before = [...scopeStrip.querySelectorAll('[data-adasi-grid-scope-chip]')].filter((node) => !node.hidden);
        const index = before.indexOf(chip);
        scopeInputs(button.getAttribute('data-adasi-grid-scope-remove')).forEach((input) => { input.value = ''; });
        syncScopeChips();
        const remaining = before.filter((node) => node !== chip);
        const nextChip = remaining[Math.min(Math.max(index, 0), remaining.length - 1)] || null;
        safeFocus(nextChip?.querySelector?.('[data-adasi-grid-scope-remove]') || findToggle || clearAllBtn);
        dispatchScopeRemove();
        syncClearAll();
    });

    // --- Clear filters ----------------------------------------------------------------------
    for (const btn of clearAllBtns) {
        listen(btn, 'click', () => {
            if (btn.getAttribute('aria-disabled') === 'true') return;
            lastSearchField = '__all__';
            activeModalColumn = null;
            if (findInput) findInput.value = '';
            if (isLocalFind) {
                controller.api?.setGridOption?.('quickFilterText', '');
            }
            controller.clearFilters?.();
            syncSearchUi();
            announce(i18n?.a11y?.filters_cleared || 'All filters cleared');
        });
    }

    // --- Menu focus return ------------------------------------------------------------------
    const commandsEl = container.querySelector('[data-adasi-grid-commands]');
    listen(commandsEl, 'click', (event) => {
        const item = event.target?.closest?.(COMMAND_ITEM_SELECTOR);
        if (!item || item.getAttribute?.('aria-disabled') === 'true') return;
        const menu = item.closest('[data-ui-dropdown-menu]');
        const trigger = menu?.id ? container.querySelector(`[popovertarget="${cssEscape(menu.id)}"]`) : null;
        safeFocus(trigger);
    }, true);

    listen(container, 'adasi:ag-grid:loaded', () => {
        syncSearchUi();
    });

    syncSearchUi();

    return () => {
        for (const fn of cleanups.splice(0)) {
            try { fn(); } catch { /* ignore cleanup error */ }
        }
    };
}
