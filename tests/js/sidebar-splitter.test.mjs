import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    bindMmtSplitter,
    bindSidebarSplitter,
    clampMmtSplitRatio,
    clampSidebarWidth,
    COLLAPSED_SIDEBAR_WIDTH,
    COLLAPSE_SNAP_THRESHOLD,
    DEFAULT_SIDEBAR_WIDTH,
    MIN_EXPANDED_SIDEBAR_WIDTH,
    MMT_DEFAULT_SPLIT_RATIO,
    MMT_HORIZONTAL_MIN_VIEWPORT,
    MMT_MAX_SPLIT_RATIO,
    MMT_MIN_SPLIT_RATIO,
    mmtRatioForVerticalHeightDvh,
    mmtAutoScrollStep,
    findMmtScrollContainer,
    mmtVerticalHeightDvh,
    resolveMmtOrientation,
    resolveSidebarResizeTarget,
    syncSplitterGripX,
    syncSplitterGripY,
} from '../../resources/js/splitter.js';

function createMockElement(rect = { top: 0, height: 600, width: 256 }) {
    const listeners = new Map();
    const attrs = new Map();
    const styles = new Map();
    const classes = new Set();
    const dataset = {};
    let pointerCaptured = null;

    return {
        dataset,
        textContent: '',
        classList: {
            add: (name) => classes.add(name),
            remove: (name) => classes.delete(name),
            contains: (name) => classes.has(name),
        },
        style: {
            setProperty: (name, value) => styles.set(name, value),
            removeProperty: (name) => styles.delete(name),
            getPropertyValue: (name) => styles.get(name) ?? '',
        },
        setAttribute: (name, value) => attrs.set(name, String(value)),
        getAttribute: (name) => attrs.get(name) ?? null,
        removeAttribute: (name) => attrs.delete(name),
        matches: (selector) => Boolean(rect.matches?.(selector)),
        getBoundingClientRect: () => rect,
        setPointerCapture: (id) => { pointerCaptured = id; },
        hasPointerCapture: (id) => pointerCaptured === id,
        releasePointerCapture: (id) => { if (pointerCaptured === id) pointerCaptured = null; },
        addEventListener: (type, handler) => {
            if (!listeners.has(type)) listeners.set(type, []);
            listeners.get(type).push(handler);
        },
        removeEventListener: (type, handler) => {
            const list = listeners.get(type) || [];
            listeners.set(type, list.filter((fn) => fn !== handler));
        },
        dispatch: (type, event = {}) => {
            const payload = {
                preventDefault() {},
                ...event,
            };
            for (const fn of listeners.get(type) || []) {
                fn(payload);
            }
        },
    };
}

test('clampSidebarWidth and resolveSidebarResizeTarget span 64px collapsed rail up to 100% viewport width', () => {
    assert.equal(clampSidebarWidth(50, 1440), MIN_EXPANDED_SIDEBAR_WIDTH);
    assert.equal(clampSidebarWidth(1440, 1440), 1440);
    assert.equal(clampSidebarWidth(1920, 1366), 1366);
    assert.equal(clampSidebarWidth(Number.NaN, 1440), DEFAULT_SIDEBAR_WIDTH);

    assert.deepEqual(resolveSidebarResizeTarget(0, 1440), { collapsed: true, width: COLLAPSED_SIDEBAR_WIDTH });
    assert.deepEqual(resolveSidebarResizeTarget(COLLAPSE_SNAP_THRESHOLD, 1440), { collapsed: true, width: COLLAPSED_SIDEBAR_WIDTH });
    assert.deepEqual(resolveSidebarResizeTarget(81, 1440), { collapsed: false, width: 81 });
    assert.deepEqual(resolveSidebarResizeTarget(1600, 1440), { collapsed: false, width: 1440 });
});

