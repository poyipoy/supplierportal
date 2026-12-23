import test from 'node:test';
import assert from 'node:assert/strict';

import { bindPrSplitter } from '../../resources/js/pr-infor-form.js';
import { adminMenuAccess } from '../../resources/js/pages/admin-menu-access.js';

function createPrSplitterHarness(storedRatio = null) {
    const store = new Map();
    if (storedRatio !== null) {
        store.set('adasi.pr.form.split', String(storedRatio));
    }

    const splitterAttrs = new Map();
    const headerAttrs = new Map();
    const splitterListeners = {};
    const windowListeners = {};
    const styleProps = new Map();
    const classes = new Set();

    const splitterEl = {
        dataset: {},
        classList: {
            add: (name) => classes.add(name),
            remove: (name) => classes.delete(name),
            contains: (name) => classes.has(name),
        },
        setAttribute: (name, value) => splitterAttrs.set(name, String(value)),
        getAttribute: (name) => splitterAttrs.get(name) ?? null,
        addEventListener: (type, fn) => { (splitterListeners[type] ??= []).push(fn); },
        removeEventListener: () => {},
        hasPointerCapture: () => false,
        setPointerCapture: () => {},
    };
    const headerPane = {
        hidden: false,
        mockHeight: 274,
        dataset: {},
        setAttribute: (name, value) => headerAttrs.set(name, String(value)),
        getAttribute: (name) => headerAttrs.get(name) ?? null,
        removeAttribute: (name) => headerAttrs.delete(name),
        getBoundingClientRect: () => ({ height: headerPane.mockHeight }),
        get scrollHeight() {
            return headerPane.dataset.paneCollapsed === 'true' ? 330 : 366;
        },
    };
    const liveEl = { textContent: '' };
    const shellEl = {
        dataset: {},
        style: {
            setProperty: (k, v) => styleProps.set(k, v),
            removeProperty: (k) => styleProps.delete(k),
        },
        querySelector: (sel) => {
            if (sel === '[data-pr-splitter]') return splitterEl;
            if (sel === '[data-pr-header-pane]') return headerPane;
            if (sel === '[data-pr-splitter-live]') return liveEl;
            return null;
        },
    };

    const prevWindow = globalThis.window;
    const prevDocument = globalThis.document;
    globalThis.window = {
        innerWidth: 1280,
        innerHeight: 760,
        localStorage: {
            getItem: (k) => (store.has(k) ? store.get(k) : null),
            setItem: (k, v) => store.set(k, String(v)),
            removeItem: (k) => store.delete(k),
        },
        addEventListener: (type, fn) => { (windowListeners[type] ??= []).push(fn); },
        removeEventListener: (type, fn) => {
            if (windowListeners[type]) {
                windowListeners[type] = windowListeners[type].filter((item) => item !== fn);
            }
        },
        requestAnimationFrame: (fn) => { fn(); return 1; },
    };
    globalThis.document = {
        getElementById: () => null,
        querySelector: () => null,
    };

    return {
        shellEl,
        splitterEl,
        headerPane,
        splitterListeners,
        windowListeners,
        styleProps,
        store,
        cleanup: () => {
            globalThis.window = prevWindow;
            globalThis.document = prevDocument;
        },
    };
}

function createMenuAccessHarness({ storedWidth = null, viewportWidth = 1280, splitWidth = 1200, splitterWidth = 10 } = {}) {
    const store = new Map();
    if (storedWidth !== null) {
        store.set('adasi.menuAccess.leftWidth', String(storedWidth));
    }

    const windowListeners = {};
    const prevWindow = globalThis.window;
    const prevDocument = globalThis.document;

    globalThis.window = {
        innerWidth: viewportWidth,
        localStorage: {
            getItem: (k) => (store.has(k) ? store.get(k) : null),
            setItem: (k, v) => store.set(k, String(v)),
            removeItem: (k) => store.delete(k),
        },
        addEventListener: (type, fn) => { (windowListeners[type] ??= []).push(fn); },
        removeEventListener: (type, fn) => {
            if (windowListeners[type]) {
                windowListeners[type] = windowListeners[type].filter((item) => item !== fn);
            }
        },
        requestAnimationFrame: (fn) => { fn(); return 1; },
    };
    globalThis.document = {
        getElementById: () => ({ textContent: '{}' }),
    };

    const component = adminMenuAccess();
    const splitterEl = {
        getBoundingClientRect: () => ({ width: splitterWidth }),
        addEventListener: () => {},
        removeEventListener: () => {},
        hasPointerCapture: () => false,
        setPointerCapture: () => {},
    };
    const splitContainer = {
        getBoundingClientRect: () => ({ width: splitWidth, left: 40 }),
        querySelector: () => splitterEl,
    };
    component.$refs = { splitContainer, splitterEl };
    component.$nextTick = (fn) => fn();

    return {
        component,
        windowListeners,
        store,
        cleanup: () => {
            component.destroy();
            globalThis.window = prevWindow;
            globalThis.document = prevDocument;
        },
    };
}

