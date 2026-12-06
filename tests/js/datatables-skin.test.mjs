import test from 'node:test';
import assert from 'node:assert/strict';
import {
    applyAdasiDataTablesSkin,
    handleDataTableAjaxError,
    handleDataTableError,
    promoteDataTableScrollRegion,
    restoreDataTableScrollRegion,
} from '../../resources/js/datatables-skin.js';
import { bootSessionSync } from '../../resources/js/session-sync.js';

function createDomBuilderStub() {
    function makeNode(tag) {
        const el = {
            tagName: tag.toUpperCase(),
            classList: [],
            attributes: {},
            children: [],
            innerHTML: '',
        };
        const api = {
            classAdd(cls) {
                el.classList.push(...String(cls).split(/\s+/).filter(Boolean));
                return api;
            },
            attr(name, value) {
                el.attributes[name] = value;
                return api;
            },
            html(content) {
                el.innerHTML = String(content);
                return api;
            },
            append(nodes) {
                if (Array.isArray(nodes)) {
                    el.children.push(...nodes);
                } else if (nodes) {
                    el.children.push(nodes);
                }
                return api;
            },
            appendTo(parent) {
                parent.append(el);
                return api;
            },
            get(index = 0) {
                return index === 0 ? el : null;
            },
        };
        return api;
    }

    return { c: makeNode };
}

test('applyAdasiDataTablesSkin no-ops safely when DataTable is absent', () => {
    assert.equal(applyAdasiDataTablesSkin(undefined), false);
    assert.equal(applyAdasiDataTablesSkin(null), false);
    assert.equal(applyAdasiDataTablesSkin({}), false);
});

test('applyAdasiDataTablesSkin configures pure-token ADASI classes and pagination renderers', () => {
    const DataTable = {
        defaults: {},
        ext: {
            classes: {},
            renderer: {
                pagingButton: {},
                pagingContainer: {},
            },
        },
        Dom: createDomBuilderStub(),
    };

    assert.equal(applyAdasiDataTablesSkin(DataTable), true);
    assert.equal(DataTable.defaults.renderer, 'adasi');

    const serializedClasses = JSON.stringify(DataTable.ext.classes);
    assert.equal(serializedClasses.includes('form-control'), false);
    assert.equal(serializedClasses.includes('form-select'), false);
    assert.equal(serializedClasses.includes('dt-bootstrap5'), false);
    assert.equal(DataTable.ext.classes.search.input, 'ui-dt-search-input');
    assert.equal(DataTable.ext.classes.length.select, 'ui-dt-length-select');
    assert.equal(DataTable.ext.classes.layout.row, 'dt-layout-row ui-dt-layout-row');

    const activeBtn = DataTable.ext.renderer.pagingButton.adasi({}, 1, '1', true, false);
    assert.equal(activeBtn.display.tagName, 'LI');
    assert.deepEqual(activeBtn.display.classList, ['dt-paging-button', 'page-item', 'active']);
    assert.equal(activeBtn.clicker.tagName, 'BUTTON');
    assert.deepEqual(activeBtn.clicker.classList, ['page-link']);
    assert.equal(activeBtn.clicker.attributes.type, 'button');
    assert.equal(activeBtn.clicker.attributes.role, undefined);
    assert.equal(activeBtn.clicker.attributes['aria-current'], 'page');
    assert.equal(activeBtn.clicker.innerHTML, '1');

    const prevDisabled = DataTable.ext.renderer.pagingButton.adasi({}, 'previous', 'Previous', false, true);
    assert.deepEqual(prevDisabled.display.classList, ['dt-paging-button', 'page-item', 'previous', 'disabled']);
    assert.deepEqual(prevDisabled.clicker.classList, ['page-link', 'previous']);
    assert.equal(prevDisabled.clicker.attributes.disabled, 'disabled');
    assert.equal(prevDisabled.clicker.attributes['aria-disabled'], 'true');

    const nextEnabled = DataTable.ext.renderer.pagingButton.adasi({}, 'next', 'Next', false, false);
    assert.deepEqual(nextEnabled.display.classList, ['dt-paging-button', 'page-item', 'next']);
    assert.deepEqual(nextEnabled.clicker.classList, ['page-link', 'next']);

    const ellipsis = DataTable.ext.renderer.pagingButton.adasi({}, 'ellipsis', '…', false, true);
    assert.equal(ellipsis.display.attributes['aria-hidden'], 'true');
    assert.equal(ellipsis.clicker.tagName, 'SPAN');
    assert.deepEqual(ellipsis.clicker.classList, ['page-link', 'ellipsis']);

    const container = DataTable.ext.renderer.pagingContainer.adasi({}, [prevDisabled.display, activeBtn.display, ellipsis.display, nextEnabled.display]);
    assert.equal(container.tagName, 'UL');
    assert.deepEqual(container.classList, ['pagination']);
    assert.equal(container.children.length, 4);
    assert.equal(typeof DataTable.ext.errMode, 'function', 'skin replaces raw alert errMode with graceful toast handler');
});

