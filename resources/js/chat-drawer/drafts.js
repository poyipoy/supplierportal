/** Unsent text per conversation. Logout clears the stored drafts by their key prefix. */
export function createDrafts(userId) {
    // Used when sessionStorage is blocked or full.
    const memory = {};
    const getDraftKey = (conversationId) => `adasi_chat_draft_${userId}_${conversationId}`;

    function getDraft(conversationId) {
        if (!conversationId) return '';
        let stored = null;
        try { stored = sessionStorage.getItem(getDraftKey(conversationId)); } catch {}
        return stored ?? memory[conversationId] ?? '';
    }

    function saveDraft(conversationId, text) {
        if (!conversationId) return;
        if (text.trim() === '') {
            clearDraft(conversationId);
            return;
        }
        memory[conversationId] = text;
        try { sessionStorage.setItem(getDraftKey(conversationId), text); } catch {}
    }

    function clearDraft(conversationId) {
        delete memory[conversationId];
        try { sessionStorage.removeItem(getDraftKey(conversationId)); } catch {}
    }

    return { getDraft, saveDraft, clearDraft };
}
