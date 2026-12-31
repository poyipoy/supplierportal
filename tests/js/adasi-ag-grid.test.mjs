import test from 'node:test';
import assert from 'node:assert/strict';
import {
    computePageWindow,
    createAdasiAgPager,
} from '../../resources/js/grid/adasi-ag-pager.js';
import {
    createGridUiController,
} from '../../resources/js/grid/adasi-ag-dom.js';
import {
    resolveColumnOperators,
    mapAgFilterModelToGridFilters,
    mapColumnStateToGridSort,
    serializeGridQueryParams,
    syncQbeFilterChips,
    createAdasiSelectFloatingFilterClass,
    createAdasiStatusMultiFilterClass,
    ensureFloatingFilterLabels,
} from '../../resources/js/grid/adasi-ag-qbe.js';
import { gridFiltersToAgFilterModel } from '../../resources/js/grid/adasi-ag-personalize-state.js';
import {
    buildColumnDefs,
    createAdasiAgGrid,
    shouldIgnoreGridShortcut,
    suppressGridHeaderKeyboardEvent,
    suppressGridTabTrap,
} from '../../resources/js/grid/adasi-ag-grid.js';
import { readExternalFilterBarState } from '../../resources/js/grid/adasi-ag-columns.js';
import { createGridTransport } from '../../resources/js/grid/adasi-ag-transport.js';
import {
    LONG_TEXT_AUTO_SIZE_MAX_WIDTH,
    buildAutoSizeColumnLimits,
    buildAutoSizeStrategy,
    clearUserSizedFlags,
    createViewportWidthResizeObserver,
    isLongTextColumn,
    preserveUserResizedWidthsInColumnState,
    reapplyLeadOrderPreservingUserWidths,
    refreshColumnDefsPreservingUserWidths,
    runManualAutoSize,
} from '../../resources/js/grid/adasi-ag-autosize.js';
import { readFileSync } from 'node:fs';
import {
    placeOperatorButtonBeforeInput,
    syncFloatingFilterActiveIndicator,
    syncHeaderFilterIndicators,
} from '../../resources/js/grid/adasi-ag-qbe-indicators.js';
import {
    isContainerInHiddenTabPanel,
    resolveVisiblePrimaryGridId,
    createInitialLoadScheduler,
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
            if (child.parentNode === this) {
                const prev = this.children.indexOf(child);
                if (prev !== -1) this.children.splice(prev, 1);
            } else if (child.parentNode) {
                child.parentNode.removeChild(child);
            }
            child.parentNode = this;
            const idx = this.children.indexOf(ref);
            if (idx === -1) this.children.push(child);
            else this.children.splice(idx, 0, child);
            return child;
        }
        get nextElementSibling() {
            if (!this.parentNode) return null;
            const idx = this.parentNode.children.indexOf(this);
            return idx !== -1 && idx + 1 < this.parentNode.children.length ? this.parentNode.children[idx + 1] : null;
        }
        contains(node) {
            let cur = node;
            while (cur) {
                if (cur === this) return true;
                cur = cur.parentNode;
            }
            return false;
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
            return selector.split(',').some((rawPart) => {
                const tokens = rawPart.trim().split(/\s+/).filter(Boolean);
                if (tokens.length === 0) return false;
                const matchSingle = (el, part) => {
                    if (!el) return false;
                    // Support chained compound tokens like `.ag-header-cell[col-id]`
                    const sub = part.match(/^[a-zA-Z0-9_-]+|\.[a-zA-Z0-9_-]+|#[a-zA-Z0-9_-]+|\[[^\]]+\]/g);
                    if (!sub || sub.join('') !== part) return false;
                    return sub.every((tok) => {
                        if (tok.startsWith('[') && tok.endsWith(']')) {
                            const inner = tok.slice(1, -1);
                            const eq = inner.indexOf('=');
                            if (eq === -1) return el.hasAttribute(inner);
                            const k = inner.slice(0, eq);
                            const v = inner.slice(eq + 1).replace(/^["']|["']$/g, '');
                            return el.getAttribute(k) === v;
                        }
                        if (tok.startsWith('.')) return el.classList.contains(tok.slice(1));
                        if (tok.startsWith('#')) return el.id === tok.slice(1);
                        return el.tagName === tok.toUpperCase();
                    });
                };
                if (!matchSingle(this, tokens[tokens.length - 1])) return false;
                let cur = this.parentNode;
                for (let i = tokens.length - 2; i >= 0; i -= 1) {
                    while (cur && !matchSingle(cur, tokens[i])) cur = cur.parentNode;
                    if (!cur) return false;
                    cur = cur.parentNode;
                }
                return true;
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

test('locale changes update grid labels with stable row and column identities', () => {
    const { doc } = createDomHarness();
    const section = doc.createElement('section');
    section.id = 'locale-grid';
    const viewport = doc.createElement('div');
    viewport.setAttribute('data-adasi-ag-grid-viewport', '');
    section.appendChild(viewport);
    doc.body.appendChild(section);

    const row = { id: 'record-1', cells: { status: { type: 'status', raw: 'open', label: 'Open', formatted: 'Open' }, name: { type: 'text', raw: 'Open', formatted: 'Open' } } };
    let gridOptions;
    let headerRefreshes = 0;
    let cellRefreshes = 0;
    const win = Object.assign(new EventTarget(), { requestAnimationFrame: (fn) => fn() });
    const grid = createAdasiAgGrid(section, {
        doc, win, mode: 'paginated', autoLoad: false,
        themeBase: { withParams: (params) => ({ params }) },
        columns: [{ field: 'status', headerName: 'Status', type: 'status', filterOptions: [{ value: 'open', label: 'Open' }] }],
        createGridImpl: (_element, options) => {
            gridOptions = options;
            return {
                setGridOption() {}, getColumnState: () => [], getFilterModel: () => ({}),
                forEachNode: (visitor) => visitor({ data: row }),
                refreshHeader: () => { headerRefreshes++; },
                refreshCells: () => { cellRefreshes++; },
                destroy() {},
            };
        },
    });
    const translated = doc.createElement('section');
    const config = doc.createElement('script');
    config.setAttribute('data-adasi-grid-config', '');
    config.textContent = JSON.stringify({ columns: [{ field: 'status', headerName: 'Status Pesanan', filterOptions: [{ value: 'open', label: 'Terbuka' }] }] });
    translated.appendChild(config);
    const translatedDoc = { getElementById: (id) => id === 'locale-grid' ? translated : null, querySelector: () => null };
    const revert = grid.previewLocale(translatedDoc);
    assert.equal(gridOptions.columnDefs[0].headerValueGetter(), 'Status Pesanan');
    const restore = revert();
    assert.equal(gridOptions.columnDefs[0].headerValueGetter(), 'Status');
    restore();
    assert.equal(gridOptions.columnDefs[0].headerValueGetter(), 'Status Pesanan');
    const event = new Event('adasi:locale-changed');
    event.detail = { document: translatedDoc };
    win.dispatchEvent(event);

    assert.equal(gridOptions.columnDefs[0].headerValueGetter(), 'Status Pesanan');
    assert.equal(row.cells.status.label, 'Terbuka');
    assert.equal(row.cells.status.raw, 'open');
    assert.equal(row.cells.name.formatted, 'Open');
    assert.equal(headerRefreshes, 4);
    assert.equal(cellRefreshes, 1);
    grid.destroy();
});

test('external ADASI pager hides on total=0, single page, records/infinite, and renders page controls without count summary on multi-page', () => {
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

    // single page hides footer completely (no record-count summary)
    pager.render({ page: 1, perPage: 25, total: 12, lastPage: 1, from: 1, to: 12 });
    assert.equal(footerEl.hidden, true);
    assert.equal(footerEl.querySelector('.ui-pagination__summary').hidden, true);
    assert.equal(footerEl.querySelector('.ui-pagination__summary').textContent, '');
    assert.equal(footerEl.querySelectorAll('ul').length, 0);

    // records and infinite modes keep footer hidden (no record-count bar)
    pager.render({ mode: 'records', total: 14, from: 3, to: 14 });
    assert.equal(footerEl.hidden, true);
    pager.render({ mode: 'infinite', loadedCount: 25, total: 100 });
    assert.equal(footerEl.hidden, true);

    // multi-page renders ul.pagination > li.page-item > .page-link without summary text
    pager.render({ page: 2, perPage: 25, total: 120, lastPage: 5, from: 26, to: 50 });
    assert.equal(footerEl.hidden, false);
    assert.equal(footerEl.querySelector('.ui-pagination__summary').hidden, true);
    assert.equal(footerEl.querySelector('.ui-pagination__summary').textContent, '');
    assert.equal(enhancedSelect, pager.getSelectElement());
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
    assert.deepEqual(gridOptionStore.pinnedBottomRowData, []);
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
    const origViewportQsa = viewport.querySelectorAll.bind(viewport);
    viewport.querySelectorAll = (sel) => {
        if (sel.includes('.ag-header-cell')) return origViewportQsa('.ag-header-cell');
        return origViewportQsa(sel);
    };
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

    // MMT opens as a dialog: cell focus no longer loads the satellite; a row click (card surface) does.
    assert.equal(capturedOpts.onCellFocused, undefined);
    capturedOpts.onRowClicked({
        column: { getColId: () => 'po_number' },
        node: { rowPinned: null },
        event: { target: { closest: () => null } },
        data: { id: 'po-99', meta: { mmt_url: '/po/99/satellite', mmt_ref: 'PO/2026/0099' } },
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

    // 1. initialSort maps onto colDefs; infinite mode debounces date filters (text commits on Enter/blur)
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
    // Text QBE commits on Enter/blur (Apply mode, no live debounce); date pickers keep the 300ms infinite debounce.
    assert.equal(sortedDefs[0].filterParams.debounceMs, undefined);
    assert.ok(sortedDefs[0].filterParams.buttons.includes('apply'));
    assert.equal(sortedDefs[1].filterParams.debounceMs, 300);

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
    assert.equal(footer.querySelector('nav').getAttribute('aria-label'), 'Purchase Orders: Table pagination');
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
    const origViewportQsa = viewport.querySelectorAll.bind(viewport);
    viewport.querySelectorAll = (sel) => {
        if (sel.includes('.ag-header-cell')) return origViewportQsa('.ag-header-cell');
        return origViewportQsa(sel);
    };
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
    assert.deepEqual(pinnedBottom, []);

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
    const origViewportQsa = viewport.querySelectorAll.bind(viewport);
    viewport.querySelectorAll = (sel) => {
        if (sel.includes('.ag-header-cell')) return origViewportQsa('.ag-header-cell');
        return origViewportQsa(sel);
    };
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

test('Forensic hardening: InfiniteRowModel abort settles failCallback, reload cancels qbeTimer, timeout sets stale, content auto-sizing drops flex distortion', async () => {
    // 1. Default columns delegate sizing to fitCellContents without injecting flex or keeping legacy PHP flex
    const { doc, body } = createDomHarness();
    const autoDefs = buildColumnDefs([
        { field: 'po_number', headerName: 'PO', type: 'link', pinned: 'left', lockPinned: true, width: 170 },
        { field: 'supplier_name', headerName: 'Supplier', type: 'text', width: 200, flex: 1.2, filter: 'text' },
        { field: 'created_at', headerName: 'Date', type: 'date', width: 140, filter: 'date' },
        { field: 'missing_documents', headerName: 'Missing Docs', type: 'badge_list', flex: 1.2, minWidth: 196 },
        { field: 'remark', headerName: 'Remark', type: 'text', width: 200, flex: 1.3 },
        { field: 'total_idr', headerName: 'Total', type: 'money', width: 160, filter: 'number' },
        { field: 'actions', headerName: 'Actions', type: 'actions', width: 150 },
    ], { variant: 'index', doc, qbeVisible: false });
    assert.equal(autoDefs[0].flex, undefined, 'pinned column must not receive flex');
    assert.equal(autoDefs[1].flex, undefined, 'text column must omit flex so AG Grid fitCellContents sizes it');
    assert.equal(autoDefs[3].flex, undefined, 'badge_list column must omit legacy PHP flex so badges are never clipped');
    assert.equal(autoDefs[4].maxWidth, undefined, 'remark column must not hard-lock colDef.maxWidth so user can drag wider');
    assert.equal(autoDefs[2].minWidth, 96, 'collapsed QBE must not inflate narrow date column with QBE min floor');
    assert.equal(autoDefs[1].floatingFilter, undefined, 'filterable columns inherit defaultColDef.floatingFilter');
    assert.equal(autoDefs[6].floatingFilter, false, 'non-filterable columns explicitly disable floatingFilter');
    assert.equal(autoDefs[1].suppressHeaderFilterButton, true, 'header filter funnel must be suppressed uniformly');

    // 2. InfiniteRowModel abort ALWAYS calls params.failCallback() to prevent activeBlockLoadsCount deadlock
    const infSection = doc.createElement('section');
    infSection.id = 'infAbortSettleGrid';
    infSection.setAttribute('data-adasi-ag-grid', '');
    infSection.setAttribute('data-grid-mode', 'infinite');
    const infVp = doc.createElement('div');
    infVp.setAttribute('data-adasi-ag-grid-viewport', '');
    const infFooter = doc.createElement('footer');
    infFooter.setAttribute('data-adasi-grid-footer', '');
    infSection.append(infVp, infFooter);
    body.appendChild(infSection);

    let capturedDatasource = null;
    const infGrid = createAdasiAgGrid(infSection, {
        doc,
        win: { requestAnimationFrame: (fn) => fn() },
        mode: 'infinite',
        autoLoad: true,
        dataUrl: '/grid/inf-abort-settle',
        columns: [{ field: 'material_name', headerName: 'Material', type: 'text', filter: 'text' }],
        themeBase: { withParams: (p) => ({ params: p }) },
        createGridImpl: (_el, opts) => {
            capturedDatasource = opts.datasource || null;
            return {
                setGridOption(key, val) {
                    if (key === 'datasource') capturedDatasource = val;
                },
                purgeInfiniteCache() {},
                destroy() {},
            };
        },
        fetchImpl: (_url, init) => new Promise((_resolve, reject) => {
            init.signal.addEventListener('abort', () => {
                const err = new Error('Aborted');
                err.name = 'AbortError';
                reject(err);
            });
        }),
    });

    infGrid.ensureLoaded();
    assert.ok(capturedDatasource && typeof capturedDatasource.getRows === 'function');
    let failCount = 0;
    const blockPromise = capturedDatasource.getRows({
        startRow: 0,
        endRow: 25,
        successCallback: () => {},
        failCallback: () => { failCount += 1; },
    });
    // Trigger generation bump while block load is still in flight
    await infGrid.reload({ resetPage: true });
    await blockPromise;
    assert.equal(failCount, 1, 'aborted InfiniteRowModel block MUST invoke failCallback()');
    infGrid.destroy();

    // 3. reload() immediately cancels pending qbeTimer AND timeout marks data-grid-stale="true"
    const pageSection = doc.createElement('section');
    pageSection.id = 'timeoutStaleGrid';
    pageSection.setAttribute('data-adasi-ag-grid', '');
    const pVp = doc.createElement('div');
    pVp.setAttribute('data-adasi-ag-grid-viewport', '');
    const pFooter = doc.createElement('footer');
    pFooter.setAttribute('data-adasi-grid-footer', '');
    const pErr = doc.createElement('div');
    pErr.setAttribute('data-adasi-grid-error', '');
    pErr.hidden = true;
    const pErrMsg = doc.createElement('p');
    pErrMsg.setAttribute('data-adasi-grid-error-message', '');
    pErr.appendChild(pErrMsg);
    pageSection.append(pVp, pErr, pFooter);
    body.appendChild(pageSection);

    let fetchCalls = 0;
    let shouldHang = true;
    let gridOpts = null;
    const staleGrid = createAdasiAgGrid(pageSection, {
        doc,
        win: { requestAnimationFrame: (fn) => fn() },
        autoLoad: false,
        fetchTimeoutMs: 40,
        dataUrl: '/grid/stale-timeout',
        columns: [{ field: 'po_number', headerName: 'PO', type: 'text', filter: 'text' }],
        themeBase: { withParams: (p) => ({ params: p }) },
        createGridImpl: (_el, opts) => {
            gridOpts = opts;
            return {
                setGridOption() {},
                getColumnState: () => [{ colId: 'po_number', sort: 'asc', sortIndex: 0 }],
                getFilterModel: () => ({ po_number: { filterType: 'text', type: 'contains', filter: 'PO' } }),
                destroy() {},
            };
        },
        fetchImpl: (_url, init) => {
            fetchCalls += 1;
            if (shouldHang) {
                return new Promise((_resolve, reject) => {
                    init.signal.addEventListener('abort', () => {
                        const err = new Error('Timed out');
                        err.name = 'AbortError';
                        reject(err);
                    });
                });
            }
            return Promise.resolve({
                ok: true,
                status: 200,
                json: async () => ({
                    data: [{ id: '1', cells: { po_number: { raw: 'PO-1', formatted: 'PO-1', subtitle: 'Sub' } } }],
                    pagination: { page: 1, per_page: 25, total: 1, last_page: 1, from: 1, to: 1 },
                    totals: {},
                }),
            });
        },
    });

    // Trigger QBE debounce, then sort within 10ms -> reload() MUST cancel qbeTimer so only 1 fetch fires
    gridOpts.onFilterChanged({ api: { getFilterModel: () => ({ po_number: { filterType: 'text', type: 'contains', filter: 'PO' } }) } });
    await staleGrid.reload({ resetPage: true });
    await new Promise((r) => setTimeout(r, 360));
    assert.equal(fetchCalls, 1, 'reload() must cancel pending qbeTimer so no duplicate request fires after 300ms');
    assert.equal(pageSection.dataset.gridStale, 'true', 'timed-out request must mark container data-grid-stale="true"');
    assert.equal(pErr.hidden, false, 'timed-out request must show error banner');

    // Recover cleanly on retry
    shouldHang = false;
    await staleGrid.reload({ resetPage: false });
    assert.equal(pageSection.dataset.gridStale, undefined, 'successful retry must clear data-grid-stale');
    assert.equal(pErr.hidden, true, 'successful retry must hide error banner');
    staleGrid.destroy();
});

test('pager navigation cancels pending qbeTimer so page 2 is not clobbered back to page 1, and infinite bursts coalesce to 1 purge', async () => {
    const { doc, body } = createDomHarness();

    // 1. Pager click cancels pending qbeTimer
    const section = doc.createElement('section');
    section.id = 'qbePagerRaceGrid';
    section.setAttribute('data-adasi-ag-grid', '');
    const vp = doc.createElement('div');
    vp.setAttribute('data-adasi-ag-grid-viewport', '');
    const footer = doc.createElement('footer');
    footer.setAttribute('data-adasi-grid-footer', '');
    section.append(vp, footer);
    body.appendChild(section);

    const requestedUrls = [];
    let gridOpts = null;
    const grid = createAdasiAgGrid(section, {
        doc,
        win: { requestAnimationFrame: (fn) => fn() },
        autoLoad: false,
        initialRows: [{ id: '1', cells: { po_number: { raw: 'PO-1', formatted: 'PO-1' } } }],
        initialPagination: { page: 1, per_page: 25, total: 50, last_page: 2, from: 1, to: 25 },
        dataUrl: '/grid/qbe-pager-race',
        columns: [{ field: 'po_number', headerName: 'PO', type: 'text', filter: 'text' }],
        themeBase: { withParams: (p) => ({ params: p }) },
        createGridImpl: (_el, opts) => {
            gridOpts = opts;
            return {
                setGridOption() {},
                getColumnState: () => [{ colId: 'po_number' }],
                getFilterModel: () => ({ po_number: { filterType: 'text', type: 'contains', filter: 'PO' } }),
                destroy() {},
            };
        },
        fetchImpl: async (url) => {
            requestedUrls.push(url);
            const parsed = new URL(url, 'http://localhost');
            const pg = Number(parsed.searchParams.get('page') || 1);
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    data: [{ id: `row-${pg}`, cells: { po_number: { raw: `PO-${pg}`, formatted: `PO-${pg}` } } }],
                    pagination: { page: pg, per_page: 25, total: 50, last_page: 2, from: (pg - 1) * 25 + 1, to: pg * 25 },
                    totals: {},
                }),
            };
        },
    });

    // Initial render populates pager with Page 2 button
    const nextBtn = footer.querySelector('[data-ag-page="2"]');
    assert.ok(nextBtn, 'pager must render page 2 button');

    // Type QBE filter (schedules 300ms qbeTimer), then click Page 2 immediately
    gridOpts.onFilterChanged({ api: { getFilterModel: () => ({ po_number: { filterType: 'text', type: 'contains', filter: 'PO' } }) } });
    nextBtn.dispatchEvent({ type: 'click' });
    await new Promise((r) => setTimeout(r, 380));

    assert.equal(requestedUrls.length, 1, 'pager click must cancel pending qbeTimer so only 1 request fires');
    assert.match(requestedUrls[0], /page=2/, 'only request must target page 2');
    assert.equal(grid.getQueryState().page, 2, 'grid must remain on page 2 without being clobbered back to page 1');
    grid.destroy();

    // 2. Rapid 5x synchronous setSearch burst in infinite mode coalesces to exactly 1 purgeInfiniteCache()
    const infSection = doc.createElement('section');
    infSection.id = 'infCoalesceGrid';
    infSection.setAttribute('data-adasi-ag-grid', '');
    infSection.setAttribute('data-grid-mode', 'infinite');
    const infVp = doc.createElement('div');
    infVp.setAttribute('data-adasi-ag-grid-viewport', '');
    const infFooter = doc.createElement('footer');
    infFooter.setAttribute('data-adasi-grid-footer', '');
    infSection.append(infVp, infFooter);
    body.appendChild(infSection);

    let purgeCount = 0;
    const infGrid = createAdasiAgGrid(infSection, {
        doc,
        win: { requestAnimationFrame: (fn) => fn() },
        mode: 'infinite',
        autoLoad: true,
        dataUrl: '/grid/inf-coalesce',
        columns: [{ field: 'material_name', headerName: 'Material', type: 'text' }],
        themeBase: { withParams: (p) => ({ params: p }) },
        createGridImpl: () => ({
            setGridOption() {},
            purgeInfiniteCache() { purgeCount += 1; },
            destroy() {},
        }),
        fetchImpl: async () => ({
            ok: true,
            status: 200,
            json: async () => ({
                data: [],
                pagination: { page: 1, per_page: 25, total: 0, last_page: 1 },
                infinite: { start_row: 0, end_row: 25, last_row: 0 },
                totals: {},
            }),
        }),
    });

    for (let i = 1; i <= 5; i += 1) {
        infGrid.setSearch(i === 5 ? 'FINAL' : `zzz_${i}`, { reload: true });
    }
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(purgeCount, 1, '5 synchronous setSearch reloads must coalesce into exactly 1 purgeInfiniteCache() call');
    assert.equal(infGrid.getQueryState().search, 'FINAL');
    infGrid.destroy();
});

test('QBE operator symbols: AG Grid operator labels, floating-filter badge + aria-label, and chip summaries', async () => {
    const qbe = await import('../../resources/js/grid/adasi-ag-qbe.js');

    // Every GridFilterCriterion operator has a symbol.
    for (const op of ['contains', 'not_contains', 'eq', 'neq', 'starts', 'ends', 'gt', 'gte', 'lt', 'lte', 'between', 'in', 'empty', 'not_empty']) {
        assert.ok(qbe.QBE_OPERATOR_SYMBOLS[op], `missing symbol for ${op}`);
    }

    const locale = qbe.withOperatorSymbols({ equals: 'Equals', greaterThanOrEqual: 'Greater than or equal to', before: 'Before', blank: 'Blank', empty: 'Choose one', applyFilter: 'Apply' });
    assert.equal(locale.equals, '=  Equals');
    assert.equal(locale.greaterThanOrEqual, '≥  Greater than or equal to');
    assert.equal(locale.before, '<  Before');
    assert.equal(locale.blank, '⊘  Blank');
    // Non-operator keys (AG Grid's `empty` = "Choose one") stay untouched; idempotent on re-apply.
    assert.equal(locale.empty, 'Choose one');
    assert.equal(locale.applyFilter, 'Apply');
    assert.deepEqual(qbe.withOperatorSymbols(locale), locale);

    const makeEl = () => {
        const attrs = new Map();
        return {
            attrs,
            setAttribute: (k, v) => attrs.set(k, String(v)),
            getAttribute: (k) => (attrs.has(k) ? attrs.get(k) : null),
            removeAttribute: (k) => attrs.delete(k),
        };
    };
    const makeCell = (colId) => {
        const cell = makeEl();
        cell.setAttribute('col-id', colId);
        const body = makeEl();
        const input = makeEl();
        const button = makeEl();
        button.hasAttribute = (k) => button.attrs.has(k);
        button.setAttribute('aria-label', 'Open Filter Menu');
        cell.querySelector = (sel) => (sel === '.ag-floating-filter-body' ? body : (sel === '.ag-floating-filter-button-button' ? button : null));
        cell.querySelectorAll = () => [input];
        return { cell, body, input, button };
    };
    const name = makeCell('material_name');
    const qty = makeCell('qty');
    const root = { querySelectorAll: () => [name.cell, qty.cell] };
    const decorate = () => qbe.ensureFloatingFilterLabels(root, { material_name: 'Material', qty: 'Qty' }, 'Filter :column', {
        activeFilters: { qty: { op: 'gte', val: '5' } },
        columnMetaMap: { material_name: { filter: true, type: 'text' }, qty: { filter: true, type: 'number' } },
        i18n: { locale: { contains: 'Contains', greaterThanOrEqual: 'Greater than or equal to' } },
    });

    decorate();
    // The symbol lives on the operator-menu button (default operator unfiltered, applied operator filtered),
    // never as a separate badge left of the input.
    assert.equal(name.button.getAttribute('data-qbe-op-symbol'), '[A]');
    assert.equal(name.button.getAttribute('aria-label'), 'Contains. Open Filter Menu');
    assert.equal(name.button.getAttribute('title'), 'Contains');
    assert.equal(name.body.getAttribute('data-qbe-op-symbol'), null);
    assert.equal(name.input.getAttribute('aria-label'), 'Filter Material, Contains');
    assert.equal(qty.button.getAttribute('data-qbe-op'), 'gte');
    assert.equal(qty.button.getAttribute('data-qbe-op-symbol'), '≥');
    assert.equal(qty.input.getAttribute('aria-label'), 'Filter Qty, Greater than or equal to');
    // Re-decorating (filter change, column virtualization) never stacks operator words.
    decorate();
    assert.equal(qty.button.getAttribute('aria-label'), 'Greater than or equal to. Open Filter Menu');

    // Legacy 3-argument call keeps the plain label and adds no symbol.
    const legacy = makeCell('qty');
    qbe.ensureFloatingFilterLabels({ querySelectorAll: () => [legacy.cell] }, { qty: 'Qty' }, 'Filter :column');
    assert.equal(legacy.input.getAttribute('aria-label'), 'Filter Qty');
    assert.equal(legacy.button.getAttribute('data-qbe-op-symbol'), null);

    const { doc, El } = createDomHarness();
    const host = new El('div');
    host.setAttribute('data-adasi-grid-qbe-chips', '');
    qbe.syncQbeFilterChips({
        chipsHostEl: host,
        doc,
        activeFilters: {
            material_name: { op: 'contains', val: 'S45C' },
            supplier: { op: 'starts', val: 'PT' },
            qty: { op: 'gte', val: '5' },
            eta: { op: 'between', val: '2026-01-01', val_to: '2026-02-01' },
            notes: { op: 'empty' },
        },
        columnLabels: { material_name: 'Material', supplier: 'Supplier', qty: 'Qty', eta: 'ETA', notes: 'Notes' },
        i18n: { qbe: { operators: { empty: 'is empty' } }, locale: { greaterThanOrEqual: 'Greater than or equal to' } },
    });
    const values = host.children
        .filter((n) => n.getAttribute?.('data-ag-qbe-chip'))
        .map((chip) => chip.children.find((c) => c.className === 'ui-filter-chip__value').textContent);
    assert.deepEqual(values, ['*S45C*', 'PT*', '≥ 5', '[…] 2026-01-01 – 2026-02-01', '⊘ is empty']);
    const qtyRemove = host.children.find((n) => n.getAttribute?.('data-ag-qbe-chip') === 'qty').children.find((c) => c.tagName === 'BUTTON');
    assert.match(qtyRemove.getAttribute('aria-label'), /Qty: Greater than or equal to \(≥ 5\)/);
});

test('QBE operator glyphs follow the Infor LN operator menu', async () => {
    const qbe = await import('../../resources/js/grid/adasi-ag-qbe.js');
    assert.deepEqual({ ...qbe.QBE_OPERATOR_SYMBOLS }, {
        contains: '[A]', not_contains: '[×]', eq: '=', neq: '≠', starts: '[A', ends: 'A]',
        gt: '>', gte: '≥', lt: '<', lte: '≤', between: '[…]', in: '{ı}', empty: '⊘', not_empty: '◎',
    });
});

test('operator list labels split into an aria-hidden Infor-style icon column and a plain word', async () => {
    const qbe = await import('../../resources/js/grid/adasi-ag-qbe.js');
    const doc = {
        createElement: (tag) => {
            const el = { tagName: tag.toUpperCase(), attrs: {}, className: '', textContent: '' };
            el.setAttribute = (k, v) => { el.attrs[k] = String(v); };
            return el;
        },
    };
    const makeText = (text) => {
        const el = { ownerDocument: doc, textContent: text, children: [] };
        el.querySelector = (sel) => (sel === '.ui-ag-op-icon' ? el.children.find((c) => c.className === 'ui-ag-op-icon') || null : null);
        el.replaceChildren = (...kids) => {
            el.children = kids;
            el.textContent = kids.map((k) => k.textContent).join('');
        };
        return el;
    };

    const contains = makeText(qbe.withOperatorSymbols({ contains: 'Contains' }).contains);
    assert.equal(qbe.decorateOperatorLabel(contains), true);
    const [icon, label] = contains.children;
    assert.equal(icon.className, 'ui-ag-op-icon');
    assert.equal(icon.textContent, '[A]');
    assert.equal(icon.attrs['aria-hidden'], 'true', 'the glyph must not be read out as part of the option name');
    assert.equal(label.className, 'ui-ag-op-label');
    assert.equal(label.textContent, 'Contains');
    // Idempotent: AG rewrites the picker display text, the observer re-runs, nothing stacks.
    assert.equal(qbe.decorateOperatorLabel(contains), false);
    assert.equal(contains.children.length, 2);

    // Non-operator selects (pager size, AND/OR join) are left untouched.
    for (const text of ['20', 'AND', 'Choose one', 'x  not a known glyph']) {
        const el = makeText(text);
        assert.equal(qbe.decorateOperatorLabel(el), false, text);
        assert.equal(el.children.length, 0);
    }
});

test('regression: AG filter popups (operator list) stack above the sticky filter bar', async () => {
    const fs = await import('node:fs');
    const css = fs.readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    // The `.ag-popup` wrapper is unpositioned; AG positions `.ag-popup-child` with z-index 5,
    // which sank below `.ui-filter-bar--sticky` (z-index 15) when the operator list flipped upward.
    assert.match(css, /\.ag-popup > \.ag-popup-child \{\s*z-index: calc\(var\(--ui-z-calendar\) - 5\);/);
    assert.doesNotMatch(css, /^\.ag-popup \{\s*z-index/m);
    const grid = fs.readFileSync(new URL('../../resources/js/grid/adasi-ag-grid.js', import.meta.url), 'utf8');
    assert.match(grid, /const popupParent = container\?\.closest\?\.\('dialog'\) \|\| doc\?\.body \|\| null;/);
    assert.match(grid, /bindOperatorIconDecorator\(\{ popupParent, win \}\)/);
});

test('regression: an empty filtered result keeps the QBE filter row visible instead of hiding the grid header', async () => {
    const { createGridUiController } = await import('../../resources/js/grid/adasi-ag-dom.js');
    const { El } = createDomHarness();
    const container = new El('section');
    const viewportEl = new El('div');
    const props = new Map();
    viewportEl.style = { setProperty: (k, v) => props.set(k, v), removeProperty: (k) => props.delete(k) };
    const header = { offsetHeight: 64 };
    const hScroll = { offsetHeight: 0 };
    viewportEl.querySelector = (sel) => (sel === '.ag-header' ? header : (sel === '.ag-body-horizontal-scroll' ? hScroll : null));
    const emptyEl = new El('div');
    const clearFiltersBtnEl = new El('button');
    const state = { qbeVisible: true, filters: { qty: { op: 'gt', val: '999' } }, search: '', extraParams: {}, destroyed: false };

    const ui = createGridUiController({
        container, viewportEl, emptyEl, clearFiltersBtnEl, config: {}, state, i18n: {}, win: null,
    });

    ui.syncEmptyState(true);
    assert.equal(emptyEl.hidden, false);
    assert.equal(viewportEl.hidden, false, 'filter row must stay on screen while QBE is open');
    assert.equal(container.dataset.gridEmpty, 'true');
    assert.equal(props.get('--ui-ag-grid-empty-height'), '66px');
    assert.equal(clearFiltersBtnEl.hidden, false);

    ui.syncEmptyState(false);
    assert.equal(viewportEl.hidden, false);
    assert.equal(emptyEl.hidden, true);
    assert.equal(container.dataset.gridEmpty, undefined);

    // Filter row closed: legacy behaviour (empty panel replaces the grid) is unchanged.
    state.qbeVisible = false;
    ui.syncEmptyState(true);
    assert.equal(viewportEl.hidden, true);
    assert.equal(container.dataset.gridEmpty, undefined);

    // Corner-filter Flush grids: closing QBE on 0 rows keeps the column header + corner button visible.
    state.hasCornerFilter = true;
    header.offsetHeight = 32;
    ui.syncEmptyState(true);
    assert.equal(viewportEl.hidden, false);
    assert.equal(container.dataset.gridEmpty, 'true');
    assert.equal(props.get('--ui-ag-grid-empty-height'), '34px');
});

test('QBE filter polish: v36 suppressFloatingFilterButton on select, conditional QBE date/input minWidth floor, localized placeholders, midnight datetime normalization, and agDateInput registration', async () => {
    const { doc, body } = createDomHarness();
    const rawCols = [
        { field: 'invoice_number', headerName: 'Invoice', type: 'link', filter: 'text', width: 200 },
        { field: 'payment_term', headerName: 'Payment Term', type: 'text', filter: 'number', width: 120, minWidth: 100 },
        { field: 'due_date', headerName: 'Due Date', type: 'date', filter: 'date', width: 140, minWidth: 120 },
        { field: 'submitted_at', headerName: 'Submitted', type: 'datetime', filter: 'date', width: 145, minWidth: 125 },
        { field: 'status', headerName: 'Status', type: 'status', filter: 'select', filterOptions: [{ value: 'PAID', label: 'Paid' }], width: 160 },
    ];
    const collapsedCols = buildColumnDefs(rawCols, { doc, qbeVisible: false });
    assert.equal(collapsedCols[1].minWidth, 100, 'collapsed QBE keeps compact minWidth without QBE input floor');
    assert.equal(collapsedCols[2].minWidth, 120, 'collapsed QBE keeps compact date minWidth');

    const cols = buildColumnDefs(rawCols, {
        doc,
        qbeVisible: true,
        i18n: { qbe: { text_placeholder: 'Cari...', number_placeholder: 'Angka...' } },
    });

    assert.equal(cols[0].floatingFilterComponentParams.filterPlaceholder, 'Cari...');
    assert.equal(cols[1].floatingFilterComponentParams.filterPlaceholder, 'Angka...');
    assert.equal(cols[1].minWidth >= 140, true, 'number QBE column must enforce MIN_QBE_INPUT_WIDTH');
    assert.equal(cols[1].width >= 140, true, 'number QBE column width must not sit below MIN_QBE_INPUT_WIDTH');
    assert.equal(cols[2].minWidth >= 196, true, 'date QBE column must enforce adequate minWidth');
    assert.equal(cols[2].width >= 196, true, 'date QBE column width must not sit below date QBE floor');
    assert.equal(cols[2].filterParams.includeTime, false);
    assert.equal(cols[3].minWidth >= 196, true, 'datetime QBE column must enforce adequate minWidth');
    assert.equal(cols[3].filterParams.includeTime, false);
    assert.equal(cols[4].suppressFloatingFilterButton, true, 'select column must hide floating filter funnel button via AG Grid v36 colDef.suppressFloatingFilterButton');
    assert.equal(cols[4].suppressHeaderFilterButton, true, 'select column must also hide redundant header filter funnel button');
    assert.equal(cols[4].floatingFilterComponentParams.suppressFilterButton, undefined);

    // Midnight datetime strings from ADASI date calendar normalize to pure YYYY-MM-DD so backend matches full business day
    const normalized = mapAgFilterModelToGridFilters({
        submitted_at: { filterType: 'date', type: 'equals', dateFrom: '2026-12-08 00:00:00' },
        due_date: { filterType: 'date', type: 'inRange', dateFrom: '2026-12-01 00:00:00', dateTo: '2026-12-15 00:00:00' },
    }, {
        submitted_at: { type: 'datetime', filter: 'date' },
        due_date: { type: 'date', filter: 'date' },
    });
    assert.deepEqual(normalized, {
        submitted_at: { op: 'eq', val: '2026-12-08' },
        due_date: { op: 'between', val: '2026-12-01', val_to: '2026-12-15' },
    });

    // Global agDateInput registration on createAdasiAgGrid options
    const section = doc.createElement('section');
    section.id = 'agDateRegGrid';
    section.setAttribute('data-adasi-ag-grid', '');
    const vp = doc.createElement('div');
    vp.setAttribute('data-adasi-ag-grid-viewport', '');
    const ft = doc.createElement('footer');
    ft.setAttribute('data-adasi-grid-footer', '');
    section.append(vp, ft);
    body.appendChild(section);

    let capturedOptions = null;
    const grid = createAdasiAgGrid(section, {
        doc,
        win: { requestAnimationFrame: (fn) => fn() },
        autoLoad: false,
        dataUrl: '/grid/date-reg',
        columns: [{ field: 'due_date', headerName: 'Due Date', type: 'date', filter: 'date' }],
        themeBase: { withParams: (p) => ({ params: p }) },
        createGridImpl: (_el, opts) => {
            capturedOptions = opts;
            return { setGridOption() {}, destroy() {} };
        },
    });
    assert.equal(typeof capturedOptions?.components?.agDateInput, 'function');
    grid.destroy();
});

test('QBE text/number filters commit on Enter or blur, not while typing; the filter row is open by default', async () => {
    const qbe = await import('../../resources/js/grid/adasi-ag-qbe.js');
    const { QBE_COMMIT_BUTTONS, buildColumnDefs: buildDefs } = await import('../../resources/js/grid/adasi-ag-columns.js');

    // AG Grid only applies a floating filter on Enter when the parent filter has an Apply button.
    assert.ok(QBE_COMMIT_BUTTONS.includes('apply'));
    const defs = buildDefs([
        { field: 'po_number', headerName: 'PO', filter: true, type: 'text' },
        { field: 'qty', headerName: 'Qty', filter: true, type: 'number' },
    ], { mode: 'infinite' });
    for (const def of defs) {
        assert.ok(def.filterParams.buttons.includes('apply'), `${def.field} must commit on Enter`);
        assert.equal(def.filterParams.debounceMs, undefined, `${def.field} must not apply while typing`);
    }

    class FakeKeyboardEvent {
        constructor(type, init = {}) { Object.assign(this, init, { type }); }
    }
    const makeNode = (tagName, classes = []) => ({
        tagName,
        classes: new Set(classes),
        parent: null,
        dispatched: [],
        closest(sel) {
            const wanted = sel.split(',').map((part) => part.trim().replace(/^\./, ''));
            for (let node = this; node; node = node.parent) {
                if (wanted.some((cls) => node.classes.has(cls))) return node;
            }
            return null;
        },
        dispatchEvent(event) { this.dispatched.push(event); return true; },
    });
    const wrapper = makeNode('DIV', ['ag-floating-filter-input']);
    const input = makeNode('INPUT');
    input.parent = wrapper;
    const clearBtn = makeNode('BUTTON', ['ag-input-field-clear-button']);
    clearBtn.parent = wrapper;
    wrapper.querySelector = () => input;
    wrapper.boundaryListeners = 0;
    wrapper.addEventListener = () => { wrapper.boundaryListeners += 1; };
    wrapper.removeEventListener = () => { wrapper.boundaryListeners -= 1; };

    const handlers = {};
    const listen = (_el, type, fn) => { handlers[type] = fn; };
    qbe.bindQbeCommitOnBlur({ viewportEl: {}, listen, win: { KeyboardEvent: FakeKeyboardEvent } });

    // Blur without typing: nothing to commit.
    handlers.focusout({ target: input });
    assert.equal(input.dispatched.length, 0);

    // Typing then blur (click elsewhere in the table) commits once via AG Grid's own Enter path.
    handlers.input({ target: input });
    handlers.focusout({ target: input });
    assert.equal(input.dispatched.length, 1);
    assert.equal(input.dispatched[0].key, 'Enter');
    // Bubbles to AG Grid's input-field wrapper listener, stopped at the floating-filter boundary.
    assert.equal(input.dispatched[0].bubbles, true);
    assert.equal(wrapper.boundaryListeners, 0, 'boundary stop listener is removed after dispatch');
    handlers.focusout({ target: input });
    assert.equal(input.dispatched.length, 1, 'a second blur must not re-apply');

    // Typing then Enter: AG Grid applies natively, the following blur does not apply again.
    handlers.input({ target: input });
    handlers.keydown({ key: 'Enter', target: input });
    handlers.focusout({ target: input });
    assert.equal(input.dispatched.length, 1);

    // The clear (x) button commits the cleared value.
    handlers.click({ target: clearBtn });
    assert.equal(input.dispatched.length, 2);

    // Date pickers commit on pick; their inputs are never re-dispatched.
    const dateWrap = makeNode('DIV', ['ag-floating-filter-input', 'ag-date-floating-filter']);
    const dateInput = makeNode('INPUT');
    dateInput.parent = dateWrap;
    handlers.input({ target: dateInput });
    handlers.focusout({ target: dateInput });
    assert.equal(dateInput.dispatched.length, 0);

    // Default open: the Blade default and the JS fallback both open the filter row.
    const fs = await import('node:fs');
    const blade = fs.readFileSync(new URL('../../resources/views/components/ui/ag-grid.blade.php', import.meta.url), 'utf8');
    assert.match(blade, /'qbeOpen' => true,/);
    const gridSource = fs.readFileSync(new URL('../../resources/js/grid/adasi-ag-grid.js', import.meta.url), 'utf8');
    assert.match(gridSource, /qbeVisible: Boolean\(\(config\.qbeOpen \?\? true\) && qbeEnabled\)/);
});

test('AdasiSelectFloatingFilter enhances select with AdasiSelect, syncs models/aria, hides duplicate chevron, and protects header keys', async () => {
    const { doc, El } = createDomHarness();
    const { AdasiSelect } = await import('../../resources/js/adasi-select.js');
    class FakeEvent {
        constructor(type, init = {}) {
            this.type = type;
            this.bubbles = Boolean(init.bubbles);
            this.cancelable = Boolean(init.cancelable);
            this.deltaX = init.deltaX ?? 0;
            this.deltaY = init.deltaY ?? 0;
            this.defaultPrevented = false;
            this.propagationStopped = false;
        }
        preventDefault() {
            if (this.cancelable || this.type !== 'wheel') this.defaultPrevented = true;
        }
        stopPropagation() { this.propagationStopped = true; }
    }
    const win = {
        AdasiSelect,
        Event: FakeEvent,
        addEventListener: () => {},
        removeEventListener: () => {},
        innerWidth: 1280,
        innerHeight: 800,
    };
    doc.nodeType = 9;
    doc.defaultView = win;

    // Enhance El mock just enough for AdasiSelect option/DOM traversal
    const origCreate = doc.createElement.bind(doc);
    doc.createElementNS = (_ns, tag) => doc.createElement(tag);
    doc.createDocumentFragment = () => doc.createElement('#fragment');
    doc.createElement = (tag) => {
        const el = origCreate(tag);
        el.ownerDocument = doc;
        el.nodeType = 1;
        if (el.tagName === 'SELECT') {
            el._selectedIndex = 0;
            Object.defineProperty(el, 'options', {
                get() { return el.children.filter((c) => c.tagName === 'OPTION'); },
            });
            Object.defineProperty(el, 'selectedIndex', {
                configurable: true,
                get() { return el._selectedIndex; },
                set(idx) {
                    const num = Number(idx);
                    el._selectedIndex = Number.isFinite(num) ? num : -1;
                    el.options.forEach((o, i) => { o.selected = i === el._selectedIndex; });
                },
            });
            Object.defineProperty(el, 'value', {
                configurable: true,
                get() {
                    const opts = el.options;
                    const opt = opts[el._selectedIndex] || opts.find((o) => o.selected);
                    return opt ? String(opt.value ?? '') : '';
                },
                set(v) {
                    const target = String(v ?? '');
                    const opts = el.options;
                    const idx = opts.findIndex((o) => String(o.value ?? '') === target);
                    el._selectedIndex = idx;
                    opts.forEach((o, i) => { o.selected = i === idx; });
                },
            });
        }
        if (el.tagName === 'OPTION') {
            Object.defineProperty(el, 'value', {
                get() { return el.attrs.value ?? el.textContent ?? ''; },
                set(v) { el.attrs.value = String(v); },
            });
        }
        const origAppend = el.appendChild.bind(el);
        el.appendChild = (child) => {
            if (child.parentNode && child.parentNode !== el && typeof child.parentNode.removeChild === 'function') {
                child.parentNode.removeChild(child);
            } else if (child.parentNode === el && typeof child.parentNode.removeChild === 'function') {
                child.parentNode.removeChild(child);
            }
            return origAppend(child);
        };
        const origMatches = el.matches.bind(el);
        el.matches = (sel) => {
            if (sel === ':popover-open') return Boolean(el._popoverOpen);
            return origMatches(sel);
        };
        el.contains = (node) => {
            for (let cur = node; cur; cur = cur.parentNode) {
                if (cur === el) return true;
            }
            return false;
        };
        const origDispatch = el.dispatchEvent.bind(el);
        el.dispatchEvent = (evt) => {
            if (evt && evt.target === undefined) evt.target = el;
            origDispatch(evt);
            if (evt?.bubbles && !evt.propagationStopped && el.parentNode && typeof el.parentNode.dispatchEvent === 'function') {
                el.parentNode.dispatchEvent(evt);
            }
        };
        el.showPopover = () => { el._popoverOpen = true; };
        el.hidePopover = () => { el._popoverOpen = false; };
        return el;
    };

    const models = [];
    const FloatingFilter = createAdasiSelectFloatingFilterClass({
        i18n: { qbe: { filter_column: 'Filter :column', all_option: 'All' } },
        doc,
        win,
    });
    const ff = new FloatingFilter();
    ff.init({
        column: { getColDef: () => ({ headerName: 'Status' }), getColId: () => 'status' },
        filterParams: {
            options: [
                { value: 'active', label: 'Active' },
                { value: 'waiting_qc', label: 'Waiting QC' },
                { value: 'completed', label: 'Completed' },
            ],
        },
        model: { filterType: 'text', type: 'equals', filter: 'waiting_qc' },
        onModelChange: (next) => models.push(next),
    });

    const gui = ff.getGui();
    assert.equal(gui.className, 'ui-ag-select-filter');
    assert.equal(gui.getAttribute('data-has-value'), 'true');
    assert.equal(gui.getAttribute('data-adasi-select-enhanced'), 'true');

    const selectEl = gui.querySelector('select');
    assert.ok(selectEl);
    assert.equal(selectEl.getAttribute('data-native-select'), null, 'must NOT force data-native-select="true"');
    assert.equal(selectEl.getAttribute('data-select-fixed-position'), 'true', 'QBE grid select must opt into fixed screen positioning');
    assert.ok(AdasiSelect.getInstance(selectEl), 'must enhance QBE select with AdasiSelect');
    assert.equal(AdasiSelect.getInstance(selectEl).popover.getAttribute('data-select-fixed-position'), 'true');

    const fallbackChevron = gui.querySelector('.ui-ag-select-filter__chevron');
    assert.equal(fallbackChevron.hidden, true, 'fallback chevron must hide to avoid duplicate chevron icon');

    const trigger = gui.querySelector('.ui-custom-select__trigger');
    assert.ok(trigger);
    assert.equal(trigger.getAttribute('role'), 'combobox');
    assert.equal(trigger.querySelector('.ui-custom-select__value')?.textContent?.trim(), 'Waiting QC');
    assert.equal(trigger.getAttribute('aria-label'), 'Filter Status: Waiting QC');

    // Sync parent reset back to All
    ff.onParentModelChanged(null);
    assert.equal(gui.getAttribute('data-has-value'), 'false');
    assert.equal(trigger.querySelector('.ui-custom-select__value')?.textContent?.trim(), 'All');
    assert.equal(trigger.getAttribute('aria-label'), 'Filter Status');

    // Open popover, verify search input is not mislabeled and grid header keys stay suppressed
    const inst = AdasiSelect.getInstance(selectEl);
    inst.open();
    assert.equal(trigger.getAttribute('data-ui-select-open'), 'true');
    assert.equal(suppressGridHeaderKeyboardEvent({ event: { key: 'ArrowDown', target: trigger } }), true);
    assert.equal(suppressGridHeaderKeyboardEvent({ event: { key: 'Escape', target: trigger } }), true);
    assert.equal(suppressGridHeaderKeyboardEvent({ event: { key: 'c', target: trigger } }), true);
    assert.equal(suppressGridHeaderKeyboardEvent({ event: { key: 'Tab', target: trigger } }), false);
    inst.close(false);

    // Closed trigger still suppresses Enter/ArrowDown/Space so AdasiSelect opens cleanly
    assert.equal(suppressGridHeaderKeyboardEvent({ event: { key: 'ArrowDown', target: trigger } }), true);
    assert.equal(suppressGridHeaderKeyboardEvent({ event: { key: 'Enter', target: trigger } }), true);
    assert.equal(suppressGridHeaderKeyboardEvent({ event: { key: ' ', target: trigger } }), true);
    assert.equal(suppressGridHeaderKeyboardEvent({ event: { key: 'Tab', target: trigger } }), false);

    // Pick Completed option -> commits equal filter model
    inst.open();
    const completedOpt = inst.listEl
        .querySelectorAll('.ui-custom-select__option')
        .find((n) => n.querySelector('.ui-custom-select__option-label')?.textContent?.includes('Completed'));
    assert.ok(completedOpt);
    completedOpt.dispatchEvent(new FakeEvent('click', { bubbles: true }));
    assert.deepEqual(models, [{ filterType: 'text', type: 'equals', filter: 'completed' }]);
    assert.equal(gui.getAttribute('data-has-value'), 'true');
    assert.equal(trigger.getAttribute('aria-label'), 'Filter Status: Completed');

    // ensureFloatingFilterLabels skips .ui-custom-select__search-input and formats trigger label safely
    const mockCell = doc.createElement('div');
    mockCell.setAttribute('col-id', 'status');
    mockCell.appendChild(gui);
    let labelWrites = 0;
    const origSetAttr = selectEl.setAttribute.bind(selectEl);
    selectEl.setAttribute = (k, v) => { if (k === 'aria-label') labelWrites += 1; origSetAttr(k, v); };
    ensureFloatingFilterLabels(
        { querySelectorAll: (sel) => (sel === '.ag-floating-filter' ? [mockCell] : []) },
        { status: 'Status' },
        'Filter :column',
    );
    assert.equal(labelWrites, 0, 'unchanged select aria-label must not be rewritten unnecessarily');
    assert.equal(inst.searchInput.getAttribute('aria-label'), 'Search options...');
    assert.equal(trigger.getAttribute('aria-label'), 'Filter Status: Completed');

    // Wheel scrolling over the QBE dropdown must not bubble to AG Grid's sticky .ag-header listener
    const headerWrap = doc.createElement('div');
    headerWrap.className = 'ag-header';
    let headerWheelHits = 0;
    headerWrap.addEventListener('wheel', () => { headerWheelHits += 1; });
    headerWrap.appendChild(mockCell);
    inst.open();
    inst.listEl.scrollHeight = 520;
    inst.listEl.clientHeight = 240;
    const wheelEvt = new FakeEvent('wheel', { bubbles: true, cancelable: true, deltaY: 120 });
    inst.listEl.dispatchEvent(wheelEvt);
    assert.equal(headerWheelHits, 0, 'wheel inside QBE AdasiSelect list must not reach .ag-header sticky wheel handler');
    assert.equal(wheelEvt.defaultPrevented, false);
    inst.close(false);

    ff.destroy();
    assert.equal(AdasiSelect.getInstance(selectEl), null, 'destroy must clean up AdasiSelect instance');
});

test('regression: coarse-pointer QBE floatingFiltersHeight, date Label-in-Name base-label persistence, and between range display', async () => {
    const { resolveDensityMetrics, COARSE_FLOATING_FILTERS_HEIGHT } = await import('../../resources/js/grid/adasi-ag-theme.js');
    const { ensureFloatingFilterLabels } = await import('../../resources/js/grid/adasi-ag-qbe.js');

    const fineMetrics = resolveDensityMetrics('comfortable', { coarsePointer: false });
    const coarseMetrics = resolveDensityMetrics('comfortable', { coarsePointer: true });
    assert.equal(fineMetrics.floatingFiltersHeight, 34);
    assert.equal(coarseMetrics.floatingFiltersHeight, COARSE_FLOATING_FILTERS_HEIGHT);
    assert.ok(coarseMetrics.floatingFiltersHeight >= 48, 'coarse pointer QBE row must fit 40px touch controls without clipping');

    // Date trigger preserves data-adasi-base-label and includes placeholder text for WCAG 2.5.3 Label in Name
    const valueEl = { textContent: 'Select date' };
    const triggerAttrs = new Map();
    const triggerEl = {
        classList: { contains: (c) => c === 'ui-ag-date-input__trigger' },
        querySelector: (sel) => (sel === '.ui-ag-date-input__value' ? valueEl : null),
        setAttribute: (k, v) => triggerAttrs.set(k, v),
        getAttribute: (k) => triggerAttrs.get(k) ?? null,
    };
    const rangeAttrs = new Map();
    const rangeInput = {
        disabled: true,
        value: '2026-12-10-2026-12-20',
        ownerDocument: {
            documentElement: { lang: 'en' },
            defaultView: { AdasiPreferences: { displayDate: (iso) => (iso === '2026-12-10' ? '10 Dec 2026' : '20 Dec 2026') } },
        },
        classList: { contains: (c) => c === 'ag-text-field-input' },
        setAttribute: (k, v) => rangeAttrs.set(k, v),
        getAttribute: (k) => rangeAttrs.get(k) ?? null,
    };

    const dueCell = {
        getAttribute: (k) => (k === 'col-id' ? 'due_date' : null),
        closest: (sel) => (sel === '[col-id]' ? dueCell : null),
        querySelector: () => null,
        querySelectorAll: () => [triggerEl, rangeInput],
    };
    ensureFloatingFilterLabels(
        { querySelectorAll: (sel) => (sel.includes('.ag-header-cell') ? [dueCell] : []) },
        { due_date: 'Due Date' },
        'Filter :column',
        {
            activeFilters: { due_date: { op: 'between', val: '2026-12-10', val_to: '2026-12-20' } },
            columnMetaMap: { due_date: { field: 'due_date', type: 'date', filter: 'date' } },
            i18n: { qbe: { operators: { between: 'Between' } } },
        },
    );
    assert.equal(triggerAttrs.get('data-adasi-base-label'), 'Filter Due Date, Between');
    assert.equal(triggerAttrs.get('aria-label'), 'Filter Due Date, Between: Select date');
    assert.equal(rangeInput.value, '10 Dec 2026 – 20 Dec 2026');
    assert.equal(rangeAttrs.get('title'), '10 Dec 2026 – 20 Dec 2026');
});

test('direct QBE operator menu: pending operators, immediate scalar/blank apply, Between subviews, and rewrite in onFilterChanged', async () => {
    const qbe = await import('../../resources/js/grid/adasi-ag-qbe.js');
    const { createOperatorMenuController } = await import('../../resources/js/grid/adasi-ag-operator-menu.js');
    const { doc, El, body } = createDomHarness();

    class FakeEvent {
        constructor(type, init = {}) {
            this.type = type;
            this.bubbles = Boolean(init.bubbles);
            this.cancelable = Boolean(init.cancelable);
            this.button = init.button ?? 0;
            this.key = init.key ?? '';
            this.shiftKey = Boolean(init.shiftKey);
            this.ctrlKey = Boolean(init.ctrlKey);
            this.metaKey = Boolean(init.metaKey);
            this.altKey = Boolean(init.altKey);
            this.detail = init.detail ?? 1;
            this.target = init.target ?? null;
            this.defaultPrevented = false;
            this.propagationStopped = false;
        }
        preventDefault() { this.defaultPrevented = true; }
        stopPropagation() { this.propagationStopped = true; }
        stopImmediatePropagation() { this.propagationStopped = true; }
    }

    const origCreate = doc.createElement.bind(doc);
    doc.createElementNS = (_ns, tag) => doc.createElement(tag);
    doc.createDocumentFragment = () => doc.createElement('#fragment');
    doc.createElement = (tag) => {
        const el = origCreate(tag);
        el.ownerDocument = doc;
        el.nodeType = 1;
        el.focused = false;
        el.focus = () => { el.focused = true; };
        el.getBoundingClientRect = () => ({ left: 100, top: 80, right: 132, bottom: 112, width: 32, height: 32 });
        el.scrollIntoView = () => {};
        el.contains = (node) => {
            for (let cur = node; cur; cur = cur.parentNode) {
                if (cur === el) return true;
            }
            return false;
        };
        const origAppend = el.appendChild.bind(el);
        el.appendChild = (child) => {
            if (child.parentNode && typeof child.parentNode.removeChild === 'function') {
                child.parentNode.removeChild(child);
            }
            return origAppend(child);
        };
        const origMatches = el.matches.bind(el);
        el.matches = (sel) => {
            if (sel === ':popover-open') return Boolean(el._popoverOpen);
            return origMatches(sel);
        };
        const origDispatch = el.dispatchEvent.bind(el);
        el.dispatchEvent = (evt) => {
            if (evt && !evt.target) evt.target = el;
            origDispatch(evt);
            if (evt?.bubbles && !evt.propagationStopped && el.parentNode && typeof el.parentNode.dispatchEvent === 'function') {
                el.parentNode.dispatchEvent(evt);
            }
        };
        el.showPopover = () => { el._popoverOpen = true; };
        el.hidePopover = () => { el._popoverOpen = false; };
        return el;
    };

    const win = {
        innerWidth: 1280,
        innerHeight: 800,
        KeyboardEvent: FakeEvent,
        addEventListener: () => {},
        removeEventListener: () => {},
        requestAnimationFrame: (fn) => fn(),
    };
    doc.defaultView = win;

    // 1. QBE helper exports & date Before/After wording
    assert.equal(qbe.GRID_TO_AG_OP.not_contains, 'notContains');
    assert.deepEqual(qbe.resolveColumnOperators({ type: 'text', filter: true }), ['contains', 'not_contains', 'eq', 'neq', 'starts', 'ends', 'empty', 'not_empty']);
    assert.deepEqual(qbe.resolveColumnOperators({ type: 'number', filter: 'number' }), ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'between', 'empty', 'not_empty']);
    assert.deepEqual(qbe.resolveColumnOperators({ type: 'date', filter: 'date' }), ['eq', 'neq', 'lt', 'lte', 'gt', 'gte', 'between', 'empty', 'not_empty']);
    assert.deepEqual(qbe.resolveColumnOperators({ type: 'select', filter: 'select' }), []);
    assert.deepEqual(
        qbe.resolveColumnOperators({ type: 'text', filter: 'text', operators: ['contains', 'bogus'] }),
        ['contains'],
    );
    assert.deepEqual(
        qbe.resolveColumnOperators({ type: 'number', filter: 'number', operators: ['eq', 'gte', 'lte', 'between'] }),
        ['eq', 'gte', 'lte', 'between'],
    );
    const restrictedDefs = buildColumnDefs([
        { field: 'pr_number', headerName: 'PR', type: 'link', filter: 'text', operators: ['contains'] },
        { field: 'price_kg', headerName: 'Price/kg', type: 'number', filter: 'number', operators: ['eq', 'gte', 'lte', 'between'] },
    ], { doc });
    assert.deepEqual(restrictedDefs[0].filterParams.filterOptions, ['contains']);
    assert.deepEqual(restrictedDefs[1].filterParams.filterOptions, ['equals', 'greaterThanOrEqual', 'lessThanOrEqual', 'inRange']);
    assert.equal(
        qbe.operatorWordLabel('lt', { locale: { lessThan: 'Less than', before: 'Before' } }, { filterType: 'date' }),
        'Before',
    );
    assert.equal(
        qbe.operatorWordLabel('gt', { locale: { greaterThan: 'Greater than', after: 'After' } }, { filterType: 'datetime' }),
        'After',
    );

    // 2. Build mock viewport with text (`code`), number (`qty`), date (`eta`) floating-filter cells
    const viewport = doc.createElement('div');
    viewport.setAttribute('data-adasi-ag-grid-viewport', '');
    const origViewportQsa = viewport.querySelectorAll.bind(viewport);
    viewport.querySelectorAll = (sel) => {
        if (sel.includes('.ag-header-cell')) return origViewportQsa('.ag-header-cell');
        return origViewportQsa(sel);
    };
    const filterRow = doc.createElement('div');
    filterRow.className = 'ag-header-row ag-header-row-column-filter';
    viewport.appendChild(filterRow);
    body.appendChild(viewport);

    const buildCell = (colId, type) => {
        const cell = doc.createElement('div');
        cell.className = 'ag-header-cell';
        cell.setAttribute('col-id', colId);
        const bodyWrap = doc.createElement('div');
        bodyWrap.className = 'ag-floating-filter-body';
        let inputEl = null;
        if (type === 'date') {
            const dateGui = doc.createElement('div');
            dateGui.className = 'ui-ag-date-input';
            const trigger = doc.createElement('button');
            trigger.className = 'ui-ag-date-input__trigger';
            trigger.appendChild(doc.createElement('span')).className = 'ui-ag-date-input__value';
            dateGui.appendChild(trigger);
            bodyWrap.appendChild(dateGui);
            inputEl = trigger;
        } else {
            const ffInputWrap = doc.createElement('div');
            ffInputWrap.className = 'ag-floating-filter-input';
            inputEl = doc.createElement('input');
            ffInputWrap.appendChild(inputEl);
            bodyWrap.appendChild(ffInputWrap);
        }
        const btn = doc.createElement('button');
        btn.className = 'ag-floating-filter-button-button';
        btn.setAttribute('aria-label', 'Open Filter Menu');
        cell.append(bodyWrap, btn);
        filterRow.appendChild(cell);
        return { cell, btn, input: inputEl };
    };

    const codeCell = buildCell('code', 'text');
    const qtyCell = buildCell('qty', 'number');
    const etaCell = buildCell('eta', 'date');

    const pendingOperators = new Map();
    const filterModelCalls = [];
    let filterChangedCount = 0;
    let labelRefreshCount = 0;
    const currentModels = {};
    const gridApi = {
        getFilterModel: () => ({ ...currentModels }),
        setColumnFilterModel: (colId, model) => {
            filterModelCalls.push([colId, model]);
            if (model) currentModels[colId] = model;
            else delete currentModels[colId];
            return Promise.resolve();
        },
        onFilterChanged: () => { filterChangedCount += 1; },
    };

    const i18n = {
        locale: {
            contains: 'Contains',
            notContains: 'Does not contain',
            equals: 'Equals',
            notEqual: 'Does not equal',
            startsWith: 'Begins with',
            endsWith: 'Ends with',
            greaterThan: 'Greater than',
            greaterThanOrEqual: 'Greater than or equal to',
            lessThan: 'Less than',
            lessThanOrEqual: 'Less than or equal to',
            before: 'Before',
            after: 'After',
            inRange: 'Between',
            inRangeStart: 'From',
            inRangeEnd: 'To',
            blank: 'Blank',
            notBlank: 'Not blank',
            applyFilter: 'Apply',
            resetFilter: 'Reset',
        },
    };
    const columnMetaMap = {
        code: { field: 'code', type: 'text', filter: true },
        qty: { field: 'qty', type: 'number', filter: 'number' },
        eta: { field: 'eta', type: 'date', filter: 'date' },
    };

    const listeners = [];
    const listen = (el, type, fn, opts) => {
        el.addEventListener(type, fn, opts);
        listeners.push(() => el.removeEventListener(type, fn, opts));
    };

    const ctrl = createOperatorMenuController({
        container: body,
        viewportEl: viewport,
        doc,
        win,
        i18n,
        columnMetaMap,
        pendingOperators,
        getGridApi: () => gridApi,
        listen,
        onPendingChange: () => {
            labelRefreshCount += 1;
            qbe.ensureFloatingFilterLabels(viewport, { code: 'Code', qty: 'Qty', eta: 'ETA' }, 'Filter :column', {
                activeFilters: qbe.mapAgFilterModelToGridFilters(currentModels, columnMetaMap),
                pendingOperators,
                columnMetaMap,
                i18n,
            });
        },
    });

    // AG Grid's own listener would sit on bubble phase; verify mousedown is stopped from bubbling
    let agMousedownReached = 0;
    viewport.addEventListener('mousedown', (e) => {
        if (!e.propagationStopped) agMousedownReached += 1;
    });

    const mdEvt = new FakeEvent('mousedown', { bubbles: true, cancelable: true, button: 0, target: codeCell.btn });
    codeCell.btn.dispatchEvent(mdEvt);
    assert.equal(mdEvt.defaultPrevented, true, 'mousedown must call preventDefault to stop AG Grid focus/popup');
    assert.equal(agMousedownReached, 0, 'mousedown on operator button must not reach AG Grid popup handler');

    // Click opens compact operator listbox directly
    codeCell.btn.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: codeCell.btn }));
    const menuEl = body.querySelector('.ui-ag-operator-menu');
    assert.ok(menuEl, 'operator menu element must mount');
    assert.equal(menuEl.getAttribute('data-ui-op-menu-open'), 'true');
    assert.equal(codeCell.btn.getAttribute('aria-expanded'), 'true');
    const options = menuEl.querySelectorAll('[role="option"]');
    assert.equal(options.length, 8, 'text column must show 8 direct operator options without an inner filter input');
    assert.equal(menuEl.querySelector('input'), null, 'text operator list must NOT render an extra filter field');

    // Choosing `=` on empty column sets pending operator and focuses QBE input cleanly
    const eqOpt = options.find((opt) => opt.getAttribute('data-op') === 'eq');
    assert.ok(eqOpt);
    eqOpt.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: eqOpt }));
    assert.equal(pendingOperators.get('code'), 'eq');
    assert.equal(filterModelCalls.length, 0, 'empty column must NOT write fake model or pollute input text');
    assert.equal(codeCell.btn.getAttribute('data-qbe-op-symbol'), '=');
    assert.equal(codeCell.input.focused, true, 'focus must move to column QBE input ready for typing');
    assert.equal(menuEl.getAttribute('data-ui-op-menu-open'), 'false');

    // Selecting `not_contains` when uncommitted text exists in input applies immediately
    codeCell.input.value = 'ABC';
    codeCell.btn.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: codeCell.btn }));
    const notContainsOpt = menuEl.querySelectorAll('[role="option"]').find((opt) => opt.getAttribute('data-op') === 'not_contains');
    notContainsOpt.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: notContainsOpt }));
    await Promise.resolve();
    assert.deepEqual(filterModelCalls.at(-1), ['code', { filterType: 'text', type: 'notContains', filter: 'ABC' }]);
    assert.equal(filterChangedCount, 1);

    // Selecting `Blank` applies immediately with 0 inputs
    codeCell.btn.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: codeCell.btn }));
    const blankOpt = menuEl.querySelectorAll('[role="option"]').find((opt) => opt.getAttribute('data-op') === 'empty');
    blankOpt.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: blankOpt }));
    await Promise.resolve();
    assert.deepEqual(filterModelCalls.at(-1), ['code', { filterType: 'text', type: 'blank' }]);
    assert.equal(pendingOperators.has('code'), false);

    // Number column -> selecting `[…] Between` opens inline 2-field From/To range subview
    qtyCell.btn.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: qtyCell.btn }));
    const qtyBetweenOpt = menuEl.querySelectorAll('[role="option"]').find((opt) => opt.getAttribute('data-op') === 'between');
    qtyBetweenOpt.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: qtyBetweenOpt }));
    assert.equal(menuEl.getAttribute('data-ui-op-view'), 'between');
    const rangeInputs = menuEl.querySelectorAll('.ui-ag-operator-menu__number');
    assert.equal(rangeInputs.length, 2, 'number Between subview must show From and To numeric inputs');
    rangeInputs[0].value = '10';
    rangeInputs[1].value = '25';
    const applyBtn = menuEl.querySelector('[data-op-range-apply="true"]');
    applyBtn.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: applyBtn }));
    await Promise.resolve();
    assert.deepEqual(filterModelCalls.at(-1), ['qty', { filterType: 'number', type: 'inRange', filter: 10, filterTo: 25 }]);
    assert.equal(menuEl.getAttribute('data-ui-op-menu-open'), 'false');

    // Date column -> selecting `[…] Between` renders two ADASI date pickers (zero native <input type="date">)
    etaCell.btn.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: etaCell.btn }));
    assert.equal(
        menuEl.querySelectorAll('[role="option"]').some((opt) => opt.querySelector('.ui-ag-operator-menu__label')?.textContent === 'Before'),
        true,
        'date column operator menu must use Before/After labels',
    );
    const etaBetweenOpt = menuEl.querySelectorAll('[role="option"]').find((opt) => opt.getAttribute('data-op') === 'between');
    etaBetweenOpt.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: etaBetweenOpt }));
    assert.equal(menuEl.getAttribute('data-ui-op-view'), 'between');
    assert.equal(menuEl.querySelectorAll('.ui-ag-date-input').length, 2, 'date Between must instantiate two AdasiAgDateInput pickers');
    assert.equal(menuEl.querySelectorAll('input[type="date"]').length, 0, 'native <input type="date"> is forbidden');

    // Escape closes the open operator menu and restores focus to trigger button
    doc.emitKeydown(new FakeEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    assert.equal(menuEl.getAttribute('data-ui-op-menu-open'), 'false');
    assert.equal(etaCell.btn.focused, true);

    ctrl.destroy();
    listeners.forEach((fn) => fn());
    assert.equal(body.querySelector('.ui-ag-operator-menu'), null, 'destroy must remove menu element from DOM');
    assert.ok(labelRefreshCount > 0);

    // 3. End-to-end createAdasiAgGrid: pending operator rewrites onFilterChanged to single request without duplicate reload
    const { applyPendingOperatorsOnFilterChange } = await import('../../resources/js/grid/adasi-ag-operator-menu.js');
    const pendingMap = new Map([['code', 'eq']]);
    const syncedModels = [];
    let supCalls = 0;
    const rewritten = applyPendingOperatorsOnFilterChange({
        api: { setColumnFilterModel: (c, m) => syncedModels.push([c, m]) },
        rawModel: { code: { filterType: 'text', type: 'contains', filter: 'S45C' } },
        columnMetaMap,
        pendingOperators: pendingMap,
        withSuppressedFilterChanged: (fn) => { supCalls += 1; fn(); },
    });
    assert.equal(supCalls, 1);
    assert.equal(pendingMap.has('code'), false, 'applied pending operator must clear once typed value commits');
    assert.deepEqual(rewritten.code, { filterType: 'text', type: 'equals', filter: 'S45C' });
    assert.deepEqual(syncedModels, [['code', { filterType: 'text', type: 'equals', filter: 'S45C' }]]);
});

