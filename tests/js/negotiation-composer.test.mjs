import assert from 'node:assert/strict';
import test from 'node:test';
import { getNegotiationComposer, mountNegotiationComposer } from '../../resources/js/negotiation/composer.js';
import { mountDrawer } from '../../resources/js/negotiation/drawer.js';
import { mountNegotiationParticipants } from '../../resources/js/negotiation/participants.js';

function createComposerDom() {
    class MockEl {
        constructor(tagName) {
            this.tagName = tagName.toUpperCase();
            this.ownerDocument = doc;
            this.parentNode = null;
            this.childNodes = [];
            this.dataset = {};
            this.attributes = new Map();
            this.listeners = new Map();
            this.className = '';
            this.hidden = false;
            this.disabled = false;
            this.readOnly = false;
            this.checked = false;
            this.value = '';
            this.name = '';
            this.type = '';
            this.files = [];
            this._text = '';
            this.classList = {
                add: (...cls) => {
                    const set = new Set(this.className.split(/\s+/).filter(Boolean));
                    cls.forEach((c) => set.add(c));
                    this.className = [...set].join(' ');
                },
                remove: (...cls) => {
                    const set = new Set(this.className.split(/\s+/).filter(Boolean));
                    cls.forEach((c) => set.delete(c));
                    this.className = [...set].join(' ');
                },
                toggle: (c, force) => {
                    const has = this.classList.contains(c);
                    const next = force === undefined ? !has : Boolean(force);
                    if (next) this.classList.add(c);
                    else this.classList.remove(c);
                },
                contains: (c) => this.className.split(/\s+/).includes(c),
            };
        }
        get children() { return this.childNodes.filter((n) => n.nodeType !== 3); }
        get textContent() { return this.childNodes.length ? this.childNodes.map((n) => n.textContent).join('') : this._text; }
        set textContent(v) { this.childNodes = []; this._text = String(v ?? ''); }
        setAttribute(k, v) {
            const s = String(v);
            this.attributes.set(k, s);
            if (k === 'id') this.id = s;
            if (k === 'name') this.name = s;
            if (k === 'type') this.type = s;
            if (k === 'value') this.value = s;
            if (k === 'class') this.className = s;
            if (k === 'hidden') this.hidden = true;
            if (k.startsWith('data-')) {
                const camel = k.slice(5).replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                this.dataset[camel] = s;
            }
        }
        getAttribute(k) { return this.attributes.has(k) ? this.attributes.get(k) : null; }
        hasAttribute(k) { return k === 'hidden' ? this.hidden : this.attributes.has(k); }
        removeAttribute(k) { this.attributes.delete(k); if (k === 'hidden') this.hidden = false; }
        append(...nodes) {
            for (const raw of nodes) {
                const node = typeof raw === 'string' ? { nodeType: 3, textContent: raw } : raw;
                if (!node) continue;
                node.parentNode = this;
                this.childNodes.push(node);
            }
        }
        replaceChildren(...nodes) { this.childNodes = []; this._text = ''; this.append(...nodes); }
        addEventListener(type, fn) {
            if (!this.listeners.has(type)) this.listeners.set(type, new Set());
            this.listeners.get(type).add(fn);
        }
        removeEventListener(type, fn) { this.listeners.get(type)?.delete(fn); }
        dispatchEvent(evt) {
            const event = { target: this, currentTarget: this, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...evt };
            for (const fn of [...(this.listeners.get(event.type) || [])]) fn(event);
            return !event.defaultPrevented;
        }
        requestSubmit() { this.dispatchEvent({ type: 'submit' }); }
        click() { this.dispatchEvent({ type: 'click' }); }
        focus() { doc.activeElement = this; }
        matchesSimple(sel) {
            let rest = sel.trim();
            if (rest.startsWith('#')) return this.id === rest.slice(1);
            const tagMatch = rest.match(/^[a-zA-Z0-9_-]+/);
            if (tagMatch) {
                if (this.tagName.toLowerCase() !== tagMatch[0].toLowerCase()) return false;
                rest = rest.slice(tagMatch[0].length);
            }
            for (const m of rest.matchAll(/\.([a-zA-Z0-9_-]+)/g)) {
                if (!this.classList.contains(m[1])) return false;
            }
            for (const m of rest.matchAll(/\[([^\]=]+)(?:=["']?([^\]"']*)["']?)?\]/g)) {
                const [, k, v] = m;
                if (v === undefined) {
                    if (!this.hasAttribute(k)) return false;
                } else if (this.getAttribute(k) !== v) {
                    return false;
                }
            }
            return true;
        }
        matchesSelector(sel) {
            const chain = sel.trim().split(/\s+/);
            if (!this.matchesSimple(chain[chain.length - 1])) return false;
            if (chain.length === 1) return true;
            let cur = this.parentNode;
            for (let i = chain.length - 2; i >= 0; i -= 1) {
                while (cur && !cur.matchesSimple?.(chain[i])) cur = cur.parentNode;
                if (!cur) return false;
                cur = cur.parentNode;
            }
            return true;
        }
        querySelectorAll(sel) {
            const parts = sel.split(',').map((s) => s.trim());
            const out = [];
            const walk = (node) => {
                for (const child of node.children) {
                    if (parts.some((p) => child.matchesSelector(p))) out.push(child);
                    walk(child);
                }
            };
            walk(this);
            return out;
        }
        querySelector(sel) { return this.querySelectorAll(sel)[0] ?? null; }
    }
    const doc = {
        baseURI: 'https://portal.example.test/',
        body: null,
        activeElement: null,
        createElement: (tag) => new MockEl(tag),
        querySelector: (sel) => doc.body.querySelector(sel),
        querySelectorAll: (sel) => doc.body.querySelectorAll(sel),
    };
    doc.body = new MockEl('body');
    const meta = doc.createElement('meta');
    meta.setAttribute('name', 'csrf-token');
    meta.setAttribute('content', 'csrf-123');
    doc.body.append(meta);
    return doc;
}

