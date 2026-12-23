import { notifySessionExpired } from './format.js';

export const POLL_SIGNAL_ACTIVE_MS = 60_000;
export const POLL_VISIBLE_NO_SIGNAL_MS = 5_000;
export const POLL_HIDDEN_NO_SIGNAL_MS = 30_000;
const IDLE_TIER_1_MS = 60_000;
const IDLE_TIER_2_MS = 120_000;
const IDLE_TIER_3_MS = 300_000;
const POLL_IDLE_TIER_1_MS = 10_000;
const POLL_IDLE_TIER_2_MS = 15_000;
const POLL_IDLE_TIER_3_MS = 30_000;
const VISIBILITY_WAKE_THRESHOLD_MS = 1_000;
const ACTIVITY_THROTTLE_MS = 1_000;
const DEFAULT_BACKOFF_BASE_MS = 2_000;
const DEFAULT_BACKOFF_MAX_MS = 60_000;
const TERMINAL_HTTP_STATUSES = new Set([401, 403, 404, 419]);

export function resolvePollIntervalMs({ signalActive = false, hidden = false, idleMs = 0 } = {}) {
    if (signalActive) return POLL_SIGNAL_ACTIVE_MS;
    if (hidden) return POLL_HIDDEN_NO_SIGNAL_MS;
    const idle = Math.max(0, Number(idleMs) || 0);
    if (idle >= IDLE_TIER_3_MS) return POLL_IDLE_TIER_3_MS;
    if (idle >= IDLE_TIER_2_MS) return POLL_IDLE_TIER_2_MS;
    if (idle >= IDLE_TIER_1_MS) return POLL_IDLE_TIER_1_MS;
    return POLL_VISIBLE_NO_SIGNAL_MS;
}

export function computeBackoffDelayMs(
    failureCount,
    { baseMs = DEFAULT_BACKOFF_BASE_MS, maxMs = DEFAULT_BACKOFF_MAX_MS, randomFn = Math.random } = {},
) {
    const attempt = Math.max(1, Number(failureCount) || 1);
    const exponential = Math.min(maxMs, baseMs * (2 ** (attempt - 1)));
    const r = Math.min(1, Math.max(0, Number(randomFn?.()) || 0));
    const jittered = Math.round(exponential * (0.8 + r * 0.4));
    return Math.min(maxMs, Math.max(baseMs * 0.8, jittered));
}

function appendQueryParams(rawUrl, params) {
    const url = new URL(rawUrl, typeof window !== 'undefined' ? window.location.origin : 'http://localhost');
    for (const [k, v] of Object.entries(params)) {
        if (v !== null && v !== undefined && v !== '') {
            url.searchParams.set(k, String(v));
        }
    }
    return url.toString();
}

function detectPusherConnected(win) {
    if (!win) return false;
    try {
        if (win?.Echo?.connector?.pusher?.connection?.state === 'connected') {
            return true;
        }
    } catch {
        // Ignore unavailable Echo connector.
    }
    try {
        const parentShellState = win?.parent?.AdasiWorkspaceShell?.getNegotiationSignalState?.();
        if (typeof parentShellState?.connected === 'boolean') {
            return parentShellState.connected;
        }
    } catch {
        // Ignore cross-origin parent access errors.
    }
    try {
        if (win?.top && win.top !== win && win.top?.Echo?.connector?.pusher?.connection?.state === 'connected') {
            return true;
        }
    } catch {
        // Ignore cross-origin top access errors.
    }
    return false;
}

function isDocHidden(doc) {
    if (!doc) return false;
    return doc.hidden === true || doc.visibilityState === 'hidden';
}

function readCsrfToken(doc) {
    try {
        return doc?.querySelector?.('meta[name="csrf-token"]')?.content || '';
    } catch {
        return '';
    }
}

function makeTabId(randomFn) {
    const rand = Math.floor((Number(randomFn?.()) || Math.random()) * 1_000_000_000).toString(36);
    return `neg-${Date.now().toString(36)}-${rand}`;
}

/**
 * Coordinates cursor-based message synchronization, signal-aware adaptive polling,
 * cross-tab BroadcastChannel fanout, offline/session guards, exponential backoff,
 * AbortController cancellation, and full listener teardown.
 */