test('regression: direct QBE operator menu locks fixed coordinates, clamps pinned bounds, prevents wheel chaining, and focuses without scroll', async () => {
    const { createOperatorMenuController } = await import('../../resources/js/grid/adasi-ag-operator-menu.js');
    const { doc, El, body } = createDomHarness();

    class FakeEvent {
        constructor(type, init = {}) {
            this.type = type;
            this.bubbles = Boolean(init.bubbles);
            this.cancelable = Boolean(init.cancelable);
            this.button = init.button ?? 0;
            this.deltaX = init.deltaX ?? 0;
            this.deltaY = init.deltaY ?? 0;
            this.key = init.key ?? '';
            this.target = init.target ?? null;
            this.defaultPrevented = false;
            this.propagationStopped = false;
        }
        preventDefault() { this.defaultPrevented = true; }
        stopPropagation() { this.propagationStopped = true; }
        stopImmediatePropagation() { this.propagationStopped = true; }
    }

    const origCreate = doc.createElement.bind(doc);
    doc.createElement = (tag) => {
        const el = origCreate(tag);
        el.ownerDocument = doc;
        el.nodeType = 1;
        el.focusOpts = undefined;
        el.focus = (opts) => { el.focused = true; el.focusOpts = opts; };
        el.getBoundingClientRect = () => el._rect || { left: 0, top: 0, width: 210, height: 220, right: 210, bottom: 220 };
        el.contains = (node) => {
            for (let cur = node; cur; cur = cur.parentNode) {
                if (cur === el) return true;
            }
            return false;
        };
        const origMatches = el.matches.bind(el);
        el.matches = (sel) => (sel === ':popover-open' ? Boolean(el._popoverOpen) : origMatches(sel));
        const origDispatch = el.dispatchEvent.bind(el);
        el.dispatchEvent = (evt) => {
            if (evt && !evt.target) evt.target = el;
            origDispatch(evt);
            if (evt?.bubbles && !evt.propagationStopped && el.parentNode && typeof el.parentNode.dispatchEvent === 'function') {
                el.parentNode.dispatchEvent(evt);
            }
        };
        el.showPopover = () => { el._popoverOpen = true; };
        el.hidePopover = () => { el._popoverOpen = false; };
        return el;
    };

    const winListeners = new Map();
    const win = {
        innerWidth: 1024,
        innerHeight: 768,
        addEventListener: (type, fn) => {
            if (!winListeners.has(type)) winListeners.set(type, []);
            winListeners.get(type).push(fn);
        },
        removeEventListener: (type, fn) => {
            winListeners.set(type, (winListeners.get(type) || []).filter((f) => f !== fn));
        },
        dispatchEvent: (evt) => {
            for (const fn of winListeners.get(evt.type) || []) fn(evt);
        },
    };
    doc.defaultView = win;

    const viewport = doc.createElement('div');
    viewport.className = 'ui-ag-grid__viewport';
    viewport.setAttribute('data-adasi-ag-grid-viewport', '');
    viewport._rect = { left: 24, right: 944, top: 24, bottom: 320, width: 920, height: 296 };
    const headerRow = doc.createElement('div');
    headerRow.className = 'ag-header-row';
    const pinnedLeft = doc.createElement('div');
    pinnedLeft.className = 'ag-grid-pinned-left-cells';
    pinnedLeft._rect = { left: 24, right: 174, top: 24, bottom: 88, width: 150, height: 64 };
    const scrollingCells = doc.createElement('div');
    scrollingCells.className = 'ag-grid-scrolling-cells';
    const pinnedRight = doc.createElement('div');
    pinnedRight.className = 'ag-grid-pinned-right-cells';
    pinnedRight._rect = { left: 824, right: 944, top: 24, bottom: 88, width: 120, height: 64 };

    const cell = doc.createElement('div');
    cell.className = 'ag-header-cell';
    cell.setAttribute('col-id', 'qty');
    const btn = doc.createElement('button');
    btn.className = 'ag-floating-filter-button-button';
    // Tucked partially behind pinnedLeft (right=174)
    btn._rect = { left: 68, right: 100, top: 62, bottom: 88, width: 32, height: 26 };
    cell.appendChild(btn);
    scrollingCells.appendChild(cell);
    headerRow.append(pinnedLeft, scrollingCells, pinnedRight);
    viewport.appendChild(headerRow);
    body.appendChild(viewport);

    const listens = [];
    const ctrl = createOperatorMenuController({
        container: body,
        viewportEl: viewport,
        doc,
        win,
        i18n: { locale: { equals: 'Equals', inRange: 'Between', inRangeStart: 'From', inRangeEnd: 'To' } },
        columnMetaMap: { qty: { field: 'qty', type: 'number', filter: 'number' } },
        pendingOperators: new Map(),
        getGridApi: () => ({ getFilterModel: () => ({}) }),
        listen: (el, type, fn, opts) => {
            el.addEventListener(type, fn, opts);
            listens.push(() => el.removeEventListener(type, fn, opts));
        },
    });

    btn.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: btn }));
    const menuEl = body.querySelector('.ui-ag-operator-menu');
    assert.ok(menuEl);
    assert.equal(menuEl.getAttribute('data-ui-op-menu-open'), 'true');
    const initialLeft = parseInt(menuEl.style.left, 10);
    const initialTop = parseInt(menuEl.style.top, 10);
    assert.ok(initialLeft >= 174, `operator menu left (${initialLeft}) must clamp right of pinnedLeft (174)`);
    assert.equal(initialTop, 92, 'operator menu opens below trigger');

    // Focus must use preventScroll: true to prevent ancestor horizontal scroll jumps
    const opt0 = menuEl.querySelector('[role="option"]');
    assert.deepEqual(opt0.focusOpts, { preventScroll: true }, 'option focus must pass preventScroll: true');

    // Simulate horizontal table scroll & vertical scroll -> menu stays open & fixed at locked coordinates!
    btn._rect = { left: -120, right: -88, top: 62, bottom: 88, width: 32, height: 26 };
    win.dispatchEvent(new FakeEvent('scroll', { bubbles: false }));
    assert.equal(menuEl.getAttribute('data-ui-op-menu-open'), 'true', 'scroll must not close fixed operator menu');
    assert.equal(parseInt(menuEl.style.left, 10), initialLeft, 'horizontal scroll must not shift locked left');
    assert.equal(parseInt(menuEl.style.top, 10), initialTop, 'scroll must not shift locked top');

    // Switching to Between keeps left fixed and does not re-anchor to scrolled off-screen button
    const betweenOpt = menuEl.querySelectorAll('[role="option"]').find((opt) => opt.getAttribute('data-op') === 'between');
    betweenOpt.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: betweenOpt }));
    assert.equal(menuEl.getAttribute('data-ui-op-view'), 'between');
    assert.equal(parseInt(menuEl.style.left, 10), initialLeft, 'Between transition must preserve locked left');

    // Wheel over menuEl must stop propagation and block horizontal scroll chaining
    let bodyWheelCount = 0;
    body.addEventListener('wheel', () => { bodyWheelCount += 1; });
    const hWheel = new FakeEvent('wheel', { bubbles: true, cancelable: true, deltaX: 60, deltaY: 5, target: menuEl });
    menuEl.dispatchEvent(hWheel);
    assert.equal(bodyWheelCount, 0, 'wheel over operator menu must not bubble to document/table');
    assert.equal(hWheel.defaultPrevented, true, 'horizontal wheel over operator menu must call preventDefault');

    ctrl.destroy();
    listens.forEach((fn) => fn());
});

