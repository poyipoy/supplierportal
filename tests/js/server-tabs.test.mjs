import test from 'node:test';
import assert from 'node:assert/strict';

// server-tabs.js only touches a handful of DOM members, so a small hand-rolled fake is enough (no DOM library installed).
function makeClassList() {
    const classes = new Set();
    return {
        add: (...names) => names.forEach((name) => classes.add(name)),
        remove: (...names) => names.forEach((name) => classes.delete(name)),
        contains: (name) => classes.has(name),
        toggle: (name, force) => {
            if (force === undefined) {
                if (classes.has(name)) {
                    classes.delete(name);
                    return false;
                }
                classes.add(name);
                return true;
            }
            if (force) {
                classes.add(name);
                return true;
            }
            classes.delete(name);
            return false;
        },
    };
}

function makeElement(overrides = {}) {
    const attributes = new Map();
    return {
        style: {},
        dataset: {},
        classList: makeClassList(),
        className: '',
        innerHTML: '',
        textContent: '',
        setAttribute: (name, value) => attributes.set(name, String(value)),
        removeAttribute: (name) => attributes.delete(name),
        getAttribute: (name) => attributes.get(name) ?? null,
        hasAttribute: (name) => attributes.has(name),
        querySelector: () => null,
        querySelectorAll: () => [],
        appendChild: (child) => child,
        ...overrides,
    };
}

function makeTabLink(href, tabName) {
    const link = makeElement({ dataset: { tabName } });
    const readAttribute = link.getAttribute;
    link.getAttribute = (name) => (name === 'href' ? href : readAttribute(name));
    link.closest = (selector) => (selector === '[data-server-tab]' ? link : null);
    return link;
}

let nextId = 0;
const timers = [];
const realSetTimeout = globalThis.setTimeout;
const realClearTimeout = globalThis.clearTimeout;
const realFetch = globalThis.fetch;
const toasts = [];
const containers = new Map();
const windowListeners = {};
const documentListeners = {};

globalThis.window = {
    history: { state: null, pushState() {}, replaceState() {} },
    location: { href: 'http://localhost/page', pathname: '/page' },
    addEventListener(type, handler) { (windowListeners[type] ??= []).push(handler); },
    dispatchEvent(event) { for (const handler of windowListeners[event.type] ?? []) handler(event); return true; },
    AdasiToast: { error: (message) => toasts.push(message) },
};
    globalThis.document = {
    readyState: 'complete',
    querySelector: (selector) => containers.get(selector) ?? null,
    querySelectorAll: () => [],
    createElement: (tag) => makeElement({
        tag,
        children: [],
        appendChild(child) { this.children.push(child); return child; },
        querySelector(sel) {
            if (sel === '.ui-dt-loading-pill__text') {
                return this.children.find((child) => child.className === 'ui-dt-loading-pill__text') ?? {};
            }
            return null;
        },
    }),
    addEventListener(type, handler) { (documentListeners[type] ??= []).push(handler); },
    dispatchEvent(event) { for (const handler of documentListeners[event.type] ?? []) handler(event); return true; },
};

await import('../../resources/js/server-tabs.js');

function setup(options = {}, pillTabs = []) {
    const selector = `#harness${++nextId}`;
    const listeners = {};
    const overlays = [];
    const content = makeElement();
    content.appendChild = (child) => { overlays.push(child); return child; };
    content.querySelector = (query) => {
        if (query.includes('.ui-dt-loading-bar')) return overlays.find((c) => c.className === 'ui-dt-loading-bar') ?? null;
        if (query.includes('.ui-dt-loading-pill')) return overlays.find((c) => c.className === 'ui-dt-loading-pill') ?? null;
        return null;
    };
    const elements = { '[data-server-tabs-content]': content };
    const container = makeElement({
        addEventListener: (type, handler) => { (listeners[type] ??= []).push(handler); },
        dispatchEvent: () => true,
        querySelector: (query) => elements[query] ?? null,
        querySelectorAll: (query) => (query === '[data-server-tab]:not([data-server-tab-card]):not(.ui-ag-command)' ? pillTabs.filter((tab) => !tab.classList.contains('ui-ag-command')) : []),
    });
    containers.set(selector, container);
    window.AdasiServerTabs.init(selector, options);

    return {
        selector,
        content,
        elements,
        container,
        overlays,
        overlay: () => overlays.find((c) => c.className === 'ui-dt-loading-pill') ?? overlays[0],
        click: (link) => listeners.click.forEach((handler) => handler({ target: link, preventDefault() {} })),
        submit: (form) => listeners.submit?.forEach((handler) => handler({ target: form, preventDefault() {} })),
        hover: (link) => listeners.pointerenter.forEach((handler) => handler({ target: link })),
    };
}

function stubNetwork() {
    // The fragment cache is module-wide; start every test cold so URLs can repeat across tests.
    window.AdasiServerTabs.invalidateCache();
    const calls = [];
    globalThis.fetch = (url, options = {}) => new Promise((resolve, reject) => {
        calls.push({
            url,
            options,
            respond: (data) => resolve({ ok: true, json: async () => data }),
            failStatus: (status = 500) => resolve({ ok: false, status, json: async () => ({}) }),
        });
        options.signal?.addEventListener('abort', () => reject(Object.assign(new Error('aborted'), { name: 'AbortError' })));
    });
    globalThis.setTimeout = (fn, ms) => { timers.push({ fn, ms, cleared: false }); return timers.length; };
    globalThis.clearTimeout = (id) => { if (timers[id - 1]) timers[id - 1].cleared = true; };

    return calls;
}

function restoreNetwork() {
    globalThis.fetch = realFetch;
    globalThis.setTimeout = realSetTimeout;
    globalThis.clearTimeout = realClearTimeout;
    timers.length = 0;
}

const settle = () => new Promise((resolve) => setImmediate(resolve));

test('a superseded request cannot clear the busy state or timeout of the request that replaced it', async () => {
    const calls = stubNetwork();
    const realConsoleError = console.error;
    console.error = () => {}; // the watchdog below makes the module log its own timeout failure
    try {
        const page = setup();

        page.click(makeTabLink('/page?tab=a', 'a'));
        page.click(makeTabLink('/page?tab=b', 'b'));
        // Request A was aborted by B; let A's rejection and its finally block run.
        await settle();

        assert.equal(calls.length, 2);
        assert.equal(calls[0].options.signal.aborted, true, 'the first request is cancelled by the second click');
        assert.equal(page.content.getAttribute('aria-busy'), 'true', 'B is still loading, so the container stays busy');
        assert.equal(page.content.classList.contains('is-loading'), true, 'B keeps the custom ADASI loading state active');
        assert.equal(Boolean(page.overlays.find((c) => c.className === 'ui-dt-loading-pill')), true, 'custom ADASI pill is mounted');

        // The 30s default watchdog of B must still be able to cancel B.
        const watchdogs = timers.filter((timer) => timer.ms === 30000 && !timer.cleared);
        assert.equal(watchdogs.length, 1, 'only the live request keeps a watchdog');
        watchdogs[0].fn();
        assert.equal(calls[1].options.signal.aborted, true, 'the watchdog aborts the request it belongs to');
        await settle();
        assert.equal(page.content.getAttribute('aria-busy'), null, 'the live request clears the busy state when it ends');
    } finally {
        console.error = realConsoleError;
        restoreNetwork();
    }
});

test('a cache hit that replaces an in-flight request clears the busy state it left behind', async () => {
    const calls = stubNetwork();
    try {
        const page = setup();

        page.click(makeTabLink('/page?tab=cached', 'cached'));
        calls[0].respond({ html: '<p>cached</p>', tab: 'cached', url: '/page?tab=cached' });
        await settle();
        assert.equal(page.content.innerHTML, '<p>cached</p>');

        page.click(makeTabLink('/page?tab=slow', 'slow'));
        assert.equal(page.content.getAttribute('aria-busy'), 'true');
        page.click(makeTabLink('/page?tab=cached', 'cached'));
        await settle();

        assert.equal(calls.length, 2, 'the second visit to a cached tab does not hit the network');
        assert.equal(page.content.getAttribute('aria-busy'), null);
        assert.equal(page.content.classList.contains('is-loading'), false);
    } finally {
        restoreNetwork();
    }
});

test('a server-rendered tab nav replaces the nav markup and keeps keyboard focus on the same tab', async () => {
    const calls = stubNetwork();
    const nav = makeElement();
    const oldTab = makeTabLink('/page?tab=b', 'b');
    const otherTab = makeTabLink('/page?tab=c', 'c');
    const newTab = makeTabLink('/page?tab=b&period=2026', 'b');
    let focused = 0;
    newTab.focus = () => { focused += 1; };
    oldTab.closest = (selector) => (selector === '[data-server-tab]' ? oldTab : selector === '[data-server-tabs-nav]' ? nav : null);
    nav.querySelectorAll = () => [otherTab, newTab];
    const realActive = Object.getOwnPropertyDescriptor(globalThis.document, 'activeElement');
    globalThis.document.activeElement = oldTab;
    try {
        const page = setup();
        page.elements['[data-server-tabs-nav]'] = nav;

        page.click(oldTab);
        calls[0].respond({ html: '<p>b</p>', tab: 'b', url: '/page?tab=b&period=2026', nav: '<a data-server-tab data-tab-name="b">fresh</a>' });
        await settle();

        assert.equal(page.content.innerHTML, '<p>b</p>');
        assert.equal(nav.innerHTML, '<a data-server-tab data-tab-name="b">fresh</a>');
        assert.equal(focused, 1, 'focus returns to the re-rendered tab the user activated');
    } finally {
        if (realActive) Object.defineProperty(globalThis.document, 'activeElement', realActive); else delete globalThis.document.activeElement;
        restoreNetwork();
    }
});

test('pages that do not send a nav keep their existing tab markup untouched', async () => {
    const calls = stubNetwork();
    const nav = makeElement({ innerHTML: '<a>original</a>' });
    try {
        const page = setup();
        page.elements['[data-server-tabs-nav]'] = nav;

        page.click(makeTabLink('/page?tab=a', 'a'));
        calls[0].respond({ html: '<p>a</p>', tab: 'a', url: '/page?tab=a' });
        await settle();

        assert.equal(nav.innerHTML, '<a>original</a>');
    } finally {
        restoreNetwork();
    }
});

