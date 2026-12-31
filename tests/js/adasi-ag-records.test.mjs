import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

import {
    WHEEL_ROWS_PER_TICK,
    clampRecordOffset,
    computeRecordWindowSize,
    createRecordsController,
    isSoleGridInSection,
    measureFillHeight,
    resolveGridMode,
    wheelTicks,
} from '../../resources/js/grid/adasi-ag-records.js';
import {
    areSingleKeyShortcutsEnabled,
    createGridNavigator,
    resolveWorkspaceShell,
    setSingleKeyShortcutsEnabled,
} from '../../resources/js/grid/adasi-ag-toolbar.js';

/** Minimal tree: each node knows its parent and can answer closest()/querySelectorAll(). */
function node({ grid = false, section = false, dialog = false, parent = null } = {}) {
    const el = {
        parent,
        children: [],
        isGrid: grid,
        isSection: section,
        isDialog: dialog,
        dataset: {},
        closest(selector) {
            let cur = this;
            while (cur) {
                if (selector.includes('tabpanel') && cur.isSection) return cur;
                if (selector === 'dialog' && cur.isDialog) return cur;
                cur = cur.parent;
            }
            return null;
        },
        querySelectorAll(selector) {
            if (!selector.includes('data-adasi-ag-grid')) return [];
            const out = [];
            const walk = (n) => {
                for (const c of n.children) {
                    if (c.isGrid) out.push(c);
                    walk(c);
                }
            };
            walk(this);
            return out;
        },
    };
    parent?.children.push(el);
    return el;
}

test('records window size fits whole rows and stays inside the server block (3..100)', () => {
    assert.equal(computeRecordWindowSize(400, 40), 10);
    assert.equal(computeRecordWindowSize(419, 40), 10, 'a partial row is never shown');
    assert.equal(computeRecordWindowSize(60, 40), 3, 'minimum window');
    assert.equal(computeRecordWindowSize(100_000, 20), 100, 'server block cap');
    assert.equal(computeRecordWindowSize(0, 40), 0, 'hidden grid: not measurable yet');
    assert.equal(computeRecordWindowSize(400, 0), 0);
});

test('record offsets clamp to [0, total - window]', () => {
    assert.equal(clampRecordOffset(-5, 100, 10), 0);
    assert.equal(clampRecordOffset(95, 100, 10), 90);
    assert.equal(clampRecordOffset(40.7, 100, 10), 40);
    assert.equal(clampRecordOffset(10, 5, 10), 0, 'fewer rows than the window');
});

test('wheel input becomes whole ticks; trackpad deltas carry, mouse notches always move', () => {
    assert.equal(WHEEL_ROWS_PER_TICK, 3);
    assert.deepEqual(wheelTicks({ deltaY: 100, deltaMode: 0 }), { ticks: 1, carry: 0 });
    assert.deepEqual(wheelTicks({ deltaY: -250, deltaMode: 0 }), { ticks: -2, carry: -50 });
    assert.deepEqual(wheelTicks({ deltaY: 53, deltaMode: 0 }), { ticks: 1, carry: 0 }, 'a 53px notch still moves');

    let carry = 0;
    let ticks = 0;
    for (let i = 0; i < 10; i += 1) {
        const r = wheelTicks({ deltaY: 12, deltaMode: 0 }, carry);
        carry = r.carry;
        ticks += r.ticks;
    }
    assert.equal(ticks, 1, '120px of smooth trackpad movement is one tick');
    assert.deepEqual(wheelTicks({ deltaY: 3, deltaMode: 1 }), { ticks: 1, carry: 20 }, 'line mode: 3 lines = 120px');
});

