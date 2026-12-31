import test from 'node:test';
import assert from 'node:assert/strict';

import { createAdasiAgGrid } from '../../resources/js/grid/adasi-ag-grid.js';
import { createLocalGridTransport, replaceLocalRows, setGridColumnsVisible } from '../../resources/js/grid/adasi-ag-local.js';
import { resolveGridMode } from '../../resources/js/grid/adasi-ag-records.js';

function createFakeEl(tagName = 'div', attrs = {}) {
    const el = {
        tagName: tagName.toUpperCase(),
        id: attrs.id || '',
        attributes: new Map(Object.entries(attrs)),
        dataset: {},
        children: [],
        parentElement: null,
        hidden: false,
        disabled: false,
        textContent: '',
        className: '',
        style: {
            props: new Map(),
            setProperty(k, v) { this.props.set(k, v); },
            getPropertyValue(k) { return this.props.get(k) || ''; },
            removeProperty(k) { this.props.delete(k); },
        },
        classList: {
            set: new Set(),
            add(...names) { names.forEach((n) => this.set.add(n)); },
            remove(...names) { names.forEach((n) => this.set.delete(n)); },
            toggle(name, force) {
                const on = force === undefined ? !this.set.has(name) : Boolean(force);
                if (on) this.set.add(name);
                else this.set.delete(name);
                return on;
            },
            contains(name) { return this.set.has(name); },
        },
        listeners: new Map(),
        addEventListener(type, fn) {
            if (!this.listeners.has(type)) this.listeners.set(type, new Set());
            this.listeners.get(type).add(fn);
        },
        removeEventListener(type, fn) {
            this.listeners.get(type)?.delete(fn);
        },
        dispatchEvent(evt) {
            this.listeners.get(evt?.type)?.forEach((fn) => fn(evt));
            return true;
        },
        setAttribute(k, v) {
            this.attributes.set(k, String(v));
            if (k === 'id') this.id = String(v);
            if (k.startsWith('data-')) {
                const camel = k.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                this.dataset[camel] = String(v);
            }
        },
        getAttribute(k) { return this.attributes.has(k) ? this.attributes.get(k) : null; },
        hasAttribute(k) { return this.attributes.has(k); },
        removeAttribute(k) { this.attributes.delete(k); },
        appendChild(child) {
            child.parentElement = this;
            this.children.push(child);
            return child;
        },
        replaceChildren(...nodes) {
            this.children = [];
            for (const n of nodes) this.appendChild(n);
        },
        get firstChild() { return this.children[0] || null; },
        removeChild(child) {
            const idx = this.children.indexOf(child);
            if (idx >= 0) this.children.splice(idx, 1);
            return child;
        },
        querySelector(sel) { return this.querySelectorAll(sel)[0] || null; },
        querySelectorAll(sel) {
            const out = [];
            const matchAttr = /^\[([^=\]]+)(?:="([^"]*)")?\]$/.exec(sel.trim());
            const walk = (node) => {
                for (const c of node.children) {
                    if (matchAttr) {
                        const [, key, val] = matchAttr;
                        if (val === undefined ? c.hasAttribute(key) : c.getAttribute(key) === val) out.push(c);
                    }
                    walk(c);
                }
            };
            walk(this);
            return out;
        },
        closest() { return null; },
        matches() { return false; },
    };
    for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, v);
    return el;
}

function createFakeDoc() {
    const doc = {
        documentElement: createFakeEl('html', { lang: 'en' }),
        body: createFakeEl('body'),
        head: createFakeEl('head'),
        createElement: (tag) => createFakeEl(tag),
        querySelector: () => null,
        querySelectorAll: () => [],
        addEventListener() {},
        removeEventListener() {},
    };
    return doc;
}

const sampleColumns = [
    { field: 'material', headerName: 'Material', type: 'text', searchable: true, filter: true, sortable: true },
    { field: 'qty', headerName: 'Qty', type: 'number', filter: true, sortable: true },
];

