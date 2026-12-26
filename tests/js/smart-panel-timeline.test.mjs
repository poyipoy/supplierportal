import test from 'node:test';
import assert from 'node:assert/strict';

import { initSmartPanel, normalizeTone, setElementHidden } from '../../resources/js/smart-panel.js';
import { createTimelineView } from '../../resources/js/smart-panel-timeline.js';

class Element extends EventTarget {
    constructor(tag = 'div', { id = '', hidden = false, dataset = {} } = {}) {
        super();
        this.tagName = tag.toUpperCase();
        this.id = id;
        this.hidden = hidden;
        this.dataset = { ...dataset };
        this.attributes = new Map();
        this.children = [];
        this.textContent = '';
        this.className = '';
        this.focused = false;
        this.offsetParent = {};
        this.selectors = new Map();
        const classes = new Set(hidden ? ['tw:hidden'] : []);
        this.classList = {
            add: (name) => classes.add(name),
            remove: (name) => classes.delete(name),
            toggle: (name, force) => (force ? classes.add(name) : classes.delete(name)),
            contains: (name) => classes.has(name),
        };
    }

    set innerHTML(value) { throw new Error(`innerHTML must not be used: ${value}`); }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.get(name) ?? null; }
    removeAttribute(name) { this.attributes.delete(name); }
    append(...nodes) { this.children.push(...nodes); }
    replaceChildren(...nodes) { this.children = [...nodes]; }
    querySelector(selector) { return this.selectors.get(selector) || null; }
    querySelectorAll(selector) { return this.selectors.get(`all:${selector}`) || []; }
    closest() { return null; }
    focus() { this.focused = true; globalThis.document.activeElement = this; }
    click() { this.dispatchEvent(new Event('click')); }
}

const tree = (node) => [node, ...node.children.flatMap(tree)];
const texts = (node) => tree(node).map((child) => child.textContent).filter(Boolean);

async function until(condition) {
    for (let attempt = 0; attempt < 200 && !condition(); attempt += 1) {
        await new Promise((resolve) => setTimeout(resolve, 5));
    }
    assert.ok(condition(), 'condition was not met in time');
}

function makePane() {
    const pane = new Element('div', { id: 'smart-panel-pane-timeline', hidden: true, dataset: { timelineLabel: 'Document history' } });
    const loading = new Element('div', { hidden: true });
    const error = new Element('div', { hidden: true });
    const content = new Element('div');
    const retry = new Element('button');
    pane.selectors.set('[data-timeline-loading]', loading);
    pane.selectors.set('[data-timeline-error]', error);
    pane.selectors.set('[data-timeline-content]', content);
    pane.selectors.set('[data-timeline-retry]', retry);
    return { pane, loading, error, content, retry };
}

const payload = {
    entries: [{
        title: 'Purchase order created',
        reference: 'PO/11/2026/001',
        status_text: 'Status: Active',
        actor_text: 'By Purchasing ADASI',
        time_text: '02 Nov 2026, 09:00 WIB',
        datetime: '2026-11-02T02:00:00+00:00',
        reason: 'Note: <img src=x onerror=alert(1)>',
        tone: 'success',
    }],
    notices: ['Status details are recorded from 02 Nov 2026.'],
    empty: 'No status history is recorded for this document yet.',
};

const respond = (data) => async () => ({ ok: true, json: async () => data });

async function withGlobals(fetch, run) {
    const previous = { document: globalThis.document, fetch: globalThis.fetch };
    globalThis.document = { createElement: (tag) => new Element(tag) };
    globalThis.fetch = fetch;
    try {
        await run();
    } finally {
        globalThis.document = previous.document;
        globalThis.fetch = previous.fetch;
    }
}

test('entries are built as an ordered list of text nodes', async () => {
    const { pane, loading, error, content } = makePane();

    await withGlobals(respond(payload), async () => {
        const view = createTimelineView(pane, { normalizeTone, setElementHidden });
        const pending = view.show('/context-panel/import-po/abc/timeline');
        assert.equal(loading.hidden, false);
        await pending;
    });

    assert.equal(loading.hidden, true);
    assert.equal(error.hidden, true);
    const list = content.children.find((child) => child.tagName === 'OL');
    assert.equal(list.getAttribute('aria-label'), 'Document history');
    assert.equal(list.children.length, 1);
    const time = tree(list).find((child) => child.tagName === 'TIME');
    assert.equal(time.getAttribute('datetime'), '2026-11-02T02:00:00+00:00');
    assert.ok(tree(list).some((child) => child.tagName === 'H3'));
    assert.ok(texts(content).includes('Note: <img src=x onerror=alert(1)>'), 'markup stays text');
    assert.ok(texts(content).includes(payload.notices[0]));
});