test('auto mode becomes records only for the sole index grid of its section', () => {
    const doc = node();
    const tabA = node({ section: true, parent: doc });
    const tabB = node({ section: true, parent: doc });
    const gridA = node({ grid: true, parent: tabA });
    const gridB1 = node({ grid: true, parent: tabB });
    const gridB2 = node({ grid: true, parent: tabB });
    const base = { mode: 'auto', dataUrl: '/grid', variant: 'index' };

    assert.equal(isSoleGridInSection(gridA, doc), true);
    assert.equal(isSoleGridInSection(gridB1, doc), false);
    assert.equal(resolveGridMode({ container: gridA, config: base, doc }), 'records');
    assert.equal(gridA.dataset.gridMode, 'records', 'the resolved mode is mirrored on data-grid-mode');
    assert.equal(resolveGridMode({ container: gridB1, config: base, doc }), 'paginated');
    assert.equal(resolveGridMode({ container: gridB2, config: base, doc }), 'paginated');

    // A grid in a dialog does not count against the page grid, and is never a records window itself.
    const pageDoc = node();
    const pageGrid = node({ grid: true, parent: pageDoc });
    const dlg = node({ dialog: true, parent: pageDoc });
    const dialogGrid = node({ grid: true, parent: dlg });
    assert.equal(resolveGridMode({ container: pageGrid, config: base, doc: pageDoc }), 'records');
    assert.equal(resolveGridMode({ container: dialogGrid, config: base, doc: pageDoc }), 'paginated');
});

test('auto keeps paginated where a record window cannot work, while selectable works in records mode', () => {
    const doc = node();
    const grid = node({ grid: true, parent: doc });
    const cases = [
        { mode: 'auto', dataUrl: '/grid', height: 'auto' },
        { mode: 'auto', dataUrl: '' },
        { mode: 'auto', dataUrl: '/grid', variant: 'detail' },
    ];
    for (const config of cases) {
        assert.equal(resolveGridMode({ container: grid, config, doc }), 'paginated', JSON.stringify(config));
    }
    assert.equal(resolveGridMode({ container: grid, config: { mode: 'auto', dataUrl: '/grid', selectable: true }, doc }), 'records',
        'selectable grids keep records mode via persistent ID-keyed selection');
    assert.equal(resolveGridMode({ container: grid, config: { mode: 'records', dataUrl: '/grid', selectable: true }, doc }), 'records',
        'explicit records mode stays active when selectable is enabled');
});

test('explicit modes win, and a JS caller that names no mode keeps paginated', () => {
    const doc = node();
    const grid = node({ grid: true, parent: doc });
    assert.equal(resolveGridMode({ container: grid, config: { dataUrl: '/grid' }, doc }), 'paginated');
    assert.equal(resolveGridMode({ container: grid, config: { mode: 'infinite', dataUrl: '/grid' }, doc }), 'infinite');
    assert.equal(resolveGridMode({ container: grid, config: { mode: 'records', dataUrl: '/grid' }, doc }), 'records');
    assert.equal(resolveGridMode({ container: grid, config: { mode: 'bogus', dataUrl: '/grid' }, doc }), 'paginated');
});

test('single-key shortcuts default on and persist off per browser (WCAG 2.1.4)', () => {
    const store = new Map();
    const win = {
        localStorage: {
            getItem: (k) => (store.has(k) ? store.get(k) : null),
            setItem: (k, v) => store.set(k, String(v)),
            removeItem: (k) => store.delete(k),
        },
    };
    assert.equal(areSingleKeyShortcutsEnabled(win), true);
    setSingleKeyShortcutsEnabled(win, false);
    assert.equal(areSingleKeyShortcutsEnabled(win), false);
    setSingleKeyShortcutsEnabled(win, true);
    assert.equal(areSingleKeyShortcutsEnabled(win), true);
    assert.equal(store.size, 0, 'turning shortcuts back on leaves no residue');

    const throwing = { localStorage: { getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); } } };
    assert.equal(areSingleKeyShortcutsEnabled(throwing), true, 'blocked storage falls back to on');
    assert.doesNotThrow(() => setSingleKeyShortcutsEnabled(throwing, false));
});

