import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

import { bindHorizontalSplitter, clampWorkbenchRatio, workbenchTopRatioValue } from '../../resources/js/workbench-360.js';

function createSplitterHarness(storedRatio = null, dataset = {}) {
    const store = new Map();
    if (storedRatio !== null) {
        store.set(`adasi.workbench360.${dataset.workbenchId || 'test-wb'}.ratio`, String(storedRatio));
    }

    const attrs = new Map();
    const splitterListeners = {};
    const windowListeners = {};
    const styleProps = new Map();
    const classes = new Set();

    const splitterEl = {
        classList: {
            add: (name) => classes.add(name),
            remove: (name) => classes.delete(name),
            contains: (name) => classes.has(name),
        },
        setAttribute: (name, value) => attrs.set(name, String(value)),
        getAttribute: (name) => attrs.get(name) ?? null,
        addEventListener: (type, fn) => { (splitterListeners[type] ??= []).push(fn); },
        removeEventListener: () => {},
        hasPointerCapture: () => false,
        setPointerCapture: () => {},
    };
    const topEl = {
        dataset: {},
        attrs: new Map(),
        setAttribute: (name, value) => topEl.attrs.set(name, String(value)),
        getAttribute: (name) => topEl.attrs.get(name) ?? null,
        removeAttribute: (name) => topEl.attrs.delete(name),
        getBoundingClientRect: () => ({ height: topEl.mockHeight ?? 280 }),
        get scrollHeight() {
            return topEl.dataset.paneCollapsed === 'true' ? 396 : 420;
        },
    };
    const liveEl = { textContent: '' };
    const workbenchEl = {
        dataset: { workbenchId: 'test-wb', defaultRatio: '32', minRatio: '15', maxRatio: '70', ...dataset },
        style: {
            setProperty: (k, v) => styleProps.set(k, v),
            removeProperty: (k) => styleProps.delete(k),
        },
        querySelector: (sel) => {
            if (sel === '[data-workbench-splitter]') return splitterEl;
            if (sel === '[data-workbench-top]') return topEl;
            if (sel === '[data-workbench-live]') return liveEl;
            return null;
        },
    };

    const prevWindow = globalThis.window;
    const prevDocument = globalThis.document;
    globalThis.window = {
        innerWidth: 1280,
        innerHeight: 720,
        localStorage: {
            getItem: (k) => (store.has(k) ? store.get(k) : null),
            setItem: (k, v) => store.set(k, String(v)),
            removeItem: (k) => store.delete(k),
        },
        addEventListener: (type, fn) => { (windowListeners[type] ??= []).push(fn); },
        removeEventListener: () => {},
        requestAnimationFrame: (fn) => { fn(); return 1; },
        cancelAnimationFrame: () => {},
    };
    globalThis.document = {
        dispatchEvent: () => true,
    };
    globalThis.CustomEvent ??= class CustomEvent {
        constructor(type, init = {}) {
            this.type = type;
            this.detail = init.detail;
        }
    };

    const cleanup = () => {
        globalThis.window = prevWindow;
        globalThis.document = prevDocument;
    };

    return { workbenchEl, splitterEl, topEl, splitterListeners, windowListeners, store, styleProps, cleanup };
}

test('the top pane ratio is a viewport-height share, written in vh', async () => {
    assert.equal(workbenchTopRatioValue(46), '46vh');
    // The CSS fallback uses the same unit, so booting the workbench never changes the meaning.
    const css = await readFile(new URL('../../resources/css/flush/workbench.css', import.meta.url), 'utf8');
    assert.match(css, /var\(--ui-workbench-top-ratio, 38vh\)/);
});

test('ratios are clamped into the configured range', () => {
    assert.equal(clampWorkbenchRatio(90, 20, 65, 38), 65);
    assert.equal(clampWorkbenchRatio('x', 20, 65, 38), 38);
});

test('splitter marks data-workbench-user-sized only after explicit resize and clears it on reset', () => {
    const h = createSplitterHarness();
    try {
        bindHorizontalSplitter(h.workbenchEl);
        assert.equal(h.workbenchEl.dataset.workbenchUserSized, undefined, 'initial natural fit must not set user-sized');

        h.splitterListeners.keydown.forEach((fn) => fn({ key: 'ArrowUp', shiftKey: false, preventDefault() {} }));
        assert.equal(h.workbenchEl.dataset.workbenchUserSized, 'true');
        assert.equal(h.store.get('adasi.workbench360.test-wb.ratio'), '27');

        h.splitterListeners.dblclick.forEach((fn) => fn());
        assert.equal(h.workbenchEl.dataset.workbenchUserSized, undefined, 'double-click reset returns to natural auto-fit');
        assert.equal(h.store.has('adasi.workbench360.test-wb.ratio'), false);

        h.splitterListeners.keydown.forEach((fn) => fn({ key: 'ArrowDown', shiftKey: true, preventDefault() {} }));
        assert.equal(h.workbenchEl.dataset.workbenchUserSized, 'true');

        h.splitterListeners.keydown.forEach((fn) => fn({ key: 'Enter', shiftKey: false, preventDefault() {} }));
        assert.equal(h.workbenchEl.dataset.workbenchUserSized, undefined, 'Enter reset clears stored size and user-sized flag');
        assert.equal(h.store.has('adasi.workbench360.test-wb.ratio'), false);
    } finally {
        h.cleanup();
    }
});

