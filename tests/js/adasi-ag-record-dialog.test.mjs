import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    createRecordDialogController,
    displayedRecordNodes,
    recordContextLabel,
    recordFields,
    recordPosition,
    resolveRecordTarget,
    serverWindowFromLoaded,
} from '../../resources/js/grid/adasi-ag-record-dialog.js';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

class FakeEl {
    constructor(tag = 'div') {
        this.tagName = tag.toUpperCase();
        this.attrs = new Map();
        this.children = [];
        this.listeners = new Map();
        this.dataset = {};
        this.textContent = '';
        this.className = '';
        this.hidden = false;
    }
    setAttribute(k, v) { this.attrs.set(k, String(v)); }
    getAttribute(k) { return this.attrs.has(k) ? this.attrs.get(k) : null; }
    addEventListener(type, fn) { this.listeners.set(type, fn); }
    fire(type, event = {}) { this.listeners.get(type)?.({ preventDefault() { this.defaultPrevented = true; }, ...event }); }
    appendChild(child) { this.children.push(child); return child; }
    append(...nodes) { this.children.push(...nodes); }
    replaceChildren() { this.children = []; }
    click() { this.fire('click'); }
    focus() { FakeEl.focused = this; }
}

const column = (id, headerName, numeric = false) => ({
    getColId: () => id,
    getColDef: () => ({ field: id, headerName, cellClass: numeric ? 'ui-ag-cell--numeric' : '' }),
});

const COLUMNS = [
    column('ag-Grid-SelectionColumn', ''),
    column('material', 'Material'),
    column('supplier', 'Supplier'),
    column('price', 'Price / kg', true),
];

const row = (id, material, price) => ({
    id,
    cells: {
        material: { formatted: material, subtitle: 'Round' },
        supplier: { formatted: '' },
        price: { raw: price, formatted: `Rp ${price}` },
    },
    actions: [{ key: 'detail', label: 'Detail', url: `/rows/${id}`, method: 'GET' }],
});

function fakeGrid(rows) {
    const nodes = rows.map((data, rowIndex) => ({
        data, rowIndex, rowPinned: null, selected: false,
        isSelected() { return this.selected; },
        setSelected(v) { this.selected = v; },
    }));
    const totals = { data: { id: '__adasi_totals__', cells: {} }, rowIndex: nodes.length, rowPinned: null };
    const all = [...nodes, totals];
    return {
        nodes,
        focused: null,
        getRowNode: (id) => nodes.find((n) => String(n.data.id) === id) || null,
        getDisplayedRowCount: () => all.length,
        getDisplayedRowAtIndex: (i) => all[i] || null,
        getAllDisplayedColumns: () => COLUMNS,
        ensureIndexVisible() {},
        setFocusedCell(rowIndex, colId) { this.focused = [rowIndex, colId]; },
    };
}

function setup(rows, { drillKey = null } = {}) {
    const els = {
        dialog: new FakeEl('dialog'), open: new FakeEl('button'), context: new FakeEl('p'), fields: new FakeEl('dl'),
        empty: new FakeEl('p'), hint: new FakeEl('p'), position: new FakeEl('span'), status: new FakeEl('p'), detail: new FakeEl('button'),
        viewport: new FakeEl(),
    };
    els.position.dataset.template = ':current of :total';
    const nav = ['first', 'previous', 'next', 'last'].map((where) => {
        const btn = new FakeEl('button');
        btn.dataset.recordDialogNav = where;
        return btn;
    });
    els.dialog.open = false;
    els.dialog.showModal = () => { els.dialog.open = true; };
    els.dialog.close = () => { els.dialog.open = false; };
    els.dialog.querySelector = (sel) => ({
        '[data-record-dialog-context]': els.context,
        '[data-record-dialog-fields]': els.fields,
        '[data-record-dialog-empty]': els.empty,
        '[data-record-dialog-window-hint]': els.hint,
        '[data-record-dialog-position]': els.position,
        '[data-record-dialog-status]': els.status,
        '[data-record-dialog-detail]': els.detail,
    })[sel] || null;
    els.dialog.querySelectorAll = (sel) => (sel === '[data-record-dialog-nav]' ? nav : []);
    const container = { querySelector: (sel) => (sel === '[data-adasi-grid-record-open]' ? els.open : null) };
    const api = fakeGrid(rows);
    const ran = [];
    const doc = {
        createElement: (tag) => new FakeEl(tag),
        getElementById: (id) => (id === 'grid-record' ? els.dialog : null),
    };
    const containerListeners = new Map();
    container.addEventListener = (type, fn) => containerListeners.set(type, fn);
    container.fire = (type, detail) => containerListeners.get(type)?.({ detail });
    const ctrl = createRecordDialogController({
        container, viewportEl: els.viewport, gridId: 'grid', doc, win: {}, getGridApi: () => api, drillKey,
        runAction: (action, r) => ran.push(`${action.key}:${r.id}`),
        listen: (el, type, fn) => el?.addEventListener(type, fn),
    });
    const navBtn = (where) => nav.find((btn) => btn.dataset.recordDialogNav === where);
    const pairs = () => els.fields.children.map((wrap) => [wrap.children[0].textContent, wrap.children[1].textContent]);
    return { ctrl, els, api, ran, navBtn, pairs, container };
}