test('the workspace shell is reached only through a same-origin parent that exposes the API', () => {
    const shell = { getFrameShortcutState: () => null };
    const top = {};
    assert.equal(resolveWorkspaceShell({ parent: top }), null, 'parent without the shell');
    top.AdasiWorkspaceShell = shell;
    assert.equal(resolveWorkspaceShell({ parent: top }), shell);
    const self = {};
    self.parent = self;
    assert.equal(resolveWorkspaceShell(self), null, 'top-level page has no shell parent');
    const crossOrigin = { get parent() { return { get AdasiWorkspaceShell() { throw new Error('SecurityError'); } }; } };
    assert.equal(resolveWorkspaceShell(crossOrigin), null);
});

test('records navigator delegates sets and records to the records controller', () => {
    const calls = [];
    const records = {
        canGo: (dir) => dir > 0, // the records controller takes a direction, not a kind
        first: () => { calls.push('first'); return true; },
        last: () => { calls.push('last'); return true; },
        page: (dir) => { calls.push(`page:${dir}`); return true; },
        moveRecord: (dir) => { calls.push(`move:${dir}`); return dir > 0; },
    };
    const nav = createGridNavigator({
        mode: 'records',
        state: { total: 100, offset: 0, windowSize: 10 },
        transport: {},
        records,
        getGridApi: () => null,
        announce: () => {},
        i18n: { records: { no_more_records: 'No more records' } },
    });
    assert.equal(nav.canGo('next'), true);
    assert.equal(nav.canGo('first'), false);
    nav.go('next');
    nav.go('last');
    assert.ok(calls.includes('page:1'));
    assert.ok(calls.includes('last'));
    nav.moveRecord(1);
    nav.moveRecord(-1);
    assert.ok(calls.includes('move:1'));
    assert.ok(calls.includes('move:-1'));
});

/** Layout stub: rects and computed styles are given, the tree links parent/next sibling. */
function box(tag, { top = 0, bottom = 0, cs = {}, rendered = true, parent = null } = {}) {
    const el = {
        tagName: tag,
        hidden: false,
        cs: { marginBottom: '0px', paddingBottom: '0px', borderBottomWidth: '0px', borderTopWidth: '0px', overflowY: 'visible', position: 'static', ...cs },
        parentElement: parent,
        nextElementSibling: null,
        clientHeight: bottom - top,
        scrollTop: 0,
        getClientRects: () => (rendered ? [{}] : []),
        getBoundingClientRect: () => ({ top, bottom, height: bottom - top }),
    };
    if (parent) {
        if (parent.lastChild) parent.lastChild.nextElementSibling = el;
        parent.lastChild = el;
    }
    return el;
}

function fillPage({ below = null } = {}) {
    const html = box('HTML', { top: 0, bottom: 652 });
    const body = box('BODY', { top: 0, bottom: 652, parent: html });
    const main = box('MAIN', { top: 0, bottom: 652, cs: { paddingBottom: '8px' }, parent: body });
    const stack = box('DIV', { top: 8, bottom: 515, parent: main });
    const container = box('SECTION', { top: 8, bottom: 503, parent: stack });
    const viewport = box('DIV', { top: 56, bottom: 460, parent: container });
    box('SCRIPT', { rendered: false, parent: stack });
    box('DIV', { top: 0, bottom: 40, cs: { position: 'fixed' }, parent: stack }); // toast host: out of flow
    box('DIV', { top: 515, bottom: 515, parent: stack }); // empty sibling: still costs the 12px gap
    if (below) box('DIV', { top: 527, bottom: 527 + below, parent: main });
    const win = { getComputedStyle: (el) => el.cs, innerHeight: 652, scrollY: 0 };
    return { container, viewport, doc: { documentElement: html, body }, win };
}

