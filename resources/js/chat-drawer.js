/**
 * Content of the chat panel (partials/chat-drawer): conversation list, messages and composer.
 * chat-drawer-launcher.js loads it on first use and passes the JSON config the partial renders.
 */
import { createComposer } from './chat-drawer/composer.js';
import { createContextPanel } from './chat-drawer/context.js';
import { createConversationList } from './chat-drawer/conversation-list.js';
import { avatarHtml, byId } from './chat-drawer/html.js';
import { createMessageList } from './chat-drawer/messages.js';
import { createMuteToggle } from './chat-drawer/mute.js';
import { createNegotiationComposer } from './chat-drawer/negotiation-composer.js';
import { createQuickActions } from './chat-drawer/quick-actions.js';
import { conversationUrl } from './chat-drawer/requests.js';

export function createChatDrawer({ config, panel }) {
    const { copy, urls } = config;
    const backButton = byId('chatDrawerBack');
    const avatarEl = byId('chatDrawerAvatar');
    const titleEl = byId('chatDrawerTitle');
    const subtitleEl = byId('chatDrawerSubtitle');
    const listPane = byId('chatDrawerListPane');
    const conversationPane = byId('chatDrawerConversationPane');

    // The open conversation. Answers that arrive for another one are ignored.
    const chat = { id: null };
    const list = createConversationList({ config, onOpen: openConversation });
    const messages = createMessageList({ config, chat, panel });
    const composer = createComposer({ config, chat, list, messages });
    const context = createContextPanel(config);
    const quickActions = createQuickActions({ config, chat, context, list, messages });
    const mute = createMuteToggle({ config, chat });
    const negotiation = createNegotiationComposer({ config, chat, messages });

    function switchTo(conversationId) {
        composer.save();
        chat.id = conversationId;
        composer.restore();
    }

    function leaveConversation() {
        negotiation.pause();
        messages.stopPolling();
        switchTo(null);
    }

    function clearConversationDetails() {
        avatarEl.classList.add('tw:hidden');
        avatarEl.replaceChildren();
        titleEl.textContent = copy.title;
        mute.hide();
        context.hide();
        quickActions.hide();
        composer.renderTemplates([]);
    }

    function showList() {
        leaveConversation();
        clearConversationDetails();
        backButton.classList.add('tw:hidden');
        subtitleEl.textContent = copy.list;
        listPane.classList.remove('tw:hidden');
        conversationPane.classList.add('tw:hidden');
    }

    /** Without a loaded conversation there is nobody to write to, so only the way back stays. */
    function showConversationFailure() {
        messages.stopPolling();
        clearConversationDetails();
        subtitleEl.textContent = '';
        composer.setVisible(false);
        backButton.classList.remove('tw:hidden');
        listPane.classList.add('tw:hidden');
        conversationPane.classList.remove('tw:hidden');
        messages.showFailure();
        backButton.focus();
    }

    /** With the negotiation workspace on, decisions are made there and the panel only links to it. */
    function actionsFor(data) {
        if (!config.negotiationWorkspace) return data.quick_actions;
        return data.workspace_url
            ? [{ type: 'link', url: data.workspace_url, label: copy.open_workspace, variant: 'primary' }]
            : [];
    }

    function showConversation(data) {
        const { conversation } = data;
        const partnerName = conversation.partner_name || copy.short;
        backButton.classList.remove('tw:hidden');
        avatarEl.innerHTML = avatarHtml(partnerName, conversation.partner_avatar_url);
        avatarEl.classList.remove('tw:hidden');
        titleEl.textContent = partnerName;
        subtitleEl.textContent = `${conversation.context_label || '-'} · ${conversation.partner_role || ''}`;
        mute.show(Boolean(conversation.muted));
        listPane.classList.add('tw:hidden');
        conversationPane.classList.remove('tw:hidden');

        // Everything around the messages comes first: showing them scrolls to the end.
        composer.setVisible(!config.negotiationWorkspace && data.can_message !== false);
        composer.renderTemplates(data.templates);
        context.render(data.context);
        quickActions.render(actionsFor(data));
        messages.show(data);

        if (config.negotiationWorkspace) {
            negotiation.open(data);
        } else {
            composer.focus();
            messages.startPolling();
        }
        window.updateBadges?.();
    }

    async function loadConversation(conversationId) {
        const id = String(conversationId);
        if (negotiation.hasUnsentElsewhere(id) && !(await negotiation.confirmDiscard())) return;

        negotiation.suspend(id);
        if (chat.id !== id) switchTo(id);
        messages.showLoading();
        try {
            const response = await fetch(conversationUrl(urls.show, id), { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const data = await response.json();
            if (chat.id === id) showConversation(data);
        } catch {
            if (chat.id === id) showConversationFailure();
        }
    }

    function openList() {
        showList();
        panel.show();
        list.load();
    }

    function openConversation(conversationId) {
        panel.show();
        loadConversation(conversationId);
    }

    backButton.addEventListener('click', () => {
        showList();
        list.load();
    });
    byId('chatDrawer').addEventListener('adasi:drawer-hidden', leaveConversation);

    return { openConversation, openList };
}
