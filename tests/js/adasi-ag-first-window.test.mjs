import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import { askForFirstWindow, askForFirstWindows, initialListQuery, resolveFirstWindowQuery, takeFirstWindow } from '../../resources/js/grid/adasi-ag-first-window.js';
import { createGridTransport } from '../../resources/js/grid/adasi-ag-transport.js';

const noop = () => {};
const tick = () => new Promise((resolve) => setTimeout(resolve, 0));
const manyRows = (count) => Array.from({ length: count }, (_, i) => ({ id: String(i), cells: { po: { value: `PO/${i}` } } }));
const okAnswer = (count = 40) => ({ ok: true, status: 200, json: async () => ({ data: manyRows(count), pagination: { total: 400 } }) });

/** The few DOM features the early request reads: the container, its section, and the page around it. */
function createPage({ config = {}, density = 'balanced', innerHeight = 700, hiddenTab = false, filterBar = null, viewportEl = null } = {}) {
    const panel = hiddenTab
        ? { hidden: true, parentNode: null, getAttribute: (name) => (name === 'role' ? 'tabpanel' : null), hasAttribute: () => true }
        : null;
    const doc = { documentElement: { dataset: { density } }, querySelector: () => null, querySelectorAll: () => [container], getElementById: (id) => (id === 'bar' ? filterBar : null) };
    const requests = [];
    const win = {
        innerHeight,
        localStorage: { getItem: () => null },
        fetch: async (url, { signal }) => {
            const request = { url: new URL(url, 'http://localhost'), signal };
            requests.push(request);
            return page.respond(request, requests.length);
        },
    };
    doc.defaultView = win;
    const container = {
        id: 'g', dataset: {}, parentNode: panel, ownerDocument: doc,
        closest: () => null, getAttribute: () => null, hasAttribute: () => false, querySelectorAll: () => [],
        querySelector: (selector) => ({
            'script[data-adasi-grid-config]': { textContent: JSON.stringify({ mode: 'auto', dataUrl: '/x/grid-data', pageSize: 25, ...config }) },
            '[data-adasi-ag-grid-viewport]': viewportEl,
        }[selector] ?? null),
    };
    const page = { container, doc, win, requests, respond: async () => okAnswer() };
    return page;
}

/** A page of 700px with a list of 400px in it: 120px above its rows, and a 40px footer below them. */
function createLaidOutPage({ config = {}, below = 0 } = {}) {
    const box = (top, bottom, extra = {}) => ({
        tagName: 'DIV', hidden: false, clientHeight: bottom - top, parentElement: null, nextElementSibling: null,
        getClientRects: () => [{}], getBoundingClientRect: () => ({ top, bottom, height: bottom - top }), ...extra,
    });
    let ownHeight = '';
    const viewportEl = box(120, 520);
    viewportEl.style = { getPropertyValue: () => ownHeight, setProperty: (name, value) => { ownHeight = value; viewportEl.clientHeight = Number.parseInt(value, 10); } };
    const page = createPage({ config, viewportEl });
    const body = box(0, 700, { parentElement: Object.assign(page.doc.documentElement, box(0, 700), { dataset: { density: 'balanced' } }) });
    page.doc.body = body;
    Object.assign(page.container, box(100, 560, { parentElement: body, nextElementSibling: below ? box(560, 560 + below) : null }));
    page.win.getComputedStyle = () => ({});
    return page;
}

function createTransport(page, { state: overrides = {}, ...options } = {}) {
    const state = { windowSize: 19, offset: 0, ...initialListQuery({ config: { pageSize: 25 }, win: page.win }), ...overrides };
    const calls = [];
    const transport = createGridTransport({
        container: page.container,
        gridId: 'g', dataUrl: '/x/grid-data', mode: 'records', state, i18n: {},
        pager: { render: noop }, win: page.win, fetchFn: page.win.fetch,
        takeFirstWindow: () => takeFirstWindow(page.container),
        getGridApi: () => ({ setGridOption: (key, value) => calls.push([key, value.length]) }),
        showErrorState: () => calls.push(['error']),
        setLoadingState: noop, clearErrorState: noop, syncEmptyState: noop, syncBulkBar: noop, announce: noop,
        ...options,
    });
    return { transport, state, calls };
}

test('the rows asked for early are the ones the grid shows, without a second request', async () => {
    const page = createPage();
    askForFirstWindows(page.doc);
    askForFirstWindow(page.container);
    assert.equal(page.requests.length, 1, 'the page script and the grid itself ask once between them');
    assert.equal(page.requests[0].url.searchParams.get('end_row'), '20', 'as many rows as the browser window is tall');

    const { transport, calls } = createTransport(page);
    assert.deepEqual(await transport.fetchRecordWindow({ offset: 0 }), { ok: true });
    assert.equal(page.requests.length, 1);
    assert.deepEqual(calls, [['pinnedBottomRowData', 0], ['rowData', 19]]);

    await transport.fetchRecordWindow({ offset: 0 });
    assert.equal(page.requests.length, 2, 'the early answer is good for one use');
});

