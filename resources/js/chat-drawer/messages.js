import { avatarHtml, byId, escapeHtml, loadFailureHtml, renderInlineLoading } from './html.js';
import { conversationUrl } from './requests.js';
import { extractShortChatTime, formatChatFallback } from './timestamps.js';

const POLL_INTERVAL = 8000;
const NEAR_BOTTOM = 72;

/** Fills in the date, time and sender labels a message arrived without. */
export function normalizeMessage(message, config) {
    const hasBusinessDate = /^\d{4}-\d{2}-\d{2}$/.test(message.business_date || '');
    const hasDateLabel = Boolean(message.business_date_label);
    const hasTime = Boolean(message.time);
    let fallback = null;
    if (!hasBusinessDate || !hasDateLabel || !hasTime) {
        const createdAt = message.created_at ? new Date(message.created_at) : new Date();
        fallback = formatChatFallback(Number.isNaN(createdAt.getTime()) ? new Date() : createdAt, config);
    }

    const resolvedTime = hasTime ? message.time : fallback.time;
    const isMe = Boolean(message.is_me);
    const type = message.type || 'text';
    const senderName = message.sender_name || (message.sender ? message.sender.name : config.copy.user);

    return {
        id: Number(message.id),
        senderKey: message.sender_key || (type === 'system' ? 'system' : `${isMe ? '1' : '0'}:${senderName}`),
        senderName,
        senderAvatarUrl: message.sender?.avatar_url || message.sender_avatar_url || null,
        type,
        body: message.body || '',
        isMe,
        createdAtIso: message.created_at || '',
        businessDate: hasBusinessDate ? message.business_date : fallback.dateKey,
        businessDateLabel: hasDateLabel ? message.business_date_label : fallback.dateLabel,
        time: resolvedTime,
        timeShort: extractShortChatTime(resolvedTime, message.time_short),
    };
}

const readTitle = (receipt) => window.AdasiI18n.t(
    receipt.read_at_display ? 'js.chat.read_at' : 'js.chat.read',
    { time: receipt.read_at_display || '' },
);

export function readReceiptHtml(message, icon) {
    const messageId = Number(message.id);
    if (!message.is_me || !Number.isSafeInteger(messageId)) return '';

    const title = message.is_read ? readTitle(message) : window.AdasiI18n.t('js.chat.sent_unread');
    return `<span class="chat-read-receipt ${message.is_read ? 'is-read' : ''}" data-read-receipt-id="${messageId}" title="${escapeHtml(title)}">
        ${icon}
    </span>`;
}