test('an empty history says so as a status message', async () => {
    const { pane, content } = makePane();

    await withGlobals(respond({ entries: [], notices: [], empty: payload.empty }), async () => {
        await createTimelineView(pane, { normalizeTone, setElementHidden }).show('/timeline');
    });

    assert.equal(content.children.length, 1);
    assert.equal(content.children[0].getAttribute('role'), 'status');
    assert.equal(content.children[0].textContent, payload.empty);
});

test('a failed request shows the error, and showing the same address again retries', async () => {
    const { pane, loading, error, content } = makePane();
    let calls = 0;

    await withGlobals(async () => {
        calls += 1;
        return calls === 1 ? { ok: false, status: 500 } : { ok: true, json: async () => payload };
    }, async () => {
        const view = createTimelineView(pane, { normalizeTone, setElementHidden });
        await view.show('/timeline');
        assert.equal(error.hidden, false);
        assert.equal(loading.hidden, true);

        await view.show('/timeline');
        assert.equal(error.hidden, true);
        assert.ok(content.children.length > 0);

        await view.show('/timeline');
        assert.equal(calls, 2, 'a loaded timeline is not fetched again');
    });
});

test('a response that arrives after reset is dropped', async () => {
    const { pane, content } = makePane();
    let release;

    await withGlobals(() => new Promise((resolve) => { release = resolve; }), async () => {
        const view = createTimelineView(pane, { normalizeTone, setElementHidden });
        const pending = view.show('/timeline');
        view.reset();
        release({ ok: true, json: async () => payload });
        await pending;
    });

    assert.equal(content.children.length, 0);
});

function panelHarness() {
    const byId = new Map();
    const make = (tag, id, options = {}) => {
        const element = new Element(tag, { id, ...options });
        byId.set(id, element);
        return element;
    };
    const panel = make('div', 'adasi-smart-panel', { hidden: true });
    const tablist = new Element('nav');
    const tabs = ['chain', 'preview', 'sla', 'timeline'].map((key) => make('button', `smart-panel-tab-${key}`, {
        hidden: key === 'timeline',
        dataset: { smartPanelTab: key },
    }));
    ['chain', 'preview', 'sla'].forEach((key) => make('div', `smart-panel-pane-${key}`, { hidden: true }));
    const parts = makePane();
    byId.set('smart-panel-pane-timeline', parts.pane);

    panel.selectors.set('[role="tablist"]', tablist);
    panel.selectors.set('all:[data-smart-panel-tab]', tabs);
    panel.selectors.set('[data-smart-panel-tab="timeline"]', tabs[3]);

    const document = Object.assign(new EventTarget(), {
        readyState: 'complete',
        dir: 'ltr',
        body: new Element('body'),
        activeElement: null,
        getElementById: (id) => byId.get(id) || null,
        createElement: (tag) => new Element(tag),
    });

    return { document, panel, tablist, tabs, timelineTab: tabs[3], ...parts };
}

function key(name) {
    const event = new Event('keydown', { cancelable: true });
    Object.defineProperty(event, 'key', { value: name });
    return event;
}

test('the panel offers the tab only with a timeline address and loads it on first open', async () => {
    const h = panelHarness();
    const requested = [];
    const previous = { document: globalThis.document, fetch: globalThis.fetch, window: globalThis.window };
    globalThis.document = h.document;
    globalThis.window = { location: { origin: 'http://localhost' }, addEventListener: () => {} };
    globalThis.fetch = async (url) => {
        requested.push(url);
        return url.endsWith('/timeline')
            ? { ok: true, json: async () => payload }
            : { ok: true, json: async () => ({ title: 'PO', timeline_url: url.includes('local') ? null : `${url}/timeline` }) };
    };

    try {
        initSmartPanel();

        await window.AdasiSmartPanel.open('/context-panel/local-po/abc');
        assert.equal(h.timelineTab.hidden, true);
        h.tablist.dispatchEvent(key('End'));
        assert.equal(h.tabs[2].getAttribute('aria-selected'), 'true', 'keys skip the hidden tab');

        await window.AdasiSmartPanel.open('/context-panel/import-po/abc');
        assert.equal(h.timelineTab.hidden, false);
        assert.equal(requested.filter((url) => url.endsWith('/timeline')).length, 0, 'nothing is loaded before the tab is opened');

        h.tablist.dispatchEvent(key('End'));
        assert.equal(h.timelineTab.getAttribute('aria-selected'), 'true');
        assert.equal(h.timelineTab.focused, true);
        assert.equal(h.pane.hidden, false);
        await until(() => h.content.children.length > 0);
        assert.equal(requested.at(-1), '/context-panel/import-po/abc/timeline');

        window.AdasiSmartPanel.close();
        assert.equal(h.content.children.length, 0);
        assert.equal(h.timelineTab.hidden, true);
    } finally {
        globalThis.document = previous.document;
        globalThis.fetch = previous.fetch;
        globalThis.window = previous.window;
    }
});
