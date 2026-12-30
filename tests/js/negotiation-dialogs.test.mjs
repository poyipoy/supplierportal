import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    createDialogRequestSession,
    mountNegotiationDialogs,
} from '../../resources/js/negotiation/dialogs.js';
import { createNegotiationStateStore } from '../../resources/js/negotiation/state.js';

const root = fileURLToPath(new URL('../..', import.meta.url));

const UUID_V4_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;

function createDialogDom() {
    class MockEl {
        constructor(tagName, attrs = {}) {
            this.tagName = tagName.toUpperCase();
            this.ownerDocument = doc;
            this.parentNode = null;
            this.parentElement = null;
            this.childNodes = [];
            this.dataset = {};
            this.attributes = new Map();
            this.listeners = new Map();
            this.className = '';
            this.hidden = false;
            this.disabled = false;
            this.open = false;
            this.value = '';
            this.name = '';
            this.type = '';
            this.returnValue = '';
            this.isConnected = true;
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
                contains: (c) => this.className.split(/\s+/).includes(c),
            };
            for (const [k, v] of Object.entries(attrs)) this.setAttribute(k, v);
        }
        get children() { return this.childNodes.filter((n) => n.nodeType !== 3); }
        get firstElementChild() { return this.children[0] ?? null; }
        get textContent() { return this.childNodes.length ? this.childNodes.map((n) => n.textContent).join('') : this._text; }
        set textContent(v) { this.childNodes = []; this._text = String(v ?? ''); }
        setAttribute(k, v) {
            const s = String(v);
            this.attributes.set(k, s);
            if (k === 'id') this.id = s;
            if (k === 'name') this.name = s;
            if (k === 'type') this.type = s;
            if (k === 'class') this.className = s;
            if (k === 'hidden') this.hidden = true;
            if (k === 'open') this.open = true;
            if (k.startsWith('data-')) {
                const camel = k.slice(5).replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                this.dataset[camel] = s;
            }
        }
        getAttribute(k) { return this.attributes.has(k) ? this.attributes.get(k) : null; }
        hasAttribute(k) { return k === 'hidden' ? this.hidden : k === 'open' ? this.open : this.attributes.has(k); }
        removeAttribute(k) {
            this.attributes.delete(k);
            if (k === 'hidden') this.hidden = false;
            if (k === 'open') this.open = false;
        }
        append(...nodes) {
            for (const raw of nodes) {
                const node = typeof raw === 'string' ? { nodeType: 3, textContent: raw } : raw;
                if (!node) continue;
                node.parentNode = this;
                node.parentElement = this;
                this.childNodes.push(node);
            }
        }
        replaceChildren(...nodes) {
            this.childNodes = [];
            this._text = '';
            this.append(...nodes);
        }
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
        showModal() {
            this.open = true;
            this.setAttribute('open', '');
        }
        close(returnValue = '') {
            this.open = false;
            this.returnValue = returnValue;
            this.removeAttribute('open');
            this.dispatchEvent({ type: 'close' });
        }
        focus() { doc.activeElement = this; }
        contains(target) {
            let cur = target;
            while (cur) {
                if (cur === this) return true;
                cur = cur.parentElement;
            }
            return false;
        }
        click() { this.dispatchEvent({ type: 'click' }); }
        matchesSelector(sel) {
            if (sel.startsWith('#')) return this.id === sel.slice(1);
            if (sel.startsWith('.')) return this.classList.contains(sel.slice(1));
            if (sel.startsWith('[') && sel.endsWith(']')) {
                const inner = sel.slice(1, -1);
                const eqIdx = inner.indexOf('=');
                if (eqIdx === -1) return this.hasAttribute(inner);
                const k = inner.slice(0, eqIdx);
                const v = inner.slice(eqIdx + 1).replace(/^["']|["']$/g, '');
                return this.getAttribute(k) === v;
            }
            return this.tagName.toLowerCase() === sel.toLowerCase();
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
        nodeType: 9,
        baseURI: 'https://portal.example.test/',
        defaultView: globalThis,
        body: null,
        activeElement: null,
        createElement: (tag) => new MockEl(tag),
        querySelector: (sel) => doc.body.querySelector(sel),
        querySelectorAll: (sel) => doc.body.querySelectorAll(sel),
        getElementById: (id) => doc.body.querySelector(`#${id}`),
    };
    doc.body = new MockEl('body');
    doc.activeElement = doc.body;
    const meta = doc.createElement('meta');
    meta.setAttribute('name', 'csrf-token');
    meta.setAttribute('content', 'csrf-test-token');
    doc.body.append(meta);
    return doc;
}

test('createDialogRequestSession reuses UUID v4 for identical retry, regenerates on payload change or reopen, and prevents double submit', () => {
    const session = createDialogRequestSession();
    const key1 = session.open();
    assert.match(key1, UUID_V4_RE);

    // Same payload retry keeps the exact same UUID.
    const payloadA = { expected_offer_version: 3, decision: 'accept', note: 'OK' };
    const retryKeyA1 = session.keyForPayload(payloadA);
    const retryKeyA2 = session.keyForPayload({ note: 'OK', decision: 'accept', expected_offer_version: 3 });
    assert.equal(retryKeyA1, key1);
    assert.equal(retryKeyA2, key1);

    // Mutating payload regenerates a brand new UUID v4.
    const keyChanged = session.keyForPayload({ expected_offer_version: 3, decision: 'accept', note: 'Updated note' });
    assert.match(keyChanged, UUID_V4_RE);
    assert.notEqual(keyChanged, key1);

    // Reopening mints another fresh key.
    const keyReopened = session.open();
    assert.match(keyReopened, UUID_V4_RE);
    assert.notEqual(keyReopened, keyChanged);

    // Double-submit lock.
    assert.equal(session.beginSubmit(), true);
    assert.equal(session.beginSubmit(), false);
    session.endSubmit();
    assert.equal(session.beginSubmit(), true);
});

test('accept dialog focuses Cancel initially, handles 409 conflict by replacing submit with compare action, and closes cleanly on Escape', async () => {
    const doc = createDialogDom();
    const root = doc.createElement('div');
    const actionsMount = doc.createElement('div');
    actionsMount.setAttribute('data-negotiation-actions-mount', '');
    root.append(actionsMount);
    doc.body.append(root);

    const store = createNegotiationStateStore({
        conversationId: 'conv-1',
        negotiationId: 'neg-1',
        offerVersion: 4,
        status: 'SUBMITTED',
        turn: 'BUYER',
        current: { currency: 'USD', total_amount: '12400.0000', total_amount_display: '12,400.00', total_amount_idr_display: '201,500,000.00', payment_terms: 'TT 30' },
        permissions: { accept: true, reject: true, counter: true, request_revision: true },
    });

    const sentRequests = [];
    let comparedVersions = null;

    const controller = mountNegotiationDialogs(root, {
        role: 'purchasing',
        store,
        endpoints: {
            decisionsUrl: '/negotiations/neg-1/decisions',
            counterOffersUrl: '/negotiations/neg-1/counter-offers',
            revisionRequestsUrl: '/negotiations/neg-1/revision-requests',
            approvalsUrl: '/negotiations/neg-1/approvals',
            versionsUrl: '/negotiations/neg-1/versions',
            compareUrl: '/negotiations/neg-1/versions/compare',
        },
        documentObj: doc,
        onCompareVersions: (from, to) => { comparedVersions = [from, to]; },
        fetchImpl: async (url, init = {}) => {
            sentRequests.push({ url: String(url), headers: init.headers, body: init.body ? JSON.parse(init.body) : null });
            if (String(url).includes('/decisions')) {
                return {
                    ok: false,
                    status: 409,
                    json: async () => ({
                        success: false,
                        code: 'offer_version_conflict',
                        message: 'Offer changed to v5.',
                        negotiation: {
                            id: 'neg-1',
                            status: 'SUBMITTED',
                            turn: 'BUYER',
                            offer_version: 5,
                            current: { currency: 'USD', total_amount: '12900.0000' },
                            permissions: { accept: true, reject: true, counter: true },
                        },
                    }),
                };
            }
            return { ok: true, status: 200, json: async () => ({ versions: [] }) };
        },
    });

    const acceptTrigger = actionsMount.querySelector('[data-neg-action="accept"]');
    assert.ok(acceptTrigger, 'Accept button must render when server permissions.accept is true');
    acceptTrigger.focus();
    acceptTrigger.click();

    const dialog = root.querySelector('[data-neg-dialog="accept"]');
    assert.ok(dialog && dialog.open, 'Native dialog must open via AdasiModal');
    const cancelBtn = dialog.querySelector('[data-neg-cancel]');
    assert.equal(doc.activeElement, cancelBtn, 'Initial focus on Accept dialog must be Cancel');

    // Submit triggers 409 conflict with Idempotency-Key & expected_offer_version = 4.
    const submitBtn = dialog.querySelector('[data-neg-submit]');
    assert.match(submitBtn.textContent, /v4/);
    submitBtn.click();
    await new Promise((r) => setTimeout(r, 15));

    assert.equal(sentRequests.length, 1);
    assert.equal(sentRequests[0].body.expected_offer_version, 4);
    assert.match(sentRequests[0].headers['Idempotency-Key'], UUID_V4_RE);
    assert.equal(dialog.open, true, '409 must keep dialog open');
    assert.equal(submitBtn.hidden, true, '409 must hide stale Accept button');
    assert.equal(store.getOfferVersion(), 5, '409 must update store with latest negotiation version');

    const conflictCompareBtn = dialog.querySelector('[data-neg-conflict-compare]');
    assert.ok(conflictCompareBtn && !conflictCompareBtn.hidden);
    assert.match(conflictCompareBtn.textContent, /v4.*v5/);
    conflictCompareBtn.click();
    assert.deepEqual(comparedVersions, [4, 5]);
    assert.equal(dialog.open, false);

    // Reopen and verify Escape cancel closes without sending any request and restores focus.
    const countBeforeEsc = sentRequests.length;
    acceptTrigger.focus();
    acceptTrigger.click();
    assert.equal(dialog.open, true);
    const cancelEvent = { type: 'cancel', cancelable: true, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
    dialog.dispatchEvent(cancelEvent);
    assert.equal(cancelEvent.defaultPrevented, false);
    dialog.close('escape');
    assert.equal(dialog.open, false);
    assert.equal(sentRequests.length, countBeforeEsc);
    assert.equal(doc.activeElement, acceptTrigger, 'Focus must restore to invoker trigger after Escape');

    controller.destroy();
});

test('network failure during binding action checks server state before offering retry with identical Idempotency-Key and never queues offline', async () => {
    const doc = createDialogDom();
    const root = doc.createElement('div');
    const actionsMount = doc.createElement('div');
    actionsMount.setAttribute('data-negotiation-actions-mount', '');
    root.append(actionsMount);
    doc.body.append(root);

    const store = createNegotiationStateStore({
        conversationId: 'conv-2',
        negotiationId: 'neg-2',
        offerVersion: 2,
        status: 'COUNTERED',
        turn: 'SUPPLIER',
        current: { party: 'BUYER', kind: 'counter', currency: 'USD', total_amount: '8800.0000' },
        permissions: { respond: true, accept_counter: true, hold_offer: true },
    });

    let syncCalls = 0;
    let attempt = 0;
    const keysUsed = [];
    const storageWrites = [];

    const controller = mountNegotiationDialogs(root, {
        role: 'supplier',
        store,
        endpoints: { counterResponsesUrl: '/negotiations/neg-2/counter-responses' },
        syncNow: async ({ includeState } = {}) => {
            if (includeState) syncCalls += 1;
            return { ok: true };
        },
        documentObj: doc,
        storage: { setItem: (...args) => storageWrites.push(args) },
        fetchImpl: async (_url, init) => {
            attempt += 1;
            keysUsed.push(init.headers['Idempotency-Key']);
            if (attempt === 1) {
                throw new TypeError('Failed to fetch');
            }
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    success: true,
                    message_id: 99,
                    negotiation: { id: 'neg-2', status: 'SUBMITTED', turn: 'BUYER', offer_version: 3, permissions: { respond: false, accept_counter: false, hold_offer: false } },
                }),
            };
        },
    });

    // Supplier never receives buyer-only buttons.
    assert.equal(actionsMount.querySelector('[data-neg-action="accept"]'), null);
    assert.equal(actionsMount.querySelector('[data-neg-action="counter"]'), null);
    const acceptCounterBtn = actionsMount.querySelector('[data-neg-action="accept_counter"]');
    assert.ok(acceptCounterBtn);

    acceptCounterBtn.click();
    const dialog = root.querySelector('[data-neg-dialog="respond"]');
    const submitBtn = dialog.querySelector('[data-neg-submit]');
    submitBtn.click();
    await new Promise((r) => setTimeout(r, 20));

    assert.equal(syncCalls, 1, 'Network failure must check server state before offering retry');
    assert.equal(storageWrites.length, 0, 'Binding actions must never persist to offline storage');
    const feedbackText = dialog.querySelector('[data-neg-dialog-feedback]').textContent;
    assert.match(feedbackText, /could not confirm delivery|gagal memastikan pengiriman/i);
    assert.equal(feedbackText.includes(';'), false);

    // Retry reuses the exact same Idempotency-Key.
    submitBtn.click();
    await new Promise((r) => setTimeout(r, 20));
    assert.equal(keysUsed.length, 2);
    assert.equal(keysUsed[0], keysUsed[1]);
    assert.equal(dialog.open, false);
    assert.equal(store.getOfferVersion(), 3);

    controller.destroy();
});