test('syncSplitterGripY clamps vertical pill position inside splitter bounds', () => {
    const splitter = createMockElement({ top: 100, height: 400 });
    syncSplitterGripY(splitter, 105);
    assert.equal(splitter.style.getPropertyValue('--splitter-grip-y'), '22px');

    syncSplitterGripY(splitter, 495);
    assert.equal(splitter.style.getPropertyValue('--splitter-grip-y'), '378px');

    syncSplitterGripY(splitter, 250);
    assert.equal(splitter.style.getPropertyValue('--splitter-grip-y'), '150px');
});

test('bindSidebarSplitter supports full-screen expansion, 64px collapse snap, re-expansion, and width preservation', () => {
    const sidebarRect = { top: 0, height: 800, width: DEFAULT_SIDEBAR_WIDTH };
    const splitterEl = createMockElement({ top: 0, height: 800, width: 16 });
    const sidebarEl = createMockElement(sidebarRect);
    const rootEl = createMockElement();
    const liveRegionEl = createMockElement();
    const windowListeners = new Map();
    const windowRef = {
        innerWidth: 1440,
        requestAnimationFrame: (cb) => cb(),
        addEventListener: (type, fn) => windowListeners.set(type, fn),
        removeEventListener: (type) => windowListeners.delete(type),
    };

    let storedWidth = null;
    let collapsed = false;
    let isDesktop = true;
    let dragStartCalls = 0;

    const controller = bindSidebarSplitter({
        splitterEl,
        sidebarEl,
        rootEl,
        windowRef,
        getCollapsed: () => collapsed,
        setCollapsed: (next) => { collapsed = Boolean(next); },
        getIsDesktop: () => isDesktop,
        onDragStart: () => { dragStartCalls++; },
        readStoredWidth: () => storedWidth,
        writeStoredWidth: (next) => { storedWidth = next; },
        formatValueText: (width) => `${width} px`,
        formatAnnouncement: (width) => `Width ${width} px`,
        resetAnnouncement: 'Reset 256 px',
        collapsedAnnouncement: 'Collapsed 64 px',
        liveRegionEl,
    });

    assert.equal(splitterEl.getAttribute('aria-valuemin'), '64');
    assert.equal(splitterEl.getAttribute('aria-valuemax'), '1440');
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '256');

    // Drag all the way right to cover 100% of viewport (1440px)
    splitterEl.dispatch('pointerdown', { button: 0, pointerId: 7, clientX: 256, clientY: 300 });
    assert.equal(dragStartCalls, 1);
    assert.equal(rootEl.dataset.sidebarResizing, 'true');

    splitterEl.dispatch('pointermove', { pointerId: 7, clientX: 1600, clientY: 340 });
    assert.equal(rootEl.style.getPropertyValue('--sidebar-width'), '1440px');
    assert.equal(splitterEl.dataset.sidebarEdge, 'right');
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '1440');

    splitterEl.dispatch('pointerup', { pointerId: 7, clientX: 1600, clientY: 340 });
    assert.equal(rootEl.dataset.sidebarResizing, undefined);
    assert.equal(storedWidth, 1440);
    assert.equal(collapsed, false);

    // Narrow drag (< 180px) marks data-sidebar-narrow
    sidebarRect.width = 400;
    storedWidth = 400;
    controller.sync();
    splitterEl.dispatch('pointerdown', { button: 0, pointerId: 8, clientX: 400, clientY: 300 });
    splitterEl.dispatch('pointermove', { pointerId: 8, clientX: 140, clientY: 300 });
    assert.equal(rootEl.dataset.sidebarNarrow, 'true');
    assert.equal(splitterEl.dataset.sidebarEdge, undefined);

    // Dragging further left (<= 80px) snaps to 64px collapsed while preserving prior expanded width (400px)
    splitterEl.dispatch('pointermove', { pointerId: 8, clientX: 70, clientY: 300 });
    assert.equal(collapsed, true);
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '64');
    assert.equal(rootEl.dataset.sidebarNarrow, undefined);
    splitterEl.dispatch('pointerup', { pointerId: 8, clientX: 70, clientY: 300 });
    assert.equal(collapsed, true);
    assert.equal(storedWidth, 400);
    assert.equal(rootEl.style.getPropertyValue('--sidebar-width'), '400px');

    // Dragging right from collapsed 64px rail re-expands smoothly
    splitterEl.dispatch('pointerdown', { button: 0, pointerId: 9, clientX: 64, clientY: 200 });
    splitterEl.dispatch('pointermove', { pointerId: 9, clientX: 300, clientY: 200 });
    assert.equal(collapsed, false);
    assert.equal(rootEl.style.getPropertyValue('--sidebar-width'), '300px');
    splitterEl.dispatch('pointerup', { pointerId: 9, clientX: 300, clientY: 200 });
    assert.equal(storedWidth, 300);

    // Keyboard Home collapses to 64px without erasing storedWidth, ArrowRight jumps out of snap threshold
    splitterEl.dispatch('keydown', { key: 'Home' });
    assert.equal(collapsed, true);
    assert.equal(storedWidth, 300);
    assert.equal(liveRegionEl.textContent, 'Collapsed 64 px');

    splitterEl.dispatch('keydown', { key: 'ArrowRight', shiftKey: false });
    assert.equal(collapsed, false);
    assert.equal(storedWidth, 96);
    assert.equal(liveRegionEl.textContent, 'Width 96 px');

    // Keyboard End expands to 100% viewport width
    splitterEl.dispatch('keydown', { key: 'End' });
    assert.equal(storedWidth, 1440);
    assert.equal(splitterEl.dataset.sidebarEdge, 'right');

    // Double-click and Enter reset to 256px
    splitterEl.dispatch('dblclick');
    assert.equal(storedWidth, null);
    assert.equal(rootEl.style.getPropertyValue('--sidebar-width'), '');
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '256');
    assert.equal(splitterEl.dataset.sidebarEdge, undefined);
    assert.equal(liveRegionEl.textContent, 'Reset 256 px');

    splitterEl.dispatch('keydown', { key: 'ArrowRight', shiftKey: true });
    assert.equal(storedWidth, 288);
    splitterEl.dispatch('keydown', { key: 'Enter' });
    assert.equal(storedWidth, null);

    // Mobile disables splitter interactions
    isDesktop = false;
    controller.sync();
    splitterEl.dispatch('pointerdown', { button: 0, pointerId: 10, clientX: 256, clientY: 200 });
    assert.equal(rootEl.dataset.sidebarResizing, undefined);

    // Embed guard never mutates --sidebar-width on rootEl
    isDesktop = true;
    rootEl.dataset.workspaceEmbed = 'true';
    storedWidth = 340;
    controller.sync();
    assert.equal(rootEl.style.getPropertyValue('--sidebar-width'), '');

    controller.destroy();
    assert.equal(windowListeners.has('resize'), false);
    assert.equal(windowListeners.has('pointerup'), false);
    assert.equal(windowListeners.has('pointercancel'), false);
    assert.equal(windowListeners.has('blur'), false);
});

