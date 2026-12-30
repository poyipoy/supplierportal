/**
 * Notification bell of the top navbar (partials/navbar, partials/notification-panel). Part of the entry
 * bundle: the polling and realtime scripts in layouts/app call the functions exposed below.
 */
import { syncNotificationHeader, syncNotificationMarkButton, updateNotificationCategoryBadges } from './notification-center/badges.js';
import { bootNotificationPanel, syncNotificationPollingState } from './notification-center/panel.js';
import { bootNotificationReadState, syncNotificationReadState } from './notification-center/read-state.js';
import { localizedCopy } from './localized-copy.js';

export function bootNotificationCenter() {
    const dropdown = document.querySelector('[data-notification-dropdown]');
    if (!dropdown) return;

    window.syncNotificationHeader = syncNotificationHeader;
    window.syncNotificationMarkButton = syncNotificationMarkButton;
    window.syncNotificationPollingState = syncNotificationPollingState;
    window.syncNotificationReadState = syncNotificationReadState;
    window.updateNotificationCategoryBadges = updateNotificationCategoryBadges;

    bootNotificationPanel();
    bootNotificationReadState(localizedCopy(dropdown, 'data-notification-copy'));
}