test('applyAdasiDataTablesSkin replaces default alert errMode with graceful toast handler and preserves custom errMode', () => {
    const toasts = [];
    const alerts = [];
    const debugErrors = [];
    const fakeWin = {
        AdasiI18n: { t: (key) => (key === 'js.server_tabs.failed' ? 'Could not load data. Please try again shortly.' : key) },
        AdasiDataTable: { errorMessage: 'Unable to load data' },
        AdasiToast: { error: (msg) => toasts.push(msg) },
        AdasiDebug: { error: (...args) => debugErrors.push(args) },
        alert: (msg) => alerts.push(msg),
    };

    const DataTable = {
        defaults: {},
        ext: { errMode: 'alert', classes: {}, renderer: { pagingButton: {}, pagingContainer: {} } },
        Dom: createDomBuilderStub(),
    };

    applyAdasiDataTablesSkin(DataTable, fakeWin);
    assert.equal(typeof DataTable.ext.errMode, 'function');

    // HTTP 500 shows non-technical toast, never browser alert.
    DataTable.ext.errMode({ jqXHR: { status: 500, statusText: 'Internal Server Error' } }, 7, 'DataTables warning: Ajax error');
    assert.deepEqual(toasts, ['Could not load data. Please try again shortly.']);
    assert.deepEqual(alerts, []);
    assert.equal(debugErrors.length, 1);

    // 401/419 session expiry and aborted requests stay silent (handled by session-sync / navigation).
    DataTable.ext.errMode({ jqXHR: { status: 401 } }, 7, 'Unauthorized');
    DataTable.ext.errMode({ jqXHR: { status: 419 } }, 7, 'Page Expired');
    DataTable.ext.errMode({ jqXHR: { status: 0, statusText: 'abort' } }, 7, 'Aborted');
    DataTable.ext.errMode({ table: { hasAttribute: (attr) => attr === 'data-gr-table' }, jqXHR: { status: 500 } }, 7, 'GR inline');
    assert.equal(toasts.length, 1);

    // Shared ajax.error helper handles aborts, session expiry, and fallback messages.
    assert.equal(handleDataTableAjaxError({ aborted: true }, 'abort', '', 'vsBestTable', fakeWin), false);
    assert.equal(handleDataTableAjaxError({ status: 401 }, 'error', '', 'vsBestTable', fakeWin), false);
    assert.equal(handleDataTableAjaxError({ status: 502 }, 'error', 'Bad Gateway', 'vsBestTable', fakeWin), true);
    assert.equal(toasts.length, 2);

    // Fallback to AdasiDataTable.errorMessage when AdasiI18n is absent.
    const fallbackToasts = [];
    handleDataTableError({ jqXHR: { status: 503 } }, 7, 'Unavailable', {
        AdasiDataTable: { errorMessage: 'Tidak dapat memuat data' },
        AdasiToast: { error: (msg) => fallbackToasts.push(msg) },
    });
    assert.deepEqual(fallbackToasts, ['Tidak dapat memuat data']);

    // Custom errMode ('none') is preserved untouched.
    const customDt = {
        defaults: {},
        ext: { errMode: 'none', classes: {}, renderer: { pagingButton: {}, pagingContainer: {} } },
        Dom: createDomBuilderStub(),
    };
    applyAdasiDataTablesSkin(customDt, fakeWin);
    assert.equal(customDt.ext.errMode, 'none');
});

