import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { bootGlobalSearchTrigger, hasBlockingSurface, isSearchShortcut } from '../../resources/js/global-search-trigger.js';
import { createGlobalSearch, createSearchSession, moveActive } from '../../resources/js/global-search.js';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const key = (name, extra = {}) => {
    const event = { key: name, defaultPrevented: false, ctrlKey: false, metaKey: false, altKey: false, shiftKey: false, repeat: false, isComposing: false, ...extra };
    event.preventDefault = () => { event.defaultPrevented = true; };
    return event;
};
const flush = () => new Promise((resolve) => setImmediate(resolve));

test('the shortcut is Ctrl+K, or Cmd+K on a Mac, and nothing else', () => {
    assert.ok(isSearchShortcut(key('k', { ctrlKey: true }), false));
    assert.ok(isSearchShortcut(key('K', { ctrlKey: true }), false));
    assert.ok(isSearchShortcut(key('k', { metaKey: true }), true));
    for (const [event, mac] of [
        [key('k'), false], [key('j', { ctrlKey: true }), false], [key('k', { metaKey: true }), false],
        [key('k', { ctrlKey: true }), true], [key('k', { ctrlKey: true, shiftKey: true }), false],
        [key('k', { ctrlKey: true, altKey: true }), false], [key('k', { ctrlKey: true, repeat: true }), false],
        [key('k', { ctrlKey: true, isComposing: true }), false],
    ]) {
        assert.equal(isSearchShortcut(event, mac), false, JSON.stringify(event));
    }
});

const surface = ({ tagName = 'DIALOG', modal = true, visible = true, own = false } = {}) => ({
    tagName,
    closest: () => (own ? {} : null),
    matches: (selector) => selector === ':modal' && modal,
    getClientRects: () => (visible ? [{}] : []),
});

test('another visible modal blocks the search, hidden or non-modal surfaces do not', () => {
    const docWith = (...surfaces) => ({ querySelectorAll: () => surfaces });
    assert.equal(hasBlockingSurface(docWith()), false);
    assert.equal(hasBlockingSurface(docWith(surface())), true);
    assert.equal(hasBlockingSurface(docWith(surface({ tagName: 'DIV' }))), true);
    assert.equal(hasBlockingSurface(docWith(surface({ visible: false }))), false);
    assert.equal(hasBlockingSurface(docWith(surface({ modal: false }))), false);
    assert.equal(hasBlockingSurface(docWith(surface({ own: true }))), false);
});

function triggerWindow({ host = null, surfaces = [], origin = 'https://portal.test', parent = null } = {}) {
    const listeners = {};
    const doc = {
        activeElement: { id: 'field' },
        querySelector: (selector) => (selector === '[data-global-search]' ? host : null),
        querySelectorAll: (selector) => (selector.includes('data-global-search-open') ? [] : surfaces),
        addEventListener: (type, listener) => { listeners[type] = listener; },
    };
    const win = { document: doc, location: { origin }, navigator: { platform: 'Win32' }, listeners };
    win.parent = parent ?? win;
    return win;
}

test('Ctrl+K opens the dialog of this window, once, and only then prevents the browser default', async () => {
    const calls = [];
    const host = { open: false };
    const win = triggerWindow({ host });
    bootGlobalSearchTrigger(win, { load: async () => ({ createGlobalSearch: () => ({ open: (options) => calls.push(options), focusInput() {} }) }) });

    const event = key('k', { ctrlKey: true });
    win.listeners.keydown(event);
    await flush();
    assert.equal(event.defaultPrevented, true);
    assert.equal(calls.length, 1);
    assert.equal(calls[0].returnFocus.id, 'field');
});

test('Ctrl+K is left to the browser while another dialog is open', async () => {
    const win = triggerWindow({ host: { open: false }, surfaces: [surface()] });
    let loaded = 0;
    bootGlobalSearchTrigger(win, { load: async () => { loaded += 1; return {}; } });

    const event = key('k', { ctrlKey: true });
    win.listeners.keydown(event);
    await flush();
    assert.equal(event.defaultPrevented, false);
    assert.equal(loaded, 0);
});