test('tabs inside a server-rendered nav only move aria-current, while legacy pills still get their classes', async () => {
    const calls = stubNetwork();
    const nav = makeElement();
    const navTabA = makeTabLink('/page?tab=a', 'a');
    const navTabB = makeTabLink('/page?tab=b', 'b');
    for (const tab of [navTabA, navTabB]) {
        tab.closest = (selector) => (selector === '[data-server-tab]' ? tab : selector === '[data-server-tabs-nav]' ? nav : null);
    }
    navTabA.setAttribute('aria-current', 'page');
    const legacyPill = makeTabLink('/page?tab=b', 'b');
    try {
        const page = setup({}, [navTabA, navTabB, legacyPill]);

        page.click(navTabB);
        calls[0].respond({ html: '<p>b</p>', tab: 'b', url: '/page?tab=b' });
        await settle();

        assert.equal(navTabA.getAttribute('aria-current'), null);
        assert.equal(navTabB.getAttribute('aria-current'), 'page');
        assert.equal(navTabB.classList.contains('tw:bg-primary'), false, 'nav tabs are styled by aria-current, not by JS class lists');
        assert.equal(legacyPill.classList.contains('tw:bg-primary'), true, 'DRP/comparison pills keep the old behaviour');
    } finally {
        restoreNetwork();
    }
});

test('tabs inside a flush underline strip ([data-tab-strip]) only move aria-current', async () => {
    const calls = stubNetwork();
    const strip = makeElement();
    const stripTabA = makeTabLink('/page?tab=a', 'a');
    const stripTabB = makeTabLink('/page?tab=b', 'b');
    for (const tab of [stripTabA, stripTabB]) {
        tab.closest = (selector) => (selector === '[data-server-tab]' ? tab : selector === '[data-tab-strip]' ? strip : null);
    }
    stripTabA.setAttribute('aria-current', 'page');
    try {
        const page = setup({}, [stripTabA, stripTabB]);

        page.click(stripTabB);
        calls[0].respond({ html: '<p>b</p>', tab: 'b', url: '/page?tab=b' });
        await settle();

        assert.equal(stripTabA.getAttribute('aria-current'), null);
        assert.equal(stripTabB.getAttribute('aria-current'), 'page');
        assert.equal(stripTabB.classList.contains('tw:bg-primary'), false, 'strip tabs are styled by aria-current, not by the legacy pill class list');
    } finally {
        restoreNetwork();
    }
});

test('updateTabActiveStates ignores .ui-ag-command action buttons outside tab strips', async () => {
    const calls = stubNetwork();
    const strip = makeElement();
    const stripTabB = makeTabLink('/page?tab=b', 'b');
    stripTabB.closest = (selector) => (selector === '[data-server-tab]' ? stripTabB : selector === '[data-tab-strip]' ? strip : null);
    const resetCommandBtn = makeTabLink('/page?tab=b', 'b');
    resetCommandBtn.classList.add('ui-ag-command');

    try {
        const page = setup({}, [stripTabB, resetCommandBtn]);
        page.click(stripTabB);
        calls[0].respond({ html: '<p>b</p>', tab: 'b', url: '/page?tab=b' });
        await settle();

        assert.equal(stripTabB.getAttribute('aria-current'), 'page');
        assert.equal(resetCommandBtn.getAttribute('aria-current'), null);
        assert.equal(resetCommandBtn.classList.contains('tw:bg-primary'), false, 'command buttons must never turn solid primary during tab updates');
    } finally {
        restoreNetwork();
    }
});

test('cacheTtlMs lets a page opt into a shorter fragment cache than the default', async () => {
    const calls = stubNetwork();
    const realNow = Date.now;
    let offset = 0;
    Date.now = () => realNow() + offset;
    try {
        const shortLived = setup({ cacheTtlMs: 30_000 });
        shortLived.click(makeTabLink('/page?tab=short', 'short'));
        calls[0].respond({ html: '<p>short</p>', tab: 'short', url: '/page?tab=short' });
        await settle();

        const defaultTtl = setup();
        defaultTtl.click(makeTabLink('/page?tab=default', 'default'));
        calls[1].respond({ html: '<p>default</p>', tab: 'default', url: '/page?tab=default' });
        await settle();

        offset = 60_000;
        shortLived.click(makeTabLink('/page?tab=short', 'short'));
        defaultTtl.click(makeTabLink('/page?tab=default', 'default'));
        await settle();

        assert.equal(calls.length, 3, 'only the 30s page refetches after a minute; the default 5 minute cache still serves the other');
        assert.equal(calls[2].url, '/page?tab=short');
    } finally {
        Date.now = realNow;
        restoreNetwork();
    }
});

test('tab and prefetch requests identify themselves as server-tabs fragment requests', async () => {
    const calls = stubNetwork();
    try {
        const page = setup();

        page.click(makeTabLink('/page?tab=a', 'a'));
        assert.equal(calls[0].options.headers['X-Adasi-Server-Tabs'], '1');
        assert.equal(calls[0].options.headers['X-Requested-With'], 'XMLHttpRequest');
        assert.equal(calls[0].options.headers['X-Adasi-Prefetch'], undefined);

        page.hover(makeTabLink('/page?tab=prefetched', 'prefetched'));
        const debounce = timers.find((timer) => timer.ms === 60);
        debounce.fn();
        await settle();
        assert.equal(calls[1].url, '/page?tab=prefetched');
        assert.equal(calls[1].options.headers['X-Adasi-Server-Tabs'], '1');
        assert.equal(calls[1].options.headers['X-Adasi-Prefetch'], '1');
    } finally {
        restoreNetwork();
    }
});

test('programmatic navigation refreshes a server fragment without navigating the document', async () => {
    const calls = stubNetwork();
    try {
        const page = setup();
        const navigation = window.AdasiServerTabs.navigate(page.selector, '/page?tab=annual');
        assert.equal(calls.length, 1);
        assert.equal(calls[0].options.headers['X-Adasi-Server-Tabs'], '1');
        calls[0].respond({ html: '<p>saved annual rates</p>', tab: 'annual', url: '/page?tab=annual' });
        assert.equal(await navigation, true);
        assert.equal(page.content.innerHTML, '<p>saved annual rates</p>');
    } finally {
        restoreNetwork();
    }
});

test('zero cache TTL always fetches fresh edit tokens, even within the same millisecond', async () => {
    const calls = stubNetwork();
    const now = Date.now;
    Date.now = () => 1000;
    try {
        const page = setup({ cacheTtlMs: 0 });
        page.click(makeTabLink('/page?annual_edit_year=2024', 'annual'));
        calls[0].respond({ html: '<input value="1">', tab: 'annual' });
        await settle();
        page.click(makeTabLink('/page?annual_edit_year=2024', 'annual'));
        assert.equal(calls.length, 2);
        calls[1].respond({ html: '<input value="2">', tab: 'annual' });
        await settle();
        assert.equal(page.content.innerHTML, '<input value="2">');
    } finally {
        Date.now = now;
        restoreNetwork();
    }
});

test('a page can disable speculative requests for financial edit forms', () => {
    stubNetwork();
    try {
        const page = setup({ prefetch: false });
        page.hover(makeTabLink('/page?annual_edit_year=2024', 'annual'));
        assert.equal(timers.some((timer) => timer.ms === 60), false);
    } finally {
        restoreNetwork();
    }
});

test('navigation waits for the page guard and keeps the editor when the user stays', async () => {
    const calls = stubNetwork();
    let answer;
    try {
        const page = setup({ beforeNavigate: () => new Promise((resolve) => { answer = resolve; }) });
        page.content.innerHTML = '<input value="unsaved">';
        const navigation = window.AdasiServerTabs.navigate(page.selector, '/page?tab=effective');
        assert.equal(calls.length, 0);
        answer(false);
        assert.equal(await navigation, false);
        assert.equal(calls.length, 0);
        assert.equal(page.content.innerHTML, '<input value="unsaved">');
    } finally {
        restoreNetwork();
    }
});

test('a rejected managed Back navigation restores the history position and preserves the editor', async () => {
    const calls = stubNetwork();
    const originalHistory = window.history;
    const originalLocation = window.location;
    const moves = [];
    let allowed = true;
    window.history = {
        state: null,
        replaceState(value) { this.state = value; },
        pushState(value) { this.state = value; },
        go(delta) { moves.push(delta); },
    };
    window.location = { href: 'http://localhost/page?tab=annual', pathname: '/page' };
    try {
        const page = setup({ managedHistory: true, beforeNavigate: () => allowed });
        const navigation = window.AdasiServerTabs.navigate(page.selector, '/page?annual_edit_year=2024');
        await settle();
        calls[0].respond({ html: '<input value="unsaved">', tab: 'annual', url: '/page?annual_edit_year=2024' });
        await navigation;
        const editorState = window.history.state;
        allowed = false;
        window.location.href = 'http://localhost/page?tab=annual';
        for (const handler of windowListeners.popstate ?? []) handler({ state: { _serverTabs: page.selector, _serverTabsIndex: 0 } });
        await settle();
        assert.deepEqual(moves, [1]);
        assert.equal(calls.length, 1, 'a rejected Back must not fetch or discard the form');
        assert.equal(page.content.innerHTML, '<input value="unsaved">');
        for (const handler of windowListeners.popstate ?? []) handler({ state: editorState });
        await settle();
        assert.equal(calls.length, 1, 'restoring the URL must not trigger a second load');
    } finally {
        window.history = originalHistory;
        window.location = originalLocation;
        restoreNetwork();
    }
});

