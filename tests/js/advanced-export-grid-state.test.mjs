import test from 'node:test';
import assert from 'node:assert/strict';
import { createAdvancedExport } from '../../resources/js/advanced-export.js';
import { mapGridStateToExportFilters, resolveExportTrigger, visibleFocusTarget } from '../../resources/js/advanced-export-grid.js';
import { createColumnState, transitionColumns, serializeColumns } from '../../resources/js/export-column-designer.js';

const catalog = [
    { key: 'po_number', label: 'PO Number', default: true, required: true },
    { key: 'status', label: 'Status', default: true, required: false },
];
const definition = () => ({
    export_key: 'purchasing.po', supports_columns: true, supports_presets: true, formats: ['xlsx', 'csv'], columns: catalog,
    filters: [{ name: 'status', type: 'select' }, { name: 'search', type: 'text' }, { name: 'supplier_id', type: 'supplier' }, { name: 'start_date', type: 'date' }, { name: 'end_date', type: 'date' }],
});
const response = (data, status = 200) => ({ status, ok: status >= 200 && status < 300, json: async () => data });

test('grid criteria map to export filters only through the declared map', () => {
    const map = {
        status: 'status',
        po_number: { name: 'po_number', ops: ['contains'] },
        supplier: { name: 'supplier_id', multiple: true },
        created_at: { from: 'start_date', to: 'end_date' },
        '@param:tab': false,
        '@param:scope': 'supplier_id',
    };
    const { values, unmapped } = mapGridStateToExportFilters({
        search: ' 001 ',
        extraParams: { tab: 'unpaid', scope: 'aB3x', empty: '' },
        filters: {
            status: { op: 'eq', val: 'active' },
            po_number: { op: 'contains', val: 'PO/05' },
            supplier: { op: 'in', values: ['a', 'b'] },
            created_at: { op: 'between', val: '2026-01-01', val_to: '2026-01-31' },
            remark: { op: 'contains', val: 'x' },
        },
    }, map);

    assert.deepEqual(values, {
        search: '001', supplier_id: ['a', 'b'], status: 'active', po_number: 'PO/05', start_date: '2026-01-01', end_date: '2026-01-31',
    });
    assert.deepEqual(unmapped, [{ kind: 'filter', key: 'remark' }]);
});

test('operators the export cannot reproduce stay unmapped instead of widening the file', () => {
    const map = { status: 'status', created_at: { from: 'start_date', to: 'end_date' } };
    const cases = [
        [{ status: { op: 'contains', val: 'act' } }, 'string targets default to eq/in only'],
        [{ status: { op: 'in', values: ['a', 'b'] } }, 'multi-value needs multiple:true'],
        [{ created_at: { op: 'gt', val: '2026-01-01' } }, 'strict range is not inclusive'],
        [{ created_at: { op: 'between', val: '2026-01-01' } }, 'half-open between'],
        [{ status: { op: 'empty' } }, 'empty/not_empty have no export filter'],
    ];
    for (const [filters, why] of cases) {
        const { values, unmapped } = mapGridStateToExportFilters({ filters }, map);
        assert.deepEqual(values, {}, why);
        assert.equal(unmapped.length, 1, why);
    }
    const single = mapGridStateToExportFilters({ filters: { status: { op: 'in', values: ['active'] } } }, map);
    assert.deepEqual(single.values, { status: 'active' });
    const gte = mapGridStateToExportFilters({ filters: { created_at: { op: 'gte', val: '2026-02-01' } } }, map);
    assert.deepEqual(gte.values, { start_date: '2026-02-01' });
});

test('known export filters gate search, params and column criteria', () => {
    const known = new Set(['status']);
    const { values, unmapped } = mapGridStateToExportFilters(
        { search: 'x', extraParams: { supplier_id: 'aB' }, filters: { status: { op: 'eq', val: 'active' } } },
        { status: 'status' },
        known,
    );
    assert.deepEqual(values, { status: 'active' });
    assert.deepEqual(unmapped.map((u) => u.kind), ['search', 'param']);
    assert.deepEqual(mapGridStateToExportFilters({ search: 'x' }, { '@search': false }).unmapped, [{ kind: 'search', key: '@search' }]);
    assert.deepEqual(mapGridStateToExportFilters({ search: 'x' }, { '@search': 'q' }).values, { q: 'x' });
});