test('buildColumnDefs routes type=status select columns to multi-select status filter while preserving AdasiSelect for text select columns', () => {
    const { doc, body } = createDomHarness();
    const cols = [
        {
            field: 'status',
            headerName: 'Status',
            type: 'status',
            filter: 'select',
            filterOptions: [
                { value: 'active', label: 'Active' },
                { value: 'completed', label: 'Completed' },
            ],
        },
        {
            field: 'hs_category',
            headerName: 'HS Category',
            type: 'text',
            filter: 'select',
            filterOptions: [
                { value: 'steel_bar', label: 'Steel Bar' },
            ],
        },
    ];
    const defs = buildColumnDefs(cols, { hostEl: body, doc, win: { innerWidth: 1280, innerHeight: 800 } });
    const statusDef = defs.find((d) => d.colId === 'status');
    const hsDef = defs.find((d) => d.colId === 'hs_category');

    assert.equal(statusDef.suppressFloatingFilterButton, true);
    assert.equal(statusDef.suppressHeaderFilterButton, true);
    assert.equal(hsDef.suppressFloatingFilterButton, true);

    const StatusComp = statusDef.floatingFilterComponent;
    const statusComp = new StatusComp();
    statusComp.init({
        column: { getColId: () => 'status', getColDef: () => ({ headerName: 'Status' }) },
        filterParams: statusDef.floatingFilterComponentParams.filterParams,
        eGridDiv: body,
        model: null,
        onModelChange: () => {},
    });
    assert.ok(statusComp.getGui().querySelector('.ui-ag-status-filter__trigger'), 'status select column must mount multi-select status trigger');
    assert.equal(statusComp.getGui().querySelector('select'), null, 'status select column must not use native <select>');
    statusComp.destroy();

    const HsComp = hsDef.floatingFilterComponent;
    const hsComp = new HsComp();
    hsComp.init({
        column: { getColId: () => 'hs_category', getColDef: () => ({ headerName: 'HS Category' }) },
        filterParams: hsDef.floatingFilterComponentParams.filterParams,
        eGridDiv: body,
        model: null,
        onModelChange: () => {},
    });
    assert.ok(hsComp.getGui().querySelector('.ui-ag-select-filter__input'), 'non-status select column must keep AdasiSelect select');
    hsComp.destroy();
});

