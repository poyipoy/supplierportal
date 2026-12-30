import { createDrafts } from './drafts.js';
import { byId, escapeHtml } from './html.js';
import { conversationUrl, csrfToken, readChatMutation } from './requests.js';

/** The message form: text, attachments, reply templates, drafts and sends that failed. */
export function createComposer({ config, chat, list, messages }) {
    const { copy, icons, urls } = config;
    const { getDraft, saveDraft, clearDraft } = createDrafts(config.myId);
    const formEl = byId('chatDrawerForm');
    const inputEl = byId('chatDrawerInput');
    const attachmentInput = byId('chatDrawerAttachments');
    const attachmentListEl = byId('chatDrawerAttachmentList');
    const templatesEl = byId('chatDrawerTemplates');
    const templateMenuEl = byId('chatDrawerTemplateMenu');
    const sendButton = byId('chatDrawerSend');
    const sendStatus = byId('chatDrawerSendStatus');
    const sendRetry = byId('chatDrawerSendRetry');
    const sendButtonHtml = sendButton.innerHTML;
    // Reason and files per conversation, kept until the message is sent again.
    const failedSends = new Map();
    let isSending = false;

    function renderAttachmentList() {
        const files = [...attachmentInput.files];
        attachmentListEl.classList.toggle('tw:hidden', files.length === 0);
        attachmentListEl.innerHTML = files.map((file) => `
            <span class="ui-status-chip ui-status-chip--neutral tw:me-1 tw:mb-1">
                ${icons.attachment}${escapeHtml(file.name)}
            </span>
        `).join('');
    }

    function clearAttachments() {
        attachmentInput.value = '';
        renderAttachmentList();
    }

    function restoreFailedAttachments() {
        const failure = failedSends.get(chat.id);
        if (!failure?.files.length) return;
        const transfer = new DataTransfer();
        failure.files.forEach((file) => transfer.items.add(file));
        attachmentInput.files = transfer.files;
        renderAttachmentList();
    }

    function renderSendFailure() {
        const failure = failedSends.get(chat.id);
        sendStatus.textContent = failure ? [copy.not_sent, failure.reason].filter(Boolean).join('. ') : '';
        sendRetry.hidden = !failure;
        sendRetry.disabled = isSending;
    }

    function setSending(sending) {
        isSending = sending;
        sendButton.disabled = sending;
        inputEl.readOnly = sending;
        attachmentInput.disabled = sending;
        if (sending) {
            sendButton.setAttribute('aria-busy', 'true');
            sendButton.innerHTML = `<span class="ui-spinner" aria-hidden="true"></span><span class="tw:sr-only">${escapeHtml(copy.sending)}</span>`;
        } else {
            sendButton.removeAttribute('aria-busy');
            sendButton.innerHTML = sendButtonHtml;
        }
        renderSendFailure();
    }

    function renderTemplates(templates) {
        templatesEl.classList.toggle('tw:hidden', !templates?.length);
        templateMenuEl.innerHTML = (templates || []).map((template) => `
            <button type="button" class="dropdown-item tw:rounded-ui-sm tw:text-ui-xs tw:whitespace-normal" data-chat-template="${escapeHtml(template)}">
                ${escapeHtml(template)}
            </button>
        `).join('');
    }

    /** Shows what is unsent in the open conversation: its draft, files and failure. Empty when none is open. */
    function restore() {
        inputEl.value = getDraft(chat.id);
        clearAttachments();
        restoreFailedAttachments();
        renderSendFailure();
    }

    formEl.addEventListener('submit', (event) => {
        event.preventDefault();
        const conversationId = chat.id;
        if (config.negotiationWorkspace || !conversationId || isSending) return;

        const draft = inputEl.value;
        const body = draft.trim();
        const files = [...attachmentInput.files];
        if (!body && files.length === 0) return;

        saveDraft(conversationId, draft);
        failedSends.delete(conversationId);
        setSending(true);
        const payload = new FormData();
        payload.append('body', body);
        files.forEach((file) => payload.append('attachments[]', file));

        fetch(conversationUrl(urls.store, conversationId), {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken() },
            body: payload,
        })
            .then((response) => readChatMutation(response, ''))
            .then((data) => {
                if (getDraft(conversationId) === draft) clearDraft(conversationId);
                if (chat.id !== conversationId) return;

                inputEl.value = '';
                clearAttachments();
                messages.append(data.message);
                messages.scrollToBottom();
                list.load();
            })
            .catch((error) => {
                // A TypeError is a request that never got through; its text means nothing to the user.
                failedSends.set(conversationId, { reason: error instanceof TypeError ? '' : error.message, files });
                if (chat.id === conversationId && attachmentInput.files.length === 0) restoreFailedAttachments();
            })
            .finally(() => {
                setSending(false);
                if (chat.id === conversationId
                    && !window.AdasiSessionSync?.isSessionExpired?.()
                    && document.activeElement === document.body) {
                    inputEl.focus();
                }
            });
    });
    sendRetry.addEventListener('click', () => formEl.requestSubmit());

    inputEl.addEventListener('input', () => saveDraft(chat.id, inputEl.value));
    inputEl.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || event.shiftKey) return;
        if (event.isComposing || event.keyCode === 229) return;
        event.preventDefault();
        formEl.requestSubmit();
    });

    attachmentInput.addEventListener('change', () => {
        const failure = failedSends.get(chat.id);
        if (failure) failure.files = [...attachmentInput.files];
        renderAttachmentList();
    });

    templateMenuEl.addEventListener('click', (event) => {
        const button = event.target.closest('[data-chat-template]');
        if (!button || isSending) return;
        const template = button.dataset.chatTemplate;
        inputEl.value = inputEl.value ? `${inputEl.value.trim()}\n${template}` : template;
        saveDraft(chat.id, inputEl.value);
        inputEl.focus();
    });

    return {
        focus: () => inputEl.focus(),
        renderTemplates,
        restore,
        save: () => saveDraft(chat.id, inputEl.value),
        setVisible: (visible) => { formEl.hidden = !visible; },
    };
}
