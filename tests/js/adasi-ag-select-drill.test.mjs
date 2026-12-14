import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { buildSelectionColumnDef } from '../../resources/js/grid/adasi-ag-bulk.js';
import {
    DRILL_COL_ID,
    SELECTION_DRILL_COLUMN_WIDTH,
    buildSelectionDrillOverrides,
    createDrillCellElement,
    setRecordDetailHandler,
    withDrillColumn,
} from '../../resources/js/grid/adasi-ag-drill.js';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

test('selectable grids carry the drill arrow inside the checkbox column (one lead column, like Infor LN)', () => {
    const def = buildSelectionColumnDef(buildSelectionDrillOverrides({ drillKey: 'detail' }));
    assert.equal(def.pinned, 'left');
    assert.equal(def.resizable, false);
    assert.equal(def.width, SELECTION_DRILL_COLUMN_WIDTH);
    assert.equal(def.maxWidth, SELECTION_DRILL_COLUMN_WIDTH);
    assert.equal(def.cellClass, 'ui-ag-cell-select-drill');
    assert.equal(typeof def.cellRenderer, 'function');

    const defs = withDrillColumn([{ field: 'pr_number' }], { drillKey: 'detail', inSelectionColumn: true });
    assert.equal(defs.some((d) => d.colId === DRILL_COL_ID), false, 'no separate arrow column next to the checkbox');
});

test('grids without checkboxes keep the stand-alone drill column; no drill key keeps the plain checkbox', () => {
    const defs = withDrillColumn([{ field: 'pr_number' }], { drillKey: 'detail', inSelectionColumn: false });
    assert.equal(defs[0].colId, DRILL_COL_ID);
    assert.deepEqual(buildSelectionDrillOverrides({ drillKey: null }), {});
    assert.equal(buildSelectionColumnDef().width, 38);
});

test('the merged lead cell renders the server drill link after the checkbox', () => {
    const { cellRenderer: Renderer } = buildSelectionDrillOverrides({ drillKey: 'detail' });
    const doc = {
        createElement: (tag) => ({ tag, attrs: {}, children: [], setAttribute(k, v) { this.attrs[k] = v; }, appendChild(c) { this.children.push(c); }, addEventListener() {} }),
    };
    const renderer = new Renderer();
    renderer.init({ data: { id: 1, actions: [{ key: 'detail', label: 'Detail', url: '/po/1', method: 'GET' }] }, node: {}, eGridDiv: { ownerDocument: doc } });
    assert.equal(renderer.getGui().tag, 'a');
    assert.equal(renderer.getGui().attrs.href, '/po/1');

    const pinned = new Renderer();
    pinned.init({ data: {}, node: { rowPinned: 'bottom' }, eGridDiv: { ownerDocument: doc } });
    assert.equal(pinned.getGui().tag, 'span', 'the totals row shows no arrow');
});

test('grid boot and flush CSS wire the merged checkbox and arrow cell', () => {
    const grid = read('resources/js/grid/adasi-ag-grid.js');
    const css = read('resources/css/flush/grid.css');
    assert.match(grid, /selectionColumnDef: buildSelectionColumnDef\(buildSelectionDrillOverrides\(\{ drillKey, hostEl: container, i18n, doc, win \}\)\)/);
    assert.match(grid, /inSelectionColumn: selectable/);
    assert.match(css, /\.ag-cell\.ui-ag-cell-select-drill \.ag-cell-value \{\s*display: flex;/);
});

test('AdasiDrillNavigate handles same-origin plain left click while ctrl/middle click stays native', () => {
    const drillCalls = [];
    const makeNode = (tag) => {
        const listeners = new Map();
        const attrs = {};
        return {
            tag,
            attrs,
            children: [],
            className: '',
            setAttribute(k, v) { attrs[k] = String(v); },
            getAttribute(k) { return attrs[k] ?? null; },
            appendChild(c) { this.children.push(c); },
            addEventListener(type, fn) {
                if (!listeners.has(type)) listeners.set(type, []);
                listeners.get(type).push(fn);
            },
            dispatch(type, extra = {}) {
                const evt = { button: 0, metaKey: false, ctrlKey: false, shiftKey: false, altKey: false, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...extra };
                for (const fn of listeners.get(type) || []) fn(evt);
                return evt;
            },
        };
    };
    const doc = { createElement: (t) => makeNode(t), querySelector: () => null };
    const win = {
        AdasiDrillNavigate: (url, opts) => drillCalls.push({ url, opts }),
        AdasiNavigateUrl: () => { throw new Error('Expected AdasiDrillNavigate over AdasiNavigateUrl'); },
    };
    const rowData = {
        id: '10',
        cells: { pr_number: { raw: 'PR-10', formatted: 'PR-10' } },
        actions: [{ key: 'detail', label: 'Details', url: '/purchasing/requisitions/abc', method: 'GET' }],
    };

    const link = createDrillCellElement({ rowData, drillKey: 'detail', doc, win });
    assert.equal(link.tag, 'a');

    const plain = link.dispatch('click');
    assert.equal(plain.defaultPrevented, true);
    assert.equal(drillCalls.length, 1);
    assert.equal(drillCalls[0].url, '/purchasing/requisitions/abc');
    assert.deepEqual(drillCalls[0].opts, { label: 'PR-10', replaceAtChildDepth: true });

    const ctrl = link.dispatch('click', { ctrlKey: true });
    const middle = link.dispatch('click', { button: 1 });
    assert.equal(ctrl.defaultPrevented, false);
    assert.equal(middle.defaultPrevented, false);
    assert.equal(drillCalls.length, 1);
});

test('setRecordDetailHandler renders universal drill button when no server detail link exists and skips totals rows', () => {
    const hostEl = { querySelector: () => null };
    const opened = [];
    setRecordDetailHandler(hostEl, (rowNode, btn, opts) => opened.push({ rowNode, btn, opts }));

    const makeNode = (tag) => {
        const listeners = new Map();
        const attrs = {};
        return {
            tag,
            attrs,
            children: [],
            className: '',
            setAttribute(k, v) { attrs[k] = String(v); },
            getAttribute(k) { return attrs[k] ?? null; },
            appendChild(c) { this.children.push(c); },
            addEventListener(type, fn) {
                if (!listeners.has(type)) listeners.set(type, []);
                listeners.get(type).push(fn);
            },
            dispatch(type, extra = {}) {
                const evt = { button: 0, metaKey: false, ctrlKey: false, shiftKey: false, altKey: false, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...extra };
                for (const fn of listeners.get(type) || []) fn(evt);
                return evt;
            },
        };
    };
    const doc = { createElement: (t) => makeNode(t), querySelector: () => null };
    const rowData = { id: '42', cells: { col: { raw: 'Item 42', formatted: 'Item 42' } }, actions: [] };
    const btn = createDrillCellElement({ rowData, rowNode: { data: rowData }, drillKey: null, hostEl, doc, win: {} });
    assert.equal(btn.tag, 'button');
    assert.equal(btn.getAttribute('data-ag-drill'), 'record-detail');

    const evt = btn.dispatch('click', { ctrlKey: true });
    assert.equal(evt.defaultPrevented, true);
    assert.equal(opened.length, 1);
    assert.deepEqual(opened[0].opts, { newTab: true });

    const totalsEl = createDrillCellElement({ rowData: { id: '__adasi_totals__', cells: {} }, drillKey: null, hostEl, doc, win: {} });
    assert.equal(totalsEl.tag, 'span');
    assert.equal(totalsEl.getAttribute('aria-hidden'), 'true');
});