test('a workspace frame asks its same-origin parent, never a foreign one', () => {
    const asked = [];
    const parentOf = (origin) => ({ location: { origin }, AdasiGlobalSearch: { open: (options) => { asked.push({ origin, options }); return true; } } });

    const frame = triggerWindow({ parent: parentOf('https://portal.test') });
    bootGlobalSearchTrigger(frame);
    const event = key('k', { ctrlKey: true });
    frame.listeners.keydown(event);
    assert.equal(event.defaultPrevented, true);
    assert.equal(asked.length, 1);
    assert.equal(asked[0].options.frameWindow, frame);

    const foreign = triggerWindow({ parent: parentOf('https://elsewhere.test') });
    bootGlobalSearchTrigger(foreign);
    const ignored = key('k', { ctrlKey: true });
    foreign.listeners.keydown(ignored);
    assert.equal(ignored.defaultPrevented, false);
    assert.equal(asked.length, 1);
});

test('arrow, Home and End move through the options and wrap', () => {
    assert.equal(moveActive(0, 'ArrowDown', 3), 1);
    assert.equal(moveActive(2, 'ArrowDown', 3), 0);
    assert.equal(moveActive(0, 'ArrowUp', 3), 2);
    assert.equal(moveActive(1, 'Home', 3), 0);
    assert.equal(moveActive(1, 'End', 3), 2);
    assert.equal(moveActive(0, 'ArrowDown', 0), -1);
});

/** Timers that run only when the test says so. */
function manualTimers() {
    let next = 0;
    const pending = new Map();
    return {
        setTimer: (callback, ms) => { pending.set(++next, { callback, ms }); return next; },
        clearTimer: (id) => pending.delete(id),
        run: (ms) => { for (const [id, timer] of [...pending]) { if (timer.ms === ms) { pending.delete(id); timer.callback(); } } },
    };
}

function fakeFetch() {
    const requests = [];
    const fetchImpl = (url, options) => new Promise((resolve, reject) => {
        const request = { url, signal: options.signal, answer: (body, status = 200) => resolve({ status, ok: status < 300, json: async () => body }) };
        options.signal.addEventListener('abort', () => reject(new Error('aborted')));
        requests.push(request);
    });
    return { requests, fetchImpl };
}

function session() {
    const timers = manualTimers();
    const network = fakeFetch();
    const states = [];
    const search = createSearchSession({ endpoint: '/search/documents', fetchImpl: network.fetchImpl, onState: (state) => states.push(state), ...timers });
    return { search, timers, network, states, kinds: () => states.map((state) => state.kind) };
}

const found = { groups: [{ type: 'import_po', label: 'Orders', has_more: false, items: [] }], searched: ['Orders'] };

test('typing is debounced and short terms send no request', async () => {
    const { search, timers, network, kinds } = session();
    search.input('a');
    search.input('ab');
    search.input('abc');
    assert.equal(network.requests.length, 0);
    timers.run(250);
    assert.deepEqual(network.requests.map((request) => request.url), ['/search/documents?q=abc']);
    network.requests[0].answer(found);
    await flush();
    assert.deepEqual(kinds(), ['short', 'pending', 'pending', 'results']);
    search.input('abc ');
    assert.equal(kinds().length, 4, 'a trailing space keeps the results');
});

test('a newer term aborts the older request and its answer is never shown', async () => {
    const { search, timers, network, states } = session();
    search.input('PO/1');
    timers.run(250);
    search.input('PO/12');
    assert.equal(network.requests[0].signal.aborted, true);
    timers.run(250);
    network.requests[1].answer({ groups: [], searched: [] });
    network.requests[0].answer(found);
    await flush();
    assert.equal(states.at(-1).kind, 'none');
    assert.equal(states.at(-1).term, 'PO/12');
    assert.equal(states.filter((state) => state.kind === 'results').length, 0);
});

test('loading is reported only for a slow answer', async () => {
    const fast = session();
    fast.search.input('abc');
    fast.timers.run(250);
    fast.network.requests[0].answer(found);
    await flush();
    fast.timers.run(300);
    assert.ok(!fast.kinds().includes('loading'));

    const slow = session();
    slow.search.input('abc');
    slow.timers.run(250);
    slow.timers.run(300);
    assert.equal(slow.kinds().at(-1), 'loading');
});

