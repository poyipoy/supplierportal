// Infor LN drill-down arrow column (resources/js/grid/adasi-ag-drill.js) and the action-cell skip.
import test from 'node:test';
import assert from 'node:assert/strict';
import {
    DRILL_COL_ID,
    buildDrillColumnDef,
    createDrillCellElement,
    findCommandDrillAction,
    findDrillAction,
    sanitizeDrillKey,
    withDrillColumn,
    withoutDrillColumnState,
} from '../../resources/js/grid/adasi-ag-drill.js';
import {
    isSameOriginGridUrl,
    toSameOriginGridPath,
} from '../../resources/js/grid/adasi-ag-dom.js';
import {
    executeRowGridAction,
} from '../../resources/js/grid/adasi-ag-row-commands.js';
import { renderTypedCellElement } from '../../resources/js/grid/adasi-ag-renderers.js';

class El {
    constructor(tag) {
        this.tagName = String(tag).toUpperCase();
        this.attrs = new Map();
        this.children = [];
        this.listeners = new Map();
        this.className = '';
        this.textContent = '';
        this.classList = { add: () => {}, remove: () => {}, contains: (n) => this.className.split(/\s+/).includes(n) };
    }
    setAttribute(k, v) { this.attrs.set(k, String(v)); }
    getAttribute(k) { return this.attrs.has(k) ? this.attrs.get(k) : null; }
    hasAttribute(k) { return this.attrs.has(k); }
    removeAttribute(k) { this.attrs.delete(k); }
    appendChild(c) { this.children.push(c); return c; }
    addEventListener(t, fn) { if (!this.listeners.has(t)) this.listeners.set(t, []); this.listeners.get(t).push(fn); }
    querySelector() { return null; }
    querySelectorAll() { return []; }
    dispatch(type, extra = {}) {
        const event = { button: 0, metaKey: false, ctrlKey: false, shiftKey: false, altKey: false, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, stopPropagation() {}, ...extra };
        for (const fn of this.listeners.get(type) || []) fn(event);
        return event;
    }
}
const doc = { createElement: (t) => new El(t), querySelector: () => null, querySelectorAll: () => [] };

const row = (actions) => ({
    id: 'h1',
    meta: { mmt_ref: 'PO/11/2026/025' },
    cells: { po_number: { raw: 'PO/11/2026/025', formatted: 'PO/11/2026/025' } },
    actions,
});
const detail = { key: 'detail', label: 'Details', url: '/purchasing/purchase-orders/abc', method: 'GET', primary: true };
const edit = { key: 'edit', label: 'Edit', url: '/purchasing/purchase-orders/abc/edit', method: 'GET' };
const i18n = { a11y: { open_record: 'Open', drill_column: 'Open record', action_with_context: ':action — :row' } };

test('drill keys are validated and only safe enabled GET actions qualify', () => {
    assert.equal(sanitizeDrillKey('detail'), 'detail');
    assert.equal(sanitizeDrillKey('bad key'), null);
    assert.equal(sanitizeDrillKey(''), null);
    assert.equal(sanitizeDrillKey(null), null);

    assert.equal(findDrillAction(row([detail]), 'detail'), detail);
    assert.equal(findDrillAction(row([{ ...detail, method: 'POST' }]), 'detail'), null);
    assert.equal(findDrillAction(row([{ ...detail, disabled: true }]), 'detail'), null);
    assert.equal(findDrillAction(row([{ ...detail, url: 'javascript:alert(1)' }]), 'detail'), null);
    assert.equal(findDrillAction(row([edit]), 'detail'), null);
});

test('the drill cell is a named link from the server URL, or an aria-hidden blank', () => {
    const link = createDrillCellElement({ rowData: row([detail]), drillKey: 'detail', i18n, doc, win: null });
    assert.equal(link.tagName, 'A');
    assert.equal(link.getAttribute('href'), detail.url);
    assert.equal(link.getAttribute('aria-label'), 'Open — PO/11/2026/025');
    assert.ok(link.className.includes('ui-focus-ring'));

    const blank = createDrillCellElement({ rowData: row([edit]), drillKey: 'detail', i18n, doc, win: null });
    assert.equal(blank.tagName, 'SPAN');
    assert.equal(blank.getAttribute('aria-hidden'), 'true');
});

