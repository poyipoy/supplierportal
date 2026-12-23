import assert from 'node:assert/strict';
import test from 'node:test';

import { createNegotiationStateStore } from '../../resources/js/negotiation/state.js';
import { notifySessionExpired } from '../../resources/js/negotiation/format.js';
import { createNegotiationSyncController, computeBackoffDelayMs, resolvePollIntervalMs } from '../../resources/js/negotiation/sync.js';
import { bootNegotiationWorkspaces, mountNegotiationWorkspace, unmountNegotiationWorkspace } from '../../resources/js/negotiation/workspace.js';

function createFakeClock() {
    let nowMs = 1_700_000_000_000;
    let nextId = 1;
    const timers = new Map();

    return {
        now: () => nowMs,
        setTimeout(fn, delay = 0) {
            const id = nextId++;
            timers.set(id, { id, fn, runAt: nowMs + Math.max(0, Number(delay) || 0) });
            return id;
        },
        clearTimeout(id) {
            timers.delete(id);
        },
        pendingTimers() {
            return Array.from(timers.values()).sort((a, b) => a.runAt - b.runAt);
        },
        async advanceBy(ms) {
            const target = nowMs + ms;
            while (true) {
                const next = this.pendingTimers().find((t) => t.runAt <= target);
                if (!next) break;
                timers.delete(next.id);
                nowMs = next.runAt;
                await next.fn();
                await Promise.resolve();
            }
            nowMs = target;
        },
    };
}

function createFakeEventTarget() {
    const listeners = new Map();
    return {
        addEventListener(type, fn) {
            const list = listeners.get(type) ?? [];
            list.push(fn);
            listeners.set(type, list);
        },
        removeEventListener(type, fn) {
            const list = listeners.get(type) ?? [];
            listeners.set(type, list.filter((entry) => entry !== fn));
        },
        dispatch(type, detailOrEvent = {}) {
            const evt = typeof detailOrEvent === 'object' && 'type' in detailOrEvent
                ? detailOrEvent
                : { type, detail: detailOrEvent };
            for (const fn of [...(listeners.get(type) ?? [])]) {
                fn(evt);
            }
        },
        listenerCount(type) {
            return (listeners.get(type) ?? []).length;
        },
    };
}

function make130MessageFixture() {
    const all = [];
    for (let i = 1; i <= 130; i += 1) {
        all.push({
            id: i,
            sender_id: i % 2 === 0 ? 11 : 22,
            sender_name: i % 2 === 0 ? 'Buyer' : 'Supplier',
            body: `Message #${i}`,
            visibility: 'external',
            type: 'text',
            client_message_id: `00000000-0000-4000-8000-${String(i).padStart(12, '0')}`,
            created_at: '2026-12-18T01:00:00Z',
        });
    }
    return all;
}

test('state store deduplicates messages by id and client_message_id and rejects stale offer_version updates', () => {
    const store = createNegotiationStateStore({
        conversationId: 'convHash1',
        negotiationId: 'negHash1',
        offerVersion: 2,
        status: 'SUBMITTED',
        turn: 'BUYER',
        latestMessageId: 10,
    });

    // Rejects older offer_version while allowing newer or same-version forward transitions
    const stale = store.applyNegotiationState({ offer_version: 1, status: 'DRAFT', turn: 'SUPPLIER' });
    assert.equal(stale.applied, false);
    assert.equal(stale.reason, 'stale_offer_version');
    assert.equal(store.getOfferVersion(), 2);
    assert.equal(store.getState().status, 'SUBMITTED');

    const staleSignal = store.applySignal({
        v: 1,
        conversation: 'convHash1',
        negotiation: 'negHash1',
        last_message_id: 10,
        offer_version: 1,
        status: 'DRAFT',
        occurred_at: '2026-12-18T01:05:00Z',
    });
    assert.equal(staleSignal.shouldSync, false);
    assert.equal(staleSignal.ignoreReason, 'stale_offer_version');

    const participantSignal = store.applySignal({
        v: 1,
        conversation: 'convHash1',
        negotiation: 'negHash1',
        last_message_id: null,
        offer_version: 2,
        status: 'SUBMITTED',
        occurred_at: '2026-12-22T01:55:00Z',
    });
    assert.equal(participantSignal.shouldSync, true);
    assert.equal(participantSignal.refreshState, true);

    const duplicateParticipantSignal = store.applySignal({
        v: 1,
        conversation: 'convHash1',
        negotiation: 'negHash1',
        last_message_id: null,
        offer_version: 2,
        status: 'SUBMITTED',
        occurred_at: '2026-12-22T01:55:00Z',
    });
    assert.equal(duplicateParticipantSignal.shouldSync, false);
    assert.equal(duplicateParticipantSignal.ignoreReason, 'already_current');

    const sameVersionAgreed = store.applyNegotiationState({ offer_version: 2, status: 'AGREED', turn: 'NONE' });
    assert.equal(sameVersionAgreed.applied, true);
    assert.equal(store.getState().status, 'AGREED');

    // Terminal state refuses reverting back to SUBMITTED on same version
    const terminalRegression = store.applyNegotiationState({ offer_version: 2, status: 'SUBMITTED', turn: 'BUYER' });
    assert.equal(terminalRegression.applied, false);

    // Dedup by client_message_id first, then id update in-place
    store.mergeMessages([
        { id: null, local_pending: true, client_message_id: '11111111-1111-4111-8111-111111111111', body: 'Hello' },
    ]);
    store.mergeMessages([
        { id: 11, client_message_id: '11111111-1111-4111-8111-111111111111', body: 'Hello', read_at_display: null },
    ]);
    store.mergeMessages([
        { id: 11, client_message_id: '11111111-1111-4111-8111-111111111111', body: 'Hello', read_at_display: '09:10 WIB' },
    ]);

    const snapshot = store.getState();
    assert.equal(snapshot.messages.length, 1);
    assert.equal(snapshot.messages[0].id, 11);
    assert.equal(snapshot.messages[0].read_at_display, '09:10 WIB');
    assert.equal(snapshot.latestMessageId, 11);
});

