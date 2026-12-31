import './debug-logger.js';
import { bootTableScrollHints, refreshTableScrollHints, syncTableScrollElement } from './table-scroll-hints.js';
import { AdasiModal, bootAdasiModals } from './adasi-modal.js';
import { bootDialogDrag } from './adasi-dialog-drag.js';
import { bootGlobalSearchTrigger } from './global-search-trigger.js';
import { AdasiDropdown, bootAdasiDropdowns } from './adasi-dropdown.js';
import { AdasiSelect, bootAdasiSelects } from './adasi-select.js';
import { AdasiTooltip, bootAdasiTooltips } from './adasi-tooltip.js';
import { AdasiTabs, bootAdasiTabs } from './adasi-tabs.js';
import { installConfirmSubmitDelegator } from './confirm-submit.js';
import { bootPdfViewer } from './pdf-viewer.js';
import { t } from './i18n.js';
import Alpine from '@alpinejs/csp';
import { searchableFreeInput } from './searchable-free-input';
import './password-assistance';
import './unsaved-changes';
import './session-sync';
import { adasiSessionModal } from './session-expired-modal';
import './number-input-helper';
import './chart-theme';
import './preferences';
import './locale-switcher';
import './submit-guard';
import './form-a11y';
import { bootFormLabelGuard } from './form-label-guard.js';
import { syncMobileSidebarDrawerModality } from './overlay-modality';
import './async-form-submit';
import './adasi-loader';
import { bootEmbedReadiness } from './embed-readiness';
import './asset-protection';
import './server-tabs';
import './smart-panel';
import { navigateDrillInWorkspaceOrTop, navigateInWorkspaceOrTop, resolveEmbedSafeNavigation } from './workspace-navigation';
import { adasiFileUploadComponent, installDocumentDropGuard } from './file-upload';
import { searchableSelect } from './searchable-select';
import { bindSidebarSplitter } from './splitter';
import { bindSidebarTree } from './sidebar-tree';
import { registerToastCenter } from './toast-center';
import { registerUiPrimitives } from './alpine/ui-primitives.js';
import { registerAuthProfileComponents } from './alpine/auth-profile.js';
import { registerFinanceGaComponents } from './alpine/finance-ga.js';
import { registerProcurementAdminComponents } from './alpine/procurement-admin.js';
import { toInternalPortalUrl } from './portal-link-resolver.js';
import { isSameOriginUrl } from './workspace-shell-core';
import { installMissingChunkNotice } from './missing-chunk-notice.js';
import { bootChatDrawerLauncher } from './chat-drawer-launcher.js';
import { bootNotificationCenter } from './notification-center.js';

window.Alpine = Alpine;
installMissingChunkNotice();
bootChatDrawerLauncher(() => import('./chat-drawer'));
bootNotificationCenter();
window.AdasiTableScroll = Object.freeze({
    refresh: refreshTableScrollHints,
    syncElement: syncTableScrollElement,
});
window.AdasiModal = AdasiModal;
window.AdasiDropdown = AdasiDropdown;
window.AdasiSelect = AdasiSelect;
window.AdasiTooltip = AdasiTooltip;
window.AdasiTabs = AdasiTabs;
// Inline and public/assets scripts that fetch, POST to, or edit an anchor href resolve projected links here.
window.AdasiPortalLinks = Object.freeze({ toInternal: (url) => toInternalPortalUrl(url) });
bootAdasiModals(document);
bootDialogDrag(document, window);
bootFormLabelGuard(document);
bootAdasiDropdowns(document);
bootAdasiTooltips(document);
bootAdasiTabs(document);
bootGlobalSearchTrigger(window);
installConfirmSubmitDelegator(document, window);
bootPdfViewer(window);
Alpine.data('searchableSelect', searchableSelect);
Alpine.data('searchableFreeInput', searchableFreeInput);
Alpine.data('adasiFileUploadComponent', adasiFileUploadComponent);
Alpine.data('adasiSessionModal', adasiSessionModal);
registerUiPrimitives(Alpine);
registerAuthProfileComponents(Alpine);
registerFinanceGaComponents(Alpine);
registerProcurementAdminComponents(Alpine);
// A file dropped outside an upload control must never navigate away from an unsaved form.
installDocumentDropGuard();

// Page-specific modules load only where their markup is present. Module scripts run after parsing,
// so the markers are already in the DOM here.
const hasMarker = (selector) => document.querySelector(selector) !== null;

// Alpine components must be registered before Alpine.start(), so their imports are awaited below.
const pageComponents = [
    ['[x-data^="customizationForm"]', () => Promise.all([import('./regional-sample'), import('./customization-form')])
        .then(([, module]) => Alpine.data('customizationForm', module.customizationForm))],
    ['[x-data^="notificationPreferencesForm"]', () => import('./notification-preferences')
        .then((module) => Alpine.data('notificationPreferencesForm', module.notificationPreferencesForm))],
    ['[x-data^="supplierAuditForm"]', () => import('./supplier-audit-form')
        .then((module) => Alpine.data('supplierAuditForm', module.supplierAuditForm))],
    ['[x-data^="paymentVoucherForm"]', () => import('./payment-voucher-form')
        .then((module) => Alpine.data('paymentVoucherForm', module.paymentVoucherForm))],
    ['[x-data^="psiForm"]', () => import('./psi-form')
        .then((module) => Alpine.data('psiForm', module.psiForm))],
    ['[x-data^="gaClaimForm"]', () => import('./ga-claim-form')
        .then((module) => Alpine.data('gaClaimForm', module.gaClaimForm))],
    ['[x-data^="gaSettlementForm"]', () => import('./ga-claim-form')
        .then((module) => Alpine.data('gaSettlementForm', module.gaSettlementForm))],
    ['[x-data^="vendorChangeForm"], [x-data^="vendorBankChangeForm"]', () => import('./vendor-change-form')
        .then((module) => {
            Alpine.data('vendorChangeForm', module.vendorChangeForm);
            Alpine.data('vendorBankChangeForm', module.vendorBankChangeForm);
        })],
    ['[x-data^="adminMenuAccess"]', () => import('./pages/admin-menu-access')
        .then((module) => Alpine.data('adminMenuAccess', module.adminMenuAccess))],
    ['[x-data^="profileAvatarForm"]', () => import('./profile-avatar-cropper')
        .then((module) => Alpine.data('profileAvatarForm', module.profileAvatarForm))],
].filter(([selector]) => hasMarker(selector)).map(([, load]) => load());