test('applyAdasiDataTablesSkin replaces session-sync alert guard when bootSessionSync runs first during ES module boot', () => {
    const toasts = [];
    const alerts = [];
    const DataTable = {
        defaults: {},
        ext: { errMode: 'alert', classes: {}, renderer: { pagingButton: {}, pagingContainer: {} } },
        Dom: createDomBuilderStub(),
    };
    const doc = Object.assign(new EventTarget(), {
        documentElement: { dataset: {} },
        querySelector: () => null,
        querySelectorAll: () => [],
    });
    const win = Object.assign(new EventTarget(), {
        Event,
        AdasiSession: { crossTab: true, cleanup: false, userId: 7 },
        AdasiLoginUrl: 'http://portal.test/login',
        location: { href: 'http://portal.test/admin/users', origin: 'http://portal.test', assign: () => {} },
        AdasiI18n: { t: (key) => (key === 'js.server_tabs.failed' ? 'Could not load data.' : key) },
        AdasiToast: { error: (msg) => toasts.push(msg) },
        AdasiAlert: { confirm: async () => ({ isConfirmed: false, isDismissed: true }), toast: () => {} },
        AdasiUnsaved: { isDirty: () => false, setSubmitting: () => {} },
        DataTable,
        alert: (msg) => alerts.push(msg),
    });

    // Real browser ES module boot order: session-sync imports and boots before app.js invokes applyAdasiDataTablesSkin.
    bootSessionSync(win, doc);
    assert.equal(typeof DataTable.ext.errMode, 'function');
    assert.equal(DataTable.ext.errMode.adasiSessionAlertGuard, true);

    applyAdasiDataTablesSkin(DataTable, win);
    assert.notEqual(DataTable.ext.errMode.adasiSessionAlertGuard, true);

    DataTable.ext.errMode({ jqXHR: { status: 500 } }, 7, 'Ajax error');
    assert.deepEqual(toasts, ['Could not load data.']);
    assert.deepEqual(alerts, [], 'session-sync alert guard must not leak browser alert() after skin boots');

    // 401 stays silent on toast (handled by session-sync modal).
    DataTable.ext.errMode({ jqXHR: { status: 401 } }, 7, 'Unauthorized');
    assert.equal(toasts.length, 1);
    assert.deepEqual(alerts, []);
});

function createFakeEl(tag, { classes = [], attrs = {}, parent = null } = {}) {
    const classSet = new Set(classes);
    const attrMap = new Map(Object.entries(attrs));
    const el = {
        tagName: tag.toUpperCase(),
        parentElement: parent,
        dataset: {},
        classList: {
            add: (...names) => names.forEach((n) => classSet.add(n)),
            remove: (...names) => names.forEach((n) => classSet.delete(n)),
            contains: (name) => classSet.has(name),
            toArray: () => [...classSet],
        },
        getAttribute: (name) => (attrMap.has(name) ? attrMap.get(name) : null),
        setAttribute: (name, value) => attrMap.set(name, String(value)),
        removeAttribute: (name) => attrMap.delete(name),
        hasAttribute: (name) => attrMap.has(name),
        querySelector: () => null,
        closest: () => null,
    };
    return el;
}

test('promoteDataTableScrollRegion transfers sticky scrollport and a11y region to .dt-layout-full and restores cleanly on destroy', () => {
    const outerFrame = createFakeEl('div', {
        classes: ['ui-data-table__scroll-frame'],
        attrs: { 'data-scroll-right': 'true' },
    });
    const outerScroll = createFakeEl('div', {
        classes: ['ui-data-table__scroll', 'ui-table-sticky'],
        attrs: { role: 'region', tabindex: '0', 'aria-label': 'My Shipments & Deliveries', 'data-scroll-right': 'true' },
        parent: outerFrame,
    });
    const wrapper = createFakeEl('div', { classes: ['dt-container', 'ui-dt-container'], parent: outerScroll });
    const innerFull = createFakeEl('div', { classes: ['dt-layout-cell', 'dt-layout-full'], parent: wrapper });
    wrapper.querySelector = (selector) => (selector === '.dt-layout-table > .dt-layout-full' ? innerFull : null);

    const promoted = promoteDataTableScrollRegion(wrapper);
    assert.equal(promoted, innerFull);

    // Outer host relinquishes scrollport & region semantics without double scrollbars.
    assert.equal(outerScroll.dataset.dtScrollHost, 'true');
    assert.equal(outerScroll.dataset.dtOriginalSticky, 'true');
    assert.equal(outerScroll.classList.contains('ui-table-sticky'), false);
    assert.equal(outerScroll.getAttribute('role'), null);
    assert.equal(outerScroll.getAttribute('tabindex'), null);
    assert.equal(outerScroll.getAttribute('aria-label'), null);
    assert.equal(outerFrame.getAttribute('data-scroll-right'), null);

    // Inner .dt-layout-full owns sticky scrollport and accessible landmark.
    assert.equal(innerFull.classList.contains('ui-data-table__scroll'), true);
    assert.equal(innerFull.classList.contains('ui-table-sticky'), true);
    assert.equal(innerFull.classList.contains('tw:overflow-x-auto'), false);
    assert.equal(innerFull.getAttribute('role'), 'region');
    assert.equal(innerFull.getAttribute('tabindex'), '0');
    assert.equal(innerFull.getAttribute('aria-label'), 'My Shipments & Deliveries');

    // Second call (e.g. draw.dt) is idempotent.
    assert.equal(promoteDataTableScrollRegion(wrapper), innerFull);
    assert.equal(innerFull.classList.contains('ui-table-sticky'), true);
    assert.equal(innerFull.getAttribute('aria-label'), 'My Shipments & Deliveries');

    // destroy.dt restores outer wrapper cleanly.
    assert.equal(restoreDataTableScrollRegion(wrapper), true);
    assert.equal(outerScroll.dataset.dtScrollHost, undefined);
    assert.equal(outerScroll.classList.contains('ui-table-sticky'), true);
    assert.equal(outerScroll.getAttribute('role'), 'region');
    assert.equal(outerScroll.getAttribute('tabindex'), '0');
    assert.equal(outerScroll.getAttribute('aria-label'), 'My Shipments & Deliveries');
});

