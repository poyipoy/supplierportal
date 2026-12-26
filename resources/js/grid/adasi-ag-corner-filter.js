/**
 * Infor LN upper-right corner Filter Row toggle & Filter context menu for ADASI AG Grid.
 *
 * Mirrors Infor LN Easy Filtering: sits directly above the vertical scrollbar aligned to
 * the column header row (always visible even when rows fit without scrolling).
 * - Left click (or `-` shortcut): toggles the inline QBE floating filter row.
 * - Right click (or Shift+F10): opens the compact Filter context menu
 *   (`Show/Hide Filter Row`, `Clear All Filters`).
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { cloneGridIcon, setElHidden, syncFilterToggleIcons } from './adasi-ag-dom.js';

let cornerMenuSeq = 0;

export function createCornerFilterController({
    container,
    viewportEl,
    state,
    i18n = {},
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    toggleQbe = () => {},
    clearAllFilters = () => {},
    hasActiveFilters = () => false,
    onHeaderResize = null,
    listen,
}) {
    if (!container || !viewportEl || !doc) {
        return Object.freeze({ buttonEl: null, sync() {}, destroy() {} });
    }

    const t = i18n?.toolbar || {};
    const qbeT = i18n?.qbe || {};
    const filterLabel = t.filter_row || 'Filter row';
    const cornerTooltip = t.filter_corner_tooltip || 'Filter row (-) · Right-click for filter options';
    const showLabel = t.show_filter_row || 'Show Filter Row';
    const hideLabel = t.hide_filter_row || 'Hide Filter Row';
    const clearLabel = t.clear_filters || qbeT.clear_all || 'Clear All Filters';

    cornerMenuSeq += 1;
    const menuId = `${container.id || 'adasi-grid'}-corner-filter-menu-${cornerMenuSeq}`;

    const btn = doc.createElement('button');
    btn.type = 'button';
    btn.className = 'ui-ag-corner-filter ui-motion ui-focus-ring';
    btn.setAttribute('data-adasi-grid-qbe-toggle', '');
    btn.setAttribute('data-adasi-grid-corner-filter', '');
    btn.setAttribute('aria-pressed', state.qbeVisible ? 'true' : 'false');
    btn.setAttribute('aria-haspopup', 'menu');
    btn.setAttribute('aria-controls', menuId);
    btn.setAttribute('data-ui-tooltip', cornerTooltip);
    btn.setAttribute('data-ui-tooltip-placement', 'left');

    const filterOnIcon = cloneGridIcon(container, 'list-filter', doc) || cloneGridIcon(container, 'filter', doc);
    if (filterOnIcon) {
        filterOnIcon.classList?.add?.('ui-filter-icon-on');
        setElHidden(filterOnIcon, !state.qbeVisible);
        btn.appendChild(filterOnIcon);
    }
    const filterOffIcon = cloneGridIcon(container, 'list-filter-off', doc);
    if (filterOffIcon) {
        filterOffIcon.classList?.add?.('ui-filter-icon-off');
        setElHidden(filterOffIcon, Boolean(state.qbeVisible));
        btn.appendChild(filterOffIcon);
    }

    const srText = doc.createElement('span');
    srText.className = 'tw:sr-only';
    srText.textContent = filterLabel;
    btn.appendChild(srText);

    const activeDot = doc.createElement('span');
    activeDot.className = 'ui-ag-corner-filter__dot';
    activeDot.setAttribute('aria-hidden', 'true');
    setElHidden(activeDot, true);
    btn.appendChild(activeDot);

    // Compact Popover API context menu for right-click / Shift+F10
    const menu = doc.createElement('div');
    menu.id = menuId;
    menu.className = 'dropdown-menu ui-ag-corner-filter-menu';
    menu.setAttribute('popover', 'auto');
    menu.setAttribute('role', 'menu');
    menu.setAttribute('aria-label', filterLabel);

    const toggleItem = doc.createElement('button');
    toggleItem.type = 'button';
    toggleItem.className = 'dropdown-item ui-ag-command-item ui-focus-ring';
    toggleItem.setAttribute('role', 'menuitem');
    const toggleItemOnIcon = cloneGridIcon(container, 'list-filter', doc) || cloneGridIcon(container, 'filter', doc);
    if (toggleItemOnIcon) {
        toggleItemOnIcon.classList?.add?.('ui-filter-icon-on');
        setElHidden(toggleItemOnIcon, Boolean(state.qbeVisible));
        toggleItem.appendChild(toggleItemOnIcon);
    }
    const toggleItemOffIcon = cloneGridIcon(container, 'list-filter-off', doc);
    if (toggleItemOffIcon) {
        toggleItemOffIcon.classList?.add?.('ui-filter-icon-off');
        setElHidden(toggleItemOffIcon, !state.qbeVisible);
        toggleItem.appendChild(toggleItemOffIcon);
    }
    const toggleItemText = doc.createElement('span');
    toggleItemText.textContent = state.qbeVisible ? hideLabel : showLabel;
    toggleItem.appendChild(toggleItemText);

    const clearItem = doc.createElement('button');
    clearItem.type = 'button';
    clearItem.className = 'dropdown-item ui-ag-command-item ui-focus-ring';
    clearItem.setAttribute('role', 'menuitem');
    clearItem.setAttribute('aria-disabled', 'true');
    clearItem.setAttribute('data-adasi-grid-corner-clear', '');
    const clearItemIcon = cloneGridIcon(container, 'filter-x', doc);
    if (clearItemIcon) clearItem.appendChild(clearItemIcon);
    const clearItemText = doc.createElement('span');
    clearItemText.textContent = clearLabel;
    clearItem.appendChild(clearItemText);

    menu.append(toggleItem, clearItem);
    viewportEl.classList?.add?.('ui-ag-grid__viewport--corner-filter');
    viewportEl.appendChild?.(btn);
    viewportEl.appendChild?.(menu);

    const hideMenu = () => {
        try {
            if (menu.matches?.(':popover-open')) menu.hidePopover?.();
        } catch {
            try { menu.hidePopover?.(); } catch { /* ignore */ }
        }
    };

    const openContextMenu = () => {
        sync();
        if (typeof btn.getBoundingClientRect === 'function' && menu.style) {
            const rect = btn.getBoundingClientRect();
            const vw = Number(win?.innerWidth) || 1280;
            const top = Math.max(8, Math.round(rect.bottom + 4));
            const right = Math.max(8, Math.round(vw - rect.right));
            menu.style.setProperty('--ui-corner-menu-top', `${top}px`);
            menu.style.setProperty('--ui-corner-menu-right', `${right}px`);
        }
        try {
            menu.showPopover?.();
        } catch {
            /* fallback if browser lacks Popover API */
        }
        toggleItem.focus?.();
    };

    let lastMeasuredH = 0;
    let lastScrollbarH = 0;
    const Observer = win?.ResizeObserver || (typeof ResizeObserver === 'function' ? ResizeObserver : null);
    let headerObserver = null;
    let observedHeaderEl = null;

    const ensureHeaderObserver = (headerEl) => {
        if (!Observer || !headerEl || headerEl === observedHeaderEl) return;
        headerObserver?.disconnect?.();
        observedHeaderEl = headerEl;
        headerObserver = new Observer(() => {
            if (syncGeometry()) onHeaderResize?.();
        });
        headerObserver?.observe?.(headerEl);
        // AG Grid gives this scrollbar its height 100 ms after the grid starts.
        const scrollbarEl = viewportEl.querySelector?.('.ag-body-horizontal-scroll');
        if (scrollbarEl) headerObserver?.observe?.(scrollbarEl);
    };

    const syncGeometry = () => {
        const headerEl = viewportEl.querySelector?.('.ag-header')
            || viewportEl.querySelector?.('.ag-header-row-column');
        if (headerEl?.classList?.contains?.('ag-header')) ensureHeaderObserver(headerEl);
        const h = Number(headerEl?.offsetHeight) || 0;
        const top = Math.max(0, Math.round(Number(headerEl?.offsetTop) || 0));
        const total = h > 0 ? h + top : 0;
        if (total > 0 && viewportEl.style?.setProperty) {
            viewportEl.style.setProperty('--ui-ag-corner-header-height', `${total}px`);
        }
        const scrollbarH = Number(viewportEl.querySelector?.('.ag-body-horizontal-scroll')?.offsetHeight) || 0;
        const changed = total !== lastMeasuredH || scrollbarH !== lastScrollbarH;
        lastMeasuredH = total;
        lastScrollbarH = scrollbarH;
        return changed;
    };

    const sync = () => {
        const open = Boolean(state.qbeVisible);
        const active = Boolean(hasActiveFilters());
        btn.setAttribute('aria-pressed', open ? 'true' : 'false');
        btn.classList?.toggle?.('is-active', active);
        syncFilterToggleIcons(btn, open);
        setElHidden(activeDot, !active);
        // Menu item shows the next action ("Hide Filter Row" with slash when open, "Show Filter Row" when closed).
        syncFilterToggleIcons(toggleItem, !open);
        toggleItemText.textContent = open ? hideLabel : showLabel;
        clearItem.setAttribute('aria-disabled', active ? 'false' : 'true');
        syncGeometry();
    };

    listen(btn, 'click', (event) => {
        event.preventDefault();
        hideMenu();
        toggleQbe();
        sync();
    });

    listen(btn, 'contextmenu', (event) => {
        event.preventDefault();
        event.stopPropagation();
        openContextMenu();
    });

    listen(btn, 'keydown', (event) => {
        if ((event.shiftKey && event.key === 'F10') || event.key === 'ContextMenu') {
            event.preventDefault();
            event.stopPropagation();
            openContextMenu();
        }
    });

    listen(toggleItem, 'click', () => {
        hideMenu();
        toggleQbe();
        sync();
        btn.focus?.();
    });

    listen(clearItem, 'click', () => {
        if (clearItem.getAttribute('aria-disabled') === 'true') return;
        hideMenu();
        clearAllFilters();
        sync();
        btn.focus?.();
    });

    listen(menu, 'keydown', (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            hideMenu();
            btn.focus?.();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const next = doc.activeElement === toggleItem ? clearItem : toggleItem;
            next.focus?.();
        }
    });

    listen(container, 'adasi:ag-grid:loaded', sync);

    ensureHeaderObserver(viewportEl.querySelector?.('.ag-header'));

    sync();

    return Object.freeze({
        buttonEl: btn,
        menuEl: menu,
        sync,
        destroy() {
            headerObserver?.disconnect?.();
            observedHeaderEl = null;
            hideMenu();
            btn.remove?.();
            menu.remove?.();
        },
    });
}
