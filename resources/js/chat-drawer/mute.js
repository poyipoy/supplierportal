import { byId } from './html.js';
import { conversationUrl, csrfToken } from './requests.js';

/** Turns notifications of the open conversation off and on. */
export function createMuteToggle({ config, chat }) {
    const { copy, urls } = config;
    const containerEl = byId('chatDrawerMuteContainer');
    const buttonEl = byId('chatDrawerMuteToggle');
    const labelEl = byId('chatDrawerMuteSrLabel');
    const unmutedIcon = buttonEl.querySelector('.chat-drawer-mute-icon-unmuted');
    const mutedIcon = buttonEl.querySelector('.chat-drawer-mute-icon-muted');
    let muted = false;

    function render(isMuted) {
        muted = isMuted;
        buttonEl.setAttribute('aria-pressed', String(isMuted));
        buttonEl.setAttribute('aria-label', isMuted ? copy.unmute : copy.mute);
        buttonEl.setAttribute('title', isMuted ? copy.currently_muted : copy.mute_help);
        labelEl.textContent = isMuted ? copy.unmute : copy.mute;
        for (const [icon, visible] of [[unmutedIcon, !isMuted], [mutedIcon, isMuted]]) {
            icon.classList.toggle('tw:hidden', !visible);
            icon.classList.toggle('tw:inline-flex', visible);
        }
        for (const name of ['tw:bg-surface-container', 'tw:text-on-surface']) buttonEl.classList.toggle(name, isMuted);
        for (const name of ['tw:bg-transparent', 'tw:text-on-surface-variant']) buttonEl.classList.toggle(name, !isMuted);
    }

    function setVisible(visible) {
        containerEl.classList.toggle('tw:hidden', !visible);
        containerEl.classList.toggle('tw:flex', visible);
    }

    buttonEl.addEventListener('click', async () => {
        const conversationId = chat.id;
        if (!conversationId) return;
        buttonEl.disabled = true;
        try {
            const response = await fetch(conversationUrl(urls.mute, conversationId), {
                method: muted ? 'DELETE' : 'POST',
                headers: {
                    'X-CSRF-TOKEN': csrfToken(),
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                },
            });
            if (!response.ok) return;
            const { muted: isMuted } = await response.json();
            if (chat.id === conversationId) render(Boolean(isMuted));
        } catch (error) {
            window.AdasiDebug?.error('Failed to toggle mute state', error);
        } finally {
            buttonEl.disabled = false;
        }
    });

    return {
        hide: () => setVisible(false),
        show(isMuted) {
            setVisible(true);
            render(isMuted);
        },
    };
}