test('counter dialog shows supplier baseline, computes estimated total, locks legacy qty without unit weight, and preserves draft on 409 and 419', async () => {
    const doc = createDialogDom();
    const root = doc.createElement('div');
    const actionsMount = doc.createElement('div');
    actionsMount.setAttribute('data-negotiation-actions-mount', '');
    root.append(actionsMount);
    doc.body.append(root);

    const store = createNegotiationStateStore({
        conversationId: 'conv-3',
        negotiationId: 'neg-3',
        offerVersion: 1,
        status: 'SUBMITTED',
        turn: 'BUYER',
        current: { party: 'SUPPLIER', kind: 'offer', currency: 'USD', total_amount: '5000.0000' },
        permissions: { counter: true, accept: true },
    });

    const versions = [
        {
            offer_version: 1,
            party: 'SUPPLIER',
            kind: 'offer',
            currency: 'USD',
            total_amount: '5000.0000',
            lines: [
                { pr_item_id: 10, material_name: 'SKD11 Plate', is_available: true, requested_qty: 20, qty: 10, weight_per_unit: '25.0000', total_weight_kg: '250.0000', price_per_kg: '10.0000', amount: '2500.0000' },
                { pr_item_id: 11, material_name: 'Legacy Bar', is_available: true, requested_qty: 10, qty: 5, weight_per_unit: null, total_weight_kg: '100.0000', price_per_kg: '25.0000', amount: '2500.0000' },
            ],
        },
    ];

    let authExpiredCalls = 0;
    let statusToReturn = 419;

    const controller = mountNegotiationDialogs(root, {
        role: 'purchasing',
        store,
        versions,
        endpoints: { counterOffersUrl: '/negotiations/neg-3/counter-offers' },
        documentObj: doc,
        onAuthExpired: () => { authExpiredCalls += 1; },
        fetchImpl: async () => ({
            ok: false,
            status: statusToReturn,
            json: async () => (statusToReturn === 409
                ? { code: 'offer_version_conflict', message: 'Conflict', negotiation: { id: 'neg-3', status: 'SUBMITTED', turn: 'BUYER', offer_version: 2, permissions: { counter: true } } }
                : { message: 'CSRF token mismatch' }),
        }),
    });

    actionsMount.querySelector('[data-neg-action="counter"]').click();
    await new Promise((r) => setTimeout(r, 15));

    const dialog = root.querySelector('[data-neg-dialog="counter"]');
    assert.ok(dialog && dialog.open);
    const rows = dialog.querySelectorAll('[data-counter-line-row]');
    assert.equal(rows.length, 2);

    const regularPrice = rows[0].querySelector('[data-counter-price]');
    const legacyQty = rows[1].querySelector('[data-counter-qty]');
    assert.equal(legacyQty.disabled, true, 'Legacy item without weight_per_unit must lock counter qty');

    regularPrice.value = '8.0000';
    regularPrice.dispatchEvent({ type: 'input' });

    // 419 preserves typed counter draft and notifies session-expired handler.
    dialog.querySelector('[data-neg-submit]').click();
    await new Promise((r) => setTimeout(r, 15));
    assert.equal(authExpiredCalls, 1);
    assert.equal(regularPrice.value, '8.0000', '419 must preserve counter form draft');

    // 409 also preserves typed counter draft while swapping submit to compare button.
    statusToReturn = 409;
    dialog.querySelector('[data-neg-submit]').click();
    await new Promise((r) => setTimeout(r, 15));
    assert.equal(regularPrice.value, '8.0000', '409 must preserve counter form draft');
    assert.equal(dialog.querySelector('[data-neg-submit]').hidden, true);
    assert.equal(dialog.querySelector('[data-neg-conflict-compare]').hidden, false);

    controller.destroy();
});