test('a records grid that ends the page grows to the bottom of its scroller, chrome included', () => {
    const { container, viewport, doc, win } = fillPage();
    // 652 page - 56 viewport top - (43 grid footer + 12 gap to the empty sibling + 8 main padding)
    assert.equal(measureFillHeight({ container, viewportEl: viewport, doc, win }), 533);
});

test('a visible section below the grid, or a hidden grid, keeps the default height', () => {
    const withSection = fillPage({ below: 120 });
    assert.equal(measureFillHeight({ container: withSection.container, viewportEl: withSection.viewport, doc: withSection.doc, win: withSection.win }), null);
    const hidden = fillPage();
    hidden.viewport.getClientRects = () => [];
    assert.equal(measureFillHeight({ container: hidden.container, viewportEl: hidden.viewport, doc: hidden.doc, win: hidden.win }), null);
});

/** Pure-object DOM for the records controller: enough for the scrollbar, rows area, and observers. */
function fakeEl() {
    const attrs = new Map();
    return {
        style: { setProperty() {}, removeProperty() {}, getPropertyValue: () => '' },
        classList: { add() {}, remove() {}, toggle() {} },
        dataset: {},
        setAttribute(k, v) { attrs.set(k, String(v)); },
        getAttribute(k) { return attrs.get(k) ?? null; },
        append() {},
        appendChild() {},
        toggleAttribute() {},
        querySelector: () => null,
        querySelectorAll: () => [],
        getClientRects: () => [],
        getBoundingClientRect: () => ({ top: 0, bottom: 0, height: 0 }),
        clientHeight: 0,
    };
}

test('the filter-row toggle resizes the record window locally: no refetch, scrollbar a11y follows without footer count text', () => {
    const header = { ...fakeEl(), offsetHeight: 57 };
    const scroller = { ...fakeEl(), clientHeight: 400, querySelector: (sel) => (sel === '.ag-header' ? header : null) };
    const viewportEl = { ...fakeEl(), id: 'g-viewport', querySelector: (sel) => (sel === '.ag-grid-viewport' ? scroller : (sel === '.ag-header' ? header : null)) };
    let summaryWrites = 0;
    const summaryEl = { replaceChildren: () => { summaryWrites += 1; } };
    const container = { ...fakeEl(), id: 'g', closest: () => null, querySelector: (sel) => (sel.includes('ui-pagination__summary') ? summaryEl : null), dispatchEvent() {} };
    const observers = [];
    const win = {
        ResizeObserver: class { constructor(cb) { this.cb = cb; this.els = []; observers.push(this); } observe(el) { this.els.push(el); } disconnect() {} },
        requestAnimationFrame: (cb) => cb(),
        CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init?.detail; } },
    };
    const createdEls = [];
    const doc = { createElement: () => { const el = fakeEl(); createdEls.push(el); return el; }, createTextNode: (text) => ({ text }), querySelector: () => null };
    let rows = [];
    const api = {
        getGridOption: (key) => (key === 'rowHeight' ? 36 : undefined),
        setGridOption: (key, value) => { if (key === 'rowData') rows = value; },
        getDisplayedRowCount: () => rows.length,
        forEachNode: (cb) => rows.forEach((data) => cb({ data })),
        addEventListener() {},
        removeEventListener() {},
    };
    const initialRows = Array.from({ length: 25 }, (_, i) => ({ id: i }));
    rows = initialRows.slice();
    let fetches = 0;
    const state = { total: 4521, isEmpty: false };
    const ctl = createRecordsController({
        container, viewportEl, config: { initialRows }, state, i18n: {}, doc, win,
        getGridApi: () => api,
        transport: { fetchRecordWindow: async () => { fetches += 1; return { ok: true }; } },
        listen: () => {},
    });
    const trackEl = createdEls.find((el) => el.getAttribute('role') === 'scrollbar');
    const headerObserver = observers.find((o) => o.els.includes(header));
    assert.ok(headerObserver, 'the header has its own (undebounced) observer');
    assert.equal(rows.length, 9); // (400 - 57) / 36

    header.offsetHeight = 29; // filter row closed
    headerObserver.cb();
    assert.equal(rows.length, 10);
    assert.deepEqual(rows.map((r) => r.id), [0, 1, 2, 3, 4, 5, 6, 7, 8, 9]);
    assert.equal(state.from, 1);
    assert.equal(state.to, 10);
    assert.match(trackEl.getAttribute('aria-valuetext'), /1.10 of 4521/);
    assert.equal(summaryWrites, 0);

    header.offsetHeight = 57; // filter row open again
    headerObserver.cb();
    assert.equal(rows.length, 9);
    assert.equal(state.from, 1);
    assert.equal(state.to, 9);
    assert.match(trackEl.getAttribute('aria-valuetext'), /1.9 of 4521/);
    assert.equal(summaryWrites, 0);
    assert.equal(fetches, 0, 'toggling the filter row never waits for the server');
    ctl.destroy();
});