function createMemoryStorage() {
    const map = new Map();
    return {
        getItem: (k) => (map.has(k) ? map.get(k) : null),
        setItem: (k, v) => map.set(k, String(v)),
        removeItem: (k) => map.delete(k),
        entries: () => [...map.entries()],
    };
}

test('buyer dual-channel composer isolates drafts and files per channel, keeps internal notes out of localStorage, and integrates unsaved guard', async () => {
    const doc = createComposerDom();
    const mount = doc.createElement('div');
    doc.body.append(mount);
    const storage = createMemoryStorage();
    const queuedCalls = [];
    const fetchCalls = [];
    let dirtyFn = null;
    let dirtyUnregistered = false;

    const composer = mountNegotiationComposer(mount, {
        role: 'purchasing',
        userId: 12,
        conversationId: 'conv-abc',
        partnerName: 'PT Steelindo',
        sendUrl: '/conversations/conv-abc/messages',
        canMessage: true,
        canNoteInternal: true,
        storage,
        documentObj: doc,
        unsavedGuard: {
            registerDirtySource: (fn) => {
                dirtyFn = fn;
                return () => { dirtyUnregistered = true; };
            },
        },
        sendQueue: {
            enqueueExternalText: async (payload) => {
                queuedCalls.push(payload);
                return payload;
            },
        },
        fetchImpl: async (url, init) => {
            fetchCalls.push({ url: String(url), init });
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    success: true,
                    message: { id: 401, visibility: 'internal', body: 'CONFIDENTIAL-MARGIN-7%' },
                }),
            };
        },
    });

    const toggleBtns = mount.querySelectorAll('[data-negotiation-channel-switch]');
    assert.equal(toggleBtns.length, 1, 'Buyer with noteInternal must see one inline internal-note toggle button');
    assert.equal(mount.querySelectorAll('input[type="radio"]').length, 0, 'Channel switch uses an inline toggle button, not radio tabs');
    const toggleBtn = toggleBtns[0];
    const banner = mount.querySelector('[data-neg-internal-banner]');
    const textarea = mount.querySelector('textarea');
    const submitBtn = mount.querySelector('[data-neg-composer-submit]');

    assert.equal(composer.getChannel(), 'external');
    assert.equal(toggleBtn.getAttribute('aria-pressed'), 'false');
    assert.equal(banner.hidden, true);
    assert.equal(textarea.getAttribute('placeholder'), 'Message PT Steelindo...');
    assert.match(submitBtn.textContent, /PT Steelindo/);

    // Click inline toggle to enter Internal Note mode.
    toggleBtn.click();
    assert.equal(composer.getChannel(), 'internal');
    assert.equal(toggleBtn.getAttribute('aria-pressed'), 'true');
    assert.equal(banner.hidden, false);
    assert.match(banner.textContent, /Only ADASI team can read this/i);
    assert.match(textarea.getAttribute('placeholder'), /internal note/i);
    assert.match(submitBtn.textContent, /Save internal note/i);

    textarea.value = 'CONFIDENTIAL-MARGIN-7%';
    textarea.dispatchEvent({ type: 'input' });
    composer.setFiles('internal', [{ name: 'cost-sheet.xlsx', size: 1024 }]);

    // Internal note NEVER touches localStorage and marks unsaved dirty guard true.
    assert.equal(storage.entries().some(([, v]) => v.includes('CONFIDENTIAL-MARGIN-7%')), false);
    assert.equal(dirtyFn(), true, 'Unsaved internal draft must register as dirty');

    // Click inline toggle again to return to external: internal text and files MUST NOT leak.
    toggleBtn.click();
    assert.equal(composer.getChannel(), 'external');
    assert.equal(toggleBtn.getAttribute('aria-pressed'), 'false');
    assert.equal(banner.hidden, true);
    assert.equal(textarea.getAttribute('placeholder'), 'Message PT Steelindo...');
    assert.equal(textarea.value, '');
    assert.equal(composer.getFiles('external').length, 0);
    assert.equal(submitBtn.disabled, true, 'Empty external composer keeps circular Send button disabled');

    // Submitting while external is empty does NOT send the internal note.
    await composer.submit();
    assert.equal(queuedCalls.length, 0);
    assert.equal(fetchCalls.length, 0);

    // External text goes through sendQueue; internal note goes directly via POST (never offline queue).
    textarea.value = 'Please confirm delivery date.';
    textarea.dispatchEvent({ type: 'input' });
    assert.equal(submitBtn.disabled, false);
    await composer.submit();
    assert.equal(queuedCalls.length, 1);
    assert.equal(queuedCalls[0].body, 'Please confirm delivery date.');
    assert.equal(submitBtn.disabled, true, 'Send button disables again after successful send');

    composer.setChannel('internal');
    assert.equal(textarea.value, 'CONFIDENTIAL-MARGIN-7%');
    await composer.submit();
    assert.equal(fetchCalls.length, 1);
    assert.equal(queuedCalls.length, 1, 'Internal note must never enter external offline sendQueue');

    // Opening another conversation resets to external with clean draft and updated recipient placeholder.
    composer.setConversation({ conversationId: 'conv-other', partnerName: 'PT Baru', sendUrl: '/conversations/conv-other/messages', canMessage: true, canNoteInternal: true });
    assert.equal(composer.getChannel(), 'external');
    assert.equal(mount.querySelector('[data-negotiation-channel-switch]').getAttribute('aria-pressed'), 'false');
    assert.equal(mount.querySelector('[data-neg-internal-banner]').hidden, true);
    assert.equal(textarea.value, '');
    assert.equal(textarea.getAttribute('placeholder'), 'Message PT Baru...');

    composer.destroy();
    assert.equal(dirtyUnregistered, true);
});