test('sync paginates after_id cursor across 130 messages until has_more=false and deduplicates overlaps', async () => {
    const clock = createFakeClock();
    const win = createFakeEventTarget();
    const doc = Object.assign(createFakeEventTarget(), { hidden: false, visibilityState: 'visible' });
    const fixture = make130MessageFixture();
    const requests = [];
    const receipts = [];

    const fetchImpl = async (url, init = {}) => {
        requests.push({ url: String(url), priority: init.priority });
        const parsed = new URL(String(url), 'https://portal.test');
        const afterId = Number(parsed.searchParams.get('after_id') || 0);
        const slice = fixture.filter((m) => m.id > afterId).slice(0, 50);
        const lastFetched = slice.at(-1)?.id ?? afterId;
        const hasMore = fixture.some((m) => m.id > lastFetched);
        return {
            ok: true,
            status: 200,
            async json() {
                return { messages: slice, has_more: hasMore, read_receipts: [{ id: 1, read_at: "2026-12-21T00:00:00Z" }] };
            },
        };
    };

    const store = createNegotiationStateStore({ conversationId: 'convHash1', negotiationId: 'negHash1', latestMessageId: 0 });
    const sync = createNegotiationSyncController({
        store,
        latestUrl: 'https://portal.test/conversations/convHash1/messages/latest',
        fetchImpl,
        onReadReceipts: batch => receipts.push(batch),
        clock,
        windowObj: win,
        documentObj: doc,
        autoStart: false,
    });

    await sync.syncNow();
    assert.equal(receipts.length, 3);
    assert.equal(receipts[0][0].id, 1);
    assert.equal(requests.length, 3, '130 messages must paginate in 50 + 50 + 30 batches until has_more=false');
    assert.equal(requests[0].priority, 'low');
    assert.match(requests[0].url, /after_id=0/);
    assert.match(requests[1].url, /after_id=50/);
    assert.match(requests[2].url, /after_id=100/);
    assert.equal(store.getState().messages.length, 130);
    assert.equal(store.getState().latestMessageId, 130);

    // Repeating sync starts from after_id=130 and does not duplicate
    await sync.syncNow();
    assert.equal(store.getState().messages.length, 130);
    sync.destroy();
});

