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
        getBoundingClientRect: () => ({ height: 280 }),
        scrollHeight: 420,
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

    return { workbenchEl, splitterEl, splitterListeners, store, styleProps, cleanup };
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
