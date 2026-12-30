import { generateUuidV4 } from './send-queue.js';
import {
    createLucideIcon,
    el,
    extractErrorMessage,
    formatBytes,
    notifySessionExpired,
    readCsrfToken,
} from './format.js';

const DRAFT_STORAGE_PREFIX = 'adasi_chat_draft_text_';
const MAX_FILES = 5;
const MAX_FILE_BYTES = 10 * 1024 * 1024;
const TEXTAREA_MAX_HEIGHT_PX = 144;
const MULTILINE_SCROLL_THRESHOLD_PX = 48;
const mountedComposers = new WeakMap();
let composerUid = 0;

const DEFAULT_COMPOSER_LABELS = Object.freeze({
    channelLegend: 'Message visibility channel',
    toPartner: 'To :name',
    internalOption: 'Internal note',
    internalShort: 'Internal',
    internalBanner: 'Only ADASI team can read this',
    internalToggleHint: 'Switch to internal note (only ADASI team can read)',
    internalToggleActiveHint: 'Internal note active (click to message :name)',
    sendExternal: 'Send to :name',
    saveInternal: 'Save internal note',
    messageLabel: 'Message',
    placeholderExternal: 'Write a message (Enter to send, Shift+Enter for new line)...',
    placeholderExternalPartner: 'Message :name...',
    placeholderInternal: 'Write an internal note for ADASI Purchasing only...',
    attachFiles: 'Attach files',
    attachShort: 'Attach',
    filesAttached: ':count files attached',
    shortcutHint: 'Enter to send · Shift+Enter new line',
    submitTooltip: ':action · :shortcut',
    removeFile: 'Remove :name',
    sending: 'Sending...',
    notSent: 'Not sent',
    sendAgain: 'Send again',
    fileTooLarge: ':name exceeds the 10 MB limit.',
    tooManyFiles: 'Maximum 5 attachments per message.',
    readOnly: 'You can only read this conversation.',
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

function supportsFieldSizingContent() {
    try {
        return typeof CSS !== 'undefined'
            && typeof CSS.supports === 'function'
            && CSS.supports('field-sizing', 'content');
    } catch {
        return false;
    }
}

/**
 * Reusable adaptive-pill dual-channel negotiation message composer scoped strictly per root element.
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
    const nativeFieldSizing = supportsFieldSizingContent();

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

    // Top meta strip: only visible when Internal Note banner, send status, or Retry is active.
    const topStrip = el(doc, 'div', 'neg-composer__top-strip');
    const bannerHost = el(doc, 'div', 'neg-composer__banner-host');
    const statusRow = el(doc, 'div', 'neg-composer__status-row');
    const statusText = el(doc, 'p', 'neg-composer__status');
    statusText.setAttribute('data-neg-composer-status', '');
    statusText.setAttribute('data-status-tone', 'neutral');
    statusText.setAttribute('role', 'status');
    statusText.setAttribute('aria-live', 'polite');
    const retryBtn = el(doc, 'button', 'ui-button ui-button--outline ui-button--sm ui-focus-ring', labels.sendAgain);
    retryBtn.setAttribute('type', 'button');
    retryBtn.setAttribute('data-neg-composer-retry', '');
    retryBtn.hidden = true;
    statusRow.append(statusText, retryBtn);
    topStrip.append(bannerHost, statusRow);

    // Adaptive pill capsule container (full pill on 1 line, 20px radius when multiline or files attached).
    const shell = el(doc, 'div', 'neg-composer__shell');

    const filesList = el(doc, 'div', 'neg-composer__files');
    filesList.setAttribute('data-neg-composer-files', '');
    filesList.hidden = true;

    const progress = el(doc, 'progress', 'ui-progress neg-ws__progress neg-composer__progress');
    progress.setAttribute('data-neg-composer-progress', '');
    progress.hidden = true;

    const row = el(doc, 'div', 'neg-composer__row');

    // Left paperclip trigger with attachment count badge.
    const fileInputId = `neg-composer-file-${uid}`;
    const fileLabel = el(doc, 'label', 'neg-composer__file-trigger ui-focus-ring');
    fileLabel.setAttribute('for', fileInputId);
    fileLabel.setAttribute('data-file-trigger', '');
    fileLabel.setAttribute('data-ui-tooltip', labels.attachFiles);
    fileLabel.setAttribute('aria-label', labels.attachFiles);
    const clipIcon = createLucideIcon(doc, 'paperclip', 18);
    if (clipIcon) fileLabel.append(clipIcon);
    const fileCountBadge = el(doc, 'span', 'neg-composer__file-badge ui-tabular-nums');
    fileCountBadge.setAttribute('data-neg-composer-file-count', '');
    fileCountBadge.setAttribute('aria-hidden', 'true');
    fileCountBadge.hidden = true;
    fileLabel.append(fileCountBadge);

    const fileInput = el(doc, 'input', 'tw:sr-only');
    fileInput.setAttribute('type', 'file');
    fileInput.setAttribute('id', fileInputId);
    fileInput.setAttribute('multiple', '');
    fileInput.setAttribute('accept', '.jpg,.jpeg,.png,.pdf,.xlsx,.xls,.doc,.docx');
    fileInput.setAttribute('data-neg-composer-file-input', '');

    // Center auto-grow textarea.
    const textareaId = `neg-composer-body-${uid}`;
    const bodyLabel = el(doc, 'label', 'tw:sr-only', labels.messageLabel);
    bodyLabel.setAttribute('for', textareaId);

    const textarea = el(doc, 'textarea', 'neg-composer__textarea');
    textarea.setAttribute('id', textareaId);
    textarea.setAttribute('name', 'body');
    textarea.setAttribute('rows', '1');
    textarea.setAttribute('data-neg-composer-input', '');

    // Right actions cluster: optional buyer-only inline Internal note toggle + circular Send/Save button.
    const actionsCluster = el(doc, 'div', 'neg-composer__actions');
    const channelHost = el(doc, 'div', 'neg-composer__channel-host');

    const submitBtn = el(doc, 'button', 'neg-composer__submit ui-focus-ring');
    submitBtn.setAttribute('type', 'submit');
    submitBtn.setAttribute('data-neg-composer-submit', '');
    const submitIconSlot = el(doc, 'span', 'neg-composer__submit-icon');
    submitIconSlot.setAttribute('aria-hidden', 'true');
    const submitLabelEl = el(doc, 'span', 'tw:sr-only neg-composer__submit-label', '');
    submitBtn.append(submitIconSlot, submitLabelEl);

    actionsCluster.append(channelHost, submitBtn);
    row.append(fileLabel, fileInput, bodyLabel, textarea, actionsCluster);
    shell.append(filesList, progress, row);
    form.append(topStrip, shell);
    rootEl.append(form);

    // Buyer-only inline channel toggle button & warning banner (never created for supplier).
    let channelToggleBtn = null;
    let internalBanner = null;

    const buildChannelMarkup = () => {
        channelToggleBtn = null;
        internalBanner = null;

        if (role !== 'purchasing' || !canNoteInternal) return;

        channelToggleBtn = el(doc, 'button', 'neg-channel-toggle ui-focus-ring');
        channelToggleBtn.setAttribute('type', 'button');
        channelToggleBtn.setAttribute('data-negotiation-channel-switch', '');
        channelToggleBtn.setAttribute('data-channel-option', 'internal');
        channelToggleBtn.setAttribute('aria-pressed', activeChannel === 'internal' ? 'true' : 'false');
        const toggleIcon = createLucideIcon(doc, 'lock', 14);
        if (toggleIcon) channelToggleBtn.append(toggleIcon);
        channelToggleBtn.append(
            el(doc, 'span', 'neg-channel-toggle__label-full', labels.internalOption),
            el(doc, 'span', 'neg-channel-toggle__label-short', labels.internalShort),
        );
        channelToggleBtn.addEventListener('click', () => {
            if (isSending || !canMessage || !sendUrl) return;
            setChannel(activeChannel === 'internal' ? 'external' : 'internal');
        });

        internalBanner = el(doc, 'p', 'neg-composer__internal-banner');
        const bannerLock = createLucideIcon(doc, 'lock', 12);
        if (bannerLock) internalBanner.append(bannerLock);
        internalBanner.append(el(doc, 'span', '', labels.internalBanner));
        internalBanner.setAttribute('data-neg-internal-banner', '');
        internalBanner.setAttribute('role', 'status');
        internalBanner.hidden = activeChannel !== 'internal';
    };

    const hasSubmittableContent = () => {
        const draft = getConversationDrafts()[activeChannel];
        return textarea.value.trim() !== '' || draft.files.length > 0;
    };

    const syncReadyState = () => {
        const baseDisabled = !canMessage || !sendUrl || isSending;
        const ready = !baseDisabled && hasSubmittableContent();
        submitBtn.disabled = !ready;
        form.classList.toggle('neg-composer--ready', ready);
        form.classList.toggle('neg-composer--disabled', !canMessage || !sendUrl);
    };

    const syncTextareaSizingAndShape = () => {
        const hasValue = textarea.value !== '';
        if (!nativeFieldSizing && textarea.style) {
            textarea.style.height = 'auto';
            if (hasValue && typeof textarea.scrollHeight === 'number' && textarea.scrollHeight > 0) {
                textarea.style.height = `${Math.min(textarea.scrollHeight, TEXTAREA_MAX_HEIGHT_PX)}px`;
            }
        }
        const filesCount = getConversationDrafts()[activeChannel].files.length;
        const rectHeight = hasValue && typeof textarea.getBoundingClientRect === 'function'
            ? textarea.getBoundingClientRect().height
            : 0;
        const isMultiline = hasValue && (
            textarea.value.includes('\n')
            || (typeof textarea.scrollHeight === 'number' && textarea.scrollHeight > MULTILINE_SCROLL_THRESHOLD_PX)
            || rectHeight > MULTILINE_SCROLL_THRESHOLD_PX
        );
        shell.classList.toggle('neg-composer__shell--expanded', filesCount > 0 || isMultiline);
    };

    const syncFileBadge = () => {
        const count = getConversationDrafts()[activeChannel].files.length;
        fileCountBadge.textContent = count > 0 ? String(count) : '';
        fileCountBadge.hidden = count === 0;
        const labelText = count > 0
            ? `${labels.attachFiles} (${interpolate(labels.filesAttached, { count })})`
            : labels.attachFiles;
        fileLabel.setAttribute('aria-label', labelText);
        fileLabel.setAttribute('data-ui-tooltip', labelText);
    };

    const setStatus = (message = '', { tone = 'neutral', showRetry = false } = {}) => {
        const text = String(message ?? '');
        statusText.dataset.statusTone = text ? tone : 'neutral';
        statusText.textContent = text;
        retryBtn.hidden = !showRetry;
    };

    const renderFiles = () => {
        const files = getConversationDrafts()[activeChannel].files;
        filesList.replaceChildren();
        filesList.hidden = files.length === 0;
        for (let i = 0; i < files.length; i += 1) {
            const file = files[i];
            const chip = el(doc, 'span', 'neg-file-chip');
            const chipClip = createLucideIcon(doc, 'paperclip', 12);
            if (chipClip) chip.append(chipClip);
            chip.append(el(doc, 'span', 'neg-file-chip__name', `${file.name} (${formatBytes(file.size)})`));
            const rm = el(doc, 'button', 'neg-file-chip__remove ui-focus-ring');
            const rmIcon = createLucideIcon(doc, 'x', 12);
            if (rmIcon) rm.append(rmIcon);
            else rm.textContent = '×';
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
        syncFileBadge();
        syncTextareaSizingAndShape();
        syncReadyState();
    };

    const resolvePlaceholder = (isInternal) => {
        if (!canMessage || !sendUrl) return labels.readOnly;
        if (isInternal) return labels.placeholderInternal;
        if (partnerName) return interpolate(labels.placeholderExternalPartner, { name: partnerName });
        return labels.placeholderExternal;
    };

    const syncUiToChannel = () => {
        const isInternal = activeChannel === 'internal' && role === 'purchasing' && canNoteInternal;
        const baseDisabled = !canMessage || !sendUrl || isSending;

        form.classList.toggle('neg-composer--internal', isInternal);
        if (channelToggleBtn) {
            channelToggleBtn.setAttribute('aria-pressed', isInternal ? 'true' : 'false');
            channelToggleBtn.disabled = baseDisabled;
            channelToggleBtn.setAttribute(
                'data-ui-tooltip',
                isInternal
                    ? interpolate(labels.internalToggleActiveHint, { name: partnerName })
                    : labels.internalToggleHint,
            );
        }
        if (internalBanner) internalBanner.hidden = !isInternal;

        const draft = getConversationDrafts()[isInternal ? 'internal' : 'external'];
        textarea.value = draft.text;
        textarea.setAttribute('placeholder', resolvePlaceholder(isInternal));

        const submitText = isInternal ? labels.saveInternal : interpolate(labels.sendExternal, { name: partnerName });
        submitLabelEl.textContent = submitText;
        submitBtn.setAttribute('aria-label', submitText);
        submitBtn.setAttribute('data-ui-tooltip', interpolate(labels.submitTooltip, {
            action: submitText,
            shortcut: labels.shortcutHint,
        }));

        submitIconSlot.replaceChildren();
        if (isSending) {
            const spinner = el(doc, 'span', 'ui-spinner');
            spinner.setAttribute('aria-hidden', 'true');
            submitIconSlot.append(spinner);
            submitBtn.setAttribute('aria-busy', 'true');
        } else {
            const icon = createLucideIcon(doc, isInternal ? 'lock' : 'send', isInternal ? 15 : 16);
            if (icon) submitIconSlot.append(icon);
            submitBtn.removeAttribute('aria-busy');
        }

        textarea.disabled = !canMessage || !sendUrl;
        textarea.readOnly = isSending;
        fileInput.disabled = baseDisabled;
        fileLabel.setAttribute('aria-disabled', baseDisabled ? 'true' : 'false');

        if (!canMessage) {
            setStatus(labels.readOnly, { tone: 'neutral', showRetry: false });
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
            setStatus('', { tone: 'neutral', showRetry: false });
        }
        syncUiToChannel();
        return activeChannel;
    };

    const rebuildChannelHeader = () => {
        channelHost.replaceChildren();
        bannerHost.replaceChildren();
        buildChannelMarkup();
        if (channelToggleBtn) channelHost.append(channelToggleBtn);
        if (internalBanner) bannerHost.append(internalBanner);
        syncUiToChannel();
    };

    const setStatusError = (reason) => {
        setStatus([labels.notSent, reason].filter(Boolean).join('. '), { tone: 'error', showRetry: true });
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
        setStatus(labels.sending, { tone: 'busy', showRetry: false });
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
                    const stillQueued = typeof sendQueue.size === 'function' && sendQueue.size() > 0;
                    setStatus(stillQueued ? labels.notSent : '', { tone: stillQueued ? 'error' : 'neutral', showRetry: false });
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
            setStatus('', { tone: 'neutral', showRetry: false });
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
        syncTextareaSizingAndShape();
        syncReadyState();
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
                setStatus(labels.tooManyFiles, { tone: 'error', showRetry: false });
                break;
            }
            if (Number(file.size) > MAX_FILE_BYTES) {
                setStatus(interpolate(labels.fileTooLarge, { name: file.name }), { tone: 'error', showRetry: false });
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

    let resizeObserver = null;
    if (typeof ResizeObserver === 'function' && typeof textarea.getBoundingClientRect === 'function') {
        try {
            resizeObserver = new ResizeObserver(() => {
                if (!destroyed) syncTextareaSizingAndShape();
            });
            resizeObserver.observe(textarea);
        } catch {
            resizeObserver = null;
        }
    }

    const controller = Object.freeze({
        root: rootEl,
        getChannel: () => activeChannel,
        setChannel,
        getDraft: (ch = activeChannel) => getConversationDrafts()[ch === 'internal' ? 'internal' : 'external'].text,
        setDraft(ch, text) {
            const target = ch === 'internal' && role === 'purchasing' && canNoteInternal ? 'internal' : 'external';
            getConversationDrafts()[target].text = String(text ?? '');
            if (target === 'external') persistExternalTextOnly();
            if (target === activeChannel) {
                textarea.value = getConversationDrafts()[target].text;
                syncTextareaSizingAndShape();
                syncReadyState();
            }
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
        showStatus(message, { showRetry = false, tone = null } = {}) {
            const text = String(message ?? '');
            const resolvedTone = tone || (text ? 'error' : 'neutral');
            setStatus(text, { tone: resolvedTone, showRetry });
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
            setStatus('', { tone: 'neutral', showRetry: false });
            rebuildChannelHeader();
        },
        destroy() {
            destroyed = true;
            resizeObserver?.disconnect?.();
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
