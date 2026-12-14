/**
 * MMT record dialog for ADASI AG Grid (Infor LN multi-main-table as a modal).
 *
 * The toolbar "Record Details" command is enabled when exactly one checked row carries a server
 * `meta.mmt_url`; it opens `<x-ui.mmt-workspace>`'s dialog and loads the satellite fragment through
 * the existing MMT loader (AdasiServerTabs). Previous / Next move the check to the neighbouring
 * displayed row, Open Detail runs the row's drill action, and Actions lists the row's
 * server-authorized `row.actions[]`. Classification and execution are injected by the caller.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { cloneGridIcon, isSafeGridUrl } from './adasi-ag-dom.js';
import { findDrillAction } from './adasi-ag-drill.js';

/** The single checked row that has a satellite, or null for zero, several or unsupported rows. */
export function resolveMmtTarget(rows) {
    const list = Array.isArray(rows) ? rows.filter((row) => row && row.id !== '__adasi_totals__') : [];
    if (list.length !== 1) return null;
    const url = list[0]?.meta?.mmt_url;
    return typeof url === 'string' && isSafeGridUrl(url.trim()) ? list[0] : null;
}

export function showMmtDialog(dialog, win) {
    if (!dialog || dialog.open) return;
    if (typeof win?.AdasiModal?.show === 'function') win.AdasiModal.show(dialog);
    else if (typeof dialog.showModal === 'function') dialog.showModal();
}

function hideMmtDialog(dialog, win) {
    if (!dialog?.open) return;
    if (typeof win?.AdasiModal?.hide === 'function') win.AdasiModal.hide(dialog);
    else dialog.close?.();
}

export function createMmtDialogController({
    container, mmtWorkspaceEl, i18n = {}, doc, win, getGridApi = () => null, drillKey = null,
    classify = () => ({ menuActions: [] }), loadSatellite, runAction, listen,
}) {
    const dialog = mmtWorkspaceEl?.querySelector?.('[data-mmt-dialog]');
    const openBtn = container?.querySelector?.('[data-adasi-grid-mmt-open]');
    if (!dialog || !openBtn || typeof loadSatellite !== 'function') return null;

    const t = i18n?.mmt_dialog || {};
    const prevBtn = dialog.querySelector('[data-mmt-prev]');
    const nextBtn = dialog.querySelector('[data-mmt-next]');
    const detailBtn = dialog.querySelector('[data-mmt-open-detail]');
    const actionsHost = dialog.querySelector('[data-mmt-actions-host]');
    const actionsTrigger = actionsHost?.querySelector('[data-ui-dropdown-trigger]');
    const actionsMenu = actionsHost?.querySelector('[data-ui-dropdown-menu]');

    let selectedRow = null;
    let currentRow = null;

    const setDisabled = (el, disabled) => el?.setAttribute('aria-disabled', disabled ? 'true' : 'false');
    const api = () => getGridApi?.();
    const nodeFor = (row) => (row?.id !== undefined ? api()?.getRowNode?.(String(row.id)) : null);

    const neighbour = (row, delta) => {
        const gridApi = api();
        const index = nodeFor(row)?.rowIndex;
        if (!gridApi || typeof index !== 'number') return null;
        const count = Number(gridApi.getDisplayedRowCount?.()) || 0;
        for (let i = index + delta; i >= 0 && i < count; i += delta) {
            const node = gridApi.getDisplayedRowAtIndex?.(i);
            if (node && !node.rowPinned && resolveMmtTarget([node.data])) return node;
        }
        return null;
    };

    const rebuildActions = () => {
        if (!actionsMenu) return;
        actionsMenu.replaceChildren();
        const actions = currentRow ? (classify(currentRow, { drillKey })?.menuActions || []) : [];
        for (const action of actions) {
            const li = doc.createElement('li');
            li.setAttribute('role', 'none');
            const item = doc.createElement('button');
            item.type = 'button';
            item.className = 'dropdown-item ui-ag-command-item ui-focus-ring'
                + (action.tone === 'danger' ? ' ui-ag-action-menu__item--danger' : '');
            item.setAttribute('role', 'menuitem');
            item.setAttribute('data-ui-dropdown-item', 'true');
            if (action.disabled === true) item.setAttribute('aria-disabled', 'true');
            const icon = cloneGridIcon(container, action.icon || (action.tone === 'danger' ? 'trash-2' : 'arrow-right'), doc);
            if (icon) item.appendChild(icon);
            const label = doc.createElement('span');
            label.textContent = String(action.label || action.key || '');
            item.appendChild(label);
            listen(item, 'click', () => {
                if (action.disabled === true) return;
                const row = currentRow;
                actionsMenu.hidePopover?.();
                hideMmtDialog(dialog, win);
                runAction?.(action, row, openBtn);
            });
            li.appendChild(item);
            actionsMenu.appendChild(li);
        }
        if (actions.length === 0) {
            const li = doc.createElement('li');
            li.setAttribute('role', 'presentation');
            li.className = 'ui-ag-command-menu__heading';
            li.textContent = t.no_actions || '';
            actionsMenu.appendChild(li);
        }
        setDisabled(actionsTrigger, actions.length === 0);
    };

    const syncCommands = () => {
        setDisabled(prevBtn, !neighbour(currentRow, -1));
        setDisabled(nextBtn, !neighbour(currentRow, 1));
        setDisabled(detailBtn, !findDrillAction(currentRow, drillKey));
        rebuildActions();
    };

    const show = (row) => {
        currentRow = row;
        showMmtDialog(dialog, win);
        loadSatellite(row);
        syncCommands();
    };

    const move = (delta) => {
        const target = neighbour(currentRow, delta);
        if (!target) return false;
        nodeFor(currentRow)?.setSelected?.(false);
        target.setSelected?.(true);
        api()?.ensureIndexVisible?.(target.rowIndex);
        show(target.data);
        (delta < 0 ? prevBtn : nextBtn)?.focus?.();
        return true;
    };

    const open = () => {
        if (!selectedRow) return false;
        show(selectedRow);
        return true;
    };

    const guarded = (el, fn) => listen(el, 'click', () => { if (el.getAttribute('aria-disabled') !== 'true') fn(); });
    guarded(openBtn, open);
    guarded(prevBtn, () => move(-1));
    guarded(nextBtn, () => move(1));
    guarded(detailBtn, () => {
        const row = currentRow;
        const drill = findDrillAction(row, drillKey);
        if (!drill) return;
        hideMmtDialog(dialog, win);
        runAction?.(drill, row, openBtn);
    });

    return Object.freeze({
        open,
        close: () => hideMmtDialog(dialog, win),
        isOpen: () => Boolean(dialog.open),
        syncSelection(rows) {
            selectedRow = resolveMmtTarget(rows);
            setDisabled(openBtn, !selectedRow);
        },
    });
}