test('supplier composer never renders internal channel markup and guards Enter during IME composition', async () => {
    const doc = createComposerDom();
    const mount = doc.createElement('div');
    doc.body.append(mount);
    const queued = [];

    const composer = mountNegotiationComposer(mount, {
        role: 'supplier',
        userId: 55,
        conversationId: 'conv-sup',
        partnerName: 'ADASI Purchasing',
        sendUrl: '/conversations/conv-sup/messages',
        canMessage: true,
        canNoteInternal: true, // Even if passed true by mistake, supplier role must block it.
        documentObj: doc,
        storage: createMemoryStorage(),
        sendQueue: {
            enqueueExternalText: async (p) => { queued.push(p); return p; },
        },
    });

    assert.equal(mount.querySelectorAll('input[type="radio"]').length, 0, 'Supplier must not receive internal channel radio markup');
    assert.equal(mount.querySelectorAll('[data-negotiation-channel-switch]').length, 0, 'Supplier must not receive inline internal toggle markup');
    assert.equal(mount.querySelectorAll('[data-channel-option="internal"]').length, 0);
    assert.equal(mount.querySelector('[data-neg-internal-banner]'), null);
    assert.doesNotMatch(mount.textContent, /Only ADASI team/i);
    composer.setChannel('internal');
    assert.equal(composer.getChannel(), 'external');

    const textarea = mount.querySelector('textarea');
    textarea.value = '日本語テスト';
    textarea.dispatchEvent({ type: 'input' });

    // IME composing Enter (isComposing=true) must NOT submit.
    textarea.dispatchEvent({ type: 'keydown', key: 'Enter', shiftKey: false, isComposing: true, keyCode: 13 });
    // Safari IME Enter (keyCode=229) must NOT submit.
    textarea.dispatchEvent({ type: 'keydown', key: 'Enter', shiftKey: false, isComposing: false, keyCode: 229 });
    // Shift+Enter must NOT submit.
    textarea.dispatchEvent({ type: 'keydown', key: 'Enter', shiftKey: true, isComposing: false, keyCode: 13 });
    await new Promise((r) => setTimeout(r, 10));
    assert.equal(queued.length, 0);

    // Regular Enter submits cleanly.
    textarea.dispatchEvent({ type: 'keydown', key: 'Enter', shiftKey: false, isComposing: false, keyCode: 13 });
    await new Promise((r) => setTimeout(r, 10));
    assert.equal(queued.length, 1);
    assert.equal(queued[0].body, '日本語テスト');

    composer.destroy();
});