// Calendars initialize asynchronously (the engine itself is lazy), so this module loads on demand.
// Until it does, this stand-in serves later callers such as server-tab swaps; calendar.js replaces it.
const CALENDAR_SELECTOR = '[data-adasi-date-picker], [data-adasi-date-range]';
let calendarModule = null;
const loadCalendars = () => (calendarModule ??= import('./calendar').then(async (module) => {
    await module.bootAdasiCalendars();
    return module;
}));
window.AdasiCalendar = Object.freeze({
    initialize: (root = document) => {
        if (root?.matches?.(CALENDAR_SELECTOR) || root?.querySelector?.(CALENDAR_SELECTOR)) {
            loadCalendars().then((module) => module.initializeAdasiCalendars(root));
        }
    },
    // Nothing can be open or need a reset before the module has loaded.
    reset: () => {},
    closeActive: () => {},
});

const FILTER_BAR_SELECTOR = '[data-adasi-filter-bar]';
let filterBarModule = null;
const loadFilterBar = () => (filterBarModule ??= import('./filter-bar'));
window.AdasiFilterBar = Object.freeze({
    bindLive: (container, options = {}) => loadFilterBar().then((module) => module.bindLive(container, options)),
    sync: (container) => (filterBarModule ? filterBarModule.then((module) => module.sync(container)) : Promise.resolve()),
    reset: (container) => (filterBarModule ? filterBarModule.then((module) => module.reset(container)) : Promise.resolve()),
});

const ADVANCED_EXPORT_SELECTOR = '[data-advanced-export], [data-format-export-form]';
let advancedExportModule = null;
const loadAdvancedExport = () => (advancedExportModule ??= import('./advanced-export'));
window.AdasiAdvancedExport = Object.freeze({
    initialize: (root = document) => {
        if (root?.matches?.(ADVANCED_EXPORT_SELECTOR) || root?.querySelector?.(ADVANCED_EXPORT_SELECTOR)) {
            loadAdvancedExport().then((module) => module.bootAdvancedExports(root));
        }
    },
});

const AG_GRID_SELECTOR = '[data-adasi-ag-grid]';
let agGridModule = null;
const loadAgGrid = () => (agGridModule ??= import('./grid/adasi-ag-grid'));

const ARRIVAL_CALENDAR_SELECTOR = '[data-arrival-calendar-workspace]';
let arrivalCalendarPromise = null;
let arrivalCalendarResolved = null;
const loadArrivalCalendar = () => (arrivalCalendarPromise ??= import('./arrival-calendar')
    .then((module) => {
        arrivalCalendarResolved = module;
        return module;
    })
    .catch((err) => {
        arrivalCalendarPromise = null;
        throw err;
    }));

const CHART_CANVAS_SELECTOR = '[data-adasi-chart], [data-adasi-analytics-chart], [data-adasi-chart-dialog]';
const ANALYTICS_CHART_SELECTOR = '[data-adasi-analytics-chart]';
let chartJsRuntimePromise = null;
let analyticsChartsPromise = null;
const loadChartJsRuntime = () => (chartJsRuntimePromise ??= import('./charts/chartjs-runtime')
    .then((module) => module.ensureChartJs())
    .catch(() => {
        chartJsRuntimePromise = null;
        return null;
    }));
const loadAnalyticsCharts = () => (analyticsChartsPromise ??= import('./charts/index'));
window.AdasiLoadChartJs = () => (typeof window.Chart === 'function' ? Promise.resolve(window.Chart) : loadChartJsRuntime());
window.AdasiAgGrid = Object.freeze({
    create: (container, options = {}) => loadAgGrid().then((module) => module.createAdasiAgGrid(container, options)),
    boot: (root = document) => {
        if (root?.matches?.(AG_GRID_SELECTOR) || root?.querySelector?.(AG_GRID_SELECTOR)) {
            return loadAgGrid().then((module) => module.bootAdasiAgGrids(root));
        }
        return Promise.resolve([]);
    },
    initialize: (root = document) => {
        if (root?.matches?.(AG_GRID_SELECTOR) || root?.querySelector?.(AG_GRID_SELECTOR)) {
            return loadAgGrid().then((module) => module.bootAdasiAgGrids(root));
        }
        return Promise.resolve([]);
    },
    get: () => null,
    destroy: () => {},
    getAll: () => [],
});

const embedReadiness = bootEmbedReadiness(window);

// A failed chunk only leaves its own component unregistered; the shell and toasts still start.
if (pageComponents.length) {
    pageComponents.forEach((componentPromise) => embedReadiness?.trackPromise?.(componentPromise));
    await Promise.allSettled(pageComponents);
}

let workspaceShellBootPromise = null;

