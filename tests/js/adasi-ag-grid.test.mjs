import test from 'node:test';
import assert from 'node:assert/strict';
import { computePageWindow, createAdasiAgPager } from '../../resources/js/grid/adasi-ag-pager.js';
import {
    mapAgFilterModelToGridFilters,
    mapColumnStateToGridSort,
    serializeGridQueryParams,
    syncQbeFilterChips,
} from '../../resources/js/grid/adasi-ag-qbe.js';
import {
    buildColumnDefs,
    createAdasiAgGrid,
    shouldIgnoreGridShortcut,
    suppressGridTabTrap,
} from '../../resources/js/grid/adasi-ag-grid.js';
import { readExternalFilterBarState } from '../../resources/js/grid/adasi-ag-columns.js';
import {
    isContainerInHiddenTabPanel,
    resolveVisiblePrimaryGridId,
} from '../../resources/js/grid/adasi-ag-interactions.js';

function createDomHarness() {
    class El {
        constructor(tagName) {
            this.tagName = String(tagName).toUpperCase();
            this.attrs = new Map();
            this.dataset = {};
            this.children = [];
            this.parentNode = null;
            this.listeners = new Map();
            this.className = '';
            this.textContent = '';
            this.value = '';
            this.id = '';
            this.hidden = false;
            this.disabled = false;
            this.open = false;
            this.style = {
                setProperty: () => {},
                removeProperty: () => {},
            };
            this.classList = {
                add: (...names) => {
                    const set = new Set(this.className.split(/\s+/).filter(Boolean));
                    names.forEach((n) => set.add(n));
                    this.className = [...set].join(' ');
                },
                remove: (...names) => {
                    const set = new Set(this.className.split(/\s+/).filter(Boolean));
                    names.forEach((n) => set.delete(n));
                    this.className = [...set].join(' ');
                },
                toggle: (name, force) => {
                    if (force === true) this.classList.add(name);
                    else if (force === false) this.classList.remove(name);
                    else if (this.classList.contains(name)) this.classList.remove(name);
                    else this.classList.add(name);
                },
                contains: (name) => this.className.split(/\s+/).includes(name),
            };
        }
        setAttribute(k, v) {
            this.attrs.set(String(k), String(v));
            if (k === 'id') this.id = String(v);
            if (k.startsWith('data-')) {
                const camel = k.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                this.dataset[camel] = String(v);
            }
        }
        getAttribute(k) { return this.attrs.has(String(k)) ? this.attrs.get(String(k)) : null; }
        hasAttribute(k) { return this.attrs.has(String(k)); }
        removeAttribute(k) { this.attrs.delete(String(k)); }
        appendChild(child) {
            child.parentNode = this;
            this.children.push(child);
            return child;
        }
        append(...nodes) {
            for (const n of nodes) this.appendChild(n);
        }
        insertBefore(child, ref) {
            child.parentNode = this;
            const idx = this.children.indexOf(ref);
            if (idx === -1) this.children.push(child);
            else this.children.splice(idx, 0, child);
            return child;
        }
        removeChild(child) {
            const idx = this.children.indexOf(child);
            if (idx !== -1) this.children.splice(idx, 1);
            child.parentNode = null;
        }
        remove() {
            this.parentNode?.removeChild(this);
        }
        replaceChildren(...nodes) {
            this.children = [];
            for (const n of nodes) this.appendChild(n);
        }
        addEventListener(type, fn) {
            if (!this.listeners.has(type)) this.listeners.set(type, []);
            this.listeners.get(type).push(fn);
        }
        removeEventListener(type, fn) {
            const list = this.listeners.get(type);
            if (!list) return;
            this.listeners.set(type, list.filter((f) => f !== fn));
        }
        dispatchEvent(evt) {
            for (const fn of this.listeners.get(evt.type) || []) fn(evt);
        }
        matches(selector) {
            return selector.split(',').some((part) => {
                const s = part.trim();
                if (s.startsWith('[') && s.endsWith(']')) {
                    const inner = s.slice(1, -1);
                    const eq = inner.indexOf('=');
                    if (eq === -1) return this.hasAttribute(inner);
                    const k = inner.slice(0, eq);
                    const v = inner.slice(eq + 1).replace(/^["']|["']$/g, '');
                    return this.getAttribute(k) === v;
                }
                if (s.startsWith('.')) return this.classList.contains(s.slice(1));
                if (s.startsWith('#')) return this.id === s.slice(1);
                return this.tagName === s.toUpperCase();
            });
        }
        closest(selector) {
            let cur = this;
            while (cur) {
                if (cur.matches(selector)) return cur;
                cur = cur.parentNode;
            }
            return null;
        }
        querySelectorAll(selector) {
            const out = [];
            const walk = (node) => {
                for (const c of node.children) {
                    if (c.matches(selector)) out.push(c);
                    walk(c);
                }
            };
            walk(this);
            return out;
        }
        querySelector(selector) {
            return this.querySelectorAll(selector)[0] || null;
        }
    }

    const rootEl = new El('html');
    rootEl.dataset.density = 'comfortable';
    rootEl.dataset.theme = 'light';
    const body = new El('body');
    const docListeners = new Map();

    const doc = {
        documentElement: rootEl,
        head: new El('head'),
        body,
        createElement: (tag) => new El(tag),
        querySelector: (sel) => body.querySelector(sel),
        querySelectorAll: (sel) => body.querySelectorAll(sel),
        addEventListener: (type, fn) => {
            if (!docListeners.has(type)) docListeners.set(type, []);
            docListeners.get(type).push(fn);
        },
        removeEventListener: (type, fn) => {
            docListeners.set(type, (docListeners.get(type) || []).filter((f) => f !== fn));
        },
        emitKeydown: (event) => {
            for (const fn of docListeners.get('keydown') || []) fn(event);
        },
        dispatchEvent: (event) => {
            for (const fn of docListeners.get(event.type) || []) fn(event);
        },
    };

    return { doc, El, body, rootEl };
}

test('computePageWindow matches PaginationViewTest exact sequence rules', () => {
    assert.deepEqual(computePageWindow(8, 20), [1, null, 7, 8, 9, null, 20]);
    assert.deepEqual(computePageWindow(4, 9), [1, 2, 3, 4, 5, null, 9]);
    assert.deepEqual(computePageWindow(2, 4), [1, 2, 3, 4]);
    assert.deepEqual(computePageWindow(1, 1), [1]);
});

test('external ADASI pager hides on total=0, omits ul.pagination on single page, and renders full controls on multi-page', () => {
    const { doc } = createDomHarness();
    const footerEl = doc.createElement('footer');
    let selectedPage = null;
    let selectedSize = null;
    let enhancedSelect = null;

    const pager = createAdasiAgPager({
        footerEl,
        gridId: 'poGrid',
        doc,
        win: { AdasiSelect: { enhance: (el) => { enhancedSelect = el; }, sync: () => {} } },
        onPageChange: (p) => { selectedPage = p; },
        onPageSizeChange: (s) => { selectedSize = s; },
    });

    // total === 0 hides entire footer
    pager.render({ page: 1, perPage: 25, total: 0, lastPage: 1, from: 0, to: 0 });
    assert.equal(footerEl.hidden, true);
    assert.equal(footerEl.querySelectorAll('ul').length, 0);

    // single page keeps summary + select, hides ul.pagination
    pager.render({ page: 1, perPage: 25, total: 12, lastPage: 1, from: 1, to: 12 });
    assert.equal(footerEl.hidden, false);
    assert.equal(footerEl.querySelector('.ui-pagination__summary').textContent, 'Showing 1 to 12 of 12 results');
    assert.equal(footerEl.querySelectorAll('ul').length, 0);
    assert.equal(enhancedSelect, pager.getSelectElement());

    // multi-page renders ul.pagination > li.page-item > .page-link
    pager.render({ page: 2, perPage: 25, total: 120, lastPage: 5, from: 26, to: 50 });
    assert.equal(footerEl.querySelectorAll('ul').length, 1);
    const page3Btn = footerEl.querySelector('[data-ag-page="3"]');
    assert.ok(page3Btn);
    page3Btn.dispatchEvent({ type: 'click' });
    assert.equal(selectedPage, 3);

    pager.getSelectElement().value = '50';
    pager.getSelectElement().dispatchEvent({ type: 'change' });
    assert.equal(selectedSize, 50);
});

test('QBE filter mapping, multi-sort capping, and query serialization match PR-03 GridRequest contract', () => {
    const filters = mapAgFilterModelToGridFilters({
        po_number: { filterType: 'text', type: 'contains', filter: 'PO/2026' },
        total_idr: { filterType: 'number', type: 'inRange', filter: 1000, filterTo: 5000 },
        eta: { filterType: 'date', type: 'greaterThanOrEqual', dateFrom: '2026-12-01 00:00:00' },
        notes: { filterType: 'text', type: 'blank' },
        'bad-col!': { filterType: 'text', type: 'contains', filter: 'drop table' },
    }, {
        eta: { type: 'date', filter: 'date' },
    });

    assert.deepEqual(filters, {
        po_number: { op: 'contains', val: 'PO/2026' },
        total_idr: { op: 'between', val: '1000', val_to: '5000' },
        eta: { op: 'gte', val: '2026-12-01' },
        notes: { op: 'empty' },
    });

    const sort = mapColumnStateToGridSort([
        { colId: 'c4', sort: 'asc', sortIndex: 3 },
        { colId: 'c2', sort: 'desc', sortIndex: 1 },
        { colId: 'c1', sort: 'asc', sortIndex: 0 },
        { colId: 'c3', sort: 'desc', sortIndex: 2 },
    ]);
    assert.deepEqual(sort, [
        { col: 'c1', dir: 'asc' },
        { col: 'c2', dir: 'desc' },
        { col: 'c3', dir: 'desc' },
    ]);

    const qs = serializeGridQueryParams({
        mode: 'paginated',
        page: 2,
        perPage: 50,
        sort,
        filters,
        search: 'Alpha Steel',
        extraParams: { status: 'active', page: '999' },
    });

    assert.equal(qs.get('mode'), 'paginated');
    assert.equal(qs.get('page'), '2');
    assert.equal(qs.get('per_page'), '50');
    assert.equal(qs.get('search'), 'Alpha Steel');
    assert.equal(qs.get('status'), 'active');
    assert.equal(qs.get('sort[0][col]'), 'c1');
    assert.equal(qs.get('sort[0][dir]'), 'asc');
    assert.equal(qs.get('sort[2][col]'), 'c3');
    assert.equal(qs.get('filters[po_number][op]'), 'contains');
    assert.equal(qs.get('filters[po_number][val]'), 'PO/2026');
    assert.equal(qs.get('filters[total_idr][op]'), 'between');
    assert.equal(qs.get('filters[total_idr][val_to]'), '5000');
    assert.equal(qs.get('filters[eta][val]'), '2026-12-01');
    assert.equal(qs.get('filters[notes][op]'), 'empty');
});

test('syncQbeFilterChips renders removable QBE chips without disturbing external domain chips', () => {
    const { doc } = createDomHarness();
    const host = doc.createElement('div');
    const domainChip = doc.createElement('span');
    domainChip.className = 'ui-filter-chip';
    domainChip.textContent = 'Period: Nov 2026';
    host.appendChild(domainChip);

    let removedCol = null;
    syncQbeFilterChips({
        chipsHostEl: host,
        activeFilters: { po_number: { op: 'contains', val: 'PO/11' } },
        columnLabels: { po_number: 'PO Number' },
        doc,
        onRemoveFilter: (col) => { removedCol = col; },
    });

    assert.equal(host.children.includes(domainChip), true);
    const qbeChip = host.querySelector('[data-ag-qbe-chip="po_number"]');
    assert.ok(qbeChip);
    qbeChip.querySelector('.ui-filter-chip__remove').dispatchEvent({ type: 'click' });
    assert.equal(removedCol, 'po_number');
});

test('non-trapping Tab and global shortcut guards respect IME, inputs, modals, and popovers', () => {
    assert.equal(suppressGridTabTrap({ event: { key: 'Tab' }, editing: false }), true);
    assert.equal(suppressGridTabTrap({ event: { key: 'Tab' }, editing: true }), false);
    assert.equal(suppressGridTabTrap({ event: { key: 'ArrowDown' }, editing: false }), false);

    assert.equal(shouldIgnoreGridShortcut({ key: 'f', isComposing: true }, null), true);
    assert.equal(shouldIgnoreGridShortcut({ key: 'f', ctrlKey: true }, null), true);
    assert.equal(shouldIgnoreGridShortcut({ key: 'f', target: { tagName: 'INPUT' } }, null), true);
    assert.equal(shouldIgnoreGridShortcut({ key: 'f', target: { tagName: 'SELECT' } }, null), true);
    assert.equal(shouldIgnoreGridShortcut({ key: 'f', target: { tagName: 'TEXTAREA' } }, null), true);
    assert.equal(shouldIgnoreGridShortcut({ key: 'f', target: { tagName: 'DIV', isContentEditable: true } }, null), true);
    assert.equal(shouldIgnoreGridShortcut({ key: 'f', target: { tagName: 'DIV' } }, { querySelector: (s) => (s === 'dialog[open]' ? {} : null) }), true);
    assert.equal(shouldIgnoreGridShortcut({ key: 'f', target: { tagName: 'DIV' } }, { querySelector: (s) => (s === '[popover]:popover-open' ? {} : null) }), true);
    assert.equal(shouldIgnoreGridShortcut({ key: 'f', target: { tagName: 'DIV' } }, { querySelector: () => null }), false);
});

test('createAdasiAgGrid handles paginated fetch, AbortController cancellation, QBE debounce, 401/419 handoff, MMT sync, and InfiniteRowModel', async () => {
    const { doc, body } = createDomHarness();

    const makeGridContainer = (id, mode = 'paginated') => {
        const section = doc.createElement('section');
        section.id = id;
        section.setAttribute('data-adasi-ag-grid', '');
        section.setAttribute('data-grid-variant', 'detail');
        section.setAttribute('data-grid-mode', mode);

        const viewport = doc.createElement('div');
        viewport.setAttribute('data-adasi-ag-grid-viewport', '');
        const footer = doc.createElement('footer');
        footer.setAttribute('data-adasi-grid-footer', '');
        const live = doc.createElement('div');
        live.setAttribute('data-adasi-grid-live', '');
        const progress = doc.createElement('progress');
        progress.setAttribute('data-adasi-grid-progress', '');
        const errBox = doc.createElement('div');
        errBox.setAttribute('data-adasi-grid-error', '');
        const errMsg = doc.createElement('p');
        errMsg.setAttribute('data-adasi-grid-error-message', '');
        errBox.appendChild(errMsg);
        const emptyBox = doc.createElement('div');
        emptyBox.setAttribute('data-adasi-grid-empty', '');
        const bulkBar = doc.createElement('div');
        bulkBar.setAttribute('data-adasi-grid-bulk-bar', '');
        const bulkCount = doc.createElement('span');
        bulkCount.setAttribute('data-adasi-grid-bulk-count', '');
        bulkBar.appendChild(bulkCount);

        section.appendChild(viewport);
        section.appendChild(footer);
        section.appendChild(live);
        section.appendChild(progress);
        section.appendChild(errBox);
        section.appendChild(emptyBox);
        section.appendChild(bulkBar);
        body.appendChild(section);
        return { section, footer, live, progress, errBox, emptyBox, bulkBar, bulkCount };
    };

    // 1. Detail variant attaches .ui-col-data-name ONLY to nameColumn; Index variant never does
    const detailDefs = buildColumnDefs([{ field: 'material_name', headerName: 'Material', nameColumn: true }], { variant: 'detail', doc });
    const indexDefs = buildColumnDefs([{ field: 'material_name', headerName: 'Material', nameColumn: true }], { variant: 'index', doc });
    assert.match(detailDefs[0].cellClass, /\bui-col-data-name\b/);
    assert.equal(indexDefs[0].cellClass, undefined);

    // 2. Paginated lifecycle with fake AG Grid API + AbortController verification
    const dom1 = makeGridContainer('pagGrid', 'paginated');
    const fetchedUrls = [];
    const abortedSignals = [];
    let capturedGridOptions = null;
    const gridOptionStore = {};
    let currentColState = [{ colId: 'po_number', sort: 'asc', sortIndex: 0 }];
    let currentFilterModel = {};
    let selectedRows = [];

    const fakeCreateGrid = (_el, opts) => {
        capturedGridOptions = opts;
        return {
            setGridOption(k, v) { gridOptionStore[k] = v; },
            getColumnState: () => currentColState,
            applyColumnState: ({ state }) => { currentColState = state; return true; },
            resetColumnState: () => { currentColState = []; },
            getFilterModel: () => currentFilterModel,
            setFilterModel: (m) => { currentFilterModel = m || {}; },
            getSelectedRows: () => selectedRows,
            deselectAll: () => { selectedRows = []; },
            destroy: () => {},
        };
    };

    let responseMode = 'ok';
    let sessionExpiredCount = 0;
    const fakeWin = {
        requestAnimationFrame: (fn) => fn(),
        AdasiSessionSync: { handleActionResponse: () => { sessionExpiredCount += 1; } },
    };

    const grid = createAdasiAgGrid(dom1.section, {
        doc,
        win: fakeWin,
        createGridImpl: fakeCreateGrid,
        themeBase: { withParams: (p) => ({ params: p }) },
        dataUrl: '/grid/purchase-orders',
        selectable: true,
        columns: [
            { field: 'po_number', headerName: 'PO Number', type: 'link', filter: 'text' },
            { field: 'total_idr', headerName: 'Total', type: 'money', filter: 'number' },
        ],
        fetchImpl: async (url, init) => {
            fetchedUrls.push(url);
            init?.signal?.addEventListener?.('abort', () => abortedSignals.push(url));
            if (responseMode === '419') return { ok: false, status: 419 };
            if (responseMode === '500') return { ok: false, status: 500 };
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    data: [{ id: 'po-1', cells: { po_number: { type: 'link', formatted: 'PO/01', href: '/po/1' } }, meta: { selectable: true }, actions: [] }],
                    pagination: { page: 1, per_page: 25, total: 1, last_page: 1, from: 1, to: 1 },
                    totals: { total_idr: { type: 'money', raw: '1000.00', formatted: 'Rp 1.000' } },
                }),
            };
        },
    });

    await new Promise((r) => setTimeout(r, 10));
    assert.equal(fetchedUrls.length, 1);
    assert.match(fetchedUrls[0], /mode=paginated/);
    assert.equal(gridOptionStore.rowData.length, 1);
    assert.equal(gridOptionStore.pinnedBottomRowData[0].id, '__adasi_totals__');
    assert.equal(dom1.errBox.hidden, true);
    assert.equal(dom1.emptyBox.hidden, true);

    // Selection updates bulk bar and polite live region
    selectedRows = [{ id: 'po-1' }];
    capturedGridOptions.onSelectionChanged();
    assert.equal(dom1.bulkBar.hidden, false);
    assert.equal(dom1.bulkCount.textContent, '1 selected');
    assert.equal(dom1.live.textContent, '1 rows selected');

    // Column state API for PR-05
    assert.deepEqual(grid.getColumnState(), [{ colId: 'po_number', sort: 'asc', sortIndex: 0 }]);
    assert.equal(grid.applyColumnState({ state: [{ colId: 'po_number', width: 200 }] }), true);

    // 419 hands off cleanly to session-sync without showing generic error banner
    responseMode = '419';
    await grid.reload();
    assert.equal(sessionExpiredCount, 1);
    assert.equal(dom1.errBox.hidden, true);

    // 500 shows error alert banner
    responseMode = '500';
    await grid.reload();
    assert.equal(dom1.errBox.hidden, false);

    grid.destroy();

    // 3. InfiniteRowModel datasource test
    const dom2 = makeGridContainer('infGrid', 'infinite');
    let infOptions = null;
    const infGrid = createAdasiAgGrid(dom2.section, {
        doc,
        win: fakeWin,
        createGridImpl: (_el, opts) => {
            infOptions = opts;
            return {
                setGridOption: () => {},
                purgeInfiniteCache: () => {},
                destroy: () => {},
            };
        },
        themeBase: { withParams: (p) => ({ params: p }) },
        dataUrl: '/grid/audit-logs',
        mode: 'infinite',
        columns: [{ field: 'event', headerName: 'Event', type: 'text' }],
        fetchImpl: async (url) => {
            assert.match(url, /mode=infinite/);
            assert.match(url, /start_row=0/);
            assert.match(url, /end_row=25/);
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    data: [{ id: 'log-1', cells: { event: { type: 'text', formatted: 'login' } }, meta: {}, actions: [] }],
                    pagination: { page: 1, per_page: 25, total: 1, last_page: 1, from: 1, to: 1 },
                    infinite: { start_row: 0, end_row: 25, last_row: 1 },
                    totals: {},
                }),
            };
        },
    });

    assert.equal(infOptions.rowModelType, 'infinite');
    let callbackResult = null;
    await infOptions.datasource.getRows({
        startRow: 0,
        endRow: 25,
        successCallback: (rows, lastRow) => { callbackResult = { rows, lastRow }; },
        failCallback: () => { throw new Error('Should not fail'); },
    });
    assert.equal(callbackResult.rows.length, 1);
    assert.equal(callbackResult.lastRow, 1);

    infGrid.destroy();
});