test('participants panel protects last OWNER from removal and supports join/remove for buyers only', async () => {
    const doc = createComposerDom();
    const mount = doc.createElement('div');
    doc.body.append(mount);
    const requests = [];

    const ctrl = mountNegotiationParticipants(mount, {
        role: 'purchasing',
        participantsUrl: '/conversations/conv-1/participants',
        participantDestroyUrlTemplate: '/conversations/conv-1/participants/__PARTICIPANT__',
        canManageParticipants: true,
        canJoin: false,
        participants: [
            { id: 'p-owner', name: 'Owner Buyer', role: 'OWNER', side: 'BUYER', can_decide: true, joined_at: '2026-12-18T02:00:00Z' },
            { id: 'p-collab', name: 'Collab Buyer', role: 'COLLABORATOR', side: 'BUYER', can_decide: false, joined_at: '2026-12-18T03:00:00Z' },
            { id: 'p-sup', name: 'PT Supplier', role: 'OWNER', side: 'SUPPLIER', can_decide: false, joined_at: '2026-12-18T02:00:00Z' },
        ],
        documentObj: doc,
        confirmRemove: async () => true,
        fetchImpl: async (url, init) => {
            requests.push({ url: String(url), method: init.method });
            return { ok: true, status: 200, json: async () => ({ success: true }) };
        },
    });

    const removeButtons = mount.querySelectorAll('[data-participant-remove]');
    assert.equal(removeButtons.length, 1, 'Only non-OWNER buyer participants may have a Remove button');
    assert.equal(removeButtons[0].dataset.participantRemove, 'p-collab');

    removeButtons[0].click();
    await new Promise((r) => setTimeout(r, 10));
    assert.equal(requests.length, 1);
    assert.equal(requests[0].method, 'DELETE');
    assert.match(requests[0].url, /\/participants\/p-collab$/);

    ctrl.destroy();
});