test('an emoji is one character, as the server counts it', () => {
    const { search, timers, network, kinds } = session();
    search.input('\u{1F600}');
    timers.run(250);
    assert.equal(network.requests.length, 0);
    assert.deepEqual(kinds(), ['short']);
});

test('errors, throttling, a lost session and a timeout are told apart', async () => {
    for (const [status, kind] of [[500, 'error'], [429, 'throttled'], [401, 'signed-out'], [419, 'signed-out'], [503, 'error']]) {
        const { search, timers, network, states } = session();
        search.input('abc');
        timers.run(250);
        network.requests[0].answer({}, status);
        await flush();
        assert.equal(states.at(-1).kind, kind, String(status));
    }

    const { search, timers, network, states } = session();
    search.input('abc');
    timers.run(250);
    timers.run(15000);
    await flush();
    assert.equal(states.at(-1).kind, 'error');
    search.retry();
    assert.equal(network.requests.length, 2);
});

class FakeElement {
    constructor(tag = 'div') {
        this.tagName = tag.toUpperCase();
        this.attributes = {};
        this.children = [];
        this.listeners = {};
        this.hidden = false;
        this.value = '';
        this.text = '';
    }
    get textContent() { return this.children.length ? this.children.map((child) => child.textContent).join('') : this.text; }
    set textContent(value) { this.text = String(value); this.children = []; }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    getAttribute(name) { return this.attributes[name] ?? null; }
    removeAttribute(name) { delete this.attributes[name]; }
    append(...nodes) { this.children.push(...nodes); }
    replaceChildren(...nodes) { this.children = nodes; this.text = ''; }
    addEventListener(type, listener) { (this.listeners[type] ??= []).push(listener); }
    fire(type, event = {}) { (this.listeners[type] ?? []).forEach((listener) => listener(event)); }
    click() { const event = key('', { button: 0 }); this.fire('click', event); return event; }
    focus() {}
    select() {}
    find(predicate) { return this.children.flatMap((child) => [...(predicate(child) ? [child] : []), ...child.find(predicate)]); }
}

function dialogFixture() {
    const parts = Object.fromEntries(['input', 'results', 'status', 'message', 'retry', 'spinner'].map((name) => [name, new FakeElement(name === 'input' ? 'input' : 'div')]));
    parts.spinner.hidden = true;
    const iconNodes = Object.fromEntries(['success', 'warning', 'error', 'info', 'neutral'].map((tone) => {
        const icon = new FakeElement('span');
        icon.setAttribute('data-tone', tone);
        icon.cloneNode = () => {
            const copy = new FakeElement('span');
            copy.setAttribute('data-tone', tone);
            copy.setAttribute('data-cloned-icon', 'true');
            return copy;
        };
        return [tone, icon];
    }));
    parts.icons = {
        content: {
            querySelector: (selector) => {
                const tone = selector.match(/data-tone="(\w+)"/)?.[1];
                return iconNodes[tone] ?? null;
            },
        },
    };
    const texts = { hint: 'Type a number.', short: 'Too short.', loading: 'Searching', count_one: '1 result.', count_many: ':count results.', more: 'More exist.', none: 'Nothing for ":term".', none_searched: 'Searched: :types.', none_nothing: 'Nothing to search.', error: 'Failed.', throttled: 'Wait.' };
    const dialog = new FakeElement('dialog');
    dialog.open = false;
    dialog.getAttribute = (name) => (name === 'data-global-search-endpoint' ? '/search/documents' : null);
    dialog.querySelector = (selector) => {
        const textKey = selector.match(/data-gs-text="(\w+)"/)?.[1];
        if (textKey) return { textContent: texts[textKey] };
        return parts[selector.match(/data-global-search-(\w+)/)[1]];
    };
    return { dialog, parts };
}

