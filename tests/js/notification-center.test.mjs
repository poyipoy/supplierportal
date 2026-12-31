import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import { bootNotificationCenter } from '../../resources/js/notification-center.js';
import { countsSignature } from '../../resources/js/notification-center/badges.js';
import { fire, installDom, settle } from './helpers/mini-dom.mjs';
import { installI18n } from './i18n-fixture.mjs';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const navbar = read('resources/views/partials/navbar.blade.php');
const panelView = read('resources/views/partials/notification-panel.blade.php');

const itemHtml = ({ id, category, unread = true }) => `
    <li data-notification-item data-notification-category="${category}" data-notification-unread="${unread ? 1 : 0}" data-notification-id="${id}">
        <button type="button" data-notification-read-url="/notifications/${id}/read" data-notification-id="${id}">${unread ? '<span data-notification-new-badge></span>' : ''}</button>
        ${unread ? `<button type="button" data-notification-mark-one data-notification-mark-url="/notifications/${id}/read"></button>` : ''}
    </li>`;

function panelHtml(items) {
    const tab = (key, active) => {
        const own = items.filter((item) => key === 'all' || item.category === key);
        const unread = own.filter((item) => item.unread !== false).length;
        return `<button data-ui-tab class="notification-tab" data-notification-category="${key}" data-notification-category-title="Title ${key}" data-notification-mark-label="Mark ${key}" aria-selected="${active}">
            <span data-notification-category-count="${key}" data-notification-unread-count="${unread}" data-notification-total="${own.length}">${unread || own.length}</span></button>`;
    };
    const pane = (key, active) => `<div class="tab-pane" id="notif-pane-${key}" ${active ? '' : 'hidden'}>${items.filter((item) => key === 'all' || item.category === key).map(itemHtml).join('')}</div>`;

    return `<div class="notification-panel">
        <div class="notification-menu" role="tablist">${tab('all', true)}${tab('chat', false)}</div>
        <h2 data-notification-active-title></h2><p data-notification-unread-summary></p>
        <input type="checkbox" data-notification-unread-filter><button type="button" data-notification-close></button>
        <div class="notification-list">${pane('all', true)}${pane('chat', false)}</div>
        <form action="/notifications/mark-all-read" data-notification-mark-form>
            <input name="category" value="all" data-notification-category-input>
            <button type="submit" data-notification-mark-button><span>Mark all</span></button>
        </form>
    </div>`;
}

const TWO_ITEMS = [{ id: 'a', category: 'chat' }, { id: 'b', category: 'document' }];
const counts = (all, chat, totals = [2, 1]) => ({ all: { unread: all, total: totals[0] }, chat: { unread: chat, total: totals[1] } });
const html = (content, status = 200) => ({ ok: status < 400, status, text: async () => content });
const json = (body, status = 200) => ({ ok: status < 400, status, json: async () => body });