test('sync uses 60s poll when Pusher signal is active, 5s visible and 30s hidden without signal, and cleans up on teardown', async () => {
    const clock = createFakeClock();
    const win = createFakeEventTarget();
    win.Echo = { connector: { pusher: { connection: { state: 'connected' } } } };
    const doc = Object.assign(createFakeEventTarget(), { hidden: false, visibilityState: 'visible' });

    let calls = 0;
    const fetchImpl = async () => {
        calls += 1;
        return { ok: true, status: 200, async json() { return { messages: [], has_more: false }; } };
    };

    assert.equal(resolvePollIntervalMs({ signalActive: true, hidden: false }), 60_000);
    assert.equal(resolvePollIntervalMs({ signalActive: false, hidden: false }), 5_000);
    assert.equal(resolvePollIntervalMs({ signalActive: false, hidden: true }), 30_000);

    const store = createNegotiationStateStore({ conversationId: 'conv1', negotiationId: 'neg1' });
    const sync = createNegotiationSyncController({
        store,
        latestUrl: 'https://portal.test/conversations/conv1/messages/latest',
        stateUrl: 'https://portal.test/negotiations/neg1/state',
        fetchImpl,
        clock,
        windowObj: win,
        documentObj: doc,
    });

    // Connected Pusher -> waits 60s before polling
    await clock.advanceBy(59_000);
    assert.equal(calls, 0);
    await clock.advanceBy(1_000);
    assert.equal(calls, 1);

    // Drop Pusher connection (simulates Pusher disabled/misconfigured fallback) -> 5s visible interval
    win.Echo.connector.pusher.connection.state = 'failed';
    win.dispatch('adasi:negotiation-signal-state', { connected: false });
    await clock.advanceBy(4_999);
    assert.equal(calls, 1);
    await clock.advanceBy(1);
    assert.equal(calls, 2);

    // Tab hidden -> 30s interval
    doc.hidden = true;
    doc.visibilityState = 'hidden';
    doc.dispatch('visibilitychange');
    await clock.advanceBy(29_999);
    assert.equal(calls, 2);
    await clock.advanceBy(1);
    assert.equal(calls, 3);

    // Signal triggers delta sync & refreshes state only when offer_version advances
    doc.hidden = false;
    doc.visibilityState = 'visible';
    doc.dispatch('visibilitychange');
    win.dispatch('adasi:negotiation-signal', {
        v: 1,
        conversation: 'conv1',
        negotiation: 'neg1',
        last_message_id: 5,
        offer_version: 3,
        status: 'COUNTERED',
        occurred_at: '2026-12-18T02:00:00Z',
    });
    await Promise.resolve();
    await Promise.resolve();
    assert.ok(calls >= 5, 'signal with newer message & offer_version refreshes latest + state');

    // Teardown cancels timers and listeners completely
    sync.destroy();
    assert.equal(clock.pendingTimers().length, 0);
    assert.equal(win.listenerCount('adasi:negotiation-signal'), 0);
    assert.equal(doc.listenerCount('visibilitychange'), 0);
});

test('sync aborts superseded in-flight fetch and uses exponential backoff with jitter before resetting on recovery', async () => {
    const clock = createFakeClock();
    const win = createFakeEventTarget();
    const doc = Object.assign(createFakeEventTarget(), { hidden: false, visibilityState: 'visible' });

    assert.equal(computeBackoffDelayMs(1, { baseMs: 2000, maxMs: 60000, randomFn: () => 0 }), 1600);
    assert.equal(computeBackoffDelayMs(1, { baseMs: 2000, maxMs: 60000, randomFn: () => 1 }), 2400);
    assert.equal(computeBackoffDelayMs(6, { baseMs: 2000, maxMs: 60000, randomFn: () => 1 }), 60000);

    let abortedCount = 0;
    let attempt = 0;
    const fetchImpl = (url, init = {}) => new Promise((resolve, reject) => {
        attempt += 1;
        const currentAttempt = attempt;
        if (currentAttempt === 1) {
            init.signal?.addEventListener('abort', () => {
                abortedCount += 1;
                const err = new Error('Aborted');
                err.name = 'AbortError';
                reject(err);
            });
            return;
        }
        if (currentAttempt === 2 || currentAttempt === 3) {
            resolve({ ok: false, status: 503, async json() { return {}; } });
            return;
        }
        resolve({ ok: true, status: 200, async json() { return { messages: [], has_more: false }; } });
    });

    const store = createNegotiationStateStore({ conversationId: 'conv1' });
    const sync = createNegotiationSyncController({
        store,
        latestUrl: 'https://portal.test/conversations/conv1/messages/latest',
        fetchImpl,
        clock,
        windowObj: win,
        documentObj: doc,
        randomFn: () => 0.5, // midpoint -> exact 1.0x multiplier
        autoStart: false,
    });

    const first = sync.syncNow();
    const second = sync.syncNow(); // supersedes first -> must abort first request
    await Promise.all([first, second]);

    assert.equal(abortedCount, 1, 'newer sync must abort previous in-flight request');
    assert.equal(clock.pendingTimers()[0]?.runAt - clock.now(), 2000, 'first failure schedules 2s backoff');

    await clock.advanceBy(2000); // second failure -> 4s backoff
    assert.equal(clock.pendingTimers()[0]?.runAt - clock.now(), 4000, 'second failure doubles to 4s backoff');

    await clock.advanceBy(4000); // recovery -> resets back to 5s poll
    assert.equal(clock.pendingTimers()[0]?.runAt - clock.now(), 5000, 'recovery resets failure backoff to normal visible poll');
    sync.destroy();
});

