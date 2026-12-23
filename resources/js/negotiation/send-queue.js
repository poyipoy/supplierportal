const STORAGE_PREFIX = 'adasi_chat_draft_outbox_';
const UUID_V4_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const BINDING_ACTIONS = new Set([
    'accept',
    'reject',
    'counter',
    'request_revision',
    'respond',
    'approve',
    'generate_po',
    'accept_quotation',
    'reject_quotation',
]);

export function negotiationOutboxStorageKey(userId, conversationId) {
    const u = String(userId ?? '').trim();
    const c = String(conversationId ?? '').trim();
    if (!u || !c) {
        throw new Error('Both userId and conversationId are required for the negotiation outbox key.');
    }
    return `${STORAGE_PREFIX}${u}_${c}`;
}

export function generateUuidV4() {
    if (typeof globalThis.crypto?.randomUUID === 'function') {
        return globalThis.crypto.randomUUID();
    }
    const bytes = new Uint8Array(16);
    if (typeof globalThis.crypto?.getRandomValues === 'function') {
        globalThis.crypto.getRandomValues(bytes);
    } else {
        for (let i = 0; i < 16; i += 1) {
            bytes[i] = Math.floor(Math.random() * 256);
        }
    }
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

function defaultStorage() {
    try {
        return typeof window !== 'undefined' ? window.localStorage : null;
    } catch {
        return null;
    }
}

function readCsrfToken(documentObj) {
    try {
        return documentObj?.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.('content') || '';
    } catch {
        return '';
    }
}

function normalizeQueueEntry(entry) {
    if (!entry || typeof entry !== 'object') return null;
    if (entry.visibility !== 'external' || entry.kind !== 'message') return null;
    if (typeof entry.body !== 'string' || entry.body.trim() === '') return null;
    if (!UUID_V4_RE.test(String(entry.client_message_id || ''))) return null;
    const idempotencyKey = UUID_V4_RE.test(String(entry.idempotency_key || ''))
        ? entry.idempotency_key
        : entry.client_message_id;

    return {
        kind: 'message',
        visibility: 'external',
        body: entry.body,
        client_message_id: entry.client_message_id,
        idempotency_key: idempotencyKey,
        created_at: entry.created_at || new Date().toISOString(),
        attempts: Number(entry.attempts) || 0,
    };
}

/**
 * Persists and flushes only external plain-text conversation messages.
 * Refuses internal notes, file attachments, and binding commercial actions.
 */
export function createNegotiationSendQueue({
    userId,
    conversationId,
    sendUrl,
    storage = defaultStorage(),
    fetchImpl = (...args) => globalThis.fetch(...args),
    windowObj = typeof window !== 'undefined' ? window : null,
    documentObj = typeof document !== 'undefined' ? document : null,
    onSent = null,
    onAuthExpired = null,
    onPermanentFailure = null,
    onChange = null,
} = {}) {
    const key = negotiationOutboxStorageKey(userId, conversationId);
    let destroyed = false;
    let activeFlush = null;

    const loadQueue = () => {
        try {
            const raw = storage?.getItem?.(key);
            if (!raw) return [];
            const parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed.map(normalizeQueueEntry).filter(Boolean) : [];
        } catch {
            return [];
        }
    };

    let queue = loadQueue();

    const saveQueue = () => {
        try {
            if (!storage) return;
            if (queue.length === 0) {
                storage.removeItem?.(key);
            } else {
                storage.setItem?.(key, JSON.stringify(queue));
            }
        } catch {
            // Storage quota / private mode failures keep in-memory queue usable.
        }
        onChange?.(getPending());
    };

    const getPending = () => queue.map((item) => ({ ...item }));

    const assertExternalTextOnly = (input) => {
        const visibility = input?.visibility ?? 'external';
        if (visibility !== 'external') {
            throw new Error('Internal notes cannot be queued offline.');
        }
        const attachments = input?.attachments ?? input?.files;
        if ((Array.isArray(attachments) && attachments.length > 0) || Boolean(input?.hasFiles)) {
            throw new Error('Attachments cannot be queued offline.');
        }
        const action = String(input?.action || input?.decision || '').trim().toLowerCase();
        if (action !== '' || BINDING_ACTIONS.has(action) || input?.kind === 'decision' || input?.expected_offer_version !== undefined) {
            throw new Error('Binding negotiation actions cannot be queued offline.');
        }
        const body = typeof input?.body === 'string' ? input.body : '';
        if (body.trim() === '') {
            throw new Error('Cannot queue an empty negotiation message.');
        }
        return body;
    };

    const sendSingle = async (item) => {
        const csrfToken = readCsrfToken(documentObj);
        const headers = {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'Idempotency-Key': item.idempotency_key,
        };
        if (csrfToken) headers['X-CSRF-TOKEN'] = csrfToken;

        const response = await fetchImpl(sendUrl, {
            method: 'POST',
            headers,
            body: JSON.stringify({
                body: item.body,
                visibility: 'external',
                client_message_id: item.client_message_id,
            }),
        });

        if (response.status === 401 || response.status === 419) {
            return { outcome: 'auth_expired', status: response.status };
        }

        const payload = await response.json().catch(() => null);
        if (response.ok) {
            return { outcome: 'sent', payload };
        }

        if (response.status >= 400 && response.status < 500 && response.status !== 408 && response.status !== 429) {
            return { outcome: 'permanent', status: response.status, payload };
        }

        return { outcome: 'transient', status: response.status, payload };
    };

    const flush = async () => {
        if (destroyed || !sendUrl || queue.length === 0) return { flushed: 0, remaining: queue.length };
        if (activeFlush) return activeFlush;

        activeFlush = (async () => {
            let flushed = 0;
            while (!destroyed && queue.length > 0) {
                if (windowObj?.navigator && windowObj.navigator.onLine === false) {
                    break;
                }
                const head = queue[0];
                head.attempts += 1;
                try {
                    const result = await sendSingle(head);
                    if (result.outcome === 'sent') {
                        queue = queue.slice(1);
                        saveQueue();
                        flushed += 1;
                        onSent?.(result.payload, head);
                        continue;
                    }
                    if (result.outcome === 'permanent') {
                        queue = queue.slice(1);
                        saveQueue();
                        onPermanentFailure?.(result, head);
                        continue;
                    }
                    if (result.outcome === 'auth_expired') {
                        saveQueue();
                        onAuthExpired?.(result, head);
                        break;
                    }
                    saveQueue();
                    break;
                } catch {
                    saveQueue();
                    break;
                }
            }
            return { flushed, remaining: queue.length };
        })();

        try {
            return await activeFlush;
        } finally {
            activeFlush = null;
        }
    };

    const enqueueExternalText = async (input = {}) => {
        if (destroyed) {
            throw new Error('Cannot enqueue after send queue teardown.');
        }
        const body = assertExternalTextOnly(input);
        const rawUuid = input?.clientMessageId ?? input?.client_message_id;
        const clientMessageId = UUID_V4_RE.test(String(rawUuid || '')) ? String(rawUuid) : generateUuidV4();
        const entry = {
            kind: 'message',
            visibility: 'external',
            body,
            client_message_id: clientMessageId,
            idempotency_key: clientMessageId,
            created_at: new Date().toISOString(),
            attempts: 0,
        };
        queue = [...queue, entry];
        saveQueue();

        if (!windowObj?.navigator || windowObj.navigator.onLine !== false) {
            await flush();
        }
        return { ...entry };
    };

    const handleOnline = () => {
        if (!destroyed) void flush();
    };
    windowObj?.addEventListener?.('online', handleOnline);

    const destroy = () => {
        destroyed = true;
        windowObj?.removeEventListener?.('online', handleOnline);
    };

    return {
        storageKey: key,
        getPending,
        enqueueExternalText,
        flush,
        destroy,
    };
}