test('managed history guards the existing dirty trap before leaving the initial workspace document', async () => {
    const calls = stubNetwork();
    const previous = window.history;
    const moves = [];
    let allowed = false;
    window.history = { state: null, replaceState(value) { this.state = value; }, go(delta) { moves.push(delta); } };
    try {
        const page = setup({ managedHistory: true, beforeNavigate: () => allowed });
        page.content.innerHTML = '<input value="unsaved initial form">';
        const initial = { _serverTabs: page.selector, _serverTabsIndex: 0 };
        for (const handler of windowListeners.popstate ?? []) handler({ state: initial });
        await settle();
        assert.deepEqual(moves, [1], 'stay restores the dirty guard entry without a reload');
        assert.equal(calls.length, 0);
        for (const handler of windowListeners.popstate ?? []) handler({ state: { ...initial, adasiUnsaved: true } });
        allowed = true;
        for (const handler of windowListeners.popstate ?? []) handler({ state: initial });
        await settle();
        assert.deepEqual(moves, [1, -1], 'leave advances past the synthetic guard to the preceding page');
        assert.equal(calls.length, 0);
        assert.equal(page.content.innerHTML, '<input value="unsaved initial form">');
    } finally {
        window.history = previous;
        restoreNetwork();
    }
});

function installManagedHistoryStack() {
    const originalHistory = window.history;
    const originalLocation = window.location;
    const entries = [
        { state: null, url: 'http://localhost/previous' },
        { state: null, url: 'http://localhost/page?view=a' },
    ];
    const moves = [];
    let position = 1;
    window.location = { href: entries[position].url, pathname: '/page' };
    const sync = () => {
        window.history.state = entries[position].state;
        window.location.href = entries[position].url;
    };
    window.history = {
        state: null,
        replaceState(state, title, url = window.location.href) {
            entries[position] = { state, url: new URL(url, 'http://localhost').href };
            sync();
        },
        pushState(state, title, url = window.location.href) {
            entries.splice(position + 1);
            entries.push({ state, url: new URL(url, 'http://localhost').href });
            position++;
            sync();
        },
        go(delta) {
            moves.push(delta);
            const next = position + delta;
            if (next < 0 || next >= entries.length) return;
            position = next;
            sync();
            window.dispatchEvent({ type: 'popstate', state: this.state });
        },
    };

    return {
        entries,
        moves,
        get position() { return position; },
        guard(selector) {
            const prior = window.history.state;
            const index = prior._serverTabsIndex + 1;
            window.history.pushState({ ...prior, _serverTabsIndex: index, adasiUnsaved: true }, '', window.location.href);
            window.dispatchEvent({ type: 'adasi:server-tabs:history-guard', detail: { selector, index } });
        },
        restore() { window.history = originalHistory; window.location = originalLocation; },
    };
}

test('staying after a multi-entry Back jump restores the exact physical entry across earlier dirty guards', async () => {
    const calls = stubNetwork();
    const history = installManagedHistoryStack();
    let allowed = true;
    try {
        const page = setup({ managedHistory: true, cacheTtlMs: 0, beforeNavigate: () => allowed });
        history.guard(page.selector);
        for (const view of ['b', 'c']) {
            const navigation = window.AdasiServerTabs.navigate(page.selector, `/page?view=${view}`);
            await settle();
            calls.at(-1).respond({ html: `<input value="${view} unsaved">`, tab: 'annual', url: `/page?view=${view}` });
            assert.equal(await navigation, true);
            history.guard(page.selector);
        }
        const currentPosition = history.position;
        const currentState = window.history.state;
        const currentUrl = window.location.href;
        allowed = false;

        // A, guard(A), B, guard(B), C, guard(C): the history-menu jump crosses five real entries.
        window.history.go(-5);
        await settle();

        assert.deepEqual(history.moves, [-5, 5], 'Stay must undo the physical jump, including all earlier guard entries.');
        assert.equal(history.position, currentPosition);
        assert.equal(window.location.href, currentUrl);
        assert.deepEqual(window.history.state, currentState);
        assert.equal(calls.length, 2, 'A canceled history jump must not fetch a replacement fragment.');
        assert.equal(page.content.innerHTML, '<input value="c unsaved">');
    } finally {
        history.restore();
        restoreNetwork();
    }
});

test('Back skips same-view dirty guards and Forward consumes them without extra fragment loads', async () => {
    const calls = stubNetwork();
    const history = installManagedHistoryStack();
    try {
        const page = setup({ managedHistory: true, cacheTtlMs: 0, beforeNavigate: () => true });
        page.content.innerHTML = '<p>a</p>';
        history.guard(page.selector);
        for (const view of ['b', 'c']) {
            const navigation = window.AdasiServerTabs.navigate(page.selector, `/page?view=${view}`);
            await settle();
            calls.at(-1).respond({ html: `<p>${view}</p>`, tab: 'annual', url: `/page?view=${view}` });
            await navigation;
            if (view === 'b') history.guard(page.selector);
        }

        for (const [direction, view, fetches] of [[-1, 'b', true], [-1, 'a', true], [1, 'b', true], [1, 'b', false], [1, 'c', true]]) {
            const before = calls.length;
            window.history.go(direction);
            await settle();
            assert.equal(calls.length, before + Number(fetches), 'A same-view Forward guard must not request a duplicate fragment.');
            if (fetches) {
                assert.equal(calls.at(-1).url, `http://localhost/page?view=${view}`);
                calls.at(-1).respond({ html: `<p>${view}</p>`, tab: 'annual', url: `/page?view=${view}` });
                await settle();
            }
            assert.equal(page.content.innerHTML, `<p>${view}</p>`);
            assert.equal(window.location.href, `http://localhost/page?view=${view}`);
        }

        assert.deepEqual(history.moves, [-1, -1, -1, 1, 1, 1]);
        assert.equal(window.history.state._serverTabsIndex, 4);
        assert.equal(calls.length, 6, 'The two guard entries are skipped without fetching their duplicate view.');
    } finally {
        history.restore();
        restoreNetwork();
    }
});

test('Forward into a terminal dirty guard stays on its view without confirmation or stepping beyond the stack', async () => {
    const calls = stubNetwork();
    const history = installManagedHistoryStack();
    let allowed = true;
    let guardCalls = 0;
    try {
        const page = setup({
            managedHistory: true,
            cacheTtlMs: 0,
            beforeNavigate: () => { guardCalls++; return allowed; },
        });
        history.guard(page.selector);
        const navigation = window.AdasiServerTabs.navigate(page.selector, '/page?view=b');
        await settle();
        calls[0].respond({ html: '<input value="b retained">', tab: 'annual', url: '/page?view=b' });
        await navigation;
        history.guard(page.selector);

        window.history.go(-1);
        await settle();
        calls[1].respond({ html: '<p>a</p>', tab: 'annual', url: '/page?view=a' });
        await settle();
        window.history.go(1);
        await settle();
        calls[2].respond({ html: '<input value="b retained">', tab: 'annual', url: '/page?view=b' });
        await settle();

        const priorGuardCalls = guardCalls;
        allowed = false;
        window.history.go(1);
        await settle();

        assert.deepEqual(history.moves, [-1, -1, 1, 1]);
        assert.equal(guardCalls, priorGuardCalls, 'Reaching the same view through Forward is not a leave operation.');
        assert.equal(calls.length, 3);
        assert.equal(history.position, history.entries.length - 1);
        assert.equal(window.history.state._serverTabsIndex, 3);
        assert.equal(window.location.href, 'http://localhost/page?view=b');
        assert.equal(page.content.innerHTML, '<input value="b retained">');

        // Its physical position must still be remembered, so a subsequent rejected Back restores this guard.
        window.history.go(-1);
        await settle();
        assert.deepEqual(history.moves, [-1, -1, 1, 1, -1, 1]);
        assert.equal(history.position, history.entries.length - 1);
        assert.equal(calls.length, 3);
    } finally {
        history.restore();
        restoreNetwork();
    }
});

test('a failed managed Back restores its original physical position before notifying the page error hook', async () => {
    const calls = stubNetwork();
    const history = installManagedHistoryStack();
    const originalConsoleError = console.error;
    const failures = [];
    console.error = () => {}; // The request watchdog intentionally produces a fetch failure below.
    try {
        const page = setup({
            managedHistory: true,
            cacheTtlMs: 0,
            beforeNavigate: () => true,
            onError: () => failures.push({
                position: history.position,
                index: window.history.state?._serverTabsIndex,
                url: window.location.href,
                html: page.content.innerHTML,
                busy: page.content.getAttribute('aria-busy'),
                pointerEvents: page.content.style.pointerEvents,
            }),
        });
        const navigation = window.AdasiServerTabs.navigate(page.selector, '/page?view=b');
        await settle();
        calls[0].respond({ html: '<input value="b unsaved">', tab: 'annual', url: '/page?view=b' });
        await navigation;
        history.guard(page.selector);
        const originalPosition = history.position;
        const originalIndex = window.history.state._serverTabsIndex;
        const originalUrl = window.location.href;

        window.history.go(-2);
        await settle();
        assert.equal(calls.length, 2);
        assert.equal(page.content.getAttribute('aria-busy'), 'true');
        const watchdog = timers.findLast((timer) => timer.ms === 30000 && !timer.cleared);
        assert.ok(watchdog);
        watchdog.fn();
        await settle();

        assert.deepEqual(history.moves, [-2, 2]);
        assert.deepEqual(failures, [{
            position: originalPosition,
            index: originalIndex,
            url: originalUrl,
            html: '<input value="b unsaved">',
            busy: null,
            pointerEvents: '',
        }], 'The page may resume dirty tracking only after the original URL and position have been restored.');
        assert.equal(page.content.innerHTML, '<input value="b unsaved">');
        assert.equal(page.content.getAttribute('aria-busy'), null);
        assert.equal(calls.length, 2, 'The failed Back must not swap content or retry another GET.');
    } finally {
        console.error = originalConsoleError;
        history.restore();
        restoreNetwork();
    }
});