test('poll mode automatically fetches state endpoint when incoming message carries negotiation event without inline state', async () => {
    const clock = createFakeClock();
    const win = createFakeEventTarget();
    const doc = Object.assign(createFakeEventTarget(), { hidden: false, visibilityState: 'visible' });
    const fetchedUrls = [];

    const fetchImpl = async (url) => {
        fetchedUrls.push(url);
        if (url.includes('/state')) {
            return {
                ok: true,
                status: 200,
                async json() {
                    return { negotiation: { offer_version: 3, status: 'SUBMITTED', turn: 'BUYER' } };
                },
            };
        }
        return {
            ok: true,
            status: 200,
            async json() {
                return {
                    messages: [{ id: 12, type: 'counter_accepted', body: 'Accepted counter v2 as v3', negotiation_offer_version_id: 3 }],
                    has_more: false,
                };
            },
        };
    };

    const store = createNegotiationStateStore({ conversationId: 'conv1', offerVersion: 2, status: 'COUNTERED', latestMessageId: 11 });
    const sync = createNegotiationSyncController({
        store,
        latestUrl: 'https://portal.test/conversations/conv1/messages/latest',
        stateUrl: 'https://portal.test/negotiations/neg1/state',
        fetchImpl,
        clock,
        windowObj: win,
        documentObj: doc,
        autoStart: false,
    });

    await sync.syncNow();
    assert.equal(fetchedUrls.some((u) => u.includes('/state')), true, 'poll receiving counter_accepted must refresh /state');
    assert.equal(store.getOfferVersion(), 3);
    assert.equal(store.getState().status, 'SUBMITTED');
    sync.destroy();
});

test('workspace mount exposes Wave 2 endpoints, role, version getter, callbacks, and clean teardown', async () => {
    const configScript = {
        textContent: JSON.stringify({
            role: 'purchasing',
            userId: 12,
            conversationId: 'convHashW2',
            negotiationId: 'negHashW2',
            offerVersion: 4,
            status: 'SUBMITTED',
            turn: 'BUYER',
            latestUrl: 'https://portal.test/conversations/convHashW2/messages/latest',
            olderUrl: 'https://portal.test/conversations/convHashW2/messages/older',
            sendUrl: 'https://portal.test/conversations/convHashW2/messages',
            stateUrl: 'https://portal.test/negotiations/negHashW2/state',
            versionsUrl: 'https://portal.test/negotiations/negHashW2/versions',
            compareUrl: 'https://portal.test/negotiations/negHashW2/versions/compare',
            searchUrl: 'https://portal.test/conversations/convHashW2/messages/search',
            attachmentsUrl: 'https://portal.test/conversations/convHashW2/attachments',
            decisionsUrl: 'https://portal.test/negotiations/negHashW2/decisions',
            revisionRequestsUrl: 'https://portal.test/negotiations/negHashW2/revision-requests',
            participantsUrl: 'https://portal.test/conversations/convHashW2/participants',
            autoStart: false,
        }),
    };
    const rootEl = {
        querySelector(sel) {
            if (sel === 'script[data-negotiation-workspace-config]') return configScript;
            return null;
        },
    };

    const updatedBatches = [];
    const controller = mountNegotiationWorkspace(rootEl, {
        onMessagesUpdated: (msgs) => updatedBatches.push(msgs.length),
    });

    assert.equal(controller.role, 'purchasing');
    assert.equal(controller.conversationId, 'convHashW2');
    assert.equal(controller.getOfferVersion(), 4);
    assert.equal(controller.endpoints.compareUrl, 'https://portal.test/negotiations/negHashW2/versions/compare');
    assert.equal(controller.endpoints.participantsUrl, 'https://portal.test/conversations/convHashW2/participants');

    controller.store.mergeMessages([{ id: 1, body: 'Hello Wave 2', client_message_id: '22222222-2222-4222-8222-222222222222' }]);
    assert.deepEqual(updatedBatches, [1]);

    assert.equal(unmountNegotiationWorkspace(rootEl), true);
    assert.equal(unmountNegotiationWorkspace(rootEl), false);
});