test('createAdasiAgGrid debounces QBE filters, aborts stale in-flight requests, syncs MMT satellite, and opens Smart Panel', async () => {
    const { doc, body } = createDomHarness();

    // Build enclosing MMT workspace
    const mmt = doc.createElement('div');
    mmt.setAttribute('data-mmt-workspace', '');
    mmt.setAttribute('data-mmt-satellite-target', '#mmtSat');
    const activeRef = doc.createElement('span');
    activeRef.setAttribute('data-mmt-active-ref', '');
    const satPane = doc.createElement('div');
    satPane.id = 'mmtSat';
    satPane.setAttribute('data-mmt-satellite', '');
    satPane.setAttribute('data-server-tabs-container', '');

    const section = doc.createElement('section');
    section.id = 'mmtGrid';
    section.setAttribute('data-adasi-ag-grid', '');
    section.setAttribute('data-grid-variant', 'index');
    const viewport = doc.createElement('div');
    viewport.setAttribute('data-adasi-ag-grid-viewport', '');
    const footer = doc.createElement('footer');
    footer.setAttribute('data-adasi-grid-footer', '');
    const live = doc.createElement('div');
    live.setAttribute('data-adasi-grid-live', '');
    section.appendChild(viewport);
    section.appendChild(footer);
    section.appendChild(live);

    mmt.appendChild(section);
    mmt.appendChild(activeRef);
    mmt.appendChild(satPane);
    body.appendChild(mmt);

    let capturedOpts = null;
    let activeFilterModel = {};
    const mmtNavCalls = [];
    const smartPanelCalls = [];
    const abortedUrls = [];
    const startedUrls = [];
    let firstResolver = null;

    const fakeWin = {
        location: { origin: 'http://localhost' },
        requestAnimationFrame: (fn) => fn(),
        AdasiServerTabs: { navigate: (sel, url) => mmtNavCalls.push({ sel, url }) },
        AdasiSmartPanel: { open: (url) => smartPanelCalls.push(url) },
    };

    const grid = createAdasiAgGrid(section, {
        doc,
        win: fakeWin,
        autoLoad: false,
        createGridImpl: (_el, opts) => {
            capturedOpts = opts;
            return {
                setGridOption: () => {},
                getColumnState: () => [],
                getFilterModel: () => activeFilterModel,
                getDisplayedRowAtIndex: (idx) => idx === 0
                    ? { data: { id: 'po-99', meta: { mmt_url: '/po/99/satellite', mmt_ref: 'PO/2026/0099' } } }
                    : null,
                destroy: () => {},
            };
        },
        themeBase: { withParams: (p) => ({ params: p }) },
        dataUrl: '/grid/mmt-po',
        columns: [{ field: 'po_number', headerName: 'PO Number', type: 'text', filter: 'text' }],
        fetchImpl: (url, init) => {
            startedUrls.push(url);
            init?.signal?.addEventListener?.('abort', () => abortedUrls.push(url));
            if (startedUrls.length === 1) {
                return new Promise((resolve) => { firstResolver = resolve; });
            }
            return Promise.resolve({
                ok: true,
                status: 200,
                json: async () => ({
                    data: [],
                    pagination: { page: 1, per_page: 25, total: 0, last_page: 1, from: 0, to: 0 },
                    totals: {},
                }),
            });
        },
    });

    // Trigger first in-flight request, then immediately reload -> first request MUST be aborted!
    const p1 = grid.reload();
    const p2 = grid.reload();
    await p2;
    assert.equal(abortedUrls.length, 1);
    firstResolver?.({ ok: true, status: 200, json: async () => ({ data: [], pagination: { page: 1, per_page: 25, total: 0, last_page: 1 } }) });
    await p1;

    // QBE filter change debounces 300ms (burst of 2 changes -> 1 request with final value)
    const beforeQbeCount = startedUrls.length;
    activeFilterModel = { po_number: { filterType: 'text', type: 'contains', filter: 'PO/1' } };
    capturedOpts.onFilterChanged({ api: { getFilterModel: () => activeFilterModel } });
    activeFilterModel = { po_number: { filterType: 'text', type: 'contains', filter: 'PO/123' } };
    capturedOpts.onFilterChanged({ api: { getFilterModel: () => activeFilterModel } });
    await new Promise((r) => setTimeout(r, 360));
    assert.equal(startedUrls.length, beforeQbeCount + 1);
    assert.match(startedUrls.at(-1), /filters%5Bpo_number%5D%5Bval%5D=PO%2F123/);

    // MMT keyboard focus sync debounces 180ms and loads satellite URL
    capturedOpts.onCellFocused({
        rowIndex: 0,
        rowPinned: null,
        api: { getDisplayedRowAtIndex: () => ({ data: { id: 'po-99', meta: { mmt_url: '/po/99/satellite', mmt_ref: 'PO/2026/0099' } } }) },
    });
    await new Promise((r) => setTimeout(r, 220));
    assert.equal(activeRef.textContent, 'PO/2026/0099');
    assert.equal(mmtNavCalls.length, 1);
    assert.equal(mmtNavCalls[0].sel, '#mmtSat');
    assert.match(mmtNavCalls[0].url, /\/po\/99\/satellite$/);

    // Row Smart Panel drillback validates URL & calls AdasiSmartPanel.open
    grid.openSmartPanel('/context-panel/purchase-order/po-99');
    grid.openSmartPanel('javascript:alert(1)');
    assert.deepEqual(smartPanelCalls, ['/context-panel/purchase-order/po-99']);

    grid.destroy();
});