const ensureWorkspaceShell = () => {
    if (window.AdasiWorkspaceShell) {
        return Promise.resolve(window.AdasiWorkspaceShell);
    }
    if (document.documentElement.dataset.workspaceShell !== 'true') {
        return Promise.resolve(null);
    }
    if (!workspaceShellBootPromise) {
        workspaceShellBootPromise = import('./workspace-shell')
            .then((module) => module.bootWorkspaceShell())
            .catch(() => null);
    }
    return workspaceShellBootPromise;
};

window.AdasiNavigateUrl = (url, options = {}) => navigateInWorkspaceOrTop(url, {
    win: window,
    ensureShell: ensureWorkspaceShell,
    ...options,
});
window.AdasiDrillNavigate = (url, options = {}) => navigateDrillInWorkspaceOrTop(url, {
    win: window,
    ensureShell: ensureWorkspaceShell,
    ...options,
});
window.AdasiResolveEmbedNavigation = (url) => resolveEmbedSafeNavigation(url, window);

const toastCenterOptions = {
    navigateUrl: (url) => navigateInWorkspaceOrTop(url, {
        win: window,
        ensureShell: ensureWorkspaceShell,
    }),
    flushQueue: false,
};
const isWorkspaceEmbedFrame = document.documentElement.dataset.workspaceEmbed === 'true'
    && window.self !== window.top;
let toastCenter = null;

if (!isWorkspaceEmbedFrame) {
    toastCenter = registerToastCenter(Alpine, toastCenterOptions);
}

window.AdasiQuickFlow = Object.freeze({
    isEnabled(trigger = null, actionKey = null) {
        if (trigger instanceof Element && trigger.dataset?.quickFlow === 'true') {
            return true;
        }
        try {
            const accountId = document.querySelector('meta[name="user-id"]')?.content?.trim();
            const key = accountId ? `adasi.quick_flow.${accountId}` : 'adasi.quick_flow';
            const raw = window.localStorage.getItem(key);
            if (raw !== null) {
                if (raw === 'true' || raw === '1') return true;
                if (raw === 'false' || raw === '0') return false;
                const parsed = JSON.parse(raw);
                if (typeof parsed === 'boolean') return parsed;
                if (parsed && typeof parsed === 'object') {
                    return actionKey ? Boolean(parsed[actionKey] ?? parsed.enabled) : Boolean(parsed.enabled);
                }
                return false;
            }
        } catch {
            // Fall back to server-delivered document dataset when localStorage is blocked.
        }

        return document.documentElement.dataset.quickFlow === 'true';
    },
});

if (document.documentElement.dataset.workspaceEmbed === 'true') {
    if (window.self === window.top) {
        try {
            const cleanUrl = new URL(window.location.href);
            cleanUrl.searchParams.delete('_embed');
            window.location.replace(cleanUrl.toString());
        } catch {}
    } else {
        await import('./workspace-embed-bridge').then((module) => module.bootWorkspaceEmbedBridge());
    }
}

if (toastCenter) {
    toastCenter.flushQueue();
} else if (window.AdasiToast && Array.isArray(window.__adasiToastQueue) && window.__adasiToastQueue.length > 0) {
    window.__adasiToastQueue.splice(0).forEach((options) => window.AdasiToast.show(options));
} else if (!window.AdasiToast) {
    registerToastCenter(Alpine, { ...toastCenterOptions, flushQueue: true });
}