test('the early request asks for the rows that fit once the list has filled the page', () => {
    // 700 - 120 - 40 = 540px for the list; its header, filter row, and border take 65px of that.
    const cases = {
        'filter row open': [{}, '13'],
        'filter row closed': [{ config: { qbeOpen: false } }, '14'],
        'two-line rows': [{ config: { columns: [{ key: 'po', stacked: true }] } }, '10'],
        'a section below the list, which then keeps its 400px': [{ below: 100 }, '9'],
        'a list with a height of its own': [{ config: { height: '320px' } }, '7'],
    };
    for (const [name, [options, rows]] of Object.entries(cases)) {
        const page = createLaidOutPage(options);
        askForFirstWindow(page.container);
        assert.equal(page.requests[0].url.searchParams.get('end_row'), rows, name);
    }
});

test('early rows are dropped when the grid ends up asking for something else', async () => {
    const cases = {
        'another sort': (state) => { state.sort = [{ col: 'po', dir: 'desc' }]; },
        'another filter': (state) => { state.filters = { po: { op: 'contains', val: 'A' } }; },
        'another page length': (state) => { state.perPage = 50; },
        'a search': (state) => { state.search = 'SKD11'; },
        'a page filter': (state) => { state.extraParams = { status: 'open' }; },
        'more rows than were asked for': (state) => { state.windowSize = 40; },
    };
    for (const [name, change] of Object.entries(cases)) {
        const page = createPage();
        const { transport, state } = createTransport(page);
        askForFirstWindow(page.container);
        change(state);
        assert.deepEqual(await transport.fetchRecordWindow({ offset: 0 }), { ok: true }, name);
        assert.equal(page.requests.length, 2, name);
        assert.equal(page.requests[0].signal.aborted, true, name);
        assert.equal(page.requests[1].signal.aborted, false, name);
    }

    const page = createPage();
    askForFirstWindow(page.container);
    await createTransport(page).transport.fetchRecordWindow({ offset: 19 });
    assert.deepEqual(page.requests.map(({ url }) => url.searchParams.get('start_row')), ['0', '19']);
});

test('an explicit refresh never shows the early rows', async () => {
    const page = createPage();
    askForFirstWindow(page.container);
    await createTransport(page).transport.reload({ resetPage: false });
    assert.equal(page.requests.length, 2);
    assert.equal(page.requests[0].signal.aborted, true);
});

test('rows that waited too long are asked for again', async (t) => {
    t.mock.timers.enable({ apis: ['Date'], now: 1_000_000 });
    const page = createPage();
    askForFirstWindow(page.container);
    t.mock.timers.tick(10_001);
    assert.equal(takeFirstWindow(page.container), null);
    assert.equal(page.requests[0].signal.aborted, true);
});

test('an early request that fails is asked again, and only that one reports the problem', async () => {
    const expired = [];
    const failures = {
        'server error': [async () => ({ ok: false, status: 500 }), [['error']], 0],
        'no network': [async () => { throw new TypeError('network'); }, [['error']], 0],
        'expired session': [async () => ({ ok: false, status: 401 }), [], 1],
    };
    for (const [name, [respond, reported, dialogs]] of Object.entries(failures)) {
        expired.length = 0;
        const page = createPage();
        page.respond = respond;
        page.win.AdasiSessionSync = { handleActionResponse: (response) => expired.push(response.status) };
        const { transport, calls } = createTransport(page);
        askForFirstWindow(page.container);
        await tick();
        assert.deepEqual([calls, expired], [[], []], `${name}: nothing is shown before the grid asks`);
        assert.deepEqual(await transport.fetchRecordWindow({ offset: 0 }), { ok: false }, name);
        assert.deepEqual(calls, reported, name);
        assert.equal(expired.length, dialogs, name);
        assert.equal(page.requests.length, 2, name);
    }

    const page = createPage();
    page.respond = async (request, nth) => (nth === 1 ? { ok: false, status: 503 } : okAnswer());
    const { transport, calls } = createTransport(page);
    askForFirstWindow(page.container);
    assert.deepEqual(await transport.fetchRecordWindow({ offset: 0 }), { ok: true });
    assert.deepEqual(calls.at(-1), ['rowData', 19], 'a hiccup in the early request does not cost the user anything');
});