test('resolveRecordTarget takes exactly one checked row and never the totals row', () => {
    assert.equal(resolveRecordTarget([]), null);
    assert.equal(resolveRecordTarget([row(1, 'A', 1), row(2, 'B', 2)]), null);
    assert.equal(resolveRecordTarget([{ id: '__adasi_totals__' }]), null);
    assert.equal(resolveRecordTarget([row(3, 'C', 3)])?.id, 3);
});

test('recordFields follows the displayed columns, keeps subtitles and marks empty values', () => {
    const fields = recordFields(row(1, 'SKD11', '12.500'), [
        { id: 'material', field: 'material', label: 'Material', align: 'left' },
        { id: 'supplier', field: 'supplier', label: 'Supplier', align: 'left' },
        { id: 'price', field: 'price', label: 'Price / kg', align: 'right' },
    ]);
    assert.deepEqual(fields.map((f) => [f.label, f.value, f.numeric]), [
        ['Material', 'SKD11\nRound', false],
        ['Supplier', '—', false],
        ['Price / kg', 'Rp 12.500', true],
    ]);
    assert.equal(recordContextLabel(row(1, 'SKD11', 1), fields), 'SKD11', 'first line of the first visible value');
    assert.equal(recordContextLabel({ meta: { mmt_ref: 'PO/1' } }, fields), 'PO/1');
});

test('displayedRecordNodes skips pinned and totals rows', () => {
    const api = fakeGrid([row(1, 'A', 1), row(2, 'B', 2)]);
    assert.deepEqual(displayedRecordNodes(api).map((n) => n.data.id), [1, 2]);
});

test('the toolbar command opens the checked row as a label / value form', () => {
    const { ctrl, els, pairs } = setup([row(1, 'SKD11', 10), row(2, 'S45C', 20)]);
    assert.equal(els.open.getAttribute('aria-disabled'), 'true');
    ctrl.syncSelection([row(2, 'S45C', 20)]);
    assert.equal(els.open.getAttribute('aria-disabled'), 'false');
    els.open.click();
    assert.equal(els.dialog.open, true);
    assert.equal(els.context.textContent, 'S45C');
    assert.deepEqual(pairs(), [['Material', 'S45C\nRound'], ['Supplier', '—'], ['Price / kg', 'Rp 20']]);
    assert.equal(els.fields.children[2].children[1].className, 'ui-tabular-nums');
    assert.equal(els.position.textContent, '2 of 2', 'totals row is not a record');
    assert.equal(els.hint.hidden, true, 'a complete set has no window hint');
    assert.equal(els.empty.hidden, true);
});

test('without a checked row the toolbar command zooms the last focused row', () => {
    const { ctrl, els, api } = setup([row(1, 'A', 1), row(2, 'B', 2)]);
    ctrl.syncSelection([]);
    assert.equal(els.open.getAttribute('aria-disabled'), 'true');
    els.viewport.fire('focusin', { target: { closest: () => ({ getAttribute: () => '1' }) } });
    assert.equal(els.open.getAttribute('aria-disabled'), 'false');
    els.open.click();
    assert.equal(els.context.textContent, 'B');
    api.nodes[1].rowIndex = null; // the row left the displayed set after a reload
    ctrl.refresh();
    assert.equal(els.dialog.open, false, 'an open zoom on a vanished row closes');
    assert.equal(els.open.getAttribute('aria-disabled'), 'true');
});

test('First / Previous / Next / Last walk the rows, disable at the edges and move the check', () => {
    const { ctrl, els, api, navBtn } = setup([row(1, 'A', 1), row(2, 'B', 2), row(3, 'C', 3)]);
    api.nodes[0].selected = true;
    ctrl.syncSelection([api.nodes[0].data]);
    els.open.click();
    assert.equal(navBtn('first').getAttribute('aria-disabled'), 'true');
    assert.equal(navBtn('previous').getAttribute('aria-disabled'), 'true');
    navBtn('next').click();
    assert.equal(els.context.textContent, 'B');
    assert.deepEqual(api.nodes.map((n) => n.selected), [false, true, false], 'check follows the record');
    assert.equal(els.status.textContent, 'B, 2 of 3');
    navBtn('last').click();
    assert.equal(els.position.textContent, '3 of 3');
    assert.equal(navBtn('next').getAttribute('aria-disabled'), 'true');
    assert.equal(FakeEl.focused, navBtn('previous'), 'focus steps back from the button that just disabled');
    els.dialog.fire('keydown', { key: 'Home' });
    assert.equal(els.context.textContent, 'A');
    els.dialog.fire('keydown', { key: 'PageDown' });
    assert.equal(els.context.textContent, 'B');
});

