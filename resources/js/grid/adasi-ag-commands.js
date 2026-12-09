/**
 * Command bar behaviour for <x-ui.ag-grid command-bar> (Grid-First Workspace Contract).
 *
 * - Find: icon toggle that reveals an inline `<search>` field; the field doubles as the grid's
 *   external filter host (`[data-adasi-grid-find]`), so typing reuses `bindExternalFilterBar`.
 * - Clear filters: one command for search, scope and column filters; `aria-disabled` keeps its
 *   position and focus when nothing is filtered.
 * - Scope chips: server-rendered chips for deep-link criteria that have no visible column filter.
 * - Menus: a native `showModal()` opened from a menu item would return focus to a hidden item,
 *   so the item's menu trigger takes focus first.
 */

const FIND_SELECTOR = '[data-adasi-grid-find]';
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
    const findToggle = container.querySelector('[data-adasi-grid-find-toggle]');
    const findInput = findEl?.querySelector?.('[data-adasi-grid-find-input]') || null;
    const clearAllBtn = container.querySelector('[data-adasi-grid-clear-all]');
    const scopeStrip = container.querySelector('[data-adasi-grid-scope-chips]');

    const dispatchChange = (reason) => {
        if (!findEl || !CustomEvt) return;
        findEl.dispatchEvent(new CustomEvt('adasi:filter-bar:change', { bubbles: false, detail: { reason } }));
    };

    const syncClearAll = () => {
        if (!clearAllBtn) return;
        const active = hasActiveCriteria(controller.getQueryState?.(), findEl);
        clearAllBtn.setAttribute('aria-disabled', active ? 'false' : 'true');
    };

    // --- Find -------------------------------------------------------------------------------
    const isFindOpen = () => Boolean(findEl && findToggle && !findEl.hidden);
    const setFindOpen = (open, { focus = false } = {}) => {
        if (!findEl || !findToggle) return;
        findEl.hidden = !open;
        findToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open && focus) safeFocus(findInput);
    };
    const hasFindValue = () => !isBlank(findInput?.value);

    listen(findToggle, 'click', () => {
        if (!isFindOpen()) {
            setFindOpen(true, { focus: true });
        } else if (hasFindValue()) {
            // The field stays open while it filters the table; the toggle only returns focus to it.
            safeFocus(findInput);
        } else {
            setFindOpen(false);
        }
    });

    listen(findInput, 'keydown', (event) => {
        if (event.isComposing || event.keyCode === 229) return;
        if (event.key === 'Enter') {
            event.preventDefault();
            dispatchChange('enter');
            return;
        }
        if (event.key !== 'Escape') return;
        event.preventDefault();
        event.stopPropagation();
        if (hasFindValue()) {
            findInput.value = '';
            dispatchChange('reset');
            syncClearAll();
            return;
        }
        setFindOpen(false);
        safeFocus(findToggle);
    });

    listen(findEl, 'focusout', (event) => {
        const next = event.relatedTarget;
        if (!findToggle || hasFindValue()) return;
        if (next && (findEl.contains?.(next) || next === findToggle)) return;
        setFindOpen(false);
    });

    listen(findEl, 'input', () => syncClearAll());
    listen(container, 'adasi:grid:open-find', () => setFindOpen(true, { focus: true }));

    // --- Scope chips ------------------------------------------------------------------------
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
        scopeStrip.hidden = visible === 0;
    };

    listen(scopeStrip, 'click', (event) => {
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
        dispatchChange('remove');
        syncClearAll();
    });

    // --- Clear filters ----------------------------------------------------------------------
    listen(clearAllBtn, 'click', () => {
        if (clearAllBtn.getAttribute('aria-disabled') === 'true') return;
        controller.clearFilters?.();
        syncScopeChips();
        if (!hasFindValue() && !findEl?.contains?.(doc?.activeElement)) setFindOpen(false);
        syncClearAll();
        announce(i18n?.a11y?.filters_cleared || 'All filters cleared');
    });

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
        syncScopeChips();
        syncClearAll();
    });

    syncScopeChips();
    syncClearAll();

    return () => {
        for (const fn of cleanups.splice(0)) {
            try { fn(); } catch { /* ignore cleanup error */ }
        }
    };
}