test('MMT row click, Enter/Space delegation, error retry, and clearMmtSelection work without pushState', async () => {
    const calls = stubNetwork();
    const realDocQuery = globalThis.document.querySelector;
    const realWindowSelection = globalThis.window.getSelection;
    const realLocation = globalThis.window.location;
    const pushCalls = [];
    const realPushState = globalThis.window.history.pushState;
    const realCreateElement = globalThis.document.createElement;

    try {
        globalThis.window.location = { href: 'http://localhost/purchasing/purchase-orders', pathname: '/purchasing/purchase-orders', origin: 'http://localhost' };
        globalThis.window.getSelection = () => ({ toString: () => '' });
        globalThis.window.history.pushState = (...args) => pushCalls.push(args);

        const navEl = makeElement();
        const contentEl = makeElement({ innerHTML: '<p>empty prompt</p>' });
        const overlays = [];
        contentEl.appendChild = (child) => { overlays.push(child); return child; };
        contentEl.querySelector = (sel) => {
            if (sel.includes('.ui-dt-loading-bar')) return overlays.find((c) => c.className === 'ui-dt-loading-bar') ?? null;
            if (sel.includes('.ui-dt-loading-pill')) return overlays.find((c) => c.className === 'ui-dt-loading-pill') ?? null;
            return null;
        };

        const satListeners = {};
        const satEl = makeElement({
            id: 'sat-pane',
            hasAttribute: (name) => name === 'data-mmt-satellite',
            addEventListener: (type, fn) => { (satListeners[type] ??= []).push(fn); },
            dispatchEvent: (event) => { for (const fn of satListeners[event.type] ?? []) fn(event); return true; },
            querySelector: (sel) => (
                sel === '[data-server-tabs-nav]' ? navEl
                    : sel === '[data-server-tabs-content]' ? contentEl
                        : null
            ),
        });
        const refBadge = makeElement({ hidden: true });
        const refBar = makeElement({ hidden: true });
        let rowA;
        let rowB;
        const workspace = makeElement({
            dataset: { mmtSatelliteTarget: '#sat-pane' },
            querySelector: (sel) => (
                sel === '[data-mmt-active-ref]' ? refBadge
                    : sel === '[data-mmt-ref-bar]' ? refBar
                        : sel === '[data-mmt-satellite][data-server-tabs-container]' ? satEl
                            : null
            ),
            querySelectorAll: (sel) => (sel === 'tr[data-mmt-row-url].is-mmt-selected'
                ? [rowA, rowB].filter((r) => r.classList.contains('is-mmt-selected'))
                : []),
        });
        const masterPane = makeElement({
            querySelectorAll: (sel) => (sel === 'tr[data-mmt-row-url].is-mmt-selected'
                ? [rowA, rowB].filter((r) => r.classList.contains('is-mmt-selected'))
                : []),
        });
        rowA = makeElement({
            dataset: { mmtRowUrl: '/purchasing/purchase-orders/hashA/satellite', mmtRowRef: 'PO-001' },
            closest: (sel) => (sel === '[data-mmt-workspace]' ? workspace : sel === '[data-mmt-master-pane]' ? masterPane : sel === 'tr[data-mmt-row-url]' ? rowA : null),
        });
        rowB = makeElement({
            dataset: { mmtRowUrl: '/purchasing/purchase-orders/hashB/satellite', mmtRowRef: 'PO-002' },
            closest: (sel) => (sel === '[data-mmt-workspace]' ? workspace : sel === '[data-mmt-master-pane]' ? masterPane : sel === 'tr[data-mmt-row-url]' ? rowB : null),
        });

        containers.set('#sat-pane', satEl);
        globalThis.document.querySelector = (sel) => (
            sel === '#sat-pane' ? satEl
                : sel === '#mmt-ws' ? workspace
                    : realDocQuery(sel)
        );
        globalThis.document.createElement = () => {
            const el = makeElement({ children: [] });
            el.appendChild = (child) => { el.children.push(child); return child; };
            el.querySelector = () => ({});
            return el;
        };

        window.AdasiServerTabs.init('#sat-pane');

        const childButton = {
            closest: (sel) => (sel === 'tr[data-mmt-row-url]' ? rowA : sel.includes('button') ? childButton : null),
        };
        const cellTarget = {
            closest: (sel) => (sel === 'tr[data-mmt-row-url]' ? rowA : null),
        };

        // Clicking an inner button must not hijack MMT selection.
        globalThis.document.dispatchEvent({ type: 'click', target: childButton, defaultPrevented: false });
        assert.equal(calls.length, 0);

        // Clicking row cell activates MMT and loads satellite without pushState.
        globalThis.document.dispatchEvent({ type: 'click', target: cellTarget, defaultPrevented: false });
        assert.equal(calls.length, 1);
        assert.equal(calls[0].url, 'http://localhost/purchasing/purchase-orders/hashA/satellite');
        assert.equal(calls[0].options.headers['X-Adasi-Server-Tabs'], '1');
        assert.equal(rowA.classList.contains('is-mmt-selected'), true);
        assert.equal(rowA.getAttribute('aria-selected'), 'true');
        assert.equal(refBadge.textContent, 'PO-001');
        assert.equal(refBadge.hidden, false);

        calls[0].respond({ html: '<p>PO-001 details</p>', nav: '<a>Items</a>', tab: 'items', url: calls[0].url });
        await settle();
        assert.equal(contentEl.innerHTML, '<p>PO-001 details</p>');
        assert.equal(navEl.innerHTML, '<a>Items</a>');
        assert.equal(pushCalls.length, 0);

        // Pressing Enter on row B switches selection and active badge.
        let keyPrevented = false;
        globalThis.document.dispatchEvent({
            type: 'keydown',
            key: 'Enter',
            target: rowB,
            defaultPrevented: false,
            preventDefault() { keyPrevented = true; },
        });
        assert.equal(keyPrevented, true);
        assert.equal(calls.length, 2);
        assert.equal(rowA.classList.contains('is-mmt-selected'), false);
        assert.equal(rowB.classList.contains('is-mmt-selected'), true);
        assert.equal(refBadge.textContent, 'PO-002');
        calls[1].respond({ html: '<p>PO-002 details</p>', nav: '<a>Items</a>', tab: 'items', url: calls[1].url });
        await settle();

        // clearMmtSelection clears highlight, badge, nav, and restores initial prompt.
        window.AdasiServerTabs.clearMmtSelection('#mmt-ws');
        assert.equal(rowB.classList.contains('is-mmt-selected'), false);
        assert.equal(rowB.getAttribute('aria-selected'), 'false');
        assert.equal(refBadge.hidden, true);
        assert.equal(navEl.innerHTML, '');
        assert.equal(contentEl.innerHTML, '<p>empty prompt</p>');

        // Network failure inside [data-mmt-satellite] renders accessible [role="alert"] and allows retry.
        const realConsoleError = console.error;
        console.error = () => {};
        const appended = [];
        contentEl.appendChild = (child) => {
            appended.push(child);
            overlays.push(child);
            return child;
        };
        try {
            globalThis.fetch = async () => ({ ok: false, status: 500 });
            await window.AdasiServerTabs.navigate('#sat-pane', 'http://localhost/purchasing/purchase-orders/hashFail/satellite', { pushHistory: false });
            const alertBox = appended.find((node) => node.getAttribute('role') === 'alert');
            assert.ok(alertBox, 'failed MMT load renders an alert panel');
            const retryButton = alertBox.children.find((node) => node.getAttribute('data-mmt-retry-url'));
            assert.equal(retryButton?.getAttribute('data-mmt-retry-url'), 'http://localhost/purchasing/purchase-orders/hashFail/satellite');
        } finally {
            console.error = realConsoleError;
        }
    } finally {
        globalThis.document.querySelector = realDocQuery;
        globalThis.document.createElement = realCreateElement;
        globalThis.window.getSelection = realWindowSelection;
        globalThis.window.location = realLocation;
        globalThis.window.history.pushState = realPushState;
        restoreNetwork();
    }
});

test('sanitizeServerFragment preserves valid HTML application/json scripts, strips unsafe attributes, escapes angle brackets, and drops foreign-content or executable scripts', async () => {
    const calls = stubNetwork();
    const realDOMParser = globalThis.DOMParser;

    function makeNode(tag, attrs = {}, text = '', namespaceURI = 'http://www.w3.org/1999/xhtml', inForeign = false) {
        const attrMap = new Map(Object.entries(attrs));
        const node = {
            tagName: tag.toUpperCase(),
            namespaceURI,
            textContent: text,
            removed: false,
            get attributes() {
                return Array.from(attrMap.entries()).map(([name, value]) => ({ name, value }));
            },
            getAttribute: (name) => attrMap.get(name) ?? null,
            removeAttribute: (name) => attrMap.delete(name),
            closest: (sel) => (inForeign && sel.includes('svg') ? {} : null),
            remove() { this.removed = true; },
            serialize() {
                if (this.removed) return '';
                const a = Array.from(attrMap.entries()).map(([k, v]) => `${k}="${v}"`).join(' ');
                return `<${tag}${a ? ' ' + a : ''}>${this.textContent}</${tag}>`;
            },
        };
        return node;
    }

    globalThis.DOMParser = class {
        parseFromString() {
            const validJsonScript = makeNode(
                'script',
                { id: 'interSupplierChartPayload', type: 'application/json', 'data-json-config': '1', onload: 'evil()', onerror: 'evil2()' },
                '{"label":"</script><img src=x onerror=alert(1)>","total":500}'
            );
            const invalidJsonScript = makeNode('script', { type: 'application/json' }, '{not-valid-json');
            const executableScript = makeNode('script', { type: 'text/javascript' }, 'evilExec()');
            const svgForeignJsonScript = makeNode(
                'script',
                { type: 'application/json' },
                '{"x":"</script><img src=x onerror=evilSvg()>"}',
                'http://www.w3.org/2000/svg',
                true
            );
            const allScripts = [validJsonScript, invalidJsonScript, executableScript, svgForeignJsonScript];

            return {
                querySelectorAll: (sel) => {
                    if (sel.startsWith('script')) return allScripts.filter((n) => !n.removed);
                    return [];
                },
                body: {
                    querySelectorAll: () => [],
                    get innerHTML() {
                        return '<div>chart</div>' + allScripts.map((n) => n.serialize()).join('');
                    },
                },
            };
        }
    };

    try {
        const page = setup({ cacheTtlMs: 0 });
        page.click(makeTabLink('/page?tab=chart', 'chart'));
        calls[0].respond({ html: '<div>raw</div>', tab: 'chart', url: '/page?tab=chart' });
        await settle();

        const html = page.content.innerHTML;
        assert.equal(html.includes('id="interSupplierChartPayload"'), true, 'valid JSON config script is preserved');
        assert.equal(html.includes('onload='), false, 'event handler attributes on JSON script are stripped');
        assert.equal(html.includes('onerror="evil2()"'), false, 'onerror attribute on JSON script is stripped');
        assert.equal(html.includes('</script><img'), false, 'raw angle brackets inside JSON textContent are escaped to \\u003c');
        assert.equal(html.includes('\\u003c/script\\u003e'), true, 'closing script sequence is safely unicode-escaped');
        assert.equal(html.includes('evilExec()'), false, 'executable script is removed');
        assert.equal(html.includes('evilSvg()'), false, 'SVG foreign JSON script is removed');
    } finally {
        if (realDOMParser) globalThis.DOMParser = realDOMParser; else delete globalThis.DOMParser;
        restoreNetwork();
    }
});