test('adding a participant updates table and callback immediately from POST response without recreating the form or clearing Join', async () => {
    const doc = createComposerDom();
    const mount = doc.createElement('div');
    doc.body.append(mount);
    const updatedCounts = [];
    const requests = [];

    const initial = [
        { id: 'p-owner', name: 'Owner Buyer', role: 'OWNER', side: 'BUYER', can_decide: true, joined_at: '2026-12-18T02:00:00Z', joined_at_display: '18 Dec 2026 09:00' },
    ];
    const afterAdd = [
        ...initial,
        { id: 'p-new', name: 'Second Buyer', role: 'COLLABORATOR', side: 'BUYER', can_decide: true, joined_at: '2026-12-22T02:00:00Z', joined_at_display: '22 Dec 2026 09:00' },
    ];

    const ctrl = mountNegotiationParticipants(mount, {
        role: 'purchasing',
        participantsUrl: '/conversations/conv-po/participants',
        canManageParticipants: true,
        canJoin: true,
        participants: initial,
        eligibleBuyerUsers: [{ id: 88, name: 'Second Buyer' }],
        documentObj: doc,
        onParticipantsUpdated: (next) => updatedCounts.push(next.length),
        fetchImpl: async (url, init) => {
            requests.push({ url: String(url), method: init.method, body: JSON.parse(init.body) });
            return {
                ok: true,
                status: 200,
                json: async () => ({ success: true, participant_id: 'p-new', participants: afterAdd }),
            };
        },
    });

    const form = mount.querySelector('form.neg-participants__add-form');
    const userSelect = mount.querySelector('select[name="user_id"]');
    const roleSelect = mount.querySelector('select[name="role"]');
    const decideCheck = mount.querySelector('input[name="can_decide"]');

    userSelect.value = '88';
    roleSelect.value = 'COLLABORATOR';
    decideCheck.checked = true;

    // Unchanged background poll snapshot must NOT recreate the form or clear user selection.
    ctrl.setParticipants([...initial]);
    assert.equal(mount.querySelector('form.neg-participants__add-form'), form);
    assert.equal(userSelect.value, '88');

    form.requestSubmit();
    await new Promise((r) => setTimeout(r, 15));

    assert.equal(requests.length, 1);
    assert.equal(requests[0].body.user_id, 88);
    assert.equal(requests[0].body.can_decide, true);
    assert.equal(mount.querySelectorAll('[data-participant-row]').length, 2, 'New participant row must render immediately from POST response');
    assert.match(mount.textContent, /2 active/);
    assert.match(mount.textContent, /Second Buyer/);
    assert.deepEqual(updatedCounts, [2]);
    assert.equal(userSelect.value, '', 'User dropdown must reset after successful add');
    assert.equal(decideCheck.checked, false, 'Decision checkbox must reset after successful add');
    assert.ok(mount.querySelector('[data-participant-join]'), 'Adding another user must not hide self Join button');
    assert.equal(mount.querySelector('form.neg-participants__add-form'), form, 'Form element must remain mounted across list refreshes');

    ctrl.destroy();
});

test('multiple composer instances (workspace + drawer) stay isolated per root and preserve attachments on send failure', async () => {
    const doc = createComposerDom();
    const wsRoot = doc.createElement('div');
    const drawerRoot = doc.createElement('div');
    doc.body.append(wsRoot, drawerRoot);

    const wsSent = [];
    const drawerSent = [];
    let failNext = true;

    const wsComposer = mountNegotiationComposer(wsRoot, {
        role: 'purchasing',
        userId: 7,
        conversationId: 'conv-ws',
        partnerName: 'PT Satu',
        sendUrl: '/conversations/conv-ws/messages',
        canMessage: true,
        canNoteInternal: true,
        storage: createMemoryStorage(),
        documentObj: doc,
        onMessageSent: (p) => wsSent.push(p),
        fetchImpl: async () => {
            if (failNext) {
                failNext = false;
                return { ok: false, status: 422, json: async () => ({ message: 'File rejected' }) };
            }
            return { ok: true, status: 200, json: async () => ({ success: true, message: { id: 901 } }) };
        },
    });

    const drawerComposer = mountNegotiationComposer(drawerRoot, {
        role: 'purchasing',
        userId: 7,
        conversationId: 'conv-drawer',
        partnerName: 'PT Dua',
        sendUrl: '/conversations/conv-drawer/messages',
        canMessage: true,
        canNoteInternal: true,
        storage: createMemoryStorage(),
        documentObj: doc,
        onMessageSent: (p) => drawerSent.push(p),
        sendQueue: { enqueueExternalText: async (p) => p },
    });

    assert.notEqual(
        wsRoot.querySelector('textarea').id,
        drawerRoot.querySelector('textarea').id,
        'Concurrent workspace and drawer composers must generate distinct per-root control IDs',
    );

    wsComposer.setDraft('external', 'Attached spec');
    wsComposer.setFiles('external', [{ name: 'spec.pdf', size: 2048 }]);
    const failed = await wsComposer.submit();
    assert.equal(failed.ok, false);
    assert.equal(wsComposer.getDraft('external'), 'Attached spec', 'Failed attachment send must preserve text');
    assert.equal(wsComposer.getFiles('external').length, 1, 'Failed attachment send must preserve selected files');

    const retried = await wsComposer.submit();
    assert.equal(retried.ok, true);
    assert.equal(wsSent.length, 1);
    assert.equal(drawerSent.length, 0);

    drawerComposer.setDraft('external', 'Drawer ping');
    await drawerComposer.submit();
    assert.equal(drawerSent.length, 1);

    wsComposer.destroy();
    drawerComposer.destroy();
});