test('plain left click navigates in the shell; modified clicks stay native; _blank is honoured', () => {
    const visited = [];
    const win = { AdasiNavigateUrl: (url) => visited.push(url) };
    const link = createDrillCellElement({ rowData: row([detail]), drillKey: 'detail', i18n, doc, win });

    const plain = link.dispatch('click');
    assert.deepEqual(visited, [detail.url]);
    assert.equal(plain.defaultPrevented, true);

    const ctrl = link.dispatch('click', { ctrlKey: true });
    assert.equal(ctrl.defaultPrevented, false);
    const middle = link.dispatch('click', { button: 1 });
    assert.equal(middle.defaultPrevented, false);
    assert.equal(visited.length, 1);

    const blankTarget = createDrillCellElement({ rowData: row([{ ...detail, target: '_blank' }]), drillKey: 'detail', i18n, doc, win });
    assert.equal(blankTarget.getAttribute('target'), '_blank');
    assert.equal(blankTarget.getAttribute('rel'), 'noopener noreferrer');
});

test('the drill column is pinned left, locked, unsortable and excluded from saved column state', () => {
    const def = buildDrillColumnDef({ drillKey: 'detail', i18n, doc });
    assert.equal(def.colId, DRILL_COL_ID);
    assert.equal(def.pinned, 'left');
    assert.equal(def.lockPosition, 'left');
    assert.equal(def.lockPinned, true);
    assert.equal(def.sortable, false);
    assert.equal(def.resizable, false);
    assert.equal(def.filter, false);
    assert.equal(def.headerName, 'Open record');

    const defs = [{ colId: 'po_number' }];
    assert.equal(withDrillColumn(defs, { drillKey: null }), defs, 'no opt-in, defs untouched');
    assert.deepEqual(withDrillColumn(defs, { drillKey: 'detail', i18n, doc }).map((d) => d.colId), [DRILL_COL_ID, 'po_number']);

    assert.deepEqual(withoutDrillColumnState([{ colId: DRILL_COL_ID }, { colId: 'po_number' }]), [{ colId: 'po_number' }]);
    assert.deepEqual(withoutDrillColumnState(null), []);
});

test('the actions cell skips the drill action and stays empty when nothing else remains', () => {
    const withEdit = renderTypedCellElement({ type: 'actions', rowData: row([detail, edit]), i18n, doc, win: null, skipActionKeys: ['detail'] });
    const keys = withEdit.el.children.map((c) => c.getAttribute?.('data-ag-action-key')).filter(Boolean);
    assert.ok(!keys.includes('detail'), 'drill action not repeated in the actions column');
    assert.ok(keys.includes('edit'));

    const onlyDetail = renderTypedCellElement({ type: 'actions', rowData: row([detail]), i18n, doc, win: null, skipActionKeys: ['detail'] });
    assert.equal(onlyDetail.el.children.length, 0, 'empty cell, not a "no action" dash');

    const noSkip = renderTypedCellElement({ type: 'actions', rowData: row([detail]), i18n, doc, win: null });
    const noSkipKeys = noSkip.el.children.map((c) => c.getAttribute?.('data-ag-action-key')).filter(Boolean);
    assert.deepEqual(noSkipKeys, ['detail'], 'grids without drill-action keep the Details button');
});

test('the actions column auto-hides while only drill actions exist, and that hide is never saved', async () => {
    const { createActionsColumnSync, rowHasOtherActions } = await import('../../resources/js/grid/adasi-ag-drill.js');
    assert.equal(rowHasOtherActions(row([detail]), 'detail'), false);
    assert.equal(rowHasOtherActions(row([detail, edit]), 'detail'), true);
    assert.equal(rowHasOtherActions({ ...row([detail]), meta: { smart_panel_url: '/context-panel/po/abc' } }, 'detail'), true);

    const container = { dataset: {} };
    const calls = [];
    let data = [row([detail]), row([detail])];
    const api = {
        forEachNode: (fn) => data.forEach((d) => fn({ data: d })),
        setColumnsVisible: (ids, visible) => calls.push([ids, visible]),
    };
    const sync = createActionsColumnSync({ drillKey: 'detail', columns: [{ field: 'po_number' }, { field: 'actions', type: 'actions' }], container });

    sync(api);
    assert.deepEqual(calls, [[['actions'], false]]);
    assert.equal(container.dataset.actionsAutoHidden, 'actions');
    assert.deepEqual(
        withoutDrillColumnState([{ colId: DRILL_COL_ID }, { colId: 'actions', hide: true }], container),
        [{ colId: 'actions', hide: false }],
        'an auto-hidden actions column is captured as visible',
    );

    sync(api);
    assert.equal(calls.length, 1, 'no repeated hide');

    data = [row([detail, edit])];
    sync(api);
    assert.deepEqual(calls[1], [['actions'], true]);
    assert.equal(container.dataset.actionsAutoHidden, undefined);

    data = [];
    sync(api);
    assert.equal(calls.length, 2, 'an empty load keeps the current state');

    const noDrill = createActionsColumnSync({ drillKey: null, columns: [{ field: 'actions', type: 'actions' }], container: { dataset: {} } });
    const before = calls.length;
    data = [row([detail])];
    noDrill(api);
    assert.equal(calls.length, before, 'grids without drill-action never touch the actions column');
});