test('pre-stored splitter ratio restores data-workbench-user-sized on boot', () => {
    const h = createSplitterHarness('45');
    try {
        bindHorizontalSplitter(h.workbenchEl);
        assert.equal(h.workbenchEl.dataset.workbenchUserSized, 'true');
        assert.equal(h.splitterEl.getAttribute('aria-valuenow'), '45');
    } finally {
        h.cleanup();
    }
});

test('full 0..100 drag collapses top pane to 0px, refreshes scrollHeight on uncollapse, and ignores/clears extremes', () => {
    const h = createSplitterHarness('0', { minRatio: '0', maxRatio: '100', defaultRatio: '38' });
    h.splitterEl.dataset = {};
    try {
        bindHorizontalSplitter(h.workbenchEl);
        assert.equal(h.splitterEl.getAttribute('aria-valuemin'), '0');
        assert.equal(h.splitterEl.getAttribute('aria-valuemax'), '100');
        assert.equal(h.splitterEl.getAttribute('aria-valuenow'), '38', 'stored 0 extreme is ignored on boot');
        assert.equal(h.workbenchEl.dataset.workbenchUserSized, undefined);

        // Drag from 280px up past 0 -> collapses cleanly to 0px + inert + removes storage.
        h.splitterListeners.pointerdown.forEach((fn) => fn({ button: 0, pointerId: 1, clientY: 400, preventDefault() {} }));
        h.windowListeners.pointermove ??= [];
        h.splitterListeners.pointermove.forEach((fn) => fn({ clientY: 50 }));
        h.windowListeners.pointerup.forEach((fn) => fn({ pointerId: 1 }));
        assert.equal(h.splitterEl.getAttribute('aria-valuenow'), '0');
        assert.equal(h.styleProps.get('--ui-workbench-top-max'), '0px');
        assert.equal(h.topEl.dataset.paneCollapsed, 'true');
        assert.equal(h.topEl.getAttribute('inert'), '');
        assert.equal(h.splitterEl.dataset.paneEdge, 'start');
        assert.equal(h.store.has('adasi.workbench360.test-wb.ratio'), false);

        // Drag open from collapsed 0px up to uncollapsed scrollHeight (420px after padding restores).
        h.topEl.mockHeight = 0;
        h.splitterListeners.pointerdown.forEach((fn) => fn({ button: 0, pointerId: 2, clientY: 100, preventDefault() {} }));
        h.splitterListeners.pointermove.forEach((fn) => fn({ clientY: 600 }));
        h.windowListeners.pointerup.forEach((fn) => fn({ pointerId: 2 }));
        assert.equal(h.topEl.dataset.paneCollapsed, undefined);
        assert.equal(h.topEl.getAttribute('inert'), null);
        assert.equal(h.splitterEl.dataset.paneEdge, undefined);
        assert.equal(h.styleProps.get('--ui-workbench-top-max'), '420px');
        assert.equal(h.store.get('adasi.workbench360.test-wb.ratio'), '58');

        // Pressing End sets 100 without collapsing top pane and clears storage.
        h.splitterListeners.keydown.forEach((fn) => fn({ key: 'End', shiftKey: false, preventDefault() {} }));
        assert.equal(h.splitterEl.getAttribute('aria-valuenow'), '100');
        assert.equal(h.topEl.dataset.paneCollapsed, undefined);
        assert.equal(h.store.has('adasi.workbench360.test-wb.ratio'), false);

        // Mobile breakpoint clears collapsed/inert/edge attributes.
        h.splitterListeners.keydown.forEach((fn) => fn({ key: 'Home', shiftKey: false, preventDefault() {} }));
        assert.equal(h.topEl.dataset.paneCollapsed, 'true');
        globalThis.window.innerWidth = 640;
        h.windowListeners.resize.forEach((fn) => fn());
        assert.equal(h.topEl.dataset.paneCollapsed, undefined);
        assert.equal(h.topEl.getAttribute('inert'), null);
        assert.equal(h.splitterEl.dataset.paneEdge, undefined);
    } finally {
        h.cleanup();
    }
});