function glue() {
    const { dialog, parts } = dialogFixture();
    const timers = manualTimers();
    const network = fakeFetch();
    const visited = [];
    const modal = { show: () => { dialog.open = true; }, hide: () => { dialog.open = false; dialog.fire('adasi:modal-hidden'); } };
    const win = {
        document: { createElement: (tag) => new FakeElement(tag), querySelectorAll: () => [] },
        navigator: { platform: 'Win32' },
        setTimeout: (callback) => callback(),
    };
    const search = createGlobalSearch(win, dialog, { modal, navigate: (url) => visited.push(url), fetchImpl: network.fetchImpl, ...timers });
    const type = (term) => { parts.input.value = term; parts.input.fire('input'); timers.run(250); };
    const press = (name, extra) => { const event = key(name, extra); parts.input.fire('keydown', event); return event; };
    return { search, dialog, parts, network, timers, visited, type, press };
}

const po = (number, url) => ({ number, name: '<img src=x onerror=alert(1)>', status: { label: 'Active', tone: 'success' }, url });
const answer = { groups: [{ type: 'import_po', label: 'Orders', has_more: true, items: [po('PO/1', '/a'), po('PO/2', '/b')] }], searched: ['Orders'] };

test('results form a grouped listbox whose active option follows the arrow keys and Enter', async () => {
    const { search, dialog, parts, network, visited, type, press } = glue();
    search.open();
    assert.equal(parts.message.textContent, 'Type a number.');
    assert.equal(parts.input.getAttribute('aria-expanded'), 'false');

    type('PO/');
    network.requests[0].answer(answer);
    await flush();

    const options = parts.results.find((node) => node.getAttribute('role') === 'option');
    assert.equal(options.length, 2);
    assert.equal(parts.results.children[0].getAttribute('role'), 'group');
    assert.equal(parts.input.getAttribute('aria-expanded'), 'true');
    assert.equal(parts.input.getAttribute('aria-activedescendant'), options[0].getAttribute('id'));
    assert.equal(options[0].getAttribute('aria-selected'), 'true');
    assert.equal(parts.status.textContent, '2 results. More exist.');
    assert.ok(options[0].textContent.includes('<img src=x onerror=alert(1)>'), 'names are text, never markup');

    assert.equal(press('ArrowDown').defaultPrevented, true);
    assert.equal(options[1].getAttribute('aria-selected'), 'true');
    assert.equal(options[0].getAttribute('aria-selected'), 'false');
    assert.equal(parts.input.getAttribute('aria-activedescendant'), options[1].getAttribute('id'));

    press('Enter', { keyCode: 229 });
    assert.deepEqual(visited, [], 'an IME confirming its text does not navigate');
    press('Enter');
    assert.deepEqual(visited, ['/b']);
    assert.equal(dialog.open, false);
    assert.equal(parts.results.children.length, 0, 'nothing is left behind for the next open');
});

test('Enter does not open a result of an older term, and a modified click stays native', async () => {
    const { search, parts, network, visited, type, press } = glue();
    search.open();
    type('PO/');
    network.requests[0].answer(answer);
    await flush();

    parts.input.value = 'PO/2';
    parts.input.fire('input');
    press('Enter');
    assert.deepEqual(visited, []);

    const [first] = parts.results.find((node) => node.getAttribute('role') === 'option');
    const event = key('', { button: 0, ctrlKey: true });
    first.fire('click', event);
    assert.equal(event.defaultPrevented, false);
    assert.deepEqual(visited, []);
});

test('a slow search is announced and keeps previous results dimmed with spinner', async () => {
    const { search, parts, network, type, timers } = glue();
    search.open();
    type('abc');
    assert.equal(parts.spinner.hidden, false);
    timers.run(300);
    assert.equal(parts.message.textContent, 'Searching');
    assert.equal(parts.status.textContent, 'Searching');

    network.requests[0].answer(answer);
    await flush();
    assert.equal(parts.spinner.hidden, true);
    const firstChip = parts.results.find((node) => (node.getAttribute('class') || '').includes('ui-status-chip'))[0];
    assert.ok(firstChip.find((node) => node.getAttribute('data-cloned-icon') === 'true').length === 1, 'status chip includes non-color icon');

    type('abcd');
    timers.run(300);
    assert.equal(parts.spinner.hidden, false);
    assert.equal(parts.results.hidden, false, 'previous results stay visible while slow next query loads');
    assert.equal(parts.results.getAttribute('aria-busy'), 'true');
    assert.equal(parts.status.textContent, 'Searching');
});

