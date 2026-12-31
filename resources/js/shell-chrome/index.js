/**
 * Entry orchestrator for the Infor LN-style Outer Shell Chrome:
 * Right Side Utility Rail (#shellRightRail), Bottom Operational Status Bar
 * (#shellStatusBar), and Slide-Over Utility Drawer (#shellUtilityDrawer).
 *
 * Lazy-loaded from app.js only on authenticated non-embed pages when the chrome
 * markup is present.
 */
import { localizedCopy } from '../localized-copy.js';
import { createUtilityDrawer } from './drawer.js';
import { createStatusBar } from './statusbar.js';
import { createRightRail } from './rail.js';
import { renderShortcutsPane } from './shortcuts-pane.js';
import { PENDING_EXPORT_STORAGE_KEY, readStoredPendingExportCount, renderJobsPane } from './jobs-pane.js';
import { renderAnnouncementsPane } from './announcements-pane.js';
import { renderHelpPane } from './help-pane.js';

let bootedInstance = null;

export function bootShellChrome({
    windowRef = globalThis.window,
    documentRef = globalThis.document,
} = {}) {
    if (bootedInstance) return bootedInstance;

    const railEl = documentRef.querySelector('[data-shell-right-rail]');
    const statusbarEl = documentRef.querySelector('[data-shell-statusbar]');
    const drawerEl = documentRef.querySelector('[data-shell-utility-drawer]');
    const scrimEl = documentRef.getElementById('shellUtilityDrawerScrim');
    const configEl = documentRef.querySelector('[data-shell-chrome-config]');
    const toggleBtnEl = documentRef.querySelector('[data-shell-rail-collapse]')
        || documentRef.querySelector('[data-shell-mobile-tools-open]');

    if ((!railEl && !statusbarEl) || !configEl) return null;

    let config = {};
    try {
        config = JSON.parse(configEl.textContent || '{}');
    } catch {
        return null;
    }

    const copy = railEl?.hasAttribute('data-shell-chrome-copy')
        ? localizedCopy(railEl, 'data-shell-chrome-copy')
        : {};

    const drawer = createUtilityDrawer({
        drawerEl,
        scrimEl,
        copy,
        windowRef,
        documentRef,
    });

    let rail = null;
    let statusbar = null;

    const syncActiveJobsCount = (count) => {
        const normalized = Math.max(0, Number(count) || 0);
        rail?.setActiveJobsCount(normalized);
        statusbar?.setActiveJobsCount(normalized);
    };

    const openTool = (tool, triggerEl = null) => {
        if (tool === 'shortcuts') {
            renderShortcutsPane({ drawer, config, copy, triggerEl, windowRef, documentRef });
            return;
        }
        if (tool === 'jobs' && config?.capabilities?.jobs) {
            renderJobsPane({
                drawer,
                config,
                copy,
                onActiveCountChange: syncActiveJobsCount,
                triggerEl,
                windowRef,
                documentRef,
            });
            return;
        }
        if (tool === 'announcements' && config?.capabilities?.announcements) {
            renderAnnouncementsPane({ drawer, config, copy, triggerEl, windowRef, documentRef });
            return;
        }
        if (tool === 'help') {
            renderHelpPane({
                drawer,
                config,
                copy,
                context: rail?.getContext?.() || null,
                onCopySessionCode: (code) => statusbar?.copySessionCode?.(code),
                triggerEl,
                documentRef,
            });
        }
    };

    statusbar = createStatusBar({
        rootEl: statusbarEl,
        config,
        copy,
        onOpenJobs: (triggerEl) => {
            if (config?.capabilities?.jobs) {
                openTool('jobs', triggerEl);
            }
        },
        windowRef,
        documentRef,
    });

    rail = createRightRail({
        railEl,
        toggleBtnEl,
        drawer,
        config,
        copy,
        onOpenTool: openTool,
        onContextChange: (ctx) => {
            if (ctx?.sessionCode) statusbar.setSessionCode(ctx.sessionCode);
            statusbar.setDirty(Boolean(ctx?.dirty));
            if (drawer.isOpen() && drawer.activeTool() === 'help') {
                renderHelpPane({
                    drawer,
                    config,
                    copy,
                    context: ctx,
                    onCopySessionCode: (code) => statusbar?.copySessionCode?.(code),
                    documentRef,
                });
            }
        },
        windowRef,
        documentRef,
    });

    // Hydrate initial active export job count from localStorage & cross-tab / iframe events (zero polling)
    if (config?.capabilities?.jobs) {
        syncActiveJobsCount(readStoredPendingExportCount(windowRef.localStorage));

        windowRef.addEventListener?.('adasi:export-jobs-changed', (event) => {
            const count = Number(event?.detail?.activeCount);
            if (Number.isFinite(count)) {
                syncActiveJobsCount(count);
            } else {
                syncActiveJobsCount(readStoredPendingExportCount(windowRef.localStorage));
            }
        });

        windowRef.addEventListener?.('storage', (event) => {
            if (event?.key === PENDING_EXPORT_STORAGE_KEY) {
                syncActiveJobsCount(readStoredPendingExportCount(windowRef.localStorage));
            }
        });
    }

    // Re-sync localized strings and active drawer pane after zero-reload locale switch
    windowRef.addEventListener?.('adasi:locale-changed', () => {
        statusbar.refreshLocale();
        rail.refreshLocale();
        const active = drawer.activeTool();
        if (!active) return;
        if (active === 'mobile-tools') {
            rail.openMobileToolsSheet();
        } else if (active === 'context') {
            rail.activateTool('context');
        } else {
            openTool(active);
        }
    });

    bootedInstance = Object.freeze({
        openTool,
        closeDrawer: (options = {}) => drawer.close(options),
        getContext: () => rail.getContext(),
        destroy() {
            drawer.close({ restoreFocus: false });
            statusbar.destroy();
            rail.destroy();
            bootedInstance = null;
        },
    });

    windowRef.AdasiShellChrome = bootedInstance;
    return bootedInstance;
}