test('bindSidebarSplitter releases drag cleanly on window blur/pointerup and CSS shields iframes without disabling iframe pointer-events', () => {
    const splitterEl = createMockElement({ top: 0, height: 800, width: 16 });
    const sidebarEl = createMockElement({ top: 0, height: 800, width: DEFAULT_SIDEBAR_WIDTH });
    const rootEl = createMockElement();
    const windowListeners = new Map();
    const windowRef = {
        innerWidth: 1440,
        requestAnimationFrame: (cb) => cb(),
        addEventListener: (type, fn) => windowListeners.set(type, fn),
        removeEventListener: (type) => windowListeners.delete(type),
    };
    let storedWidth = null;
    const controller = bindSidebarSplitter({
        splitterEl,
        sidebarEl,
        rootEl,
        windowRef,
        readStoredWidth: () => storedWidth,
        writeStoredWidth: (next) => { storedWidth = next; },
    });

    splitterEl.dispatch('pointerdown', { button: 0, pointerId: 12, clientX: 256, clientY: 300 });
    assert.equal(rootEl.dataset.sidebarResizing, 'true');
    assert.equal(windowListeners.has('blur'), true);
    assert.equal(windowListeners.has('pointerup'), true);
    splitterEl.dispatch('pointermove', { pointerId: 12, clientX: 340, clientY: 300 });

    // Window blur ends drag even if splitterEl misses pointerup
    windowListeners.get('blur')();
    assert.equal(rootEl.dataset.sidebarResizing, undefined);
    assert.equal(splitterEl.classList.contains('is-dragging'), false);
    assert.equal(windowListeners.has('blur'), false);
    assert.equal(storedWidth, 340);

    // Window pointerup fallback also terminates drag cleanly
    splitterEl.dispatch('pointerdown', { button: 0, pointerId: 13, clientX: 340, clientY: 300 });
    assert.equal(rootEl.dataset.sidebarResizing, 'true');
    windowListeners.get('pointerup')({ pointerId: 13 });
    assert.equal(rootEl.dataset.sidebarResizing, undefined);
    assert.equal(windowListeners.has('pointerup'), false);

    controller.destroy();

    const appCss = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    assert.match(appCss, /html\[data-sidebar-resizing="true"\]\s+\.workspace-stage__frames::after\s*\{/);
    assert.equal(
        /html\[data-sidebar-resizing="true"\]\s+iframe\s*\{[^}]*pointer-events\s*:\s*none/i.test(appCss),
        false,
        'Never toggle pointer-events: none directly on iframe during sidebar resize (breaks Chromium wheel scrolling until clicked)',
    );

    const wsCss = readFileSync(new URL('../../resources/css/workspace-shell.css', import.meta.url), 'utf8');
    const numberJs = readFileSync(new URL('../../resources/js/number-input-helper.js', import.meta.url), 'utf8');
    assert.match(appCss, /@container topbar \(max-width: 36rem\)/);
    assert.match(appCss, /@container filter-bar \(min-width: 36rem\)/);
    assert.match(appCss, /@container export-designer \(min-width: 46rem\)/);
    assert.match(appCss, /\.ui-export-designer-modal\s+\[data-advanced-export-form\]\s*\{[^}]*container-name:\s*export-designer;\s*container-type:\s*inline-size;/);
    assert.doesNotMatch(appCss, /\.ui-export-designer-modal\s+\.modal-body\s*\{[^}]*container-name:\s*export-designer/);
    assert.match(appCss, /@container notif-panel \(max-width: 30rem\)/);
    assert.match(appCss, /\[data-ui-dropdown-menu\]\[popover\]\s*\{[^}]*min-width:\s*min\(11rem,\s*calc\(100vw\s*-\s*1rem\)\)/s);
    assert.match(wsCss, /@container sessionbar \(max-width: 24rem\)/);
    assert.match(wsCss, /\.workspace-session-menu\s*\{[^}]*min-width:\s*min\(13rem,\s*calc\(100vw\s*-\s*1rem\)\)/s);
    assert.match(numberJs, /Math\.max\(minLeft,\s*vw\s*-\s*badgeWidth\s*-\s*VIEWPORT_PADDING\)/);
});

test('vertical MMT master height keeps the default and grows 50% taller at the maximum', () => {
    assert.ok(Math.abs(mmtVerticalHeightDvh(55) - 42.9) < 1e-9, 'default height unchanged (55 x 0.78dvh)');
    assert.ok(Math.abs(mmtVerticalHeightDvh(30) - 23.4) < 1e-9, 'below the default the slope is unchanged');
    assert.ok(Math.abs(mmtVerticalHeightDvh(95) / (95 * 0.78) - 1.5) < 0.001, 'maximum is 50% taller than the linear mapping');
    for (const r of [5, 30, 55, 70, 95]) {
        assert.ok(Math.abs(mmtRatioForVerticalHeightDvh(mmtVerticalHeightDvh(r)) - r) < 1e-9, `inverse round-trips ${r}`);
    }
    const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    assert.match(css, /--ui-ag-grid-height: max\(8rem, calc\(var\(--mmt-split-ratio, 55\) \* 0\.78dvh \+ max\(0, var\(--mmt-split-ratio, 55\) - 55\) \* 0\.925dvh\)\);/);
});

test('MMT edge auto-scroll speed ramps inside the edge zones and picks the nearest scrollable ancestor', () => {
    const view = { top: 0, bottom: 900 };
    assert.equal(mmtAutoScrollStep(450, view), 0, 'no scroll away from the edges');
    assert.equal(mmtAutoScrollStep(844, view), 0, 'zone starts 56px from the bottom');
    assert.ok(mmtAutoScrollStep(870, view) > 0 && mmtAutoScrollStep(870, view) < 24);
    assert.equal(mmtAutoScrollStep(900, view), 24);
    assert.equal(mmtAutoScrollStep(1400, view), 24, 'beyond the edge (pointer capture) stays at max speed');
    assert.ok(mmtAutoScrollStep(20, view) < 0, 'near the top scrolls up');
    assert.equal(mmtAutoScrollStep(-300, view), -24);
    assert.equal(mmtAutoScrollStep(Number.NaN, view), 0);

    const docScroller = { id: 'doc' };
    const body = { id: 'body' };
    const main = { overflowY: 'auto', scrollHeight: 3000, clientHeight: 800, parentElement: body };
    const wrapper = { overflowY: 'visible', scrollHeight: 3000, clientHeight: 3000, parentElement: main };
    const win = { document: { body, documentElement: {}, scrollingElement: docScroller }, getComputedStyle: (n) => ({ overflowY: n.overflowY }) };
    assert.equal(findMmtScrollContainer({ parentElement: wrapper }, win), main);
    main.overflowY = 'hidden';
    assert.equal(findMmtScrollContainer({ parentElement: wrapper }, win), docScroller, 'falls back to the document scroller');
});

test('vertical MMT drag auto-scrolls the page at the viewport edge and keeps the pane under the cursor', () => {
    const workspaceEl = createMockElement({ top: 0, height: 800, width: 1200 });
    const splitterEl = createMockElement({ top: 440, height: 16, width: 1200 });
    const scroller = { scrollTop: 0, clientHeight: 900, scrollHeight: 4000 };
    const frames = [];
    const cancelled = [];
    const windowRef = {
        innerWidth: 1200,
        innerHeight: 900,
        document: { scrollingElement: scroller },
        requestAnimationFrame: (cb) => { frames.push(cb); return frames.length; },
        cancelAnimationFrame: (id) => cancelled.push(id),
        addEventListener: () => {},
        removeEventListener: () => {},
    };
    const flush = () => { const cb = frames.shift(); cb?.(); return Boolean(cb); };
    const controller = bindMmtSplitter({ workspaceEl, splitterEl, windowRef, initialRatio: 55, initialOrientation: 'vertical' });
    frames.length = 0; // announcement/sync frames from binding

    splitterEl.dispatch('pointerdown', { button: 0, pointerId: 4, clientX: 400, clientY: 440 });
    splitterEl.dispatch('pointermove', { pointerId: 4, clientX: 400, clientY: 895 });
    const before = Number(splitterEl.getAttribute('aria-valuenow'));
    assert.equal(frames.length, 1, 'pointer in the bottom edge zone schedules auto-scroll');

    flush();
    assert.equal(scroller.scrollTop, 22, 'scrolls by the edge-depth speed');
    const after = Number(splitterEl.getAttribute('aria-valuenow'));
    assert.ok(after > before, 'page scroll grows the pane without moving the pointer');

    // Keeps scrolling while held at the edge, then stops once the pane reaches the 95% bound.
    let guard = 0;
    while (flush() && guard++ < 500) {}
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '95');
    assert.ok(guard < 500, 'loop terminates');
    const settledScroll = scroller.scrollTop;
    assert.ok(settledScroll > 22);

    // Moving away from the edge stops auto-scroll.
    splitterEl.dispatch('pointermove', { pointerId: 4, clientX: 400, clientY: 500 });
    while (flush()) {}
    assert.equal(scroller.scrollTop, settledScroll, 'no scroll away from the edges');
    assert.equal(frames.length, 0, 'the loop does not reschedule itself');

    // Pointer up while a frame is pending cancels it.
    splitterEl.dispatch('pointermove', { pointerId: 4, clientX: 400, clientY: 10 });
    assert.equal(frames.length, 1);
    splitterEl.dispatch('pointerup', { pointerId: 4, clientX: 400, clientY: 10 });
    assert.equal(cancelled.length, 1);
    assert.equal(workspaceEl.dataset.mmtResizing, undefined);
    controller.destroy();
});