test('rows of a fetched window that do not fit stay in reserve: closing the filter row asks the server nothing', () => {
    const header = { ...fakeEl(), offsetHeight: 57 };
    const scroller = { ...fakeEl(), clientHeight: 400, querySelector: (sel) => (sel === '.ag-header' ? header : null) };
    const viewportEl = { ...fakeEl(), id: 'g-viewport', querySelector: (sel) => (sel === '.ag-grid-viewport' ? scroller : (sel === '.ag-header' ? header : null)) };
    const container = { ...fakeEl(), id: 'g', closest: () => null, dispatchEvent() {} };
    const observers = [];
    const win = {
        ResizeObserver: class { constructor(cb) { this.cb = cb; this.els = []; observers.push(this); } observe(el) { this.els.push(el); } disconnect() {} },
        requestAnimationFrame: (cb) => cb(),
        CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init?.detail; } },
    };
    let rows = [];
    let rowHeight = 28;
    const api = {
        getGridOption: (key) => (key === 'rowHeight' ? rowHeight : undefined),
        setGridOption: (key, value) => { if (key === 'rowData') rows = value; },
        getDisplayedRowCount: () => rows.length,
        forEachNode: (cb) => rows.forEach((data) => cb({ data })),
        addEventListener() {},
        removeEventListener() {},
    };
    let fetches = 0;
    let onLoaded = null;
    const state = { total: 4521, isEmpty: false };
    const ctl = createRecordsController({
        container, viewportEl, config: {}, state, i18n: {}, win,
        doc: { createElement: () => fakeEl(), createTextNode: (text) => ({ text }), querySelector: () => null },
        getGridApi: () => api,
        transport: { fetchRecordWindow: async () => { fetches += 1; return { ok: true }; } },
        listen: (el, type, fn) => { if (el === container && type === 'adasi:ag-grid:loaded') onLoaded = fn; },
    });
    ctl.remeasure();
    assert.equal(state.windowSize, 12, 'one-line rows: (400 - 57) / 28');

    // The answer holds 12 rows, but they turn out to be two-line rows: only 9 fit.
    const answer = Array.from({ length: 12 }, (_, i) => ({ id: i }));
    rowHeight = 36;
    ctl.remeasure();
    assert.equal(state.windowSize, 9, 'two-line rows: (400 - 57) / 36');
    rows = answer.slice(0, state.windowSize);
    onLoaded({ detail: { rows: answer } });

    header.offsetHeight = 29; // filter row closed
    observers.find((o) => o.els.includes(header)).cb();
    assert.deepEqual(rows.map((r) => r.id), [0, 1, 2, 3, 4, 5, 6, 7, 8, 9]);
    assert.equal(fetches, 0, 'the tenth row was already here');
    ctl.destroy();
});