function setup(t, { openBeforeBoot = false, windowProperties = {} } = {}) {
    const requests = [];
    const toasts = [];
    const loading = new Set();
    const hidden = [];
    const opened = [];
    const resizes = [];
    const routes = {};
    const undoDom = installDom(`
        <meta name="csrf-token" content="first-token">
        <div data-notification-dropdown data-notification-summary-url="/notifications/summary">
            <button type="button" id="bell" data-ui-dropdown-trigger><span class="notif-badge">2</span></button>
            <div class="notification-dropdown">
                <div data-notification-summary-container data-notification-summary-state="idle"></div>
                <template data-notification-skeleton-template><div class="notification-skeleton" aria-busy="true"></div></template>
                <template data-notification-error-template><div class="notification-error-state"><button type="button" data-notification-retry></button></div></template>
            </div>
        </div>
    `, installI18n({
        innerWidth: 1280,
        AdasiButton: {
            startLoading: (button, { text }) => { loading.add(text); button.setAttribute('aria-busy', 'true'); button.disabled = true; },
            stopLoading: (button) => { loading.clear(); button.removeAttribute('aria-busy'); button.disabled = false; },
        },
        AdasiDropdown: { hide: (toggle) => hidden.push(toggle.id) },
        AdasiTabs: { show: (tab) => selectTab(tab.dataset.notificationCategory) },
        AdasiToast: { error: (text) => toasts.push(text) },
        AdasiNavigateUrl: async (url) => { opened.push(url); return { navigated: true, inShell: true }; },
        ...windowProperties,
    }));
    document.querySelector('[data-notification-dropdown]').setAttribute('data-notification-copy', JSON.stringify({ processing: 'Processing', mark_failed: 'Mark failed' }));
    document.documentElement = document;
    window.location.href = 'https://portal.example.test/dashboard';
    window.location.reload = () => { opened.push('reload'); };

    const stubs = {
        fetch: (url, options = {}) => {
            requests.push({ url, method: options.method ?? 'GET', headers: options.headers, body: options.body });
            const route = routes[url];
            return route ? Promise.resolve(route).then((result) => (typeof result === 'function' ? result() : result)) : new Promise(() => {});
        },
        DOMParser: class {
            parseFromString(content) {
                const body = document.createElement('body');
                body.innerHTML = content;
                return { body: { firstElementChild: body.children[0] ?? null } };
            }
        },
        ResizeObserver: class {
            constructor(callback) { resizes.push(callback); }
            observe() {}
        },
        FormData: class {
            fields = {};
            set(name, value) { this.fields[name] = value; }
        },
        CSS: { escape: (value) => value.replace(/[^\w-]/g, '\\$&') },
    };
    const originals = Object.fromEntries(Object.keys(stubs).map((name) => [name, Object.getOwnPropertyDescriptor(globalThis, name)]));
    for (const [name, value] of Object.entries(stubs)) Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });
    t.after(() => {
        for (const [name, descriptor] of Object.entries(originals)) {
            if (descriptor) Object.defineProperty(globalThis, name, descriptor);
            else delete globalThis[name];
        }
        undoDom();
    });

    const one = (selector) => document.querySelector(selector);
    const popover = one('.notification-dropdown');
    popover.getBoundingClientRect = () => ({ width: 800 });
    popover.showPopover = () => {};
    popover.popoverOpen = openBeforeBoot;
    const container = one('[data-notification-summary-container]');
    function selectTab(key) {
        document.querySelectorAll('[data-ui-tab]').forEach((tab) => tab.setAttribute('aria-selected', String(tab.dataset.notificationCategory === key)));
        document.querySelectorAll('.tab-pane').forEach((pane) => { pane.hidden = pane.id !== `notif-pane-${key}`; });
        fire(one(`[data-ui-tab][data-notification-category="${key}"]`), 'adasi:tab-shown');
    }
    routes['/notifications/summary'] = () => html(panelHtml(TWO_ITEMS));
    bootNotificationCenter();

    return {
        one, container, hidden, loading, opened, popover, requests, resizes, routes, selectTab, toasts,
        state: () => container.dataset.notificationSummaryState,
        summaryLoads: () => requests.filter(({ url }) => url === '/notifications/summary').length,
        async open() {
            popover.popoverOpen = true;
            one('#bell').click();
            await settle();
        },
    };
}