test('accept summary wraps dt/dd pairs inside neg-dialog__kv-item and counter numeric column headers right-align', async () => {
    const doc = createDialogDom();
    const root = doc.createElement('div');
    const actionsMount = doc.createElement('div');
    actionsMount.setAttribute('data-negotiation-actions-mount', '');
    root.append(actionsMount);
    doc.body.append(root);

    const store = createNegotiationStateStore({
        conversationId: 'conv-grid',
        negotiationId: 'neg-grid',
        offerVersion: 2,
        status: 'SUBMITTED',
        turn: 'BUYER',
        current: {
            currency: 'USD',
            total_amount_display: '9,500.00',
            total_amount_idr_display: '152,000,000.00',
            payment_terms: 'TT 30',
        },
        permissions: { accept: true, counter: true },
    });

    const versions = [
        {
            offer_version: 2,
            party: 'SUPPLIER',
            kind: 'offer',
            currency: 'USD',
            total_amount: '9500.0000',
            lines: [
                { pr_item_id: 1, material_name: 'SKD11 Plate', is_available: true, requested_qty: 10, qty: 10, weight_per_unit: '20.0000', total_weight_kg: '200.0000', price_per_kg: '12.5000', amount: '2500.0000' },
            ],
        },
    ];

    const controller = mountNegotiationDialogs(root, {
        role: 'purchasing',
        store,
        versions,
        endpoints: { decisionsUrl: '/decisions', counterOffersUrl: '/counter' },
        documentObj: doc,
    });

    // Accept summary pairs must be grouped in .neg-dialog__kv-item wrappers so grid columns keep label/value together.
    actionsMount.querySelector('[data-neg-action="accept"]').click();
    const acceptDialog = root.querySelector('[data-neg-dialog="accept"]');
    const kvItems = acceptDialog.querySelectorAll('.neg-dialog__kv-item');
    assert.ok(kvItems.length >= 4, 'Expected at least 4 wrapped kv items in accept summary');
    for (const item of kvItems) {
        assert.equal(item.querySelectorAll('dt').length, 1);
        assert.equal(item.querySelectorAll('dd').length, 1);
    }
    acceptDialog.close();

    // Counter dialog numeric column headers must carry tw:text-right while material column stays left-aligned.
    actionsMount.querySelector('[data-neg-action="counter"]').click();
    await new Promise((r) => setTimeout(r, 10));
    const counterDialog = root.querySelector('[data-neg-dialog="counter"]');
    const headers = counterDialog.querySelector('thead').querySelectorAll('th');
    assert.equal(headers.length, 6);
    assert.equal(headers[0].classList.contains('tw:text-right'), false);
    for (let i = 1; i < headers.length; i += 1) {
        assert.equal(headers[i].classList.contains('tw:text-right'), true, `Numeric header ${i} must align right`);
    }

    controller.destroy();
});