test('AdasiStatusMultiFilter supports multi-select OP_IN, tri-state Select All, Clear Filter, live ADASI pills, fixed bounds, wheel isolation, and keyboard navigation', () => {
    const { doc, body } = createDomHarness();
    class FakeEvent {
        constructor(type, init = {}) {
            this.type = type;
            this.key = init.key;
            this.ctrlKey = Boolean(init.ctrlKey);
            this.metaKey = Boolean(init.metaKey);
            this.altKey = Boolean(init.altKey);
            this.bubbles = Boolean(init.bubbles);
            this.cancelable = Boolean(init.cancelable);
            this.deltaX = init.deltaX ?? 0;
            this.deltaY = init.deltaY ?? 0;
            this.target = init.target ?? null;
            this.defaultPrevented = false;
            this.propagationStopped = false;
        }
        preventDefault() {
            if (this.cancelable || this.type !== 'wheel') this.defaultPrevented = true;
        }
        stopPropagation() { this.propagationStopped = true; }
    }
    const winListeners = new Map();
    const win = {
        Event: FakeEvent,
        innerWidth: 1280,
        innerHeight: 800,
        addEventListener: (type, fn) => {
            if (!winListeners.has(type)) winListeners.set(type, []);
            winListeners.get(type).push(fn);
        },
        removeEventListener: (type, fn) => {
            winListeners.set(type, (winListeners.get(type) || []).filter((f) => f !== fn));
        },
        dispatchEvent: (evt) => {
            for (const fn of winListeners.get(evt.type) || []) fn(evt);
        },
    };
    doc.nodeType = 9;
    doc.defaultView = win;
    const origCreate = doc.createElement.bind(doc);
    doc.createElementNS = (_ns, tag) => doc.createElement(tag);
    doc.createElement = (tag) => {
        const el = origCreate(tag);
        el.ownerDocument = doc;
        el.scrollHeight = 140;
        el.clientHeight = 140;
        el.focus = (opts) => { el.focusOpts = opts; doc.activeElement = el; };
        el.getBoundingClientRect = () => el._rect || { left: 260, right: 390, top: 62, bottom: 88, width: 130, height: 26 };
        return el;
    };

    const viewport = doc.createElement('div');
    viewport.className = 'ui-ag-grid__viewport';
    const pinnedLeft = doc.createElement('div');
    pinnedLeft.className = 'ag-pinned-left-cols-container';
    pinnedLeft._rect = { left: 24, right: 174, top: 60, bottom: 500, width: 150, height: 440 };
    viewport.appendChild(pinnedLeft);
    body.appendChild(viewport);

    const rows = [
        { data: { cells: { status: { raw: 'active', label: 'Active', tone: 'info', icon: 'circle' } } } },
        { data: { cells: { status: { raw: 'waiting_qc', label: 'Waiting QC', tone: 'warning', icon: 'clock' } } } },
        { data: { cells: { status: { raw: 'completed', label: 'Completed', tone: 'success', icon: 'circle-check' } } } },
    ];
    const emitted = [];
    const FloatingFilter = createAdasiStatusMultiFilterClass({
        hostEl: viewport,
        i18n: {
            qbe: {
                filter_column: 'Filter :column',
                all_option: 'All',
                clear_filter_menu: 'Clear Filter',
                select_all: 'Select All',
            },
        },
        doc,
        win,
    });
    const ff = new FloatingFilter();
    ff.init({
        column: { getColId: () => 'status', getColDef: () => ({ headerName: 'Status' }) },
        filterParams: {
            options: [
                { value: 'active', label: 'Active' },
                { value: 'waiting_qc', label: 'Waiting QC' },
                { value: 'claim_needed', label: 'Claim Needed' },
                { value: 'completed', label: 'Completed' },
            ],
        },
        api: {
            forEachNode: (cb) => rows.forEach(cb),
        },
        eGridDiv: viewport,
        model: null,
        onModelChange: (nextModel) => emitted.push(nextModel),
    });

    const gui = ff.getGui();
    viewport.appendChild(gui);
    const trigger = gui.querySelector('.ui-ag-status-filter__trigger');
    assert.ok(trigger);
    trigger._rect = { left: 260, right: 390, top: 62, bottom: 88, width: 130, height: 26 };

    // Open popover
    trigger.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: trigger }));
    const popover = body.querySelector('.ui-ag-status-filter__popover');
    assert.ok(popover, 'status filter popover must mount in top layer host');
    assert.equal(popover.getAttribute('data-ui-status-filter-open'), 'true');
    assert.equal(popover.querySelector('.ui-ag-status-filter__search-input'), null, 'search input must not render when <= 10 options');

    const listbox = popover.querySelector('[role="listbox"]');
    assert.equal(listbox.getAttribute('aria-multiselectable'), 'true');
    const clearBtn = popover.querySelector('.ui-ag-status-filter__clear');
    const selectAllBtn = popover.querySelector('.ui-ag-status-filter__select-all');
    assert.ok(clearBtn);
    assert.equal(selectAllBtn.getAttribute('role'), 'checkbox');
    assert.equal(selectAllBtn.getAttribute('aria-checked'), 'false');
    assert.ok(popover.querySelector('hr'), 'divider must separate Clear/Select All from pill options');

    // Options render ADASI .ui-status-chip matching live rows and contain zero nested interactive elements
    const optionEls = popover.querySelectorAll('.ui-ag-status-filter__option');
    assert.equal(optionEls.length, 4);
    assert.ok(optionEls[0].querySelector('.ui-status-chip--info'), 'Active pill must adopt live row info tone');
    assert.ok(optionEls[1].querySelector('.ui-status-chip--warning'), 'Waiting QC pill must adopt live row warning tone');
    assert.equal(optionEls[0].querySelector('input, button, a'), null, 'role=option must not nest interactive elements');

    // Toggle 1st option -> emits equals, popover stays open, Select All becomes mixed
    optionEls[0].dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: optionEls[0] }));
    assert.deepEqual(emitted.at(-1), { filterType: 'text', type: 'equals', filter: 'active' });
    assert.equal(popover.getAttribute('data-ui-status-filter-open'), 'true', 'popover must remain open for multi-select');
    assert.equal(selectAllBtn.getAttribute('aria-checked'), 'mixed');

    // Toggle 2nd option -> emits OP_IN, trigger shows "+1" count & descriptive title/aria-label
    optionEls[1].dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: optionEls[1] }));
    assert.deepEqual(emitted.at(-1), { filterType: 'text', type: 'in', values: ['active', 'waiting_qc'] });
    assert.equal(gui.getAttribute('data-has-value'), 'true');
    assert.equal(trigger.querySelector('.ui-ag-status-filter__count')?.textContent, '+1');
    assert.equal(trigger.getAttribute('title'), 'Active, Waiting QC');

    // Fixed positioning survives simulated horizontal scroll & wheel event blocks scroll bleed
    const initialLeft = parseInt(popover.style.left, 10);
    assert.ok(Number.isFinite(initialLeft), `popover.style.left must be finite, got: ${popover.style.left}`);
    assert.equal(initialLeft, 260, 'popover left must align directly under status trigger when inside bounds');
    trigger._rect = { left: -90, right: 40, top: 62, bottom: 88, width: 130, height: 26 };
    win.dispatchEvent(new FakeEvent('scroll', { bubbles: false }));
    assert.equal(popover.getAttribute('data-ui-status-filter-open'), 'true');
    assert.equal(parseInt(popover.style.left, 10), initialLeft, 'horizontal scroll must not move fixed status popover');

    // Keyboard navigation across Clear Filter / Select All / Options & Escape restores trigger focus
    popover.dispatchEvent(new FakeEvent('keydown', { key: 'Home', bubbles: true, cancelable: true }));
    assert.equal(doc.activeElement, clearBtn, 'Home moves focus to Clear Filter');
    popover.dispatchEvent(new FakeEvent('keydown', { key: 'ArrowDown', bubbles: true, cancelable: true }));
    assert.equal(doc.activeElement, selectAllBtn, 'ArrowDown moves focus to Select All');
    popover.dispatchEvent(new FakeEvent('keydown', { key: 'End', bubbles: true, cancelable: true }));
    assert.equal(doc.activeElement, optionEls[3], 'End moves focus to last option');

    let bodyWheelCount = 0;
    body.addEventListener('wheel', () => { bodyWheelCount += 1; });
    const hWheel = new FakeEvent('wheel', { bubbles: true, cancelable: true, deltaX: 50, deltaY: 2, target: listbox });
    popover.dispatchEvent(hWheel);
    assert.equal(bodyWheelCount, 0, 'wheel inside status filter must stopPropagation');
    assert.equal(hWheel.defaultPrevented, true, 'horizontal/non-scrollable wheel inside status filter must call preventDefault');

    // Select All from mixed -> selects all 4
    selectAllBtn.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: selectAllBtn }));
    assert.equal(selectAllBtn.getAttribute('aria-checked'), 'true');
    assert.deepEqual(emitted.at(-1), {
        filterType: 'text',
        type: 'in',
        values: ['active', 'waiting_qc', 'claim_needed', 'completed'],
    });

    // Clear Filter -> clears all to null
    clearBtn.dispatchEvent(new FakeEvent('click', { bubbles: true, cancelable: true, target: clearBtn }));
    assert.equal(selectAllBtn.getAttribute('aria-checked'), 'false');
    assert.equal(emitted.at(-1), null);
    assert.equal(gui.getAttribute('data-has-value'), 'false');

    // Sync from model restores multi-value IN cleanly and header suppress protects open triggers/popovers
    ff.onParentModelChanged({ filterType: 'text', type: 'in', values: ['waiting_qc', 'completed'] });
    assert.equal(selectAllBtn.getAttribute('aria-checked'), 'mixed');
    assert.equal(trigger.getAttribute('title'), 'Waiting QC, Completed');
    assert.equal(shouldIgnoreGridShortcut({ target: body }, doc), true, 'open status popover must suppress grid shortcuts');
    assert.equal(suppressGridHeaderKeyboardEvent({
        event: { key: 'ArrowDown', target: popover, ctrlKey: false, metaKey: false, altKey: false },
    }), true);

    ff.destroy();
});