Alpine.data('adasiShell', () => ({
    desktopCollapsed: window.__adasiSidebarInitialCollapsed === true,
    mobileOpen: false,
    viewportIsDesktop: false,
    sidebarReturnFocus: null,
    viewportQuery: null,
    menuSearchQuery: '',
    menuSearchMatchCount: null,
    menuSearchStatusText: '',
    sidebarSplitterController: null,
    sidebarTreeController: null,
    locatedItemTimer: 0,
    _onViewportChange: null,
    _onPageShow: null,

    get sidebarIsExpanded() {
        return this.viewportIsDesktop ? !this.desktopCollapsed : this.mobileOpen;
    },

    get sidebarAriaExpanded() {
        return this.viewportIsDesktop ? (!this.desktopCollapsed).toString() : this.mobileOpen.toString();
    },

    get sidebarToggleIconClass() {
        return this.sidebarIsExpanded ? 'is-expanded' : 'is-collapsed';
    },

    get sidebarClass() {
        return { collapsed: this.desktopCollapsed, show: this.mobileOpen };
    },

    get mobileOverlayClass() {
        return { show: this.mobileOpen };
    },

    get mainWrapperClass() {
        return { expanded: this.desktopCollapsed };
    },

    get sidebarDataState() {
        return this.viewportIsDesktop
            ? (this.desktopCollapsed ? 'collapsed' : 'expanded')
            : (this.mobileOpen ? 'open' : 'closed');
    },

    get sidebarAriaHidden() {
        return this.viewportIsDesktop ? 'false' : (!this.mobileOpen).toString();
    },

    get sidebarIsInert() {
        return !this.viewportIsDesktop && !this.mobileOpen;
    },

    get sidebarRoleAttr() {
        return (!this.viewportIsDesktop && this.mobileOpen) ? 'dialog' : null;
    },

    get sidebarAriaModal() {
        return (!this.viewportIsDesktop && this.mobileOpen) ? 'true' : null;
    },

    get searchInputTabIndex() {
        return (this.viewportIsDesktop && this.desktopCollapsed) ? '-1' : '0';
    },

    get hasMenuSearchQuery() {
        return this.menuSearchQuery.trim().length > 0;
    },

    get hasMenuSearchNoResults() {
        return this.menuSearchQuery.trim().length > 0 && this.menuSearchMatchCount === 0;
    },

    get splitterHidden() {
        return !this.viewportIsDesktop;
    },

    get splitterAriaDisabled() {
        return !this.viewportIsDesktop ? 'true' : 'false';
    },

    get splitterTabIndex() {
        return this.viewportIsDesktop ? '0' : '-1';
    },

    requestSidebarToggle(event) {
        this.$dispatch('ui-sidebar-toggle', { trigger: event?.currentTarget || this.$el });
    },

    handleSidebarToggleEvent(event) {
        this.toggleSidebar(event?.detail?.trigger);
    },

    handleSidebarLocateEvent(event) {
        this.locateSidebarItem(event?.detail || {});
    },

    closeMobileSidebarNoFocus() {
        this.closeMobileSidebar(false);
    },

    closeMobileSidebarDefault() {
        this.closeMobileSidebar(true);
    },

    syncBodyNavOpen() {
        document.body.classList.toggle('ui-nav-open', Boolean(this.mobileOpen));
    },

    handleSidebarClick(event) {
        if (!this.viewportIsDesktop && event?.target?.closest?.('a[href]')) {
            this.closeMobileSidebar(false);
        }
    },

    get sidebarToggleLabel() {
        if (this.viewportIsDesktop) {
            return this.desktopCollapsed
                ? t('js.sidebar.expand')
                : t('js.sidebar.collapse');
        }

        return this.mobileOpen
            ? t('js.sidebar.close_menu')
            : t('js.sidebar.open_menu');
    },

    init() {
        this.viewportQuery = window.matchMedia('(min-width: 992px)');
        this.syncViewport();
        this.initSidebarSplitter();
        this.initSidebarTree();
        this.$nextTick(() => window.requestAnimationFrame(() => {
            document.documentElement.dataset.sidebarMotionReady = 'true';
        }));
        this._onViewportChange = () => this.syncViewport();
        this._onPageShow = () => this.syncViewport();
        this.viewportQuery.addEventListener('change', this._onViewportChange);
        window.addEventListener('pageshow', this._onPageShow, { passive: true });
    },

    destroy() {
        if (this.locatedItemTimer) {
            window.clearTimeout(this.locatedItemTimer);
            this.locatedItemTimer = 0;
        }
        if (this._onViewportChange) {
            this.viewportQuery?.removeEventListener('change', this._onViewportChange);
            this._onViewportChange = null;
        }
        if (this._onPageShow) {
            window.removeEventListener('pageshow', this._onPageShow);
            this._onPageShow = null;
        }
        if (this.mobileOpen) {
            this.mobileOpen = false;
            syncMobileSidebarDrawerModality({
                sidebarEl: document.getElementById('sidebar'),
                isOpen: false,
                isDesktop: this.viewportIsDesktop,
                restoreFocus: false,
                modality: window.AdasiOverlayModality,
            });
        }
        this.sidebarSplitterController?.destroy?.();
        this.sidebarSplitterController = null;
        this.sidebarTreeController?.destroy?.();
        this.sidebarTreeController = null;
    },

    initSidebarTree() {
        if (this.sidebarTreeController || document.documentElement.dataset.workspaceEmbed === 'true') {
            return;
        }

        const sidebarEl = document.getElementById('sidebar');
        if (!sidebarEl) {
            return;
        }

        this.sidebarTreeController = bindSidebarTree({
            sidebarEl,
            isRailActive: () => this.viewportIsDesktop && this.desktopCollapsed,
            onSearchStateChange: ({ matchCount, statusText }) => {
                this.menuSearchMatchCount = matchCount;
                this.menuSearchStatusText = statusText;
            },
        });
    },

    initSidebarSplitter() {
        if (this.sidebarSplitterController || document.documentElement.dataset.workspaceEmbed === 'true') {
            return;
        }

        const sidebarEl = document.getElementById('sidebar');
        const splitterEl = sidebarEl?.querySelector('[data-sidebar-splitter]')
            || document.querySelector('[data-sidebar-splitter]');
        const liveRegionEl = sidebarEl?.querySelector('[data-sidebar-resize-live]');
        if (!sidebarEl || !splitterEl) {
            return;
        }

        const valueTemplate = liveRegionEl?.dataset.valueTemplate || ':width px';
        const announcementTemplate = liveRegionEl?.dataset.announcementTemplate || 'Sidebar width :width px';
        const resetAnnouncement = liveRegionEl?.dataset.resetText || 'Sidebar width reset to default (256 px)';
        const collapsedAnnouncement = liveRegionEl?.dataset.collapsedText || 'Sidebar collapsed (64 px)';

        this.sidebarSplitterController = bindSidebarSplitter({
            splitterEl,
            sidebarEl,
            rootEl: document.documentElement,
            windowRef: window,
            getCollapsed: () => this.desktopCollapsed,
            setCollapsed: (collapsed, { persist = false } = {}) => {
                const nextCollapsed = Boolean(collapsed);
                const changed = this.desktopCollapsed !== nextCollapsed;
                this.desktopCollapsed = nextCollapsed;
                if (persist) {
                    this.storeDesktopSidebarState();
                }
                if (changed || document.documentElement.dataset.sidebarCollapsed !== String(this.viewportIsDesktop && nextCollapsed)) {
                    const isCollapsedDesktop = this.viewportIsDesktop && nextCollapsed;
                    document.documentElement.dataset.sidebarCollapsed = String(isCollapsedDesktop);
                    if (isCollapsedDesktop && this.menuSearchQuery) {
                        this.menuSearchQuery = '';
                        this.sidebarTreeController?.clearSearch?.();
                    }
                    this.syncSidebarTooltips();
                    this.sidebarTreeController?.closeFlyout?.({ restoreFocus: false });
                    this.sidebarTreeController?.syncRailPresentation?.();
                }
            },
            getIsDesktop: () => this.viewportIsDesktop,
            readStoredWidth: () => window.AdasiSidebarPreferences?.readWidth?.() ?? null,
            writeStoredWidth: (width) => window.AdasiSidebarPreferences?.writeWidth?.(width),
            formatValueText: (width) => valueTemplate.replace(':width', String(width)),
            formatAnnouncement: (width) => announcementTemplate.replace(':width', String(width)),
            resetAnnouncement,
            collapsedAnnouncement,
            liveRegionEl,
        });
    },

    syncViewport() {
        const wasDesktop = this.viewportIsDesktop;
        this.viewportIsDesktop = this.viewportQuery?.matches
            ?? window.matchMedia('(min-width: 992px)').matches;

        if (this.viewportIsDesktop) {
            this.mobileOpen = false;
            if (!wasDesktop) this.desktopCollapsed = this.readStoredSidebarState();
        } else {
            this.desktopCollapsed = false;
        }

        this.applySidebarState();
        syncMobileSidebarDrawerModality({
            sidebarEl: document.getElementById('sidebar'),
            isOpen: !this.viewportIsDesktop && this.mobileOpen,
            isDesktop: this.viewportIsDesktop,
            restoreFocus: false,
            modality: window.AdasiOverlayModality,
        });
    },

    readStoredSidebarState() {
        try {
            return window.AdasiSidebarPreferences?.read() === true;
        } catch (error) {
            return false;
        }
    },

    storeDesktopSidebarState() {
        try {
            window.AdasiSidebarPreferences?.write(this.desktopCollapsed);
        } catch (error) {
            // Storage can be unavailable in restricted browser contexts.
        }
    },

    applySidebarState() {
        const isCollapsedDesktop = this.viewportIsDesktop && this.desktopCollapsed;
        document.documentElement.dataset.sidebarCollapsed = String(isCollapsedDesktop);
        if (isCollapsedDesktop && this.menuSearchQuery) {
            this.menuSearchQuery = '';
            this.sidebarTreeController?.clearSearch?.();
        }
        this.syncSidebarTooltips();
        this.sidebarSplitterController?.sync?.();
        this.sidebarTreeController?.closeFlyout?.({ restoreFocus: false });
        this.sidebarTreeController?.syncRailPresentation?.();
    },

    syncSidebarTooltips() {
        this.$nextTick(() => window.requestAnimationFrame(() => {
            window.AdasiTooltip?.syncSidebarState?.(this.viewportIsDesktop && this.desktopCollapsed, document);
        }));
    },

    toggleSidebar(trigger = null) {
        if (this.viewportIsDesktop) {
            this.desktopCollapsed = !this.desktopCollapsed;
            this.storeDesktopSidebarState();
            this.applySidebarState();
            return;
        }

        const sidebarEl = document.getElementById('sidebar');
        if (!this.mobileOpen) {
            const invoker = trigger instanceof HTMLElement
                ? trigger
                : (document.activeElement || document.querySelector('.sidebar-toggle--mobile'));
            this.sidebarReturnFocus = invoker;
            this.mobileOpen = true;
            syncMobileSidebarDrawerModality({
                sidebarEl,
                isOpen: true,
                isDesktop: false,
                triggerEl: invoker,
                modality: window.AdasiOverlayModality,
            });
            this.$nextTick(() => document.querySelector('#sidebar .sidebar-menu a[href], #sidebar .sidebar-menu button.sidebar-tree__trigger')?.focus());
        } else {
            this.closeMobileSidebar(true);
        }
    },

    closeMobileSidebar(restoreFocus = true) {
        if (!this.viewportIsDesktop && this.mobileOpen) {
            this.mobileOpen = false;
            const sidebarEl = document.getElementById('sidebar');
            syncMobileSidebarDrawerModality({
                sidebarEl,
                isOpen: false,
                isDesktop: false,
                restoreFocus: Boolean(restoreFocus),
                modality: window.AdasiOverlayModality,
            });
            if (restoreFocus && (!this.sidebarReturnFocus || this.sidebarReturnFocus.isConnected === false)) {
                this.$nextTick(() => document.querySelector('.sidebar-toggle--mobile')?.focus?.());
            }
        }
    },

    activateSidebarSearch() {
        if (this.viewportIsDesktop && this.desktopCollapsed) {
            this.desktopCollapsed = false;
            this.storeDesktopSidebarState();
            this.applySidebarState();
        }
        this.$nextTick(() => document.getElementById('sidebarMenuSearch')?.focus());
    },

    filterSidebarMenu() {
        if (this.sidebarTreeController) {
            this.sidebarTreeController.filter(this.menuSearchQuery);
            return;
        }

        const nav = document.querySelector('#sidebar .sidebar-menu');
        if (!nav) return;

        const q = String(this.menuSearchQuery || '').trim().toLowerCase();
        let matchCount = 0;
        let currentHeading = null;
        let currentHeadingText = '';
        let headingHasMatch = false;

        const finalizeHeading = () => {
            if (currentHeading) {
                currentHeading.hidden = Boolean(q) && !headingHasMatch;
            }
        };

        for (const child of nav.children) {
            if (child.classList.contains('sidebar-heading')) {
                finalizeHeading();
                currentHeading = child;
                currentHeadingText = (child.textContent || '').trim().toLowerCase();
                headingHasMatch = false;
                continue;
            }

            if (child.matches('a.sidebar-link')) {
                const labelText = (
                    child.querySelector('.sidebar-link-label')?.textContent
                    || child.getAttribute('aria-label')
                    || child.textContent
                    || ''
                ).trim().toLowerCase();
                const matches = !q || labelText.includes(q) || currentHeadingText.includes(q);
                child.hidden = !matches;
                if (matches) {
                    matchCount += 1;
                    headingHasMatch = true;
                }
            }
        }
        finalizeHeading();

        this.menuSearchMatchCount = q ? matchCount : null;
        const liveEl = nav.querySelector('[data-sidebar-search-live]');
        if (!q) {
            this.menuSearchStatusText = '';
        } else if (matchCount === 0) {
            this.menuSearchStatusText = liveEl?.dataset.emptyText || '';
        } else {
            const tpl = liveEl?.dataset.resultsTemplate || ':count';
            this.menuSearchStatusText = tpl.replace(':count', String(matchCount));
        }
    },

    clearMenuSearch(event = null) {
        if (!this.menuSearchQuery) return;
        event?.preventDefault?.();
        event?.stopPropagation?.();
        this.menuSearchQuery = '';
        if (this.sidebarTreeController) {
            this.sidebarTreeController.clearSearch();
        } else {
            this.filterSidebarMenu();
        }
        this.$nextTick(() => document.getElementById('sidebarMenuSearch')?.focus());
    },

    locateSidebarItem({ targetEl = null, returnFocus = null } = {}) {
        this.sidebarTreeController?.closeFlyout?.({ restoreFocus: false });

        if (this.viewportIsDesktop && this.desktopCollapsed) {
            this.desktopCollapsed = false;
            this.storeDesktopSidebarState();
            this.applySidebarState();
        } else if (!this.viewportIsDesktop && !this.mobileOpen) {
            const invoker = returnFocus instanceof HTMLElement
                ? returnFocus
                : (document.activeElement || document.querySelector('.sidebar-toggle--mobile'));
            this.sidebarReturnFocus = invoker;
            this.mobileOpen = true;
            syncMobileSidebarDrawerModality({
                sidebarEl: document.getElementById('sidebar'),
                isOpen: true,
                isDesktop: false,
                triggerEl: invoker,
                modality: window.AdasiOverlayModality,
            });
        }

        if (this.menuSearchQuery) {
            this.menuSearchQuery = '';
            this.filterSidebarMenu();
        }

        if (!(targetEl instanceof HTMLElement)) {
            return;
        }

        this.sidebarTreeController?.revealTarget?.(targetEl);

        if (this.locatedItemTimer) {
            window.clearTimeout(this.locatedItemTimer);
            this.locatedItemTimer = 0;
        }

        this.$nextTick(() => window.requestAnimationFrame(() => {
            document.querySelectorAll('#sidebar a.sidebar-link.is-located').forEach((el) => {
                el.classList.remove('is-located');
            });
            targetEl.classList.add('is-located');
            try {
                const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches;
                targetEl.scrollIntoView({
                    block: 'center',
                    inline: 'nearest',
                    behavior: reduced ? 'auto' : 'smooth',
                });
            } catch {
                // Ignore scrollIntoView errors in synthetic DOM environments.
            }
            targetEl.focus({ preventScroll: true });
            this.locatedItemTimer = window.setTimeout(() => {
                targetEl.classList.remove('is-located');
                this.locatedItemTimer = 0;
            }, 3200);
        }));
    },
}));