test('drawer uses the shared composer, retains drafts on pause, and discards only when explicitly requested', () => {
    const doc = createComposerDom();
    const root = doc.createElement('div');
    doc.body.append(root);
    const storage = createMemoryStorage();
    const drawer = mountDrawer(root, {
        role: 'purchasing', userId: 12, conversationId: 'drawer-test', latestMessageId: 0,
        latestUrl: 'https://portal.example.test/conversations/drawer-test/messages/latest',
        sendUrl: 'https://portal.example.test/conversations/drawer-test/messages',
        canMessage: true, canNoteInternal: true, storage, documentObj: doc,
        labels: { notSent: 'Not sent' }, onMessage: () => {},
    });
    try {
        const composer = getNegotiationComposer(root);
        composer.setDraft('external', 'external draft');
        composer.setDraft('internal', 'private draft');
        drawer.pause();
        drawer.resume(0);
        assert.equal(drawer.hasUnsavedDraft(), true);
        assert.equal(composer.getDraft('internal'), 'private draft');
        assert.ok(storage.entries().every(([, value]) => !value.includes('private draft')));
        drawer.discardDraft();
        assert.equal(drawer.hasUnsavedDraft(), false);
        assert.equal(storage.entries().length, 0);
    } finally {
        drawer.destroy();
    }
    assert.equal(getNegotiationComposer(root), null);
});

test('composer sets neutral/busy/error semantic status tones and aria-busy during send instead of red Sending text', async () => {
    const doc = createComposerDom();
    const mount = doc.createElement('div');
    doc.body.append(mount);
    let resolveFetch;
    const composer = mountNegotiationComposer(mount, {
        role: 'purchasing',
        userId: 9,
        conversationId: 'conv-tone',
        partnerName: 'PT Krakatau',
        sendUrl: '/conversations/conv-tone/messages',
        canMessage: true,
        canNoteInternal: true,
        storage: createMemoryStorage(),
        documentObj: doc,
        fetchImpl: () => new Promise((resolve) => { resolveFetch = resolve; }),
    });

    const statusEl = mount.querySelector('[data-neg-composer-status]');
    const submitBtn = mount.querySelector('[data-neg-composer-submit]');

    // Internal note send stays in-flight: must report busy tone (never error) & aria-busy="true".
    composer.setChannel('internal');
    composer.setDraft('internal', 'Checking margin');
    const pendingSend = composer.submit();
    assert.equal(statusEl.dataset.statusTone, 'busy');
    assert.equal(submitBtn.getAttribute('aria-busy'), 'true');

    // Failure switches tone to error and exposes Retry.
    resolveFetch({ ok: false, status: 500, json: async () => ({ message: 'Server error' }) });
    await pendingSend;
    assert.equal(statusEl.dataset.statusTone, 'error');
    assert.equal(submitBtn.getAttribute('aria-busy'), null);
    assert.equal(mount.querySelector('[data-neg-composer-retry]').hidden, false);

    // Read-only state sets neutral tone (never red error).
    composer.setConversation({
        conversationId: 'conv-tone',
        partnerName: 'PT Krakatau',
        sendUrl: '/conversations/conv-tone/messages',
        canMessage: false,
        canNoteInternal: false,
    });
    assert.equal(statusEl.dataset.statusTone, 'neutral');

    composer.destroy();
});

