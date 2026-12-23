import assert from 'node:assert/strict';
import test from 'node:test';

import {
    createNegotiationSendQueue,
    negotiationOutboxStorageKey,
} from '../../resources/js/negotiation/send-queue.js';

function createMemoryStorage() {
    const map = new Map();
    return {
        get length() { return map.size; },
        key(index) { return Array.from(map.keys())[index] ?? null; },
        getItem(k) { return map.has(k) ? map.get(k) : null; },
        setItem(k, v) { map.set(k, String(v)); },
        removeItem(k) { map.delete(k); },
        keys() { return Array.from(map.keys()); },
    };
}

function createFakeWindow(online = true) {
    const listeners = new Map();
    return {
        navigator: { onLine: online },
        addEventListener(type, fn) {
            const arr = listeners.get(type) ?? [];
            arr.push(fn);
            listeners.set(type, arr);
        },
        removeEventListener(type, fn) {
            const arr = listeners.get(type) ?? [];
            listeners.set(type, arr.filter((entry) => entry !== fn));
        },
        dispatch(type) {
            for (const fn of [...(listeners.get(type) ?? [])]) {
                fn({ type });
            }
        },
        listenerCount(type) {
            return (listeners.get(type) ?? []).length;
        },
    };
}

test('outbox storage key matches session-sync logout cleanup pattern and clears on sign-out regex', () => {
    const key = negotiationOutboxStorageKey(41, 99);
    assert.equal(key, 'adasi_chat_draft_outbox_41_99');
    assert.match(key, /^adasi_chat_draft_/, 'must match session-sync.js and auth-guest-session.js logout cleanup regex');
});

test('send queue refuses to persist or queue internal notes, attachments, or binding actions', async () => {
    const storage = createMemoryStorage();
    const win = createFakeWindow(true);
    const queue = createNegotiationSendQueue({
        userId: 41,
        conversationId: 'convHash1',
        sendUrl: 'https://portal.test/conversations/convHash1/messages',
        storage,
        windowObj: win,
        fetchImpl: async () => ({ ok: true, status: 201, async json() { return {}; } }),
    });

    await assert.rejects(
        () => queue.enqueueExternalText({ body: 'Internal pricing review', visibility: 'internal' }),
        /Internal notes/,
    );
    await assert.rejects(
        () => queue.enqueueExternalText({ body: 'See file', attachments: [{ name: 'quote.pdf' }] }),
        /Attachments/,
    );
    await assert.rejects(
        () => queue.enqueueExternalText({ body: 'Accept quote', action: 'accept' }),
        /Binding/,
    );
    await assert.rejects(
        () => queue.enqueueExternalText({ body: '   ' }),
        /empty/i,
    );

    assert.equal(storage.keys().length, 0, 'rejected entries must never touch storage');
    queue.destroy();
});