test('clampMmtSplitRatio and resolveMmtOrientation enforce 5..95% bounds and >=1440px horizontal threshold', () => {
    assert.equal(MMT_MIN_SPLIT_RATIO, 5);
    assert.equal(MMT_MAX_SPLIT_RATIO, 95);
    assert.equal(clampMmtSplitRatio(1), MMT_MIN_SPLIT_RATIO);
    assert.equal(clampMmtSplitRatio(99), MMT_MAX_SPLIT_RATIO);
    assert.equal(clampMmtSplitRatio(20), 20, 'the old 20% floor is now inside the range');
    assert.equal(clampMmtSplitRatio(90), 90, 'the old 80% ceiling no longer caps the master pane');
    assert.equal(clampMmtSplitRatio(62.4), 62);
    assert.equal(clampMmtSplitRatio(Number.NaN), MMT_DEFAULT_SPLIT_RATIO);

    assert.equal(resolveMmtOrientation('horizontal', 1280), 'vertical');
    assert.equal(resolveMmtOrientation('horizontal', MMT_HORIZONTAL_MIN_VIEWPORT - 1), 'vertical');
    assert.equal(resolveMmtOrientation('horizontal', MMT_HORIZONTAL_MIN_VIEWPORT), 'horizontal');
    assert.equal(resolveMmtOrientation('vertical', 1920), 'vertical');
});

