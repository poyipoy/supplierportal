import { activeTabOf, countsSignature, panelSignature, syncNotificationHeader, syncNotificationMarkButton } from './badges.js';

const DROPDOWN = '[data-notification-dropdown]';
const CONTAINER = '[data-notification-summary-container]';
const observedPopovers = new WeakSet();

const focusWithoutScroll = (element) => element?.focus({ preventScroll: true });

// Browsers without the Popover API reject the :popover-open selector.
const isOpen = (popover) => popover.classList.contains('show')
    || (typeof popover.showPopover === 'function' && popover.matches(':popover-open'));

function renderTemplate(dropdown, selector) {
    const container = dropdown.querySelector(CONTAINER);
    container.className = '';
    container.replaceChildren(dropdown.querySelector(selector).content.cloneNode(true));
}

function syncNotificationTablistOrientation(dropdown) {
    const popover = dropdown.querySelector('.notification-dropdown');
    // A reload replaces the tablist, so it is looked up on every resize.
    const applyOrientation = () => {
        const width = popover.getBoundingClientRect().width || window.innerWidth;
        dropdown.querySelector('.notification-menu[role="tablist"]')
            ?.setAttribute('aria-orientation', width <= 480 ? 'horizontal' : 'vertical');
    };

    applyOrientation();
    if (observedPopovers.has(popover)) return;
    observedPopovers.add(popover);
    new ResizeObserver(applyOrientation).observe(popover);
}

/** Remembers the tab, the filter and the scroll position, and puts them back on the new content. */
function keepPanelState(dropdown) {
    const tab = activeTabOf(dropdown)?.dataset.notificationCategory;
    const unreadOnly = Boolean(dropdown.querySelector('[data-notification-unread-filter]')?.checked);
    const scrollTop = dropdown.querySelector('.notification-list')?.scrollTop || 0;

    return () => {
        const filter = dropdown.querySelector('[data-notification-unread-filter]');
        if (filter) filter.checked = unreadOnly;

        const nextTab = tab && dropdown.querySelector(`[data-notification-category="${CSS.escape(tab)}"]`);
        if (nextTab) window.AdasiTabs.show(nextTab);

        const list = dropdown.querySelector('.notification-list');
        if (list && scrollTop > 0) list.scrollTop = scrollTop;
    };
}

async function fetchPanel(dropdown) {
    const response = await fetch(dropdown.dataset.notificationSummaryUrl, {
        headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
    });
    if (!response.ok) throw new Error(`Notification summary returned HTTP ${response.status}`);

    const panel = new DOMParser().parseFromString(await response.text(), 'text/html').body.firstElementChild;
    if (!panel) throw new Error('Notification summary returned no content');

    return panel;
}

async function loadNotificationSummary(dropdown, { preserveState = false, silent = false, focusAfterLoad = false } = {}) {
    const container = dropdown.querySelector(CONTAINER);
    const { notificationSummaryState: state, notificationSummaryDirty: dirty } = container.dataset;
    if (state === 'loading' || (state === 'loaded' && dirty !== 'true')) return;

    const restoreState = preserveState ? keepPanelState(dropdown) : null;
    delete container.dataset.notificationSummaryDirty;
    container.dataset.notificationSummaryState = 'loading';
    if (!silent) renderTemplate(dropdown, '[data-notification-skeleton-template]');

    try {
        const panel = await fetchPanel(dropdown);
        container.className = '';
        container.replaceChildren(panel);
        restoreState?.();
        syncNotificationHeader(dropdown);
        syncNotificationMarkButton(dropdown);
        syncNotificationTablistOrientation(dropdown);
        window.AdasiTooltip?.refresh?.(dropdown);
        container.dataset.notificationSummarySig = panelSignature(dropdown);

        // Something changed while this answer was on its way.
        if (container.dataset.notificationSummaryDirty === 'true') {
            delete container.dataset.notificationSummaryDirty;
            container.dataset.notificationSummaryState = 'idle';
            await loadNotificationSummary(dropdown, { preserveState: true, silent: true });
            return;
        }

        container.dataset.notificationSummaryState = 'loaded';
        if (focusAfterLoad) {
            focusWithoutScroll(dropdown.querySelector('[data-notification-category][aria-selected="true"]')
                || dropdown.querySelector('[data-notification-unread-filter]'));
        }
    } catch (error) {
        window.AdasiDebug?.error(error);
        container.dataset.notificationSummaryState = 'error';
        renderTemplate(dropdown, '[data-notification-error-template]');
        if (focusAfterLoad) focusWithoutScroll(dropdown.querySelector('[data-notification-retry]'));
    }
}