test('regression: initialSort, nameless filter-bar search, popover key suppression, unique pager label, QBE toggle filter preservation, and concurrent InfiniteRowModel blocks', async () => {
    const { doc, body } = createDomHarness();

    // 1. initialSort maps onto colDefs and infinite mode sets debounceMs = 300
    const sortedDefs = buildColumnDefs(
        [
            { field: 'po_number', headerName: 'PO Number', type: 'text', filter: 'text' },
            { field: 'created_at', headerName: 'Created', type: 'date', filter: 'date' },
        ],
        {
            mode: 'infinite',
            initialSort: [{ col: 'po_number', dir: 'desc' }, { col: 'created_at', dir: 'asc' }],
            doc,
        }
    );
    assert.equal(sortedDefs[0].sort, 'desc');
    assert.equal(sortedDefs[0].sortIndex, 0);
    assert.equal(sortedDefs[1].sort, 'asc');
    assert.equal(sortedDefs[1].sortIndex, 1);
    assert.equal(sortedDefs[0].filterParams.debounceMs, 300);

    // 2. readExternalFilterBarState reads nameless <input type="search"> and [data-filter-param]
    const filterBar = doc.createElement('search');
    const searchInput = doc.createElement('input');
    searchInput.setAttribute('type', 'search');
    searchInput.id = 'filter_po_number';
    searchInput.value = 'PO/2026/0005';
    const statusSel = doc.createElement('select');
    statusSel.setAttribute('data-filter-param', 'status');
    statusSel.value = 'active';
    filterBar.appendChild(searchInput);
    filterBar.appendChild(statusSel);
    assert.deepEqual(readExternalFilterBarState(filterBar), {
        search: 'PO/2026/0005',
        extraParams: { status: 'active' },
    });

    // 3. Popover & dropdown trigger key suppression prevents AG Grid hijacking ArrowDown inside kebab menus
    const openMenuTarget = { closest: (sel) => (sel === '[popover]:popover-open' ? {} : null) };
    const triggerTarget = { closest: (sel) => (sel === '[data-ui-dropdown-trigger]' ? {} : null) };
    assert.equal(suppressGridTabTrap({ event: { key: 'ArrowDown', target: openMenuTarget }, editing: false }), true);
    assert.equal(suppressGridTabTrap({ event: { key: 'Escape', target: openMenuTarget }, editing: false }), true);
    assert.equal(suppressGridTabTrap({ event: { key: 'ArrowDown', target: triggerTarget }, editing: false }), true);

    // 4. Unique pager landmark label when gridTitle is provided
    const footer = doc.createElement('footer');
    const pager = createAdasiAgPager({ footerEl: footer, gridId: 'poGrid', gridTitle: 'Purchase Orders', doc });
    pager.render({ page: 1, perPage: 25, total: 50, lastPage: 2, from: 1, to: 25 });
    assert.equal(footer.querySelector('nav').getAttribute('aria-label'), 'Purchase Orders — Table pagination');
    pager.destroy();

    // 5. QBE toggle preserves active filter model & chips (never wipes active QBE filters)
    const section = doc.createElement('section');
    section.id = 'qbeKeepGrid';
    section.setAttribute('data-adasi-ag-grid', '');
    const qbeBtn = doc.createElement('button');
    qbeBtn.setAttribute('data-adasi-grid-qbe-toggle', '');
    qbeBtn.setAttribute('aria-pressed', 'true');
    const chipsEl = doc.createElement('div');
    chipsEl.setAttribute('data-adasi-grid-qbe-chips', '');
    const viewport = doc.createElement('div');
    viewport.setAttribute('data-adasi-ag-grid-viewport', '');
    const fEl = doc.createElement('footer');
    fEl.setAttribute('data-adasi-grid-footer', '');
    const live = doc.createElement('div');
    live.setAttribute('data-adasi-grid-live', '');
    section.appendChild(qbeBtn);
    section.appendChild(chipsEl);
    section.appendChild(viewport);
    section.appendChild(fEl);
    section.appendChild(live);
    body.appendChild(section);

    let filterModel = { status: { filterType: 'text', type: 'equals', filter: 'active' } };
    let restoredModel = null;
    let fakeOpts = null;
    const qbeGrid = createAdasiAgGrid(section, {
        doc,
        win: { requestAnimationFrame: (fn) => fn() },
        autoLoad: false,
        qbeOpen: true,
        createGridImpl: (_el, opts) => {
            fakeOpts = opts;
            return {
                setGridOption(key) {
                    // Simulate real AG Grid resetting filters when columnDefs change
                    if (key === 'columnDefs') {
                        filterModel = {};
                        fakeOpts.onFilterChanged({ api: { getFilterModel: () => filterModel } });
                    }
                },
                getColumnState: () => [{ colId: 'status', width: 140 }],
                applyColumnState: () => true,
                getFilterModel: () => filterModel,
                setFilterModel: (m) => { filterModel = m || {}; restoredModel = filterModel; },
                destroy: () => {},
            };
        },
        themeBase: { withParams: (p) => ({ params: p }) },
        dataUrl: '/grid/qbe-keep',
        columns: [{ field: 'status', headerName: 'Status', type: 'status', filter: 'select' }],
    });
    fakeOpts.onFilterChanged({ api: { getFilterModel: () => filterModel } });
    assert.deepEqual(qbeGrid.getQueryState().filters, { status: { op: 'eq', val: 'active' } });
    qbeGrid.setQbeVisible(false);
    assert.deepEqual(restoredModel, { status: { filterType: 'text', type: 'equals', filter: 'active' } });
    assert.deepEqual(qbeGrid.getQueryState().filters, { status: { op: 'eq', val: 'active' } });
    assert.equal(qbeBtn.getAttribute('aria-label'), null);
    qbeGrid.destroy();

    // 6. InfiniteRowModel concurrent sibling blocks in the same generation MUST NOT abort each other
    const infSection = doc.createElement('section');
    infSection.id = 'infConcurrentGrid';
    infSection.setAttribute('data-adasi-ag-grid', '');
    infSection.setAttribute('data-grid-mode', 'infinite');
    const infVp = doc.createElement('div');
    infVp.setAttribute('data-adasi-ag-grid-viewport', '');
    const infFooter = doc.createElement('footer');
    infFooter.setAttribute('data-adasi-grid-footer', '');
    const infLive = doc.createElement('div');
    infLive.setAttribute('data-adasi-grid-live', '');
    infSection.appendChild(infVp);
    infSection.appendChild(infFooter);
    infSection.appendChild(infLive);
    body.appendChild(infSection);

    let infOpts = null;
    let pinnedBottom = null;
    const infAborts = [];
    const resolvers = [];
    const infGrid = createAdasiAgGrid(infSection, {
        doc,
        win: { requestAnimationFrame: (fn) => fn() },
        mode: 'infinite',
        pageSize: 10,
        dataUrl: '/grid/inf-concurrent',
        columns: [{ field: 'event', headerName: 'Event', type: 'text' }],
        themeBase: { withParams: (p) => ({ params: p }) },
        createGridImpl: (_el, opts) => {
            infOpts = opts;
            return {
                setGridOption(k, v) { if (k === 'pinnedBottomRowData') pinnedBottom = v; },
                purgeInfiniteCache: () => {},
                destroy: () => {},
            };
        },
        fetchImpl: (url, init) => {
            init?.signal?.addEventListener?.('abort', () => infAborts.push(url));
            return new Promise((resolve) => { resolvers.push({ url, resolve }); });
        },
    });

    const b1Results = [];
    const b2Results = [];
    const pBlock1 = infOpts.datasource.getRows({
        startRow: 0,
        endRow: 10,
        successCallback: (rows, lastRow) => b1Results.push({ rows, lastRow }),
        failCallback: () => { throw new Error('Block 1 should not fail'); },
    });
    const pBlock2 = infOpts.datasource.getRows({
        startRow: 10,
        endRow: 20,
        successCallback: (rows, lastRow) => b2Results.push({ rows, lastRow }),
        failCallback: () => { throw new Error('Block 2 should not fail'); },
    });

    assert.equal(infAborts.length, 0, 'Concurrent sibling blocks must never abort each other');
    resolvers[0].resolve({
        ok: true,
        status: 200,
        json: async () => ({
            data: [{ id: '1', cells: { event: { type: 'text', formatted: 'E1' } }, meta: {}, actions: [] }],
            pagination: { page: 1, per_page: 10, total: 20, last_page: 2 },
            infinite: { start_row: 0, end_row: 10, last_row: 20 },
            totals: { event: { type: 'text', formatted: 'Total 20' } },
        }),
    });
    resolvers[1].resolve({
        ok: true,
        status: 200,
        json: async () => ({
            data: [{ id: '11', cells: { event: { type: 'text', formatted: 'E11' } }, meta: {}, actions: [] }],
            pagination: { page: 2, per_page: 10, total: 20, last_page: 2 },
            infinite: { start_row: 10, end_row: 20, last_row: 20 },
            totals: {},
        }),
    });
    await Promise.all([pBlock1, pBlock2]);
    assert.equal(b1Results.length, 1);
    assert.equal(b2Results.length, 1);
    assert.equal(pinnedBottom.length, 1);

    // Reloading bumps generation and clears totals when startRow 0 returns empty totals
    void infGrid.reload({ resetPage: true });
    const pEmpty = infOpts.datasource.getRows({
        startRow: 0,
        endRow: 10,
        successCallback: () => {},
        failCallback: () => {},
    });
    resolvers[2].resolve({
        ok: true,
        status: 200,
        json: async () => ({
            data: [],
            pagination: { page: 1, per_page: 10, total: 0, last_page: 1 },
            infinite: { start_row: 0, end_row: 10, last_row: 0 },
            totals: {},
        }),
    });
    await pEmpty;
    assert.deepEqual(pinnedBottom, []);
    infGrid.destroy();
});

