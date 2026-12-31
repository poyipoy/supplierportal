/**
 * Opens the chat panel (partials/chat-drawer). Only this part is in the entry bundle: the panel appears
 * at once, and what was asked for runs when its content module has loaded.
 */
import { createChatPanel } from './chat-drawer/panel.js';
import { bootChatStartForms } from './chat-drawer/start-form.js';
import { localizedCopy } from './localized-copy.js';

export function bootChatDrawerLauncher(load) {
    const drawerEl = document.getElementById('chatDrawer');
    const configEl = document.querySelector('[data-chat-drawer-config]');
    if (!drawerEl || !configEl) return;

    const config = {
        ...JSON.parse(configEl.textContent),
        copy: localizedCopy(drawerEl, 'data-chat-copy'),
        composerLabels: localizedCopy(drawerEl, 'data-chat-composer-labels'),
    };
    const panel = createChatPanel(drawerEl);
    const waiting = [];
    let loading = null;
    let chat = null;

    function reportFailure(error) {
        // The next click asks for the module again.
        loading = null;
        window.AdasiDebug?.error('Failed to load the chat panel', error);
        if (waiting.length === 0) return;
        panel.hide();
        window.AdasiToast?.show({
            type: 'error',
            title: config.copy.open_failed,
            message: config.copy.open_help,
            autoClose: 4000,
        });
    }

    function request(action) {
        if (chat) {
            action();
            return;
        }
        panel.show();
        waiting.push(action);
        loading ??= load().then((module) => {
            chat = module.createChatDrawer({ config, panel });
            waiting.splice(0).forEach((queued) => queued());
        }).catch(reportFailure);
    }

    const openList = () => request(() => chat.openList());
    const openConversation = (id) => request(() => chat.openConversation(id));

    // Closing the panel before it has loaded cancels what was asked for.
    drawerEl.addEventListener('adasi:drawer-hidden', () => { waiting.length = 0; });

    document.addEventListener('click', (event) => {
        if (event.target.closest('[data-chat-drawer]')) {
            event.preventDefault();
            openList();
            return;
        }
        const opener = event.target.closest('[data-open-chat-conversation]');
        if (!opener) return;
        event.preventDefault();
        openConversation(opener.dataset.openChatConversation);
    });
    bootChatStartForms({ copy: config.copy, drawerEl, openConversation });

    window.openChatDrawer = openList;
    window.openChatConversation = openConversation;
    window.closeChatDrawer = () => panel.hide();
}