Alpine.start();
bootAdasiSelects(document);
bootTableScrollHints(document);
window.AdasiCalendar.initialize(document);

window.AdasiDismissDropdowns = (exceptToggle = null, options = {}) => {
    window.AdasiDropdown?.dismissAll?.(exceptToggle, document);
    window.AdasiSelect?.closeAll?.(null, document);
    if (!options?.keepSidebarFlyout) {
        window.dispatchEvent(new CustomEvent('ui-sidebar-flyout-dismiss'));
    }
};

document.addEventListener('pointerdown', (event) => {
    const openMenus = document.querySelectorAll('[data-ui-dropdown-menu]:popover-open, .dropdown-menu:popover-open, [data-ui-dropdown-menu].show, .dropdown-menu.show');
    if (!openMenus.length) return;

    const target = event.target instanceof Element ? event.target : event.target?.parentElement;
    openMenus.forEach((menu) => {
        const id = menu.id;
        const escapedId = id && typeof CSS !== 'undefined' && CSS.escape ? CSS.escape(id) : id;
        const trigger = escapedId
            ? document.querySelector(`[popovertarget="${escapedId}"], [data-ui-dropdown-trigger][aria-controls="${escapedId}"]`)
            : null;
        if (target && (menu.contains(target) || trigger?.contains(target))) return;
        window.AdasiDropdown?.hide?.(menu, document);
    });
}, true);

