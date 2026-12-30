import { csrfToken } from './requests.js';

/** Forms that start a conversation about a document: create it on the server, then show it in the panel. */
export function bootChatStartForms({ copy, drawerEl, openConversation }) {
    let activeOpenerButton = null;

    document.addEventListener('submit', (event) => {
        const form = event.target.closest('[data-chat-start-form]');
        if (!form) return;

        event.preventDefault();
        const submitButton = form.querySelector('button[type="submit"]');
        activeOpenerButton = submitButton;
        window.AdasiButton.startLoading(submitButton, { text: copy.opening });

        fetch(form.action, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: new FormData(form),
        })
            .then((response) => {
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                return response.json();
            })
            .then((data) => {
                if (!data.success || !data.conversation_id) return;
                openConversation(data.conversation_id);
                window.updateBadges?.();
            })
            .catch(() => window.AdasiToast.show({
                type: 'error',
                title: copy.open_failed,
                message: copy.open_help,
                autoClose: 4000,
            }))
            .finally(() => window.AdasiButton.stopLoading(submitButton));
    });

    drawerEl.addEventListener('adasi:drawer-hidden', () => {
        window.AdasiButton.stopLoading(activeOpenerButton);
        activeOpenerButton = null;
    });
}
