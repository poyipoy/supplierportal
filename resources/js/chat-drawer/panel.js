const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), textarea:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])';

/** Opens and closes the chat panel, and keeps focus inside it while it is open. */
export function createChatPanel(drawerEl) {
    const scrimEl = document.getElementById('chatDrawerScrim');
    const conversationPane = document.getElementById('chatDrawerConversationPane');
    const searchEl = document.getElementById('chatDrawerSearch');
    const inputEl = document.getElementById('chatDrawerInput');
    const templateMenuEl = document.getElementById('chatDrawerTemplateMenu');
    let opener = null;

    const isOpen = () => !drawerEl.hidden;
    const isTemplateMenuOpen = () => templateMenuEl.matches(':popover-open');

    function show() {
        if (isOpen()) return;
        opener = document.activeElement instanceof Element ? document.activeElement : null;
        window.AdasiDismissDropdowns?.();
        window.AdasiCalendar?.closeActive?.();
        scrimEl.hidden = false;
        drawerEl.hidden = false;
        drawerEl.classList.add('show');
        window.AdasiOverlayModality?.acquire?.(drawerEl, { triggerEl: opener });
        drawerEl.dispatchEvent(new CustomEvent('adasi:drawer-shown', { bubbles: true }));
        requestAnimationFrame(() => {
            const showsConversation = !conversationPane.classList.contains('tw:hidden');
            (showsConversation ? inputEl : searchEl).focus({ preventScroll: true });
        });
    }

    function hide() {
        if (!isOpen()) return;
        if (isTemplateMenuOpen()) {
            try { templateMenuEl.hidePopover(); } catch {}
        }
        drawerEl.classList.remove('show');
        drawerEl.hidden = true;
        scrimEl.hidden = true;
        window.AdasiOverlayModality?.release?.(drawerEl, { restoreFocus: false });
        if (opener?.isConnected) opener.focus?.({ preventScroll: true });
        opener = null;
        drawerEl.dispatchEvent(new CustomEvent('adasi:drawer-hidden', { bubbles: true }));
    }

    function keepFocusInside(event) {
        const focusables = [...drawerEl.querySelectorAll(FOCUSABLE)]
            .filter((element) => !element.hidden && !element.closest('.tw\\:hidden, [hidden]'));
        if (!focusables.length) return;

        const first = focusables[0];
        const last = focusables.at(-1);
        const active = document.activeElement;
        if (event.shiftKey && (active === first || active === drawerEl)) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && active === last) {
            event.preventDefault();
            first.focus();
        }
    }

    drawerEl.addEventListener('click', (event) => {
        if (event.target.closest?.('[data-chat-drawer-close]')) hide();
    });
    scrimEl.addEventListener('click', hide);
    drawerEl.addEventListener('keydown', (event) => {
        if (!isOpen()) return;
        if (event.key === 'Tab') {
            keepFocusInside(event);
            return;
        }
        // Escape closes an open template menu first; the browser handles that popover.
        if (event.key !== 'Escape' || isTemplateMenuOpen()) return;
        event.preventDefault();
        hide();
    });
    window.addEventListener('adasi:dismiss-overlays', hide);

    return { isOpen, show, hide };
}