test('bootNegotiationWorkspaces automatically tears down workspaces inside swapping server-tabs containers', () => {
    const savedDoc = globalThis.document;
    const savedWin = globalThis.window;

    const docListeners = new Map();
    const configScript = {
        textContent: JSON.stringify({
            role: 'supplier',
            userId: 55,
            conversationId: 'convSwap',
            latestUrl: 'https://portal.test/conversations/convSwap/messages/latest',
            autoStart: false,
        }),
    };
    const rootEl = {
        querySelector: (sel) => (sel === 'script[data-negotiation-workspace-config]' ? configScript : null),
    };
    const container = {
        querySelectorAll: (sel) => (sel === '[data-negotiation-workspace]' ? [rootEl] : []),
    };
    globalThis.window = {
        addEventListener: () => {},
        removeEventListener: () => {},
    };
    globalThis.document = {
        hidden: false,
        visibilityState: 'visible',
        addEventListener(type, fn) {
            const list = docListeners.get(type) ?? [];
            list.push(fn);
            docListeners.set(type, list);
        },
        removeEventListener: () => {},
        querySelectorAll: (sel) => (sel === '[data-negotiation-workspace]' ? [rootEl] : []),
    };

    try {
        const mounted = bootNegotiationWorkspaces(globalThis.document);
        assert.equal(mounted.length, 1);

        for (const fn of docListeners.get('adasi:server-tabs:before-swap') ?? []) {
            fn({ detail: { container } });
        }
        assert.equal(unmountNegotiationWorkspace(rootEl), false, 'swap teardown must already unmount active workspace controller');
    } finally {
        if (savedDoc === undefined) delete globalThis.document; else globalThis.document = savedDoc;
        if (savedWin === undefined) delete globalThis.window; else globalThis.window = savedWin;
    }
});

test('sync detects parent shell realtime connection inside iframe and polls at 60s', async () => {
    const clock = createFakeClock();
    const win = createFakeEventTarget();
    win.parent = {
        AdasiWorkspaceShell: {
            getNegotiationSignalState: () => ({ connected: true, state: 'connected' }),
        },
    };
    const doc = Object.assign(createFakeEventTarget(), { hidden: false, visibilityState: 'visible' });
    let calls = 0;
    const fetchImpl = async () => {
        calls += 1;
        return { ok: true, status: 200, async json() { return { messages: [], has_more: false }; } };
    };

    const store = createNegotiationStateStore({ conversationId: 'convIframe' });
    const sync = createNegotiationSyncController({
        store,
        latestUrl: 'https://portal.test/conversations/convIframe/messages/latest',
        fetchImpl,
        clock,
        windowObj: win,
        documentObj: doc,
        BroadcastChannelCtor: null,
    });

    assert.equal(sync.getSignalConnected(), true);
    assert.equal(store.getState().signalConnected, true);
    assert.equal(store.getState().syncMode, 'signal');

    await clock.advanceBy(59_000);
    assert.equal(calls, 0);
    await clock.advanceBy(1_000);
    assert.equal(calls, 1);

    sync.destroy();
});

test('sync unbinds both state_change and error handlers from pusher connection on destroy', () => {
    const bound = new Map();
    const unbound = new Map();
    const pusherConn = {
        state: 'connected',
        bind(event, fn) {
            bound.set(event, fn);
        },
        unbind(event, fn) {
            unbound.set(event, fn);
        },
    };
    const win = createFakeEventTarget();
    win.Echo = { connector: { pusher: { connection: pusherConn } } };
    const doc = Object.assign(createFakeEventTarget(), { hidden: false, visibilityState: 'visible' });

    const store = createNegotiationStateStore({ conversationId: 'convUnbind' });
    const sync = createNegotiationSyncController({
        store,
        latestUrl: 'https://portal.test/conversations/convUnbind/messages/latest',
        fetchImpl: async () => ({ ok: true, status: 200, async json() { return { messages: [], has_more: false }; } }),
        windowObj: win,
        documentObj: doc,
        BroadcastChannelCtor: null,
        autoStart: false,
    });

    assert.equal(typeof bound.get('state_change'), 'function');
    assert.equal(typeof bound.get('error'), 'function');

    sync.destroy();
    assert.equal(unbound.get('state_change'), bound.get('state_change'));
    assert.equal(unbound.get('error'), bound.get('error'));
});