export function createNegotiationSyncController({
    store,
    latestUrl,
    stateUrl = null,
    readUrl = null,
    conversationId = null,
    onReadReceipts = null,
    shouldMarkRead = null,
    idleBackoff = true,
    fetchImpl = (...args) => globalThis.fetch(...args),
    clock = {
        now: () => Date.now(),
        setTimeout: (fn, ms) => globalThis.setTimeout(fn, ms),
        clearTimeout: (id) => globalThis.clearTimeout(id),
    },
    windowObj = typeof window !== 'undefined' ? window : null,
    documentObj = typeof document !== 'undefined' ? document : null,
    navigatorObj = typeof navigator !== 'undefined' ? navigator : null,
    BroadcastChannelCtor = typeof BroadcastChannel === 'function' ? BroadcastChannel : null,
    randomFn = Math.random,
    autoStart = true,
} = {}) {
    if (!store || !latestUrl) {
        throw new Error('store and latestUrl are required to start negotiation sync.');
    }

    const tabId = makeTabId(randomFn);
    const resolvedConversationId = conversationId ?? store.getState()?.conversationId ?? null;
    let destroyed = false;
    let pollTimerId = null;
    let activeAbort = null;
    let failureCount = 0;
    let signalHealthy = detectPusherConnected(windowObj);
    let isOffline = navigatorObj?.onLine === false;
    let wasHidden = isDocHidden(documentObj);
    let lastSyncedAt = null;
    let lastActivityAt = clock.now();
    let lastReadCursor = null;
    let hasUnacknowledgedRead = false;
    let broadcastChannel = null;

    const isSessionExpired = () => {
        try {
            return Boolean(windowObj?.AdasiSessionSync?.isSessionExpired?.());
        } catch {
            return false;
        }
    };

    const currentMode = () => {
        if (destroyed) return 'stopped';
        if (isOffline) return 'offline';
        if (isSessionExpired()) return 'paused';
        if (failureCount > 0) return 'backoff';
        return signalHealthy ? 'signal' : 'poll';
    };

    const clearPollTimer = () => {
        if (pollTimerId !== null) {
            clock.clearTimeout(pollTimerId);
            pollTimerId = null;
        }
    };

    const postChannelMessage = (payload) => {
        if (!broadcastChannel || destroyed) return;
        try {
            broadcastChannel.postMessage({ ...payload, senderTabId: tabId });
        } catch {
            // Closed or unsupported BroadcastChannel payloads must not interrupt sync.
        }
    };

    const scheduleNextPoll = () => {
        clearPollTimer();
        if (destroyed || isOffline) return;
        const idleMs = idleBackoff ? Math.max(0, clock.now() - lastActivityAt) : 0;
        const delayMs = failureCount > 0
            ? computeBackoffDelayMs(failureCount, { randomFn })
            : resolvePollIntervalMs({ signalActive: signalHealthy, hidden: isDocHidden(documentObj), idleMs });

        pollTimerId = clock.setTimeout(() => {
            pollTimerId = null;
            if (isSessionExpired()) {
                store.setSyncMeta({ syncMode: 'paused', signalConnected: false });
                scheduleNextPoll();
                return;
            }
            void syncNow();
        }, delayMs);
    };

    const handleTerminalHttpStatus = (response) => {
        if (response.status === 401 || response.status === 419) {
            notifySessionExpired(response, windowObj, { mode: 'poll' });
        }
        store.setSyncMeta({
            syncMode: 'stopped',
            signalConnected: false,
            error: `http_${response.status}`,
        });
        destroy();
        return { ok: false, status: response.status };
    };

    const syncStateEndpoint = async (signal) => {
        if (!stateUrl || destroyed) return { stopped: false, negotiation: null };
        const response = await fetchImpl(stateUrl, {
            method: 'GET',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            priority: 'low',
            signal,
        });
        if (TERMINAL_HTTP_STATUSES.has(response.status)) {
            handleTerminalHttpStatus(response);
            return { stopped: true, status: response.status, negotiation: null };
        }
        if (!response.ok) {
            throw new Error(`State sync HTTP ${response.status}`);
        }
        const data = await response.json();
        if (data?.negotiation) {
            store.applyNegotiationState(data.negotiation);
        }
        if (Array.isArray(data?.participants)) {
            store.setSyncMeta({ participants: data.participants });
        }
        return { stopped: false, negotiation: data?.negotiation ?? null };
    };

    const acknowledgeRead = async (throughId = null) => {
        if (destroyed || !readUrl) return false;
        const targetId = Number.isInteger(throughId) && throughId > 0
            ? throughId
            : (store.getState()?.latestMessageId || 0);
        if (targetId <= 0) return false;
        if (!hasUnacknowledgedRead && throughId === null) return false;

        try {
            const csrfToken = readCsrfToken(documentObj);
            const headers = {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            };
            if (csrfToken) headers['X-CSRF-TOKEN'] = csrfToken;

            const response = await fetchImpl(readUrl, {
                method: 'POST',
                headers,
                body: JSON.stringify({ through: targetId }),
            });
            if (response.status === 401 || response.status === 419) {
                notifySessionExpired(response, windowObj, { mode: 'poll' });
                return false;
            }
            if (!response.ok) return false;
            hasUnacknowledgedRead = false;
            return true;
        } catch {
            return false;
        }
    };

    const syncNow = async ({ includeState = false, force = false } = {}) => {
        if (destroyed) return { ok: false, aborted: true };
        if (isOffline && !force) {
            store.setSyncMeta({ syncMode: 'offline', signalConnected: false });
            return { ok: false, offline: true };
        }
        if (!force && isSessionExpired()) {
            store.setSyncMeta({ syncMode: 'paused', signalConnected: false });
            scheduleNextPoll();
            return { ok: false, paused: true };
        }
        if (force) {
            lastActivityAt = clock.now();
        }

        clearPollTimer();
        activeAbort?.abort();
        const controller = new AbortController();
        activeAbort = controller;

        postChannelMessage({ type: 'poll_claim', at: clock.now() });

        if (force) {
            store.setSyncMeta({ syncMode: 'syncing', error: null });
        } else {
            store.setSyncMeta({
                syncMode: signalHealthy ? 'signal' : 'poll',
                signalConnected: signalHealthy,
                error: null,
            });
        }

        const collectedMessages = [];
        let latestNegotiation = null;

        try {
            let cursor = store.getState().latestMessageId || 0;
            let hasMore = false;
            let pageGuard = 0;
            let shouldRefreshState = Boolean(includeState);
            const markReadFlag = typeof shouldMarkRead === 'function' ? Boolean(shouldMarkRead()) : null;
            const wantsReadReceipts = typeof onReadReceipts === 'function';

            do {
                if (destroyed || controller.signal.aborted) {
                    return { ok: false, aborted: true };
                }

                const params = { after_id: cursor };
                if (markReadFlag !== null) {
                    params.mark_read = markReadFlag ? '1' : '0';
                }
                if (!wantsReadReceipts) {
                    params.include_read_receipts = '0';
                } else if (lastReadCursor?.read_at) {
                    params.read_after = lastReadCursor.read_at;
                    params.read_after_id = lastReadCursor.id ?? 0;
                }

                const pageUrl = appendQueryParams(latestUrl, params);
                const response = await fetchImpl(pageUrl, {
                    method: 'GET',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    priority: 'low',
                    signal: controller.signal,
                });

                if (TERMINAL_HTTP_STATUSES.has(response.status)) {
                    return handleTerminalHttpStatus(response);
                }
                if (!response.ok) {
                    throw new Error(`Message sync HTTP ${response.status}`);
                }

                const payload = await response.json();
                const messages = Array.isArray(payload?.messages) ? payload.messages : [];
                if (messages.length > 0) {
                    lastActivityAt = clock.now();
                    collectedMessages.push(...messages);
                    if (markReadFlag === false) {
                        hasUnacknowledgedRead = true;
                    }
                }
                store.mergeMessages(messages);

                if (wantsReadReceipts && Array.isArray(payload?.read_receipts) && payload.read_receipts.length > 0) {
                    onReadReceipts(payload.read_receipts);
                }
                if (payload?.read_receipts_cursor?.read_at) {
                    lastReadCursor = {
                        read_at: payload.read_receipts_cursor.read_at,
                        id: Number(payload.read_receipts_cursor.id) || 0,
                    };
                }

                if (payload?.negotiation) {
                    latestNegotiation = payload.negotiation;
                    store.applyNegotiationState(payload.negotiation);
                } else if (
                    stateUrl
                    && messages.some((m) => m && (m.negotiation_offer_version_id != null || (m.type && m.type !== 'text')))
                ) {
                    shouldRefreshState = true;
                }

                const lastMsgId = messages.at(-1)?.id;
                const nextCursor = Number.isInteger(lastMsgId) ? lastMsgId : cursor;
                hasMore = Boolean(payload?.has_more) && nextCursor > cursor;
                cursor = nextCursor;
                pageGuard += 1;
            } while (hasMore && pageGuard < 200);

            if (shouldRefreshState) {
                const stateResult = await syncStateEndpoint(controller.signal);
                if (stateResult.stopped) {
                    return { ok: false, status: stateResult.status };
                }
                if (stateResult.negotiation) {
                    latestNegotiation = stateResult.negotiation;
                }
            }

            failureCount = 0;
            isOffline = navigatorObj?.onLine === false ? true : false;
            lastSyncedAt = clock.now();
            store.setSyncMeta({
                syncMode: isOffline ? 'offline' : (signalHealthy ? 'signal' : 'poll'),
                signalConnected: signalHealthy && !isOffline,
                lastSyncedAt,
                error: null,
            });

            if (collectedMessages.length > 0 || latestNegotiation !== null) {
                postChannelMessage({
                    type: 'sync_result',
                    messages: collectedMessages,
                    negotiation: latestNegotiation,
                    syncedAt: lastSyncedAt,
                });
            }

            scheduleNextPoll();
            return { ok: true };
        } catch (err) {
            if (err?.name === 'AbortError' || controller.signal.aborted || destroyed) {
                return { ok: false, aborted: true };
            }
            failureCount += 1;
            store.setSyncMeta({
                syncMode: isOffline ? 'offline' : 'backoff',
                signalConnected: signalHealthy && !isOffline,
                error: err?.message || 'sync_failed',
            });
            scheduleNextPoll();
            return { ok: false, error: err };
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
            }
        }
    };

    const handleSignal = (event) => {
        if (destroyed) return;
        const signal = event?.detail;
        const decision = store.applySignal(signal);
        if (!decision.shouldSync) return;
        lastActivityAt = clock.now();
        void syncNow({ includeState: Boolean(decision.refreshState) });
    };

    const handleSignalState = (event) => {
        if (destroyed) return;
        const wasHealthy = signalHealthy;
        const explicit = event?.detail?.connected;
        signalHealthy = typeof explicit === 'boolean' ? explicit : detectPusherConnected(windowObj);
        if (wasHealthy && !signalHealthy) {
            lastActivityAt = clock.now();
        }
        store.setSyncMeta({
            signalConnected: signalHealthy && !isOffline,
            syncMode: currentMode(),
        });
        if (failureCount === 0 && !isOffline) scheduleNextPoll();
    };

    const handleActivity = () => {
        if (destroyed) return;
        const now = clock.now();
        if ((now - lastActivityAt) < ACTIVITY_THROTTLE_MS) return;
        lastActivityAt = now;
    };

    const handleVisibilityChange = () => {
        if (destroyed) return;
        const hiddenNow = isDocHidden(documentObj);
        const wokeFromHidden = wasHidden && !hiddenNow;
        wasHidden = hiddenNow;
        if (failureCount > 0 || isOffline) return;
        if (wokeFromHidden) {
            lastActivityAt = clock.now();
            if (!isSessionExpired() && (lastSyncedAt === null || (clock.now() - lastSyncedAt) >= VISIBILITY_WAKE_THRESHOLD_MS)) {
                void syncNow();
                return;
            }
        }
        if (!signalHealthy) scheduleNextPoll();
    };

    const handleOffline = () => {
        if (destroyed) return;
        isOffline = true;
        clearPollTimer();
        activeAbort?.abort();
        activeAbort = null;
        store.setSyncMeta({ syncMode: 'offline', signalConnected: false });
    };

    const handleOnline = () => {
        if (destroyed) return;
        isOffline = false;
        failureCount = 0;
        lastActivityAt = clock.now();
        void syncNow();
    };

    const handleChannelMessage = (event) => {
        if (destroyed) return;
        const data = event?.data;
        if (!data || typeof data !== 'object' || data.senderTabId === tabId) return;
        if (data.type === 'poll_claim') {
            if (!isOffline && failureCount === 0) {
                scheduleNextPoll();
            }
            return;
        }
        if (data.type === 'sync_result') {
            if (Array.isArray(data.messages) && data.messages.length > 0) {
                lastActivityAt = clock.now();
                store.mergeMessages(data.messages);
            }
            if (data.negotiation) {
                store.applyNegotiationState(data.negotiation);
            }
            failureCount = 0;
            lastSyncedAt = typeof data.syncedAt === 'number' ? data.syncedAt : clock.now();
            store.setSyncMeta({
                syncMode: currentMode(),
                signalConnected: signalHealthy && !isOffline,
                lastSyncedAt,
                error: null,
            });
            scheduleNextPoll();
        }
    };

    if (typeof BroadcastChannelCtor === 'function' && resolvedConversationId) {
        try {
            broadcastChannel = new BroadcastChannelCtor(`adasi:negotiation-sync:${resolvedConversationId}`);
            broadcastChannel.onmessage = handleChannelMessage;
        } catch {
            broadcastChannel = null;
        }
    }

    windowObj?.addEventListener?.('adasi:negotiation-signal', handleSignal);
    windowObj?.addEventListener?.('adasi:negotiation-signal-state', handleSignalState);
    windowObj?.addEventListener?.('online', handleOnline);
    windowObj?.addEventListener?.('offline', handleOffline);
    documentObj?.addEventListener?.('visibilitychange', handleVisibilityChange);
    documentObj?.addEventListener?.('pointerdown', handleActivity, { passive: true });
    documentObj?.addEventListener?.('keydown', handleActivity, { passive: true });

    const pusherConn = windowObj?.Echo?.connector?.pusher?.connection;
    const onPusherState = () => handleSignalState({ detail: { connected: detectPusherConnected(windowObj) } });
    const onPusherError = () => {
        signalHealthy = false;
        handleSignalState({ detail: { connected: false } });
    };
    pusherConn?.bind?.('state_change', onPusherState);
    pusherConn?.bind?.('error', onPusherError);

    const destroy = () => {
        if (destroyed) return;
        destroyed = true;
        clearPollTimer();
        activeAbort?.abort();
        activeAbort = null;
        windowObj?.removeEventListener?.('adasi:negotiation-signal', handleSignal);
        windowObj?.removeEventListener?.('adasi:negotiation-signal-state', handleSignalState);
        windowObj?.removeEventListener?.('online', handleOnline);
        windowObj?.removeEventListener?.('offline', handleOffline);
        documentObj?.removeEventListener?.('visibilitychange', handleVisibilityChange);
        documentObj?.removeEventListener?.('pointerdown', handleActivity);
        documentObj?.removeEventListener?.('keydown', handleActivity);
        pusherConn?.unbind?.('state_change', onPusherState);
        pusherConn?.unbind?.('error', onPusherError);
        if (broadcastChannel) {
            try {
                broadcastChannel.onmessage = null;
                broadcastChannel.close?.();
            } catch {
                // Ignore close failures on detached contexts.
            }
            broadcastChannel = null;
        }
    };

    store.setSyncMeta({
        syncMode: isOffline ? 'offline' : (signalHealthy ? 'signal' : 'poll'),
        signalConnected: signalHealthy && !isOffline,
    });

    if (autoStart && !isOffline) {
        scheduleNextPoll();
    }

    return {
        syncNow,
        acknowledgeRead,
        destroy,
        getSignalConnected: () => signalHealthy,
        getSyncMode: currentMode,
    };
}
