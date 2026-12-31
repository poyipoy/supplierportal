import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

import {
    bindVerticalToolbarFallback,
    createRightRail,
    readRightRailCollapsed,
    writeRightRailCollapsed,
    rightRailStorageKey,
} from '../../resources/js/shell-chrome/rail.js';
import { createUtilityDrawer } from '../../resources/js/shell-chrome/drawer.js';
import {
    formatBusinessClock,
    normalizeConnectionState,
} from '../../resources/js/shell-chrome/statusbar.js';
import { countPendingExportRecords } from '../../resources/js/shell-chrome/jobs-pane.js';

const rootDir = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (relPath) => readFileSync(path.join(rootDir, relPath), 'utf8');

test('shell-chrome JS modules avoid unsafe HTML injection sinks and em-dashes', () => {
    const dir = path.join(rootDir, 'resources/js/shell-chrome');
    const files = readdirSync(dir).filter((file) => file.endsWith('.js'));
    assert.ok(files.length >= 6, 'expected modular shell-chrome JS files');

    for (const file of files) {
        const src = readFileSync(path.join(dir, file), 'utf8');
        assert.doesNotMatch(src, /\.innerHTML\s*=/, `${file} must not assign innerHTML`);
        assert.doesNotMatch(src, /\.outerHTML\s*=/, `${file} must not assign outerHTML`);
        assert.doesNotMatch(src, /insertAdjacentHTML\s*\(/, `${file} must not call insertAdjacentHTML`);
        assert.doesNotMatch(src, /document\.write\s*\(/, `${file} must not call document.write`);
    }

    for (const langFile of ['lang/en/shell_chrome.php', 'lang/id/shell_chrome.php']) {
        const content = read(langFile);
        assert.doesNotMatch(content, /—/, `${langFile} must not contain em-dash characters`);
    }
});

test('shell-utility-chrome.css uses design tokens strictly with zero raw hex colors, full 0px collapse, and topbar-aligned drawers', () => {
    const css = read('resources/css/shell-utility-chrome.css');
    const appCss = read('resources/css/app.css');
    const wsCss = read('resources/css/workspace-shell.css');
    assert.doesNotMatch(css, /#[0-9a-fA-F]{3,8}\b/, 'shell-utility-chrome.css must not hardcode hex colors');
    assert.match(css, /--ui-right-rail-width:/);
    assert.match(css, /--ui-statusbar-height:/);
    assert.match(css, /html\[data-right-rail-collapsed="true"\]\s+\.shell-right-rail\s*\{\s*display:\s*none;/);
    assert.match(css, /inset-block-start:\s*var\(--topbar-height\)/);
    assert.match(css, /html\[data-shell-chrome="true"\]\s*\{\s*scrollbar-gutter:\s*auto;/);
    assert.match(wsCss, /html\[data-workspace-embed="true"\][\s\S]*?scrollbar-gutter:\s*auto;/);
    assert.doesNotMatch(
        appCss,
        /html:not\(\[data-workspace-shell="true"\]\)\s*\{\s*scrollbar-gutter:\s*stable;/,
        'app.css must never apply scrollbar-gutter: stable to embedded iframes or shell-chrome pages (causes right-edge gap next to right rail)',
    );
    assert.match(css, /@media\s+print/);
    assert.match(css, /@media\s*\(prefers-reduced-motion:\s*reduce\)/);
    assert.match(css, /@media\s*\(forced-colors:\s*active\)/);
});

test('right rail collapse preference persists per account id cleanly', () => {
    const backing = new Map();
    const storage = {
        getItem: (k) => (backing.has(k) ? backing.get(k) : null),
        setItem: (k, v) => backing.set(k, String(v)),
    };

    assert.equal(rightRailStorageKey(42), 'adasi.right_rail.42');
    assert.equal(readRightRailCollapsed(42, storage), false);

    writeRightRailCollapsed(42, true, storage);
    assert.equal(readRightRailCollapsed(42, storage), true);
    assert.equal(readRightRailCollapsed(99, storage), false);

    writeRightRailCollapsed(42, false, storage);
    assert.equal(readRightRailCollapsed(42, storage), false);
});

test('vertical toolbar fallback skips roving tabindex when native focusgroup exists and activates otherwise', () => {
    const makeButton = (tool) => {
        const attrs = new Map([['data-shell-tool', tool]]);
        const btn = {
            disabled: false,
            hidden: false,
            focused: false,
            dataset: { shellTool: tool },
            setAttribute: (k, v) => attrs.set(k, String(v)),
            getAttribute: (k) => attrs.get(k) ?? null,
            focus: () => { btn.focused = true; },
            closest: (sel) => (sel === 'button[data-shell-tool]' ? btn : null),
        };
        return btn;
    };

    const makeToolbar = (buttons) => {
        const listeners = new Map();
        return {
            querySelectorAll: () => buttons,
            addEventListener: (type, fn) => listeners.set(type, fn),
            removeEventListener: (type) => listeners.delete(type),
            dispatch: (type, evt) => listeners.get(type)?.(evt),
            listenerCount: () => listeners.size,
        };
    };

    // Native focusgroup supported: no JS listeners installed
    const nativeButtons = [makeButton('context'), makeButton('shortcuts')];
    const nativeToolbar = makeToolbar(nativeButtons);
    bindVerticalToolbarFallback(nativeToolbar, { supportsFocusgroup: true });
    assert.equal(nativeToolbar.listenerCount(), 0);
    assert.equal(nativeButtons[0].getAttribute('tabindex'), null);

    // Fallback when focusgroup is not supported: roving tabindex + ArrowDown/Up/Home/End
    const fbButtons = [makeButton('context'), makeButton('shortcuts'), makeButton('help')];
    const fbToolbar = makeToolbar(fbButtons);
    const cleanup = bindVerticalToolbarFallback(fbToolbar, { supportsFocusgroup: false });

    assert.equal(fbButtons[0].getAttribute('tabindex'), '0');
    assert.equal(fbButtons[1].getAttribute('tabindex'), '-1');
    assert.equal(fbButtons[2].getAttribute('tabindex'), '-1');

    let prevented = false;
    fbToolbar.dispatch('keydown', {
        key: 'ArrowDown',
        target: fbButtons[0],
        preventDefault: () => { prevented = true; },
    });
    assert.equal(prevented, true);
    assert.equal(fbButtons[1].focused, true);
    assert.equal(fbButtons[1].getAttribute('tabindex'), '0');
    assert.equal(fbButtons[0].getAttribute('tabindex'), '-1');

    fbToolbar.dispatch('keydown', {
        key: 'End',
        target: fbButtons[1],
        preventDefault: () => {},
    });
    assert.equal(fbButtons[2].focused, true);
    assert.equal(fbButtons[2].getAttribute('tabindex'), '0');

    fbToolbar.dispatch('keydown', {
        key: 'ArrowDown',
        target: fbButtons[2],
        preventDefault: () => {},
    });
    assert.equal(fbButtons[0].focused, true);
    assert.equal(fbButtons[0].getAttribute('tabindex'), '0');

    fbToolbar.dispatch('keydown', {
        key: 'ArrowUp',
        target: fbButtons[0],
        preventDefault: () => {},
    });
    assert.equal(fbButtons[2].getAttribute('tabindex'), '0');

    cleanup();
    assert.equal(fbToolbar.listenerCount(), 0);
});

test('status bar connection state resolves live, polling, and offline accurately', () => {
    assert.equal(normalizeConnectionState({ isOnline: false, signalState: { connected: true } }), 'offline');
    assert.equal(normalizeConnectionState({ isOnline: true, signalState: { connected: true } }), 'live');
    assert.equal(normalizeConnectionState({ isOnline: true, signalState: { state: 'connected' } }), 'live');
    assert.equal(normalizeConnectionState({ isOnline: true, signalState: { connected: false, state: 'polling' } }), 'polling');
    assert.equal(normalizeConnectionState({ isOnline: true, signalState: null }), 'polling');
});

test('business clock formats Jakarta time and renders dual timezone tooltip for international users', () => {
    const fixedUtc = Date.UTC(2026, 11, 30, 7, 15, 0); // 14:15 WIB, 16:15 JST

    const jakarta = formatBusinessClock(fixedUtc, {
        displayTimezone: 'Asia/Jakarta',
        businessTimezone: 'Asia/Jakarta',
        businessTzLabel: 'WIB',
        timeFormat: '24h',
        lang: 'en',
        copy: {
            clock_business_tooltip: 'Business time (:tz)',
            clock_dual_tooltip: 'Display time (:display_tz) | Business time: :business_time',
        },
    });
    assert.match(jakarta.text, /14:15 WIB$/);
    assert.equal(jakarta.tooltip, 'Business time (WIB)');

    const tokyo = formatBusinessClock(fixedUtc, {
        displayTimezone: 'Asia/Tokyo',
        businessTimezone: 'Asia/Jakarta',
        businessTzLabel: 'WIB',
        timeFormat: '24h',
        lang: 'en',
        copy: {
            clock_business_tooltip: 'Business time (:tz)',
            clock_dual_tooltip: 'Display time (:display_tz) | Business time: :business_time',
        },
    });
    assert.match(tokyo.text, /16:15/);
    assert.match(tokyo.tooltip, /14:15 WIB/);
    assert.match(tokyo.tooltip, /Business time:/);
});

test('countPendingExportRecords only counts non-terminal export jobs', () => {
    assert.equal(countPendingExportRecords(null), 0);
    assert.equal(countPendingExportRecords([]), 0);
    assert.equal(countPendingExportRecords([
        { exportJobId: '1', status: 'queued' },
        { exportJobId: '2', status: 'processing' },
        { exportJobId: '3', status: 'completed' },
        { exportJobId: '4', status: 'failed' },
        { exportJobId: '5', status: 'cancelled' },
    ]), 2);
});

test('right rail and utility drawer enforce mutual exclusion and safe Context Inspector routing', () => {
    const makeEl = (tag = 'div', attrs = {}) => {
        const attrMap = new Map(Object.entries(attrs).map(([k, v]) => [k, String(v)]));
        const listeners = new Map();
        const classes = new Set();
        const children = [];
        const el = {
            tagName: tag.toUpperCase(),
            id: attrs.id || '',
            hidden: Boolean(attrs.hidden),
            textContent: '',
            dataset: {},
            children,
            classList: {
                add: (...c) => c.forEach((x) => classes.add(x)),
                remove: (...c) => c.forEach((x) => classes.delete(x)),
                toggle: (c, force) => {
                    const next = force === undefined ? !classes.has(c) : Boolean(force);
                    if (next) classes.add(c);
                    else classes.delete(c);
                },
                contains: (c) => classes.has(c),
            },
            setAttribute: (k, v) => attrMap.set(k, String(v)),
            getAttribute: (k) => attrMap.get(k) ?? null,
            hasAttribute: (k) => attrMap.has(k),
            addEventListener: (type, fn) => {
                if (!listeners.has(type)) listeners.set(type, []);
                listeners.get(type).push(fn);
            },
            removeEventListener: (type, fn) => {
                const list = listeners.get(type);
                if (list) listeners.set(type, list.filter((f) => f !== fn));
            },
            dispatch: (type, evt = {}) => (listeners.get(type) || []).forEach((fn) => fn(evt)),
            appendChild: (child) => { children.push(child); return child; },
            append: (...nodes) => nodes.forEach((n) => children.push(n)),
            replaceChildren: (...nodes) => { children.length = 0; nodes.forEach((n) => children.push(n)); },
            querySelector: (sel) => el._selectors?.[sel] || null,
            querySelectorAll: (sel) => el._allSelectors?.[sel] || [],
            closest: () => null,
            focus: () => {},
            isConnected: true,
        };
        return el;
    };

    const windowListeners = new Map();
    const docListeners = new Map();
    let smartPanelOpenedUrl = null;
    let smartPanelClosedCount = 0;
    let chatClosedCount = 0;

    const windowRef = {
        location: { origin: 'https://portal.adasi.test' },
        localStorage: { getItem: () => null, setItem: () => {} },
        requestAnimationFrame: (cb) => cb(),
        addEventListener: (type, fn) => {
            if (!windowListeners.has(type)) windowListeners.set(type, []);
            windowListeners.get(type).push(fn);
        },
        removeEventListener: (type, fn) => {
            const list = windowListeners.get(type);
            if (list) windowListeners.set(type, list.filter((f) => f !== fn));
        },
        dispatchEvent: (evt) => {
            (windowListeners.get(evt.type) || []).forEach((fn) => fn(evt));
        },
        AdasiSmartPanel: {
            open: (url) => { smartPanelOpenedUrl = url; },
            close: () => { smartPanelClosedCount += 1; },
        },
        closeChatDrawer: () => { chatClosedCount += 1; },
    };

    const smartPanelEl = makeEl('div', { id: 'adasi-smart-panel' });
    smartPanelEl.classList.add('tw:hidden');

    const documentRef = {
        documentElement: { dataset: { workspaceShell: 'true' } },
        body: makeEl('body'),
        activeElement: null,
        createElement: (tag) => makeEl(tag),
        getElementById: (id) => (id === 'adasi-smart-panel' ? smartPanelEl : null),
        querySelector: () => null,
        addEventListener: (type, fn) => {
            if (!docListeners.has(type)) docListeners.set(type, []);
            docListeners.get(type).push(fn);
        },
        removeEventListener: (type, fn) => {
            const list = docListeners.get(type);
            if (list) docListeners.set(type, list.filter((f) => f !== fn));
        },
        dispatchDoc: (type, evt) => (docListeners.get(type) || []).forEach((fn) => fn(evt)),
    };

    const titleEl = makeEl('h2');
    const subtitleEl = makeEl('p');
    const bodyEl = makeEl('div');
    const footerEl = makeEl('div', { hidden: true });
    const refreshBtn = makeEl('button', { hidden: true });
    const drawerEl = makeEl('aside', { id: 'shellUtilityDrawer', hidden: true });
    drawerEl._selectors = {
        '[data-shell-drawer-title]': titleEl,
        '[data-shell-drawer-subtitle]': subtitleEl,
        '[data-shell-drawer-body]': bodyEl,
        '[data-shell-drawer-footer]': footerEl,
        '[data-shell-drawer-refresh]': refreshBtn,
    };
    const scrimEl = makeEl('div', { id: 'shellUtilityDrawerScrim', hidden: true });

    const contextBtn = makeEl('button');
    contextBtn.dataset.shellTool = 'context';
    const chatBtn = makeEl('button');
    chatBtn.dataset.shellTool = 'chat';
    const helpBtn = makeEl('button');
    helpBtn.dataset.shellTool = 'help';
    const contextDot = makeEl('span', { hidden: true });
    const railEl = makeEl('aside', { id: 'shellRightRail' });
    railEl._selectors = {
        '[data-shell-tool="context"]': contextBtn,
        '[data-shell-context-dot]': contextDot,
    };
    railEl._allSelectors = {
        'button[data-shell-tool]': [contextBtn, chatBtn, helpBtn],
    };

    const drawer = createUtilityDrawer({ drawerEl, scrimEl, copy: {}, windowRef, documentRef });
    const rail = createRightRail({
        railEl,
        drawer,
        config: { accountId: 5, session: { code: 'purpo000m000', label: 'PO', moduleKey: 'purchase-orders' } },
        copy: {
            rail: { tools: { context_ready: 'Context ready', context_none: 'Context none' } },
            drawer: { context_empty: { title: 'Context Inspector', heading: 'No active document selected', body: 'Pick one.' } },
        },
        onOpenTool: (tool) => drawer.open({ tool, title: tool }),
        windowRef,
        documentRef,
    });

    // 1. Opening utility drawer closes Smart Panel and Chat Drawer
    rail.activateTool('help', helpBtn);
    assert.equal(drawer.isOpen(), true);
    assert.equal(drawer.activeTool(), 'help');
    assert.equal(helpBtn.getAttribute('aria-pressed'), 'true');
    assert.ok(smartPanelClosedCount >= 1);
    assert.ok(chatClosedCount >= 1);

    // 2. Chat Drawer opening closes Utility Drawer and marks Chat pressed
    documentRef.dispatchDoc('adasi:drawer-shown', { target: { id: 'chatDrawer' } });
    assert.equal(drawer.isOpen(), false);
    assert.equal(chatBtn.getAttribute('aria-pressed'), 'true');
    assert.equal(helpBtn.getAttribute('aria-pressed'), 'false');

    // 3. Clicking Context with no document opens guided empty state inside Utility Drawer
    documentRef.dispatchDoc('adasi:drawer-hidden', { target: { id: 'chatDrawer' } });
    rail.activateTool('context', contextBtn);
    assert.equal(drawer.isOpen(), true);
    assert.equal(drawer.activeTool(), 'context');
    assert.equal(smartPanelOpenedUrl, null);
    assert.equal(contextDot.hidden, true);

    // 4. Cross-origin smartPanelUrl is rejected
    windowRef.dispatchEvent(new CustomEvent('adasi:shell-context-change', {
        detail: { sessionCode: 'purpo000m000', smartPanelUrl: 'https://evil.example/context-panel/po/abc' },
    }));
    assert.equal(contextDot.hidden, true);
    assert.equal(contextBtn.dataset.shellContextState, 'none');

    // 5. Same-origin smartPanelUrl activates ready dot and routes click to AdasiSmartPanel.open
    windowRef.dispatchEvent(new CustomEvent('adasi:shell-context-change', {
        detail: { sessionCode: 'purpo000m000', smartPanelUrl: 'https://portal.adasi.test/context-panel/po/abc' },
    }));
    assert.equal(contextDot.hidden, false);
    assert.equal(contextBtn.dataset.shellContextState, 'ready');

    drawer.close({ restoreFocus: false });
    rail.activateTool('context', contextBtn);
    assert.equal(smartPanelOpenedUrl, 'https://portal.adasi.test/context-panel/po/abc');

    rail.destroy();
});

test('unified topbar toggle collapses rail completely on desktop (closing open drawers) and opens tools sheet on mobile', () => {
    const makeEl = (tag = 'div', attrs = {}) => {
        const attrMap = new Map(Object.entries(attrs).map(([k, v]) => [k, String(v)]));
        const listeners = new Map();
        const classes = new Set();
        const children = [];
        return {
            tagName: tag.toUpperCase(),
            id: attrs.id || '',
            hidden: Boolean(attrs.hidden),
            textContent: '',
            dataset: {},
            children,
            classList: {
                add: (...c) => c.forEach((x) => classes.add(x)),
                remove: (...c) => c.forEach((x) => classes.delete(x)),
                toggle: (c, force) => {
                    const next = force === undefined ? !classes.has(c) : Boolean(force);
                    if (next) classes.add(c); else classes.delete(c);
                },
                contains: (c) => classes.has(c),
            },
            setAttribute: (k, v) => attrMap.set(k, String(v)),
            getAttribute: (k) => attrMap.get(k) ?? null,
            removeAttribute: (k) => attrMap.delete(k),
            addEventListener: (type, fn) => {
                if (!listeners.has(type)) listeners.set(type, []);
                listeners.get(type).push(fn);
            },
            removeEventListener: (type, fn) => {
                const list = listeners.get(type);
                if (list) listeners.set(type, list.filter((f) => f !== fn));
            },
            dispatch: (type, evt = {}) => (listeners.get(type) || []).forEach((fn) => fn(evt)),
            appendChild: (child) => { children.push(child); return child; },
            replaceChildren: (...nodes) => { children.length = 0; nodes.forEach((n) => children.push(n)); },
            querySelector: (sel) => elSelectors.get(sel) || null,
            querySelectorAll: () => [],
            closest: () => null,
            focus: () => {},
            isConnected: true,
        };
    };

    const elSelectors = new Map();
    const storeMap = new Map();
    let isDesktop = true;
    const mqListeners = [];
    const windowRef = {
        location: { origin: 'https://portal.adasi.test' },
        localStorage: {
            getItem: (k) => (storeMap.has(k) ? storeMap.get(k) : null),
            setItem: (k, v) => storeMap.set(k, String(v)),
        },
        matchMedia: () => ({
            get matches() { return isDesktop; },
            addEventListener: (_t, fn) => mqListeners.push(fn),
            removeEventListener: () => {},
        }),
        requestAnimationFrame: (cb) => cb(),
        addEventListener: () => {},
        removeEventListener: () => {},
        dispatchEvent: () => {},
    };
    const documentRef = {
        documentElement: { dataset: { workspaceShell: 'true' } },
        body: makeEl('body'),
        activeElement: null,
        createElement: (tag) => makeEl(tag),
        getElementById: () => null,
        querySelector: () => null,
        addEventListener: () => {},
        removeEventListener: () => {},
    };

    const drawerEl = makeEl('aside', { id: 'shellUtilityDrawer', hidden: true });
    const scrimEl = makeEl('div', { id: 'shellUtilityDrawerScrim', hidden: true });
    const railEl = makeEl('aside', { id: 'shellRightRail' });
    const toggleBtnEl = makeEl('button', { 'data-shell-rail-collapse': '' });
    const topbarBadge = makeEl('span', { 'data-shell-mobile-badge': '' });
    topbarBadge.classList.add('tw:hidden');
    toggleBtnEl.querySelector = (sel) => (sel === '[data-shell-mobile-badge]' ? topbarBadge : null);

    const drawer = createUtilityDrawer({ drawerEl, scrimEl, copy: {}, windowRef, documentRef });
    const rail = createRightRail({
        railEl,
        toggleBtnEl,
        drawer,
        config: { accountId: 7, capabilities: { jobs: true } },
        copy: { rail: { collapse: 'Collapse', expand: 'Expand', mobile_trigger: 'Tools', mobile_title: 'Tools', tools: {} } },
        onOpenTool: (tool) => drawer.open({ tool, title: tool }),
        windowRef,
        documentRef,
    });

    // Desktop default expanded -> collapse closes open drawer + hides rail completely + reveals topbar badge
    rail.setActiveJobsCount(2);
    assert.equal(topbarBadge.classList.contains('tw:hidden'), true);
    rail.activateTool('help', toggleBtnEl);
    assert.equal(drawer.isOpen(), true);

    toggleBtnEl.dispatch('click');
    assert.equal(documentRef.documentElement.dataset.rightRailCollapsed, 'true');
    assert.equal(railEl.getAttribute('aria-hidden'), 'true');
    assert.equal(toggleBtnEl.getAttribute('aria-expanded'), 'false');
    assert.equal(storeMap.get('adasi.right_rail.7'), 'collapsed');
    assert.equal(drawer.isOpen(), false);
    assert.equal(topbarBadge.classList.contains('tw:hidden'), false);
    assert.equal(topbarBadge.textContent, '2');

    // Expand back on desktop
    toggleBtnEl.dispatch('click');
    assert.equal(documentRef.documentElement.dataset.rightRailCollapsed, 'false');
    assert.equal(railEl.getAttribute('aria-hidden'), 'false');
    assert.equal(toggleBtnEl.getAttribute('aria-expanded'), 'true');
    assert.equal(topbarBadge.classList.contains('tw:hidden'), true);

    // Switch to mobile (< 992px): same button opens Workspace Tools Sheet inside drawer
    isDesktop = false;
    mqListeners.forEach((fn) => fn());
    assert.equal(toggleBtnEl.getAttribute('aria-controls'), 'shellUtilityDrawer');
    assert.equal(topbarBadge.classList.contains('tw:hidden'), false);
    toggleBtnEl.dispatch('click');
    assert.equal(drawer.isOpen(), true);
    assert.equal(drawer.activeTool(), 'mobile-tools');

    rail.destroy();
});