test('unexpected status tone falls back safely to neutral icon and class', async () => {
    const { search, parts, network, type } = glue();
    search.open();
    type('abc');
    network.requests[0].answer({
        groups: [{ type: 'x', label: 'X', has_more: false, items: [{ number: 'X-1', name: '', status: { label: 'Weird', tone: 'bad"]' }, url: '/ok' }] }],
        searched: [],
    });
    await flush();
    const chip = parts.results.find((node) => (node.getAttribute('class') || '').includes('ui-status-chip'))[0];
    assert.equal(chip.getAttribute('class'), 'ui-status-chip ui-status-chip--neutral');
    assert.equal(chip.find((node) => node.getAttribute('data-tone') === 'neutral').length, 1);
});

test('Escape closes, an empty answer says what was searched, and a failure offers a retry', async () => {
    const { search, dialog, parts, network, type, press } = glue();
    search.open();
    type('zzz');
    network.requests[0].answer({ groups: [], searched: ['Orders', 'Shipments'] });
    await flush();
    assert.equal(parts.message.textContent, 'Nothing for "zzz". Searched: Orders, Shipments.');
    assert.equal(parts.status.textContent, parts.message.textContent);
    assert.equal(parts.input.getAttribute('aria-expanded'), 'false');

    type('yyy');
    network.requests[1].answer({}, 500);
    await flush();
    assert.equal(parts.message.textContent, 'Failed.');
    assert.equal(parts.retry.hidden, false);
    parts.retry.fire('click');
    assert.equal(network.requests.length, 3);

    assert.equal(press('Escape').defaultPrevented, true);
    assert.equal(dialog.open, false);
});

test('a result that does not point inside the portal gets no link and empty groups are omitted', async () => {
    const { search, parts, network, type } = glue();
    search.open();
    type('abc');
    network.requests[0].answer({
        groups: [
            { type: 'bad', label: 'BadOnly', has_more: false, items: [po('Z', 'https://evil.test/x')] },
            { type: 'x', label: 'X', has_more: false, items: [po('A', 'javascript:alert(1)'), po('B', '//evil.test'), po('C', '/ok')] },
        ],
        searched: [],
    });
    await flush();
    assert.deepEqual(parts.results.find((node) => node.getAttribute('role') === 'option').map((node) => node.getAttribute('href')), ['/ok']);
    assert.equal(parts.results.find((node) => node.getAttribute('role') === 'group').length, 1);
});

test('closing the search dialog while a request is in flight clears spinner and aria-busy', () => {
    const { search, dialog, parts, type, press } = glue();
    search.open();
    type('PO/2026');
    assert.equal(parts.spinner.hidden, false);
    assert.equal(parts.results.getAttribute('aria-busy'), 'true');
    press('Escape');
    assert.equal(dialog.open, false);
    assert.equal(parts.spinner.hidden, true);
    assert.equal(parts.results.getAttribute('aria-busy'), 'false');
});

test('the entry bundle holds only the key listener, and the dialog is the native modal', () => {
    const app = read('resources/js/app.js');
    assert.match(app, /^import \{ bootGlobalSearchTrigger \} from '\.\/global-search-trigger\.js';/m);
    assert.doesNotMatch(app, /^import[^\n]*'\.\/global-search(\.js)?'/m);
    assert.match(read('resources/js/global-search-trigger.js'), /import\('\.\/global-search\.js'\)/);
    assert.doesNotMatch(read('resources/js/global-search.js'), /innerHTML|insertAdjacentHTML/);

    const view = read('resources/views/components/ui/global-search.blade.php');
    assert.match(view, /<dialog[^>]*class="ui-native-dialog ui-global-search"/);
    for (const needed of ['role="combobox"', 'aria-autocomplete="list"', 'role="listbox"', 'role="status"', 'closedby="any"']) {
        assert.ok(view.includes(needed), needed);
    }
    assert.doesNotMatch(view, /x-data|x-on:|\son[a-z]+=/);
});