test('absolute same-origin URLs use shell navigation while cross-origin and protocol-relative URLs are blocked', () => {
    const ORIGIN = 'http://adasi_portal_supplier.test';
    const drillCalls = [];
    const navCalls = [];
    const assigned = [];
    const win = {
        location: {
            origin: ORIGIN,
            href: `${ORIGIN}/finance/drp/supplier`,
            assign: (u) => assigned.push(u),
        },
        AdasiDrillNavigate: (url, opts) => drillCalls.push({ url, opts }),
        AdasiNavigateUrl: (url, opts) => navCalls.push({ url, opts }),
    };

    const absDetail = {
        key: 'detail',
        label: 'Details',
        url: `${ORIGIN}/finance/drp/abc111`,
        method: 'GET',
        primary: true,
    };
    const absLink = createDrillCellElement({ rowData: row([absDetail]), drillKey: 'detail', i18n, doc, win });
    const evt = absLink.dispatch('click');
    assert.equal(evt.defaultPrevented, true);
    assert.equal(drillCalls.length, 1);
    assert.equal(drillCalls[0].url, absDetail.url);

    // executeRowGridAction also routes absolute same-origin Laravel route() URLs through AdasiNavigateUrl / AdasiDrillNavigate.
    assert.equal(executeRowGridAction({ action: absDetail, rowData: row([absDetail]), doc, win }), true);
    assert.equal(navCalls.length, 1);
    assert.equal(navCalls[0].url, absDetail.url);
    assert.equal(navCalls[0].opts.label, 'PO/11/2026/025');
    assert.equal(assigned.length, 0);

    // Cross-origin and protocol-relative URLs are never intercepted as same-origin shell routes.
    assert.equal(isSameOriginGridUrl('https://evil.example/finance/drp/abc', win), false);
    assert.equal(isSameOriginGridUrl('//evil.example/finance/drp/abc', win), false);
    assert.equal(toSameOriginGridPath(`${ORIGIN}/finance/drp/abc?tab=lines`, win), '/finance/drp/abc?tab=lines');
    assert.equal(toSameOriginGridPath('https://evil.example/x', win), null);

    const crossOriginDetail = { ...detail, url: 'https://evil.example/x' };
    const crossLink = createDrillCellElement({ rowData: row([crossOriginDetail]), drillKey: 'detail', i18n, doc, win });
    const crossEvt = crossLink.dispatch('click');
    assert.equal(crossEvt.defaultPrevented, false);
    assert.equal(drillCalls.length, 1);
});

test('enabled non-GET command drill renders a button that dispatches adasi:ag-grid:action while findDrillAction stays GET-only', () => {
    const editHoliday = { key: 'edit_holiday', label: 'Edit Holiday', url: '/admin/business-holidays/abc', method: 'PUT', primary: true };
    const rowData = row([editHoliday]);

    assert.equal(findDrillAction(rowData, 'edit_holiday'), null);
    assert.equal(findCommandDrillAction(rowData, 'edit_holiday'), editHoliday);
    assert.equal(findCommandDrillAction(row([{ ...editHoliday, disabled: true }]), 'edit_holiday'), null);
    assert.equal(findCommandDrillAction(row([{ ...editHoliday, url: 'javascript:alert(1)' }]), 'edit_holiday'), null);

    const dispatched = [];
    const hostEl = {
        dispatchEvent: (evt) => {
            dispatched.push(evt);
            return true;
        },
    };
    const btn = createDrillCellElement({ rowData, drillKey: 'edit_holiday', hostEl, i18n, doc, win: globalThis });
    assert.equal(btn.tagName, 'BUTTON');
    assert.equal(btn.getAttribute('data-ag-drill'), 'action');
    assert.equal(btn.getAttribute('aria-label'), 'Edit Holiday — PO/11/2026/025');

    const evt = btn.dispatch('click');
    assert.equal(evt.defaultPrevented, true);
    assert.equal(dispatched.length, 1);
    assert.equal(dispatched[0].type, 'adasi:ag-grid:action');
    assert.equal(dispatched[0].detail.action.key, 'edit_holiday');
    assert.equal(dispatched[0].detail.buttonEl, btn);
});