test('pinned totals stay suppressed while row space is still measured before slicing rows to fit', async () => {
    const page = createPage();
    page.respond = async () => ({ ok: true, status: 200, json: async () => ({ data: manyRows(19), pagination: { total: 400 }, totals: { po: { value: 400 } } }) });
    const calls = [];
    const { transport, state } = createTransport(page, {
        getGridApi: () => ({ setGridOption: (key, value) => calls.push([key, value.length]) }),
        onRowSpaceChanged: () => { calls.push(['measured']); state.windowSize = 18; },
    });
    await transport.fetchRecordWindow({ offset: 0 });
    assert.deepEqual(calls, [['pinnedBottomRowData', 0], ['measured'], ['rowData', 18]]);
    assert.equal(state.to, 18);
});

test('the list starts from its own defaults plus the filled-in filter bar', () => {
    const field = (name, value, type = 'text') => ({ tagName: 'INPUT', value, getAttribute: (key) => ({ name, type })[key] ?? null });
    const filterBarEl = { querySelectorAll: () => [field('search', ' SKD11 ', 'search'), field('status', 'open'), field('_token', 'x')] };
    const config = { pageSize: 50, initialSort: [1, 2, 3, 4], initialSearch: 'old', initialExtraParams: { queue: 'late', status: 'all' } };

    assert.deepEqual(initialListQuery({ config, filterBarEl, win: {} }), { page: 1, perPage: 50, sort: [1, 2, 3], filters: {}, search: 'SKD11', extraParams: { queue: 'late', status: 'open' } });
    assert.deepEqual(initialListQuery({ config, win: {} }).search, 'old');
    assert.deepEqual(initialListQuery({ config: {}, win: {} }), { page: 1, perPage: 25, sort: [], filters: {}, search: '', extraParams: {} });
});

test('the query sent early follows the saved view the way the grid applies it', () => {
    const state = { perPage: 25, sort: [{ col: 'created_at', dir: 'desc' }], filters: {} };
    const doc = { querySelector: (selector) => ({ getAttribute: () => (selector.includes('user-id') ? '41' : 'import') }) };
    const withCache = (view) => ({
        innerHeight: 900,
        localStorage: { getItem: (key) => (key === 'adasi:grid-view:41:import:purchasing.purchase_orders' && view ? JSON.stringify({ pinSchema: 2, updatedAt: '2026-12-01T00:00:00Z', state: view }) : null) },
    });
    const query = (config, view = null) => resolveFirstWindowQuery({ config: { tableKey: 'purchasing.purchase_orders', pageSize: 25, ...config }, state, doc, win: withCache(view) });
    const asIs = { perPage: 25, sort: state.sort, filters: {} };

    assert.deepEqual(query({}), asIs);
    assert.deepEqual(query({ tableKey: null }, { page_length: 100 }), asIs, 'a grid without saved views keeps its own query');
    assert.deepEqual(query({}, { columns_visible: ['po'] }), asIs, 'a view that only arranges columns changes nothing');
    assert.deepEqual(query({}, { page_length: 100, sort: [{ col: 'po', dir: 'asc' }], qbe_filters: { po: { op: 'eq', val: '1' } } }), { perPage: 100, sort: [{ col: 'po', dir: 'asc' }], filters: { po: { op: 'eq', val: '1' } } });
    assert.deepEqual(query({}, { page_length: 33, qbe_filters: [] }), asIs, 'values the grid refuses are refused here too');
    assert.equal(query({ initialView: { id: 'v', updated_at: '2026-11-01T00:00:00Z', state: { page_length: 50 } } }).perPage, 50);
});

test('nothing is asked early when the rows are already there, or are not wanted yet', () => {
    const asked = (options = {}) => {
        const page = createPage(options);
        askForFirstWindow(page.container);
        return page.requests.map(({ url }) => Number(url.searchParams.get('end_row')));
    };

    assert.deepEqual(asked(), [20]);
    assert.deepEqual(asked({ innerHeight: 9000 }), [100], 'never more than one server block');
    assert.deepEqual(asked({ config: { initialRows: [], initialPagination: { total: 0 } } }), []);
    assert.deepEqual(asked({ config: { autoLoad: false } }), []);
    assert.deepEqual(asked({ config: { initialFilters: { status: { op: 'eq', val: 'open' } } } }), []);
    assert.deepEqual(asked({ config: { initialFilters: [] } }), [20], 'an empty list from the server is not a deep link');
    assert.deepEqual(asked({ config: { mode: 'paginated' } }), []);
    assert.deepEqual(asked({ config: { variant: 'detail' } }), []);
    assert.deepEqual(asked({ config: { dataUrl: '' } }), []);
    assert.deepEqual(asked({ hiddenTab: true }), []);
});

// Where the page prints it is covered by tests/Feature/Grid/GridFirstRowsScriptTest.php.
test('the early module is a build entry of its own and does not pull the grid library in', () => {
    const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
    const entry = 'resources/js/grid/first-rows.js';
    assert.match(read('vite.config.js'), new RegExp(`input: \\[[^\\]]*'${entry}'`));
    assert.doesNotMatch(read(entry), /adasi-ag-grid|ag-grid-community/);
});