test('server-tabs suppresses duplicate error toast on 401/419 session expiry and includes Retry action on genuine 500 failure', async () => {
    const realConsoleError = console.error;
    const realToast = globalThis.window.AdasiToast;
    const realSessionSync = globalThis.window.AdasiSessionSync;
    const toastCalls = [];
    const sessionResponses = [];
    console.error = () => {};
    globalThis.window.AdasiToast = {
        error: (message, options) => toastCalls.push({ message, options }),
    };
    globalThis.window.AdasiSessionSync = {
        handleActionResponse: (response) => sessionResponses.push(response.status),
        isSessionExpired: () => false,
    };

    try {
        stubNetwork();
        const page = setup({ cacheTtlMs: 0, timeoutMs: 8000 });
        page.container.id = page.selector.slice(1);

        // 1. 401 session expiry delegates to AdasiSessionSync without firing duplicate error toast.
        globalThis.fetch = async () => ({ ok: false, status: 401, redirected: false, url: 'http://localhost/page?tab=expired' });
        const expiredOk = await window.AdasiServerTabs.navigate(page.selector, '/page?tab=expired', { pushHistory: false });
        assert.equal(expiredOk, false);
        assert.deepEqual(sessionResponses, [401]);
        assert.equal(toastCalls.length, 0, 'must not show redundant error toast on 401 session expiry');

        // 2. Genuine 500 error displays error toast with actionable Retry button.
        globalThis.fetch = async () => ({ ok: false, status: 500, redirected: false, url: 'http://localhost/page?tab=err' });
        const failedOk = await window.AdasiServerTabs.navigate(page.selector, '/page?tab=err', { pushHistory: false });
        assert.equal(failedOk, false);
        assert.equal(toastCalls.length, 1);
        assert.equal(Array.isArray(toastCalls[0].options?.actions), true);
        assert.equal(typeof toastCalls[0].options.actions[0].onClick, 'function');
    } finally {
        console.error = realConsoleError;
        globalThis.window.AdasiToast = realToast;
        if (realSessionSync === undefined) delete globalThis.window.AdasiSessionSync;
        else globalThis.window.AdasiSessionSync = realSessionSync;
        restoreNetwork();
    }
});

test('server-tabs mounts busy state inside .ui-data-table__scroll when present and resets AdasiButton form state on completion and cache hit', async () => {
    const calls = stubNetwork();
    const realAdasiButton = globalThis.window.AdasiButton;
    const resetCalls = [];
    globalThis.window.AdasiButton = { resetForm: (form) => resetCalls.push(form) };

    const selector = `#harness${++nextId}`;
    const listeners = {};
    const scrollOverlays = [];
    const scrollHost = makeElement({
        appendChild: (child) => { scrollOverlays.push(child); return child; },
        querySelector: (sel) => {
            if (sel.includes('.ui-dt-loading-bar')) return scrollOverlays.find((c) => c.className === 'ui-dt-loading-bar') ?? null;
            if (sel.includes('.ui-dt-loading-pill')) return scrollOverlays.find((c) => c.className === 'ui-dt-loading-pill') ?? null;
            return null;
        },
    });
    const uiTable = makeElement({
        querySelector: (sel) => (sel === '.ui-data-table__scroll' ? scrollHost : null),
    });
    const content = makeElement({
        querySelectorAll: (sel) => (sel === '.ui-data-table' ? [uiTable] : []),
    });
    const elements = { '[data-server-tabs-content]': content };
    const container = makeElement({
        addEventListener: (type, handler) => { (listeners[type] ??= []).push(handler); },
        dispatchEvent: () => true,
        querySelector: (query) => elements[query] ?? null,
        querySelectorAll: () => [],
    });
    containers.set(selector, container);
    window.AdasiServerTabs.init(selector, { cacheTtlMs: 60000 });

    const hiddenTabInput = { value: 'review' };
    const form = makeElement({
        closest: (sel) => (sel === '[data-server-tabs-form]' ? form : null),
        hasAttribute: () => false,
        getAttribute: (name) => (name === 'action' ? '/page' : null),
        querySelector: (sel) => (sel === 'input[name="tab"]' ? hiddenTabInput : null),
    });
    const RealFormData = globalThis.FormData;
    globalThis.FormData = class { [Symbol.iterator]() { return [['q', 'audit']][Symbol.iterator](); } };

    try {
        // Warm cache for another tab ('other') first.
        const otherTabLink = makeTabLink('/page?tab=other', 'other');
        listeners.click.forEach((handler) => handler({ target: otherTabLink, preventDefault() {} }));
        await settle();
        calls[0].respond({ html: '<p>other tab</p>', tab: 'other', url: '/page?tab=other' });
        await settle();

        listeners.submit.forEach((handler) => handler({ target: form, preventDefault() {} }));
        await settle();

        assert.equal(calls.length, 2);
        assert.equal(scrollHost.classList.contains('is-loading'), true, 'table scroll host receives visual busy class');
        assert.equal(content.classList.contains('is-loading'), false, 'outer content/filter wrapper is not dimmed when scroll host exists');
        assert.equal(content.getAttribute('aria-busy'), 'true', 'outer semantic content still announces aria-busy');

        calls[1].respond({ html: '<p>filtered</p>', tab: 'review', url: '/page?q=audit' });
        await settle();

        assert.equal(scrollHost.classList.contains('is-loading'), false);
        assert.equal(content.getAttribute('aria-busy'), null);
        assert.equal(resetCalls.includes(form), true, 'AdasiButton.resetForm clears submit spinner after fetch');

        // Rapid switch to a still-cached tab while a second form submit is in flight must clear busy state AND reset activeForm.
        resetCalls.length = 0;
        listeners.submit.forEach((handler) => handler({ target: form, preventDefault() {} }));
        await settle();
        assert.equal(calls.length, 3, 'submitting filters invalidates current tab and starts fresh request');
        assert.equal(scrollHost.classList.contains('is-loading'), true);

        listeners.click.forEach((handler) => handler({ target: otherTabLink, preventDefault() {} }));
        await settle();
        assert.equal(calls.length, 3, 'cached tab switch replaces in-flight submit without new fetch');
        assert.equal(scrollHost.classList.contains('is-loading'), false);
        assert.equal(content.getAttribute('aria-busy'), null);
        assert.equal(resetCalls.includes(form), true, 'AdasiButton.resetForm clears previous submit spinner on cached tab switch');

        // Empty-state <x-ui.data-table :empty="true"> omits .ui-data-table__scroll: mount region mode on uiTable itself.
        const tableOverlays = [];
        uiTable.appendChild = (child) => { tableOverlays.push(child); return child; };
        uiTable.querySelector = (sel) => {
            if (sel.includes('.ui-dt-loading-bar')) return tableOverlays.find((c) => c.className === 'ui-dt-loading-bar') ?? null;
            if (sel.includes('.ui-dt-loading-pill')) return tableOverlays.find((c) => c.className === 'ui-dt-loading-pill') ?? null;
            return null;
        };
        listeners.submit.forEach((handler) => handler({ target: form, preventDefault() {} }));
        await settle();
        assert.equal(uiTable.classList.contains('is-loading'), true);
        assert.equal(uiTable.getAttribute('data-loading-mode'), 'region');
        assert.equal(content.getAttribute('aria-busy'), 'true');
        calls[3].respond({ html: '<p>recovered</p>', tab: 'review', url: '/page?q=audit' });
        await settle();
        assert.equal(uiTable.classList.contains('is-loading'), false);
        assert.equal(uiTable.getAttribute('data-loading-mode'), null);
    } finally {
        if (RealFormData) globalThis.FormData = RealFormData;
        if (realAdasiButton === undefined) delete globalThis.window.AdasiButton;
        else globalThis.window.AdasiButton = realAdasiButton;
        restoreNetwork();
    }
});

test('server-tabs closes open dialogs/drawers and releases overlay modality before swapping DOM content', async () => {
    const calls = stubNetwork();
    const realOverlayModality = globalThis.window.AdasiOverlayModality;
    const realDispatch = globalThis.window.dispatchEvent;
    const dispatchedEvents = [];
    const releasedContainers = [];
    globalThis.window.AdasiOverlayModality = {
        releaseWithin: (target) => releasedContainers.push(target),
    };
    globalThis.window.dispatchEvent = (event) => {
        dispatchedEvents.push(event);
        return realDispatch.call(globalThis.window, event);
    };

    try {
        const dialogNode = makeElement({ dataset: { uiDialog: 'historical-quotation-dialog' } });
        const drawerNode = makeElement({ dataset: { uiDrawer: 'sample-drawer' } });
        const page = setup({ cacheTtlMs: 0 });
        page.content.querySelectorAll = (sel) => {
            if (sel === '[data-ui-dialog]') return [dialogNode];
            if (sel === '[data-ui-drawer]') return [drawerNode];
            return [];
        };

        const nav = window.AdasiServerTabs.navigate(page.selector, '/page?tab=inter-supplier', { pushHistory: false });
        await settle();
        calls[0].respond({ html: '<p>new tab</p>', tab: 'inter-supplier', url: '/page?tab=inter-supplier' });
        await nav;

        assert.equal(
            dispatchedEvents.some((e) => e.type === 'close-ui-dialog' && e.detail?.name === 'historical-quotation-dialog' && e.detail?.restoreFocus === false),
            true,
            'must close nested dialogs before DOM swap with restoreFocus: false',
        );
        assert.equal(
            dispatchedEvents.some((e) => e.type === 'close-ui-drawer' && e.detail?.name === 'sample-drawer' && e.detail?.restoreFocus === false),
            true,
            'must close nested drawers before DOM swap with restoreFocus: false',
        );
        assert.deepEqual(releasedContainers, [page.content], 'must call AdasiOverlayModality.releaseWithin on swapped content');
    } finally {
        globalThis.window.dispatchEvent = realDispatch;
        if (realOverlayModality === undefined) delete globalThis.window.AdasiOverlayModality;
        else globalThis.window.AdasiOverlayModality = realOverlayModality;
        restoreNetwork();
    }
});