test('bindMmtSplitter supports vertical and horizontal resizing, keyboard shortcuts, and viewport fallback', () => {
    const workspaceEl = createMockElement({ top: 0, height: 800, width: 1600 });
    const splitterEl = createMockElement({ top: 440, height: 16, width: 1600 });
    const toggleBtnEl = createMockElement({ top: 0, height: 28, width: 120 });
    toggleBtnEl.hidden = false;
    toggleBtnEl.classList.toggle = (name, force) => {
        if (force) toggleBtnEl.classList.add(name);
        else toggleBtnEl.classList.remove(name);
    };
    const liveRegionEl = createMockElement();

    const windowListeners = new Map();
    const windowRef = {
        innerWidth: 1600,
        innerHeight: 900,
        requestAnimationFrame: (cb) => cb(),
        addEventListener: (type, fn) => windowListeners.set(type, fn),
        removeEventListener: (type) => windowListeners.delete(type),
    };

    const changes = [];
    const controller = bindMmtSplitter({
        workspaceEl,
        splitterEl,
        toggleBtnEl,
        liveRegionEl,
        windowRef,
        initialRatio: 55,
        initialOrientation: 'vertical',
        onChange: (next) => changes.push(next),
    });

    // Vertical stack => separator runs horizontally (aria-orientation="horizontal")
    assert.equal(workspaceEl.dataset.mmtOrientation, 'vertical');
    assert.equal(splitterEl.getAttribute('aria-orientation'), 'horizontal');
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '55');
    assert.equal(toggleBtnEl.hidden, false);

    // Keyboard ArrowDown / ArrowUp / Home / End / Enter in vertical mode
    splitterEl.dispatch('keydown', { key: 'ArrowDown' });
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '60');
    splitterEl.dispatch('keydown', { key: 'ArrowUp', shiftKey: true });
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '50');
    splitterEl.dispatch('keydown', { key: 'Home' });
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '5');
    assert.equal(splitterEl.getAttribute('aria-valuemin'), '5');
    splitterEl.dispatch('keydown', { key: 'End' });
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '95');
    assert.equal(splitterEl.getAttribute('aria-valuemax'), '95');
    splitterEl.dispatch('keydown', { key: 'Enter' });
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '55');

    // Vertical drag tracks the cursor against the 900px viewport (not the 800px workspace incl. the
    // detail pane). Above 55 one point = 0.78 + 0.925 = 1.705dvh = 15.345px: +153.45px => +10 points.
    splitterEl.dispatch('pointerdown', { button: 0, pointerId: 2, clientX: 400, clientY: 440 });
    splitterEl.dispatch('pointermove', { pointerId: 2, clientX: 400, clientY: 593.45 });
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '65');
    // Below the default the original 0.78dvh slope (7.02px per point) still applies: -70.2px => 45.
    splitterEl.dispatch('pointermove', { pointerId: 2, clientX: 400, clientY: 369.8 });
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '45');
    splitterEl.dispatch('pointermove', { pointerId: 2, clientX: 400, clientY: 2000 });
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '95');
    splitterEl.dispatch('pointerup', { pointerId: 2, clientX: 400, clientY: 900 });
    splitterEl.dispatch('keydown', { key: 'Enter' });
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '55');

    // Toggle to horizontal side-by-side at >= 1440px => separator runs vertically
    toggleBtnEl.dispatch('click');
    assert.equal(workspaceEl.dataset.mmtOrientation, 'horizontal');
    assert.equal(splitterEl.getAttribute('aria-orientation'), 'vertical');
    assert.equal(toggleBtnEl.getAttribute('aria-pressed'), 'true');

    // Keyboard ArrowLeft / ArrowRight work in horizontal mode
    splitterEl.dispatch('keydown', { key: 'ArrowRight' });
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '60');
    splitterEl.dispatch('keydown', { key: 'ArrowLeft', shiftKey: true });
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '50');

    // Pointer drag updates ratio and clears resizing flag on pointerup
    splitterEl.dispatch('pointerdown', { button: 0, pointerId: 3, clientX: 800, clientY: 200 });
    assert.equal(workspaceEl.dataset.mmtResizing, 'true');
    splitterEl.dispatch('pointermove', { pointerId: 3, clientX: 960, clientY: 200 });
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '60');
    splitterEl.dispatch('pointerup', { pointerId: 3, clientX: 960, clientY: 200 });
    assert.equal(workspaceEl.dataset.mmtResizing, undefined);

    // Viewport shrink < 1440px falls back to vertical while keeping preferred orientation
    windowRef.innerWidth = 1280;
    windowListeners.get('resize')();
    assert.equal(workspaceEl.dataset.mmtOrientation, 'vertical');
    assert.equal(splitterEl.getAttribute('aria-orientation'), 'horizontal');
    assert.equal(toggleBtnEl.hidden, true);
    assert.equal(controller.getState().orientation, 'horizontal');
    assert.equal(controller.getState().effectiveOrientation, 'vertical');

    assert.ok(changes.length >= 6);
    controller.destroy();
    assert.equal(windowListeners.has('resize'), false);
});