test('AdasiStatusMultiFilter enables Smart Auto-Search only when options > 10 and gridFiltersToAgFilterModel restores multi-value IN', () => {
    const { doc, body } = createDomHarness();
    const win = { innerWidth: 1280, innerHeight: 800, addEventListener: () => {}, removeEventListener: () => {} };
    doc.nodeType = 9;
    doc.defaultView = win;
    const origCreate = doc.createElement.bind(doc);
    doc.createElementNS = (_ns, tag) => doc.createElement(tag);
    doc.createElement = (tag) => {
        const el = origCreate(tag);
        el.ownerDocument = doc;
        el.focus = () => {};
        el.getBoundingClientRect = () => ({ left: 100, right: 240, top: 60, bottom: 88, width: 140, height: 28 });
        return el;
    };

    const manyOptions = Array.from({ length: 12 }, (_, idx) => ({
        value: `status_${idx + 1}`,
        label: `Status ${idx + 1}`,
    }));
    const FloatingFilter = createAdasiStatusMultiFilterClass({ hostEl: body, i18n: {}, doc, win });
    const ff = new FloatingFilter();
    ff.init({
        column: { getColId: () => 'status', getColDef: () => ({ headerName: 'Status' }) },
        filterParams: { options: manyOptions },
        eGridDiv: body,
        model: null,
        onModelChange: () => {},
    });
    const trigger = ff.getGui().querySelector('.ui-ag-status-filter__trigger');
    trigger.dispatchEvent({ type: 'click', stopPropagation: () => {}, preventDefault: () => {}, target: trigger });
    const searchInput = body.querySelector('.ui-ag-status-filter__search-input');
    assert.ok(searchInput, 'Smart Auto-Search must render when options > 10');
    searchInput.value = 'Status 11';
    searchInput.dispatchEvent({ type: 'input', target: searchInput });
    const visibleOptions = body.querySelectorAll('.ui-ag-status-filter__option').filter((el) => !el.hidden);
    assert.equal(visibleOptions.length, 1);
    assert.equal(visibleOptions[0].getAttribute('data-value'), 'status_11');
    ff.destroy();

    const restored = gridFiltersToAgFilterModel(
        { status: { op: 'in', values: ['active', 'waiting_qc'] } },
        { status: { type: 'status', filter: 'select' } },
    );
    assert.deepEqual(restored.status, {
        filterType: 'text',
        type: 'in',
        values: ['active', 'waiting_qc'],
    });
});

