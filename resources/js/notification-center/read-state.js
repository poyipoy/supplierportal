import { closeNotificationDropdown } from './panel.js';
import { activeTabOf, countsSignature, syncNotificationHeader, syncNotificationMarkButton, updateNotificationCategoryBadges, updateNotificationUnreadBadge } from './badges.js';

const DROPDOWN = '[data-notification-dropdown]';
const CONTAINER = '[data-notification-summary-container]';

function showItemsAsRead(items) {
    items.forEach((item) => {
        item.classList.remove('tw:bg-primary-container');
        item.dataset.notificationUnread = '0';
        item.querySelectorAll('[data-notification-new-badge], [data-notification-mark-one]').forEach((node) => node.remove());
    });
    window.AdasiTooltip?.hide?.();
}

/** Applies a "mark as read" answer to the panel and the badges. Also called for realtime toasts. */
export function syncNotificationReadState(data, notificationId = null) {
    if (notificationId) {
        showItemsAsRead(document.querySelectorAll(
            `[data-notification-item][data-notification-id="${CSS.escape(String(notificationId))}"]`,
        ));
    }

    const container = document.querySelector(CONTAINER);
    if (container?.dataset.notificationSummaryState === 'loading') {
        container.dataset.notificationSummaryDirty = 'true';
    }
    if (data?.category_counts) {
        updateNotificationCategoryBadges(data.category_counts);
        if (container?.dataset.notificationSummaryState === 'loaded') {
            container.dataset.notificationSummarySig = countsSignature(data.category_counts);
        }
    }
    if (data && typeof data.count !== 'undefined') {
        updateNotificationUnreadBadge(Number(data.count || 0));
    }
}

async function openNotificationTarget(rawUrl) {
    // Missing only while app.js still waits for the page's own components.
    if (typeof window.AdasiNavigateUrl === 'function') return window.AdasiNavigateUrl(rawUrl);

    try {
        const target = new URL(rawUrl, window.location.href);
        if (!['http:', 'https:'].includes(target.protocol)) return { navigated: false, inShell: false };

        window.location.href = target.href;
        return { navigated: true, inShell: false };
    } catch {
        return { navigated: false, inShell: false };
    }
}

async function postRead(url) {
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            'Accept': 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
            'X-Requested-With': 'XMLHttpRequest',
        },
    });
    window.AdasiSessionSync?.handlePollResponse?.(response);

    return response;
}

async function markCategoryRead(form, copy) {
    const dropdown = form.closest(DROPDOWN);
    const list = dropdown.querySelector('.notification-list');
    const scrollTop = list.scrollTop;
    const category = activeTabOf(dropdown).dataset.notificationCategory;
    const button = form.querySelector('[data-notification-mark-button]');
    const body = new FormData(form);
    body.set('category', category);
    form.querySelector('[data-notification-category-input]').value = category;
    window.AdasiButton.startLoading(button, { text: copy.processing });

    try {
        const response = await fetch(form.action, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body,
        });
        if (!response.ok) throw new Error(copy.mark_failed);

        const data = await response.json();
        const marked = data.category || category;
        showItemsAsRead([...dropdown.querySelectorAll('[data-notification-item]')]
            .filter((item) => marked === 'all' || item.dataset.notificationCategory === marked));
        list.scrollTop = scrollTop;
        updateNotificationCategoryBadges(data.category_counts);
        updateNotificationUnreadBadge(Number(data.unread_count || 0));
        if (data.category_counts) {
            dropdown.querySelector(CONTAINER).dataset.notificationSummarySig = countsSignature(data.category_counts);
        }
    } catch (error) {
        window.AdasiDebug?.error(error);
        window.AdasiToast?.error?.(error.message);
    } finally {
        window.AdasiButton.stopLoading(button);
        syncNotificationHeader(dropdown);
        syncNotificationMarkButton(dropdown);
    }
}

/** Marks one item without opening it. */
async function markOneRead(button, copy) {
    if (button.dataset.processing === 'true') return;
    button.dataset.processing = 'true';
    button.disabled = true;

    const item = button.closest('[data-notification-item]');
    const dropdown = button.closest(DROPDOWN);

    try {
        const response = await postRead(button.dataset.notificationMarkUrl);
        if (!response.ok) throw new Error(copy.mark_failed);

        syncNotificationReadState(await response.json(), item.dataset.notificationId);
        syncNotificationMarkButton(dropdown);

        // The button is gone; the "unread only" filter may have hidden the whole item as well.
        const main = item.querySelector('[data-notification-read-url]');
        const next = main.checkVisibility?.() !== false
            ? main
            : dropdown.querySelector('.tab-pane:not([hidden]) [data-notification-item][data-notification-unread="1"] [data-notification-read-url]')
                || dropdown.querySelector('[data-notification-unread-filter]');
        next?.focus();
    } catch (error) {
        window.AdasiDebug?.error(error);
        window.AdasiToast?.error?.(error.message);
        button.dataset.processing = 'false';
        button.disabled = false;
    }
}

/** Marks an item as read, then opens its document in the workspace shell or the browser. */
async function openItem(item) {
    if (!item.dataset.notificationReadUrl || item.dataset.processing === 'true') return;
    item.dataset.processing = 'true';
    item.style.opacity = '0.6';
    let leavesPage = false;

    try {
        const response = await postRead(item.dataset.notificationReadUrl);
        if (response.ok) {
            const data = await response.json();
            syncNotificationReadState(data, item.dataset.notificationId);
            if (data.redirect) {
                const result = await openNotificationTarget(data.redirect);
                if (result?.inShell) closeNotificationDropdown(item);
                else leavesPage = true;
                return;
            }
        }

        const inWorkspaceShell = Boolean(window.AdasiWorkspaceShell)
            || document.documentElement.dataset.workspaceShell === 'true';
        if (!inWorkspaceShell) {
            leavesPage = true;
            window.location.reload();
        }
    } catch (error) {
        window.AdasiDebug?.error('Failed to mark notification:', error);
    } finally {
        if (!leavesPage) {
            item.dataset.processing = 'false';
            item.style.opacity = '';
        }
    }
}

export function bootNotificationReadState(copy) {
    document.addEventListener('submit', (event) => {
        const form = event.target.closest('[data-notification-mark-form]');
        if (!form) return;
        event.preventDefault();
        markCategoryRead(form, copy);
    });

    document.addEventListener('click', (event) => {
        const markButton = event.target.closest('[data-notification-mark-one]');
        const item = event.target.closest('[data-notification-read-url]');
        if (!markButton && !item) return;

        event.preventDefault();
        event.stopPropagation();
        if (markButton) markOneRead(markButton, copy);
        else openItem(item);
    });
}