test('external triggers resolve by export key; inline roots never reach into the document', () => {
    const external = { id: 'quick' };
    const doc = { querySelector: (sel) => (sel === '[data-export-quick][data-export-for="purchasing.po"]' ? external : null) };
    const root = (mode) => ({ dataset: { exportKey: 'purchasing.po', exportTriggers: mode }, querySelector: () => null });
    assert.equal(resolveExportTrigger(root('external'), doc, 'data-export-quick'), external);
    assert.equal(resolveExportTrigger(root('inline'), doc, 'data-export-quick'), null);
    const inside = { id: 'inline' };
    assert.equal(resolveExportTrigger({ dataset: { exportTriggers: 'external' }, querySelector: () => inside }, doc, 'data-export-quick'), inside);
});

test('focus target for a closed menu item is its popover invoker', () => {
    const invoker = { id: 'trigger' };
    const popover = (open) => ({ id: 'gridExportMenu', matches: () => open });
    const doc = { querySelector: (sel) => (sel === '[popovertarget="gridExportMenu"]' ? invoker : null) };
    const item = (open) => ({ closest: () => popover(open) });
    assert.equal(visibleFocusTarget(item(false), doc), invoker);
    const openItem = item(true);
    assert.equal(visibleFocusTarget(openItem, doc), openItem);
    const plain = { closest: () => null };
    assert.equal(visibleFocusTarget(plain, doc), plain);
});

// --- Integration with createAdvancedExport (external triggers + grid state) ---------------------

class Element {
    constructor(doc) { this.ownerDocument = doc; this.listeners = new Map(); this.dataset = {}; this.attributes = new Map(); this.value = ''; this.checked = false; this.disabled = false; this.hidden = false; this.children = []; this.style = { removeProperty() {} }; this.nodes = new Map(); this.lists = new Map(); this.textContent = ''; this.classList = { values: new Set(), contains: (x) => this.classList.values.has(x), add: (x) => this.classList.values.add(x), remove: (x) => this.classList.values.delete(x) }; }
    addEventListener(name, fn) { if (!this.listeners.has(name)) this.listeners.set(name, new Set()); this.listeners.get(name).add(fn); }
    removeEventListener(name, fn) { this.listeners.get(name)?.delete(fn); }
    async emit(name, extra = {}) { const event = { target: this, preventDefault() {}, ...extra }; await Promise.all([...(this.listeners.get(name) || [])].map((fn) => fn(event))); }
    dispatchEvent() {}
    setAttribute(k, v) { this.attributes.set(k, v); }
    getAttribute(k) { return this.attributes.get(k) ?? null; }
    removeAttribute(k) { this.attributes.delete(k); }
    querySelector(k) { if (k === 'span') return null; if (k === '[data-export-busy-icon]') return this.children.find((x) => Object.hasOwn(x.dataset, 'exportBusyIcon')); return this.nodes.get(k) || null; }
    querySelectorAll(k) { return this.lists.get(k) || []; }
    append(x) { this.children.push(x); }
    replaceChildren(...items) { this.children = items; }
    remove() {}
    focus() { this.ownerDocument.activeElement = this; }
    reportValidity() { return true; }
}