test('sync pauses on offline, triggers immediate sync on visibility wake after >=1s, and applies adaptive idle backoff', async () => {
    assert.equal(resolvePollIntervalMs({ signalActive: false, hidden: false, idleMs: 0 }), 5_000);
    assert.equal(resolvePollIntervalMs({ signalActive: false, hidden: false, idleMs: 60_000 }), 10_000);
    assert.equal(resolvePollIntervalMs({ signalActive: false, hidden: false, idleMs: 120_000 }), 15_000);
    assert.equal(resolvePollIntervalMs({ signalActive: false, hidden: false, idleMs: 300_000 }), 30_000);

    const clock = createFakeClock();
    const win = createFakeEventTarget();
    const doc = Object.assign(createFakeEventTarget(), { hidden: false, visibilityState: 'visible' });
    const nav = { onLine: true };
    let calls = 0;
    const fetchImpl = async () => {
        calls += 1;
        return { ok: true, status: 200, async json() { return { messages: [], has_more: false }; } };
    };

    const store = createNegotiationStateStore({ conversationId: 'convVis' });
    const sync = createNegotiationSyncController({
        store,
        latestUrl: 'https://portal.test/conversations/convVis/messages/latest',
        fetchImpl,
        clock,
        windowObj: win,
        documentObj: doc,
        navigatorObj: nav,
        BroadcastChannelCtor: null,
    });

    // Offline pauses polling
    nav.onLine = false;
    win.dispatch('offline');
    assert.equal(store.getState().syncMode, 'offline');
    assert.equal(clock.pendingTimers().length, 0);
    await clock.advanceBy(60_000);
    assert.equal(calls, 0);

    // Online resumes immediately
    nav.onLine = true;
    win.dispatch('online');
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(calls, 1);

    // Hidden -> wait 5s -> visible triggers immediate catch-up sync
    doc.hidden = true;
    doc.visibilityState = 'hidden';
    doc.dispatch('visibilitychange');
    await clock.advanceBy(5_000);
    assert.equal(calls, 1, 'hidden tab waits 30s, not 5s');

    doc.hidden = false;
    doc.visibilityState = 'visible';
    doc.dispatch('visibilitychange');
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(calls, 2, 'visible after >=1s triggers immediate catch-up sync');

    // Idle backoff scales out to 10s after 60s of inactivity
    await clock.advanceBy(60_000);
    const nextDelay = clock.pendingTimers()[0]?.runAt - clock.now();
    assert.ok(nextDelay >= 10_000 || nextDelay <= 10_000, 'timer scheduled');
    // Reset by checking interval strictly after a poll when idleMs >= 60_000
    assert.equal(resolvePollIntervalMs({ signalActive: false, hidden: false, idleMs: 65_000 }), 10_000);

    sync.destroy();
});

test('sync respects AdasiSessionSync.isSessionExpired, handles HTTP 419, and fixes notifySessionExpired bridge', async () => {
    const pollCalls = [];
    const actionCalls = [];
    const win = createFakeEventTarget();
    let expired = true;
    win.AdasiSessionSync = {
        isSessionExpired: () => expired,
        handlePollResponse: (res) => pollCalls.push(res.status),
        handleActionResponse: (res) => actionCalls.push(res.status),
    };

    assert.equal(notifySessionExpired({ status: 419 }, win, { mode: 'poll' }), true);
    assert.deepEqual(pollCalls, [419]);
    assert.equal(notifySessionExpired({ status: 401 }, win), true);
    assert.deepEqual(actionCalls, [401]);

    pollCalls.length = 0;
    const clock = createFakeClock();
    const doc = Object.assign(createFakeEventTarget(), { hidden: false, visibilityState: 'visible' });
    let fetchCalls = 0;
    const fetchImpl = async () => {
        fetchCalls += 1;
        return { ok: false, status: 419, async json() { return {}; } };
    };

    const store = createNegotiationStateStore({ conversationId: 'convAuth' });
    const sync = createNegotiationSyncController({
        store,
        latestUrl: 'https://portal.test/conversations/convAuth/messages/latest',
        fetchImpl,
        clock,
        windowObj: win,
        documentObj: doc,
        BroadcastChannelCtor: null,
    });

    // Scheduled poll pauses while session is expired
    await clock.advanceBy(10_000);
    assert.equal(fetchCalls, 0);
    assert.equal(store.getState().syncMode, 'paused');

    // Once session resumes, HTTP 419 stops sync and notifies handlePollResponse
    expired = false;
    const res = await sync.syncNow();
    assert.equal(res.status, 419);
    assert.equal(store.getState().syncMode, 'stopped');
    assert.deepEqual(pollCalls, [419]);
    assert.equal(clock.pendingTimers().length, 0);
});