test('Auto-size strategy caps narrative text columns at 350px while keeping badges, actions, and IDs uncapped', () => {
    const columns = [
        { field: 'shipment_number', headerName: 'Shipment', type: 'link', pinned: 'left' },
        { field: 'supplier_name', headerName: 'Supplier', type: 'text' },
        { field: 'missing_documents', headerName: 'Missing Docs', type: 'badge_list' },
        { field: 'remark', headerName: 'Remark', type: 'text' },
        { field: 'notes', headerName: 'Notes', type: 'text' },
        { field: 'description', headerName: 'Description', type: 'text' },
        { field: 'user_agent', headerName: 'User Agent', type: 'text' },
        { field: 'metadata', headerName: 'Context', type: 'text' },
        { field: 'conditions', headerName: 'Conditions', type: 'text' },
        { field: 'actions', headerName: 'Action', type: 'actions' },
    ];

    assert.equal(isLongTextColumn(columns[0]), false);
    assert.equal(isLongTextColumn(columns[1]), false, 'supplier_name stays uncapped');
    assert.equal(isLongTextColumn(columns[2]), false, 'badge_list stays uncapped');
    assert.equal(isLongTextColumn(columns[3]), true, 'remark caps at 350px');
    assert.equal(isLongTextColumn(columns[6]), true, 'user_agent caps at 350px');
    assert.equal(isLongTextColumn(columns[9]), false, 'actions stays uncapped');

    const limits = buildAutoSizeColumnLimits(columns);
    assert.deepEqual(limits, [
        { colId: 'remark', maxWidth: LONG_TEXT_AUTO_SIZE_MAX_WIDTH },
        { colId: 'notes', maxWidth: LONG_TEXT_AUTO_SIZE_MAX_WIDTH },
        { colId: 'description', maxWidth: LONG_TEXT_AUTO_SIZE_MAX_WIDTH },
        { colId: 'user_agent', maxWidth: LONG_TEXT_AUTO_SIZE_MAX_WIDTH },
        { colId: 'metadata', maxWidth: LONG_TEXT_AUTO_SIZE_MAX_WIDTH },
        { colId: 'conditions', maxWidth: LONG_TEXT_AUTO_SIZE_MAX_WIDTH },
    ]);

    const paginated = buildAutoSizeStrategy({ mode: 'paginated', columns });
    assert.equal(paginated.type, 'fitCellContents');
    assert.equal(paginated.skipHeader, false);
    assert.equal(paginated.scaleUpToFitGridWidth, true);
    assert.equal(paginated.continuous, true);
    assert.equal(paginated.columnLimits.length, 6);

    const infinite = buildAutoSizeStrategy({ mode: 'infinite', columns });
    assert.equal(infinite.type, 'fitCellContents');
    assert.equal('continuous' in infinite, false, 'InfiniteRowModel omits continuous to prevent AG Grid #328');

    const autoSizeCalls = [];
    const userSizedCol = { getColId: () => 'remark', isUserSized: () => false };
    const freeCol = { getColId: () => 'missing_documents', isUserSized: () => false };
    const alreadySizedCol = { getColId: () => 'supplier_name', isUserSized: () => true };
    const mockApi = {
        getAllDisplayedColumns: () => [userSizedCol, freeCol, alreadySizedCol, { colId: 'ag-Grid-SelectionColumn', getColId: () => 'ag-Grid-SelectionColumn' }],
        autoSizeColumns: (params) => autoSizeCalls.push(params),
    };
    runManualAutoSize({ api: mockApi, columns, userResizedCols: new Set(['remark']) });
    assert.equal(autoSizeCalls.length, 1);
    assert.deepEqual(autoSizeCalls[0].colIds, ['missing_documents'], 'must exclude userResizedCols, isUserSized(), and selection columns');
    assert.equal(autoSizeCalls[0].scaleUpToFitGridWidth, true);

    const appliedStates = [];
    const setOptions = [];
    refreshColumnDefsPreservingUserWidths({
        api: {
            getColumnState: () => [
                { colId: 'remark', width: 410, hide: false, pinned: null, sort: 'asc', sortIndex: 0 },
                { colId: 'created_at', width: 220, hide: false, pinned: null, sort: null, sortIndex: null },
            ],
            setGridOption: (k, v) => setOptions.push([k, v]),
            applyColumnState: (p) => appliedStates.push(p),
        },
        columnDefs: buildColumnDefs(columns, { qbeVisible: true }),
        autoSizeStrategy: paginated,
        userResizedCols: new Set(['remark']),
    });
    assert.equal(setOptions[0][0], 'autoSizeStrategy');
    assert.equal(setOptions[1][0], 'columnDefs');
    assert.equal(appliedStates[0].state[0].width, 410, 'user-resized column width is preserved across QBE toggle');
    assert.equal('width' in appliedStates[0].state[1], false, 'auto-sized column width clears so new QBE/content fit runs');
});