test('promoteDataTableScrollRegion handles non-sticky DataTables without adding ui-table-sticky', () => {
    const outerScroll = createFakeEl('div', {
        classes: ['ui-data-table__scroll', 'tw:overflow-x-auto'],
        attrs: { role: 'region', tabindex: '0', 'aria-label': 'User Directory' },
    });
    const wrapper = createFakeEl('div', { classes: ['dt-container'], parent: outerScroll });
    const innerFull = createFakeEl('div', { classes: ['dt-layout-full'], parent: wrapper });
    wrapper.querySelector = (selector) => (selector === '.dt-layout-table > .dt-layout-full' ? innerFull : null);

    promoteDataTableScrollRegion(wrapper);
    assert.equal(outerScroll.dataset.dtScrollHost, 'true');
    assert.equal(outerScroll.classList.contains('tw:overflow-x-auto'), false);
    assert.equal(innerFull.classList.contains('ui-data-table__scroll'), true);
    assert.equal(innerFull.classList.contains('tw:overflow-x-auto'), true);
    assert.equal(innerFull.classList.contains('ui-table-sticky'), false);
    assert.equal(innerFull.getAttribute('aria-label'), 'User Directory');

    restoreDataTableScrollRegion(wrapper);
    assert.equal(outerScroll.classList.contains('tw:overflow-x-auto'), true);
    assert.equal(outerScroll.classList.contains('ui-table-sticky'), false);
});

test('restoreDataTableScrollRegion recovers outer host via tableNode when DataTables detaches wrapper before destroy.dt', () => {
    const outerScroll = createFakeEl('div', {
        classes: ['ui-data-table__scroll', 'ui-table-sticky'],
        attrs: { role: 'region', tabindex: '0', 'aria-label': 'Benchmark' },
    });
    const wrapper = createFakeEl('div', { classes: ['dt-container'], parent: outerScroll });
    const innerFull = createFakeEl('div', { classes: ['dt-layout-full'], parent: wrapper });
    wrapper.querySelector = (selector) => (selector === '.dt-layout-table > .dt-layout-full' ? innerFull : null);

    promoteDataTableScrollRegion(wrapper);
    assert.equal(outerScroll.dataset.dtScrollHost, 'true');

    // Simulate DataTables _fnDestroy detaching wrapper and reattaching table directly into outerScroll.
    wrapper.parentElement = null;
    const tableNode = createFakeEl('table', { parent: outerScroll });
    tableNode.closest = (sel) => (sel === '[data-dt-scroll-host="true"]' ? outerScroll : null);

    assert.equal(restoreDataTableScrollRegion(wrapper, tableNode), true);
    assert.equal(outerScroll.dataset.dtScrollHost, undefined);
    assert.equal(outerScroll.classList.contains('ui-table-sticky'), true);
    assert.equal(outerScroll.getAttribute('role'), 'region');
    assert.equal(outerScroll.getAttribute('aria-label'), 'Benchmark');
});