test('fallback close button uses standardized icon-button class, approval withdraw switches submit to danger, and CSS does not clobber Blade utilities', () => {
    const doc = createDialogDom();
    const rootEl = doc.createElement('div');
    const actionsMount = doc.createElement('div');
    actionsMount.setAttribute('data-negotiation-actions-mount', '');
    rootEl.append(actionsMount);
    doc.body.append(rootEl);

    const store = createNegotiationStateStore({
        conversationId: 'conv-approval',
        negotiationId: 'neg-approval',
        offerVersion: 3,
        status: 'PENDING_APPROVAL',
        turn: 'APPROVER',
        permissions: { approve: true, return: true, withdraw: true },
    });

    const controller = mountNegotiationDialogs(rootEl, {
        role: 'purchasing',
        store,
        labels: { close: 'Tutup dialog', cancel: 'Batal' },
        endpoints: { approvalsUrl: '/approvals' },
        documentObj: doc,
    });

    // Fallback approval dialog: withdraw mode must apply danger variant; approve mode restores primary.
    actionsMount.querySelector('[data-neg-action="withdraw"]').click();
    const approvalDialog = rootEl.querySelector('[data-neg-dialog="approval"]');
    const closeBtn = approvalDialog.querySelector('[data-ui-modal-close]');
    const cancelBtn = approvalDialog.querySelector('[data-neg-cancel]');
    assert.equal(closeBtn.classList.contains('ui-icon-button'), true);
    assert.equal(closeBtn.classList.contains('neg-dialog__close'), true);
    assert.equal(closeBtn.classList.contains('ui-focus-ring'), true);
    assert.equal(closeBtn.getAttribute('aria-label'), 'Tutup dialog');
    assert.equal(cancelBtn.textContent, 'Batal');

    const submitBtn = approvalDialog.querySelector('[data-neg-submit]');
    assert.equal(submitBtn.classList.contains('ui-button--danger'), true);
    assert.equal(submitBtn.classList.contains('ui-button--primary'), false);
    approvalDialog.close();

    actionsMount.querySelector('[data-neg-action="approve"]').click();
    assert.equal(submitBtn.classList.contains('ui-button--primary'), true);
    assert.equal(submitBtn.classList.contains('ui-button--danger'), false);
    approvalDialog.close();

    controller.destroy();

    // Blade-rendered Tailwind submit button must also swap cleanly between primary and danger.
    const doc2 = createDialogDom();
    const root2 = doc2.createElement('div');
    const mount2 = doc2.createElement('div');
    mount2.setAttribute('data-negotiation-actions-mount', '');
    const bladeDialog = doc2.createElement('dialog');
    bladeDialog.setAttribute('data-neg-dialog', 'approval');
    const bladeCancel = doc2.createElement('button');
    bladeCancel.setAttribute('type', 'button');
    bladeCancel.setAttribute('data-neg-cancel', '');
    const bladeSubmit = doc2.createElement('button');
    bladeSubmit.setAttribute('type', 'button');
    bladeSubmit.setAttribute('data-neg-submit', '');
    bladeSubmit.setAttribute(
        'class',
        'ui-button tw:bg-button-primary tw:text-button-primary-foreground tw:not-disabled:not-aria-disabled:hover:bg-button-primary-hover',
    );
    bladeDialog.append(bladeCancel, bladeSubmit);
    root2.append(mount2, bladeDialog);
    doc2.body.append(root2);

    const ctrl2 = mountNegotiationDialogs(root2, {
        role: 'purchasing',
        store,
        endpoints: { approvalsUrl: '/approvals' },
        documentObj: doc2,
    });
    mount2.querySelector('[data-neg-action="withdraw"]').click();
    assert.equal(bladeSubmit.classList.contains('tw:bg-button-danger'), true);
    assert.equal(bladeSubmit.classList.contains('tw:bg-button-primary'), false);
    bladeDialog.close();

    mount2.querySelector('[data-neg-action="return"]').click();
    assert.equal(bladeSubmit.classList.contains('tw:bg-button-primary'), true);
    assert.equal(bladeSubmit.classList.contains('tw:bg-button-danger'), false);
    bladeDialog.close();
    ctrl2.destroy();

    // CSS guard: base .ui-button uses :where() so Tailwind utilities on Blade <x-ui.button> win,
    // .ui-button--danger exists, dead [aria-busy="true"]:disabled opacity override is removed,
    // and flush/command hover rules exclude [aria-disabled="true"].
    const negCss = readFileSync(path.join(root, 'resources/css/negotiation-workspace.css'), 'utf8');
    assert.match(negCss, /:where\(\[data-negotiation-workspace\][^)]*\)\s*:where\(\.ui-button\)\s*\{/);
    assert.match(negCss, /\.ui-button--danger\s*\{/);
    assert.doesNotMatch(negCss, /\.ui-button\[aria-busy="true"\]:disabled\s*\{/);
    assert.doesNotMatch(negCss, /\.ui-button--(?:primary|danger-outline):hover:not\(:disabled\)\s*\{/);
    assert.doesNotMatch(negCss, /\.neg-infor-cmd--primary:hover:not\(:disabled\)\s*\{/);
});
