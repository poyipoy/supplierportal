import { avatarHtml, byId, chipClass, escapeHtml, loadFailureHtml, renderInlineLoading } from './html.js';

const SEARCH_DELAY = 300;

/** Conversations of the signed-in user, with the search field above them. */
export function createConversationList({ config, onOpen }) {
    const { copy, icons, urls } = config;
    const listEl = byId('chatDrawerList');
    const searchEl = byId('chatDrawerSearch');
    let searchTimer = null;

    function latestTimeHtml(conversation) {
        if (!conversation.latest_time_display) {
            return conversation.latest_time
                ? `<div class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-1 ui-tabular-nums">${escapeHtml(conversation.latest_time)}</div>`
                : '';
        }
        return `<div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-1.5 tw:text-ui-xs tw:text-on-surface-variant tw:mt-1 ui-tabular-nums">
            <time datetime="${escapeHtml(conversation.latest_at || '')}">${escapeHtml(conversation.latest_time_display)}</time>
            ${conversation.latest_time_relative ? `<span aria-hidden="true"> &middot; </span><span>${escapeHtml(conversation.latest_time_relative)}</span>` : ''}
        </div>`;
    }

    function conversationHtml(conversation) {
        const muted = conversation.muted
            ? `<span class="tw:inline-flex tw:items-center tw:text-on-surface-variant" title="${escapeHtml(window.AdasiI18n.t('js.chat.muted_help'))}">${icons.muted}</span>`
            : '';
        const unread = conversation.unread_count > 0
            ? `<span class="tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:bg-error tw:px-1.5 tw:text-ui-xs tw:font-semibold tw:text-error-foreground">${escapeHtml(conversation.unread_count)}</span>`
            : '';
        const sla = conversation.sla
            ? `<span class="${chipClass(conversation.sla.class)}">${escapeHtml(conversation.sla.label || '')}</span>`
            : '';

        return `
            <button type="button" class="chat-thread-button" data-chat-conversation-id="${escapeHtml(conversation.id)}">
                <div class="tw:flex tw:items-start tw:gap-2.5">
                    ${avatarHtml(conversation.partner_name, conversation.partner_avatar_url, 'tw:h-8 tw:w-8 tw:text-ui-xs tw:mt-0.5')}
                    <div class="tw:min-w-0 tw:flex-1">
                        <div class="tw:flex tw:justify-between tw:gap-2 tw:mb-1">
                            <div class="tw:font-semibold tw:truncate tw:flex tw:items-center tw:gap-1.5">
                                <span>${escapeHtml(conversation.partner_name)}</span>
                                ${muted}
                            </div>
                            ${unread}
                        </div>
                        <div class="tw:flex tw:items-center tw:gap-2 tw:mb-1">
                            <span class="${chipClass(conversation.context_type === 'PR' ? 'primary' : 'success')}">${escapeHtml(conversation.context_type)}</span>
                            <small class="tw:text-on-surface-variant tw:truncate">${escapeHtml(conversation.context_label)}</small>
                        </div>
                        <div class="tw:flex tw:flex-wrap tw:gap-1 tw:mb-1">
                            <span class="${chipClass(conversation.status_badge_class)}">${escapeHtml(conversation.status_label || copy.active)}</span>
                            ${sla}
                        </div>
                        <div class="tw:text-ui-xs tw:text-on-surface-variant tw:truncate">${escapeHtml(conversation.latest_preview)}</div>
                        ${latestTimeHtml(conversation)}
                    </div>
                </div>
            </button>
        `;
    }

    function render(conversations) {
        const keyword = searchEl.value.trim().toLowerCase();
        const matches = conversations.filter((conversation) => [
            conversation.partner_name,
            conversation.context_label,
            conversation.latest_preview,
        ].join(' ').toLowerCase().includes(keyword));

        listEl.innerHTML = matches.map(conversationHtml).join('') || `
            <div class="tw:text-center tw:text-on-surface-variant tw:py-12 tw:px-4">
                ${icons.empty_list}
                <div class="tw:font-semibold tw:mt-2">${escapeHtml(copy.empty_chats)}</div>
                <div class="tw:text-ui-xs">${escapeHtml(copy.empty)}</div>
            </div>
        `;
    }

    function load() {
        renderInlineLoading(listEl, copy.loading);

        const query = searchEl.value.trim();
        const url = new URL(urls.index, window.location.origin);
        if (query) url.searchParams.set('q', query);
        fetch(url.toString(), { headers: { Accept: 'application/json' } })
            .then((response) => {
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                return response.json();
            })
            .then((data) => render(data.conversations || []))
            .catch(() => { listEl.innerHTML = loadFailureHtml(copy.failed_list, icons.failed); });
    }

    searchEl.addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(load, SEARCH_DELAY);
    });
    listEl.addEventListener('click', (event) => {
        const button = event.target.closest('[data-chat-conversation-id]');
        if (button) onOpen(button.dataset.chatConversationId);
    });

    return { load };
}