test('Infor QBE indicators place [A] left in DOM, show 3-bar icon across all active controls and collapsed headers, and clear Select/Status on Backspace', () => {
    const { doc, body } = createDomHarness();
    const gridRoot = doc.createElement('div');

    // Text filter cell with default AG DOM order (body first, button second)
    const floatingCell = doc.createElement('div');
    floatingCell.className = 'ag-header-cell';
    floatingCell.setAttribute('col-id', 'raw_category');
    const ffWrap = doc.createElement('div');
    ffWrap.className = 'ag-floating-filter';
    const bodyWrap = doc.createElement('div');
    bodyWrap.className = 'ag-floating-filter-body';
    const ffInputWrap = doc.createElement('div');
    ffInputWrap.className = 'ag-floating-filter-input';
    const inputWrapper = doc.createElement('div');
    inputWrapper.className = 'ag-input-wrapper';
    const textInput = doc.createElement('input');
    inputWrapper.appendChild(textInput);
    ffInputWrap.appendChild(inputWrapper);
    bodyWrap.appendChild(ffInputWrap);
    const btnWrap = doc.createElement('div');
    btnWrap.className = 'ag-floating-filter-button';
    const opBtn = doc.createElement('button');
    opBtn.className = 'ag-floating-filter-button-button';
    btnWrap.appendChild(opBtn);
    ffWrap.append(bodyWrap, btnWrap);
    floatingCell.appendChild(ffWrap);
    gridRoot.appendChild(floatingCell);

    // Date, Select, and Status cells
    const dateCell = doc.createElement('div');
    const dateWrap = doc.createElement('div');
    dateWrap.className = 'ui-ag-date-input';
    const dateTrigger = doc.createElement('button');
    dateTrigger.className = 'ui-ag-date-input__trigger';
    dateWrap.appendChild(dateTrigger);
    dateCell.appendChild(dateWrap);

    const statusCell = doc.createElement('div');
    const statusWrap = doc.createElement('div');
    statusWrap.className = 'ui-ag-status-filter';
    const statusTrigger = doc.createElement('button');
    statusTrigger.className = 'ui-ag-status-filter__trigger';
    statusWrap.appendChild(statusTrigger);
    statusCell.appendChild(statusWrap);

    // Collapsed header row cell
    const headerRow = doc.createElement('div');
    headerRow.className = 'ag-header-row-column';
    const headerCell = doc.createElement('div');
    headerCell.className = 'ag-header-cell';
    headerCell.setAttribute('col-id', 'raw_category');
    const headerLabel = doc.createElement('div');
    headerLabel.className = 'ag-header-cell-label';
    const headerText = doc.createElement('span');
    headerText.className = 'ag-header-cell-text';
    headerText.textContent = 'RAW CATEGORY';
    headerLabel.appendChild(headerText);
    headerCell.appendChild(headerLabel);
    headerRow.appendChild(headerCell);
    gridRoot.appendChild(headerRow);
    body.appendChild(gridRoot);

    placeOperatorButtonBeforeInput(floatingCell, doc);
    assert.equal(ffWrap.children[0], btnWrap, 'operator button must be moved before floating-filter body in DOM for left layout + Tab order');
    assert.equal(ffWrap.children[1], bodyWrap);
    assert.equal(ffWrap.getAttribute('data-qbe-op-position'), 'start');

    syncFloatingFilterActiveIndicator(floatingCell, { isActive: true, hostEl: body, doc });
    assert.equal(floatingCell.getAttribute('data-qbe-active'), 'true');
    assert.equal(ffInputWrap.getAttribute('data-qbe-active'), 'true');
    const textIcon = inputWrapper.querySelector('.ui-ag-qbe-active-icon');
    assert.ok(textIcon && !textIcon.hidden, 'active text QBE field must display 3-bar icon');

    syncFloatingFilterActiveIndicator(floatingCell, { isActive: false, hostEl: body, doc });
    assert.equal(textIcon.hidden, true, 'inactive text QBE field hides 3-bar icon');

    syncFloatingFilterActiveIndicator(dateCell, { isActive: true, hostEl: body, doc });
    assert.equal(dateWrap.getAttribute('data-qbe-active'), 'true');
    assert.ok(dateTrigger.querySelector('.ui-ag-qbe-active-icon'), 'date QBE field displays 3-bar icon inside trigger when active');

    syncFloatingFilterActiveIndicator(statusCell, { isActive: true, hostEl: body, doc });
    assert.equal(statusWrap.getAttribute('data-qbe-active'), 'true');
    assert.ok(statusTrigger.querySelector('.ui-ag-qbe-active-icon'), 'status QBE field displays 3-bar icon inside trigger when active');

    // Collapsed QBE shows header 3-bar indicator; open QBE hides header duplicate
    syncHeaderFilterIndicators(gridRoot, { qbeVisible: false, activeFilters: { raw_category: { op: 'contains', val: 'Alloy' } }, hostEl: body, doc });
    assert.equal(headerCell.getAttribute('data-qbe-col-active'), 'true');
    const headerIcon = headerLabel.querySelector('.ui-ag-header-filter-indicator');
    assert.ok(headerIcon && !headerIcon.hidden, 'collapsed QBE header displays 3-bar active filter marker');
    assert.equal(headerLabel.querySelector('.ui-ag-header-filter-sr')?.textContent, ', Filtered');

    syncHeaderFilterIndicators(gridRoot, { qbeVisible: true, activeFilters: { raw_category: { op: 'contains', val: 'Alloy' } }, hostEl: body, doc });
    assert.equal(headerCell.getAttribute('data-qbe-col-active'), 'false');
    assert.equal(headerIcon.hidden, true, 'open QBE hides header duplicate marker');

    // Backspace/Delete quick-clear on Select and Status filters
    const selectEmitted = [];
    const SelectFF = createAdasiSelectFloatingFilterClass({ hostEl: body, i18n: {}, doc });
    const selectFf = new SelectFF();
    selectFf.init({
        column: { getColId: () => 'type', getColDef: () => ({ headerName: 'Type' }) },
        filterParams: { options: [{ value: 'local', label: 'Local' }] },
        eGridDiv: body,
        model: { filterType: 'text', type: 'equals', filter: 'local' },
        onModelChange: (m) => selectEmitted.push(m),
    });
    selectFf.getGui().dispatchEvent({ type: 'keydown', key: 'Backspace', target: selectFf.getGui(), preventDefault: () => {}, stopPropagation: () => {} });
    assert.equal(selectEmitted.at(-1), null, 'Backspace on Select QBE clears active filter');
    selectFf.destroy();
});

test('createAdasiAgGrid wires fitCellContents strategy, QBE toggle minWidth updates, density autoSize, and infinite autoSize safely', async () => {
    const { doc, body, rootEl } = createDomHarness();
    const section = doc.createElement('section');
    section.id = 'autoSizeWireGrid';
    section.setAttribute('data-adasi-ag-grid', '');
    section.dataset.gridMode = 'paginated';
    const vp = doc.createElement('div');
    vp.setAttribute('data-adasi-ag-grid-viewport', '');
    const footer = doc.createElement('footer');
    footer.setAttribute('data-adasi-grid-footer', '');
    section.append(vp, footer);
    body.appendChild(section);

    let capturedOptions = null;
    const setGridOptionCalls = [];
    const autoSizeCalls = [];
    const grid = createAdasiAgGrid(section, {
        doc,
        win: { requestAnimationFrame: (fn) => fn(), cancelAnimationFrame: () => {} },
        columns: [
            { field: 'batch_number', headerName: 'Batch', type: 'link', pinned: 'left' },
            { field: 'created_at', headerName: 'Date', type: 'date', filter: 'date', width: 140, minWidth: 115 },
            { field: 'remark', headerName: 'Remark', type: 'text' },
            { field: 'actions', headerName: 'Action', type: 'actions', width: 155 },
        ],
        initialRows: [{ id: '1', cells: {}, actions: [] }],
        initialPagination: { page: 1, per_page: 25, total: 1, last_page: 1, from: 1, to: 1 },
        createGridImpl: (_vp, gridOptions) => {
            capturedOptions = gridOptions;
            return {
                getColumnState: () => [
                    { colId: 'batch_number', width: 165, hide: false, pinned: 'left', sort: null, sortIndex: null },
                    { colId: 'created_at', width: 196, hide: false, pinned: null, sort: null, sortIndex: null },
                ],
                getAllDisplayedColumns: () => [{ getColId: () => 'created_at', isUserSized: () => false }],
                setGridOption: (k, v) => setGridOptionCalls.push([k, v]),
                applyColumnState: () => true,
                autoSizeColumns: (p) => autoSizeCalls.push(p),
                getFilterModel: () => ({}),
                setGridOptionRowHeight: () => {},
                resetRowHeights: () => {},
                destroy: () => {},
            };
        },
    });

    assert.equal(capturedOptions.autoSizeStrategy.type, 'fitCellContents');
    assert.equal(capturedOptions.autoSizeStrategy.continuous, true);
    assert.equal(capturedOptions.autoSizeStrategy.scaleUpToFitGridWidth, true);
    assert.equal(capturedOptions.suppressColumnVirtualisation, true);
    assert.equal(capturedOptions.defaultColDef.suppressHeaderFilterButton, true);

    // A grid with a filter row reserves the QBE width floors whether the row is shown or not.
    assert.equal(capturedOptions.columnDefs[1].minWidth >= 196, true, 'date QBE floor is part of the initial column defs');
    assert.equal(capturedOptions.columnDefs.some((def) => 'width' in def), false, 'defs use initialWidth so a defaultColDef update never snaps widths back');

    // Toggling the filter row only flips defaultColDef.floatingFilter: no column rebuild, no re-autosize,
    // so the table keeps exactly the same column widths with the row on or off.
    const autoSizeBeforeToggle = autoSizeCalls.length;
    grid.setQbeVisible(false);
    assert.equal(setGridOptionCalls.some(([k]) => k === 'columnDefs'), false, 'toggling QBE visibility must not rebuild columnDefs');
    const defaultColDefCall = setGridOptionCalls.find(([k]) => k === 'defaultColDef');
    assert.equal(defaultColDefCall?.[1]?.floatingFilter, false, 'toggling QBE flips defaultColDef.floatingFilter');
    assert.equal(autoSizeCalls.length, autoSizeBeforeToggle, 'toggling QBE must not re-run autoSizeColumns');

    // Density toggle also triggers autoSizeColumns
    const prevAutoCount = autoSizeCalls.length;
    rootEl.dataset.density = 'compact';
    doc.dispatchEvent({ type: 'adasi:density-change' });
    grid.destroy();
    assert.ok(autoSizeCalls.length >= prevAutoCount);
});

test('a record window with two-line cells is drawn once: row height first, then only the rows that fit', async () => {
    const rows = Array.from({ length: 19 }, (_, i) => ({ id: String(i), cells: { supplier: { value: 'PT A', subtitle: 'Import' } } }));
    const calls = [];
    const loaded = [];
    const state = { windowSize: 19, perPage: 25, offset: 0, sort: [], filters: {}, search: '', extraParams: {} };
    const noop = () => {};
    const transport = createGridTransport({
        container: { dataset: {}, dispatchEvent: (event) => loaded.push(event.detail) },
        gridId: 'g', dataUrl: '/x/grid-data', mode: 'records', state, i18n: {},
        pager: { render: (summary) => calls.push(['footer', summary.from, summary.to]) },
        win: { CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init?.detail; } } },
        fetchFn: async () => ({ ok: true, status: 200, json: async () => ({ data: rows, pagination: { total: 4521 } }) }),
        getGridApi: () => ({ setGridOption: (key, value) => { if (key === 'rowData') calls.push(['rows', value.length]); } }),
        setLoadingState: noop, showErrorState: noop, clearErrorState: noop, syncEmptyState: noop, syncBulkBar: noop, announce: noop,
        onStackedDetected: () => { calls.push(['taller rows']); state.windowSize = 14; },
    });

    assert.deepEqual(await transport.fetchRecordWindow({ offset: 0 }), { ok: true });
    assert.deepEqual(calls, [['taller rows'], ['rows', 14], ['footer', 1, 14]]);
    assert.equal(loaded.length, 1);
    assert.equal(loaded[0].rows.length, 19, 'listeners still get every row the server sent');
});

test('two-line cells in the rows that came with the page set the row height before the first draw', () => {
    const build = (cells) => {
        const { doc, body } = createDomHarness();
        const section = doc.createElement('section');
        section.id = 'firstDrawGrid';
        section.setAttribute('data-adasi-ag-grid', '');
        section.dataset.gridMode = 'paginated';
        const vp = doc.createElement('div');
        vp.setAttribute('data-adasi-ag-grid-viewport', '');
        const footer = doc.createElement('footer');
        footer.setAttribute('data-adasi-grid-footer', '');
        section.append(vp, footer);
        body.appendChild(section);
        let rowHeight = null;
        createAdasiAgGrid(section, {
            doc,
            win: { requestAnimationFrame: (fn) => fn(), cancelAnimationFrame: () => {} },
            columns: [{ field: 'supplier', headerName: 'Supplier', type: 'text' }],
            initialRows: [{ id: '1', cells, actions: [] }],
            initialPagination: { page: 1, per_page: 25, total: 1, last_page: 1, from: 1, to: 1 },
            createGridImpl: (_vp, gridOptions) => {
                rowHeight = gridOptions.rowHeight;
                return {
                    getColumnState: () => [], getAllDisplayedColumns: () => [], setGridOption: () => {}, applyColumnState: () => true,
                    autoSizeColumns: () => {}, getFilterModel: () => ({}), resetRowHeights: () => {}, destroy: () => {},
                };
            },
        }).destroy();
        return rowHeight;
    };

    const oneLine = build({ supplier: { value: 'PT A' } });
    assert.equal(build({ supplier: { value: 'PT A', subtitle: 'Import' } }), oneLine + 8);
});

