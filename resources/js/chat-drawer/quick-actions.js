import { actionClass, byId, escapeHtml } from './html.js';
import { conversationUrl, csrfToken, readChatMutation } from './requests.js';

function actionHtml(action) {
    if (action.type === 'link') {
        return `<a href="${escapeHtml(action.url)}" class="${actionClass(action.variant)}">
            ${escapeHtml(action.label)}
        </a>`;
    }

    return `<button type="button" class="${actionClass(action.variant)}" data-chat-action="${escapeHtml(action.key)}" data-chat-action-label="${escapeHtml(action.label)}" data-chat-action-note="${action.requires_note ? '1' : '0'}" data-chat-action-type="${escapeHtml(action.type || 'prompt')}" data-chat-offer-version="${escapeHtml(action.offer_version)}">
        ${escapeHtml(action.label)}
    </button>`;
}

/** Decisions on the document of the conversation, sent after the user confirms or adds a note. */
export function createQuickActions({ config, chat, context, list, messages }) {
    const { copy, urls } = config;
    const actionsEl = byId('chatDrawerActions');
    const hide = () => actionsEl.classList.add('tw:hidden');

    function render(actions) {
        if (!actions?.length) {
            hide();
            actionsEl.replaceChildren();
            return;
        }
        actionsEl.innerHTML = actions.map(actionHtml).join('');
        actionsEl.classList.remove('tw:hidden');
    }

    function send(button, { conversationId, label, decision }) {
        if (chat.id !== conversationId || button.disabled) return;
        const originalHtml = button.innerHTML;
        button.disabled = true;
        button.innerHTML = `<span class="ui-spinner tw:mr-1.5" aria-hidden="true"></span>${escapeHtml(copy.processing)}`;

        fetch(conversationUrl(urls.quick_action, conversationId), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
            },
            body: JSON.stringify(decision),
        })
            .then((response) => readChatMutation(response, copy.action_unavailable))
            .then((data) => {
                if (chat.id !== conversationId) return;
                if (messages.append(data.message)) messages.scrollToBottom();
                context.render(data.context);
                render(data.quick_actions);
                list.load();
                window.updateBadges?.();
                window.AdasiToast.show({
                    type: 'success',
                    title: copy.success,
                    message: copy.action_processed.replace(':label', label),
                    autoClose: 1400,
                });
            })
            .catch((error) => window.AdasiToast.show({
                type: 'error',
                title: copy.action_failed,
                message: error.message || copy.action_unavailable,
                autoClose: 4000,
            }))
            .finally(() => {
                button.disabled = false;
                button.innerHTML = originalHtml;
            });
    }

    async function run(button) {
        if (config.negotiationWorkspace || !chat.id || button.disabled) return;

        const conversationId = chat.id;
        const { chatAction: action, chatActionLabel, chatActionNote, chatActionType, chatOfferVersion } = button.dataset;
        const label = chatActionLabel || copy.action;
        const requiresNote = chatActionNote === '1';
        const sendWith = (note) => send(button, {
            conversationId,
            label,
            decision: { action, note, expected_offer_version: chatOfferVersion },
        });

        if (requiresNote || chatActionType === 'prompt') {
            const result = await window.AdasiAlert.prompt({
                title: label,
                inputLabel: requiresNote ? copy.notes_required : copy.additional_notes,
                placeholder: copy.note_placeholder,
                maxLength: 1000,
                required: requiresNote,
                requiredMessage: copy.notes_required_message,
                confirmText: window.AdasiI18n.t('js.actions.send'),
                cancelText: window.AdasiI18n.t('js.actions.cancel'),
            });
            if (result.isConfirmed) sendWith(String(result.value || '').trim());
            return;
        }

        const result = await window.AdasiAlert.confirm({
            title: label,
            text: copy.continue,
            confirmText: window.AdasiI18n.t('js.actions.continue'),
            cancelText: window.AdasiI18n.t('js.actions.cancel'),
        });
        if (result.isConfirmed) sendWith('');
    }

    actionsEl.addEventListener('click', (event) => {
        const button = event.target.closest('[data-chat-action]');
        if (button) run(button);
    });

    return { hide, render };
}