test('syncSplitterGripX and bindMmtSplitter track cursor X/Y along splitter and reset on keyboard focus', () => {
    const splitter = createMockElement({ left: 50, top: 100, width: 500, height: 400 });
    syncSplitterGripX(splitter, 55);
    assert.equal(splitter.style.getPropertyValue('--splitter-grip-x'), '22px');
    syncSplitterGripX(splitter, 545);
    assert.equal(splitter.style.getPropertyValue('--splitter-grip-x'), '478px');
    syncSplitterGripX(splitter, 300);
    assert.equal(splitter.style.getPropertyValue('--splitter-grip-x'), '250px');

    let isFocusVisible = false;
    const splitterEl = createMockElement({
        left: 0,
        top: 200,
        width: 1000,
        height: 400,
        matches: (sel) => sel === ':focus-visible' && isFocusVisible,
    });
    const workspaceEl = createMockElement({ left: 0, top: 0, width: 1000, height: 800 });
    const toggleBtnEl = createMockElement();
    const windowRef = {
        innerWidth: 1440,
        innerHeight: 900,
        requestAnimationFrame: (cb) => cb(),
        addEventListener: () => {},
        removeEventListener: () => {},
    };

    const controller = bindMmtSplitter({
        workspaceEl,
        splitterEl,
        toggleBtnEl,
        windowRef,
        initialRatio: 55,
        initialOrientation: 'vertical',
    });

    // Vertical stack tracks X on hover without dragging
    splitterEl.dispatch('pointerenter', { clientX: 320, clientY: 204 });
    assert.equal(splitterEl.style.getPropertyValue('--splitter-grip-x'), '320px');
    splitterEl.dispatch('pointermove', { clientX: 640, clientY: 204 });
    assert.equal(splitterEl.style.getPropertyValue('--splitter-grip-x'), '640px');

    // Keyboard focus-visible resets tracked offsets so pill centers at 50%
    isFocusVisible = true;
    splitterEl.dispatch('focus');
    assert.equal(splitterEl.style.getPropertyValue('--splitter-grip-x'), '');
    assert.equal(splitterEl.style.getPropertyValue('--splitter-grip-y'), '');
    isFocusVisible = false;

    // Horizontal mode tracks Y on hover
    toggleBtnEl.dispatch('click');
    splitterEl.dispatch('pointermove', { clientX: 500, clientY: 350 });
    assert.equal(splitterEl.style.getPropertyValue('--splitter-grip-y'), '150px');

    controller.destroy();
});

