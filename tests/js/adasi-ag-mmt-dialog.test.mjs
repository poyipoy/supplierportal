import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createMmtDialogController, resolveMmtTarget } from '../../resources/js/grid/adasi-ag-mmt-dialog.js';
import { classifyRowCommands } from '../../resources/js/grid/adasi-ag-row-commands.js';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

class FakeEl {
    constructor(tag = 'div') {
        this.tagName = tag.toUpperCase();
        this.attrs = new Map();
        this.children = [];
        this.listeners = new Map();
        this.textContent = '';
        this.className = '';
    }
    setAttribute(k, v) { this.attrs.set(k, String(v)); }
    getAttribute(k) { return this.attrs.has(k) ? this.attrs.get(k) : null; }
    addEventListener(type, fn) { this.listeners.set(type, fn); }
    appendChild(child) { this.children.push(child); return child; }
    replaceChildren() { this.children = []; }
    click() { this.listeners.get('click')?.(); }
    focus() { FakeEl.focused = this; }
}

function harness() {
    const els = {
        dialog: new FakeEl('dialog'), open: new FakeEl('button'), prev: new FakeEl('button'), next: new FakeEl('button'),
        detail: new FakeEl('button'), actionsHost: new FakeEl(), actionsTrigger: new FakeEl('button'), actionsMenu: new FakeEl('ul'),
    };
    els.dialog.open = false;
    els.dialog.showModal = () => { els.dialog.open = true; };
    els.dialog.close = () => { els.dialog.open = false; };
    els.actionsMenu.hidePopover = () => {};
    els.dialog.querySelector = (sel) => ({
        '[data-mmt-prev]': els.prev, '[data-mmt-next]': els.next, '[data-mmt-open-detail]': els.detail, '[data-mmt-actions-host]': els.actionsHost,
    })[sel] || null;
    els.actionsHost.querySelector = (sel) => (sel === '[data-ui-dropdown-trigger]' ? els.actionsTrigger : els.actionsMenu);
    const workspace = { querySelector: (sel) => (sel === '[data-mmt-dialog]' ? els.dialog : null) };
    const container = { querySelector: (sel) => (sel === '[data-adasi-grid-mmt-open]' ? els.open : null) };
    return { els, workspace, container };
}

const row = (id, extra = {}) => ({
    id,
    meta: { mmt_url: `/po/${id}/satellite`, mmt_ref: `PO/${id}` },
    actions: [
        { key: 'detail', label: 'Detail', url: `/po/${id}`, method: 'GET' },
        { key: 'print_pdf', label: 'Print PDF', url: `/po/${id}/pdf`, method: 'GET', icon: 'printer' },
    ],
    ...extra,
});

function fakeGrid(rows) {
    const nodes = rows.map((data, rowIndex) => ({ data, rowIndex, rowPinned: null, selected: false, setSelected(v) { this.selected = v; } }));
    return {
        nodes,
        getRowNode: (id) => nodes.find((n) => String(n.data.id) === id) || null,
        getDisplayedRowCount: () => nodes.length,
        getDisplayedRowAtIndex: (i) => nodes[i] || null,
        ensureIndexVisible() {},
    };
}

function setup(rows) {
    const { els, workspace, container } = harness();
    const api = fakeGrid(rows);
    const loaded = [];
    const ran = [];
    const doc = { createElement: (tag) => new FakeEl(tag) };
    const ctrl = createMmtDialogController({
        container, mmtWorkspaceEl: workspace, i18n: { mmt_dialog: { no_actions: 'No actions available' } }, doc, win: {},
        getGridApi: () => api, drillKey: 'detail', classify: classifyRowCommands,
        loadSatellite: (r) => loaded.push(r.id), runAction: (action, r) => ran.push(`${action.key}:${r.id}`),
        listen: (el, type, fn) => el?.addEventListener(type, fn),
    });
    return { ctrl, els, api, loaded, ran };
}