test('PR form splitter supports 0..100 resize, collapses header pane to 0px with inert, and clears stored extremes', () => {
    const h = createPrSplitterHarness('0');
    try {
        const ctrl = bindPrSplitter(h.shellEl);
        assert.equal(h.splitterEl.getAttribute('aria-valuemin'), '0');
        assert.equal(h.splitterEl.getAttribute('aria-valuemax'), '100');
        assert.equal(h.splitterEl.getAttribute('aria-valuenow'), '36', 'pre-stored 0 extreme falls back to default 36%');

        // Drag all the way up past 0px -> collapses to 0px, removes storage, marks inert + edge.
        h.splitterListeners.pointerdown.forEach((fn) => fn({ button: 0, pointerId: 1, clientY: 360, preventDefault() {} }));
        h.splitterListeners.pointermove.forEach((fn) => fn({ clientY: 20 }));
        h.windowListeners.pointerup.forEach((fn) => fn({ pointerId: 1 }));
        assert.equal(h.splitterEl.getAttribute('aria-valuenow'), '0');
        assert.equal(h.styleProps.get('--ui-pr-header-max'), '0px');
        assert.equal(h.headerPane.dataset.paneCollapsed, 'true');
        assert.equal(h.headerPane.getAttribute('inert'), '');
        assert.equal(h.splitterEl.dataset.paneEdge, 'start');
        assert.equal(ctrl.isCollapsed(), true);
        assert.equal(h.store.has('adasi.pr.form.split'), false);

        // Drag back down from 0px -> clears inert/collapsed and expands up to natural scrollHeight (366px).
        h.headerPane.mockHeight = 0;
        h.splitterListeners.pointerdown.forEach((fn) => fn({ button: 0, pointerId: 2, clientY: 80, preventDefault() {} }));
        h.splitterListeners.pointermove.forEach((fn) => fn({ clientY: 700 }));
        h.windowListeners.pointerup.forEach((fn) => fn({ pointerId: 2 }));
        assert.equal(h.headerPane.dataset.paneCollapsed, undefined);
        assert.equal(h.headerPane.getAttribute('inert'), null);
        assert.equal(h.splitterEl.dataset.paneEdge, undefined);
        assert.equal(h.styleProps.get('--ui-pr-header-max'), '366px');
        assert.equal(h.store.get('adasi.pr.form.split'), '48');

        // Mobile breakpoint uncollapses cleanly without mutating stored ratio.
        h.splitterListeners.keydown.forEach((fn) => fn({ key: 'Home', shiftKey: false, preventDefault() {} }));
        assert.equal(h.headerPane.dataset.paneCollapsed, 'true');
        globalThis.window.innerWidth = 640;
        h.windowListeners.resize.forEach((fn) => fn());
        assert.equal(h.headerPane.dataset.paneCollapsed, undefined);
        assert.equal(h.headerPane.getAttribute('inert'), null);
        assert.equal(h.splitterEl.dataset.paneEdge, undefined);

        ctrl.destroy();
    } finally {
        h.cleanup();
    }
});

test('Admin Menu Access splitter resizes from 0px to full container width, skips persistence on extremes, and restores on mobile', () => {
    const h = createMenuAccessHarness({ storedWidth: '0', viewportWidth: 1280, splitWidth: 1200, splitterWidth: 10 });
    try {
        h.component.init();
        assert.equal(h.component.maxLeftWidth, 1190);
        assert.equal(h.component.leftWidth, 320, 'stored 0 extreme is ignored on init');

        // Pointer drag to left edge (0px) only persists on pointerup, and clears extreme 0.
        h.component.startSplitterDrag({ button: 0, pointerId: 1, clientX: 360, preventDefault() {} });
        h.windowListeners.pointermove.forEach((fn) => fn({ clientX: 180 }));
        assert.equal(h.component.leftWidth, 140);
        assert.equal(h.store.get('adasi.menuAccess.leftWidth'), '0', 'pointermove must not write intermediate width to localStorage');

        h.windowListeners.pointermove.forEach((fn) => fn({ clientX: -100 }));
        h.windowListeners.pointerup.forEach((fn) => fn({}));
        assert.equal(h.component.leftWidth, 0);
        assert.equal(h.component.isLeftCollapsed, true);
        assert.equal(h.component.isRightCollapsed, false);
        assert.equal(h.component.splitterEdge, 'start');
        assert.equal(h.store.has('adasi.menuAccess.leftWidth'), false, '0px extreme must not stay persisted');

        // Keyboard End collapses right pane cleanly (leftWidth === maxLeftWidth = 1190).
        h.component.handleSplitterKeydown({ key: 'End', shiftKey: false, preventDefault() {} });
        assert.equal(h.component.leftWidth, 1190);
        assert.equal(h.component.isLeftCollapsed, false);
        assert.equal(h.component.isRightCollapsed, true);
        assert.equal(h.component.splitterEdge, 'end');
        assert.equal(h.store.has('adasi.menuAccess.leftWidth'), false, 'maxLeftWidth extreme must not stay persisted');

        // Intermediate width persists cleanly and clears collapsed edge flags.
        h.component.handleSplitterKeydown({ key: 'ArrowLeft', shiftKey: true, preventDefault() {} });
        assert.equal(h.component.leftWidth, 1150);
        assert.equal(h.component.isRightCollapsed, false);
        assert.equal(h.component.splitterEdge, null);
        assert.equal(h.store.get('adasi.menuAccess.leftWidth'), '1150');

        // Viewport shrink below 1024px clears collapsed state and edge indicator.
        h.component.handleSplitterKeydown({ key: 'Home', shiftKey: false, preventDefault() {} });
        assert.equal(h.component.isLeftCollapsed, true);
        globalThis.window.innerWidth = 768;
        h.windowListeners.resize.forEach((fn) => fn());
        assert.equal(h.component.isDesktopSplit, false);
        assert.equal(h.component.isLeftCollapsed, false);
        assert.equal(h.component.isRightCollapsed, false);
        assert.equal(h.component.splitterEdge, null);
    } finally {
        h.cleanup();
    }
});