test('records scrollbar stays at rendered offset until rows apply, preserves drag preview, and has no smooth thumb transition', async () => {
    const css = fs.readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    const thumbRule = css.match(/\.ui-ag-records-scroll__thumb\s*\{[^}]*\}/);
    assert.ok(thumbRule, '.ui-ag-records-scroll__thumb rule must exist');
    assert.doesNotMatch(thumbRule[0], /transition\s*:/, 'thumb movement must be instant without CSS transition');

    function makeInteractiveEl(tag = 'div') {
        const attrs = new Map();
        const styles = new Map();
        const classes = new Set();
        const listeners = new Map();
        const children = [];
        return {
            tagName: tag.toUpperCase(),
            attrs,
            styles,
            classes,
            children,
            hidden: false,
            clientHeight: 200,
            offsetHeight: 0,
            dataset: {},
            style: {
                setProperty: (k, v) => styles.set(k, String(v)),
                removeProperty: (k) => styles.delete(k),
                getPropertyValue: (k) => styles.get(k) || '',
            },
            classList: {
                add: (...n) => n.forEach((c) => classes.add(c)),
                remove: (...n) => n.forEach((c) => classes.delete(c)),
                toggle: (c, f) => { if (f === undefined) { classes.has(c) ? classes.delete(c) : classes.add(c); } else if (f) classes.add(c); else classes.delete(c); },
                contains: (c) => classes.has(c),
            },
            setAttribute: (k, v) => attrs.set(k, String(v)),
            getAttribute: (k) => attrs.get(k) ?? null,
            toggleAttribute() {},
            setPointerCapture() {},
            releasePointerCapture() {},
            append(...nodes) { children.push(...nodes); },
            appendChild(n) { children.push(n); return n; },
            replaceChildren() {},
            remove() {},
            closest: () => null,
            contains: () => false,
            querySelector: () => null,
            querySelectorAll: () => [],
            getClientRects: () => [],
            getBoundingClientRect: () => ({ top: 0, bottom: 200, height: 200 }),
            addEventListener: (t, fn) => { const a = listeners.get(t) ?? []; a.push(fn); listeners.set(t, a); },
            fire(t, ev = {}) { for (const fn of listeners.get(t) ?? []) fn({ preventDefault() {}, stopPropagation() {}, ...ev }); },
            dispatchEvent(ev) { this.fire(ev.type, ev); },
        };
    }

    const header = { ...makeInteractiveEl('div'), offsetHeight: 40 };
    const scroller = { ...makeInteractiveEl('div'), clientHeight: 400, querySelector: (s) => (s === '.ag-header' ? header : null) };
    const viewportEl = {
        ...makeInteractiveEl('div'),
        id: 'rec-viewport',
        querySelector: (s) => (s === '.ag-grid-viewport' ? scroller : (s === '.ag-header' ? header : null)),
    };
    const container = { ...makeInteractiveEl('section'), id: 'rec-grid' };
    const doc = { createElement: (t) => makeInteractiveEl(t), createTextNode: (text) => ({ text }), querySelector: () => null };
    const win = { requestAnimationFrame: (cb) => cb(), CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init?.detail; } } };
    const api = {
        getGridOption: (k) => (k === 'rowHeight' ? 36 : undefined),
        setGridOption() {},
        getDisplayedRowCount: () => 10,
        forEachNode() {},
        addEventListener() {},
        removeEventListener() {},
    };

    const state = { total: 100, offset: 0, isEmpty: false };
    let resolveFetch;
    const fetchCalls = [];
    const transport = {
        fetchRecordWindow: ({ offset }) => {
            fetchCalls.push(offset);
            return new Promise((res) => { resolveFetch = res; });
        },
    };
    const ctl = createRecordsController({
        container, viewportEl, config: {}, state, i18n: {}, doc, win,
        getGridApi: () => api,
        transport,
        listen: (el, type, fn) => el?.addEventListener?.(type, fn),
    });

    const bar = viewportEl.children.find((c) => c.getAttribute('data-adasi-grid-records-scroll') !== null);
    const track = bar.children[3];
    const thumb = track.children[0];
    const upBtn = bar.children[2];
    const downBtn = bar.children[4];
    track.getBoundingClientRect = () => ({ top: 0, bottom: 200, height: 200 });
    thumb.getBoundingClientRect = () => ({ top: 0, bottom: 20, height: 20 });

    ctl.sync();
    const initialThumbOffset = thumb.styles.get('--ui-ag-records-thumb-offset');
    assert.equal(initialThumbOffset, '0px');
    assert.equal(track.getAttribute('aria-valuenow'), '0');
    assert.equal(upBtn.getAttribute('aria-disabled'), 'true');

    // 1. Wheel / step scroll: thumb stays at rendered offset 0 while fetch is pending; steps coalesce.
    ctl.step(3);
    ctl.step(3);
    assert.equal(track.getAttribute('aria-valuenow'), '0', 'thumb does not jump before rows arrive');
    assert.equal(thumb.styles.get('--ui-ag-records-thumb-offset'), '0px');
    assert.equal(thumb.classes.has('is-pending'), true);
    assert.equal(upBtn.getAttribute('aria-disabled'), 'true', 'boundary arrows follow rendered offset');
    assert.equal(ctl.getWindow().offset, 6, 'coalescing window still tracks requested target');

    // Wait for STEP_COALESCE_MS (60ms) to fire fetchRecordWindow(6)
    await new Promise((r) => setTimeout(r, 80));
    assert.deepEqual(fetchCalls, [6]);
    assert.equal(thumb.styles.get('--ui-ag-records-thumb-offset'), '0px', 'still at 0 while awaiting server response');

    // Server applies rows and dispatches adasi:ag-grid:loaded
    state.offset = 6;
    container.dispatchEvent({ type: 'adasi:ag-grid:loaded' });
    resolveFetch({ ok: true });
    await Promise.resolve();
    await Promise.resolve();

    assert.equal(track.getAttribute('aria-valuenow'), '6');
    assert.notEqual(thumb.styles.get('--ui-ag-records-thumb-offset'), '0px', 'thumb moves once rows render');
    assert.equal(thumb.classes.has('is-pending'), false);
    assert.equal(upBtn.getAttribute('aria-disabled'), 'false');
    assert.equal(downBtn.getAttribute('aria-disabled'), 'false');

    // 2. Thumb drag: pointermove previews under cursor, pointerup holds preview until fetch resolves (or reverts on error).
    track.fire('pointerdown', { button: 0, target: thumb, clientY: 10, pointerId: 1 });
    track.fire('pointermove', { clientY: 100, pointerId: 1 });
    const draggedOffset = thumb.styles.get('--ui-ag-records-thumb-offset');
    assert.notEqual(draggedOffset, '0px');
    track.fire('pointerup', { clientY: 100, pointerId: 1 });
    assert.equal(thumb.styles.get('--ui-ag-records-thumb-offset'), draggedOffset, 'released drag holds preview instead of snapping back first');

    await new Promise((r) => setTimeout(r, 80));
    assert.equal(fetchCalls.length, 2);
    // Simulate failed fetch: thumb reverts to rendered state.offset (6)
    resolveFetch({ ok: false });
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(track.getAttribute('aria-valuenow'), '6');
    ctl.destroy();
});

test('new grid modules stay pure DOM (no innerHTML) and under the 800-line module cap', () => {
    for (const file of ['adasi-ag-records.js', 'adasi-ag-toolbar.js', 'adasi-ag-grid.js', 'adasi-ag-interactions.js', 'adasi-ag-transport.js']) {
        const src = fs.readFileSync(new URL(`../../resources/js/grid/${file}`, import.meta.url), 'utf8');
        assert.doesNotMatch(src, /\.innerHTML\s*=|insertAdjacentHTML\(|outerHTML\s*=|document\.write\(/, file);
        assert.ok(src.split('\n').length < 800, `${file} must stay under 800 lines`);
    }
});