const bootImports = () => {
    if (hasMarker('[data-exchange-rates-workspace]')) import('./exchange-rates').then(module => module.bootExchangeRates());
    if (document.querySelector('[data-local-import]')) import('./local-procurement-import');
    if (document.querySelector('[data-gr-table]')) {
        const grTableImport = import('./local-po-gr-table').then(module => module.bootLocalPoGrTable());
        embedReadiness?.trackPromise?.(grTableImport);
    }
    if (hasMarker(ADVANCED_EXPORT_SELECTOR)) window.AdasiAdvancedExport.initialize(document);
    if (hasMarker('[data-dashboard-audience] [data-editor-config]')) import('./dashboard-editor');
    if (hasMarker('[data-quotation-form-export]')) import('./quotation-form-export');
    if (hasMarker('[data-quotation-deadline], [data-quotation-deadline-dialog]')) import('./quotation-deadline').then(module => module.bootQuotationDeadlines(document));
    if (hasMarker('[data-quotation-availability-guard]')) import('./quotation-availability-guard').then(module => module.initQuotationAvailabilityGuards());
    if (hasMarker('[data-pr-form-export]')) import('./pr-form-export');
    if (hasMarker('#prFormTotals')) import('./pr-totals-sync');
    if (hasMarker('[data-po-detail-config]')) {
        const poDetailImport = import('./po-detail').then(module => module.bootPoDetail(document));
        embedReadiness?.trackPromise?.(poDetailImport);
    }
    if (hasMarker('[data-grouped-amount]')) import('./grouped-amount-input').then(module => module.bootGroupedAmountInputs(document));
    if (hasMarker('[data-po-document-upload]')) import('./po-document-upload').then(module => module.bootPoDocumentUploads());
    if (hasMarker('[data-invoice-pdf-reading]')) import('./invoice-pdf-suggestions').then(module => module.bootInvoicePdfSuggestions(document));
    if (hasMarker('[data-print-preview]')) import('./print-preview').then(module => module.bootPrintPreview(document));
    if (hasMarker('[data-grid-record-detail]')) import('./grid/record-detail-page').then(module => module.bootGridRecordDetail(document));
    if (hasMarker('[data-adasi-time-picker]')) import('./time-picker').then(module => module.bootTimePickers(document));
    if (hasMarker('[data-adasi-matrix]')) import('./grid/adasi-matrix-grid').then(module => module.bootAdasiMatrixGrids(document));
    if (hasMarker('[data-quotation-entry-config]')) import('./quotation-entry-form').then(module => module.bootQuotationEntryForm());
    if (hasMarker('#interSupplierConfig')) import('./inter-supplier-comparison').then(module => module.bootInterSupplierComparison(document));
    if (hasMarker('[data-comparison-toolbar], [data-comparison-zoom-display]')) import('./comparison-flush').then(module => module.bootComparisonFlush());
    if (hasMarker('[data-inter-comparison-matrix], [data-inter-award-form]')) import('./inter-supplier-offer-grid').then(module => module.bootInterSupplierOfferGrid(document));
    if (hasMarker('[data-supplier-audit-assign]')) import('./supplier-audit-assign').then(module => module.bootSupplierAuditAssign(document));
    if (hasMarker('[data-group-toggle]')) import('./table-group-toggles').then(module => module.bootGroupToggles(document));
    if (hasMarker('[data-range-select]')) import('./checkbox-range-select').then(module => module.bootCheckboxRangeSelect(document));
    if (hasMarker(FILTER_BAR_SELECTOR)) loadFilterBar();
    if (hasMarker(AG_GRID_SELECTOR)) {
        const agGridImport = loadAgGrid().then((module) => module.bootAdasiAgGrids(document));
        embedReadiness?.trackPromise?.(agGridImport);
    }
    if (hasMarker('[data-pr-items-preview-drawer]')) import('./grid/adasi-pr-items-preview').then(module => module.bootPrItemsPreviewDrawers(document));
    if (hasMarker('[data-workbench-360]')) import('./workbench-360').then(module => module.bootWorkbench360(document));
    if (hasMarker('[data-dashboard-audience], [data-workbench-360], meta[name="adasi-telemetry-enabled"][content="1"]')) {
        import('./observability/index').then((module) => module.bootDashboardObservability(document));
    }
    if (hasMarker(CHART_CANVAS_SELECTOR)) loadChartJsRuntime();
    if (hasMarker(ANALYTICS_CHART_SELECTOR)) loadAnalyticsCharts().then((module) => module.bootAnalyticsCharts(document));
    if (hasMarker('[data-adasi-chart-dialog]')) import('./chart-dialog').then(module => module.bootChartDialogs(document));
    if (hasMarker('[data-pr-infor-form]')) import('./pr-infor-form').then(module => module.bootPrInforForm(document));
    if (hasMarker('[data-record-workspace]')) {
        const recordWorkspaceImport = import('./record-workspace').then(module => module.bootRecordWorkspaces(document));
        embedReadiness?.trackPromise?.(recordWorkspaceImport);
    }
    if (hasMarker('[data-negotiation-workspace]')) {
        const negotiationWorkspaceImport = import('./negotiation/workspace').then(module => module.bootNegotiationWorkspaces(document));
        embedReadiness?.trackPromise?.(negotiationWorkspaceImport);
    }
    if (hasMarker('[data-negotiation-drawer]')) {
        if (!window.AdasiNegotiationDrawerReady) {
            window.AdasiNegotiationDrawerReady = import('./negotiation/drawer');
            document.dispatchEvent(new Event('adasi:negotiation-drawer-ready'));
        }
    }
    if (hasMarker('[data-qc-inspection-form]')) {
        const qcInspectionFormImport = import('./qc-inspection-form').then(module => module.bootQcInspectionForm(document));
        embedReadiness?.trackPromise?.(qcInspectionFormImport);
    }
    if (hasMarker('[data-finance-invoice-verification]')) import('./finance-invoice-verification').then(module => module.bootFinanceInvoiceVerification(document));
    if (hasMarker(ARRIVAL_CALENDAR_SELECTOR)) loadArrivalCalendar().then(module => module.bootArrivalCalendars(document)).catch(() => null);
    if (hasMarker('[data-ui-browse-field], [data-ui-lookup-modal]')) import('./lookup-modal').then(module => module.bootLookupFields(document));
    if (hasMarker('[data-security-password-form]')) import('./security-password-form').then(module => module.bootSecurityPasswordForm(document));
    if (hasMarker('form[data-login-splash-form]')) import('./auth-login-splash').then(module => module.bootAuthLoginSplashForms());
    if (!isWorkspaceEmbedFrame && hasMarker('[data-shell-right-rail], [data-shell-statusbar]')) {
        import('./shell-chrome/index').then((module) => module.bootShellChrome());
    }
};

