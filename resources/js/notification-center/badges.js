const DROPDOWN = '[data-notification-dropdown]';
const ACTIVE_TAB = '[data-notification-category][aria-selected="true"], [data-notification-category].active';

const unreadLabel = (count) => window.AdasiI18n.choice('js.notification.unread_count', Number(count), { count });

export const activeTabOf = (dropdown) => dropdown?.querySelector(ACTIVE_TAB);

/** Category counts as one string, to compare what the server reports with what the panel shows. */
export function countsSignature(categoryCounts) {
    if (!categoryCounts || typeof categoryCounts !== 'object') return '';

    return Object.keys(categoryCounts)
        .sort()
        .map((key) => `${key}:${Number(categoryCounts[key]?.unread || 0)}/${Number(categoryCounts[key]?.total || 0)}`)
        .join('|');
}

/** The same signature, read from the tabs of a loaded panel. */
export function panelSignature(dropdown) {
    return [...dropdown.querySelectorAll('[data-notification-category-count]')]
        .map(({ dataset }) => `${dataset.notificationCategoryCount}:${Number(dataset.notificationUnreadCount || 0)}/${Number(dataset.notificationTotal || 0)}`)
        .sort()
        .join('|');
}

export function syncNotificationHeader(dropdown) {
    if (!dropdown) return;

    const activeTab = activeTabOf(dropdown);
    const titleEl = dropdown.querySelector('[data-notification-active-title]');
    const summaryEl = dropdown.querySelector('[data-notification-unread-summary]');

    if (titleEl && activeTab?.dataset.notificationCategoryTitle) {
        titleEl.textContent = activeTab.dataset.notificationCategoryTitle;
    }
    if (summaryEl) {
        const countBadge = activeTab?.querySelector('[data-notification-category-count]');
        summaryEl.textContent = unreadLabel(countBadge
            ? Number(countBadge.dataset.notificationUnreadCount || 0)
            : Number(document.querySelector('.notif-badge')?.textContent || 0));
    }
}

/** "Mark all" only acts on unread items of the visible tab, so it is off when none are left. */
export function syncNotificationMarkButton(dropdown) {
    const button = dropdown?.querySelector('[data-notification-mark-button]');
    if (!button || button.getAttribute('aria-busy') === 'true') return;

    const activeTab = activeTabOf(dropdown);
    const countBadge = activeTab?.querySelector('[data-notification-category-count]');
    if (countBadge && countBadge.dataset.notificationUnreadCount !== undefined) {
        button.disabled = Number(countBadge.dataset.notificationUnreadCount || 0) <= 0;
        return;
    }

    const pane = dropdown.querySelector('.notification-list > .tab-pane:not([hidden])');
    button.disabled = !pane?.querySelector('[data-notification-item][data-notification-unread="1"]');
}

export function updateNotificationUnreadBadge(count) {
    const label = count > 0 ? unreadLabel(count) : window.AdasiI18n.t('js.notification.button_label');

    document.querySelectorAll('.notif-badge').forEach((badge) => {
        badge.textContent = count > 0 ? count : '0';
        badge.classList.toggle('tw:hidden', !(count > 0));
        badge.closest('button[data-ui-dropdown-trigger]')?.setAttribute('aria-label', label);
    });
    document.querySelectorAll(DROPDOWN).forEach(syncNotificationHeader);
}

export function updateNotificationCategoryBadges(categoryCounts) {
    if (!categoryCounts) return;

    document.querySelectorAll('[data-notification-category-count]').forEach((badge) => {
        const counts = categoryCounts[badge.dataset.notificationCategoryCount];
        if (!counts) return;

        const unread = Number(counts.unread || 0);
        const total = Number(counts.total || badge.dataset.notificationTotal || 0);
        badge.textContent = unread > 0 ? unread : total;
        badge.dataset.notificationUnreadCount = String(unread);
        badge.dataset.notificationHasUnread = unread > 0 ? '1' : '0';
        badge.dataset.notificationTotal = String(total);
    });
    document.querySelectorAll(DROPDOWN).forEach(syncNotificationHeader);
}
