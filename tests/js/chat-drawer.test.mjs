import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import { bootChatDrawerLauncher } from '../../resources/js/chat-drawer-launcher.js';
import { createChatDrawer } from '../../resources/js/chat-drawer.js';
import { createDrafts } from '../../resources/js/chat-drawer/drafts.js';
import { avatarHtml, escapeHtml, safeAvatarUrl } from '../../resources/js/chat-drawer/html.js';
import { acquireOverlayModality, releaseOverlayModality, resetOverlayModality } from '../../resources/js/overlay-modality.js';
import { fire, installDom, settle } from './helpers/mini-dom.mjs';
import { installI18n } from './i18n-fixture.mjs';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const partial = read('resources/views/partials/chat-drawer.blade.php');
const XSS = '<img src=x onerror=alert(1)>';

// Copy is asserted by its translation key.
const copy = Object.fromEntries([...partial.matchAll(/'(\w+)' => __\('([\w.]+)'\),/g)].map(([, name, key]) => [name, key]));
const icons = Object.fromEntries([...partial.matchAll(/'(\w+)' => \$chatIcon\(/g)].map(([, name]) => [name, `<svg data-icon="${name}"></svg>`]));
const urls = Object.fromEntries([...partial.matchAll(/'(\w+)' => route\(/g)].map(([, name]) => [name, `https://portal.example.test/${name}/__ID__`]));

/** The markup of the partial itself, so a renamed hook breaks these tests. */
function panelMarkup(negotiationWorkspace) {
    const start = partial.indexOf('<div id="chatDrawerScrim"');
    return partial.slice(start, partial.indexOf('@php', start))
        .replace(/@if\(\\App\\Support\\Negotiation\\NegotiationFeatures::workspaceEnabled\(\)\)([\s\S]*?)@endif/g, (_, content) => (negotiationWorkspace ? content : ''))
        .replace(/\{\{ __\('([^']+)'\) \}\}/g, '$1')
        .replace(/ :label="[^"]*"/g, '')
        .replace(/<(\/?)x-ui\.button/g, '<$1button')
        .replace(/<x-ui\.icon-button([^>]*)\/>/g, '<button type="button"$1><svg></svg></button>')
        .replace(/<x-ui\.[\w-]+[^>]*\/>/g, '<svg></svg>');
}

const answer = (body, status = 200) => ({ ok: status < 400, status, json: async () => body });
const conversation = (overrides = {}) => ({
    conversation: { id: 5, partner_name: 'PT Baja', partner_role: 'Supplier', context_label: 'REQ/12/2026/001', muted: false },
    can_message: true,
    context: { type: 'PR', title: 'REQ/12/2026/001', subtitle: 'Bidding', url: '/purchasing/requisitions/abc', fields: [{ label: 'Status', value: 'Bidding' }] },
    quick_actions: [],
    templates: [],
    messages: [message(10)],
    has_more_messages: false,
    ...overrides,
});
const message = (id, overrides = {}) => ({
    id, sender_name: 'PT Baja', body: `Message ${id}`, is_me: false, created_at: '2026-12-25T07:30:00Z',
    business_date: '2026-12-25', business_date_label: 'Friday, 25 Dec 2026', time: '14:30 WIB', ...overrides,
});

function setup(t, { negotiationWorkspace = false, page = '', load } = {}) {
    const config = { myId: 7, role: 'purchasing', negotiationWorkspace, timezone: 'Asia/Jakarta', timezoneLabel: 'WIB', urls, icons };
    const requests = [];
    const toasts = [];
    const loadingButtons = new Set();
    const routes = {};
    const drafts = new Map();
    const intervals = [];
    const undoDom = installDom(`
        <meta name="csrf-token" content="first-token">
        <a href="/conversations" id="opener" data-chat-drawer>Chat</a>
        ${page}${panelMarkup(negotiationWorkspace)}
        <script data-chat-drawer-config></script>
    `, installI18n({
        AdasiButton: { startLoading: (button) => loadingButtons.add(button), stopLoading: (button) => loadingButtons.delete(button) },
        AdasiToast: { show: (toast) => toasts.push(toast) },
        badgeUpdates: 0,
        updateBadges() { this.badgeUpdates += 1; },
    }));
    document.querySelector('[data-chat-drawer-config]').textContent = JSON.stringify(config);
    document.getElementById('chatDrawer').setAttribute('data-chat-copy', JSON.stringify(copy));
    document.getElementById('chatDrawer').setAttribute('data-chat-composer-labels', JSON.stringify({ send: 'Send' }));

    const stubs = {
        fetch: (url, options = {}) => {
            requests.push({ url, method: options.method ?? 'GET', headers: options.headers, body: options.body });
            const route = Object.keys(routes).find((name) => url.includes(`/${name}/`));
            return route ? Promise.resolve(routes[route]).then((result) => (typeof result === 'function' ? result(url) : result)) : new Promise(() => {});
        },
        FormData: class {
            constructor(form = null) { this.form = form; this.fields = []; }
            append(name, value) { this.fields.push([name, value]); }
        },
        DataTransfer: class {
            files = [];
            items = { add: (file) => this.files.push(file) };
        },
        sessionStorage: {
            getItem: (key) => drafts.get(key) ?? null,
            setItem: (key, value) => { drafts.set(key, value); },
            removeItem: (key) => { drafts.delete(key); },
        },
        setInterval: (callback, delay) => intervals.push({ callback, delay }),
        clearInterval: (id) => { if (id) intervals[id - 1] = null; },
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

    const loads = [];
    bootChatDrawerLauncher(load ?? (() => {
        loads.push(1);
        return Promise.resolve({ createChatDrawer });
    }));
    const byId = (id) => document.getElementById(id);
    return {
        byId, drafts, intervals, loads, loadingButtons, requests, routes, toasts,
        opener: byId('opener'),
        drawer: byId('chatDrawer'),
        input: byId('chatDrawerInput'),
        requested: (name) => requests.filter(({ url }) => url.includes(`/${name}/`)),
        messageIds: () => byId('chatDrawerMessages').querySelectorAll('[data-message-id]').map((row) => row.dataset.messageId),
        async open(id, data = conversation()) {
            routes.show = answer(data);
            window.openChatConversation(id);
            await settle();
        },
    };
}

test('the globals exist at once, and requests made before the module has loaded run once, in order', async (t) => {
    let resolveModule;
    let loadCount = 0;
    const chat = setup(t, { load: () => { loadCount += 1; return new Promise((resolve) => { resolveModule = resolve; }); } });
    const ran = [];

    chat.opener.focus();
    assert.equal(fire(chat.opener, 'click').defaultPrevented, true);
    assert.equal(chat.drawer.hidden, false, 'the panel opens without waiting for the module');
    window.openChatConversation(5);
    assert.deepEqual([loadCount, ran], [1, []]);

    resolveModule({ createChatDrawer: () => ({ openList: () => ran.push('list'), openConversation: (id) => ran.push(id) }) });
    await settle();
    assert.deepEqual(ran, ['list', 5]);

    window.openChatDrawer();
    assert.deepEqual([loadCount, ran], [1, ['list', 5, 'list']], 'later requests go straight to the loaded module');
});

test('closing the panel before the module has loaded cancels the request', async (t) => {
    let resolveModule;
    const ran = [];
    const chat = setup(t, { load: () => new Promise((resolve) => { resolveModule = resolve; }) });

    chat.opener.focus();
    chat.opener.click();
    fire(chat.drawer, 'keydown', { key: 'Escape' });
    resolveModule({ createChatDrawer: () => ({ openList: () => ran.push('list') }) });
    await settle();
    assert.deepEqual([chat.drawer.hidden, ran], [true, []]);

    chat.opener.click();
    assert.deepEqual(ran, ['list']);
});

test('a module that cannot be loaded closes the panel, says so, and is requested again by the next click', async (t) => {
    let attempts = 0;
    const chat = setup(t, {
        load: () => {
            attempts += 1;
            return attempts === 1 ? Promise.reject(new Error('offline')) : Promise.resolve({ createChatDrawer });
        },
    });

    chat.opener.focus();
    chat.opener.click();
    await settle();
    assert.equal(chat.drawer.hidden, true);
    assert.ok(document.activeElement === chat.opener);
    assert.deepEqual(chat.toasts.map(({ type, title, message }) => [type, title, message]), [['error', copy.open_failed, copy.open_help]]);

    chat.opener.click();
    await settle();
    assert.equal(chat.drawer.hidden, false);
    assert.equal(chat.requested('index').length, 1, 'the failed request is not replayed on top of the new one');
});

test('pages without the panel, such as workspace frames, keep their own handlers', (t) => {
    t.after(installDom('<a href="/conversations" data-chat-drawer>Chat</a>'));
    bootChatDrawerLauncher(() => assert.fail('nothing to load'));
    assert.equal(window.openChatDrawer, undefined);
    assert.equal(fire(document.querySelector('a'), 'click').defaultPrevented, false);
});

test('the panel holds focus while open and gives it back when it closes', async (t) => {
    const chat = setup(t);
    const modality = [];
    window.AdasiOverlayModality = {
        acquire: (element, { triggerEl }) => modality.push(['acquire', element.id, triggerEl.id]),
        release: (element) => modality.push(['release', element.id]),
    };
    chat.routes.index = answer({ conversations: [] });
    chat.opener.focus();
    chat.opener.click();
    await settle();
    assert.equal(document.activeElement.id, 'chatDrawerSearch');

    const close = chat.drawer.querySelector('button[data-chat-drawer-close]');
    close.focus();
    assert.equal(fire(chat.drawer, 'keydown', { key: 'Tab', shiftKey: true }).defaultPrevented, true);
    assert.equal(document.activeElement.id, 'chatDrawerSearch', 'Shift+Tab on the first control wraps to the last visible one');
    fire(chat.drawer, 'keydown', { key: 'Tab' });
    assert.ok(document.activeElement === close, 'Tab on the last control wraps to the first');

    chat.byId('chatDrawerTemplateMenu').popoverOpen = true;
    fire(chat.drawer, 'keydown', { key: 'Escape' });
    assert.equal(chat.drawer.hidden, false, 'Escape belongs to the open template menu first');
    chat.byId('chatDrawerTemplateMenu').popoverOpen = false;
    fire(chat.drawer, 'keydown', { key: 'Escape' });
    assert.deepEqual([chat.drawer.hidden, document.activeElement.id], [true, 'opener']);
    assert.deepEqual(modality, [['acquire', 'chatDrawer', 'opener'], ['release', 'chatDrawer']]);
});

test('a start form creates the conversation with the current token, then opens it in the panel', async (t) => {
    const chat = setup(t, { page: '<form data-chat-start-form action="/start/1"><button type="submit">Discuss</button></form>' });
    const form = document.querySelector('[data-chat-start-form]');
    document.querySelector('meta').setAttribute('content', 'rotated-token');
    chat.routes.start = answer({ success: true, conversation_id: 9 });
    chat.routes.show = answer(conversation());

    assert.equal(fire(form, 'submit').defaultPrevented, true);
    assert.equal(chat.loadingButtons.size, 1);
    await settle();
    const [request] = chat.requested('start');
    assert.deepEqual([request.method, request.headers['X-CSRF-TOKEN']], ['POST', 'rotated-token']);
    assert.ok(request.body.form === form);
    assert.equal(chat.requested('show')[0].url, 'https://portal.example.test/show/9');
    assert.equal(chat.loadingButtons.size, 0);

    chat.routes.start = answer({}, 500);
    form.requestSubmit();
    await settle();
    assert.deepEqual([chat.toasts[0].title, chat.loadingButtons.size], [copy.open_failed, 0]);
});

test('a conversation shows its header, context and messages, and polls from the last message', async (t) => {
    const chat = setup(t);
    await chat.open(5, conversation({ messages: [message(10), message(11)], has_more_messages: true }));
    assert.equal(chat.byId('chatDrawerTitle').textContent, 'PT Baja');
    assert.equal(chat.byId('chatDrawerListPane').classList.contains('tw:hidden'), true);
    assert.ok(document.activeElement === chat.input);
    assert.deepEqual(chat.messageIds(), ['10', '11']);

    chat.routes.latest = answer({ messages: [message(11), message(12)], read_receipts: [] });
    const [poll] = chat.intervals.filter(Boolean);
    assert.equal(poll.delay, 8000);
    poll.callback();
    await settle();
    assert.equal(chat.requested('latest')[0].url, 'https://portal.example.test/latest/5?after=11');
    assert.deepEqual(chat.messageIds(), ['10', '11', '12'], 'a message that is already there is not repeated');

    chat.routes.older = answer({ messages: [message(8), message(9)], has_more: true });
    document.querySelector('[data-chat-load-older]').click();
    await settle();
    chat.routes.older = answer({ messages: [message(7)], has_more: false });
    document.querySelector('[data-chat-load-older]').click();
    await settle();
    assert.deepEqual(chat.requested('older').map(({ url }) => url), [
        'https://portal.example.test/older/5?before=10',
        'https://portal.example.test/older/5?before=8',
    ]);
    assert.deepEqual(chat.messageIds(), ['7', '8', '9', '10', '11', '12']);
    assert.equal(document.querySelectorAll('[data-chat-older]').length, 0);

    document.hidden = true;
    poll.callback();
    document.hidden = false;
    window.AdasiSessionSync = { isSessionExpired: () => true };
    poll.callback();
    assert.equal(chat.requested('latest').length, 1, 'a hidden tab and an expired session do not poll');

    fire(chat.drawer, 'keydown', { key: 'Escape' });
    assert.deepEqual(chat.intervals.filter(Boolean), [], 'closing the panel stops polling');
});

test('a late answer for another conversation is ignored', async (t) => {
    const chat = setup(t);
    let answerFirst;
    chat.routes.show = (url) => (url.endsWith('/5')
        ? new Promise((resolve) => { answerFirst = () => resolve(answer(conversation())); })
        : answer(conversation({ messages: [message(77)] })));
    window.openChatConversation(5);
    await settle();
    window.openChatConversation(6);
    await settle();
    answerFirst();
    await settle();
    assert.deepEqual(chat.messageIds(), ['77']);
});

test('a conversation that cannot be opened says so and leaves the way back to the list', async (t) => {
    const chat = setup(t);
    const visible = (id) => !chat.byId(id).closest('[hidden], .tw\\:hidden');
    chat.routes.index = answer({ conversations: [] });
    chat.routes.show = answer({}, 403);
    window.openChatConversation(5);
    await settle();
    assert.equal(chat.drawer.querySelector('[role="alert"]').textContent.trim(), copy.failed_details);
    assert.deepEqual([visible('chatDrawerMessages'), visible('chatDrawerForm'), visible('chatDrawerListPane')], [true, false, false]);
    assert.equal(document.activeElement.id, 'chatDrawerBack');

    chat.byId('chatDrawerBack').click();
    await settle();
    assert.deepEqual([visible('chatDrawerListPane'), visible('chatDrawerMessages')], [true, false]);

    await chat.open(5);
    assert.equal(visible('chatDrawerForm'), true);
    chat.routes.show = answer({}, 500);
    window.openChatConversation(6);
    await settle();
    assert.equal(chat.byId('chatDrawerTitle').textContent, 'common.chat.title', 'the previous partner is not shown above the failure');
    assert.equal(visible('chatDrawerForm'), false, 'nothing can be sent to a conversation that did not open');
    assert.deepEqual(chat.intervals.filter(Boolean), []);
});

test('drafts stay with their conversation under the key that logout clears', async (t) => {
    const chat = setup(t);
    await chat.open(5);
    chat.input.value = 'Price for 5';
    fire(chat.input, 'input');
    assert.deepEqual([...chat.drafts], [['adasi_chat_draft_7_5', 'Price for 5']]);

    await chat.open(6);
    assert.equal(chat.input.value, '');
    chat.input.value = 'Text for 6 without an input event';
    await chat.open(5);
    assert.equal(chat.input.value, 'Price for 5');
    assert.equal(chat.drafts.get('adasi_chat_draft_7_6'), 'Text for 6 without an input event');
    for (const file of ['resources/js/session-sync.js', 'resources/js/auth-guest-session.js']) assert.match(read(file), /\^adasi_chat_draft_/);

    chat.routes.index = answer({ conversations: [] });
    chat.byId('chatDrawerBack').click();
    assert.deepEqual([chat.input.value, chat.drafts.size], ['', 2], 'going back to the list keeps the drafts');

    globalThis.sessionStorage = { getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); }, removeItem() { throw new Error('blocked'); } };
    const drafts = createDrafts(7);
    drafts.saveDraft('5', 'kept in memory');
    assert.equal(drafts.getDraft('5'), 'kept in memory');
    drafts.saveDraft('5', '   ');
    assert.equal(drafts.getDraft('5'), '', 'a blank draft is removed');
});

test('sending uses the current token, and Enter sends unless an input method is composing', async (t) => {
    const chat = setup(t);
    await chat.open(5);
    document.querySelector('meta').setAttribute('content', 'rotated-token');
    chat.routes.store = answer({ success: true, message: message(12, { is_me: true }) });
    chat.input.value = '  Hello  ';
    fire(chat.input, 'input');

    fire(chat.input, 'keydown', { key: 'Enter', isComposing: true });
    fire(chat.input, 'keydown', { key: 'Enter', keyCode: 229 });
    fire(chat.input, 'keydown', { key: 'Enter', shiftKey: true });
    assert.equal(chat.requested('store').length, 0);

    assert.equal(fire(chat.input, 'keydown', { key: 'Enter' }).defaultPrevented, true);
    chat.byId('chatDrawerForm').requestSubmit();
    assert.equal(chat.requested('store').length, 1, 'a second submit waits for the first');
    assert.equal(chat.byId('chatDrawerSend').getAttribute('aria-busy'), 'true');
    await settle();

    const [request] = chat.requested('store');
    assert.deepEqual([request.method, request.headers['X-CSRF-TOKEN'], request.body.fields], ['POST', 'rotated-token', [['body', 'Hello']]]);
    assert.deepEqual([chat.input.value, chat.drafts.size, chat.messageIds()], ['', 0, ['10', '12']]);
    assert.equal(chat.byId('chatDrawerSend').getAttribute('aria-busy'), null);
});

test('a failed send keeps text and files for a retry, also after leaving the conversation', async (t) => {
    const chat = setup(t);
    await chat.open(5);
    const files = chat.byId('chatDrawerAttachments');
    const quote = { name: `${XSS}.pdf` };
    files.files = [quote];
    fire(files, 'change');
    assert.doesNotMatch(chat.byId('chatDrawerAttachmentList').innerHTML, /<img/);
    chat.input.value = 'See attachment';
    chat.routes.store = answer({ message: 'File is too large.' }, 422);
    chat.byId('chatDrawerForm').requestSubmit();
    await settle();
    assert.equal(chat.byId('chatDrawerSendStatus').textContent, `${copy.not_sent}. File is too large.`);
    assert.equal(chat.byId('chatDrawerSendRetry').hidden, false);

    await chat.open(6);
    assert.deepEqual([chat.byId('chatDrawerSendStatus').textContent, files.files], ['', []]);
    await chat.open(5);
    assert.deepEqual([chat.input.value, files.files], ['See attachment', [quote]]);

    chat.routes.store = answer({ success: true, message: message(13) });
    chat.byId('chatDrawerSendRetry').click();
    await settle();
    assert.deepEqual(chat.requested('store')[1].body.fields, [['body', 'See attachment'], ['attachments[]', quote]]);
    assert.deepEqual([chat.byId('chatDrawerSendRetry').hidden, files.files], [true, []]);
});

test('muting asks for the opposite of the current state', async (t) => {
    const chat = setup(t);
    await chat.open(5);
    const toggle = chat.byId('chatDrawerMuteToggle');
    chat.routes.mute = answer({ muted: true });
    toggle.click();
    await settle();
    assert.deepEqual([toggle.getAttribute('aria-pressed'), toggle.getAttribute('aria-label')], ['true', copy.unmute]);
    chat.routes.mute = answer({ muted: false });
    toggle.click();
    await settle();
    assert.deepEqual([toggle.getAttribute('aria-pressed'), toggle.getAttribute('aria-label')], ['false', copy.mute]);
    assert.deepEqual(chat.requested('mute').map(({ method }) => method), ['POST', 'DELETE']);
});

test('a late mute answer does not change the conversation opened after it', async (t) => {
    const chat = setup(t);
    await chat.open(5);
    let answerMute;
    chat.routes.mute = () => new Promise((resolve) => { answerMute = () => resolve(answer({ muted: true })); });
    const toggle = chat.byId('chatDrawerMuteToggle');
    toggle.click();
    await settle();
    await chat.open(6);
    answerMute();
    await settle();
    assert.deepEqual([toggle.getAttribute('aria-pressed'), toggle.disabled], ['false', false]);
});

test('a quick action sends the note and the offer version the user saw', async (t) => {
    const chat = setup(t);
    const action = { key: 'accept', label: 'Accept', variant: 'success', requires_note: true, type: 'prompt', offer_version: 3 };
    await chat.open(5, conversation({ quick_actions: [action] }));
    window.AdasiAlert = { prompt: async () => ({ isConfirmed: true, value: '  Agreed ' }) };
    chat.routes.quick_action = answer({ success: true, message: message(14), context: null, quick_actions: [] });

    document.querySelector('[data-chat-action]').click();
    await settle();
    const [request] = chat.requested('quick_action');
    assert.deepEqual(JSON.parse(request.body), { action: 'accept', note: 'Agreed', expected_offer_version: '3' });
    assert.equal(request.headers['X-CSRF-TOKEN'], 'first-token');
    assert.deepEqual([chat.messageIds(), document.querySelector('[data-chat-action]')], [['10', '14'], null]);
    assert.equal(chat.toasts[0].type, 'success');
});

test('with the negotiation workspace on, the panel links to it and mounts its composer', async (t) => {
    const chat = setup(t, { negotiationWorkspace: true });
    const mounted = [];
    const composer = { pauses: 0, unsent: false, pause() { this.pauses += 1; }, resume() {}, destroy() {}, discardDraft() {}, hasUnsavedDraft() { return this.unsent; } };
    window.AdasiNegotiationDrawerReady = Promise.resolve({
        mountDrawer: (mount, options) => {
            mounted.push(options);
            return Object.assign(composer, { conversationId: options.conversationId, canMessage: options.canMessage, canNoteInternal: options.canNoteInternal });
        },
    });
    await chat.open(5, conversation({ workspace_url: '/conversations/abc', quick_actions: [{ key: 'accept', label: 'Accept' }] }));

    assert.equal(document.querySelectorAll('[data-chat-action]').length, 0);
    assert.equal(chat.byId('chatDrawerActions').querySelector('a').getAttribute('href'), '/conversations/abc');
    assert.deepEqual([chat.byId('chatDrawerForm').hidden, chat.byId('chatDrawerNegotiationComposer').hidden], [true, false]);
    assert.deepEqual([mounted[0].conversationId, mounted[0].latestMessageId, chat.intervals], ['5', 10, []]);

    mounted[0].onMessage(message(11));
    assert.deepEqual(chat.messageIds(), ['10', '11']);

    composer.unsent = true;
    window.AdasiAlert = { confirmDanger: async () => ({ isConfirmed: false }) };
    await chat.open(6);
    assert.equal(chat.requested('show').length, 1, 'an unsent draft keeps the user in the conversation');
});

test('the list names the document and the status once', async (t) => {
    const chat = setup(t);
    const row = (id, sla) => ({ id, partner_name: 'PT A', context_type: 'PR', context_label: 'PR: REQ/01', latest_preview: 'Hi', status_label: 'Waiting for supplier', sla });
    chat.routes.index = answer({ conversations: [
        row(1, { class: 'bg-info', label: 'Waiting for supplier' }),
        row(2, { class: 'bg-danger', label: 'Overdue' }),
        row(3, null),
    ] });
    window.openChatDrawer();
    await settle();

    const count = (text, part) => text.split(part).length - 1;
    const rows = [...chat.byId('chatDrawerList').querySelectorAll('[data-chat-conversation-id]')].map((button) => button.textContent);
    assert.deepEqual(rows.map((text) => count(text, 'Waiting for supplier')), [1, 1, 1]);
    assert.deepEqual(rows.map((text) => count(text, 'Overdue')), [0, 1, 0]);
    assert.deepEqual(rows.map((text) => count(text, 'PR')), [1, 1, 1]);
});

test('server and user text never becomes markup', async (t) => {
    const chat = setup(t);
    chat.routes.index = answer({ conversations: [{
        id: 5, partner_name: XSS, context_type: XSS, context_label: XSS, latest_preview: XSS, status_label: XSS,
        latest_time_display: XSS, latest_time_relative: XSS, unread_count: XSS, sla: { class: XSS, label: XSS },
    }] });
    window.openChatDrawer();
    await settle();
    assert.equal(chat.byId('chatDrawerList').querySelectorAll('[data-chat-conversation-id]').length, 1);

    const hostile = { label: XSS, key: XSS, url: `"${XSS}` };
    await chat.open(5, conversation({
        conversation: { partner_name: XSS, partner_role: XSS, partner_avatar_url: 'https://evil.example/profile/avatar' },
        context: { type: XSS, title: XSS, subtitle: XSS, url: `"${XSS}`, fields: [{ label: XSS, value: XSS }] },
        quick_actions: [hostile, { ...hostile, type: 'link' }],
        templates: [XSS],
        messages: [message(10, { body: XSS, sender_name: XSS, attachments: [{ url: `"${XSS}`, name: XSS }], business_date_label: XSS })],
    }));
    assert.deepEqual(chat.drawer.querySelectorAll('img'), []);
    assert.equal(chat.byId('chatDrawerMessages').querySelector('.chat-message-text').textContent, XSS);

    assert.equal(escapeHtml(`<a href="x">'&`), '&lt;a href=&quot;x&quot;&gt;&#039;&amp;');
    assert.equal(safeAvatarUrl('/users/ab12/avatar?v=2'), '/users/ab12/avatar?v=2');
    for (const url of ['https://evil.example/profile/avatar', 'javascript:alert(1)//profile/avatar', '/files/secret', '', null]) assert.equal(safeAvatarUrl(url), '', String(url));
    assert.match(avatarHtml(XSS, null), /&lt;/);
});

test('a language switch without a reload reaches the panel and the negotiation composer', async (t) => {
    const chat = setup(t, { negotiationWorkspace: true });
    let labels = null;
    window.AdasiNegotiationDrawerReady = Promise.resolve({ mountDrawer: (mount, options) => { labels = options.labels; return { pause() {} }; } });
    chat.routes.index = answer({ conversations: [] });
    window.openChatDrawer();
    await settle();
    fire(chat.drawer, 'keydown', { key: 'Escape' });

    chat.drawer.setAttribute('data-chat-copy', JSON.stringify({ ...copy, title: 'Negosiasi', empty_chats: 'Belum ada percakapan' }));
    chat.drawer.setAttribute('data-chat-composer-labels', JSON.stringify({ send: 'Kirim' }));
    window.dispatchEvent(new Event('adasi:locale-changed'));
    window.openChatDrawer();
    await settle();
    assert.equal(chat.byId('chatDrawerTitle').textContent, 'Negosiasi');
    assert.match(chat.byId('chatDrawerList').textContent, /Belum ada percakapan/);
    await chat.open(5);
    assert.deepEqual(labels, { send: 'Kirim' });

    for (const attribute of ['data-chat-copy', 'data-chat-composer-labels']) {
        assert.ok(partial.includes(`${attribute}="{{ json_encode(`));
        assert.ok(read('resources/js/locale-switcher.js').includes(`'${attribute}',`), `the switch translates ${attribute}`);
    }
});

test('the chat partial holds only markup and its JSON config', () => {
    assert.deepEqual([...partial.matchAll(/<script[^>]*>/g)].map(([tag]) => tag), ['<script type="application/json" data-chat-drawer-config>']);
    assert.doesNotMatch(partial, /@push|csrf_token/);
});

test('clicking the backdrop scrim outside the chat drawer closes it even with real overlay modality active', async (t) => {
    const chat = setup(t, { page: '<div id="mainWrapper"><button type="button">Outside</button></div>' });
    const doc = document;
    window.AdasiOverlayModality = {
        acquire: (element, options) => acquireOverlayModality(element, { ...options, doc }),
        release: (element, options) => releaseOverlayModality(element, { ...options, doc }),
    };
    t.after(() => resetOverlayModality(doc));

    chat.routes.index = answer({ conversations: [] });
    const scrim = chat.byId('chatDrawerScrim');
    const mainWrapper = chat.byId('mainWrapper');

    chat.opener.focus();
    chat.opener.click();
    await settle();

    assert.equal(chat.drawer.hidden, false);
    assert.equal(scrim.hidden, false);
    assert.equal(mainWrapper.inert, true, 'background workspace must be inert while chat drawer is open');
    assert.equal(Boolean(scrim.inert), false, 'chat drawer scrim must remain interactive for click-outside close');

    // Clicking the backdrop scrim outside the drawer must close it and restore background interactivity & focus.
    scrim.click();
    assert.equal(chat.drawer.hidden, true);
    assert.equal(scrim.hidden, true);
    assert.equal(Boolean(mainWrapper.inert), false);
    assert.equal(document.activeElement.id, 'opener');
});

test('chat drawer slides in smoothly when motion is allowed and supports RTL', () => {
    const css = read('resources/css/app.css');
    const motion = css.match(/@media \(prefers-reduced-motion: no-preference\)\s*\{[\s\S]*?\n\}/g)
        ?.find((rule) => rule.includes('.chat-drawer.show'));

    assert.ok(motion, 'Expected .chat-drawer.show animation inside prefers-reduced-motion: no-preference');
    assert.match(motion, /animation:\s*chat-drawer-enter\s+var\(--ui-motion-slow\)\s+var\(--ui-easing-standard\)/);
    assert.match(motion, /\.chat-drawer-scrim:not\(\[hidden\]\)\s*\{[\s\S]*?animation:\s*ui-smart-panel-scrim-in\s+var\(--ui-motion-fast\)\s+var\(--ui-easing-standard\)/);
    assert.match(motion, /:dir\(rtl\)\s+\.chat-drawer\.show\s*\{[\s\S]*?animation-name:\s*chat-drawer-enter-rtl/);
    assert.match(css, /@keyframes chat-drawer-enter\s*\{[\s\S]*?translateX\(100%\)/);
    assert.match(css, /@keyframes chat-drawer-enter-rtl\s*\{[\s\S]*?translateX\(-100%\)/);
});