test('server-tabs invokes onError when a 401 session-expired response aborts tab swap so callers release inert locks', async () => {
    const realSessionSync = globalThis.window.AdasiSessionSync;
    const errorCalls = [];
    globalThis.window.AdasiSessionSync = { handleActionResponse: () => {} };

    try {
        stubNetwork();
        const page = setup({
            cacheTtlMs: 0,
            onError: (err) => errorCalls.push(err),
        });
        globalThis.fetch = async () => ({ ok: false, status: 401, redirected: false, url: 'http://localhost/page?tab=annual' });

        const ok = await window.AdasiServerTabs.navigate(page.selector, '/page?tab=annual', { pushHistory: false });
        assert.equal(ok, false);
        assert.equal(errorCalls.length, 1, '401 session expiry must call onError so callers like exchange-rates clear inert');
    } finally {
        if (realSessionSync === undefined) delete globalThis.window.AdasiSessionSync;
        else globalThis.window.AdasiSessionSync = realSessionSync;
        restoreNetwork();
    }
});

test('server-tabs preserves window scrollY on tab switches and applies valid token classes to active pill tabs', async () => {
    const calls = stubNetwork();
    const scrollCalls = [];
    const origScrollY = Object.getOwnPropertyDescriptor(globalThis.window, 'scrollY');
    const origScrollTo = globalThis.window.scrollTo;
    globalThis.window.scrollY = 420;
    globalThis.window.scrollTo = (arg1, arg2) => scrollCalls.push({ arg1, arg2 });

    const badge = makeElement();
    const tabA = makeTabLink('/page?tab=a', 'a');
    tabA.querySelector = (sel) => (sel.includes('tw:rounded-full') ? badge : null);
    const tabB = makeTabLink('/page?tab=b', 'b');
    const badgeB = makeElement();
    tabB.querySelector = (sel) => (sel.includes('tw:rounded-full') ? badgeB : null);

    try {
        const page = setup({ cacheTtlMs: 0 }, [tabA, tabB]);

        page.click(tabB);
        calls[0].respond({ html: '<p>tab b</p>', tab: 'b', url: '/page?tab=b' });
        await settle();

        assert.equal(scrollCalls.length, 1, 'tab switch must restore vertical scroll position');
        assert.deepEqual(scrollCalls[0].arg1, { top: 420, behavior: 'instant' });
        assert.equal(tabB.classList.contains('tw:shadow-xs'), true, 'active pill tab must use valid tw:shadow-xs utility');
        assert.equal(tabB.classList.contains('tw-shadow-xs'), false, 'active pill tab must not use broken tw-shadow-xs typo');
        assert.equal(badgeB.classList.contains('tw:text-primary-foreground'), true, 'active tab badge must use semantic primary-foreground text token');
        assert.equal(badgeB.classList.contains('tw:text-white'), false, 'active tab badge must not hardcode tw:text-white');
    } finally {
        if (origScrollY) Object.defineProperty(globalThis.window, 'scrollY', origScrollY);
        else delete globalThis.window.scrollY;
        if (origScrollTo === undefined) delete globalThis.window.scrollTo;
        else globalThis.window.scrollTo = origScrollTo;
        restoreNetwork();
    }
});

test('bootServerTabs honors data-server-tabs-prefetch="false", click aborts in-flight prefetch + dispatches loading event, and cache normalizes _embed=1', async () => {
    const calls = stubNetwork();
    const origQueryAll = globalThis.document.querySelectorAll;

    try {
        // 1. data-server-tabs-prefetch="false" disables speculative hover prefetch during bootServerTabs
        const selector = `#prefetchOff${++nextId}`;
        const listeners = {};
        const content = makeElement();
        const container = makeElement({
            id: selector.slice(1),
            dataset: { serverTabsPrefetch: 'false' },
            addEventListener: (type, handler) => { (listeners[type] ??= []).push(handler); },
            dispatchEvent: () => true,
            querySelector: (q) => (q === '[data-server-tabs-content]' ? content : null),
            querySelectorAll: () => [],
        });
        container.setAttribute('data-server-tabs-prefetch', 'false');
        containers.set(selector, container);
        globalThis.document.querySelectorAll = (q) => (q === '[data-server-tabs-container]' ? [container] : []);

        window.AdasiServerTabs.boot();
        const hoveredLink = makeTabLink('/page?tab=vs-best&_embed=1', 'vs-best');
        listeners.pointerenter.forEach((handler) => handler({ target: hoveredLink }));
        assert.equal(timers.filter((t) => t.ms === 60 && !t.cleared).length, 0, 'container opted out of hover prefetch');

        // 2. Explicit click aborts active speculativePrefetch and emits adasi:server-tabs:loading before fetch
        const dispatched = [];
        const page = setup();
        page.container.dispatchEvent = (event) => {
            dispatched.push(event);
            return true;
        };

        page.hover(makeTabLink('/page?tab=heavy', 'heavy'));
        const debounce = timers.find((t) => t.ms === 60 && !t.cleared);
        debounce.fn();
        await settle();
        assert.equal(calls.length, 1);
        assert.equal(calls[0].options.headers['X-Adasi-Prefetch'], '1');

        page.click(makeTabLink('/page?tab=target&_embed=1', 'target'));
        assert.equal(calls[0].options.signal.aborted, true, 'explicit tab click aborts any in-flight speculative prefetch');
        assert.equal(dispatched.some((evt) => evt.type === 'adasi:server-tabs:loading'), true, 'must announce loading start so pages can abort active XHRs');
        assert.equal(calls.length, 2);

        // 3. Cache normalized without _embed=1 hits when revisiting without _embed=1
        calls[1].respond({ html: '<p>target</p>', tab: 'target', url: '/page?tab=target' });
        await settle();
        page.click(makeTabLink('/page?tab=target', 'target'));
        await settle();
        assert.equal(calls.length, 2, 'cached fragment for _embed=1 URL matches non-embed URL');
    } finally {
        globalThis.document.querySelectorAll = origQueryAll;
        restoreNetwork();
    }
});

test('server-tabs intercepts data-server-tabs-reset inside content, leaves external reset links alone, and uses region loading when scroll table is hidden on mobile', async () => {
    const calls = stubNetwork();

    try {
        const selector = `#harness${++nextId}`;
        const listeners = {};
        const hiddenTabInput = { value: 'pending' };
        const form = makeElement({
            querySelector: (sel) => (sel === 'input[name="tab"]' ? hiddenTabInput : null),
        });
        const hiddenScrollHost = makeElement({
            getBoundingClientRect: () => ({ width: 0, height: 0, top: 0, left: 0, bottom: 0, right: 0 }),
        });
        const uiTableOverlays = [];
        const uiTable = makeElement({
            appendChild: (child) => { uiTableOverlays.push(child); return child; },
            querySelector: (sel) => {
                if (sel === '.ui-data-table__scroll') return hiddenScrollHost;
                if (sel.includes('.ui-dt-loading-bar')) return uiTableOverlays.find((c) => c.className === 'ui-dt-loading-bar') ?? null;
                if (sel.includes('.ui-dt-loading-pill')) return uiTableOverlays.find((c) => c.className === 'ui-dt-loading-pill') ?? null;
                return null;
            },
        });
        const content = makeElement({
            querySelectorAll: (sel) => (sel === '.ui-data-table' ? [uiTable] : []),
        });
        const elements = {
            '[data-server-tabs-content]': content,
            '[data-server-tabs-form]': form,
        };
        const container = makeElement({
            addEventListener: (type, handler) => { (listeners[type] ??= []).push(handler); },
            dispatchEvent: () => true,
            querySelector: (q) => elements[q] ?? null,
            querySelectorAll: () => [],
        });
        containers.set(selector, container);
        window.AdasiServerTabs.init(selector, { cacheTtlMs: 60000 });

        // Prime cache for '/page?tab=pending' so reset must invalidate 'pending' cache before fetching.
        const pendingTab = makeTabLink('/page?tab=pending', 'pending');
        listeners.click.forEach((handler) => handler({ target: pendingTab, button: 0, defaultPrevented: false, preventDefault() {} }));
        calls[0].respond({ html: '<p>initial pending</p>', tab: 'pending', url: '/page?tab=pending' });
        await settle();

        // External reset link outside [data-server-tabs-content] (e.g., drp/paid external filter bar) is untouched.
        const externalReset = makeElement({
            getAttribute: (name) => (name === 'href' ? '/page?tab=pending' : null),
            closest: (sel) => (sel === '[data-server-tabs-reset]' ? externalReset : null),
        });
        let externalPrevented = false;
        listeners.click.forEach((handler) => handler({
            target: externalReset,
            button: 0,
            defaultPrevented: false,
            preventDefault() { externalPrevented = true; },
        }));
        assert.equal(calls.length, 1, 'external reset link outside [data-server-tabs-content] must not trigger ServerTabs fetch');
        assert.equal(externalPrevented, false, 'external reset link keeps default navigation');

        // Reset link inside [data-server-tabs-content] is intercepted, invalidates tab cache, and uses uiTable region loading on mobile.
        const innerReset = makeElement({
            getAttribute: (name) => (name === 'href' ? '/page?tab=pending' : null),
            closest: (sel) => (sel === '[data-server-tabs-reset]' ? innerReset : sel === '[data-server-tabs-content]' ? content : null),
        });
        let innerPrevented = false;
        listeners.click.forEach((handler) => handler({
            target: innerReset,
            button: 0,
            defaultPrevented: false,
            preventDefault() { innerPrevented = true; },
        }));
        await settle();

        assert.equal(innerPrevented, true, 'reset link inside [data-server-tabs-content] prevents full page reload');
        assert.equal(calls.length, 2, 'tab cache invalidated so clicking reset always fetches fresh list');
        assert.equal(calls[1].options.headers['X-Adasi-Server-Tabs'], '1');
        assert.equal(uiTable.classList.contains('is-loading'), true, 'mobile hidden scroll table falls back to uiTable region busy host');
        assert.equal(uiTable.getAttribute('data-loading-mode'), 'region');
        assert.equal(hiddenScrollHost.classList.contains('is-loading'), false, 'hidden scroll host is not used for busy overlay');

        calls[1].respond({ html: '<p>reset list</p>', tab: 'pending', url: '/page?tab=pending' });
        await settle();
        assert.equal(uiTable.classList.contains('is-loading'), false);
        assert.equal(content.innerHTML, '<p>reset list</p>');
    } finally {
        restoreNetwork();
    }
});