test('external filter-bar chip removal / Clear all reloads grid immediately without duplicate fetches, and switching saved views resets omitted defaults', async () => {
    const { doc, body } = createDomHarness();

    const filterBar = doc.createElement('form');
    filterBar.id = 'poExtBar';
    const searchInput = doc.createElement('input');
    searchInput.setAttribute('type', 'search');
    searchInput.setAttribute('name', 'search');
    searchInput.value = 'PO/001';
    const statusSelect = doc.createElement('select');
    statusSelect.setAttribute('name', 'status');
    statusSelect.value = 'active';
    filterBar.appendChild(searchInput);
    filterBar.appendChild(statusSelect);
    body.appendChild(filterBar);

    const section = doc.createElement('section');
    section.id = 'poFilterSyncGrid';
    section.setAttribute('data-adasi-ag-grid', '');
    const viewport = doc.createElement('div');
    viewport.setAttribute('data-adasi-ag-grid-viewport', '');
    const footer = doc.createElement('footer');
    footer.setAttribute('data-adasi-grid-footer', '');
    const live = doc.createElement('div');
    live.setAttribute('data-adasi-grid-live', '');
    const viewsBtn = doc.createElement('button');
    viewsBtn.setAttribute('data-adasi-grid-views-trigger', '');
    section.appendChild(viewport);
    section.appendChild(footer);
    section.appendChild(live);
    section.appendChild(viewsBtn);
    body.appendChild(section);

    const requestedUrls = [];
    const appliedColumnStates = [];
    const win = {
        innerWidth: 1440,
        innerHeight: 900,
        CSS: { supports: () => true },
        localStorage: {
            getItem: () => null,
            setItem: () => {},
            removeItem: () => {},
        },
    };

    const grid = createAdasiAgGrid(section, {
        doc,
        win,
        dataUrl: '/purchasing/purchase-orders/grid-data',
        tableKey: 'purchasing.purchase_orders',
        filterBarSelector: '#poExtBar',
        pageSize: 25,
        initialSort: [{ col: 'created_at', dir: 'desc' }],
        savedViews: [
            {
                id: 'viewA',
                name: 'View A',
                scope: 'personal',
                is_owner: true,
                can_edit: true,
                can_delete: true,
                state: { page_length: 100, sort: [{ col: 'total_idr', dir: 'desc' }] },
            },
            {
                id: 'viewB',
                name: 'View B (minimal)',
                scope: 'personal',
                is_owner: true,
                can_edit: true,
                can_delete: true,
                state: { columns_visible: ['po_number', 'status', 'actions'] },
            },
        ],
        columns: [
            { field: 'po_number', headerName: 'PO', type: 'link', required: true, pinned: 'left', lockPinned: true },
            { field: 'total_idr', headerName: 'Total', type: 'money' },
            { field: 'status', headerName: 'Status', type: 'status' },
            { field: 'actions', headerName: 'Action', type: 'actions', required: true, pinned: 'right', lockPinned: true },
        ],
        themeBase: { withParams: (p) => ({ params: p }) },
        createGridImpl: () => ({
            setGridOption: () => {},
            getColumnState: () => [],
            applyColumnState: (arg) => { appliedColumnStates.push(arg); return true; },
            getFilterModel: () => ({}),
            setFilterModel: () => {},
            destroy: () => {},
        }),
        fetchImpl: async (url) => {
            const rawUrl = String(url);
            requestedUrls.push(rawUrl);
            const parsedPerPage = Number(new URL(rawUrl, 'http://localhost').searchParams.get('per_page')) || 25;
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    data: [],
                    pagination: { page: 1, per_page: parsedPerPage, total: 0, last_page: 1, from: 0, to: 0 },
                    totals: {},
                }),
            };
        },
    });

    await new Promise((r) => setTimeout(r, 30));
    const initialCount = requestedUrls.length;
    assert.ok(initialCount >= 1);
    assert.match(requestedUrls.at(-1), /status=active/);

    // Simulate filter-bar chip removal (programmatic reset of select + adasi:filter-bar:change event)
    statusSelect.value = '';
    filterBar.dispatchEvent({ type: 'adasi:filter-bar:change', detail: { reason: 'remove', key: 'status' } });
    await new Promise((r) => setTimeout(r, 15));
    assert.equal(requestedUrls.length, initialCount + 1, 'chip removal MUST trigger immediate grid reload');
    assert.doesNotMatch(requestedUrls.at(-1), /status=active/);

    // Duplicate event with identical state MUST NOT double-fetch
    filterBar.dispatchEvent({ type: 'adasi:filter-bar:change', detail: { reason: 'remove', key: 'status' } });
    await new Promise((r) => setTimeout(r, 15));
    assert.equal(requestedUrls.length, initialCount + 1, 'identical filter signature must not double-fetch');

    // Simulate switching from View A (page_length=100, sort=total_idr desc) to View B (omits page_length & sort)
    const selectA = section.querySelector('[data-view-select="viewA"]');
    const selectB = section.querySelector('[data-view-select="viewB"]');
    assert.ok(selectA && selectB);

    selectA.dispatchEvent({ type: 'click' });
    await new Promise((r) => setTimeout(r, 15));
    assert.equal(grid.getQueryState().perPage, 100);
    assert.deepEqual(grid.getQueryState().sort, [{ col: 'total_idr', dir: 'desc' }]);

    selectB.dispatchEvent({ type: 'click' });
    await new Promise((r) => setTimeout(r, 15));
    assert.equal(grid.getQueryState().perPage, 25, 'omitted page_length MUST reset to default');
    assert.deepEqual(grid.getQueryState().sort, [{ col: 'created_at', dir: 'desc' }], 'omitted sort MUST reset to initialSort');

    grid.destroy();
});