function harness({ gridState, gridMap, presets = [] }) {
    const exports = [];
    const doc = { activeElement: null, createElement: () => new Element(doc) };
    const quick = new Element(doc);
    const open = new Element(doc);
    doc.querySelector = (sel) => {
        if (sel === '[data-export-quick][data-export-for="purchasing.po"]') return quick;
        if (sel === '[data-export-open][data-export-for="purchasing.po"]') return open;
        return null;
    };
    const win = {
        location: { href: 'https://portal.test/purchasing/purchase-orders' },
        AbortController,
        fetch: async (url) => response(url.includes('/definitions/') ? definition() : { data: presets }),
        AdasiAgGrid: { get: (id) => (id === '#poGrid' ? { getQueryState: () => gridState, element: null } : null) },
    };
    doc.defaultView = win;
    const root = new Element(doc);
    root.dataset = {
        exportKey: 'purchasing.po', definitionUrl: '/definitions/purchasing.po', presetsUrl: '/presets', presetStoreUrl: '/presets',
        filterSelectors: '{}', initialFilters: '{}', exportTriggers: 'external', exportGridSource: '#poGrid', exportGridMap: JSON.stringify(gridMap),
        exportCopy: JSON.stringify({ failed: 'Failed', invalid_columns: 'Invalid columns', loading: 'Loading', grid_unmapped_filters: 'Not applied: :columns.' }),
    };
    const selectors = ['dialog.ui-native-dialog, .ui-export-designer-modal', '[data-advanced-export-form]', '[data-export-submit]', '[data-export-status]', '[data-export-error]', '[data-export-preset]', '[data-export-format]', '[data-export-preset-name]', '[data-export-default]', '[data-export-save]', '[data-export-update]', '[data-export-delete]', '[data-export-retry]', '.modal-title', '[data-export-grid-warning]'];
    for (const key of selectors) root.nodes.set(key, new Element(doc));
    const form = root.querySelector('[data-advanced-export-form]');
    form.action = 'https://portal.test/purchasing/export/purchase-orders';
    const token = new Element(doc); token.value = 'token'; form.nodes.set('[name="_token"]', token);
    const statusInput = new Element(doc); statusInput.dataset.filterName = 'status';
    const searchInput = new Element(doc); searchInput.dataset.filterName = 'search';
    form.lists.set('[data-filter-name]', [statusInput, searchInput]);
    root.querySelector('[data-export-format]').value = 'xlsx';
    root.querySelector('[data-export-error]').hidden = true;
    const warning = root.querySelector('[data-export-grid-warning]');
    warning.hidden = true;
    const modal = root.querySelector('dialog.ui-native-dialog, .ui-export-designer-modal');
    let shows = 0;
    const modalCtrl = { async show() { shows++; modal.open = true; await modal.emit('adasi:modal-show'); await modal.emit('adasi:modal-shown'); }, async hide() { await modal.emit('adasi:modal-hide'); modal.open = false; await modal.emit('adasi:modal-hidden'); } };
    win.AdasiModal = { getOrCreateInstance: () => modalCtrl };
    win.AdasiAsyncExport = { startExport: async (target, options) => { exports.push(options.body); return true; } };
    let state;
    const designer = { configure(c, selected) { state = createColumnState(c, selected); }, setColumns(columns) { state = transitionColumns(state, { type: 'preset', columns }); }, reset() { state = transitionColumns(state, { type: 'reset' }); }, serialize() { return serializeColumns(state); }, setEnabled() {}, suspend() {}, destroy() {}, focus() {} };
    const api = createAdvancedExport(root, { designer });
    return { api, quick, open, exports, warning, modal, statusInput, preset: root.querySelector('[data-export-preset]'), get shows() { return shows; } };
}

test('Quick Export binds to the menu item in the grid and exports the filters on screen, not the preset filters (D4)', async () => {
    const h = harness({
        gridState: { search: '001', extraParams: {}, filters: { status: { op: 'eq', val: 'active' } } },
        gridMap: { status: 'status' },
        presets: [{ id: 'p1', name: 'Mine', columns: ['po_number'], format: 'csv', filters: { status: 'cancelled' }, is_default: true, scope: 'personal' }],
    });
    await h.quick.emit('click');
    assert.equal(h.exports.length, 1);
    assert.deepEqual(h.exports[0], { status: 'active', search: '001', options: { columns: ['po_number'], format: 'csv' } });
    assert.equal(h.warning.hidden, true);
    h.api.destroy();
});

test('Quick Export with a column filter the export cannot apply opens the designer with a warning instead of exporting', async () => {
    const h = harness({
        gridState: { search: '', extraParams: {}, filters: { remark: { op: 'contains', val: 'urgent' } } },
        gridMap: { status: 'status' },
    });
    await h.quick.emit('click');
    assert.equal(h.exports.length, 0, 'a wider file must not be produced silently');
    assert.equal(h.shows, 1);
    assert.equal(h.warning.hidden, false);
    assert.equal(h.warning.textContent, 'Not applied: remark.');
    h.api.destroy();
});

test('Advanced Export opened from the grid menu starts from the grid filters; preset filters apply only when chosen', async () => {
    const h = harness({
        gridState: { search: '', extraParams: {}, filters: { status: { op: 'eq', val: 'active' }, remark: { op: 'contains', val: 'urgent' } } },
        gridMap: { status: 'status' },
        presets: [{ id: 'p1', name: 'Mine', columns: ['po_number'], format: 'csv', filters: { status: 'cancelled' }, is_default: true, scope: 'personal' }],
    });
    await h.modal.emit('adasi:modal-show', { relatedTarget: h.open });
    assert.equal(h.statusInput.value, 'active');
    assert.equal(h.warning.hidden, false);
    assert.equal(h.warning.textContent, 'Not applied: remark.');

    h.preset.value = 'p1';
    await h.preset.emit('change');
    assert.equal(h.statusInput.value, 'cancelled', 'an explicitly chosen preset applies its own filters');
    h.api.destroy();
});