const sampleRows = [
    { id: '1', cells: { material: { type: 'text', raw: 'S45C Plate', formatted: 'S45C Plate' }, qty: { type: 'number', raw: '20', formatted: '20' } }, actions: [] },
    { id: '2', cells: { material: { type: 'text', raw: 'SUS304 Bar', formatted: 'SUS304 Bar' }, qty: { type: 'number', raw: '5', formatted: '5' } }, actions: [] },
    { id: '3', cells: { material: { type: 'text', raw: 'S45C Round', formatted: 'S45C Round' }, qty: { type: 'number', raw: '12', formatted: '12' } }, actions: [] },
];

test('resolveGridMode accepts local only when dataUrl is empty and initialRows is an array', () => {
    const c1 = createFakeEl('section');
    assert.equal(resolveGridMode({ container: c1, config: { mode: 'local', dataUrl: '', initialRows: [] } }), 'local');

    const c2 = createFakeEl('section');
    assert.equal(resolveGridMode({ container: c2, config: { mode: 'local', dataUrl: '/api/items', initialRows: [] } }), 'paginated');

    const c3 = createFakeEl('section');
    assert.equal(resolveGridMode({ container: c3, config: { mode: 'local', dataUrl: '', initialRows: null } }), 'paginated');
});

test('createLocalGridTransport filters, sorts, updates status bar, announces changes, and never fetches', async () => {
    const doc = createFakeDoc();
    const container = createFakeEl('section', { id: 'localItems' });
    const footerEl = createFakeEl('footer', { 'data-adasi-grid-footer': '' });
    container.appendChild(footerEl);

    let lastRowData = [];
    let lastEmpty = null;
    const announcements = [];
    const loadedEvents = [];
    container.addEventListener('adasi:ag-grid:loaded', (e) => loadedEvents.push(e.detail));

    const state = { page: 1, perPage: 25, total: 0, lastPage: 1, from: 0, to: 0, sort: [], filters: {}, search: '', destroyed: false, qbeTimer: null };
    const transport = createLocalGridTransport({
        container,
        gridId: 'localItems',
        columns: sampleColumns,
        columnMetaMap: Object.fromEntries(sampleColumns.map((c) => [c.field, c])),
        config: {
            initialRows: sampleRows,
            localTruncated: true,
            localFullListUrl: '/purchasing/items',
            localFullListLabel: 'View all items',
        },
        state,
        i18n: {
            local: {
                summary: ':total records',
                filtered: 'Showing :shown of :total records',
                no_match: 'No records match the current filter',
                truncated: 'Showing first :count records',
                view_all: 'Open full list',
            },
        },
        footerEl,
        doc,
        win: { CustomEvent },
        getGridApi: () => ({
            setGridOption(key, val) {
                if (key === 'rowData') lastRowData = val;
            },
        }),
        showErrorState() {},
        clearErrorState() {},
        syncEmptyState(flag) { lastEmpty = flag; },
        syncBulkBar() {},
        announce(msg) { announcements.push(msg); },
    });

    await transport.reload({ resetPage: true });
    assert.equal(lastRowData.length, 3);
    assert.equal(lastEmpty, false);
    assert.equal(footerEl.hidden, false);
    assert.equal(footerEl.querySelector('[data-adasi-grid-local-summary]'), null);
    assert.equal(footerEl.querySelector('[data-adasi-grid-local-truncated]').textContent, 'Showing first 3 records');
    assert.equal(loadedEvents.length, 1);

    // Filter + sort locally (screen-reader announcement preserved, no visible count line)
    state.search = 's45c';
    state.sort = [{ col: 'qty', dir: 'asc' }];
    await transport.reload({ resetPage: true });
    assert.deepEqual(lastRowData.map((r) => r.id), ['3', '1']);
    assert.equal(footerEl.querySelector('[data-adasi-grid-local-summary]'), null);
    assert.equal(announcements.at(-1), 'Showing 2 of 3 records');

    // Zero matches triggers empty state while keeping truncation link visible
    state.search = 'unmatched-xyz';
    await transport.reload({ resetPage: true });
    assert.equal(lastRowData.length, 0);
    assert.equal(lastEmpty, true);
    assert.equal(footerEl.hidden, false);
    assert.equal(footerEl.querySelector('[data-adasi-grid-local-summary]'), null);
});