test('PR-08: hidden tab grids defer initial fetch until adasi:tab-shown, resolveVisiblePrimaryGridId picks active tab, and setSearch/setExtraParams emit adasi:ag-grid:loaded', async () => {
    const { doc, body } = createDomHarness();

    const makeTabGrid = (tabId, gridId, isHidden, mode = 'paginated') => {
        const pane = doc.createElement('div');
        pane.id = tabId;
        pane.className = 'tab-pane';
        pane.setAttribute('role', 'tabpanel');
        if (isHidden) {
            pane.hidden = true;
            pane.setAttribute('hidden', '');
        }
        const section = doc.createElement('section');
        section.id = gridId;
        section.setAttribute('data-adasi-ag-grid', '');
        section.setAttribute('data-grid-mode', mode);
        const viewport = doc.createElement('div');
        viewport.setAttribute('data-adasi-ag-grid-viewport', '');
        const footer = doc.createElement('footer');
        footer.setAttribute('data-adasi-grid-footer', '');
        const live = doc.createElement('div');
        live.setAttribute('data-adasi-grid-live', '');
        section.append(viewport, footer, live);
        pane.appendChild(section);
        body.appendChild(pane);
        return { pane, section };
    };

    const visibleTab = makeTabGrid('pane-visible', 'visibleTabGrid', false);
    const hiddenTab = makeTabGrid('pane-hidden', 'hiddenTabGrid', true);
    const hiddenInfTab = makeTabGrid('pane-hidden-inf', 'hiddenInfGrid', true, 'infinite');

    assert.equal(isContainerInHiddenTabPanel(visibleTab.section), false);
    assert.equal(isContainerInHiddenTabPanel(hiddenTab.section), true);
    assert.equal(isContainerInHiddenTabPanel(hiddenInfTab.section), true);

    const instancesMap = new Map([
        ['hiddenTabGrid', { id: 'hiddenTabGrid', element: hiddenTab.section }],
        ['visibleTabGrid', { id: 'visibleTabGrid', element: visibleTab.section }],
    ]);
    assert.equal(resolveVisiblePrimaryGridId(instancesMap), 'visibleTabGrid');

    const requestedUrls = [];
    const loadedEvents = [];
    const fakeWin = {
        location: { origin: 'http://localhost' },
        CustomEvent: class FakeCustomEvent {
            constructor(type, init = {}) {
                this.type = type;
                this.detail = init.detail;
                this.bubbles = Boolean(init.bubbles);
            }
        },
    };

    visibleTab.section.addEventListener('adasi:ag-grid:loaded', (e) => loadedEvents.push(e.detail));
    hiddenTab.section.addEventListener('adasi:ag-grid:loaded', (e) => loadedEvents.push(e.detail));
    hiddenInfTab.section.addEventListener('adasi:ag-grid:loaded', (e) => loadedEvents.push(e.detail));

    const makeFetch = (tag) => async (url) => {
        requestedUrls.push({ tag, url: String(url) });
        return {
            ok: true,
            status: 200,
            json: async () => ({
                data: [{ id: `${tag}-1`, cells: { name: { type: 'text', formatted: 'SKD11' } }, meta: {}, actions: [] }],
                pagination: { page: 1, per_page: 25, total: 1, last_page: 1, from: 1, to: 1 },
                infinite: { start_row: 0, end_row: 25, last_row: 1 },
                meta: { tag, summary: { total_rows: 1 } },
                totals: {},
            }),
        };
    };

    const gVisible = createAdasiAgGrid(visibleTab.section, {
        doc,
        win: fakeWin,
        dataUrl: '/grid/visible',
        initialSearch: 'INIT',
        initialExtraParams: { currency: 'USD' },
        columns: [{ field: 'name', headerName: 'Name', type: 'text' }],
        themeBase: { withParams: (p) => ({ params: p }) },
        createGridImpl: () => ({ setGridOption: () => {}, destroy: () => {} }),
        fetchImpl: makeFetch('visible'),
    });

    const gHidden = createAdasiAgGrid(hiddenTab.section, {
        doc,
        win: fakeWin,
        dataUrl: '/grid/hidden',
        columns: [{ field: 'name', headerName: 'Name', type: 'text' }],
        themeBase: { withParams: (p) => ({ params: p }) },
        createGridImpl: () => ({ setGridOption: () => {}, destroy: () => {} }),
        fetchImpl: makeFetch('hidden'),
    });

    let hiddenInfDatasource = null;
    const gHiddenInf = createAdasiAgGrid(hiddenInfTab.section, {
        doc,
        win: fakeWin,
        mode: 'infinite',
        dataUrl: '/grid/hidden-inf',
        columns: [{ field: 'name', headerName: 'Name', type: 'text' }],
        themeBase: { withParams: (p) => ({ params: p }) },
        createGridImpl: (_el, opts) => {
            hiddenInfDatasource = opts.datasource || null;
            return {
                setGridOption: (key, val) => { if (key === 'datasource') hiddenInfDatasource = val; },
                purgeInfiniteCache: () => {},
                destroy: () => {},
            };
        },
        fetchImpl: makeFetch('hidden-inf'),
    });

    await new Promise((r) => setTimeout(r, 20));
    // Only visible tab fetched immediately; both hidden tabs deferred!
    assert.equal(requestedUrls.filter((r) => r.tag === 'visible').length, 1);
    assert.match(requestedUrls[0].url, /search=INIT/);
    assert.match(requestedUrls[0].url, /currency=USD/);
    assert.equal(requestedUrls.filter((r) => r.tag === 'hidden').length, 0, 'hidden paginated tab must not fetch before shown');
    assert.equal(hiddenInfDatasource, null, 'hidden infinite tab must not attach datasource before shown');
    assert.equal(loadedEvents.length, 1);
    assert.equal(loadedEvents[0].gridId, 'visibleTabGrid');
    assert.equal(loadedEvents[0].meta.summary.total_rows, 1);

    // Reveal hidden paginated tab and fire adasi:tab-shown -> fetches once
    hiddenTab.pane.hidden = false;
    hiddenTab.pane.removeAttribute('hidden');
    doc.dispatchEvent({ type: 'adasi:tab-shown', detail: { paneId: 'pane-hidden' } });
    await new Promise((r) => setTimeout(r, 20));
    assert.equal(requestedUrls.filter((r) => r.tag === 'hidden').length, 1);
    // Firing adasi:tab-shown again does NOT duplicate initial load
    doc.dispatchEvent({ type: 'adasi:tab-shown', detail: { paneId: 'pane-hidden' } });
    await new Promise((r) => setTimeout(r, 20));
    assert.equal(requestedUrls.filter((r) => r.tag === 'hidden').length, 1);

    // Reveal hidden infinite tab -> attaches datasource & emits adasi:ag-grid:loaded when getRows runs
    hiddenInfTab.pane.hidden = false;
    hiddenInfTab.pane.removeAttribute('hidden');
    doc.dispatchEvent({ type: 'adasi:tab-shown', detail: { paneId: 'pane-hidden-inf' } });
    assert.ok(hiddenInfDatasource && typeof hiddenInfDatasource.getRows === 'function');
    await hiddenInfDatasource.getRows({
        startRow: 0,
        endRow: 25,
        successCallback: () => {},
        failCallback: () => { throw new Error('unexpected fail'); },
    });
    assert.equal(loadedEvents.some((e) => e.gridId === 'hiddenInfGrid' && e.mode === 'infinite'), true);

    // setSearch & setExtraParams trigger reloaded fetches with updated query parameters
    gVisible.setSearch('SKD61', { reload: true });
    await new Promise((r) => setTimeout(r, 20));
    assert.match(requestedUrls.at(-1).url, /search=SKD61/);
    gVisible.setExtraParams({ currency: 'IDR', material_name: 'SKD11' }, { reload: true });
    await new Promise((r) => setTimeout(r, 20));
    assert.match(requestedUrls.at(-1).url, /currency=IDR/);
    assert.match(requestedUrls.at(-1).url, /material_name=SKD11/);

    gVisible.destroy();
    gHidden.destroy();
    gHiddenInf.destroy();
});