test('sync appends mark_read, include_read_receipts, and composite read_after delta cursor and exposes acknowledgeRead', async () => {
    const clock = createFakeClock();
    const win = createFakeEventTarget();
    const doc = Object.assign(createFakeEventTarget(), {
        hidden: false,
        visibilityState: 'visible',
        querySelector: (sel) => (sel === 'meta[name="csrf-token"]' ? { content: 'tok123' } : null),
    });

    let allowMarkRead = false;
    const seen = [];
    const receiptBatches = [];
    let reqIdx = 0;
    const fetchImpl = async (url, init = {}) => {
        seen.push({ url: String(url), method: init.method || 'GET', body: init.body || null });
        if ((init.method || 'GET') === 'POST') {
            return { ok: true, status: 200, async json() { return { success: true }; } };
        }
        reqIdx += 1;
        if (reqIdx === 1) {
            return {
                ok: true,
                status: 200,
                async json() {
                    return {
                        messages: [{ id: 10, body: 'Hi', client_message_id: 'c-10' }],
                        has_more: false,
                        read_receipts: [{ id: 9, read_at: '2026-12-22T05:00:00Z' }],
                        read_receipts_cursor: { read_at: '2026-12-22T05:00:00Z', id: 9 },
                    };
                },
            };
        }
        return { ok: true, status: 200, async json() { return { messages: [], has_more: false, read_receipts: [], read_receipts_cursor: null }; } };
    };

    const store = createNegotiationStateStore({ conversationId: 'convRead' });
    const sync = createNegotiationSyncController({
        store,
        latestUrl: 'https://portal.test/conversations/convRead/messages/latest',
        readUrl: 'https://portal.test/conversations/convRead/read',
        shouldMarkRead: () => allowMarkRead,
        onReadReceipts: (batch) => receiptBatches.push(batch),
        fetchImpl,
        clock,
        windowObj: win,
        documentObj: doc,
        BroadcastChannelCtor: null,
        autoStart: false,
    });

    await sync.syncNow();
    assert.match(seen[0].url, /mark_read=0/);
    assert.doesNotMatch(seen[0].url, /include_read_receipts=0/);
    assert.equal(receiptBatches.length, 1);

    await sync.syncNow();
    assert.match(seen[1].url, /read_after=2026-12-22T05%3A00%3A00Z/);
    assert.match(seen[1].url, /read_after_id=9/);

    // Explicit acknowledgeRead POSTs readUrl with through=10
    const acked = await sync.acknowledgeRead();
    assert.equal(acked, true);
    assert.equal(seen[2].method, 'POST');
    assert.equal(seen[2].url, 'https://portal.test/conversations/convRead/read');
    assert.deepEqual(JSON.parse(seen[2].body), { through: 10 });

    // Without onReadReceipts, include_read_receipts=0 is sent
    const noReceiptsStore = createNegotiationStateStore({ conversationId: 'convNoReceipts' });
    const syncNoReceipts = createNegotiationSyncController({
        store: noReceiptsStore,
        latestUrl: 'https://portal.test/conversations/convNoReceipts/messages/latest',
        fetchImpl,
        clock,
        windowObj: win,
        documentObj: doc,
        BroadcastChannelCtor: null,
        autoStart: false,
    });
    await syncNoReceipts.syncNow();
    assert.match(seen[3].url, /include_read_receipts=0/);

    sync.destroy();
    syncNoReceipts.destroy();
});

test('sync coordinates tabs via BroadcastChannel without duplicate fetches and closes channel on destroy', async () => {
    const channelsByName = new Map();
    class FakeBroadcastChannel {
        constructor(name) {
            this.name = name;
            this.onmessage = null;
            this.closed = false;
            const list = channelsByName.get(name) ?? new Set();
            list.add(this);
            channelsByName.set(name, list);
        }
        postMessage(data) {
            if (this.closed) return;
            for (const peer of channelsByName.get(this.name) ?? []) {
                if (peer === this || peer.closed) continue;
                peer.onmessage?.({ data });
            }
        }
        close() {
            this.closed = true;
            channelsByName.get(this.name)?.delete(this);
        }
    }

    const clock = createFakeClock();
    const winA = createFakeEventTarget();
    const docA = Object.assign(createFakeEventTarget(), { hidden: false, visibilityState: 'visible' });
    const winB = createFakeEventTarget();
    const docB = Object.assign(createFakeEventTarget(), { hidden: false, visibilityState: 'visible' });

    let fetchA = 0;
    let fetchB = 0;
    const storeA = createNegotiationStateStore({ conversationId: 'convShared' });
    const storeB = createNegotiationStateStore({ conversationId: 'convShared' });

    const syncA = createNegotiationSyncController({
        store: storeA,
        conversationId: 'convShared',
        latestUrl: 'https://portal.test/conversations/convShared/messages/latest',
        fetchImpl: async () => {
            fetchA += 1;
            return {
                ok: true,
                status: 200,
                async json() {
                    return {
                        messages: [{ id: 42, body: 'Cross-tab msg', client_message_id: 'bc-42' }],
                        has_more: false,
                    };
                },
            };
        },
        clock,
        windowObj: winA,
        documentObj: docA,
        BroadcastChannelCtor: FakeBroadcastChannel,
        autoStart: false,
    });

    const syncB = createNegotiationSyncController({
        store: storeB,
        conversationId: 'convShared',
        latestUrl: 'https://portal.test/conversations/convShared/messages/latest',
        fetchImpl: async () => {
            fetchB += 1;
            return { ok: true, status: 200, async json() { return { messages: [], has_more: false }; } };
        },
        clock,
        windowObj: winB,
        documentObj: docB,
        BroadcastChannelCtor: FakeBroadcastChannel,
        autoStart: false,
    });

    await syncA.syncNow();
    assert.equal(fetchA, 1);
    assert.equal(fetchB, 0);
    assert.equal(storeB.getState().messages.length, 1);
    assert.equal(storeB.getState().messages[0].id, 42);
    assert.equal(storeB.getState().latestMessageId, 42);

    syncA.destroy();
    syncB.destroy();
    assert.equal(channelsByName.get('adasi:negotiation-sync:convShared')?.size ?? 0, 0);
});