test('the views still carry every hook the modules use', () => {
    const sources = ['badges', 'panel', 'read-state'].map((name) => read(`resources/js/notification-center/${name}.js`)).join('\n');
    const hooks = new Set([...sources.matchAll(/\[(data-notification-[\w-]+)/g)].map(([, hook]) => hook));
    assert.ok(hooks.size > 12);
    for (const hook of hooks) assert.ok(navbar.includes(hook) || panelView.includes(hook), `${hook} is missing from the markup`);
    assert.doesNotMatch(navbar, /<script|@push/, 'the navbar holds markup only');
    assert.match(read('resources/js/app.js'), /^import \{ bootNotificationCenter \} from '\.\/notification-center\.js';$/m, 'polling needs it from the start');
});

test('everything the layout scripts call is on window', (t) => {
    setup(t);
    const layout = read('resources/views/layouts/app.blade.php');
    const called = new Set([...layout.matchAll(/\b((?:sync|update)Notification\w+)(?:\?\.)?\(/g)].map(([, name]) => name));
    assert.equal(called.size, 5);
    for (const name of called) assert.equal(typeof window[name], 'function', name);
});

test('the panel loads on the first open only and shows its counts', async (t) => {
    const page = setup(t);
    assert.equal(page.requests.length, 0);

    page.one('#bell').click();
    assert.equal(page.state(), 'loading');
    assert.ok(page.container.querySelector('.notification-skeleton'));
    fire(page.popover, 'adasi:dropdown-show');
    await settle();

    assert.equal(page.state(), 'loaded');
    assert.equal(page.one('[data-notification-active-title]').textContent, 'Title all');
    assert.equal(page.one('[data-notification-unread-summary]').textContent, window.AdasiI18n.choice('js.notification.unread_count', 2, { count: 2 }));
    assert.equal(page.container.dataset.notificationSummarySig, 'all:2/2|chat:1/1');
    assert.equal(page.one('[role="tablist"]').getAttribute('aria-orientation'), 'vertical');
    await page.open();
    assert.equal(page.summaryLoads(), 1);
});

test('a bell that was clicked before the module ran still gets its content', async (t) => {
    const page = setup(t, { openBeforeBoot: true });
    await settle();
    assert.equal(page.state(), 'loaded');
    assert.equal(page.summaryLoads(), 1);
});

test('a failed load offers a retry that loads again and moves focus into the panel', async (t) => {
    const page = setup(t);
    page.routes['/notifications/summary'] = html('<h1>Server Error</h1>', 500);
    await page.open();
    assert.equal(page.state(), 'error');

    page.routes['/notifications/summary'] = html(panelHtml(TWO_ITEMS));
    page.one('[data-notification-retry]').click();
    await settle();
    assert.equal(page.state(), 'loaded');
    assert.equal(document.activeElement.dataset.notificationCategory, 'all');
});

test('the close button hides the dropdown and gives focus back to the bell', async (t) => {
    const page = setup(t);
    await page.open();
    page.one('[data-notification-unread-filter]').focus();
    fire(page.popover, 'adasi:dropdown-hidden');
    assert.notEqual(document.activeElement.id, 'bell', 'only the close button returns focus');

    page.one('[data-notification-close]').click();
    assert.deepEqual(page.hidden, ['bell']);
    fire(page.popover, 'adasi:dropdown-hidden');
    assert.equal(document.activeElement.id, 'bell');
});

test('changing the tab updates the title, the category to mark and the mark button', async (t) => {
    const page = setup(t);
    page.routes['/notifications/summary'] = html(panelHtml([{ id: 'a', category: 'chat', unread: false }, { id: 'b', category: 'document' }]));
    await page.open();
    assert.equal(page.one('[data-notification-mark-button]').disabled, false);

    page.selectTab('chat');
    assert.equal(page.one('[data-notification-active-title]').textContent, 'Title chat');
    assert.equal(page.one('[data-notification-category-input]').value, 'chat');
    assert.equal(page.one('[data-notification-mark-button]').textContent, 'Mark chat');
    assert.equal(page.one('[data-notification-mark-button]').disabled, true, 'nothing unread in this tab');
});

test('polled counts reload an open panel and keep its tab, filter and scroll position', async (t) => {
    const page = setup(t);
    await page.open();
    page.selectTab('chat');
    page.one('[data-notification-unread-filter]').checked = true;
    page.one('.notification-list').scrollTop = 40;

    window.syncNotificationPollingState({ category_counts: counts(2, 1) });
    assert.equal(page.summaryLoads(), 1, 'same counts, same content');

    window.syncNotificationPollingState({ category_counts: counts(3, 1, [3, 1]) });
    assert.equal(page.container.querySelectorAll('.notification-skeleton').length, 0, 'the content stays visible while it reloads');
    await settle();
    assert.equal(page.summaryLoads(), 2);
    assert.equal(page.one('[data-ui-tab][aria-selected="true"]').dataset.notificationCategory, 'chat');
    assert.equal(page.one('[data-notification-unread-filter]').checked, true);
    assert.equal(page.one('.notification-list').scrollTop, 40);
});

test('the tab orientation follows the width, also after the panel was reloaded', async (t) => {
    const page = setup(t);
    await page.open();
    window.syncNotificationPollingState({ category_counts: counts(1, 1) });
    await settle();
    assert.equal(page.summaryLoads(), 2);

    page.popover.getBoundingClientRect = () => ({ width: 360 });
    page.resizes.forEach((resize) => resize());
    assert.equal(page.resizes.length, 1);
    assert.equal(page.one('[role="tablist"]').getAttribute('aria-orientation'), 'horizontal');
});

test('polled counts wait for a closed or busy panel', async (t) => {
    const page = setup(t);
    await page.open();
    page.popover.popoverOpen = false;
    window.syncNotificationPollingState({ category_counts: counts(1, 0) });
    assert.equal(page.summaryLoads(), 1);
    assert.equal(page.container.dataset.notificationSummaryDirty, 'true');

    await page.open();
    assert.equal(page.summaryLoads(), 2, 'the next open refreshes it');
    page.one('[data-notification-mark-one]').dataset.processing = 'true';
    window.syncNotificationPollingState({ category_counts: counts(0, 0) });
    assert.equal(page.summaryLoads(), 2);
});

test('counts that change while the panel loads trigger one more load', async (t) => {
    const page = setup(t);
    page.one('#bell').click();
    window.syncNotificationPollingState({ category_counts: counts(1, 1) });
    await settle();
    assert.equal(page.summaryLoads(), 2);
    assert.equal(page.state(), 'loaded');
    assert.equal(page.container.dataset.notificationSummaryDirty, undefined);
});

test('marking one item keeps the panel open and reads the CSRF token when sending', async (t) => {
    const answers = [];
    const page = setup(t, { windowProperties: { AdasiSessionSync: { handlePollResponse: ({ status }) => answers.push(status) } } });
    await page.open();
    page.one('meta').setAttribute('content', 'rotated-token');
    page.routes['/notifications/a/read'] = json({ count: 1, category_counts: counts(1, 0), redirect: '/elsewhere' });
    const button = page.one('[data-notification-mark-one]');
    button.click();
    button.click();
    await settle();

    const [request, ...repeated] = page.requests.filter(({ method }) => method === 'POST');
    assert.equal(repeated.length, 0, 'a double click sends once');
    assert.equal(request.headers['X-CSRF-TOKEN'], 'rotated-token');
    assert.deepEqual(answers, [200], 'an ended session is noticed here as well');
    assert.equal(page.container.querySelectorAll('[data-notification-id="a"][data-notification-unread="0"]').length, 2, 'the item is read in both tabs');
    assert.equal(page.one('.notif-badge').textContent, '1');
    assert.equal(page.container.dataset.notificationSummarySig, 'all:1/2|chat:0/1');
    assert.equal(document.activeElement.dataset.notificationReadUrl, '/notifications/a/read');
    assert.deepEqual(page.opened, []);
});

test('a refused mark shows the reason and allows another try', async (t) => {
    const page = setup(t);
    await page.open();
    page.routes['/notifications/a/read'] = json({}, 500);
    page.one('[data-notification-mark-one]').click();
    await settle();
    assert.deepEqual(page.toasts, ['Mark failed']);
    assert.equal(page.one('[data-notification-mark-one]').disabled, false);
    assert.equal(page.one('[data-notification-mark-one]').dataset.processing, 'false');
});

test('a language switch without a reload reaches the messages of the panel', async (t) => {
    const page = setup(t);
    await page.open();
    page.one('[data-notification-dropdown]').setAttribute('data-notification-copy', JSON.stringify({ processing: 'Memproses', mark_failed: 'Gagal' }));
    window.dispatchEvent(new Event('adasi:locale-changed'));
    page.routes['/notifications/mark-all-read'] = json({}, 500);
    page.one('[data-notification-mark-form]').requestSubmit();
    assert.deepEqual([...page.loading], ['Memproses']);
    await settle();
    assert.deepEqual(page.toasts, ['Gagal']);
    assert.ok(navbar.includes('data-notification-copy="{{ json_encode('));
    assert.ok(read('resources/js/locale-switcher.js').includes("'data-notification-copy',"), 'the switch translates the attribute');
});

test('"mark all" marks the visible category only', async (t) => {
    const page = setup(t);
    await page.open();
    page.selectTab('chat');
    page.routes['/notifications/mark-all-read'] = json({ category: 'chat', unread_count: 0, category_counts: counts(1, 0) });
    page.one('[data-notification-mark-form]').requestSubmit();
    assert.deepEqual([...page.loading], ['Processing']);
    await settle();

    assert.equal(page.requests.at(-1).body.fields.category, 'chat');
    assert.equal(page.container.querySelector('[data-notification-item][data-notification-id="a"]').dataset.notificationUnread, '0');
    assert.equal(page.container.querySelector('[data-notification-item][data-notification-id="b"]').dataset.notificationUnread, '1');
    assert.equal(page.one('.notif-badge').classList.contains('tw:hidden'), true);
    assert.equal(page.one('[data-notification-mark-button]').disabled, true);
    assert.equal(page.loading.size, 0);
});

test('"mark all" on the first tab marks every item and shows the totals', async (t) => {
    const page = setup(t);
    await page.open();
    page.routes['/notifications/mark-all-read'] = json({ category: 'all', unread_count: 0, category_counts: counts(0, 0) });
    page.one('[data-notification-mark-form]').requestSubmit();
    window.syncNotificationMarkButton(page.one('[data-notification-dropdown]'));
    assert.equal(page.one('[data-notification-mark-button]').disabled, true, 'a poll leaves the running button alone');
    await settle();

    assert.equal(page.container.querySelectorAll('[data-notification-unread="1"]').length, 0);
    assert.equal(page.one('[data-notification-category-count="all"]').textContent, '2');
});

test('a failed "mark all" restores the button', async (t) => {
    const page = setup(t);
    await page.open();
    page.routes['/notifications/mark-all-read'] = json({}, 419);
    page.one('[data-notification-mark-form]').requestSubmit();
    await settle();
    assert.deepEqual(page.toasts, ['Mark failed']);
    assert.equal(page.one('[data-notification-mark-button]').disabled, false);
    assert.equal(page.container.querySelectorAll('[data-notification-unread="1"]').length, 3);
});

test('opening an item marks it as read, goes to its document and closes the dropdown', async (t) => {
    const page = setup(t);
    await page.open();
    page.routes['/notifications/a/read'] = json({ count: 1, category_counts: counts(1, 0), redirect: '/orders/1' });
    const item = page.one('[data-notification-read-url]');
    item.click();
    item.click();
    assert.equal(item.style.opacity, '0.6');
    await settle();
    assert.deepEqual(page.opened, ['/orders/1']);
    assert.equal(page.requests.filter(({ method }) => method === 'POST').length, 1);
    assert.deepEqual(page.hidden, ['bell']);
    assert.equal(item.style.opacity, '');
});

test('without a target the page reloads, except in the workspace shell', async (t) => {
    const page = setup(t);
    await page.open();
    page.routes['/notifications/a/read'] = json({ count: 1 });
    page.one('[data-notification-read-url]').click();
    await settle();
    assert.deepEqual(page.opened, ['reload']);

    window.AdasiWorkspaceShell = {};
    page.routes['/notifications/b/read'] = json({}, 500);
    page.container.querySelector('[data-notification-read-url="/notifications/b/read"]').click();
    await settle();
    assert.deepEqual(page.opened, ['reload']);
});

test('a target is never opened with an unsafe address', async (t) => {
    const page = setup(t, { windowProperties: { AdasiNavigateUrl: undefined } });
    await page.open();
    page.routes['/notifications/a/read'] = json({ redirect: 'javascript:alert(1)' });
    page.one('[data-notification-read-url]').click();
    await settle();
    assert.equal(window.location.href, 'https://portal.example.test/dashboard');
});

test('an answer from a realtime toast is applied to the panel and to a load in progress', async (t) => {
    const page = setup(t);
    window.syncNotificationReadState(null, 'a');
    page.one('#bell').click();
    window.syncNotificationReadState({ count: 0, category_counts: counts(0, 0) }, 'a');
    assert.equal(page.container.dataset.notificationSummaryDirty, 'true');
    assert.equal(page.one('.notif-badge').textContent, '0');
    assert.equal(page.one('#bell').getAttribute('aria-label'), window.AdasiI18n.t('js.notification.button_label'));
    await settle();
    assert.equal(page.summaryLoads(), 2);
});

test('the counts signature ignores key order and missing data', () => {
    assert.equal(countsSignature({ b: { unread: 1 }, a: { total: 2 } }), 'a:0/2|b:1/0');
    assert.equal(countsSignature(null), '');
});

test('mark all stays enabled when server unread count is positive even without unread DOM items', async (t) => {
    const page = setup(t);
    page.routes['/notifications/summary'] = html(`
        <div class="notification-panel">
            <div class="notification-menu" role="tablist">
                <button data-ui-tab class="notification-tab" data-notification-category="all" data-notification-category-title="Title all" data-notification-mark-label="Mark all" aria-selected="true">
                    <span data-notification-category-count="all" data-notification-unread-count="4" data-notification-total="34">4</span>
                </button>
            </div>
            <h2 data-notification-active-title></h2><p data-notification-unread-summary></p>
            <input type="checkbox" data-notification-unread-filter><button type="button" data-notification-close></button>
            <div class="notification-list"><div class="tab-pane" id="notif-pane-all"></div></div>
            <form action="/notifications/mark-all-read" data-notification-mark-form>
                <input name="category" value="all" data-notification-category-input>
                <button type="submit" data-notification-mark-button><span>Mark all</span></button>
            </form>
        </div>
    `);
    await page.open();
    assert.equal(page.one('[data-notification-mark-button]').disabled, false);
});