test('PR-08 regression: infinite grid with tableKey applies SSR default view before attaching datasource, QBE chip removal purges infinite cache, and hidden-tab setSearch defers fetch until shown', async () => {
    const { doc, body } = createDomHarness();

    // 1. Visible infinite grid with tableKey + SSR initialView MUST NOT attach datasource before personalization resolves
    const infSection = doc.createElement('section');
    infSection.id = 'infSavedViewGrid';
    infSection.setAttribute('data-adasi-ag-grid', '');
    infSection.setAttribute('data-grid-mode', 'infinite');
    const vp = doc.createElement('div');
    vp.setAttribute('data-adasi-ag-grid-viewport', '');
    const footer = doc.createElement('footer');
    footer.setAttribute('data-adasi-grid-footer', '');
    const live = doc.createElement('div');
    live.setAttribute('data-adasi-grid-live', '');
    const chipsHost = doc.createElement('div');
    chipsHost.setAttribute('data-adasi-grid-qbe-chips', '');
    infSection.append(vp, footer, live, chipsHost);
    body.appendChild(infSection);

    let initialOptsDatasource = 'unset';
    let attachedDatasource = null;
    let attachedBlockSize = null;
    let purgeCount = 0;
    const fetchedUrls = [];
    const fakeWin = {
        innerWidth: 1440,
        innerHeight: 900,
        CSS: { supports: () => true },
        localStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
    };

    const grid = createAdasiAgGrid(infSection, {
        doc,
        win: fakeWin,
        mode: 'infinite',
        tableKey: 'admin.auth_audit_logs',
        dataUrl: '/admin/auth-audit-logs/grid-data',
        pageSize: 25,
        initialView: {
            id: 'default-audit-view',
            name: 'Failed Logins',
            scope: 'personal',
            is_default: true,
            state: {
                page_length: 50,
                sort: [{ col: 'event', dir: 'asc' }],
                qbe_filters: { event: { op: 'eq', val: 'login_failed' } },
            },
        },
        columns: [
            { field: 'created_at', headerName: 'When', type: 'datetime', required: true, pinned: 'left', lockPinned: true },
            { field: 'event', headerName: 'Event', type: 'status', filter: 'select' },
        ],
        themeBase: { withParams: (p) => ({ params: p }) },
        createGridImpl: (_el, opts) => {
            initialOptsDatasource = opts.datasource;
            return {
                setGridOption: (k, v) => {
                    if (k === 'datasource') attachedDatasource = v;
                    if (k === 'cacheBlockSize') attachedBlockSize = v;
                },
                getColumnState: () => [],
                applyColumnState: () => true,
                getFilterModel: () => ({}),
                setFilterModel: () => {},
                purgeInfiniteCache: () => { purgeCount += 1; },
                destroy: () => {},
            };
        },
        fetchImpl: async (url) => {
            fetchedUrls.push(String(url));
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    data: [],
                    pagination: { page: 1, per_page: 50, total: 0, last_page: 1 },
                    infinite: { start_row: 0, end_row: 50, last_row: 0 },
                    totals: {},
                }),
            };
        },
    });

    // Immediately after createAdasiAgGrid, datasource MUST NOT be eagerly attached
    assert.equal(initialOptsDatasource, undefined, 'tableKey infinite grid must wait for personalization before attaching datasource');

    // Wait for async bootGridPersonalization() -> initialLoader.schedule()
    await new Promise((r) => setTimeout(r, 40));
    assert.equal(attachedBlockSize, 50, 'cacheBlockSize must match saved default view page_length');
    assert.ok(attachedDatasource && typeof attachedDatasource.getRows === 'function', 'datasource must attach after personalization');

    await attachedDatasource.getRows({
        startRow: 0,
        endRow: 50,
        successCallback: () => {},
        failCallback: () => { throw new Error('unexpected fail'); },
    });
    assert.equal(fetchedUrls.length, 1);
    assert.match(fetchedUrls[0], /sort%5B0%5D%5Bcol%5D=event/);
    assert.match(fetchedUrls[0], /filters%5Bevent%5D%5Bval%5D=login_failed/);

    // Clicking remove on the QBE chip when AG Grid getFilterModel() is empty MUST still purge infinite cache!
    const eventChip = chipsHost.querySelector('[data-ag-qbe-chip="event"]');
    const removeChipBtn = eventChip?.querySelector('.ui-filter-chip__remove');
    assert.ok(removeChipBtn, 'saved default view QBE filter must render removable chip');
    const purgesBefore = purgeCount;
    removeChipBtn.dispatchEvent({ type: 'click' });
    assert.equal(purgeCount, purgesBefore + 1, 'removing QBE chip on infinite grid MUST call purgeInfiniteCache()');
    assert.deepEqual(grid.getQueryState().filters, {});
    grid.destroy();

    // 2. Hidden tab grid: setSearch + setExtraParams before reveal MUST NOT fetch while hidden, and MUST apply on adasi:tab-shown
    const hiddenPane = doc.createElement('div');
    hiddenPane.id = 'deferred-pane';
    hiddenPane.className = 'tab-pane';
    hiddenPane.setAttribute('role', 'tabpanel');
    hiddenPane.hidden = true;
    hiddenPane.setAttribute('hidden', '');
    const hiddenSection = doc.createElement('section');
    hiddenSection.id = 'hiddenDeferredGrid';
    hiddenSection.setAttribute('data-adasi-ag-grid', '');
    const hVp = doc.createElement('div');
    hVp.setAttribute('data-adasi-ag-grid-viewport', '');
    const hFooter = doc.createElement('footer');
    hFooter.setAttribute('data-adasi-grid-footer', '');
    const hLive = doc.createElement('div');
    hLive.setAttribute('data-adasi-grid-live', '');
    hiddenSection.append(hVp, hFooter, hLive);
    hiddenPane.appendChild(hiddenSection);
    body.appendChild(hiddenPane);

    const hiddenUrls = [];
    const hiddenGrid = createAdasiAgGrid(hiddenSection, {
        doc,
        win: fakeWin,
        dataUrl: '/grid/hidden-deferred',
        columns: [{ field: 'name', headerName: 'Name', type: 'text' }],
        themeBase: { withParams: (p) => ({ params: p }) },
        createGridImpl: () => ({ setGridOption: () => {}, destroy: () => {} }),
        fetchImpl: async (url) => {
            hiddenUrls.push(String(url));
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    data: [],
                    pagination: { page: 1, per_page: 25, total: 0, last_page: 1 },
                    totals: {},
                }),
            };
        },
    });

    hiddenGrid.setSearch('DEFERRED', { reload: true });
    hiddenGrid.setExtraParams({ status: 'ng' }, { reload: true });
    await new Promise((r) => setTimeout(r, 20));
    assert.equal(hiddenUrls.length, 0, 'hidden tab grid must not fetch on setSearch/setExtraParams before tab is shown');

    hiddenPane.hidden = false;
    hiddenPane.removeAttribute('hidden');
    doc.dispatchEvent({ type: 'adasi:tab-shown', detail: { paneId: 'deferred-pane' } });
    await new Promise((r) => setTimeout(r, 20));
    assert.equal(hiddenUrls.length, 1);
    assert.match(hiddenUrls[0], /search=DEFERRED/);
    assert.match(hiddenUrls[0], /status=ng/);
    hiddenGrid.destroy();
});