test('AdasiServerTabs resolves projected Infor Context URLs back to internal URLs on click and prefetch', async () => {
    const { projectPortalLink } = await import('../../resources/js/portal-context-url.js');
    const origin = 'http://localhost';
    const appUuid = '934f47ee-06a4-4f2d-a619-e7cf35e9d91b';
    const prevOrigin = globalThis.window.location.origin;
    const prevConfig = globalThis.window.AdasiWorkspaceShellConfig;
    const contextLinks = {
        enabled: true,
        linkProjection: true,
        appUuid,
        basePath: '',
        pathPrefix: '/v1/ADSI_DEV',
        sessionMap: [
            {
                action: 'fingaad000m000',
                route: 'finance.ga-claims.advances.index',
                logicalId: 'lid://adasi.portal.finance',
                pathTemplate: '/v1/ADSI_DEV/finance/ga-claims/advances',
                params: [],
                queryAllowlist: ['queue', 'q', 'page'],
                hashedKeys: [],
                description: 'Advance Payment Monitoring',
            },
        ],
        resourceMap: [],
    };
    globalThis.window.location.origin = origin;
    globalThis.window.AdasiWorkspaceShellConfig = { contextLinks };

    const rawTabUrl = `${origin}/v1/ADSI_DEV/finance/ga-claims/advances?queue=awaiting_shortfall_payment&q=MEDI`;
    const projectedTabUrl = projectPortalLink(rawTabUrl, origin, contextLinks);
    assert.ok(projectedTabUrl?.includes('favoriteContext='), 'test fixture URL should be projected');

    const calls = stubNetwork();
    try {
        const page = setup({ cacheTtlMs: 0 });
        const tabLink = makeTabLink(projectedTabUrl, 'awaiting_shortfall_payment');
        page.click(tabLink);
        await settle();

        assert.equal(calls.length, 1);
        assert.equal(
            calls[0].url,
            `${origin}/v1/ADSI_DEV/finance/ga-claims/advances?q=MEDI&queue=awaiting_shortfall_payment`,
            'ServerTabs click must fetch resolved internal controller URL, not portal.page'
        );
        assert.equal(calls[0].options.headers['X-Adasi-Server-Tabs'], '1');

        calls[0].respond({ html: '<p>shortfall queue</p>', tab: 'awaiting_shortfall_payment', url: calls[0].url });
        await settle();
        assert.equal(page.content.innerHTML, '<p>shortfall queue</p>');

        // Hover prefetch also resolves projected context URL to internal controller URL
        const prefetchPage = setup({ cacheTtlMs: 30000 });
        const prefetchLink = makeTabLink(projectedTabUrl, 'awaiting_shortfall_payment');
        prefetchPage.hover(prefetchLink);
        timers.filter((t) => !t.cleared && t.ms === 60).forEach((t) => t.fn());
        await settle();
        assert.equal(calls.length, 2);
        assert.equal(
            calls[1].url,
            `${origin}/v1/ADSI_DEV/finance/ga-claims/advances?q=MEDI&queue=awaiting_shortfall_payment`,
            'ServerTabs prefetch must fetch resolved internal controller URL'
        );
        assert.equal(calls[1].options.headers['X-Adasi-Prefetch'], '1');
        calls[1].respond({ html: '<p>prefetched</p>', tab: 'awaiting_shortfall_payment', url: calls[1].url });
        await settle();
    } finally {
        restoreNetwork();
        globalThis.window.location.origin = prevOrigin;
        if (prevConfig === undefined) delete globalThis.window.AdasiWorkspaceShellConfig;
        else globalThis.window.AdasiWorkspaceShellConfig = prevConfig;
    }
});

test('server-tabs destroys existing AG Grid instances before swapping content and boots newly injected AG Grids after swap', async () => {
    const calls = stubNetwork();
    const prevAgGrid = globalThis.window.AdasiAgGrid;
    const events = [];
    const oldGridA = makeElement({ id: 'oldGridA' });
    const oldGridB = makeElement({ id: 'oldGridB' });
    const newGrid = makeElement({ id: 'newGrid' });

    globalThis.window.AdasiAgGrid = {
        destroy: (el) => events.push({ type: 'destroy', el }),
        boot: (root) => events.push({ type: 'boot', root }),
    };

    try {
        const page = setup({ cacheTtlMs: 0 });
        let swapped = false;
        const origQueryAll = page.content.querySelectorAll;
        const origQuery = page.content.querySelector;

        page.content.querySelectorAll = (sel) => {
            if (sel === '[data-adasi-ag-grid]') {
                return swapped ? [newGrid] : [oldGridA, oldGridB];
            }
            return origQueryAll(sel);
        };
        page.content.querySelector = (sel) => {
            if (sel === '[data-adasi-ag-grid]') {
                return swapped ? newGrid : oldGridA;
            }
            return origQuery(sel);
        };
        Object.defineProperty(page.content, 'innerHTML', {
            configurable: true,
            get() { return this._html ?? ''; },
            set(val) {
                events.push({ type: 'swap', val });
                swapped = true;
                this._html = val;
            },
        });

        const nav = window.AdasiServerTabs.navigate(page.selector, '/finance/master-invoices?payment_status=PAID', { pushHistory: false });
        await settle();
        calls[0].respond({
            html: '<section data-adasi-ag-grid id="newGrid"></section>',
            tab: 'PAID',
            url: '/finance/master-invoices?payment_status=PAID',
        });
        await nav;

        assert.deepEqual(
            events.map((e) => e.type),
            ['destroy', 'destroy', 'swap', 'boot'],
            'must destroy all previous AG Grid instances before innerHTML swap and boot newly swapped grid after'
        );
        assert.equal(events[0].el, oldGridA);
        assert.equal(events[1].el, oldGridB);
        assert.equal(events[3].root, page.content);
    } finally {
        if (prevAgGrid === undefined) delete globalThis.window.AdasiAgGrid;
        else globalThis.window.AdasiAgGrid = prevAgGrid;
        restoreNetwork();
    }
});

test('MMT satellite error response destroys mounted local AG Grid before rendering alert', async () => {
    const calls = stubNetwork();
    const prevAgGrid = globalThis.window.AdasiAgGrid;
    const destroyed = [];
    const mountedSatelliteGrid = makeElement({ id: 'localPoSatelliteGrGrid' });

    globalThis.window.AdasiAgGrid = {
        destroy: (el) => destroyed.push(el),
        boot: () => {},
    };

    try {
        const page = setup({ cacheTtlMs: 0 });
        page.container.setAttribute('data-mmt-satellite', 'true');
        const origQueryAll = page.content.querySelectorAll;
        page.content.querySelectorAll = (sel) => (sel === '[data-adasi-ag-grid]' ? [mountedSatelliteGrid] : origQueryAll(sel));

        const nav = window.AdasiServerTabs.navigate(page.selector, '/finance/local-procurement/abc/satellite?tab=goods-receipts', { pushHistory: false });
        await settle();
        calls[0].failStatus(500);
        await nav;

        assert.deepEqual(destroyed, [mountedSatelliteGrid], 'mounted satellite local grid must be destroyed before error fallback clears DOM');
    } finally {
        if (prevAgGrid === undefined) delete globalThis.window.AdasiAgGrid;
        else globalThis.window.AdasiAgGrid = prevAgGrid;
        restoreNetwork();
    }
});

test('post-200 synchronous error inside updated listeners or onUpdated does not trigger AdasiToast.error or roll back active tab', async () => {
    const calls = stubNetwork();
    const realToast = globalThis.window.AdasiToast;
    const realDebug = globalThis.window.AdasiDebug;
    const toastCalls = [];
    const debugErrors = [];
    globalThis.window.AdasiToast = {
        error: (message, options) => toastCalls.push({ message, options }),
    };
    globalThis.window.AdasiDebug = {
        warn: () => {},
        error: (...args) => debugErrors.push(args),
    };

    const tabA = makeTabLink('/comparison/inter-supplier', 'inter-supplier');
    const tabB = makeTabLink('/comparison/historical', 'historical');
    tabA.setAttribute('aria-current', 'page');

    try {
        const page = setup({
            cacheTtlMs: 0,
            onUpdated: () => {
                throw new Error('chart init failure after 200 JSON');
            },
        }, [tabA, tabB]);

        page.click(tabB);
        calls[0].respond({ html: '<p>historical content</p>', tab: 'historical', url: '/comparison/historical' });
        await settle();

        assert.equal(toastCalls.length, 0, 'post-200 listener/onUpdated exception must NOT emit false Action could not be completed toast');
        assert.equal(tabB.getAttribute('aria-current'), 'page', 'successfully swapped active tab must NOT roll back on post-swap callback error');
        assert.equal(tabA.getAttribute('aria-current'), null);
        assert.equal(debugErrors.length, 1, 'post-200 applyData error should still be logged to AdasiDebug');

        // Also test listener on container throwing during adasi:server-tabs:updated.
        const page2 = setup({ cacheTtlMs: 0 }, [tabA, tabB]);
        const origDispatch = page2.container.dispatchEvent;
        page2.container.dispatchEvent = (evt) => {
            if (evt.type === 'adasi:server-tabs:updated') {
                throw new Error('listener threw on updated event');
            }
            return origDispatch(evt);
        };
        const nav2 = window.AdasiServerTabs.navigate(page2.selector, '/comparison/vs-best', { pushHistory: false });
        await settle();
        calls[1].respond({ html: '<p>vs-best content</p>', tab: 'vs-best', url: '/comparison/vs-best' });
        const result2 = await nav2;
        assert.equal(result2, true);
        assert.equal(toastCalls.length, 0, 'adasi:server-tabs:updated listener throw must NOT trigger AdasiToast.error');
        assert.equal(page2.content.innerHTML, '<p>vs-best content</p>');
    } finally {
        globalThis.window.AdasiToast = realToast;
        if (realDebug === undefined) delete globalThis.window.AdasiDebug;
        else globalThis.window.AdasiDebug = realDebug;
        restoreNetwork();
    }
});