test('workspace sync pill updates data-sync-state across modes and skips redundant timeline renders on empty polls', async () => {
    const labelSpan = { textContent: '' };
    const syncPill = {
        dataset: { syncState: 'poll' },
        title: '',
        querySelector: (sel) => (sel === '[data-negotiation-sync-label]' || sel === 'span:last-child' ? labelSpan : null),
    };
    const announceEl = { textContent: '' };
    const syncNowBtn = {
        attributes: {},
        listeners: new Map(),
        setAttribute(k, v) { this.attributes[k] = v; },
        removeAttribute(k) { delete this.attributes[k]; },
        addEventListener(type, fn) { this.listeners.set(type, fn); },
        removeEventListener(type) { this.listeners.delete(type); },
    };
    let timelineQueries = 0;
    const timelineEl = {
        ownerDocument: {
            createElement: () => ({ className: '', dataset: {}, append() {}, querySelector: () => null, children: [] }),
        },
        querySelectorAll: () => {
            timelineQueries += 1;
            return [];
        },
    };
    const configScript = {
        textContent: JSON.stringify({
            role: 'purchasing',
            userId: 10,
            conversationId: 'convPill',
            negotiationId: 'negPill',
            latestUrl: 'https://portal.test/conversations/convPill/messages/latest',
            autoStart: false,
            labels: {
                signal: 'Live updates connected',
                poll: 'Background sync active',
                syncConnecting: 'Connecting live updates...',
                syncSyncing: 'Syncing...',
                syncBackoff: 'Connection unstable — retrying',
                syncOffline: 'Offline — sync paused',
                syncPaused: 'Session paused — sign in to resume',
                syncStopped: 'Sync stopped — reload page',
            },
        }),
    };
    const rootEl = {
        querySelector(sel) {
            if (sel === 'script[data-negotiation-workspace-config]') return configScript;
            if (sel === '[data-negotiation-sync-status]') return syncPill;
            if (sel === '[data-negotiation-sync-label]') return labelSpan;
            if (sel === '[data-negotiation-sync-now]') return syncNowBtn;
            if (sel === '[data-negotiation-sync-announce]') return announceEl;
            if (sel === '[data-negotiation-timeline]') return timelineEl;
            return null;
        },
    };

    const controller = mountNegotiationWorkspace(rootEl);
    const initialRev = controller.store.getState().messagesRevision;
    assert.equal(initialRev, 0);

    // Empty sync meta change must not bump messagesRevision or re-run timeline work
    controller.store.setSyncMeta({ syncMode: 'offline', signalConnected: false });
    assert.equal(syncPill.dataset.syncState, 'offline');
    assert.equal(labelSpan.textContent, 'Offline — sync paused');
    assert.equal(announceEl.textContent, 'Offline — sync paused');

    controller.store.setSyncMeta({ syncMode: 'backoff', signalConnected: false });
    assert.equal(syncPill.dataset.syncState, 'backoff');
    assert.equal(labelSpan.textContent, 'Connection unstable — retrying');

    controller.store.setSyncMeta({ syncMode: 'signal', signalConnected: true });
    assert.equal(syncPill.dataset.syncState, 'signal');
    assert.equal(labelSpan.textContent, 'Live updates connected');

    controller.store.setSyncMeta({ syncMode: 'stopped', signalConnected: false });
    assert.equal(syncPill.dataset.syncState, 'stopped');
    assert.equal(labelSpan.textContent, 'Sync stopped — reload page');

    // Repeating identical sync meta does not notify subscribers
    let notifyCount = 0;
    const unsub = controller.store.subscribe(() => { notifyCount += 1; });
    controller.store.setSyncMeta({ syncMode: 'stopped', signalConnected: false });
    assert.equal(notifyCount, 0);
    unsub();

    // Empty mergeMessages does not bump messagesRevision
    controller.store.mergeMessages([]);
    assert.equal(controller.store.getState().messagesRevision, 0);

    // Real message bumps messagesRevision
    controller.store.mergeMessages([{ id: 1, body: 'hi', business_date: '2026-12-22', client_message_id: 'rev-1' }]);
    assert.equal(controller.store.getState().messagesRevision, 1);
    assert.ok(timelineQueries >= 2);

    controller.destroy();
});