document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    if (!target) return;

    const openDialogTrigger = target.closest('[data-open-ui-dialog]');
    if (openDialogTrigger && openDialogTrigger.dataset.openUiDialog) {
        openDialogTrigger.focus?.({ preventScroll: true });
        window.dispatchEvent(new CustomEvent('open-ui-dialog', { detail: openDialogTrigger.dataset.openUiDialog }));
        return;
    }

    const closeDialogTrigger = target.closest('[data-close-ui-dialog]');
    if (closeDialogTrigger && closeDialogTrigger.dataset.closeUiDialog) {
        window.dispatchEvent(new CustomEvent('close-ui-dialog', { detail: closeDialogTrigger.dataset.closeUiDialog }));
        return;
    }

    const link = target.closest('a[data-drill-link]');
    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
    }
    const rawHref = link.getAttribute('href');
    if (!rawHref) return;
    const href = rawHref.trim();
    if (!href || href.startsWith('//') || !isSameOriginUrl(href, window.location.origin)) return;
    event.preventDefault();
    window.AdasiDrillNavigate?.(href, {
        label: link.dataset.drillLabel || link.textContent?.trim() || '',
        replaceAtChildDepth: link.dataset.drillReplace !== 'false',
    });
});

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => {
        bootImports();
    });
} else {
    bootImports();
}

