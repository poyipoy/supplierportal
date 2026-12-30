import { byId } from './html.js';
import { conversationUrl } from './requests.js';

const drawerModule = () => window.AdasiNegotiationDrawerReady ?? new Promise((resolve) => {
    document.addEventListener('adasi:negotiation-drawer-ready', () => resolve(window.AdasiNegotiationDrawerReady), { once: true });
});

/** Mounts the composer of the negotiation workspace, which replaces the plain form while that feature is on. */
export function createNegotiationComposer({ config, chat, messages }) {
    const { copy, urls } = config;
    const mountEl = byId('chatDrawerNegotiationComposer');
    let drawer = null;

    const belongsToAnother = (conversationId) => Boolean(drawer) && drawer.conversationId !== conversationId;
    const pause = () => drawer?.pause();

    /** Resolves to false when the user keeps the draft and stays where they are. */
    async function confirmDiscard() {
        const result = await window.AdasiAlert.confirmDanger({ title: copy.discard_drawer_draft });
        if (result.isConfirmed) drawer.discardDraft();
        return result.isConfirmed;
    }

    /** Hides the composer until the next conversation has loaded. */
    function suspend(conversationId) {
        if (belongsToAnother(conversationId)) {
            drawer.destroy();
            drawer = null;
        }
        pause();
        if (mountEl) mountEl.hidden = true;
    }

    function reveal() {
        requestAnimationFrame(() => messages.scrollToBottom());
        mountEl.querySelector('[data-neg-composer-input]')?.focus();
    }

    function open(data) {
        const conversationId = chat.id;
        const options = {
            conversationId,
            latestUrl: conversationUrl(urls.latest, conversationId),
            sendUrl: conversationUrl(urls.store, conversationId),
            userId: config.myId,
            role: config.role,
            partnerName: data.conversation.partner_name,
            canMessage: data.can_message !== false,
            canNoteInternal: data.can_note_internal === true,
            labels: config.composerLabels,
            latestMessageId: messages.lastId(),
            onReadReceipts(receipts) {
                if (chat.id === conversationId) messages.updateReadReceipts(receipts);
            },
            onMessage(message) {
                if (chat.id !== conversationId) return;
                messages.receive(message);
                window.updateBadges?.();
            },
        };

        mountEl.hidden = false;
        if (drawer?.canMessage === options.canMessage && drawer.canNoteInternal === options.canNoteInternal) {
            drawer.resume(options.latestMessageId);
            reveal();
            return;
        }
        drawer?.destroy();
        drawer = null;
        drawerModule().then((module) => {
            if (!module || chat.id !== conversationId) return;
            drawer = module.mountDrawer(mountEl, options);
            reveal();
        }).catch(() => {
            if (chat.id === conversationId) mountEl.textContent = copy.failed_details;
        });
    }

    return {
        confirmDiscard,
        hasUnsentElsewhere: (conversationId) => belongsToAnother(conversationId) && drawer.hasUnsavedDraft(),
        open,
        pause,
        suspend,
    };
}
