import { generateUuidV4 } from './send-queue.js';
import {
    el,
    extractErrorMessage,
    formatBytes,
    notifySessionExpired,
    readCsrfToken,
} from './format.js';

const DRAFT_STORAGE_PREFIX = 'adasi_chat_draft_text_';
const MAX_FILES = 5;
const MAX_FILE_BYTES = 10 * 1024 * 1024;
const mountedComposers = new WeakMap();
let composerUid = 0;

const DEFAULT_COMPOSER_LABELS = Object.freeze({
    channelLegend: 'Message visibility channel',
    toPartner: 'To :name',
    internalOption: 'Internal note',
    internalBanner: 'Only ADASI team can read this',
    sendExternal: 'Send to :name',
    saveInternal: 'Save internal note',
    messageLabel: 'Message',
    placeholderExternal: 'Write a message (Enter to send, Shift+Enter for new line)...',
    placeholderInternal: 'Write an internal note for ADASI Purchasing only...',
    attachFiles: 'Attach files',
    removeFile: 'Remove :name',
    sending: 'Sending...',
    notSent: 'Not sent',
    sendAgain: 'Send again',
    fileTooLarge: ':name exceeds the 10 MB limit.',
    tooManyFiles: 'Maximum 5 attachments per message.',
    readOnly: 'You have read-only access to this conversation.',
});

function interpolate(tpl, params = {}) {
    let out = String(tpl ?? '');
    for (const [k, v] of Object.entries(params)) {
        out = out.replaceAll(`:${k}`, String(v ?? ''));
    }
    return out;
}

function externalDraftKey(userId, conversationId) {
    const u = String(userId ?? '').trim();
    const c = String(conversationId ?? '').trim();
    return u && c ? `${DRAFT_STORAGE_PREFIX}${u}_${c}` : null;
}

function defaultStorage() {
    try {
        return typeof window !== 'undefined' ? window.localStorage : null;
    } catch {
        return null;
    }
}

/**
 * Reusable dual-channel negotiation message composer scoped strictly per root element.
 * Shared contract for both conversations/workspace.blade.php (NEG-25) and chat drawer (NEG-27).
 */