test('app.css MMT splitter uses ns-resize, hides pill grip until hover/focus/drag, and locks drag cursor', () => {
    const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');

    assert.match(css, /\.ui-mmt-splitter\.ui-splitter\s*\{[^}]*cursor:\s*ns-resize;/);
    assert.match(css, /\.ui-mmt-splitter\.ui-splitter\s+\.ui-splitter__grip\s*\{[^}]*left:\s*var\(--splitter-grip-x,\s*50%\);[^}]*opacity:\s*0;/s);
    assert.match(css, /\.ui-mmt-splitter\.ui-splitter:hover\s+\.ui-splitter__grip,[\s\S]*?\.ui-mmt-splitter\.ui-splitter:focus-visible\s+\.ui-splitter__grip,[\s\S]*?\.ui-mmt-splitter\.ui-splitter\.is-dragging\s+\.ui-splitter__grip\s*\{[^}]*opacity:\s*1;/);
    assert.match(css, /@media\s*\(hover:\s*none\)\s*\{\s*\.ui-mmt-splitter\.ui-splitter\s+\.ui-splitter__grip\s*\{\s*opacity:\s*1;\s*\}/);
    assert.match(css, /\.ui-mmt-workspace--resizable\[data-mmt-orientation="horizontal"\]\s+\.ui-mmt-splitter\.ui-splitter\s*\{[^}]*cursor:\s*ew-resize;/);
    assert.match(css, /\.ui-mmt-workspace--resizable\[data-mmt-resizing="true"\],\s*\.ui-mmt-workspace--resizable\[data-mmt-resizing="true"\]\s+\*\s*\{[^}]*cursor:\s*ns-resize\s*!important;/);
});