test('adaptive pill composer toggles ready state, expanded shape, and attachment count badge accurately', async () => {
    const doc = createComposerDom();
    const mount = doc.createElement('div');
    doc.body.append(mount);

    const composer = mountNegotiationComposer(mount, {
        role: 'purchasing',
        userId: 21,
        conversationId: 'conv-pill',
        partnerName: 'PT. Nippon Steel Trading',
        sendUrl: '/conversations/conv-pill/messages',
        canMessage: true,
        canNoteInternal: true,
        storage: createMemoryStorage(),
        documentObj: doc,
        fetchImpl: async () => ({
            ok: true,
            status: 200,
            json: async () => ({ success: true, message: { id: 501 } }),
        }),
    });

    const form = mount.querySelector('[data-neg-composer-form]');
    const shell = mount.querySelector('.neg-composer__shell');
    const textarea = mount.querySelector('textarea');
    const submitBtn = mount.querySelector('[data-neg-composer-submit]');
    const badge = mount.querySelector('[data-neg-composer-file-count]');

    // Empty initial state: disabled button, compact single-line capsule, hidden badge.
    assert.equal(submitBtn.disabled, true);
    assert.equal(form.classList.contains('neg-composer--ready'), false);
    assert.equal(shell.classList.contains('neg-composer__shell--expanded'), false);
    assert.equal(badge.hidden, true);
    assert.equal(badge.textContent, '');

    // Whitespace-only input keeps button disabled.
    textarea.value = '   ';
    textarea.dispatchEvent({ type: 'input' });
    assert.equal(submitBtn.disabled, true);
    assert.equal(form.classList.contains('neg-composer--ready'), false);

    // Single-line text enables Send without expanding the capsule radius.
    textarea.value = 'Confirmed FOB price.';
    textarea.dispatchEvent({ type: 'input' });
    assert.equal(submitBtn.disabled, false);
    assert.equal(form.classList.contains('neg-composer--ready'), true);
    assert.equal(shell.classList.contains('neg-composer__shell--expanded'), false);

    // Multiline text expands capsule radius.
    textarea.value = 'Line 1\nLine 2';
    textarea.dispatchEvent({ type: 'input' });
    assert.equal(shell.classList.contains('neg-composer__shell--expanded'), true);

    // Clearing back to empty collapses capsule and disables Send.
    composer.clearDraft('external');
    assert.equal(submitBtn.disabled, true);
    assert.equal(shell.classList.contains('neg-composer__shell--expanded'), false);

    // Attaching files enables Send (even with empty text), expands capsule, and updates badge count.
    composer.setFiles('external', [{ name: 'quote.pdf', size: 2048 }]);
    assert.equal(submitBtn.disabled, false);
    assert.equal(shell.classList.contains('neg-composer__shell--expanded'), true);
    assert.equal(badge.hidden, false);
    assert.equal(badge.textContent, '1');

    composer.setFiles('external', [
        { name: 'quote.pdf', size: 2048 },
        { name: 'mill-cert.pdf', size: 4096 },
    ]);
    assert.equal(badge.textContent, '2');

    // Successful submit clears files, hides badge, collapses capsule, and disables Send.
    const res = await composer.submit();
    assert.equal(res.ok, true);
    assert.equal(badge.hidden, true);
    assert.equal(badge.textContent, '');
    assert.equal(shell.classList.contains('neg-composer__shell--expanded'), false);
    assert.equal(submitBtn.disabled, true);

    // Internal toggle shortcut hint & tooltip update accurately.
    const toggleBtn = mount.querySelector('[data-negotiation-channel-switch]');
    assert.match(submitBtn.getAttribute('data-ui-tooltip'), /Send to PT\. Nippon Steel Trading/);
    assert.match(submitBtn.getAttribute('data-ui-tooltip'), /Enter to send/);
    assert.match(toggleBtn.getAttribute('data-ui-tooltip'), /Switch to internal note/);
    toggleBtn.click();
    assert.match(submitBtn.getAttribute('data-ui-tooltip'), /Save internal note/);
    assert.match(toggleBtn.getAttribute('data-ui-tooltip'), /PT\. Nippon Steel Trading/);

    composer.destroy();
});