test('createLocalGridTransport shows error state on invalid non-array initialRows payload', async () => {
    const doc = createFakeDoc();
    const container = createFakeEl('section', { id: 'badLocal' });
    const footerEl = createFakeEl('footer');
    let errorShown = null;

    const transport = createLocalGridTransport({
        container,
        gridId: 'badLocal',
        config: { initialRows: 'not-an-array' },
        state: { destroyed: false, filters: {}, sort: [], search: '' },
        i18n: { states: { error_message: 'Bad payload' } },
        footerEl,
        doc,
        win: { CustomEvent },
        getGridApi: () => null,
        showErrorState(msg) { errorShown = msg; },
        clearErrorState() {},
        syncEmptyState() {},
        syncBulkBar() {},
        announce() {},
    });

    await transport.reload();
    assert.equal(errorShown, 'Bad payload');
    assert.equal(footerEl.hidden, true);
});

test('createAdasiAgGrid mounts local mode with autoHeight, zero fetch calls, and table.local.no_match copy', async () => {
    const doc = createFakeDoc();
    const container = createFakeEl('section', { id: 'detailLocal', 'data-adasi-ag-grid': '' });
    const viewport = createFakeEl('div', { 'data-adasi-ag-grid-viewport': '' });
    const footer = createFakeEl('footer', { 'data-adasi-grid-footer': '' });
    const empty = createFakeEl('div', { 'data-adasi-grid-empty': '' });
    const emptyTitle = createFakeEl('p', { 'data-adasi-grid-empty-title': '' });
    const emptyDesc = createFakeEl('p', { 'data-adasi-grid-empty-description': '' });
    const clearBtn = createFakeEl('button', { 'data-adasi-grid-clear-filters': '' });
    empty.appendChild(emptyTitle);
    empty.appendChild(emptyDesc);
    empty.appendChild(clearBtn);
    container.appendChild(viewport);
    container.appendChild(empty);
    container.appendChild(footer);

    let fetchCalls = 0;
    let capturedOptions = null;
    let currentRows = [];
    let pinnedBottom = null;

    const controller = createAdasiAgGrid(container, {
        doc,
        win: { CustomEvent },
        mode: 'local',
        variant: 'detail',
        dataUrl: '',
        height: 'auto',
        columns: sampleColumns,
        initialRows: sampleRows,
        initialTotals: { item: { type: 'text', formatted: 'Total (filtered)' } },
        i18n: {
            local: {
                summary: ':total records',
                filtered: 'Showing :shown of :total records',
                no_match: 'Custom local no match',
            },
            states: {
                empty_title: 'No items yet',
            },
        },
        fetchImpl: async () => {
            fetchCalls++;
            throw new Error('Local mode must never call fetch');
        },
        createGridImpl: (_el, opts) => {
            capturedOptions = opts;
            currentRows = opts.rowData || [];
            pinnedBottom = opts.pinnedBottomRowData;
            return {
                setGridOption(k, v) {
                    if (k === 'rowData') currentRows = v;
                    if (k === 'pinnedBottomRowData') pinnedBottom = v;
                },
                getFilterModel: () => ({}),
                setFilterModel: () => {},
                getColumnState: () => [],
                destroy: () => {},
            };
        },
    });

    assert.equal(controller.mode, 'local');
    assert.equal(capturedOptions.domLayout, 'autoHeight');
    assert.deepEqual(pinnedBottom, []);
    assert.equal(fetchCalls, 0);
    assert.equal(currentRows.length, 3);

    controller.setSearch('non-existent');
    await new Promise((r) => setTimeout(r, 10));
    assert.equal(fetchCalls, 0);
    assert.equal(currentRows.length, 0);
    assert.equal(emptyTitle.textContent, 'Custom local no match');
    assert.equal(clearBtn.hidden, false);

    controller.destroy();
});