/** Reloads an open panel, or marks a closed one as outdated, when the polled counts differ from it. */
export function syncNotificationPollingState(data) {
    if (!data?.category_counts) return;
    const signature = countsSignature(data.category_counts);

    document.querySelectorAll(DROPDOWN).forEach((dropdown) => {
        const container = dropdown.querySelector(CONTAINER);
        const popover = dropdown.querySelector('.notification-dropdown');
        const isOutdated = container.dataset.notificationSummarySig !== signature;

        if (container.dataset.notificationSummaryState === 'loading') {
            if (isOutdated) container.dataset.notificationSummaryDirty = 'true';
            return;
        }
        if (container.dataset.notificationSummaryState !== 'loaded') return;

        if (!signature || !isOutdated) {
            syncNotificationHeader(dropdown);
            syncNotificationMarkButton(dropdown);
            return;
        }
        container.dataset.notificationSummaryDirty = 'true';
        const isBusy = popover.querySelector('[data-processing="true"], [aria-busy="true"]') !== null;
        if (isOpen(popover) && !isBusy) {
            loadNotificationSummary(dropdown, { preserveState: true, silent: true });
        }
    });
}

export function closeNotificationDropdown(item) {
    const toggle = item.closest(DROPDOWN)?.querySelector('[data-ui-dropdown-trigger]');
    // A reload may have replaced the clicked item in the meantime.
    if (toggle) window.AdasiDropdown.hide(toggle);
    else window.AdasiDismissDropdowns?.();
}

export function bootNotificationPanel() {
    let returnFocusOnHidden = false;

    document.addEventListener('adasi:dropdown-show', (event) => {
        const dropdown = event.target.closest(DROPDOWN);
        if (dropdown) loadNotificationSummary(dropdown);
    });

    document.addEventListener('adasi:dropdown-hidden', (event) => {
        const dropdown = event.target.closest(DROPDOWN);
        if (!dropdown) return;

        window.AdasiTooltip?.hide?.();
        if (!returnFocusOnHidden) return;
        returnFocusOnHidden = false;
        focusWithoutScroll(dropdown.querySelector('[data-ui-dropdown-trigger]'));
    });

    document.addEventListener('click', (event) => {
        const retryButton = event.target.closest('[data-notification-retry]');
        if (retryButton) {
            event.preventDefault();
            event.stopPropagation();
            const dropdown = retryButton.closest(DROPDOWN);
            const { dataset } = dropdown.querySelector(CONTAINER);
            delete dataset.notificationSummaryDirty;
            dataset.notificationSummaryState = 'idle';
            loadNotificationSummary(dropdown, { focusAfterLoad: true });
            return;
        }

        const closeButton = event.target.closest('[data-notification-close]');
        if (closeButton) {
            event.preventDefault();
            event.stopPropagation();
            returnFocusOnHidden = true;
            closeNotificationDropdown(closeButton);
            return;
        }

        const toggle = event.target.closest(`${DROPDOWN} [data-ui-dropdown-trigger]`);
        if (toggle) loadNotificationSummary(toggle.closest(DROPDOWN));
    });

    document.addEventListener('adasi:tab-shown', (event) => {
        const tab = event.target.closest('[data-notification-category]');
        const dropdown = tab?.closest(DROPDOWN);
        if (!dropdown) return;

        const categoryInput = dropdown.querySelector('[data-notification-category-input]');
        const markButton = dropdown.querySelector('[data-notification-mark-button]');
        if (categoryInput) categoryInput.value = tab.dataset.notificationCategory;
        if (markButton) {
            const label = markButton.querySelector('span:not(.ui-spinner):not(.ui-icon)') || markButton;
            label.textContent = tab.dataset.notificationMarkLabel;
        }
        syncNotificationHeader(dropdown);
        syncNotificationMarkButton(dropdown);
    });

    // The bell opens natively, so it may have been clicked before this module ran.
    document.querySelectorAll(DROPDOWN).forEach((dropdown) => {
        if (isOpen(dropdown.querySelector('.notification-dropdown'))) loadNotificationSummary(dropdown);
    });
}