export function mountNegotiationComposer(rootEl, options = {}) {
    if (!rootEl) return null;
    if (mountedComposers.has(rootEl)) {
        return mountedComposers.get(rootEl);
    }

    const doc = options.documentObj || rootEl.ownerDocument || (typeof document !== 'undefined' ? document : null);
    const win = options.windowObj || (typeof window !== 'undefined' ? window : null);
    if (!doc) return null;

    const uid = ++composerUid;
    const labels = { ...DEFAULT_COMPOSER_LABELS, ...(options.labels || {}) };
    const storage = options.storage !== undefined ? options.storage : defaultStorage();
    const fetchImpl = options.fetchImpl || ((...args) => globalThis.fetch(...args));
    const unsavedGuard = options.unsavedGuard !== undefined ? options.unsavedGuard : (win?.AdasiUnsaved || null);

    let role = options.role || 'supplier';
    let userId = options.userId ?? null;
    let conversationId = options.conversationId || '';
    let partnerName = options.partnerName || 'Counterparty';
    let sendUrl = options.sendUrl || '';
    let canMessage = options.canMessage !== false;
    let canNoteInternal = role === 'purchasing' && Boolean(options.canNoteInternal);
    let sendQueue = options.sendQueue || null;

    let activeChannel = 'external';
    let isSending = false;
    let destroyed = false;
    let lastCompositionEndAt = null;
    let pendingRetryUuid = null;

    // In-memory store separated strictly by conversationId AND channel. Internal notes NEVER touch storage.
    const draftsByConversation = new Map();

    const getConversationDrafts = (convId = conversationId) => {
        const key = String(convId || '__default__');
        if (!draftsByConversation.has(key)) {
            let initialExternal = '';
            const storageKey = externalDraftKey(userId, convId);
            if (storageKey && storage?.getItem) {
                try {
                    initialExternal = storage.getItem(storageKey) || '';
                } catch {
                    initialExternal = '';
                }
            }
            draftsByConversation.set(key, {
                external: { text: initialExternal, files: [] },
                internal: { text: '', files: [] },
            });
        }
        return draftsByConversation.get(key);
    };

    const persistExternalTextOnly = () => {
        const storageKey = externalDraftKey(userId, conversationId);
        if (!storageKey || !storage) return;
        const text = getConversationDrafts().external.text;
        try {
            if (text.trim() === '') {
                storage.removeItem?.(storageKey);
            } else {
                storage.setItem?.(storageKey, text);
            }
        } catch {
            // Storage quota / private mode failures stay non-fatal.
        }
    };

    const hasUnsavedDraft = () => {
        const d = getConversationDrafts();
        return d.external.text.trim() !== ''
            || d.internal.text.trim() !== ''
            || d.external.files.length > 0
            || d.internal.files.length > 0;
    };

    let unregisterDirty = null;
    if (typeof unsavedGuard?.registerDirtySource === 'function') {
        try {
            unregisterDirty = unsavedGuard.registerDirtySource(() => !destroyed && hasUnsavedDraft());
        } catch {
            unregisterDirty = null;
        }
    }

    rootEl.replaceChildren();
    const form = el(doc, 'form', 'neg-composer');
    form.setAttribute('data-neg-composer-form', '');
    form.setAttribute('data-track-unsaved', 'false');

    // Buyer-only two-channel radio selector (never rendered for supplier).
    let channelFieldset = null;
    let externalRadio = null;
    let internalRadio = null;
    let externalRadioLabelText = null;
    let internalBanner = null;

    const buildChannelMarkup = () => {
        if (channelFieldset?.parentNode) {
            channelFieldset.parentNode.replaceChildren();
        }
        channelFieldset = null;
        externalRadio = null;
        internalRadio = null;
        internalBanner = null;

        if (role !== 'purchasing' || !canNoteInternal) return;

        channelFieldset = el(doc, 'fieldset', 'neg-channel-fieldset');
        channelFieldset.setAttribute('data-negotiation-channel-switch', '');
        channelFieldset.append(el(doc, 'legend', 'tw:sr-only', labels.channelLegend));

        const extId = `neg-ch-ext-${uid}`;
        const extLabel = el(doc, 'label', 'neg-channel-radio ui-focus-ring');
        extLabel.setAttribute('for', extId);
        externalRadio = el(doc, 'input', 'neg-channel-radio__input');
        externalRadio.setAttribute('type', 'radio');
        externalRadio.setAttribute('id', extId);
        externalRadio.setAttribute('name', `neg_channel_${uid}`);
        externalRadio.setAttribute('value', 'external');
        externalRadio.setAttribute('data-channel-option', 'external');
        externalRadio.checked = activeChannel === 'external';
        externalRadioLabelText = el(doc, 'span', '', interpolate(labels.toPartner, { name: partnerName }));
        extLabel.append(externalRadio, externalRadioLabelText);

        const intId = `neg-ch-int-${uid}`;
        const intLabel = el(doc, 'label', 'neg-channel-radio ui-focus-ring');
        intLabel.setAttribute('for', intId);
        internalRadio = el(doc, 'input', 'neg-channel-radio__input');
        internalRadio.setAttribute('type', 'radio');
        internalRadio.setAttribute('id', intId);
        internalRadio.setAttribute('name', `neg_channel_${uid}`);
        internalRadio.setAttribute('value', 'internal');
        internalRadio.setAttribute('data-channel-option', 'internal');
        internalRadio.checked = activeChannel === 'internal';
        intLabel.append(internalRadio, el(doc, 'span', '', labels.internalOption));

        externalRadio.addEventListener('change', () => {
            if (externalRadio.checked) setChannel('external');
        });
        internalRadio.addEventListener('change', () => {
            if (internalRadio.checked) setChannel('internal');
        });

        channelFieldset.append(extLabel, intLabel);

        internalBanner = el(doc, 'p', 'neg-composer__internal-banner', labels.internalBanner);
        internalBanner.setAttribute('data-neg-internal-banner', '');
        internalBanner.setAttribute('role', 'status');
        internalBanner.hidden = activeChannel !== 'internal';
    };

    const channelHost = el(doc, 'div', 'neg-composer__channel-host');
    const filesList = el(doc, 'div', 'neg-composer__files');
    filesList.setAttribute('data-neg-composer-files', '');
    filesList.hidden = true;

    const textareaId = `neg-composer-body-${uid}`;
    const bodyLabel = el(doc, 'label', 'tw:sr-only', labels.messageLabel);
    bodyLabel.setAttribute('for', textareaId);

    const textarea = el(doc, 'textarea', 'ui-textarea neg-composer__textarea');
    textarea.setAttribute('id', textareaId);
    textarea.setAttribute('name', 'body');
    textarea.setAttribute('rows', '2');
    textarea.setAttribute('data-neg-composer-input', '');

    const controlsRow = el(doc, 'div', 'neg-composer__controls');
    const fileInputId = `neg-composer-file-${uid}`;
    const fileLabel = el(doc, 'label', 'ui-button ui-button--outline ui-button--sm ui-focus-ring neg-composer__file-trigger', labels.attachFiles);
    fileLabel.setAttribute('for', fileInputId);
    const fileInput = el(doc, 'input', 'tw:sr-only');
    fileInput.setAttribute('type', 'file');
    fileInput.setAttribute('id', fileInputId);
    fileInput.setAttribute('multiple', '');
    fileInput.setAttribute('accept', '.jpg,.jpeg,.png,.pdf,.xlsx,.xls,.doc,.docx');
    fileInput.setAttribute('data-neg-composer-file-input', '');

    const submitBtn = el(doc, 'button', 'ui-button ui-button--primary ui-button--sm ui-focus-ring');
    submitBtn.setAttribute('type', 'submit');
    submitBtn.setAttribute('data-neg-composer-submit', '');

    controlsRow.append(textarea, fileLabel, fileInput, submitBtn);

    const progress = el(doc, 'progress', 'ui-progress neg-ws__progress');
    progress.setAttribute('data-neg-composer-progress', '');
    progress.hidden = true;

    const statusRow = el(doc, 'div', 'neg-composer__status-row');
    const statusText = el(doc, 'p', 'neg-composer__status');
    statusText.setAttribute('data-neg-composer-status', '');
    statusText.setAttribute('role', 'status');
    statusText.setAttribute('aria-live', 'polite');
    const retryBtn = el(doc, 'button', 'ui-button ui-button--outline ui-button--sm ui-focus-ring', labels.sendAgain);
    retryBtn.setAttribute('type', 'button');
    retryBtn.setAttribute('data-neg-composer-retry', '');
    retryBtn.hidden = true;
    statusRow.append(statusText, retryBtn);

    form.append(channelHost, filesList, bodyLabel, controlsRow, progress, statusRow);
    rootEl.append(form);

    const renderFiles = () => {
        const files = getConversationDrafts()[activeChannel].files;
        filesList.replaceChildren();
        filesList.hidden = files.length === 0;
        for (let i = 0; i < files.length; i += 1) {
            const file = files[i];
            const chip = el(doc, 'span', 'neg-file-chip');
            chip.append(el(doc, 'span', 'neg-file-chip__name', `${file.name} (${formatBytes(file.size)})`));
            const rm = el(doc, 'button', 'neg-file-chip__remove ui-focus-ring', '×');
            rm.setAttribute('type', 'button');
            rm.setAttribute('aria-label', interpolate(labels.removeFile, { name: file.name }));
            const idx = i;
            rm.addEventListener('click', () => {
                const cur = getConversationDrafts()[activeChannel].files;
                cur.splice(idx, 1);
                renderFiles();
                options.onDraftStateChange?.(hasUnsavedDraft());
            });
            chip.append(rm);
            filesList.append(chip);
        }
    };

    const syncUiToChannel = () => {
        const isInternal = activeChannel === 'internal' && role === 'purchasing' && canNoteInternal;
        form.classList.toggle('neg-composer--internal', isInternal);
        if (externalRadio) externalRadio.checked = !isInternal;
        if (internalRadio) internalRadio.checked = isInternal;
        if (internalBanner) internalBanner.hidden = !isInternal;
        if (externalRadioLabelText) {
            externalRadioLabelText.textContent = interpolate(labels.toPartner, { name: partnerName });
        }

        const draft = getConversationDrafts()[isInternal ? 'internal' : 'external'];
        textarea.value = draft.text;
        textarea.setAttribute('placeholder', isInternal ? labels.placeholderInternal : labels.placeholderExternal);
        submitBtn.textContent = isInternal ? labels.saveInternal : interpolate(labels.sendExternal, { name: partnerName });

        const disabled = !canMessage || !sendUrl || isSending;
        textarea.disabled = !canMessage || !sendUrl;
        textarea.readOnly = isSending;
        fileInput.disabled = disabled;
        submitBtn.disabled = disabled;

        if (!canMessage) {
            statusText.textContent = labels.readOnly;
        }
        renderFiles();
    };

    const setChannel = (nextChannel) => {
        const normalized = nextChannel === 'internal' && role === 'purchasing' && canNoteInternal ? 'internal' : 'external';
        if (activeChannel !== normalized) {
            // Save current textarea into current channel bucket BEFORE switching.
            getConversationDrafts()[activeChannel].text = textarea.value;
            if (activeChannel === 'external') persistExternalTextOnly();
            activeChannel = normalized;
            pendingRetryUuid = null;
            retryBtn.hidden = true;
            statusText.textContent = '';
        }
        syncUiToChannel();
        return activeChannel;
    };

    const rebuildChannelHeader = () => {
        channelHost.replaceChildren();
        buildChannelMarkup();
        if (channelFieldset) channelHost.append(channelFieldset);
        if (internalBanner) channelHost.append(internalBanner);
        syncUiToChannel();
    };

    const setStatusError = (reason) => {
        statusText.textContent = [labels.notSent, reason].filter(Boolean).join('. ');
        retryBtn.hidden = false;
    };

    const submit = async () => {
        if (destroyed || isSending || !canMessage || !sendUrl) return { ok: false };
        const channel = activeChannel === 'internal' && role === 'purchasing' && canNoteInternal ? 'internal' : 'external';
        const draft = getConversationDrafts()[channel];
        draft.text = textarea.value;
        const body = draft.text.trim();
        const files = [...draft.files];

        if (body === '' && files.length === 0) {
            return { ok: false, reason: 'empty' };
        }

        isSending = true;
        retryBtn.hidden = true;
        statusText.textContent = labels.sending;
        syncUiToChannel();

        const clientMessageId = pendingRetryUuid || generateUuidV4();
        pendingRetryUuid = clientMessageId;

        try {
            // External plain-text (no attachments) uses offline-resilient sendQueue.
            if (channel === 'external' && files.length === 0 && sendQueue) {
                const hadStatusBefore = statusText.textContent;
                const queued = await sendQueue.enqueueExternalText({ body, clientMessageId });
                draft.text = '';
                textarea.value = '';
                pendingRetryUuid = null;
                persistExternalTextOnly();
                // Preserve any error/auth-expired status written by sendQueue callbacks during flush.
                if (statusText.textContent === labels.sending || statusText.textContent === hadStatusBefore) {
                    statusText.textContent = typeof sendQueue.size === 'function' && sendQueue.size() > 0
                        ? labels.notSent
                        : '';
                }
                options.onDraftStateChange?.(hasUnsavedDraft());
                options.onMessageSent?.({ queued, channel: 'external' });
                return { ok: true, queued };
            }

            // Internal notes and messages with attachments NEVER enter offline localStorage queue.
            if (files.length > 0) progress.hidden = false;
            const formData = new FormData();
            formData.append('body', body);
            formData.append('visibility', channel);
            formData.append('client_message_id', clientMessageId);
            for (const file of files) {
                formData.append('attachments[]', file);
            }

            const csrf = readCsrfToken(doc);
            const headers = {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'Idempotency-Key': clientMessageId,
            };
            if (csrf) headers['X-CSRF-TOKEN'] = csrf;

            const response = await fetchImpl(sendUrl, {
                method: 'POST',
                headers,
                body: formData,
            });

            if (response.status === 401 || response.status === 419) {
                notifySessionExpired(response, win);
                options.onAuthExpired?.(response);
                setStatusError('Session expired.');
                return { ok: false, status: response.status };
            }

            const payload = await response.json().catch(() => null);
            if (!response.ok || payload?.success !== true) {
                setStatusError(extractErrorMessage(payload, ''));
                return { ok: false, status: response.status, payload };
            }

            draft.text = '';
            draft.files = [];
            textarea.value = '';
            fileInput.value = '';
            pendingRetryUuid = null;
            if (channel === 'external') persistExternalTextOnly();
            statusText.textContent = '';
            retryBtn.hidden = true;
            options.onDraftStateChange?.(hasUnsavedDraft());
            options.onMessageSent?.(payload);
            return { ok: true, payload };
        } catch {
            setStatusError('');
            return { ok: false, networkError: true };
        } finally {
            isSending = false;
            progress.hidden = true;
            syncUiToChannel();
        }
    };

    const onInput = () => {
        getConversationDrafts()[activeChannel].text = textarea.value;
        if (activeChannel === 'external') persistExternalTextOnly();
        pendingRetryUuid = null;
        options.onDraftStateChange?.(hasUnsavedDraft());
    };

    const onCompositionEnd = (event) => {
        lastCompositionEndAt = typeof event?.timeStamp === 'number' ? event.timeStamp : null;
    };

    const onKeydown = (event) => {
        if (event.key !== 'Enter' || event.shiftKey) return;
        const recentComp = lastCompositionEndAt !== null
            && typeof event.timeStamp === 'number'
            && Math.abs(event.timeStamp - lastCompositionEndAt) < 50;
        if (event.isComposing || event.keyCode === 229 || recentComp) {
            return;
        }
        event.preventDefault();
        form.requestSubmit();
    };

    const onFileChange = () => {
        const picked = Array.from(fileInput.files || []);
        if (picked.length === 0) return;
        const bucket = getConversationDrafts()[activeChannel].files;
        for (const file of picked) {
            if (bucket.length >= MAX_FILES) {
                statusText.textContent = labels.tooManyFiles;
                break;
            }
            if (Number(file.size) > MAX_FILE_BYTES) {
                statusText.textContent = interpolate(labels.fileTooLarge, { name: file.name });
                continue;
            }
            bucket.push(file);
        }
        fileInput.value = '';
        renderFiles();
        options.onDraftStateChange?.(hasUnsavedDraft());
    };

    const onFormSubmit = (event) => {
        event.preventDefault();
        void submit();
    };
    const onRetryClick = () => void submit();

    textarea.addEventListener('input', onInput);
    textarea.addEventListener('compositionend', onCompositionEnd);
    textarea.addEventListener('keydown', onKeydown);
    fileInput.addEventListener('change', onFileChange);
    form.addEventListener('submit', onFormSubmit);
    retryBtn.addEventListener('click', onRetryClick);

    rebuildChannelHeader();

    const controller = Object.freeze({
        root: rootEl,
        getChannel: () => activeChannel,
        setChannel,
        getDraft: (ch = activeChannel) => getConversationDrafts()[ch === 'internal' ? 'internal' : 'external'].text,
        setDraft(ch, text) {
            const target = ch === 'internal' && role === 'purchasing' && canNoteInternal ? 'internal' : 'external';
            getConversationDrafts()[target].text = String(text ?? '');
            if (target === 'external') persistExternalTextOnly();
            if (target === activeChannel) textarea.value = getConversationDrafts()[target].text;
            options.onDraftStateChange?.(hasUnsavedDraft());
        },
        getFiles: (ch = activeChannel) => [...getConversationDrafts()[ch === 'internal' ? 'internal' : 'external'].files],
        setFiles(ch, files) {
            const target = ch === 'internal' && role === 'purchasing' && canNoteInternal ? 'internal' : 'external';
            getConversationDrafts()[target].files = Array.isArray(files) ? files.slice(0, MAX_FILES) : [];
            renderFiles();
            options.onDraftStateChange?.(hasUnsavedDraft());
        },
        clearDraft(ch = activeChannel) {
            const target = ch === 'internal' ? 'internal' : 'external';
            getConversationDrafts()[target].text = '';
            getConversationDrafts()[target].files = [];
            if (target === 'external') persistExternalTextOnly();
            syncUiToChannel();
            options.onDraftStateChange?.(hasUnsavedDraft());
        },
        hasUnsavedDraft,
        showStatus(message, { showRetry = false } = {}) {
            statusText.textContent = String(message ?? '');
            retryBtn.hidden = !showRetry;
        },
        submit,
        setConversation(next = {}) {
            if (next.role !== undefined) role = next.role;
            if (next.userId !== undefined) userId = next.userId;
            if (next.conversationId !== undefined) conversationId = next.conversationId;
            if (next.partnerName !== undefined) partnerName = next.partnerName;
            if (next.sendUrl !== undefined) sendUrl = next.sendUrl;
            if (next.canMessage !== undefined) canMessage = Boolean(next.canMessage);
            if (next.canNoteInternal !== undefined) canNoteInternal = role === 'purchasing' && Boolean(next.canNoteInternal);
            if (next.sendQueue !== undefined) sendQueue = next.sendQueue;
            // Always reset to external channel when opening another conversation.
            activeChannel = 'external';
            pendingRetryUuid = null;
            retryBtn.hidden = true;
            statusText.textContent = '';
            rebuildChannelHeader();
        },
        destroy() {
            destroyed = true;
            unregisterDirty?.();
            textarea.removeEventListener('input', onInput);
            textarea.removeEventListener('compositionend', onCompositionEnd);
            textarea.removeEventListener('keydown', onKeydown);
            fileInput.removeEventListener('change', onFileChange);
            form.removeEventListener('submit', onFormSubmit);
            retryBtn.removeEventListener('click', onRetryClick);
            mountedComposers.delete(rootEl);
        },
    });

    mountedComposers.set(rootEl, controller);
    return controller;
}

export function unmountNegotiationComposer(rootEl) {
    const ctrl = mountedComposers.get(rootEl);
    if (!ctrl) return false;
    ctrl.destroy();
    return true;
}

export function getNegotiationComposer(rootEl) {
    return mountedComposers.get(rootEl) ?? null;
}

if (typeof window !== 'undefined') {
    window.AdasiNegotiationComposer = Object.freeze({
        mount: mountNegotiationComposer,
        unmount: unmountNegotiationComposer,
        getController: getNegotiationComposer,
    });
}