test('createLocalGridTransport routes plain left-click on truncated full-list link through AdasiNavigateUrl', async () => {
    const doc = createFakeDoc();
    const container = createFakeEl('section', { id: 'localNav' });
    const footerEl = createFakeEl('footer', { 'data-adasi-grid-footer': '' });
    container.appendChild(footerEl);

    const navigated = [];
    const win = {
        CustomEvent,
        AdasiNavigateUrl(url) {
            navigated.push(url);
        },
    };

    const transport = createLocalGridTransport({
        container,
        gridId: 'localNav',
        columns: sampleColumns,
        columnMetaMap: Object.fromEntries(sampleColumns.map((c) => [c.field, c])),
        config: {
            initialRows: sampleRows,
            localTruncated: true,
            localFullListUrl: '/purchasing/items?po=1',
            localFullListLabel: 'Open full list',
        },
        state: { page: 1, perPage: 25, total: 0, lastPage: 1, from: 0, to: 0, sort: [], filters: {}, search: '', destroyed: false, qbeTimer: null },
        i18n: { local: { summary: ':total', truncated: 'First :count', view_all: 'Open full list' } },
        footerEl,
        doc,
        win,
        getGridApi: () => ({ setGridOption() {} }),
        showErrorState() {},
        clearErrorState() {},
        syncEmptyState() {},
        syncBulkBar() {},
        announce() {},
    });

    await transport.reload({ resetPage: true });
    const findLink = (node) => {
        if (node.tagName === 'A') return node;
        for (const c of node.children || []) {
            const hit = findLink(c);
            if (hit) return hit;
        }
        return null;
    };
    const link = findLink(footerEl);
    assert.ok(link, 'expected truncated full-list anchor element');

    let prevented = false;
    link.dispatchEvent({
        type: 'click',
        button: 0,
        defaultPrevented: false,
        metaKey: false,
        ctrlKey: false,
        shiftKey: false,
        altKey: false,
        preventDefault() { prevented = true; },
    });
    assert.equal(prevented, true);
    assert.deepEqual(navigated, ['/purchasing/items?po=1']);

    // Ctrl-click must fall through to native browser new-tab navigation.
    let ctrlPrevented = false;
    link.dispatchEvent({
        type: 'click',
        button: 0,
        defaultPrevented: false,
        metaKey: false,
        ctrlKey: true,
        shiftKey: false,
        altKey: false,
        preventDefault() { ctrlPrevented = true; },
    });
    assert.equal(ctrlPrevented, false);
    assert.equal(navigated.length, 1);
});

test('replaceLocalRows feeds page-held rows to a live local grid only', () => {
    const applied = [];
    const transport = { applyPaginatedPayload: (payload) => applied.push(payload) };
    const rows = [{ id: 'a', cells: {} }, { id: 'b', cells: {} }];

    assert.equal(replaceLocalRows({ mode: 'local', destroyed: false, transport }, { rows }), true);
    assert.equal(replaceLocalRows({ mode: 'local', destroyed: false, transport }, rows), true);
    assert.deepEqual(applied, [{ data: rows }, { data: rows }]);

    // Server-backed grids, destroyed grids, and malformed payloads are refused without touching the transport.
    assert.equal(replaceLocalRows({ mode: 'paginated', destroyed: false, transport }, { rows }), false);
    assert.equal(replaceLocalRows({ mode: 'local', destroyed: true, transport }, { rows }), false);
    assert.equal(replaceLocalRows({ mode: 'local', destroyed: false, transport }, { rows: 'x' }), false);
    assert.equal(applied.length, 2);
});

test('setGridColumnsVisible forwards clean field keys and tolerates a missing grid api', () => {
    const calls = [];
    const gridApi = { setColumnsVisible: (keys, visible) => calls.push([keys, visible]) };

    assert.equal(setGridColumnsVisible(gridApi, ['company_ref_price', '', null, 'company_ref_delta'], 1), true);
    assert.equal(setGridColumnsVisible(gridApi, 'company_ref_price', false), true);
    assert.deepEqual(calls, [[['company_ref_price', 'company_ref_delta'], true], [['company_ref_price'], false]]);

    assert.equal(setGridColumnsVisible(gridApi, []), false);
    assert.equal(setGridColumnsVisible(null, ['company_ref_price']), false);
    assert.equal(calls.length, 2);
});