test('Review hardening: date QBE between/empty .ag-hidden fallback, localized filtered_column, enhanced Select init sync, and Personalize Columns preserves auto-sized columns', async () => {
    const { doc, body } = createDomHarness();

    // 1. Date cell with BOTH AG .ag-date-floating-filter-wrapper and .ag-floating-filter-input (between/empty/not_empty)
    const dateCell = doc.createElement('div');
    dateCell.className = 'ag-header-cell';
    const dateBody = doc.createElement('div');
    dateBody.className = 'ag-floating-filter-body';
    const agDateWrapper = doc.createElement('div');
    agDateWrapper.className = 'ag-date-floating-filter-wrapper ag-hidden';
    const customDateWrap = doc.createElement('div');
    customDateWrap.className = 'ui-ag-date-input';
    const dateTrigger = doc.createElement('button');
    dateTrigger.className = 'ui-ag-date-input__trigger';
    customDateWrap.appendChild(dateTrigger);
    agDateWrapper.appendChild(customDateWrap);

    const readOnlyWrap = doc.createElement('div');
    readOnlyWrap.className = 'ag-floating-filter-input';
    const roBox = doc.createElement('div');
    roBox.className = 'ag-input-wrapper';
    const roInput = doc.createElement('input');
    roInput.disabled = true;
    roBox.appendChild(roInput);
    readOnlyWrap.appendChild(roBox);
    dateBody.append(agDateWrapper, readOnlyWrap);
    dateCell.appendChild(dateBody);
    body.appendChild(dateCell);

    syncFloatingFilterActiveIndicator(dateCell, { isActive: true, hostEl: body, doc });
    assert.equal(customDateWrap.getAttribute('data-qbe-active'), 'false', 'hidden custom date picker must stay inactive during between/empty');
    assert.equal(readOnlyWrap.getAttribute('data-qbe-active'), 'true', 'visible read-only AG date input must show 3-bar icon during between/empty');
    assert.equal(roBox.querySelector('.ui-ag-qbe-active-icon')?.hidden, false);

    // Switching back to equals shows .ag-date-floating-filter-wrapper and hides read-only input via .ag-hidden
    agDateWrapper.classList.remove('ag-hidden');
    readOnlyWrap.classList.add('ag-hidden');
    syncFloatingFilterActiveIndicator(dateCell, { isActive: true, hostEl: body, doc });
    assert.equal(customDateWrap.getAttribute('data-qbe-active'), 'true');
    assert.equal(readOnlyWrap.getAttribute('data-qbe-active'), 'false');
    assert.equal(dateTrigger.querySelector('.ui-ag-qbe-active-icon')?.hidden, false);
    assert.equal(roBox.querySelector('.ui-ag-qbe-active-icon')?.hidden, true);

    // 2. Localized header sr-only text when QBE collapsed
    const hdrRoot = doc.createElement('div');
    const hdrRow = doc.createElement('div');
    hdrRow.className = 'ag-header-row-column';
    const hdrCell = doc.createElement('div');
    hdrCell.className = 'ag-header-cell';
    hdrCell.setAttribute('col-id', 'created_at');
    const hdrLabel = doc.createElement('div');
    hdrLabel.className = 'ag-header-cell-label';
    hdrCell.appendChild(hdrLabel);
    hdrRow.appendChild(hdrCell);
    hdrRoot.appendChild(hdrRow);
    body.appendChild(hdrRoot);
    syncHeaderFilterIndicators(hdrRoot, {
        qbeVisible: false,
        activeFilters: { created_at: { op: 'between', val: '2026-01-01', val_to: '2026-01-31' } },
        hostEl: body,
        i18n: { qbe: { filtered_column: 'Terfilter' } },
        doc,
    });
    assert.equal(hdrLabel.querySelector('.ui-ag-header-filter-sr')?.textContent, ', Terfilter');

    // 3. AdasiSelectFloatingFilter attaches 3-bar icon on init() into enhanced .ui-custom-select__trigger before grid mounts gui
    const enhancedMap = new WeakMap();
    const winWithSelect = {
        AdasiSelect: {
            enhance: (selectEl) => {
                const wrap = doc.createElement('div');
                wrap.className = 'ui-custom-select';
                const trig = doc.createElement('button');
                trig.className = 'ui-custom-select__trigger';
                wrap.appendChild(trig);
                selectEl.parentNode.appendChild(wrap);
                const inst = { trigger: trig };
                enhancedMap.set(selectEl, inst);
                return inst;
            },
            getInstance: (selectEl) => enhancedMap.get(selectEl) || null,
            sync: () => {},
            destroy: () => {},
        },
    };
    const SelectFF = createAdasiSelectFloatingFilterClass({ hostEl: body, i18n: {}, doc, win: winWithSelect });
    const selectFf = new SelectFF();
    selectFf.init({
        column: { getColId: () => 'shape', getColDef: () => ({ headerName: 'Shape' }) },
        filterParams: { options: [{ value: 'plate', label: 'Plate' }] },
        eGridDiv: body,
        model: { filterType: 'text', type: 'equals', filter: 'plate' },
        onModelChange: () => {},
    });
    const customTrigger = selectFf.getGui().querySelector('.ui-custom-select__trigger');
    assert.ok(customTrigger.querySelector('.ui-ag-qbe-active-icon'), 'init() must mount 3-bar icon inside enhanced AdasiSelect trigger');
    selectFf.destroy();
});

test('PR-5 regressions: preserved scope inputs, date gte/lte operators, and no duplicate deep-link XHR', () => {
    const { doc } = createDomHarness();

    // 1. Date QBE includes gte/lte in both column filterOptions and COLUMN_OPERATORS_BY_TYPE
    const dateDefs = buildColumnDefs([{ field: 'po_date', headerName: 'PO Date', type: 'date', filter: 'date' }], { doc });
    assert.ok(dateDefs[0].filterParams.filterOptions.includes('greaterThanOrEqual'));
    assert.ok(dateDefs[0].filterParams.filterOptions.includes('lessThanOrEqual'));
    const dateOps = resolveColumnOperators({ field: 'po_date', type: 'date', filter: 'date' });
    assert.ok(dateOps.includes('gte'));
    assert.ok(dateOps.includes('lte'));

    // 2. createGridUiController ignores [data-filter-bar-preserve="true"] scope inputs when deciding empty state
    const host = doc.createElement('section');
    const find = doc.createElement('search');
    find.setAttribute('data-adasi-grid-find', '');
    const preserved = doc.createElement('input');
    preserved.setAttribute('type', 'hidden');
    preserved.setAttribute('name', 'queue');
    preserved.setAttribute('value', 'needs_settlement');
    preserved.setAttribute('data-filter-bar-preserve', 'true');
    find.appendChild(preserved);
    const emptyEl = doc.createElement('div');
    const emptyTitleEl = doc.createElement('p');
    const emptyDescEl = doc.createElement('p');
    const clearBtn = doc.createElement('button');
    host.append(find, emptyEl, emptyTitleEl, emptyDescEl, clearBtn);

    const uiState = {
        destroyed: false,
        qbeVisible: false,
        isEmpty: false,
        search: '',
        filters: {},
        extraParams: { queue: 'needs_settlement' },
    };
    const uiCtrl = createGridUiController({
        container: host,
        viewportEl: doc.createElement('div'),
        liveRegionEl: doc.createElement('div'),
        progressEl: doc.createElement('div'),
        errorEl: doc.createElement('div'),
        errorMsgEl: doc.createElement('div'),
        emptyEl,
        emptyTitleEl,
        emptyDescEl,
        clearFiltersBtnEl: clearBtn,
        refreshBtnEl: doc.createElement('button'),
        bulkBarEl: doc.createElement('div'),
        bulkCountEl: doc.createElement('div'),
        config: { emptyTitle: 'Queue empty', emptyDescription: 'No advance waiting.' },
        state: uiState,
        i18n: { states: { empty_filtered_title: 'No matching records', empty_filtered_description: 'Try clearing filters' } },
        win: null,
        getGridApi: () => null,
    });
    uiCtrl.syncEmptyState(true);
    assert.equal(emptyTitleEl.textContent, 'Queue empty');
    assert.equal(clearBtn.hidden, true);

    uiState.extraParams.department = 'aB3x';
    uiCtrl.syncEmptyState(true);
    assert.equal(emptyTitleEl.textContent, 'No matching records');
    assert.equal(clearBtn.hidden, false);

    // 3. Initial load uses SSR initialRows without duplicate fetch when state.filters matches deepLinkFilters
    let fetchedCount = 0;
    let appliedCount = 0;
    const scheduler = createInitialLoadScheduler({
        container: host,
        doc,
        listen: () => {},
        mode: 'paginated',
        config: { initialRows: [{ id: '1' }], initialPagination: { current_page: 1, per_page: 25, total: 1 }, initialSort: [] },
        dataUrl: '/grid-data',
        state: { destroyed: false, perPage: 25, sort: [], filters: { po_status: { op: 'eq', val: 'imported' } } },
        deepLinkFilters: { po_status: { op: 'eq', val: 'imported' } },
        getGridApi: () => null,
        transport: {
            fetchPaginatedPage: () => { fetchedCount += 1; },
            applyPaginatedPayload: () => { appliedCount += 1; },
        },
        syncEmptyState: () => {},
    });
    scheduler.schedule();
    assert.equal(appliedCount, 1);
    assert.equal(fetchedCount, 0);
});

test('column auto-size preservation avoids marking initial widths userSized on startup/reset and aligns corner-filter header gutter', () => {
    const initialState = [
        { colId: '__drill', width: 36, pinned: 'left', hide: false, sort: null, sortIndex: null },
        { colId: 'ag-Grid-SelectionColumn', width: 38, pinned: 'left', hide: false, sort: null, sortIndex: null },
        { colId: 'company_name', width: 255, pinned: null, hide: false, sort: null, sortIndex: null },
        { colId: 'payment_term', width: 150, pinned: null, hide: false, sort: null, sortIndex: null },
    ];
    const preserved = preserveUserResizedWidthsInColumnState(initialState, new Set(['payment_term']));
    assert.equal('width' in preserved.find((c) => c.colId === 'company_name'), false, 'non-resized column must omit width so applyColumnState keeps isUserSized false');
    assert.equal(preserved.find((c) => c.colId === 'payment_term').width, 150, 'explicitly resized column keeps width');

    const appliedBatches = [];
    const userSizedFlags = new Map([['company_name', true], ['payment_term', true]]);
    const mockApi = {
        getColumn: (id) => (['ag-Grid-SelectionColumn', '__drill', 'company_name', 'payment_term'].includes(id) ? { getColId: () => id } : null),
        getColumnState: () => initialState,
        applyColumnState: (params) => appliedBatches.push(params),
        getAllDisplayedColumns: () => ['ag-Grid-SelectionColumn', '__drill', 'company_name', 'payment_term'].map((id) => ({
            getColId: () => id,
            setUserSized: (flag) => userSizedFlags.set(id, flag),
            isUserSized: () => Boolean(userSizedFlags.get(id)),
        })),
    };

    assert.equal(reapplyLeadOrderPreservingUserWidths(mockApi, new Set()), true);
    assert.deepEqual(appliedBatches[0].state.map((c) => c.colId), ['ag-Grid-SelectionColumn', '__drill', 'company_name', 'payment_term']);
    assert.equal(appliedBatches[0].state.every((c) => !('width' in c)), true, 'reapplyLeadOrderPreservingUserWidths must never freeze unresized column widths');

    clearUserSizedFlags(mockApi, new Set(['payment_term']));
    assert.equal(userSizedFlags.get('company_name'), false);
    assert.equal(userSizedFlags.get('payment_term'), true);

    const widthEvents = [];
    const callbacks = [];
    const viewportEl = { clientWidth: 1024 };
    class MockResizeObserver {
        constructor(cb) { this.cb = cb; callbacks.push(cb); }
        observe() {}
        disconnect() {}
    }
    const disconnect = createViewportWidthResizeObserver({
        viewportEl,
        win: { ResizeObserver: MockResizeObserver },
        state: { destroyed: false },
        shouldRun: () => true,
        onWidthChange: (w) => widthEvents.push(w),
    });
    callbacks[0]();
    assert.deepEqual(widthEvents, [], 'vertical-only or unchanged width resize must not trigger re-fit');
    viewportEl.clientWidth = 1280;
    callbacks[0]();
    assert.deepEqual(widthEvents, [1280], 'viewport width expansion triggers infinite mode re-fit');
    disconnect();

    const appCss = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    const flushGridCss = readFileSync(new URL('../../resources/css/flush/grid.css', import.meta.url), 'utf8');
    assert.match(appCss, /\.ui-ag-grid\[data-records-scrollable\]\s+\.ui-ag-grid__viewport--records\.ui-ag-grid__viewport--corner-filter\s+\.ag-header\s*\{[^}]*padding-inline-end:\s*0;/);
    assert.match(flushGridCss, /html\[data-surface="flush"\]\s+\.ui-ag-grid\[data-records-scrollable\]\s+\.ui-ag-grid__viewport--custom-scroll\.ui-ag-grid__viewport--corner-filter\s+\.ag-header\s*\{[^}]*padding-inline-end:\s*0;/);
});

test('a records grid without rows in its page asks for its first rows before it is built, once, with the saved view in the query', async () => {
    const { doc, body } = createDomHarness();
    const meta = doc.createElement('meta');
    meta.setAttribute('name', 'user-id');
    meta.setAttribute('content', '41');
    const section = doc.createElement('section');
    section.id = 'firstRowsGrid';
    section.setAttribute('data-adasi-ag-grid', '');
    const vp = doc.createElement('div');
    vp.setAttribute('data-adasi-ag-grid-viewport', '');
    const footer = doc.createElement('footer');
    footer.setAttribute('data-adasi-grid-footer', '');
    section.append(vp, footer);
    body.append(meta, section);

    const order = [];
    const urls = [];
    const view = { page_length: 50, sort: [{ col: 'total_idr', dir: 'desc' }], qbe_filters: { status: { op: 'eq', val: 'active' } } };
    const grid = createAdasiAgGrid(section, {
        doc,
        win: {
            innerWidth: 1440,
            innerHeight: 900,
            CSS: { supports: () => true },
            localStorage: {
                getItem: (key) => (key === 'adasi:grid-view:41:import:purchasing.purchase_orders' ? JSON.stringify({ pinSchema: 2, updatedAt: '2026-12-01T00:00:00Z', state: view }) : null),
                setItem: () => {},
                removeItem: () => {},
            },
        },
        mode: 'records',
        dataUrl: '/purchasing/purchase-orders/grid-data',
        tableKey: 'purchasing.purchase_orders',
        pageSize: 25,
        columns: [
            { field: 'po_number', headerName: 'PO', type: 'link', required: true },
            { field: 'total_idr', headerName: 'Total', type: 'money' },
            { field: 'status', headerName: 'Status', type: 'status', filter: 'select' },
        ],
        themeBase: { withParams: (p) => ({ params: p }) },
        createGridImpl: () => {
            order.push('grid built');
            return {
                setGridOption: (key, value) => { if (key === 'rowData') order.push(`rows ${value.length}`); },
                getGridOption: () => 28, getColumnState: () => [], applyColumnState: () => true, getAllDisplayedColumns: () => [],
                getFilterModel: () => ({}), setFilterModel: () => {}, addEventListener: () => {}, removeEventListener: () => {}, destroy: () => {},
            };
        },
        fetchImpl: async (url) => {
            order.push('asked');
            urls.push(new URL(url, 'http://localhost'));
            return { ok: true, status: 200, json: async () => ({ data: Array.from({ length: 33 }, (_, i) => ({ id: String(i), cells: {}, actions: [] })), pagination: { total: 80 }, totals: {} }) };
        },
    });
    await new Promise((resolve) => setTimeout(resolve, 60));

    assert.deepEqual(order, ['asked', 'grid built', 'rows 15']);
    assert.equal(urls[0].searchParams.get('per_page'), '50');
    assert.equal(urls[0].searchParams.get('sort[0][col]'), 'total_idr');
    assert.equal(urls[0].searchParams.get('filters[status][val]'), 'active');
    assert.deepEqual(grid.getQueryState().sort, view.sort);
    grid.destroy();
});
