/**
 * Notification bell of the top navbar (partials/navbar, partials/notification-panel). Part of the entry
 * bundle: the polling and realtime scripts in layouts/app call the functions exposed below.
 */
import { syncNotificationHeader, syncNotificationMarkButton, updateNotificationCategoryBadges } from './notification-center/badges.js';
import { bootNotificationPanel, syncNotificationPollingState } from './notification-center/panel.js';
import { bootNotificationReadState, syncNotificationReadState } from './notification-center/read-state.js';

export function bootNotificationCenter() {
    const configEl = document.querySelector('[data-notification-center-config]');
    if (!configEl) return;

    window.syncNotificationHeader = syncNotificationHeader;
    window.syncNotificationMarkButton = syncNotificationMarkButton;
    window.syncNotificationPollingState = syncNotificationPollingState;
    window.syncNotificationReadState = syncNotificationReadState;
    window.updateNotificationCategoryBadges = updateNotificationCategoryBadges;

    bootNotificationPanel();
    bootNotificationReadState(JSON.parse(configEl.textContent).copy);
}