test('send queue preserves stable UUID across offline reconnect and flushes sequentially in FIFO order', async () => {
    const storage = createMemoryStorage();
    const win = createFakeWindow(false);
    const attempts = [];
    let serverOnline = false;

    const fetchImpl = async (_url, init) => {
        const body = JSON.parse(init.body);
        attempts.push({
            idempotencyKey: init.headers['Idempotency-Key'],
            clientMessageId: body.client_message_id,
            text: body.body,
            visibility: body.visibility,
        });
        if (!serverOnline) {
            throw new TypeError('Failed to fetch');
        }
        return {
            ok: true,
            status: 201,
            async json() {
                return {
                    message: {
                        id: attempts.length,
                        body: body.body,
                        visibility: 'external',
                        client_message_id: body.client_message_id,
                    },
                };
            },
        };
    };

    const sentPayloads = [];
    const queue = createNegotiationSendQueue({
        userId: 7,
        conversationId: 'convHash7',
        sendUrl: 'https://portal.test/conversations/convHash7/messages',
        storage,
        windowObj: win,
        fetchImpl,
        onSent: (res) => sentPayloads.push(res.message),
    });

    const first = await queue.enqueueExternalText({ body: 'First line' });
    const second = await queue.enqueueExternalText({ body: 'Second line' });

    assert.match(first.client_message_id, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i);
    assert.notEqual(first.client_message_id, second.client_message_id);
    assert.equal(queue.getPending().length, 2, 'offline items persist in outbox');

    // Recreate queue instance (simulating page reload while still offline)
    queue.destroy();
    assert.equal(win.listenerCount('online'), 0, 'destroy must remove online listener');

    const reloadedQueue = createNegotiationSendQueue({
        userId: 7,
        conversationId: 'convHash7',
        sendUrl: 'https://portal.test/conversations/convHash7/messages',
        storage,
        windowObj: win,
        fetchImpl,
        onSent: (res) => sentPayloads.push(res.message),
    });
    assert.equal(reloadedQueue.getPending().length, 2);
    assert.equal(reloadedQueue.getPending()[0].client_message_id, first.client_message_id);

    // While navigator.onLine is still false, flush avoids unnecessary network error and keeps queue intact
    await reloadedQueue.flush();
    assert.equal(attempts.length, 0);
    assert.equal(reloadedQueue.getPending().length, 2);

    // Network interface comes up while backend is temporarily unreachable -> attempt fails, UUID stays identical
    win.navigator.onLine = true;
    await reloadedQueue.flush();
    assert.equal(reloadedQueue.getPending().length, 2);
    assert.equal(attempts[0].clientMessageId, first.client_message_id);
    assert.equal(attempts[0].idempotencyKey, first.idempotency_key);

    // Backend recovers & online event fires -> FIFO delivery with exact same stable UUID
    serverOnline = true;
    win.dispatch('online');
    await new Promise((r) => setTimeout(r, 10));

    assert.equal(reloadedQueue.getPending().length, 0);
    assert.deepEqual(
        sentPayloads.map((m) => [m.body, m.client_message_id]),
        [
            ['First line', first.client_message_id],
            ['Second line', second.client_message_id],
        ],
    );
    assert.equal(attempts[1].clientMessageId, first.client_message_id, 'retry reuses exact original client_message_id');
    assert.equal(attempts[1].idempotencyKey, first.idempotency_key, 'retry reuses exact original Idempotency-Key');

    reloadedQueue.destroy();
    assert.equal(win.listenerCount('online'), 0);
});

test('send queue removes permanent 422 entries, pauses on 401/419 without clearing drafts, and tolerates corrupt storage', async () => {
    const storage = createMemoryStorage();
    const key = negotiationOutboxStorageKey(9, 'conv9');
    storage.setItem(key, '{not valid json');
    const win = createFakeWindow(true);

    let mode = '422';
    const permanentFailures = [];
    const authFailures = [];

    const queue = createNegotiationSendQueue({
        userId: 9,
        conversationId: 'conv9',
        sendUrl: 'https://portal.test/conversations/conv9/messages',
        storage,
        windowObj: win,
        fetchImpl: async () => {
            if (mode === '422') return { ok: false, status: 422, async json() { return { message: 'Too long' }; } };
            return { ok: false, status: 419, async json() { return {}; } };
        },
        onPermanentFailure: (res, item) => permanentFailures.push({ res, item }),
        onAuthExpired: (res, item) => authFailures.push({ res, item }),
    });

    assert.equal(queue.getPending().length, 0, 'corrupt JSON safely falls back to empty queue');
    await queue.enqueueExternalText({ body: 'Invalid message' });
    assert.equal(permanentFailures.length, 1);
    assert.equal(queue.getPending().length, 0, 'permanent 422 removes offending message instead of retrying forever');

    mode = '419';
    const pendingDraft = await queue.enqueueExternalText({ body: 'Draft saved during 419' });
    assert.equal(authFailures.length, 1);
    assert.equal(queue.getPending().length, 1, '401/419 preserves external draft until re-auth or logout cleanup');
    assert.equal(queue.getPending()[0].client_message_id, pendingDraft.client_message_id);
    queue.destroy();
});