test('retryBtn, form submit, and popstate resolve projected favoriteContext URLs before fetching', async () => {
    const { projectPortalLink } = await import('../../resources/js/portal-context-url.js');
    const origin = 'http://localhost';
    const appUuid = '934f47ee-06a4-4f2d-a619-e7cf35e9d91b';
    const prevOrigin = globalThis.window.location.origin;
    const prevHref = globalThis.window.location.href;
    const prevConfig = globalThis.window.AdasiWorkspaceShellConfig;
    const contextLinks = {
        enabled: true,
        linkProjection: true,
        appUuid,
        basePath: '',
        pathPrefix: '/v1/ADSI_DEV',
        sessionMap: [
            {
                action: 'purcmpis00m000',
                route: 'purchasing.comparison.inter-supplier',
                logicalId: 'lid://adasi.portal.purchasing',
                pathTemplate: '/v1/ADSI_DEV/purchasing/comparison/inter-supplier',
                params: [],
                queryAllowlist: ['currency', 'pr_id'],
                hashedKeys: ['pr_id'],
                description: 'Inter-Supplier Comparison',
            },
            {
                action: 'purcmphs00m000',
                route: 'purchasing.comparison.historical',
                logicalId: 'lid://adasi.portal.purchasing',
                pathTemplate: '/v1/ADSI_DEV/purchasing/comparison/historical',
                params: [],
                queryAllowlist: ['currency', 'material_name'],
                hashedKeys: [],
                description: 'Historical Price Comparison',
            },
        ],
        resourceMap: [],
    };
    globalThis.window.location.origin = origin;
    globalThis.window.AdasiWorkspaceShellConfig = { contextLinks };

    const rawHistUrl = `${origin}/v1/ADSI_DEV/purchasing/comparison/historical?currency=USD`;
    const projectedHistUrl = projectPortalLink(rawHistUrl, origin, contextLinks);
    const rawInterAction = `${origin}/v1/ADSI_DEV/purchasing/comparison/inter-supplier`;
    const projectedInterAction = projectPortalLink(rawInterAction, origin, contextLinks);
    assert.ok(projectedHistUrl?.includes('favoriteContext='));
    assert.ok(projectedInterAction?.includes('favoriteContext='));

    const calls = stubNetwork();
    const RealFormData = globalThis.FormData;
    globalThis.FormData = class { [Symbol.iterator]() { return [['currency', 'USD']][Symbol.iterator](); } };

    try {
        const page = setup({ cacheTtlMs: 0 });

        // 1. retryBtn resolves projected URL
        const retryBtn = makeElement({
            getAttribute: (name) => (name === 'data-mmt-retry-url' ? projectedHistUrl : null),
            closest: (sel) => (sel === '[data-mmt-retry-url]' ? retryBtn : null),
        });
        page.click(retryBtn);
        await settle();
        assert.equal(calls[0].url, rawHistUrl, 'retryBtn must resolve projected URL before fetch');
        calls[0].respond({ html: '<p>retry ok</p>', tab: 'historical', url: rawHistUrl });
        await settle();

        // 2. form action resolves projected URL
        const form = makeElement({
            closest: (sel) => (sel === '[data-server-tabs-form]' ? form : null),
            hasAttribute: () => false,
            getAttribute: (name) => (name === 'action' ? projectedInterAction : null),
            querySelector: () => null,
        });
        page.submit(form);
        await settle();
        assert.equal(calls[1].url, `${rawInterAction}?currency=USD`, 'form submit must resolve projected action URL before fetch');
        calls[1].respond({ html: '<p>form ok</p>', tab: 'inter-supplier', url: `${rawInterAction}?currency=USD` });
        await settle();

        // 3. popstate resolves projected window.location.href
        globalThis.window.location.href = projectedHistUrl;
        globalThis.window.dispatchEvent({
            type: 'popstate',
            state: { _serverTabs: page.selector, url: projectedHistUrl },
        });
        await settle();
        assert.equal(calls[2].url, rawHistUrl, 'popstate must resolve projected window.location.href before fetch');
        calls[2].respond({ html: '<p>pop ok</p>', tab: 'historical', url: rawHistUrl });
        await settle();
    } finally {
        if (RealFormData) globalThis.FormData = RealFormData;
        globalThis.window.location.origin = prevOrigin;
        globalThis.window.location.href = prevHref;
        if (prevConfig === undefined) delete globalThis.window.AdasiWorkspaceShellConfig;
        else globalThis.window.AdasiWorkspaceShellConfig = prevConfig;
        restoreNetwork();
    }
});

test('HTTP 200 HTML response fails response.json(), shows toast without caching HTML garbage, and allows clean retry', async () => {
    const calls = stubNetwork();
    const realConsoleError = console.error;
    const realToast = globalThis.window.AdasiToast;
    const toastCalls = [];
    console.error = () => {};
    globalThis.window.AdasiToast = {
        error: (message, options) => toastCalls.push({ message, options }),
    };

    try {
        const page = setup({ cacheTtlMs: 60000 });
        globalThis.fetch = async () => ({
            ok: true,
            status: 200,
            redirected: false,
            url: 'http://localhost/comparison/historical',
            json: async () => {
                throw new SyntaxError("Unexpected token '<'");
            },
        });

        const firstResult = await window.AdasiServerTabs.navigate(page.selector, '/comparison/historical', { pushHistory: false });
        assert.equal(firstResult, false);
        assert.equal(toastCalls.length, 1);

        // Subsequent retry with valid 200 JSON must actually fetch (not serve corrupt cache) and succeed.
        let retryFetchCount = 0;
        globalThis.fetch = async () => {
            retryFetchCount += 1;
            return {
                ok: true,
                status: 200,
                redirected: false,
                url: 'http://localhost/comparison/historical',
                json: async () => ({ html: '<p>recovered ok</p>', tab: 'historical', url: '/comparison/historical' }),
            };
        };
        const retryResult = await window.AdasiServerTabs.navigate(page.selector, '/comparison/historical', { pushHistory: false });
        assert.equal(retryResult, true);
        assert.equal(retryFetchCount, 1);
        assert.equal(page.content.innerHTML, '<p>recovered ok</p>');
    } finally {
        console.error = realConsoleError;
        globalThis.window.AdasiToast = realToast;
        restoreNetwork();
    }
});

test('server fragment sanitizer strips dangerous tags, attributes, and schemes in fallback and DOMParser modes', async () => {
    const calls = stubNetwork();
    try {
        const page = setup();
        page.click(makeTabLink('/page?tab=xss1', 'xss1'));
        calls[0].respond({
            html: '<p onclick="evil()">Ok</p><style>body{display:none}</style><script>alert(1)</script><iframe srcdoc="<script>alert(2)</script>"></iframe><a href="data:image/svg+xml,<svg/>">bad</a>',
            tab: 'xss1',
            url: '/page?tab=xss1',
        });
        await settle();
        assert.equal(page.content.innerHTML.includes('<script'), false);
        assert.equal(page.content.innerHTML.includes('<style'), false);
        assert.equal(page.content.innerHTML.includes('<iframe'), false);
        assert.equal(page.content.innerHTML.includes('onclick='), false);
        assert.equal(page.content.innerHTML.includes('srcdoc='), false);
        assert.equal(page.content.innerHTML.includes('data:image/svg+xml'), false);
        assert.equal(page.content.innerHTML.includes('Ok'), true);

        const prevDOMParser = globalThis.DOMParser;
        const removedNodes = [];
        const removedAttrs = [];
        globalThis.DOMParser = class FakeDOMParser {
            parseFromString() {
                const styleNode = { tagName: 'STYLE', remove: () => removedNodes.push('STYLE') };
                const svgLink = {
                    attributes: [
                        { name: 'href', value: 'data:image/svg+xml,<svg onload=alert(1)>' },
                        { name: 'srcdoc', value: '<p>x</p>' },
                        { name: 'formaction', value: 'javascript:alert(1)' },
                        { name: 'onclick', value: 'alert(1)' },
                    ],
                    removeAttribute: (name) => removedAttrs.push(name),
                };
                const safeLink = {
                    attributes: [{ name: 'href', value: '/purchasing/dashboard' }],
                    removeAttribute: (name) => removedAttrs.push(`safe:${name}`),
                };
                const body = {
                    innerHTML: '<a href="/purchasing/dashboard">Safe</a>',
                    querySelectorAll: () => [svgLink, safeLink],
                };
                return {
                    body,
                    querySelectorAll: (sel) => (sel.includes('style') ? [styleNode] : []),
                };
            }
        };
        try {
            page.click(makeTabLink('/page?tab=xss2', 'xss2'));
            calls[1].respond({ html: '<p>parsed</p>', tab: 'xss2', url: '/page?tab=xss2' });
            await settle();
            assert.deepEqual(removedNodes, ['STYLE']);
            assert.deepEqual(removedAttrs, ['href', 'srcdoc', 'formaction', 'onclick']);
            assert.equal(page.content.innerHTML, '<a href="/purchasing/dashboard">Safe</a>');
        } finally {
            if (prevDOMParser === undefined) delete globalThis.DOMParser;
            else globalThis.DOMParser = prevDOMParser;
        }
    } finally {
        restoreNetwork();
    }
});