test('a zoom opened from an unchecked row never checks rows, and closing focuses the last record', () => {
    const { ctrl, els, api, navBtn } = setup([row(1, 'A', 1), row(2, 'B', 2)]);
    assert.equal(ctrl.openNode(api.nodes[0]), true);
    navBtn('next').click();
    assert.deepEqual(api.nodes.map((n) => n.selected), [false, false]);
    els.dialog.fire('adasi:modal-hidden');
    assert.deepEqual(api.focused, [1, 'material'], 'first data column, not the checkbox column');
    assert.equal(ctrl.openNode({ data: { id: '__adasi_totals__' }, rowIndex: 2 }), false);
});

test('Open Detail Page appears only with a drill key and runs the row drill action', () => {
    const plain = setup([row(1, 'A', 1)]);
    assert.equal(plain.els.detail.hidden, true);

    const { ctrl, els, api, ran } = setup([row(1, 'A', 1)], { drillKey: 'detail' });
    assert.equal(els.detail.hidden, false);
    ctrl.openNode(api.nodes[0]);
    assert.equal(els.detail.getAttribute('aria-disabled'), 'false');
    els.detail.click();
    assert.deepEqual(ran, ['detail:1']);
    assert.equal(els.dialog.open, false);
});

test('the grid component renders the zoom only for Infor Unified grids that opt in', () => {
    const grid = read('resources/views/components/ui/ag-grid.blade.php');
    assert.match(grid, /\$hasRecordDialog = \$isInforUnified && \(bool\) \$recordDialog;/);
    assert.match(grid, /\.\.\.\(\$hasRecordDialog \? \['recordDialog' => true\] : \[\]\)/, 'config key only when on, so other grids keep their JSON');
    assert.match(grid, /@if\(\$hasRecordDialog\)\s*<x-ui\.ag-grid-record-dialog :grid-id="\$resolvedId"/);
    assert.match(grid, /data-adasi-grid-record-open/);

    const dialog = read('resources/views/components/ui/ag-grid-record-dialog.blade.php');
    assert.match(dialog, /\$dialogId = \$gridId\.'-record';/);
    assert.match(dialog, /<dl class="ui-ag-record-dialog__fields"/);

    const commands = read('resources/js/grid/adasi-ag-row-commands.js');
    assert.doesNotMatch(commands, /'dblclick'/, 'double-click selects cell text for copying instead of opening the row');
    assert.match(commands, /openPrimaryForRow\(node\.data, cell\) \|\| recordZoom\?\.openNode\(node\)/);

    const module = read('resources/js/grid/adasi-ag-record-dialog.js');
    assert.doesNotMatch(module.replace(/^ \* Strictly zero.*$/m, ''), /innerHTML|outerHTML|insertAdjacentHTML|eval\(/);
});

test('every Price Comparison grid opts in to the record zoom', () => {
    for (const file of ['_inter_supplier_content', '_historical_content', '_historical_pr_mode', '_vs_best_content', '_company_reference_items']) {
        const content = read(`resources/views/purchasing/comparison/${file}.blade.php`);
        const grids = content.match(/<x-ui\.ag-grid\n[\s\S]*?(?:\/>|>)/g) || [];
        assert.ok(grids.length > 0, file);
        for (const grid of grids) assert.match(grid, /\n\s+record-dialog\n/, `${file}: ${grid.split('\n')[1]}`);
    }
});

test('server grids report the record number in the whole result, local grids the displayed set', () => {
    assert.equal(serverWindowFromLoaded({ mode: 'local', pagination: { page: 1, per_page: 9, total: 9 } }), null);
    assert.equal(serverWindowFromLoaded({ mode: 'records', pagination: null }), null);
    assert.deepEqual(serverWindowFromLoaded({ mode: 'records', pagination: { from: 41, total: 15498 } }), { offset: 40, total: 15498 });
    assert.deepEqual(serverWindowFromLoaded({ mode: 'paginated', pagination: { page: 3, per_page: 25, total: 70 } }), { offset: 50, total: 70 });
    assert.deepEqual(recordPosition(2, 9, { offset: 40, total: 15498 }), { current: 43, total: 15498 });
    assert.deepEqual(recordPosition(0, 3), { current: 1, total: 3 });
    assert.equal(recordPosition(-1, 3), null);

    const { ctrl, els, api, navBtn, container } = setup([row(1, 'A', 1), row(2, 'B', 2)]);
    container.fire('adasi:ag-grid:loaded', { mode: 'records', pagination: { from: 101, total: 500 } });
    ctrl.openNode(api.nodes[1]);
    assert.equal(els.position.textContent, '102 of 500');
    assert.equal(els.hint.hidden, false, 'last loaded row, more records after it');
    container.fire('adasi:ag-grid:records-sync', { offset: 200, pending: true });
    navBtn('previous').click();
    assert.equal(els.position.textContent, '101 of 500', 'a pending window move is ignored');
    container.fire('adasi:ag-grid:records-sync', { offset: 200, pending: false });
    navBtn('next').click();
    assert.equal(els.position.textContent, '202 of 500');
    els.hint.textContent = 'More records are outside the loaded rows.';
    assert.equal(els.hint.hidden, false);
    navBtn('previous').click();
    navBtn('next').click();
    assert.equal(els.status.textContent, 'B, 202 of 500. More records are outside the loaded rows.');
});
