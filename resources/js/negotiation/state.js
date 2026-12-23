const TERMINAL_STATUSES = new Set(['AGREED', 'REJECTED']);

function cloneValue(value) {
    if (value == null || typeof value !== 'object') return value;
    if (typeof structuredClone === 'function') {
        try {
            return structuredClone(value);
        } catch {
            // Fallback for objects carrying non-cloneable properties.
        }
    }
    return JSON.parse(JSON.stringify(value));
}

function toNullableInt(value) {
    if (value === null || value === undefined || value === '') return null;
    const parsed = Number(value);
    return Number.isInteger(parsed) && parsed >= 0 ? parsed : null;
}

function messageSortKey(a, b) {
    const aHasId = Number.isInteger(a.id);
    const bHasId = Number.isInteger(b.id);
    if (aHasId && bHasId) return a.id - b.id;
    if (aHasId !== bHasId) return aHasId ? -1 : 1;
    return String(a.created_at || '').localeCompare(String(b.created_at || ''));
}

/**
 * Create an immutable state store for one negotiation workspace instance.
 * Enforces monotonic offer_version guards and deduplicates messages by id and client_message_id.
 */
export function createNegotiationStateStore(initial = {}) {
    let state = {
        conversationId: initial.conversationId ?? null,
        negotiationId: initial.negotiationId ?? null,
        offerVersion: toNullableInt(initial.offerVersion ?? initial.offer_version),
        auditSeq: toNullableInt(initial.auditSeq ?? initial.audit_seq) ?? 0,
        status: initial.status ?? null,
        statusLabel: initial.statusLabel ?? null,
        statusTone: initial.statusTone ?? null,
        current: cloneValue(initial.current ?? {}),
        turn: initial.turn ?? null,
        lockReason: initial.lockReason ?? initial.lock_reason ?? null,
        permissions: cloneValue(initial.permissions ?? {}),
        latestMessageId: toNullableInt(initial.latestMessageId ?? initial.latest_message_id) ?? 0,
        lastSignalOccurredAt: initial.lastSignalOccurredAt ?? null,
        syncMode: initial.syncMode ?? 'idle',
        signalConnected: Boolean(initial.signalConnected),
        lastSyncedAt: initial.lastSyncedAt ?? null,
        error: null,
        messagesRevision: 0,
        stateRevision: 0,
        messages: [],
    };

    const listeners = new Set();

    const notify = () => {
        const snapshot = getState();
        for (const listener of [...listeners]) {
            try {
                listener(snapshot);
            } catch {
                // Listener exceptions must never break store synchronization.
            }
        }
    };

    const getState = () => cloneValue(state);

    const getOfferVersion = () => state.offerVersion;

    const mergeMessages = (incoming) => {
        if (!Array.isArray(incoming) || incoming.length === 0) {
            return { added: 0, updated: 0, messages: getState().messages };
        }

        const next = state.messages.map((m) => cloneValue(m));
        const byId = new Map();
        const byClientId = new Map();

        const reindex = () => {
            byId.clear();
            byClientId.clear();
            next.forEach((msg, index) => {
                if (Number.isInteger(msg.id)) byId.set(msg.id, index);
                if (typeof msg.client_message_id === 'string' && msg.client_message_id !== '') {
                    byClientId.set(msg.client_message_id, index);
                }
            });
        };

        reindex();
        let added = 0;
        let updated = 0;
        let maxId = state.latestMessageId;

        for (const raw of incoming) {
            if (!raw || typeof raw !== 'object') continue;
            const item = cloneValue(raw);
            const numericId = toNullableInt(item.id);
            if (numericId !== null) item.id = numericId;

            let existingIdx = numericId !== null ? byId.get(numericId) : undefined;
            if (existingIdx === undefined && typeof item.client_message_id === 'string' && item.client_message_id !== '') {
                existingIdx = byClientId.get(item.client_message_id);
            }

            if (existingIdx !== undefined) {
                next[existingIdx] = { ...next[existingIdx], ...item };
                delete next[existingIdx].local_pending;
                updated += 1;
            } else {
                next.push(item);
                added += 1;
            }

            if (numericId !== null && numericId > maxId) {
                maxId = numericId;
            }
            reindex();
        }

        const changed = added > 0 || updated > 0;
        next.sort(messageSortKey);
        state = {
            ...state,
            messages: next,
            latestMessageId: maxId,
            messagesRevision: changed ? state.messagesRevision + 1 : state.messagesRevision,
            error: null,
        };
        if (changed) notify();

        return { added, updated, messages: getState().messages };
    };

    const applyNegotiationState = (nextState) => {
        if (!nextState || typeof nextState !== 'object') {
            return { applied: false, reason: 'invalid_payload' };
        }

        const currentVersion = state.offerVersion;
        const incomingVersion = toNullableInt(nextState.offer_version ?? nextState.offerVersion);
        if (currentVersion !== null && incomingVersion !== null && incomingVersion < currentVersion) {
            return { applied: false, reason: 'stale_offer_version' };
        }

        const incomingStatus = nextState.status ?? state.status;
        if (
            currentVersion !== null
            && incomingVersion === currentVersion
            && TERMINAL_STATUSES.has(state.status)
            && incomingStatus !== state.status
        ) {
            return { applied: false, reason: 'stale_terminal_status' };
        }

        const incomingAuditSeq = toNullableInt(nextState.audit_seq ?? nextState.auditSeq);
        if (
            currentVersion !== null
            && incomingVersion === currentVersion
            && incomingAuditSeq !== null
            && incomingAuditSeq < state.auditSeq
        ) {
            return { applied: false, reason: 'stale_audit_seq' };
        }

        state = {
            ...state,
            offerVersion: incomingVersion ?? state.offerVersion,
            auditSeq: incomingAuditSeq ?? state.auditSeq,
            status: incomingStatus,
            statusLabel: nextState.status_label ?? state.statusLabel,
            statusTone: nextState.status_tone ?? state.statusTone,
            current: nextState.current ? cloneValue(nextState.current) : state.current,
            turn: nextState.turn ?? state.turn,
            lockReason: nextState.lock_reason !== undefined ? nextState.lock_reason : state.lockReason,
            permissions: nextState.permissions ? cloneValue(nextState.permissions) : state.permissions,
            stateRevision: state.stateRevision + 1,
        };
        notify();

        return { applied: true };
    };

    const applySignal = (signal) => {
        if (!signal || typeof signal !== 'object') {
            return { shouldSync: false, ignoreReason: 'invalid_signal' };
        }
        if (signal.conversation && state.conversationId && String(signal.conversation) !== String(state.conversationId)) {
            return { shouldSync: false, ignoreReason: 'other_conversation' };
        }

        const sigVersion = toNullableInt(signal.offer_version);
        const sigLastMessageId = toNullableInt(signal.last_message_id);
        const hasNewMessage = sigLastMessageId !== null && sigLastMessageId > state.latestMessageId;
        const hasNewerVersion = sigVersion !== null && (state.offerVersion === null || sigVersion > state.offerVersion);
        const hasStatusChange = typeof signal.status === 'string' && signal.status !== '' && signal.status !== state.status;
        const hasStateOnlySignal = sigLastMessageId === null
            && typeof signal.occurred_at === 'string'
            && signal.occurred_at !== ''
            && signal.occurred_at !== state.lastSignalOccurredAt;

        if (state.offerVersion !== null && sigVersion !== null && sigVersion < state.offerVersion && !hasNewMessage) {
            return { shouldSync: false, ignoreReason: 'stale_offer_version' };
        }

        if (!hasNewMessage && !hasNewerVersion && !hasStatusChange && !hasStateOnlySignal) {
            return { shouldSync: false, ignoreReason: 'already_current' };
        }

        if (hasStateOnlySignal) {
            state = { ...state, lastSignalOccurredAt: signal.occurred_at };
        }

        return {
            shouldSync: true,
            refreshState: hasNewerVersion || hasStatusChange || hasStateOnlySignal,
            fetchMessages: hasNewMessage || sigLastMessageId === null,
        };
    };

    const setSyncMeta = (patch) => {
        if (!patch || typeof patch !== 'object') return;
        let changed = false;
        for (const [key, value] of Object.entries(patch)) {
            if (!Object.is(state[key], value)) {
                changed = true;
                break;
            }
        }
        if (!changed) return;
        state = { ...state, ...patch };
        notify();
    };

    const subscribe = (listener) => {
        if (typeof listener !== 'function') return () => {};
        listeners.add(listener);
        return () => listeners.delete(listener);
    };

    if (Array.isArray(initial.messages) && initial.messages.length > 0) {
        mergeMessages(initial.messages);
    }

    return {
        getState,
        getOfferVersion,
        mergeMessages,
        applyNegotiationState,
        applySignal,
        setSyncMeta,
        subscribe,
    };
}