test('resolveMmtTarget accepts exactly one checked row that has a safe satellite URL', () => {
    assert.equal(resolveMmtTarget([]), null);
    assert.equal(resolveMmtTarget([row(1), row(2)]), null);
    assert.equal(resolveMmtTarget([{ id: 3, meta: {} }]), null);
    assert.equal(resolveMmtTarget([{ id: 4, meta: { mmt_url: 'javascript:alert(1)' } }]), null);
    assert.equal(resolveMmtTarget([row(5)])?.id, 5);
});

test('the toolbar command enables only for one checked row and opens the dialog with its satellite', () => {
    const { ctrl, els, loaded } = setup([row(1), row(2), row(3)]);
    ctrl.syncSelection([]);
    assert.equal(els.open.getAttribute('aria-disabled'), 'true');
    els.open.click();
    assert.equal(els.dialog.open, false, 'a disabled command never opens the dialog');

    ctrl.syncSelection([row(1), row(2)]);
    assert.equal(els.open.getAttribute('aria-disabled'), 'true');

    ctrl.syncSelection([row(2)]);
    assert.equal(els.open.getAttribute('aria-disabled'), 'false');
    els.open.click();
    assert.equal(els.dialog.open, true);
    assert.deepEqual(loaded, [2]);
    assert.equal(els.prev.getAttribute('aria-disabled'), 'false');
    assert.equal(els.next.getAttribute('aria-disabled'), 'false');
    assert.equal(els.detail.getAttribute('aria-disabled'), 'false');
});

test('Previous / Next move the check to the neighbouring row and stop at the edges', () => {
    const { ctrl, els, api, loaded } = setup([row(1), row(2)]);
    ctrl.syncSelection([row(1)]);
    els.open.click();
    assert.equal(els.prev.getAttribute('aria-disabled'), 'true');

    els.next.click();
    assert.deepEqual(loaded, [1, 2]);
    assert.deepEqual(api.nodes.map((n) => n.selected), [false, true]);
    assert.equal(els.next.getAttribute('aria-disabled'), 'true');
    assert.equal(FakeEl.focused, els.next);

    els.next.click();
    assert.deepEqual(loaded, [1, 2], 'no further row past the last one');
});

test('Open Detail and row actions close the dialog and run server-authorized actions', () => {
    const { ctrl, els, ran } = setup([row(7)]);
    ctrl.syncSelection([row(7)]);
    els.open.click();

    const labels = els.actionsMenu.children.map((li) => li.children[0].children.at(-1).textContent);
    assert.deepEqual(labels, ['Detail', 'Print PDF']);
    assert.equal(els.actionsTrigger.getAttribute('aria-disabled'), 'false');

    els.actionsMenu.children[1].children[0].click();
    assert.equal(els.dialog.open, false);
    assert.deepEqual(ran, ['print_pdf:7']);

    els.open.click();
    els.detail.click();
    assert.deepEqual(ran, ['print_pdf:7', 'detail:7']);
});

test('a row without actions shows a no-actions note and disables the Actions menu', () => {
    const { ctrl, els } = setup([{ id: 9, meta: { mmt_url: '/po/9/satellite' }, actions: [] }]);
    ctrl.syncSelection([{ id: 9, meta: { mmt_url: '/po/9/satellite' }, actions: [] }]);
    els.open.click();
    assert.equal(els.actionsMenu.children[0].textContent, 'No actions available');
    assert.equal(els.actionsTrigger.getAttribute('aria-disabled'), 'true');
    assert.equal(els.detail.getAttribute('aria-disabled'), 'true');
});

test('the MMT workspace renders a labelled dialog instead of a split pane', () => {
    const blade = read('resources/views/components/ui/mmt-workspace.blade.php');
    const grid = read('resources/views/components/ui/ag-grid.blade.php');
    assert.match(blade, /<dialog[\s\S]*aria-labelledby="\{\{ \$dialogTitleId \}\}"[\s\S]*data-mmt-dialog/);
    assert.match(blade, /role="toolbar"/);
    assert.match(blade, /data-server-tabs-container\s+data-mmt-satellite/);
    assert.doesNotMatch(blade, /x-ui\.splitter|data-mmt-resizable|data-mmt-master-pane/);
    assert.match(grid, /@if\(\$isInforUnified && filled\(\$mmtWorkspaceSelector\)\)[\s\S]*?data-adasi-grid-mmt-open/);
});
