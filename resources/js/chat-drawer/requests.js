/** The token rotates when a session is reconnected, so read it for every request. */
export const csrfToken = () => document.querySelector('meta[name="csrf-token"]').content;

export const conversationUrl = (template, conversationId) => template.replace('__ID__', conversationId);

/** Resolves only when the server confirms a stored message; otherwise the error text is safe to show. */
export async function readChatMutation(response, fallback) {
    if (!response.ok) {
        const payload = await response.json().catch(() => null);
        const errors = Object.values(payload?.errors ?? {}).flat().filter((error) => typeof error === 'string');
        const reason = errors.join(' ') || (typeof payload?.message === 'string' ? payload.message : '');
        throw new Error(response.status < 500 && reason ? reason : fallback);
    }
    const data = await response.json().catch(() => null);
    if (data?.success !== true || !data.message?.id) throw new Error(fallback);
    return data;
}