// Server-tab fragments (e.g. annual exchange-rate matrix, vs-best comparison)
// replace their content after first boot; clean up old AG Grids before swap and
// boot newly injected matrix / AG Grids after swap.
document.addEventListener('adasi:server-tabs:before-swap', (event) => {
    const root = event.target instanceof Element ? event.target : null;
    if (!root) return;
    if (window.AdasiAgGrid) {
        root.querySelectorAll(AG_GRID_SELECTOR).forEach((el) => window.AdasiAgGrid.destroy(el));
    }
    if (window.AdasiAnalyticsCharts?.destroy) {
        root.querySelectorAll(ANALYTICS_CHART_SELECTOR).forEach((el) => window.AdasiAnalyticsCharts.destroy(el));
    }
    const arrivalCalendars = Array.from(root.querySelectorAll(ARRIVAL_CALENDAR_SELECTOR));
    if (arrivalCalendars.length > 0) {
        if (arrivalCalendarResolved) {
            arrivalCalendarResolved.destroyArrivalCalendars(arrivalCalendars);
        } else if (arrivalCalendarPromise) {
            arrivalCalendarPromise.then((module) => module.destroyArrivalCalendars(arrivalCalendars)).catch(() => null);
        }
    }
});

document.addEventListener('adasi:server-tabs:updated', (event) => {
    const root = event.target instanceof Element ? event.target : null;
    if (root?.querySelector('[data-adasi-matrix]')) import('./grid/adasi-matrix-grid').then(module => module.bootAdasiMatrixGrids(root));
    if (root?.querySelector(ARRIVAL_CALENDAR_SELECTOR)) loadArrivalCalendar().then(module => module.bootArrivalCalendars(root)).catch(() => null);
    if (root?.querySelector(AG_GRID_SELECTOR)) loadAgGrid().then((module) => module.bootAdasiAgGrids(root));
    // A swapped fragment may carry its own <x-export.advanced-modal> + grid export menu; boot is idempotent per root.
    window.AdasiAdvancedExport.initialize(root);
    if (root?.querySelector('[data-ui-browse-field], [data-ui-lookup-modal]')) import('./lookup-modal').then(module => module.bootLookupFields(root));
    if (root?.querySelector('#interSupplierConfig')) import('./inter-supplier-comparison').then(module => module.bootInterSupplierComparison(document));
    if (root?.querySelector('[data-comparison-toolbar], [data-comparison-zoom-display]')) import('./comparison-flush').then(module => module.bootComparisonFlush());
    if (root?.querySelector('[data-inter-comparison-matrix], [data-inter-award-form]')) import('./inter-supplier-offer-grid').then(module => module.bootInterSupplierOfferGrid(document));
    // Price Comparison tabs swap one 360 workbench (and its chart dialog) for another.
    if (root?.querySelector('[data-workbench-360]')) import('./workbench-360').then(module => module.bootWorkbench360(root));
    if (root?.querySelector(CHART_CANVAS_SELECTOR)) loadChartJsRuntime();
    if (root?.querySelector(ANALYTICS_CHART_SELECTOR)) loadAnalyticsCharts().then((module) => module.bootAnalyticsCharts(root));
    if (root?.querySelector('[data-adasi-chart-dialog]')) import('./chart-dialog').then(module => module.bootChartDialogs(root));
    if (root?.querySelector('[data-record-workspace]')) import('./record-workspace').then(module => module.bootRecordWorkspaces(root));
    if (root?.querySelector('[data-finance-invoice-verification]')) import('./finance-invoice-verification').then(module => module.bootFinanceInvoiceVerification(root));
});

// Registered last so the synchronous DOM-ready work above completes first.
// Optional imports and network requests do not gate core readiness.
const acknowledgeAuthSplashCore = () => {
    if (document.documentElement.dataset.workspaceShell === 'true') {
        ensureWorkspaceShell()
            .then((shell) => shell?.whenInitialFrameReady?.())
            .catch(() => null)
            .finally(() => {
                queueMicrotask(() => Alpine.nextTick(() => window.AdasiAuthSplash?.markCoreReady()));
            });
        return;
    }

    // The microtask runs after synchronous DOM-ready listeners, including
    // handlers registered later in the parsed document. Alpine settles next.
    queueMicrotask(() => Alpine.nextTick(() => window.AdasiAuthSplash?.markCoreReady()));
};
if (document.readyState !== 'complete' && !window.AdasiAuthSplash?.domReady) {
    document.addEventListener('DOMContentLoaded', acknowledgeAuthSplashCore, { once: true });
} else {
    acknowledgeAuthSplashCore();
}