/** Messages of the open conversation: rendering, older pages and polling. */
export function createMessageList({ config, chat, panel }) {
    const { copy, icons, urls } = config;
    const messagesEl = byId('chatDrawerMessages');
    let lastMessageId = 0;
    let oldestMessageId = 0;
    let pollTimer = null;

    const isRendered = (id) => messagesEl.querySelector(`[data-message-id="${id}"]`) !== null;
    const removeEmptyState = () => byId('chatDrawerEmpty')?.remove();
    const scrollToBottom = () => { messagesEl.scrollTop = messagesEl.scrollHeight; };

    function ensureDateGroup(dateKey, dateLabel) {
        const existingGroups = [...messagesEl.querySelectorAll('.chat-date-group[data-chat-date]')];
        const match = existingGroups.find((node) => node.dataset.chatDate === dateKey);
        if (match) return match;

        const group = document.createElement('div');
        group.className = 'chat-date-group';
        group.dataset.chatDate = dateKey;
        group.setAttribute('role', 'group');
        group.setAttribute('aria-label', dateLabel);

        const divider = document.createElement('div');
        divider.className = 'chat-date-divider';
        const labelEl = document.createElement('time');
        labelEl.setAttribute('datetime', dateKey);
        labelEl.textContent = dateLabel;
        divider.append(labelEl);

        const list = document.createElement('div');
        list.className = 'chat-date-group__messages';
        group.append(divider, list);

        const nextGroup = existingGroups.find((node) => node.dataset.chatDate > dateKey);
        messagesEl.insertBefore(group, nextGroup || null);
        return group;
    }

    function attachmentsHtml(attachments) {
        if (!attachments?.length) return '';

        return `<div class="chat-attachment-stack tw:mt-2">
            ${attachments.map((attachment) => `
                <a href="${escapeHtml(attachment.url)}" data-pdf-preview class="chat-attachment-link">
                    ${icons.attachment}
                    <span class="tw:truncate">${escapeHtml(attachment.name)}</span>
                </a>
            `).join('')}
        </div>`;
    }

    function messageHtml(message, normalized) {
        const { isMe, senderName, senderKey, time, timeShort } = normalized;
        const visibility = message.visibility === 'internal' ? 'internal' : 'external';
        const isInternal = visibility === 'internal';
        const isSystem = normalized.type === 'system';
        const fullTimeAttr = time
            ? ` data-ui-tooltip="${escapeHtml(time)}" aria-label="${escapeHtml(time)}"`
            : '';

        if (isSystem) {
            return `
                <div class="chat-message-row chat-message-row--system" data-message-id="${normalized.id}" data-sender-key="system" data-side="system" data-visibility="${visibility}" data-msg-type="system">
                    <div class="chat-system-pill">
                        <span class="tw:sr-only">${escapeHtml(senderName)}</span>
                        ${normalized.body ? `<div class="chat-message-text">${escapeHtml(normalized.body)}</div>` : ''}
                        ${attachmentsHtml(message.attachments)}
                        ${time ? `<time class="chat-message-meta__time ui-tabular-nums" datetime="${escapeHtml(normalized.createdAtIso)}"${fullTimeAttr}>${escapeHtml(timeShort)}</time>` : ''}
                    </div>
                </div>
            `;
        }

        const side = isMe ? 'is-me' : 'is-partner';
        const sideKey = isMe ? 'own' : 'other';
        const avatarCol = !isMe
            ? `<div class="chat-message-avatar-col" aria-hidden="true"><span class="chat-message-avatar-visual">${avatarHtml(senderName, normalized.senderAvatarUrl, 'tw:h-6 tw:w-6 tw:text-ui-xs chat-message-avatar')}</span></div>`
            : '';
        const srSender = isMe && copy.you
            ? `<span class="tw:sr-only">${escapeHtml(senderName)} (${escapeHtml(copy.you)})</span>`
            : `<span class="tw:sr-only">${escapeHtml(senderName)}</span>`;
        const internalBadge = isInternal
            ? `<span class="chat-message-internal-badge">${icons.lock || ''}<span>${escapeHtml(copy.internal_note)}</span></span>`
            : '';
        const headerHtml = isMe
            ? (isInternal ? `<div class="chat-message-head chat-message-header-visible">${internalBadge}</div>` : '')
            : `<div class="chat-message-head chat-message-header-visible"><span class="chat-message-meta__sender">${escapeHtml(senderName)}</span>${internalBadge}</div>`;
        const receipt = isMe && !isInternal ? readReceiptHtml(message, icons.read) : '';

        return `
            <div class="chat-message-row ${side}${isInternal ? ' chat-message-row--internal' : ''}" data-message-id="${normalized.id}" data-sender-key="${escapeHtml(senderKey)}" data-side="${sideKey}" data-visibility="${visibility}" data-msg-type="${escapeHtml(normalized.type)}">
                ${avatarCol}
                <div class="chat-message-bubble ${side}${isInternal ? ' chat-message-bubble--internal' : ''}">
                    ${srSender}
                    ${headerHtml}
                    ${normalized.body ? `<div class="chat-message-text">${escapeHtml(normalized.body)}</div>` : ''}
                    ${attachmentsHtml(message.attachments)}
                    <div class="chat-message-footer">
                        <time class="chat-message-meta__time ui-tabular-nums" datetime="${escapeHtml(normalized.createdAtIso)}"${fullTimeAttr}>${escapeHtml(timeShort)}</time>
                        ${receipt}
                    </div>
                </div>
            </div>
        `;
    }

    function syncDrawerDayGrouping(list) {
        let prevSignature = null;
        for (const row of list.children) {
            if (!row.classList?.contains('chat-message-row')) continue;
            const side = row.dataset.side || '';
            const visibility = row.dataset.visibility || 'external';
            const msgType = row.dataset.msgType || 'text';
            const senderKey = row.dataset.senderKey || '';
            const isSystem = side === 'system' || msgType === 'system';
            const signature = isSystem ? null : `${senderKey}|${side}|${visibility}`;
            const isGrouped = signature !== null && signature === prevSignature;
            prevSignature = signature;
            row.classList.toggle('chat-message-row--grouped', isGrouped);
            const avatarVisual = row.querySelector?.('.chat-message-avatar-visual');
            if (avatarVisual) avatarVisual.hidden = isGrouped;
            const headerVisible = row.querySelector?.('.chat-message-header-visible');
            if (headerVisible) headerVisible.hidden = isGrouped && visibility !== 'internal';
        }
    }

    /** Adds a message in id order within its day; returns false when it was already there. */
    function append(message) {
        const normalized = normalizeMessage(message, config);
        if (!Number.isSafeInteger(normalized.id) || isRendered(normalized.id)) return false;

        removeEmptyState();
        const list = ensureDateGroup(normalized.businessDate, normalized.businessDateLabel)
            .querySelector('.chat-date-group__messages');
        let nextMessage = null;
        for (let row = list.lastElementChild; Number(row?.dataset.messageId) > normalized.id; row = row.previousElementSibling) {
            nextMessage = row;
        }
        const html = messageHtml(message, normalized);
        if (nextMessage) nextMessage.insertAdjacentHTML('beforebegin', html);
        else list.insertAdjacentHTML('beforeend', html);
        syncDrawerDayGrouping(list);
        return true;
    }

    /** A message from the negotiation sync: scrolls only when the reader is already near the end. */
    function receive(message) {
        removeEmptyState();
        const nearBottom = messagesEl.scrollHeight - messagesEl.scrollTop - messagesEl.clientHeight < NEAR_BOTTOM;
        append(message);
        lastMessageId = Math.max(lastMessageId, message.id);
        if (nearBottom) scrollToBottom();
    }

    function updateReadReceipts(receipts) {
        (receipts || []).forEach((receipt) => {
            const receiptId = Number(receipt?.id);
            if (!Number.isSafeInteger(receiptId)) return;
            const receiptEl = messagesEl.querySelector(`[data-read-receipt-id="${receiptId}"]`);
            if (!receiptEl) return;

            receiptEl.classList.add('is-read');
            receiptEl.setAttribute('title', readTitle(receipt));
        });
    }

    function show({ messages, has_more_messages: hasMore }) {
        messagesEl.replaceChildren();
        lastMessageId = 0;

        if (!messages?.length) {
            messagesEl.innerHTML = `
                <div class="tw:text-center tw:text-on-surface-variant tw:py-12" id="chatDrawerEmpty">
                    ${icons.empty_messages}
                    <div class="tw:font-semibold tw:mt-2">${escapeHtml(copy.empty_messages)}</div>
                    <div class="tw:text-ui-xs">${escapeHtml(copy.start)}</div>
                </div>
            `;
            return;
        }

        messages.forEach((message) => append(message));
        lastMessageId = messages.at(-1).id;
        oldestMessageId = messages[0].id;
        if (hasMore) {
            messagesEl.insertAdjacentHTML('afterbegin', `
                <div class="tw:flex tw:justify-center tw:py-2" data-chat-older>
                    <button type="button" class="ui-button ui-button--outline ui-motion ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:items-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-2.5 tw:py-1 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-container" data-chat-load-older>
                        ${escapeHtml(copy.load_older)}
                    </button>
                </div>
            `);
        }
        scrollToBottom();
    }

    /** The page before the oldest message, inserted without moving what is on screen. */
    function loadOlder(button) {
        const conversationId = chat.id;
        button.disabled = true;
        fetch(`${conversationUrl(urls.older, conversationId)}?before=${oldestMessageId}`, {
            headers: { Accept: 'application/json' },
        })
            .then((response) => {
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                return response.json();
            })
            .then(({ messages, has_more: hasMore }) => {
                if (chat.id !== conversationId) return;
                const previousHeight = messagesEl.scrollHeight;
                messages.forEach((message) => append(message));
                if (messages.length) oldestMessageId = messages[0].id;
                messagesEl.scrollTop += messagesEl.scrollHeight - previousHeight;
                if (hasMore) button.disabled = false;
                else button.closest('[data-chat-older]').remove();
            })
            .catch(() => {
                button.disabled = false;
                button.title = copy.load_older_error;
            });
    }

    function poll() {
        if (!chat.id || !panel.isOpen() || document.hidden || window.AdasiSessionSync?.isSessionExpired?.()) return;
        const conversationId = chat.id;
        fetch(`${conversationUrl(urls.latest, conversationId)}?after=${lastMessageId}`, {
            headers: { Accept: 'application/json' },
        })
            .then((response) => {
                if (response.status === 401 || response.status === 419) {
                    window.AdasiSessionSync?.handlePollResponse?.(response);
                    return null;
                }
                return response.ok ? response.json() : null;
            })
            .then((data) => {
                if (!data || chat.id !== conversationId) return;
                updateReadReceipts(data.read_receipts);
                if (!data.messages?.length) return;

                data.messages.forEach((message) => {
                    append(message);
                    lastMessageId = Math.max(lastMessageId, message.id);
                });
                scrollToBottom();
                window.updateBadges?.();
            })
            .catch(() => { /* The next poll retries from the same cursor. */ });
    }

    function stopPolling() {
        clearInterval(pollTimer);
    }

    function startPolling() {
        stopPolling();
        pollTimer = setInterval(poll, POLL_INTERVAL);
    }

    messagesEl.addEventListener('click', (event) => {
        const button = event.target.closest('[data-chat-load-older]');
        if (button && !button.disabled) loadOlder(button);
    });

    return {
        append,
        lastId: () => lastMessageId,
        receive,
        scrollToBottom,
        show,
        showFailure: () => { messagesEl.innerHTML = loadFailureHtml(copy.failed_details, icons.failed); },
        showLoading: () => renderInlineLoading(messagesEl, copy.messages_loading),
        startPolling,
        stopPolling,
        updateReadReceipts,
    };
}
