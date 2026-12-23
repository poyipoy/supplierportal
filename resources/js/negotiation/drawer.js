import { createNegotiationStateStore } from './state.js';
import { createNegotiationSyncController } from './sync.js';
import { createNegotiationSendQueue } from './send-queue.js';
import { mountNegotiationComposer } from './composer.js';
import { extractErrorMessage, notifySessionExpired } from './format.js';

export function mountDrawer(root, options) {
    const { conversationId, latestUrl, sendUrl, userId, onMessage } = options;
    let sync = null;
    let unsubscribe = null;
    const refresh = () => void sync?.syncNow();
    const sendQueue = options.canMessage ? createNegotiationSendQueue({
        conversationId, sendUrl, userId,
        onSent: () => { composer?.showStatus(''); refresh(); },
        onAuthExpired: (result) => {
            notifySessionExpired(result);
            composer?.showStatus(options.labels.notSent, { showRetry: true });
        },
        onPermanentFailure: (result) => {
            composer?.showStatus(extractErrorMessage(result.payload, options.labels.notSent));
        },
    }) : null;
    const composer = mountNegotiationComposer(root, { ...options, sendQueue, onMessageSent: refresh });

    function pause() {
        unsubscribe?.();
        unsubscribe = null;
        sync?.destroy();
        sync = null;
    }

    function resume(latestMessageId) {
        pause();
        let cursor = latestMessageId;
        const store = createNegotiationStateStore({ conversationId, latestMessageId });
        unsubscribe = store.subscribe(({ messages }) => {
            for (const message of messages) {
                if (Number(message.id) > cursor) {
                    cursor = Number(message.id);
                    onMessage(message);
                }
            }
        });
        sync = createNegotiationSyncController({ store, latestUrl, onReadReceipts: options.onReadReceipts });
        void sendQueue?.flush();
    }

    resume(options.latestMessageId);

    return {
        conversationId,
        canMessage: options.canMessage,
        canNoteInternal: options.canNoteInternal,
        hasUnsavedDraft: () => composer?.hasUnsavedDraft() ?? false,
        discardDraft() {
            composer?.clearDraft('external');
            if (options.canNoteInternal) composer?.clearDraft('internal');
        },
        pause,
        resume,
        destroy() {
            pause();
            sendQueue?.destroy();
            composer?.destroy();
            root.replaceChildren();
        },
    };
}
