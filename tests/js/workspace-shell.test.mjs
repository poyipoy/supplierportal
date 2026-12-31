import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import test from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { readCssWithImports } from './helpers/read-css.mjs';
import {
    bootEmbedReadiness,
    createEmbedReadinessController,
    isTrackableBootGetRequest,
} from '../../resources/js/embed-readiness.js';
import {
    buildHistoryProjection,
    buildShortcutsHistoryProjection,
    encodeScv2Payload,
    projectPortalLink,
    resolveContextUrl,
    resolvePopstateNavigation,
    TYPE_RESOURCE,
} from '../../resources/js/portal-context-url.js';
import {
    appendEmbedParam,
    canonicalizeShortcutModulePath,
    canonicalizeUrl,
    clampOpenPaneWeights,
    classifyInternalNavigation,
    computeOpenPaneWidthPx,
    computeWaterFillTabCap,
    DEFAULT_MAX_PINNED_SESSIONS,
    DEFAULT_MAX_RECENTLY_CLOSED,
    DEFAULT_SHORTCUTS_WEIGHTS,
    formatDirtyExitConfirm,
    formatSessionContextHint,
    formatSessionDuplicateBadge,
    forwardSignalStateToFrames,
    forwardSignalToFrames,
    isDownloadOrBinaryUrl,
    isNonMutatingPostUrl,
    isSameOriginUrl,
    isTopLevelOnlyUrl,
    capUsageMap,
    mergeWorkspaceShortcutsState,
    MIN_SHORTCUTS_PANE_WIDTH_PX,
    normalizeShortcutsLayout,
    resizeShortcutsPairByDelta,
    resolveActiveSidebarLinks,
    resolveDragTargetZoneIndex,
    resolveGroupSessionMenuItems,
    resolveModuleKey,
    resolveShortcutContextMenuItems,
    resolveSidebarContextMenuItems,
    resolveShortcutsSplitterPair,
    resolveTransitionSettleMs,
    resolveVisibleShortcutsSplitters,
    safeWebUrl,
    sanitizePersistedPinnedList,
    sanitizeRecentlyClosedList,
    SHORTCUTS_KEY,
    SHORTCUTS_SPLITTER_WIDTH_PX,
    stripEmbedParam,
    WorkspaceNavQueue,
    WorkspaceSessionStore,
} from '../../resources/js/workspace-shell-core.js';

const ORIGIN = 'http://adasi_portal_supplier.test';
const PREFIX = '/v2/ADSI_PROD';

const SAMPLE_CATALOG = [
    { key: 'dashboard', label: 'Dashboard', href: `${ORIGIN}${PREFIX}/purchasing/dashboard` },
    { key: 'requisitions', label: 'Purchase Requisition', href: `${ORIGIN}${PREFIX}/purchasing/requisitions` },
    { key: 'quotations', label: 'Quotation', href: `${ORIGIN}${PREFIX}/purchasing/quotations` },
    { key: 'purchase-orders', label: 'Purchase Order', href: `${ORIGIN}${PREFIX}/purchasing/purchase-orders` },
    { key: 'shipments', label: 'Shipments & Logistics', href: `${ORIGIN}${PREFIX}/purchasing/shipments` },
    { key: 'comparison', label: 'Price Comparison', href: `${ORIGIN}${PREFIX}/purchasing/comparison/inter-supplier` },
    { key: 'claims', label: 'Material Claims', href: `${ORIGIN}${PREFIX}/purchasing/claims` },
    { key: 'reports', label: 'Reports', href: `${ORIGIN}${PREFIX}/purchasing/reports` },
];

const SAMPLE_INDEX_PATHS = [
    `${PREFIX}/purchasing/dashboard`,
    `${PREFIX}/purchasing/requisitions`,
    `${PREFIX}/purchasing/quotations`,
    `${PREFIX}/purchasing/purchase-orders`,
    `${PREFIX}/purchasing/shipments`,
    `${PREFIX}/purchasing/comparison/inter-supplier`,
    `${PREFIX}/purchasing/claims`,
    `${PREFIX}/purchasing/reports`,
];

test('embed parameter helpers append and strip cleanly without losing query or hash', () => {
    const raw = `${ORIGIN}${PREFIX}/purchasing/shipments?status=open#summary`;
    const embedded = appendEmbedParam(raw);
    assert.equal(embedded, `${ORIGIN}${PREFIX}/purchasing/shipments?status=open&_embed=1#summary`);
    assert.equal(appendEmbedParam(embedded), embedded);
    assert.equal(stripEmbedParam(embedded), raw);
    assert.equal(canonicalizeUrl(embedded), raw);
});

test('isSameOriginUrl rejects cross-origin, javascript:, and mailto: URLs', () => {
    assert.equal(isSameOriginUrl(`${PREFIX}/purchasing/shipments`, ORIGIN), true);
    assert.equal(isSameOriginUrl(`${ORIGIN}${PREFIX}/purchasing/shipments`, ORIGIN), true);
    assert.equal(isSameOriginUrl('https://evil.example.com/phish', ORIGIN), false);
    assert.equal(isSameOriginUrl('javascript:alert(1)', ORIGIN), false);
    assert.equal(isSameOriginUrl('mailto:test@example.com', ORIGIN), false);
    assert.equal(isSameOriginUrl('about:blank', ORIGIN), false);
});

test('isTopLevelOnlyUrl protects security, auth, password confirmation, and binary download paths', () => {
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}/login`, ORIGIN, PREFIX), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}/confirm-password`, ORIGIN, PREFIX), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}/oauth/authorize`, ORIGIN, PREFIX), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/profile/security`, ORIGIN, PREFIX), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/profile/two-factor/setup`, ORIGIN, PREFIX), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/supplier-context`, ORIGIN, PREFIX), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/admin/users/create`, ORIGIN, PREFIX), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/admin/users/abc123/edit`, ORIGIN, PREFIX), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/finance/vendor-master/abc123/payment-term`, ORIGIN, PREFIX), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/shared/pdf/purchase-order/abc123`, ORIGIN, PREFIX), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/exports/12/download`, ORIGIN, PREFIX), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/export-presets`, ORIGIN, PREFIX), true);
    assert.equal(isDownloadOrBinaryUrl(`${ORIGIN}${PREFIX}/export-presets`, ORIGIN), true);
    assert.equal(safeWebUrl('javascript:alert(1)', ORIGIN), null);
    assert.equal(safeWebUrl(`${PREFIX}/purchasing/shipments`, ORIGIN), `${ORIGIN}${PREFIX}/purchasing/shipments`);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/purchasing/shipments`, ORIGIN, PREFIX), false);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/purchasing/shipments/abc123`, ORIGIN, PREFIX), false);
    assert.equal(isNonMutatingPostUrl(`${ORIGIN}${PREFIX}/purchasing/material-calculations/totals`, ORIGIN), true);
    assert.equal(isNonMutatingPostUrl(`${ORIGIN}${PREFIX}/purchasing/requisitions/import-preview`, ORIGIN), true);
    assert.equal(isNonMutatingPostUrl(`${ORIGIN}${PREFIX}/purchasing/requisitions`, ORIGIN), false);
});

test('resolveModuleKey maps list and detail URLs to their sidebar module key', () => {
    assert.equal(
        resolveModuleKey(`${ORIGIN}${PREFIX}/purchasing/shipments`, SAMPLE_CATALOG),
        'shipments',
    );
    assert.equal(
        resolveModuleKey(`${ORIGIN}${PREFIX}/purchasing/shipments/LzpM8Arm`, SAMPLE_CATALOG),
        'shipments',
    );
    assert.equal(
        resolveModuleKey(`${ORIGIN}${PREFIX}/purchasing/comparison/historical`, SAMPLE_CATALOG),
        'comparison',
    );
    assert.equal(
        resolveModuleKey(`${ORIGIN}${PREFIX}/profile`, SAMPLE_CATALOG),
        'profile',
    );
});

test('classifyInternalNavigation separates in-place query updates, joined child drill-downs, parent returns, cross-module links, and top-level exits', () => {
    // 1. Pagination/filter queries stay in-place inside current iframe
    assert.equal(
        classifyInternalNavigation({
            currentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
            targetUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions?page=2&search=STL`,
            currentModuleKey: 'requisitions',
            targetModuleKey: 'requisitions',
            sourceRole: 'parent',
            parentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
            indexPaths: SAMPLE_INDEX_PATHS,
            origin: ORIGIN,
            pathPrefix: PREFIX,
        }),
        'in-place',
    );

    // 2. Detail / Create from module index joins as Child frame in same workspace group
    for (const childUrl of [
        `${ORIGIN}${PREFIX}/purchasing/requisitions/LzpM8Arm`,
        `${ORIGIN}${PREFIX}/purchasing/requisitions/create`,
    ]) {
        assert.equal(
            classifyInternalNavigation({
                currentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
                targetUrl: childUrl,
                currentModuleKey: 'requisitions',
                targetModuleKey: 'requisitions',
                sourceRole: 'parent',
                parentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
                indexPaths: SAMPLE_INDEX_PATHS,
                origin: ORIGIN,
                pathPrefix: PREFIX,
            }),
            'join-child',
        );
    }

    // 3. Edit sub-action on the SAME detail record stays in-place inside that Child frame
    assert.equal(
        classifyInternalNavigation({
            currentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions/LzpM8Arm`,
            targetUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions/LzpM8Arm/edit`,
            currentModuleKey: 'requisitions',
            targetModuleKey: 'requisitions',
            sourceRole: 'child',
            parentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
            indexPaths: SAMPLE_INDEX_PATHS,
            origin: ORIGIN,
            pathPrefix: PREFIX,
        }),
        'in-place',
    );

    // 4. Opening a DIFFERENT detail record from a Child joins another Child sibling
    assert.equal(
        classifyInternalNavigation({
            currentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions/LzpM8Arm`,
            targetUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions/XyZ999`,
            currentModuleKey: 'requisitions',
            targetModuleKey: 'requisitions',
            sourceRole: 'child',
            parentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
            indexPaths: SAMPLE_INDEX_PATHS,
            origin: ORIGIN,
            pathPrefix: PREFIX,
        }),
        'join-child',
    );

    // 5. Clicking "Back to Requisitions" from inside Child focuses existing Parent frame (with or without preserved query filters)
    assert.equal(
        classifyInternalNavigation({
            currentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions/LzpM8Arm`,
            targetUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
            currentModuleKey: 'requisitions',
            targetModuleKey: 'requisitions',
            sourceRole: 'child',
            parentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
            indexPaths: SAMPLE_INDEX_PATHS,
            origin: ORIGIN,
            pathPrefix: PREFIX,
        }),
        'focus-parent',
    );
    assert.equal(
        classifyInternalNavigation({
            currentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions/create?return_url=foo`,
            targetUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions?status=open`,
            currentModuleKey: 'requisitions',
            targetModuleKey: 'requisitions',
            sourceRole: 'child',
            parentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions?status=open`,
            indexPaths: SAMPLE_INDEX_PATHS,
            origin: ORIGIN,
            pathPrefix: PREFIX,
        }),
        'focus-parent',
    );

    // 6. Sibling comparison view at same index depth stays in-place
    assert.equal(
        classifyInternalNavigation({
            currentUrl: `${ORIGIN}${PREFIX}/purchasing/comparison/inter-supplier`,
            targetUrl: `${ORIGIN}${PREFIX}/purchasing/comparison/historical`,
            currentModuleKey: 'comparison',
            targetModuleKey: 'comparison',
            sourceRole: 'parent',
            parentUrl: `${ORIGIN}${PREFIX}/purchasing/comparison/inter-supplier`,
            indexPaths: SAMPLE_INDEX_PATHS,
            origin: ORIGIN,
            pathPrefix: PREFIX,
        }),
        'in-place',
    );

    // 7. Cross-module link joins inside the same Workspace Group (Infor LN unified group rule)
    assert.equal(
        classifyInternalNavigation({
            currentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions/LzpM8Arm`,
            targetUrl: `${ORIGIN}${PREFIX}/purchasing/purchase-orders/Pq456`,
            currentModuleKey: 'requisitions',
            targetModuleKey: 'purchase-orders',
            sourceRole: 'child',
            parentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
            indexPaths: SAMPLE_INDEX_PATHS,
            origin: ORIGIN,
            pathPrefix: PREFIX,
        }),
        'join-child',
    );

    // 8. Top-level security / print paths break out to top window; external & pseudo-protocol URLs never hijack top navigation
    assert.equal(
        classifyInternalNavigation({
            currentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
            targetUrl: `${ORIGIN}${PREFIX}/profile/security`,
            currentModuleKey: 'requisitions',
            targetModuleKey: 'profile',
            sourceRole: 'parent',
            parentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
            indexPaths: SAMPLE_INDEX_PATHS,
            origin: ORIGIN,
            pathPrefix: PREFIX,
        }),
        'top-level',
    );
    assert.equal(
        classifyInternalNavigation({
            currentUrl: `${ORIGIN}${PREFIX}/purchasing/vouchers`,
            targetUrl: `${ORIGIN}${PREFIX}/purchasing/vouchers/99/print`,
            currentModuleKey: 'vouchers',
            targetModuleKey: 'vouchers',
            sourceRole: 'parent',
            parentUrl: `${ORIGIN}${PREFIX}/purchasing/vouchers`,
            indexPaths: SAMPLE_INDEX_PATHS,
            origin: ORIGIN,
            pathPrefix: PREFIX,
        }),
        'top-level',
    );
    assert.equal(
        isDownloadOrBinaryUrl(`${ORIGIN}${PREFIX}/purchasing/vouchers/99/print`, ORIGIN),
        false,
    );
    assert.equal(
        classifyInternalNavigation({
            currentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
            targetUrl: 'https://evil.example.test/phish',
            currentModuleKey: 'requisitions',
            origin: ORIGIN,
            pathPrefix: PREFIX,
        }),
        'external',
    );
    assert.equal(
        classifyInternalNavigation({
            currentUrl: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
            targetUrl: 'javascript:alert(document.domain)',
            currentModuleKey: 'requisitions',
            origin: ORIGIN,
            pathPrefix: PREFIX,
        }),
        'invalid',
    );
});

test('WorkspaceSessionStore allows multiple instances of the same menu, disambiguates labels, and falls back to Shortcuts when all closed', () => {
    let now = 1000;
    const store = new WorkspaceSessionStore({
        maxSessions: 12,
        maxLiveFrames: 6,
        staleAfterMs: 120_000,
        now: () => now,
        catalog: SAMPLE_CATALOG,
        indexPaths: SAMPLE_INDEX_PATHS,
    });

    // Starts with pinned Shortcuts when seeded empty
    assert.equal(store.shortcutsKey, SHORTCUTS_KEY);

    const dash = store.seedInitial({
        moduleKey: 'dashboard',
        label: 'Dashboard',
        url: `${ORIGIN}${PREFIX}/purchasing/dashboard`,
    });
    assert.equal(store.activeGroup()?.groupId, dash.group.groupId);
    assert.equal(store.isShortcutsActive(), false);

    // Open same Purchase Requisition menu 3 times -> 3 separate WorkspaceGroups!
    const pr1 = store.openWorkspace({
        moduleKey: 'requisitions',
        label: 'Purchase Requisition',
        url: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
    });
    now += 50;
    const pr2 = store.openWorkspace({
        moduleKey: 'requisitions',
        label: 'Purchase Requisition',
        url: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
    });
    now += 50;
    const pr3 = store.openWorkspace({
        moduleKey: 'requisitions',
        label: 'Purchase Requisition',
        url: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
    });

    assert.notEqual(pr1.group.groupId, pr2.group.groupId);
    assert.notEqual(pr2.group.groupId, pr3.group.groupId);
    assert.equal(store.groups().length, 4);

    const display = store.displayGroups();
    const prGroups = display.filter((g) => g.moduleKey === 'requisitions');
    assert.deepEqual(prGroups.map((g) => g.duplicateIndex), [1, 2, 3]);
    assert.deepEqual(prGroups.map((g) => g.duplicateTotal), [3, 3, 3]);

    // Duplicate action inserts sibling copy adjacent to original
    const dup = store.duplicateGroup(pr1.group.groupId);
    assert.equal(dup.blocked, false);
    assert.equal(store.groups()[2].groupId, dup.group.groupId);

    // Closing all groups (including Dashboard) falls back cleanly to Shortcuts
    const bulk = store.closeAllGroups();
    assert.equal(bulk.closedFrameIds.length, 5);
    assert.equal(store.groups().length, 0);
    assert.equal(store.isShortcutsActive(), true);
    assert.deepEqual(store.activeTarget(), { type: SHORTCUTS_KEY });
});

test('WorkspaceSessionStore joins Parent + multi-Child frames, auto-collapses when switching away, and re-expands on focus', () => {
    let now = 2000;
    const store = new WorkspaceSessionStore({
        maxSessions: 12,
        maxLiveFrames: 6,
        now: () => now,
        catalog: SAMPLE_CATALOG,
        indexPaths: SAMPLE_INDEX_PATHS,
    });

    const pr = store.openWorkspace({
        moduleKey: 'requisitions',
        label: 'Purchase Requisition',
        url: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
    });
    now += 100;
    const childA = store.openChildFrame({
        sourceFrameId: pr.frame.frameId,
        label: 'PR-001',
        url: `${ORIGIN}${PREFIX}/purchasing/requisitions/PR001`,
        moduleKey: 'requisitions',
    });
    now += 100;
    const childB = store.openChildFrame({
        sourceFrameId: pr.frame.frameId,
        label: 'PR-002',
        url: `${ORIGIN}${PREFIX}/purchasing/requisitions/PR002`,
        moduleKey: 'requisitions',
    });

    assert.equal(childA.created, true);
    assert.equal(childB.created, true);
    assert.equal(store.getGroup(pr.group.groupId).frames.length, 3);

    // Focusing Detail A URL again inside the same group reuses existing Child A instead of duplicating
    const reuseA = store.openChildFrame({
        sourceFrameId: pr.frame.frameId,
        label: 'PR-001',
        url: `${ORIGIN}${PREFIX}/purchasing/requisitions/PR001`,
        moduleKey: 'requisitions',
    });
    assert.equal(reuseA.created, false);
    assert.equal(reuseA.frame.frameId, childA.frame.frameId);
    assert.equal(store.getGroup(pr.group.groupId).frames.length, 3);

    // Active group is expanded
    let prDisplay = store.displayGroups().find((g) => g.groupId === pr.group.groupId);
    assert.equal(prDisplay.isActive, true);
    assert.equal(prDisplay.isExpanded, true);
    assert.equal(prDisplay.isCollapsedStack, false);

    // Open Shipments workspace -> active PR group automatically collapses into stacked pill!
    now += 100;
    store.openWorkspace({
        moduleKey: 'shipments',
        label: 'Shipments',
        url: `${ORIGIN}${PREFIX}/purchasing/shipments`,
    });

    prDisplay = store.displayGroups().find((g) => g.groupId === pr.group.groupId);
    assert.equal(prDisplay.isActive, false);
    assert.equal(prDisplay.isExpanded, false);
    assert.equal(prDisplay.isCollapsedStack, true);
    assert.equal(prDisplay.frames.length, 3);

    // Clicking collapsed stacked pill restores expanded group at its remembered active child (PR-001)
    store.activateGroup(pr.group.groupId);
    prDisplay = store.displayGroups().find((g) => g.groupId === pr.group.groupId);
    assert.equal(prDisplay.isExpanded, true);
    assert.equal(store.activeFrame().frameId, childA.frame.frameId);

    // Closing Child A moves back inside the same group; closing remaining child leaves solo Parent; closing Parent closes group -> Shipments
    store.closeFrame(childA.frame.frameId);
    assert.equal(store.getGroup(pr.group.groupId).frames.length, 2);
    store.closeFrame(pr.frame.frameId);
    assert.equal(store.getGroup(pr.group.groupId), null);
    assert.equal(store.activeGroup()?.moduleKey, 'shipments');
});

test('WorkspaceSessionStore hibernates LRU clean inactive frames beyond maxLiveFrames while protecting dirty and active frames', () => {
    let now = 5000;
    const store = new WorkspaceSessionStore({
        maxSessions: 12,
        maxLiveFrames: 4,
        staleAfterMs: 120_000,
        now: () => now,
        catalog: SAMPLE_CATALOG,
        indexPaths: SAMPLE_INDEX_PATHS,
    });

    const g1 = store.openWorkspace({ moduleKey: 'dashboard', label: 'Dashboard', url: `${ORIGIN}${PREFIX}/purchasing/dashboard` });
    now += 10;
    const g2 = store.openWorkspace({ moduleKey: 'requisitions', label: 'PR', url: `${ORIGIN}${PREFIX}/purchasing/requisitions` });
    store.setDirty(g2.frame.frameId, true); // dirty must never hibernate
    now += 10;
    const g3 = store.openWorkspace({ moduleKey: 'quotations', label: 'RFQ', url: `${ORIGIN}${PREFIX}/purchasing/quotations` });
    now += 10;
    const g4 = store.openWorkspace({ moduleKey: 'purchase-orders', label: 'PO', url: `${ORIGIN}${PREFIX}/purchasing/purchase-orders` });
    now += 10;
    // Frame #5 exceeds maxLiveFrames=4 -> coldest clean inactive (g1 Dashboard) hibernates, g2 dirty stays live
    const g5 = store.openWorkspace({ moduleKey: 'shipments', label: 'Shipments', url: `${ORIGIN}${PREFIX}/purchasing/shipments` });

    assert.equal(g5.blocked, false);
    assert.equal(store.groups().length, 5);
    assert.equal(store.liveFrameCount(), 4);
    assert.deepEqual(g5.hibernatedFrameIds, [g1.frame.frameId]);
    assert.equal(store.getFrame(g1.frame.frameId).hibernated, true);
    assert.equal(store.getFrame(g2.frame.frameId).hibernated, false);

    // Re-activating hibernated Dashboard frame un-hibernates it and hibernates coldest clean (g3 RFQ)
    now += 10;
    const reactivate = store.activateFrame(g1.frame.frameId);
    assert.equal(reactivate.frame.hibernated, false);
    assert.equal(reactivate.wasHibernated, true);
    assert.deepEqual(reactivate.hibernatedFrameIds, [g3.frame.frameId]);
    assert.equal(store.liveFrameCount(), 4);
});

test('WorkspaceSessionStore blocks opening past maxSessions only if all eviction candidates are dirty', () => {
    let now = 9000;
    const store = new WorkspaceSessionStore({
        maxSessions: 3,
        maxLiveFrames: 3,
        now: () => now,
        catalog: SAMPLE_CATALOG,
        indexPaths: SAMPLE_INDEX_PATHS,
    });

    const f1 = store.openWorkspace({ moduleKey: 'dashboard', label: 'D', url: `${ORIGIN}${PREFIX}/purchasing/dashboard` });
    store.setDirty(f1.frame.frameId, true);
    now += 10;
    const f2 = store.openWorkspace({ moduleKey: 'requisitions', label: 'PR', url: `${ORIGIN}${PREFIX}/purchasing/requisitions` });
    store.setDirty(f2.frame.frameId, true);
    now += 10;
    const f3 = store.openWorkspace({ moduleKey: 'quotations', label: 'RFQ', url: `${ORIGIN}${PREFIX}/purchasing/quotations` });
    store.setDirty(f3.frame.frameId, true);

    now += 10;
    const blocked = store.openWorkspace({ moduleKey: 'shipments', label: 'Shipments', url: `${ORIGIN}${PREFIX}/purchasing/shipments` });
    assert.equal(blocked.blocked, true);
    assert.equal(store.totalFrames(), 3);
    assert.equal(store.dirtyFramesForClose('all').length, 3);
});

test('WorkspaceSessionStore tracks stale invalidation on mutations and TTL without auto-reloading dirty frames', () => {
    let now = 10_000;
    const store = new WorkspaceSessionStore({
        maxSessions: 12,
        maxLiveFrames: 6,
        staleAfterMs: 120_000,
        now: () => now,
        catalog: SAMPLE_CATALOG,
        indexPaths: SAMPLE_INDEX_PATHS,
    });

    const d = store.openWorkspace({ moduleKey: 'dashboard', label: 'Dashboard', url: `${ORIGIN}${PREFIX}/purchasing/dashboard` });
    now += 10;
    const s = store.openWorkspace({ moduleKey: 'shipments', label: 'Shipments', url: `${ORIGIN}${PREFIX}/purchasing/shipments` });
    now += 10;
    const p = store.openWorkspace({ moduleKey: 'purchase-orders', label: 'PO', url: `${ORIGIN}${PREFIX}/purchasing/purchase-orders` });

    store.markSiblingsStale(p.frame.frameId);
    assert.equal(store.getFrame(d.frame.frameId).stale, true);
    assert.equal(store.getFrame(s.frame.frameId).stale, true);
    assert.equal(store.getFrame(p.frame.frameId).stale, false);

    const cleanActivate = store.activateFrame(s.frame.frameId);
    assert.equal(cleanActivate.shouldRefresh, true);
    store.markFresh(s.frame.frameId);
    assert.equal(store.getFrame(s.frame.frameId).stale, false);

    store.setDirty(d.frame.frameId, true);
    now += 130_000;
    const dirtyActivate = store.activateFrame(d.frame.frameId);
    assert.equal(dirtyActivate.shouldRefresh, false);
    assert.equal(store.getFrame(d.frame.frameId).stale, true);
});

test('workspace loading shimmers only the tab label and keeps a static cue without motion or text clipping', () => {
    const css = readFileSync(new URL('../../resources/css/workspace-shell.css', import.meta.url), 'utf8');
    const label = '.workspace-session[data-loading="true"] .workspace-session__label';
    assert.doesNotMatch(css, /--icon-status-loading|workspace-status-spin/);
    const fallback = css.slice(css.indexOf(label)).split('}')[0];
    assert.match(fallback, /color: var\(--md-on-surface-variant\)/);
    assert.doesNotMatch(fallback, /text-decoration[^;]*dotted/);

    const motion = css.match(/@media \(prefers-reduced-motion: no-preference\) and \(forced-colors: none\)\s*\{[\s\S]*?\n\}/g)
        ?.find((rule) => rule.includes(label));
    assert.ok(motion?.includes('@supports (background-clip: text)'));
    assert.match(motion, /background-clip: text;/);
    assert.match(motion, /animation: workspace-label-shimmer [^;]*\binfinite\b/);
});

test('workspace-shell.css enforces connected card-tabs (non-ghost), hover/focus-visible close icon, stage loader, and smooth session motion', () => {
    const testDir = dirname(fileURLToPath(import.meta.url));
    const repoRoot = resolve(testDir, '../..');
    const css = readFileSync(resolve(repoRoot, 'resources/css/workspace-shell.css'), 'utf8');
    const appCss = readFileSync(resolve(repoRoot, 'resources/css/app.css'), 'utf8');

    assert.equal(css.includes('--ui-motion-workspace: var(--ui-motion-sidebar, 280ms);'), true);
    assert.equal(css.includes('--workspace-session-min-width: 7.25rem;'), true);
    assert.equal(css.includes('--workspace-session-stacked-min-width: 8.75rem;'), true);
    assert.equal(css.includes('--workspace-session-cap: var(--workspace-session-max-width);'), true);
    assert.equal(css.includes('--ui-motion-workspace-expand: 400ms;'), true);
    assert.equal(css.includes('--ui-motion-workspace-collapse: 340ms;'), true);
    assert.equal(css.includes('--ui-easing-workspace:'), true);
    assert.equal(css.includes('.workspace-session-group.is-entering'), true);
    assert.equal(css.includes('.workspace-session-group.is-morphing'), true);
    assert.equal(css.includes('.workspace-session-group.is-expanding-group'), true);
    assert.equal(css.includes('.workspace-session-group.is-collapsing-group'), true);
    assert.equal(css.includes('.workspace-session.is-morph-pill'), true);
    assert.equal(css.includes('.workspace-session__morph-overlay'), true);
    assert.equal(css.includes('.workspace-session-group__collapse-tail'), true);
    assert.equal(css.includes('.workspace-session-group--ghost.is-closing'), true);
    assert.equal(css.includes('.workspace-session--ghost.is-closing'), true);
    assert.equal(css.includes('.workspace-session.is-revealing'), true);
    assert.equal(css.includes('workspace-tab-enter'), false, 'Legacy vertical tab bounce keyframe must stay removed');
    assert.equal(css.includes('workspace-pill-enter'), false, 'Legacy pill slide keyframe must stay removed');
    assert.equal(css.includes('translateY(-1px)'), false, 'Stack pseudo-tab hover lift bounce must stay removed');
    assert.equal(css.includes('scale(0.9'), false, 'Scale press bounce on sessionbar controls must stay removed');
    assert.equal(css.includes('scaleX(0.35)'), false, 'ScaleX underline micro-pop must stay removed');
    assert.equal(css.includes('transition: all'), false, 'Never use transition: all on workspace controls');
    assert.equal(css.includes('.workspace-session:hover > .workspace-session__close'), true);
    assert.equal(css.includes('.workspace-session:has(:focus-visible) > .workspace-session__close'), true);
    assert.equal(css.includes('.workspace-session:not(.workspace-session--shortcuts):not(.workspace-session--stacked)'), true);
    assert.equal(css.includes('var(--workspace-session-natural-width'), true);
    assert.equal(css.includes('@media (hover: none)'), true);
    assert.equal(css.includes('transition: none !important'), true);

    // Connected card-tabs non-ghost contract for workspace sessions + borderless bottom-underline contract for Shortcuts
    const sessionRuleMatch = css.match(/^\.workspace-session\s*\{[^}]*\}/m);
    assert.ok(sessionRuleMatch && !sessionRuleMatch[0].includes('background: transparent'), 'Workspace session card-tabs must not use ghost transparent background');
    assert.ok(sessionRuleMatch && !sessionRuleMatch[0].includes('border: 1px solid transparent'), 'Workspace session card-tabs must not use ghost transparent border');
    const shortcutsBorderlessMatch = css.match(/\.workspace-session--shortcuts,\s*[\s\S]*?\.workspace-session--shortcuts\.is-active\s*\{[^}]*\}/);
    assert.ok(
        shortcutsBorderlessMatch
            && shortcutsBorderlessMatch[0].includes('border: 0;')
            && shortcutsBorderlessMatch[0].includes('background: transparent;'),
        'Shortcuts must stay borderless with transparent background across idle, hover, and active states',
    );
    const activeIndicatorMatch = css.match(/\.workspace-session::after\s*\{[^}]*\}/);
    assert.ok(
        activeIndicatorMatch
            && activeIndicatorMatch[0].includes('bottom: 0;')
            && activeIndicatorMatch[0].includes('left: 0.75rem;')
            && activeIndicatorMatch[0].includes('right: 0.75rem;')
            && !activeIndicatorMatch[0].includes('left: 0;')
            && !activeIndicatorMatch[0].includes('right: 0;')
            && !activeIndicatorMatch[0].includes('top: 0;'),
        'Workspace sessions and Shortcuts must use an inset bottom underline indicator instead of a full-width or top line',
    );
    assert.equal(css.includes('.workspace-sessionbar__sidebar-toggle'), true);
    assert.equal(css.includes('--ui-session-radius: 8px;'), true, 'Workspace session cards must expose 8px corner radius token');
    assert.ok(sessionRuleMatch && sessionRuleMatch[0].includes('var(--ui-session-radius, 8px)'), 'Workspace session card-tabs must use 8px top corner radius');
    assert.equal(css.includes('.workspace-sessionbar::after'), true, 'Sessionbar must provide continuous baseline under connected card-tabs');

    // Stage-scoped slow loader contract & prev/next record-nav design contract
    assert.equal(appCss.includes('.adasi-loader-overlay--stage'), true);
    assert.equal(appCss.includes('.ui-record-nav__counter'), true);

    const groupRuleMatch = css.match(/\.workspace-session-group\s*\{[^}]*\}/);
    assert.ok(groupRuleMatch && !groupRuleMatch[0].includes('max-width: 100%'), '.workspace-session-group must not clamp expanded width via max-width: 100%');
    const coarseMatch = css.match(/@media\s*\(hover:\s*none\)\s*\{[\s\S]*?\n\}/);
    assert.ok(coarseMatch && coarseMatch[0].includes(':has(:focus-visible) > .workspace-session__close'), '@media (hover: none) must keep keyboard :focus-visible close targets visible');
    assert.equal(css.includes('.workspace-session-group--shortcuts'), true);

    const sessionBarBlade = readFileSync(resolve(repoRoot, 'resources/views/partials/workspace-session-bar.blade.php'), 'utf8');
    assert.ok(
        sessionBarBlade.indexOf('data-workspace-sidebar-toggle') !== -1
            && sessionBarBlade.indexOf('data-workspace-sidebar-toggle') < sessionBarBlade.indexOf('id="workspace-session-group-shortcuts"'),
        'Sidebar toggle button must sit directly beside Shortcuts on the left of the sessionbar',
    );
    assert.ok(
        sessionBarBlade.indexOf('id="workspace-session-group-shortcuts"') < sessionBarBlade.indexOf('data-workspace-sessionlist'),
        'Shortcuts must sit fixed before the scrollable sessionlist',
    );
    assert.equal(sessionBarBlade.includes('data-workspace-tablist-owner'), true, 'Dedicated ARIA tablist owner must own only [role="tab"] controls');
    assert.equal(sessionBarBlade.includes('aria-owns="workspace-session-shortcuts'), true, 'ARIA tablist owner must own the fixed Shortcuts tab');
    assert.equal(sessionBarBlade.includes('data-workspace-live-region'), true);
    assert.equal(css.includes('.workspace-panel.is-leaving'), true);
    assert.equal(css.includes('.workspace-session[data-queued="true"]'), true);
    assert.equal(css.includes('.workspace-session-menu.is-closing'), true);

    // Semantic CSS-driven status icons replace colored dots (WCAG 1.4.1 / non-slop)
    const wsShellJs = readFileSync(resolve(repoRoot, 'resources/js/workspace-shell.js'), 'utf8');
    assert.equal(css.includes('.workspace-session__status-dot'), false, 'Legacy status-dot CSS must be removed');
    assert.equal(css.includes('workspace-status-pulse'), false, 'Pulsing dot keyframes must be removed');
    assert.equal(sessionBarBlade.includes('workspace-session__status-dot'), false, 'Blade template must not render status-dot');
    assert.equal(wsShellJs.includes('workspace-session__status-dot'), false, 'JS must not create status-dot');
    assert.equal(wsShellJs.includes("badgeParts.push('•')"), false, 'Open sessions menu must not render bullet dot for dirty state');
    assert.equal(css.includes('@property --icon-status'), true);
    assert.equal(css.includes('.workspace-session__status-icon'), true);
    assert.equal(css.includes('forced-color-adjust: none;'), true);
    assert.equal(css.includes('--workspace-session-status-warning: var(--md-chart-warning);'), true);
    for (const attr of ['data-dirty="true"', 'data-stale="true"', 'data-queued="true"', 'data-hibernated="true"']) {
        assert.equal(css.includes(`.workspace-session[${attr}]`), true, `Missing status icon rule for ${attr}`);
    }
    assert.equal(wsShellJs.includes("trigger.setAttribute('aria-description'"), true);

    const enNav = readFileSync(resolve(repoRoot, 'lang/en/navigation.php'), 'utf8');
    const idNav = readFileSync(resolve(repoRoot, 'lang/id/navigation.php'), 'utf8');
    for (const key of [
        'sessions_label',
        'refresh_session',
        'close_session',
        'status_queued',
        'queued_announcement',
        'ready_announcement',
        'favorites',
        'bookmarks',
        'add_favorite',
        'remove_favorite',
        'add_bookmark',
        'remove_bookmark',
        'remove_frequent',
        'minimize_pane',
        'expand_pane',
        'minimized_panels',
        'resize_shortcuts_panes',
        'resize_pane_pair',
    ]) {
        assert.equal(enNav.includes(`'${key}'`), true, `Missing ${key} in lang/en/navigation.php`);
        assert.equal(idNav.includes(`'${key}'`), true, `Missing ${key} in lang/id/navigation.php`);
    }

    // Infor LN-style flat 3-pane Shortcuts workspace contracts with dual splitters & anti-overlap rules
    const shellLayoutBlade = readFileSync(resolve(repoRoot, 'resources/views/layouts/workspace-shell.blade.php'), 'utf8');
    assert.equal(shellLayoutBlade.includes("partials.workspace-shortcuts-panel"), true);
    const shellBlade = readFileSync(resolve(repoRoot, 'resources/views/partials/workspace-shortcuts-panel.blade.php'), 'utf8');
    assert.equal(shellBlade.includes('data-shortcuts-board'), true);
    assert.equal(shellBlade.includes('workspace-shortcuts-board__left'), false, 'Sub-wrapper __left must remain removed to avoid flex spillover overlap');
    assert.equal(shellBlade.includes('data-shortcuts-pane='), true);
    assert.equal(shellBlade.includes('data-shortcuts-pane-toggle='), true);
    assert.equal(shellBlade.includes('data-shortcuts-empty='), false, 'Empty shortcuts panels must stay blank without placeholder text');
    for (const pane of ['favorites', 'bookmarks', 'frequent']) {
        assert.equal(shellBlade.includes(`'${pane}'`), true, `Missing pane config '${pane}' in workspace-shell.blade.php`);
    }
    assert.equal(shellBlade.includes('favorites-bookmarks'), true);
    assert.equal(shellBlade.includes('bookmarks-frequent'), true);
    assert.equal(shellBlade.includes('data-shortcuts-splitter'), true);
    assert.equal(shellBlade.includes('role="separator"'), true);
    assert.equal(sessionBarBlade.includes('data-workspace-icon="star"'), true);
    assert.equal(sessionBarBlade.includes('data-workspace-icon="bookmark"'), true);
    assert.equal(css.includes('.workspace-shortcuts-board__left'), false, 'Legacy __left CSS must stay removed');
    const shortcutsPaneMatch = css.match(/^\.workspace-shortcuts-pane\s*\{[^}]*\}/m);
    assert.ok(
        shortcutsPaneMatch
            && shortcutsPaneMatch[0].includes('min-width: 0;')
            && shortcutsPaneMatch[0].includes('overflow: hidden;'),
        'Open shortcuts panes must use min-width: 0 and overflow: hidden so narrow flex tracks never overlap',
    );
    assert.equal(shellBlade.includes('data-shortcuts-dock'), true);
    assert.equal(shellBlade.includes('data-shortcuts-pane-restore='), true);
    assert.equal(css.includes('writing-mode: vertical-rl;'), false, 'Minimized shortcuts panes must dock at bottom instead of vertical rails');
    const minimizedPaneMatch = css.match(/\.workspace-shortcuts-pane\.is-minimized\s*\{[^}]*\}/);
    assert.ok(minimizedPaneMatch && minimizedPaneMatch[0].includes('display: none;'), 'Minimized shortcuts panes must leave horizontal flex layout');
    const paneHoverMatch = css.match(/\.workspace-shortcuts-pane:hover,\s*\.workspace-shortcuts-pane:focus-within\s*\{[^}]*\}/);
    assert.ok(
        paneHoverMatch
            && paneHoverMatch[0].includes('var(--md-outline-strong)')
            && paneHoverMatch[0].includes('var(--ui-shadow-1)'),
        'Hovered or focused shortcuts pane must elevate border and shadow',
    );
    assert.equal(css.includes('.workspace-shortcuts-dock'), true);
    assert.equal(css.includes('.workspace-shortcuts-dock__item'), true);
    const splitterLineMatch = css.match(/\.workspace-shortcuts-splitter__line\s*\{[^}]*\}/);
    assert.ok(splitterLineMatch && splitterLineMatch[0].includes('opacity: 0;'), 'Shortcuts splitter vertical line must stay hidden until hover or drag');
    const splitterGripMatch = css.match(/\.workspace-shortcuts-splitter__grip\s*\{[^}]*\}/);
    assert.ok(
        splitterGripMatch
            && splitterGripMatch[0].includes('opacity: 0;')
            && splitterGripMatch[0].includes('top: var(--splitter-grip-y, 50%);')
            && splitterGripMatch[0].includes('background: var(--md-primary);'),
        'Shortcuts splitter grip must render cursor-tracking primary blue pill hidden at rest',
    );
    const shortcutItemMainMatch = css.match(/\.workspace-shortcuts__item-main\s*\{[^}]*\}/);
    assert.ok(
        shortcutItemMainMatch
            && shortcutItemMainMatch[0].includes('flex: 1 1 auto;')
            && shortcutItemMainMatch[0].includes('overflow: hidden;'),
        'Shortcut item main track must clamp overflow so narrow rows never collide with open badges',
    );
    assert.equal(css.includes('@container shortcuts-body (max-width: 11.5rem)'), true);
});

test('WorkspaceSessionStore stageOnly keeps current session active until committed and cleans up on discard', () => {
    let now = 20_000;
    const store = new WorkspaceSessionStore({
        maxSessions: 12,
        maxLiveFrames: 4,
        staleAfterMs: 120_000,
        now: () => now,
        catalog: SAMPLE_CATALOG,
        indexPaths: SAMPLE_INDEX_PATHS,
    });

    const dash = store.seedInitial({
        moduleKey: 'dashboard',
        label: 'Dashboard',
        url: `${ORIGIN}${PREFIX}/purchasing/dashboard`,
    });

    // 1. Staged new workspace leaves Dashboard active and keeps stagedNew hidden from tab strip
    const stagedPo = store.openWorkspace({
        moduleKey: 'purchase-orders',
        label: 'Purchase Order',
        url: `${ORIGIN}${PREFIX}/purchasing/purchase-orders`,
        stageOnly: true,
    });
    assert.equal(stagedPo.staged, true);
    assert.equal(stagedPo.frame.staged, true);
    assert.equal(store.activeFrame().frameId, dash.frame.frameId);
    assert.equal(store.displayGroups().length, 1);

    // 2. Discarding a superseded staged workspace removes it cleanly without leaving orphaned tabs
    const discardedPo = store.discardStagedFrame(stagedPo.frame.frameId);
    assert.equal(discardedPo.discarded, true);
    assert.equal(store.groups().length, 1);
    assert.equal(store.activeFrame().frameId, dash.frame.frameId);

    // 3. Committing a finished staged workspace switches active target and reveals tab pill
    const stagedPr = store.openWorkspace({
        moduleKey: 'requisitions',
        label: 'Purchase Requisition',
        url: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
        stageOnly: true,
    });
    now += 400;
    const committed = store.commitStagedFrame(stagedPr.frame.frameId);
    assert.equal(committed.ok, true);
    assert.equal(store.activeFrame().frameId, stagedPr.frame.frameId);
    assert.equal(store.displayGroups().length, 2);
});

test('computeWaterFillTabCap progressively shrinks widest tabs down to the 112px minimum floor', () => {
    // 1. Plenty of viewport width: retains maxCap without shrinking
    assert.equal(
        computeWaterFillTabCap({ pillWidths: [100, 180, 195], overheadPx: 16, budgetPx: 940, minCapPx: 112, maxCapPx: 248 }),
        248,
    );

    // 2. Mild pressure: short tab (96px) untouched while wider tabs equalize cleanly at ~133px
    assert.equal(
        computeWaterFillTabCap({ pillWidths: [96, 150, 165, 175, 195, 195, 195], overheadPx: 43, budgetPx: 940, minCapPx: 112, maxCapPx: 248 }),
        133,
    );

    // 3. Saturated tabbar: stops at minimum floor (112px) so tabs stay readable and scrolling activates
    assert.equal(
        computeWaterFillTabCap({ pillWidths: [96, 120, 145, 150, 165, 175, 195, 195, 195], overheadPx: 53, budgetPx: 940, minCapPx: 112, maxCapPx: 248 }),
        112,
    );

    // 4. Per-pill minimum floor protects stacked multi-page pills (136px) while regular tabs stay at 112px
    assert.equal(
        computeWaterFillTabCap({
            pillWidths: [
                { width: 96, minWidth: 112 },
                { width: 199, minWidth: 136 },
                { width: 195, minWidth: 112 },
                { width: 195, minWidth: 112 },
                { width: 195, minWidth: 112 },
                { width: 195, minWidth: 112 },
                { width: 195, minWidth: 112 },
            ],
            overheadPx: 43,
            budgetPx: 900,
            minCapPx: 112,
            maxCapPx: 248,
        }),
        125,
    );

    // 5. Empty or invalid input guards safely to maxCap
    assert.equal(
        computeWaterFillTabCap({ pillWidths: [], overheadPx: 0, budgetPx: 800, minCapPx: 112, maxCapPx: 248 }),
        248,
    );
});

function createFakeTimerHarness() {
    let nowMs = 0;
    let seq = 0;
    const tasks = new Map();

    return {
        now: () => nowMs,
        timers: {
            now: () => nowMs,
            setTimeout(fn, ms) {
                const id = ++seq;
                tasks.set(id, { fn, at: nowMs + Math.max(0, Number(ms) || 0) });
                return id;
            },
            clearTimeout(id) {
                tasks.delete(id);
            },
            raf(fn) {
                const id = ++seq;
                tasks.set(id, { fn, at: nowMs + 16 });
                return id;
            },
            microtask(fn) {
                fn();
            },
        },
        advanceBy(deltaMs) {
            const target = nowMs + deltaMs;
            while (true) {
                let nextId = null;
                let nextTask = null;
                for (const [id, task] of tasks.entries()) {
                    if (task.at <= target && (!nextTask || task.at < nextTask.at || (task.at === nextTask.at && id < nextId))) {
                        nextId = id;
                        nextTask = task;
                    }
                }
                if (!nextTask) break;
                tasks.delete(nextId);
                nowMs = nextTask.at;
                nextTask.fn();
            }
            nowMs = target;
        },
    };
}

test('WorkspaceSessionStore hides staged sessions until render completes while still protecting queued capacity', () => {
    let now = 30_000;
    const store = new WorkspaceSessionStore({
        maxSessions: 5,
        maxLiveFrames: 3,
        staleAfterMs: 120_000,
        now: () => now,
        catalog: SAMPLE_CATALOG,
        indexPaths: SAMPLE_INDEX_PATHS,
    });

    const dash = store.seedInitial({
        moduleKey: 'dashboard',
        label: 'Dashboard',
        url: `${ORIGIN}${PREFIX}/purchasing/dashboard`,
    });

    now += 10;
    const po1 = store.openWorkspace({
        moduleKey: 'purchase-orders',
        label: 'Purchase Order',
        url: `${ORIGIN}${PREFIX}/purchasing/purchase-orders`,
        stageOnly: true,
        showSessionWhileStaged: false,
    });
    now += 10;
    const po2 = store.openWorkspace({
        moduleKey: 'purchase-orders',
        label: 'Purchase Order',
        url: `${ORIGIN}${PREFIX}/purchasing/purchase-orders`,
        stageOnly: true,
        showSessionWhileStaged: false,
    });
    now += 10;
    const ship = store.openWorkspace({
        moduleKey: 'shipments',
        label: 'Shipments & Logistics',
        url: `${ORIGIN}${PREFIX}/purchasing/shipments`,
        stageOnly: true,
        showSessionWhileStaged: false,
    });
    now += 10;
    const pr = store.openWorkspace({
        moduleKey: 'requisitions',
        label: 'Purchase Requisition',
        url: `${ORIGIN}${PREFIX}/purchasing/requisitions`,
        stageOnly: true,
        showSessionWhileStaged: false,
    });

    // While rendering on server, Dashboard stays active and staged sessions are omitted from the session strip
    assert.equal(store.activeFrame().frameId, dash.frame.frameId);
    assert.deepEqual(store.displayGroups().map((g) => g.groupId), [dash.group.groupId]);
    assert.equal(store.totalFrames(), 5);

    // Next open hits maxSessions=5 while all non-active frames are staged -> blocks instead of evicting staged items
    const overflow = store.openWorkspace({
        moduleKey: 'claims',
        label: 'Material Claims',
        url: `${ORIGIN}${PREFIX}/purchasing/claims`,
        stageOnly: true,
        showSessionWhileStaged: false,
    });
    assert.equal(overflow.blocked, true);

    // Committing each finished render reveals its session in the bar simultaneously
    now += 200;
    const commit1 = store.commitStagedFrame(po1.frame.frameId, { activate: true });
    assert.equal(commit1.ok, true);
    assert.equal(commit1.activated, true);
    assert.equal(store.activeFrame().frameId, po1.frame.frameId);
    assert.deepEqual(store.displayGroups().map((g) => g.groupId), [dash.group.groupId, po1.group.groupId]);

    now += 220;
    const commit2 = store.commitStagedFrame(po2.frame.frameId, { activate: true });
    assert.equal(commit2.ok, true);
    assert.equal(store.activeFrame().frameId, po2.frame.frameId);
    const groupsAfter2 = store.displayGroups();
    assert.equal(groupsAfter2[1].duplicateIndex, 1);
    assert.equal(groupsAfter2[2].duplicateIndex, 2);

    // Child stagedNew hides child pill until ready while keeping parent visible
    now += 100;
    const child = store.openChildFrame({
        sourceFrameId: po2.frame.frameId,
        label: 'PO-001',
        url: `${ORIGIN}${PREFIX}/purchasing/purchase-orders/PO001`,
        stageOnly: true,
        showSessionWhileStaged: false,
    });
    assert.equal(child.created, true);
    assert.equal(store.displayGroups().find((g) => g.groupId === po2.group.groupId).frames.length, 1);
    store.commitStagedFrame(child.frame.frameId, { activate: true });
    assert.equal(store.displayGroups().find((g) => g.groupId === po2.group.groupId).frames.length, 2);
});

test('WorkspaceNavQueue steps sequentially in strict FIFO click order with 220ms cadence and manages stage slow loader', () => {
    const harness = createFakeTimerHarness();
    const started = [];
    const committed = [];
    const timeouts = [];
    const dataTimeouts = [];
    let loaderShownCount = 0;
    let loaderHiddenCount = 0;

    const queue = new WorkspaceNavQueue({
        maxConcurrent: 2,
        slowThresholdMs: 2500,
        stepIntervalMs: 220,
        slotTimeoutMs: 15000,
        dataReadyTimeoutMs: 12000,
        timers: harness.timers,
        onStartSlot: (entry) => started.push(entry.frameId),
        onCommitReady: (entry, outcome) => committed.push({ frameId: entry.frameId, activate: outcome.activate, at: harness.now() }),
        onSlowThreshold: () => { loaderShownCount += 1; },
        onHideLoader: () => { loaderHiddenCount += 1; },
        onSlotTimeout: (entry) => timeouts.push(entry.frameId),
        onDataTimeout: (entry) => dataTimeouts.push(entry.frameId),
    });

    const poAnchor = { id: 'sidebar-po' };

    queue.enqueue({ frameId: 'po1', groupId: 'g1', label: 'PO #1', triggerEl: poAnchor });
    queue.enqueue({ frameId: 'po2', groupId: 'g2', label: 'PO #2', triggerEl: poAnchor });
    queue.enqueue({ frameId: 'ship', groupId: 'g3', label: 'Shipments' });
    queue.enqueue({ frameId: 'pr', groupId: 'g4', label: 'Requisitions' });

    assert.deepEqual(started, ['po1', 'po2']);
    assert.equal(queue.activeCount(), 2);
    assert.equal(queue.queuedCount(), 2);
    assert.deepEqual(queue.commitOrder(), ['po1', 'po2', 'ship', 'pr']);
    assert.equal(queue.isTriggerPending(poAnchor), true);

    // Out-of-order completion: po2 finishes BEFORE po1 -> frees slot for ship, but holds po2 behind po1 in FIFO commit order!
    harness.advanceBy(800);
    const resPo2 = queue.complete('po2');
    assert.equal(resPo2.handled, true);
    assert.equal(resPo2.deferred, true);
    assert.deepEqual(committed, [], 'po2 must wait for older po1 before appearing');
    assert.deepEqual(started, ['po1', 'po2', 'ship']);
    assert.equal(queue.isTriggerPending(poAnchor), true);

    // po1 finishes HTML and enters waiting-data (DataTables AJAX still running)
    harness.advanceBy(200);
    assert.equal(queue.markDocumentLoaded('po1', { awaitingData: true }), true);
    assert.equal(queue.activeCount(), 2);
    assert.equal(queue.queuedCount(), 1);

    // Crosses 2500ms threshold -> stage loader appears
    harness.advanceBy(1600);
    assert.equal(loaderShownCount, 1);
    assert.equal(queue.isLoaderShown(), true);

    // po1 completes at t=2600ms -> hides loader, reveals & activates po1 IMMEDIATELY; schedules 220ms step timer before po2!
    const resPo1 = queue.complete('po1');
    assert.equal(resPo1.activate, true);
    assert.equal(loaderHiddenCount, 1);
    assert.equal(queue.isLoaderShown(), false);
    assert.deepEqual(started, ['po1', 'po2', 'ship', 'pr']);
    assert.deepEqual(committed, [{ frameId: 'po1', activate: true, at: 2600 }]);

    // After 219ms po2 is still stepping; at +220ms (t=2820ms) po2 steps in and activates cleanly
    harness.advanceBy(219);
    assert.equal(committed.length, 1);
    harness.advanceBy(1);
    assert.deepEqual(committed, [
        { frameId: 'po1', activate: true, at: 2600 },
        { frameId: 'po2', activate: true, at: 2820 },
    ]);

    // Ship finishes at 2900ms (80ms after po2) -> waits remaining 140ms, then activates at 3040ms; pr waits 220ms after ship -> 3260ms
    harness.advanceBy(80);
    queue.complete('ship');
    queue.complete('pr');
    assert.equal(committed.length, 2);
    harness.advanceBy(140);
    assert.equal(committed.at(-1).frameId, 'ship');
    assert.equal(committed.at(-1).activate, true);
    harness.advanceBy(220);
    assert.equal(committed.at(-1).frameId, 'pr');
    assert.equal(committed.at(-1).activate, true);
    assert.equal(queue.pendingCommitsCount(), 0);
    assert.equal(queue.isTriggerPending(poAnchor), false);

    // Manual prioritize & clearAutoFocus behavior
    queue.enqueue({ frameId: 'm1', groupId: 'gm1', label: 'M1' });
    queue.enqueue({ frameId: 'm2', groupId: 'gm2', label: 'M2' });
    queue.enqueue({ frameId: 'm3', groupId: 'gm3', label: 'M3' });
    queue.enqueue({ frameId: 'm4', groupId: 'gm4', label: 'M4' });
    assert.equal(queue.prioritize('m3'), true);
    assert.equal(queue.commitOrder()[0], 'm3');
    queue.complete('m1');
    assert.equal(started.at(-1), 'm3', 'Prioritized item dequeues before older queued m4');

    // Slow loader after 2500ms -> manual tab click calls clearAutoFocus -> hides loader & prevents stealing focus later
    harness.advanceBy(2600);
    assert.equal(loaderShownCount, 2);
    queue.clearAutoFocus();
    assert.equal(loaderHiddenCount, 2);
    const prevCommitLen = committed.length;
    queue.complete('m3');
    assert.equal(committed.length, prevCommitLen + 1);
    assert.equal(committed.at(-1).activate, false, 'Cleared autoFocus keeps new session ready in bar without stealing user focus');
    assert.deepEqual(timeouts, []);

    // Verify 12s dataReadyTimeout fires cleanly on stalled waiting-data entry
    queue.markDocumentLoaded('m2', { awaitingData: true });
    harness.advanceBy(12100);
    assert.deepEqual(dataTimeouts, ['m2']);

    // Verify cancelling/failing stalled head immediately unblocks ready entry behind it
    const failCommitted = [];
    const failQueue = new WorkspaceNavQueue({
        maxConcurrent: 2,
        slowThresholdMs: 2500,
        stepIntervalMs: 220,
        timers: harness.timers,
        onCommitReady: (entry) => failCommitted.push(entry.frameId),
    });
    failQueue.enqueue({ frameId: 'x1', groupId: 'gx1', label: 'X1' });
    failQueue.enqueue({ frameId: 'x2', groupId: 'gx2', label: 'X2' });
    harness.advanceBy(300);
    failQueue.complete('x2');
    assert.deepEqual(failCommitted, [], 'x2 waits behind stalled x1');
    failQueue.cancel('x1', 'closed');
    harness.advanceBy(300);
    assert.deepEqual(failCommitted, ['x2'], 'Cancelling stalled head unblocks queued follower');
});

test('createEmbedReadinessController waits for serverSide DataTables draw.dt and boot GET fetches before signaling ready', async () => {
    const harness = createFakeTimerHarness();
    let readyDetail = null;

    const ctrl = createEmbedReadinessController({
        origin: ORIGIN,
        maxDataWaitMs: 12000,
        timers: harness.timers,
        onReady: (detail) => { readyDetail = detail; },
    });

    // 1. DataTable initializes during boot
    const poTable = { id: 'poTable' };
    ctrl.onTableInitStart(poTable);
    ctrl.onTablePreXhr(poTable);
    ctrl.onTableProcessing(poTable, true);

    // 2. Also simulate an initial GET fetch during boot window plus ignored background endpoint
    const tracked = ctrl.onRequestStart('req-1', { url: `${ORIGIN}${PREFIX}/purchasing/comparison/data`, method: 'GET' });
    const ignored = ctrl.onRequestStart('req-poll', { url: `${ORIGIN}/notifications/unread-count`, method: 'GET' });
    assert.equal(tracked, true);
    assert.equal(ignored, false);
    assert.equal(isTrackableBootGetRequest({ url: 'https://other.example.com/data', method: 'GET', origin: ORIGIN }), false);
    assert.equal(isTrackableBootGetRequest({ url: `${ORIGIN}/broadcasting/auth`, method: 'POST', origin: ORIGIN }), false);

    // 3. Even after DOMContentLoaded & window.load finish, page must NOT be ready while DataTable AJAX runs!
    ctrl.markDomReady();
    ctrl.markWindowLoaded();
    harness.advanceBy(50);
    assert.equal(ctrl.isReady, false);
    assert.equal(readyDetail, null);

    // Background polling started AFTER boot settle window closes must not re-block readiness
    assert.equal(ctrl.onRequestStart('late-poll', { url: `${ORIGIN}${PREFIX}/exports`, method: 'GET' }), false);

    // 4. Boot fetch finishes, still waiting for DataTable draw.dt
    ctrl.onRequestEnd('req-1');
    harness.advanceBy(50);
    assert.equal(ctrl.isReady, false);

    // 5. DataTable draw.dt completes -> waits 1 paint rAF then resolves whenReady()!
    ctrl.onTableSettled(poTable);
    assert.equal(ctrl.isReady, false, 'Allows 1 paint frame for rendered tbody rows');
    harness.advanceBy(20);
    assert.equal(ctrl.isReady, true);
    const resolved = await ctrl.whenReady();
    assert.equal(resolved.reason, 'settled');
    assert.equal(readyDetail.reason, 'settled');

    // 6. Failed DataTable (error.dt / processing=false) still settles cleanly so error UI displays
    const errHarness = createFakeTimerHarness();
    const errCtrl = createEmbedReadinessController({
        origin: ORIGIN,
        maxDataWaitMs: 12000,
        timers: errHarness.timers,
    });
    const brokenTable = { id: 'brokenTable' };
    errCtrl.onTablePreXhr(brokenTable);
    errCtrl.markWindowLoaded();
    errHarness.advanceBy(30);
    assert.equal(errCtrl.isReady, false);
    errCtrl.onTableProcessing(brokenTable, false);
    errHarness.advanceBy(30);
    assert.equal(errCtrl.isReady, true);
});

test('workspace-shell.css group morph uses dedicated easing, asymmetric 400/340ms tokens, and entering groups follow the expand duration', () => {
    const testDir = dirname(fileURLToPath(import.meta.url));
    const css = readFileSync(resolve(testDir, '../../resources/css/workspace-shell.css'), 'utf8');

    assert.equal(css.includes('--ui-easing-workspace-morph: cubic-bezier(0.4, 0, 0.2, 1);'), true);
    assert.equal(css.includes('--ui-motion-workspace-reveal: 240ms;'), true);
    assert.equal(css.includes('--ui-motion-workspace-reveal-delay: 110ms;'), true);
    assert.match(
        css,
        /\.workspace-session-group\.is-entering,\s*\.workspace-session-group\.is-expanding-group\s*\{\s*--workspace-group-motion-duration:\s*var\(--ui-motion-workspace-expand/,
    );

    const groupRule = css.match(/\.workspace-session-group\.is-entering,\s*\.workspace-session-group\.is-morphing,\s*\.workspace-session-group--ghost\.is-closing\s*\{[^}]*\}/);
    assert.ok(groupRule, 'group morph rule must exist');
    assert.equal(groupRule[0].includes('var(--ui-easing-workspace)'), false, 'group width morph must not use the front-loaded hover easing');
    assert.equal(groupRule[0].includes('var(--ui-easing-workspace-morph)'), true);
});

test('resolveTransitionSettleMs derives the settle timer from computed transition durations and delays', () => {
    assert.equal(resolveTransitionSettleMs('0.4s', '0s'), 480);
    assert.equal(resolveTransitionSettleMs('0.4s, 240ms', '0s, 110ms'), 480);
    assert.equal(resolveTransitionSettleMs('0.24s, 0.4s', '0.11s, 0s', { bufferMs: 0 }), 400);
    assert.equal(resolveTransitionSettleMs('0.1s', '0s', { floorMs: 420 }), 420);
    assert.equal(resolveTransitionSettleMs('', '', { floorMs: 420 }), 420);
    assert.equal(resolveTransitionSettleMs(undefined, undefined, { floorMs: 300 }), 300);
    assert.equal(resolveTransitionSettleMs('garbage', '-1s', { floorMs: 0, bufferMs: 0 }), 0);
});

test('normalizeShortcutsLayout safely migrates legacy splitRatio payload, preserves sliver weights, and deduplicates minimizedOrder', () => {
    const legacy = normalizeShortcutsLayout({
        splitRatio: 24,
        minimized: { favorites: false, bookmarks: true, frequent: false },
    });
    assert.deepEqual(legacy.minimized, { favorites: false, bookmarks: true, frequent: false });
    assert.deepEqual(legacy.minimizedOrder, ['bookmarks']);
    assert.deepEqual(legacy.weights, DEFAULT_SHORTCUTS_WEIGHTS);

    const ordered = normalizeShortcutsLayout({
        weights: { favorites: 0.25, bookmarks: 50, frequent: 49.75 },
        minimized: { favorites: false, bookmarks: true, frequent: true },
        minimizedOrder: ['frequent', 'favorites', 'frequent', 'unknown', 'bookmarks'],
    });
    assert.deepEqual(ordered.minimizedOrder, ['frequent', 'bookmarks']);
    assert.ok(ordered.weights.favorites >= 0.01 && ordered.weights.favorites < 1);
});

test('resolveVisibleShortcutsSplitters and resolveShortcutsSplitterPair expose only active horizontal dividers', () => {
    assert.deepEqual(resolveVisibleShortcutsSplitters({}), ['favorites-bookmarks', 'bookmarks-frequent']);
    assert.deepEqual(resolveVisibleShortcutsSplitters({ favorites: true }), ['bookmarks-frequent']);
    assert.deepEqual(resolveVisibleShortcutsSplitters({ bookmarks: true }), ['favorites-bookmarks']);
    assert.deepEqual(resolveVisibleShortcutsSplitters({ frequent: true }), ['favorites-bookmarks']);
    assert.deepEqual(resolveVisibleShortcutsSplitters({ bookmarks: true, frequent: true }), []);

    assert.deepEqual(resolveShortcutsSplitterPair('favorites-bookmarks', {}), ['favorites', 'bookmarks']);
    assert.deepEqual(resolveShortcutsSplitterPair('bookmarks-frequent', {}), ['bookmarks', 'frequent']);
    assert.equal(resolveShortcutsSplitterPair('favorites-bookmarks', { favorites: true }), null);
    assert.deepEqual(resolveShortcutsSplitterPair('bookmarks-frequent', { favorites: true }), ['bookmarks', 'frequent']);
    assert.deepEqual(resolveShortcutsSplitterPair('favorites-bookmarks', { bookmarks: true }), ['favorites', 'frequent']);
    assert.equal(resolveShortcutsSplitterPair('bookmarks-frequent', { bookmarks: true }), null);
    assert.deepEqual(resolveShortcutsSplitterPair('favorites-bookmarks', { frequent: true }), ['favorites', 'bookmarks']);
    assert.equal(resolveShortcutsSplitterPair('bookmarks-frequent', { frequent: true }), null);
    assert.equal(resolveShortcutsSplitterPair('favorites-bookmarks', { bookmarks: true, frequent: true }), null);
    assert.equal(resolveShortcutsSplitterPair('bookmarks-frequent', { bookmarks: true, frequent: true }), null);
});

test('resizeShortcutsPairByDelta isolates width changes to the adjacent pair, allows 0px collapse, and removes minimized panes from flex width', () => {
    assert.ok(MIN_SHORTCUTS_PANE_WIDTH_PX >= 0 && MIN_SHORTCUTS_PANE_WIDTH_PX <= 3);
    const boardWidthPx = 1000;
    const minimized = { favorites: false, bookmarks: false, frequent: false };
    const startSnap = computeOpenPaneWidthPx(DEFAULT_SHORTCUTS_WEIGHTS, minimized, boardWidthPx);

    // 1. Resize between Favorites & Bookmarks -> Frequently Used must not shift
    const resize1 = resizeShortcutsPairByDelta({
        weights: DEFAULT_SHORTCUTS_WEIGHTS,
        minimized,
        splitterKey: 'favorites-bookmarks',
        deltaPx: 90,
        boardWidthPx,
    });
    assert.equal(resize1.changed, true);
    const snap1 = computeOpenPaneWidthPx(resize1.weights, minimized, boardWidthPx);
    assert.ok(Math.abs(snap1.widthsPx.frequent - startSnap.widthsPx.frequent) < 0.001, 'Frequently Used width must stay untouched');
    assert.ok(Math.abs((snap1.widthsPx.favorites - startSnap.widthsPx.favorites) - 90) < 0.01);

    // 2. Extreme drag on Bookmarks <-> Frequently Used collapses Bookmarks cleanly to 0px while keeping normalized weight > 0
    const resizeExtreme = resizeShortcutsPairByDelta({
        weights: resize1.weights,
        minimized,
        splitterKey: 'bookmarks-frequent',
        deltaPx: -800,
        boardWidthPx,
    });
    const normalizedExtreme = normalizeShortcutsLayout({ weights: resizeExtreme.weights, minimized });
    assert.ok(normalizedExtreme.weights.bookmarks > 0 && normalizedExtreme.weights.bookmarks <= 0.02);
    const snap2 = computeOpenPaneWidthPx(normalizedExtreme.weights, minimized, boardWidthPx);
    assert.ok(Math.abs(snap2.widthsPx.favorites - snap1.widthsPx.favorites) < 0.25, 'Favorites width must stay virtually untouched when dragging bookmarks-frequent');
    assert.ok(snap2.widthsPx.bookmarks >= MIN_SHORTCUTS_PANE_WIDTH_PX, 'Bookmarks must stay non-negative');
    assert.ok(snap2.widthsPx.bookmarks <= 0.5, 'Extreme drag must collapse pane interior below 0.5px so no white strip remains');
    assert.ok(snap2.widthsPx.frequent >= MIN_SHORTCUTS_PANE_WIDTH_PX, 'Frequently Used must respect minimum floor');
    const totalUsed = snap2.widthsPx.favorites + snap2.widthsPx.bookmarks + snap2.widthsPx.frequent + (2 * SHORTCUTS_SPLITTER_WIDTH_PX);
    assert.ok(Math.abs(totalUsed - boardWidthPx) < 0.01, 'Total pane + splitter widths must equal boardWidthPx with zero overlap');

    // 3. Minimized bookmarks dock leaves 0px horizontal reservation and only 1 visible splitter
    const minBookmarks = { favorites: false, bookmarks: true, frequent: false };
    const bridged = resizeShortcutsPairByDelta({
        weights: DEFAULT_SHORTCUTS_WEIGHTS,
        minimized: minBookmarks,
        splitterKey: 'favorites-bookmarks',
        deltaPx: 120,
        boardWidthPx,
    });
    const snapBridged = computeOpenPaneWidthPx(bridged.weights, minBookmarks, boardWidthPx);
    assert.equal(snapBridged.widthsPx.bookmarks, 0);
    assert.ok(Math.abs(
        (snapBridged.widthsPx.favorites + snapBridged.widthsPx.frequent + SHORTCUTS_SPLITTER_WIDTH_PX)
        - boardWidthPx,
    ) < 0.01);

    // 4. Shrinking board width from 1400px -> 760px clamps sub-2px weights back to at least 2px per open pane
    const clampedWeights = clampOpenPaneWeights({
        weights: { favorites: 0.05, bookmarks: 99, frequent: 0.95 },
        minimized,
        boardWidthPx: 760,
    });
    const snapNarrow = computeOpenPaneWidthPx(clampedWeights, minimized, 760);
    assert.ok(snapNarrow.widthsPx.favorites >= MIN_SHORTCUTS_PANE_WIDTH_PX - 0.01);
    assert.ok(snapNarrow.widthsPx.bookmarks >= MIN_SHORTCUTS_PANE_WIDTH_PX - 0.01);
    assert.ok(snapNarrow.widthsPx.frequent >= MIN_SHORTCUTS_PANE_WIDTH_PX - 0.01);
});

test('after sign-in the first page opens only once the portal document has loaded', () => {
    const shellJs = readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '../../resources/js/workspace-shell.js'), 'utf8');
    const block = shellJs.match(/const deferredSrc = ssrFrameEl\.dataset\.workspaceDeferredSrc;[\s\S]*?\n {16}\}\n/);
    assert.ok(block, 'the deferred first page must be handled where the server-rendered iframe is adopted');

    const open = new Function('ssrFrameEl', 'frames', 'seeded', 'window', 'document', block[0]);
    for (const loadedAlready of [false, true]) {
        const attributes = {};
        const frame = { dataset: { workspaceDeferredSrc: '/purchasing/requisitions?_embed=1' }, getAttribute: (name) => attributes[name] ?? null };
        Object.defineProperty(frame, 'src', { set: (value) => { attributes.src = value; } });
        let onLoad = null;
        const timers = [];
        const win = { setTimeout: (callback) => timers.push(callback), addEventListener: (type, callback) => { assert.equal(type, 'load'); onLoad = callback; } };

        open(frame, new Map([['f1', frame]]), { frame: { frameId: 'f1' } }, win, { readyState: loadedAlready ? 'complete' : 'interactive' });
        assert.equal(attributes.src, undefined, 'a page started before the load event keeps the browser loading sign on');
        onLoad?.();
        assert.equal(attributes.src, undefined, 'not inside the load event either');
        timers.forEach((callback) => callback());
        assert.equal(attributes.src, '/purchasing/requisitions?_embed=1');
    }
});

test('workspace-shell.js clears stage loading indicator when initialReadyResolve runs or booting on #shortcuts', () => {
    const testDir = dirname(fileURLToPath(import.meta.url));
    const shellJs = readFileSync(resolve(testDir, '../../resources/js/workspace-shell.js'), 'utf8');

    const resolveBlock = shellJs.match(/initialReadyResolve\s*=\s*\(\)\s*=>\s*\{[\s\S]*?\n\s*\};/);
    assert.ok(resolveBlock, 'initialReadyResolve handler must exist');
    assert.equal(
        resolveBlock[0].includes('syncStageControls()'),
        true,
        'initialReadyResolve must re-sync stage controls so .is-loading clears even when no iframe finalize runs',
    );

    const shortcutsBoot = shellJs.match(/if\s*\([\s\S]*?window\.location\.hash\s*===\s*`#\$\{SHORTCUTS_KEY\}`[\s\S]*?\)\s*\{[\s\S]*?\n\s*\}\s*else\s*\{/);
    assert.ok(shortcutsBoot, '#shortcuts boot branch must exist');
    const resolveIdx = shortcutsBoot[0].indexOf('initialReadyResolve');
    const notifyIdx = shortcutsBoot[0].indexOf('notifyActiveSurface');
    assert.ok(resolveIdx !== -1 && notifyIdx !== -1 && resolveIdx < notifyIdx, '#shortcuts boot must resolve initialReady before notifyActiveSurface');
});

test('workspace-shell.js wires bottom-dock minimize/restore, narrow sliver class, and cursor-tracking splitter grip', () => {
    const testDir = dirname(fileURLToPath(import.meta.url));
    const shellJs = readFileSync(resolve(testDir, '../../resources/js/workspace-shell.js'), 'utf8');
    const shellCss = readFileSync(resolve(testDir, '../../resources/css/workspace-shell.css'), 'utf8');
    const splitterJs = readFileSync(resolve(testDir, '../../resources/js/splitter.js'), 'utf8');

    assert.equal(shellJs.includes('[data-shortcuts-dock]'), true);
    assert.equal(shellJs.includes('data-shortcuts-pane-restore='), true);
    assert.equal(shellJs.includes("paneEl.classList.toggle('is-sliver', isSliver)"), true);
    assert.equal(shellJs.includes("paneEl.classList.toggle('is-sliver-collapsed', isSliverCollapsed)"), true);
    assert.equal(shellCss.includes('.workspace-shortcuts-pane.is-sliver > *'), false);
    assert.equal(shellCss.includes('.workspace-shortcuts-pane.is-sliver .workspace-shortcuts-pane__header > *'), true);
    assert.equal(shellCss.includes('.workspace-shortcuts-pane.is-sliver .workspace-shortcuts-pane__body'), true);
    assert.equal(shellCss.includes('.workspace-shortcuts-pane.is-sliver-collapsed'), true);
    assert.equal(shellJs.includes("from './splitter.js'"), true);
    assert.equal(shellJs.includes('syncSplitterGripY(splitterEl, event.clientY)'), true);
    assert.equal(splitterJs.includes("'--splitter-grip-y'"), true);
    assert.equal(shellJs.includes("splitterEl.addEventListener('pointerenter'"), true);
    assert.equal(shellJs.includes('resolveVisibleShortcutsSplitters(shortcutsLayout.minimized)'), true);
});

test('workspace and page transitions run ease-in enter and ease-out exit simultaneously over page fade duration', () => {
    const testDir = dirname(fileURLToPath(import.meta.url));
    const shellCss = readFileSync(resolve(testDir, '../../resources/css/workspace-shell.css'), 'utf8');
    const appCss = readCssWithImports(resolve(testDir, '../../resources/css/app.css'));
    const shellJs = readFileSync(resolve(testDir, '../../resources/js/workspace-shell.js'), 'utf8');

    assert.equal(appCss.includes('--ui-easing-enter: ease-in;'), true);
    assert.equal(appCss.includes('--ui-easing-exit: ease-out;'), true);

    const pageFadeRule = appCss.match(/\.ui-page-fade\s*\{[\s\S]*?\}/);
    assert.ok(pageFadeRule, '.ui-page-fade rule must exist');
    assert.equal(pageFadeRule[0].includes('var(--ui-easing-enter, ease-in)'), true);

    const stageRule = shellCss.match(/\.content-area\.workspace-stage\s*\{[\s\S]*?\}/);
    assert.ok(stageRule, '.content-area.workspace-stage rule must exist');
    assert.equal(stageRule[0].includes('background: var(--ui-workspace-bg);'), true);

    const activePanelRule = shellCss.match(/\.workspace-panel\.is-active\s*\{[\s\S]*?\}/);
    assert.ok(activePanelRule, '.workspace-panel.is-active rule must exist');
    assert.equal(activePanelRule[0].includes('var(--ui-page-fade-duration, 500ms)'), true);
    assert.equal(activePanelRule[0].includes('var(--ui-easing-enter, ease-in)'), true);

    const leavingPanelRule = shellCss.match(/\.workspace-panel\.is-leaving\s*\{[\s\S]*?\}/);
    assert.ok(leavingPanelRule, '.workspace-panel.is-leaving rule must exist');
    assert.equal(leavingPanelRule[0].includes('animation: workspace-panel-leave var(--ui-page-fade-duration, 500ms) var(--ui-easing-exit, ease-out) both;'), true);

    const leaveKeyframes = shellCss.match(/@keyframes workspace-panel-leave\s*\{[\s\S]*?\n\}/);
    assert.ok(leaveKeyframes, '@keyframes workspace-panel-leave must exist');
    assert.equal(leaveKeyframes[0].includes('opacity: var(--workspace-leave-opacity, 1);'), true);
    assert.equal(leaveKeyframes[0].includes('opacity: 0;'), true);

    assert.equal(shellJs.includes("event.animationName === 'workspace-panel-leave'"), true);
    assert.equal(shellJs.includes("panel.style.removeProperty('--workspace-leave-opacity')"), true);
    assert.equal(shellJs.includes("panel.setAttribute('aria-hidden', 'true');"), true);
    assert.equal(shellJs.includes("panel.removeAttribute('aria-hidden');"), true);
    assert.equal(shellJs.includes('panel.inert = true;'), true);
    assert.equal(shellJs.includes('panel.inert = false;'), true);
});

test('WorkspaceSessionStore enforces pinned/unpinned zone partitioning, maxPinnedSessions cap, and duplicate placement', () => {
    let clock = 1000;
    const store = new WorkspaceSessionStore({
        maxSessions: 12,
        maxPinnedSessions: 2,
        now: () => (clock += 100),
        catalog: SAMPLE_CATALOG,
        indexPaths: SAMPLE_INDEX_PATHS,
    });

    const a = store.openWorkspace({ moduleKey: 'dashboard', label: 'Dashboard', url: `${ORIGIN}${PREFIX}/purchasing/dashboard` });
    const b = store.openWorkspace({ moduleKey: 'quotations', label: 'Quotation', url: `${ORIGIN}${PREFIX}/purchasing/quotations` });
    const c = store.openWorkspace({ moduleKey: 'shipments', label: 'Shipments', url: `${ORIGIN}${PREFIX}/purchasing/shipments` });

    // Pin c -> moves to index 0 (end of pinned zone)
    const pinC = store.pinGroup(c.group.groupId);
    assert.equal(pinC.changed, true);
    assert.equal(pinC.pinned, true);
    assert.deepEqual(store.groups().map((g) => g.groupId), [c.group.groupId, a.group.groupId, b.group.groupId]);

    // Pin b -> moves to index 1 (end of pinned zone, right after c)
    const pinB = store.pinGroup(b.group.groupId);
    assert.equal(pinB.changed, true);
    assert.deepEqual(store.groups().map((g) => g.groupId), [c.group.groupId, b.group.groupId, a.group.groupId]);

    // Pinning a exceeds maxPinnedSessions=2
    const pinA = store.pinGroup(a.group.groupId);
    assert.equal(pinA.changed, false);
    assert.equal(pinA.blocked, true);
    assert.equal(pinA.reason, 'max_pinned_reached');

    // Duplicating a pinned group creates an unpinned copy at the start of the unpinned zone (index 2)
    const dup = store.duplicateGroup(c.group.groupId);
    assert.equal(dup.group.pinned, false);
    assert.deepEqual(store.groups().map((g) => g.groupId), [c.group.groupId, b.group.groupId, dup.group.groupId, a.group.groupId]);

    // Unpinning c moves it to the start of the unpinned zone (right after b)
    const unpinC = store.unpinGroup(c.group.groupId);
    assert.equal(unpinC.changed, true);
    assert.equal(unpinC.pinned, false);
    assert.deepEqual(store.groups().map((g) => g.groupId), [b.group.groupId, c.group.groupId, dup.group.groupId, a.group.groupId]);
});

test('WorkspaceSessionStore protects pinned groups from close, bulk close, and capacity eviction while allowing child close', () => {
    let clock = 2000;
    const store = new WorkspaceSessionStore({
        maxSessions: 4,
        maxPinnedSessions: 2,
        now: () => (clock += 100),
        catalog: SAMPLE_CATALOG,
        indexPaths: SAMPLE_INDEX_PATHS,
    });

    const p1 = store.openWorkspace({ moduleKey: 'purchase-orders', label: 'Purchase Order', url: `${ORIGIN}${PREFIX}/purchasing/purchase-orders` });
    store.markLoaded(p1.frame.frameId);
    store.pinGroup(p1.group.groupId);

    // Open child frame inside pinned group
    const child = store.openChildFrame({
        groupId: p1.group.groupId,
        sourceFrameId: p1.frame.frameId,
        label: 'PO-001',
        url: `${ORIGIN}${PREFIX}/purchasing/purchase-orders/1`,
    });
    store.markLoaded(child.frame.frameId);

    // Direct close of pinned parent / group is blocked unless force: true
    const blockedParent = store.closeFrame(p1.frame.frameId);
    assert.equal(blockedParent.closed, false);
    assert.equal(blockedParent.blockedByPin, true);

    const blockedGroup = store.closeGroup(p1.group.groupId);
    assert.equal(blockedGroup.closed, false);
    assert.equal(blockedGroup.blockedByPin, true);

    // Closing child frame inside pinned group succeeds and returns closedSnapshots
    const closedChild = store.closeFrame(child.frame.frameId);
    assert.equal(closedChild.closed, true);
    assert.equal(closedChild.closedSnapshots.length, 1);
    assert.equal(closedChild.closedSnapshots[0].role, 'child');
    assert.equal(store.getGroup(p1.group.groupId).frames.length, 1);

    // Open unpinned sessions to fill capacity (maxSessions=4)
    const u1 = store.openWorkspace({ moduleKey: 'quotations', label: 'Quotation', url: `${ORIGIN}${PREFIX}/purchasing/quotations` });
    store.markLoaded(u1.frame.frameId);
    const u2 = store.openWorkspace({ moduleKey: 'shipments', label: 'Shipments', url: `${ORIGIN}${PREFIX}/purchasing/shipments` });
    store.markLoaded(u2.frame.frameId);
    const u3 = store.openWorkspace({ moduleKey: 'claims', label: 'Claims', url: `${ORIGIN}${PREFIX}/purchasing/claims` });
    store.markLoaded(u3.frame.frameId);

    // Opening one more evicts oldest unpinned (u1), NEVER pinned p1 even though p1 is older
    const u4 = store.openWorkspace({ moduleKey: 'reports', label: 'Reports', url: `${ORIGIN}${PREFIX}/purchasing/reports` });
    assert.equal(u4.blocked, false);
    assert.ok(store.getGroup(p1.group.groupId), 'pinned group must survive capacity eviction');
    assert.equal(store.getGroup(u1.group.groupId), null, 'oldest clean unpinned group must be evicted');

    // closeGroupsToRight from u2 skips pinned groups and returns closedSnapshots for u3, u4
    const rightRes = store.closeGroupsToRight(u2.group.groupId);
    assert.equal(rightRes.closedSnapshots.length, 2);
    assert.ok(store.getGroup(p1.group.groupId));
    assert.ok(store.getGroup(u2.group.groupId));

    // closeAllGroups preserves pinned group p1 and activates it
    const allRes = store.closeAllGroups();
    assert.equal(allRes.closedSnapshots.length, 1);
    assert.equal(allRes.closedSnapshots[0].url, `${ORIGIN}${PREFIX}/purchasing/shipments`);
    assert.deepEqual(store.groups().map((g) => g.groupId), [p1.group.groupId]);
    assert.equal(store.activeTarget().groupId, p1.group.groupId);
});

test('WorkspaceSessionStore clamps moveGroup and moveGroupByOffset strictly within pinned and unpinned zones', () => {
    const store = new WorkspaceSessionStore({
        maxSessions: 10,
        maxPinnedSessions: 4,
        catalog: SAMPLE_CATALOG,
        indexPaths: SAMPLE_INDEX_PATHS,
    });

    const g1 = store.openWorkspace({ moduleKey: 'dashboard', label: 'Dashboard', url: `${ORIGIN}${PREFIX}/purchasing/dashboard` }).group;
    const g2 = store.openWorkspace({ moduleKey: 'quotations', label: 'Quotation', url: `${ORIGIN}${PREFIX}/purchasing/quotations` }).group;
    const g3 = store.openWorkspace({ moduleKey: 'shipments', label: 'Shipments', url: `${ORIGIN}${PREFIX}/purchasing/shipments` }).group;
    const g4 = store.openWorkspace({ moduleKey: 'reports', label: 'Reports', url: `${ORIGIN}${PREFIX}/purchasing/reports` }).group;

    store.pinGroup(g1.groupId);
    store.pinGroup(g2.groupId);
    // Order: [g1(P), g2(P), g3(U), g4(U)]

    // Moving g1 right stays inside pinned zone
    assert.equal(store.moveGroupByOffset(g1.groupId, 1).moved, true);
    assert.deepEqual(store.groups().map((g) => g.groupId), [g2.groupId, g1.groupId, g3.groupId, g4.groupId]);

    // Attempting to move g1 further right into unpinned zone is clamped (no-op)
    assert.equal(store.moveGroup(g1.groupId, 3).moved, false);
    assert.deepEqual(store.groups().map((g) => g.groupId), [g2.groupId, g1.groupId, g3.groupId, g4.groupId]);

    // Attempting to move unpinned g3 left into pinned zone is clamped (no-op)
    assert.equal(store.moveGroup(g3.groupId, 0).moved, false);

    // Moving unpinned g4 left swaps with g3 inside unpinned zone
    const moveU = store.moveGroupByOffset(g4.groupId, -1);
    assert.equal(moveU.moved, true);
    assert.equal(moveU.zoneIndex, 0);
    assert.equal(moveU.zoneTotal, 2);
    assert.deepEqual(store.groups().map((g) => g.groupId), [g2.groupId, g1.groupId, g4.groupId, g3.groupId]);

    const display = store.displayGroups();
    assert.equal(display[0].canMoveLeft, false);
    assert.equal(display[0].canMoveRight, true);
    assert.equal(display[1].canMoveLeft, true);
    assert.equal(display[1].canMoveRight, false);
    assert.equal(display[2].canMoveLeft, false);
    assert.equal(display[2].canMoveRight, true);
});

test('WorkspaceSessionStore seedHibernatedPinned restores pinned tabs hibernated without changing active target', () => {
    const store = new WorkspaceSessionStore({
        maxSessions: 10,
        maxPinnedSessions: 4,
        catalog: SAMPLE_CATALOG,
        indexPaths: SAMPLE_INDEX_PATHS,
    });

    const restored = store.seedHibernatedPinned({
        moduleKey: 'shipments',
        label: 'Shipments',
        url: `${ORIGIN}${PREFIX}/purchasing/shipments`,
    });
    assert.equal(restored.blocked, false);
    assert.equal(restored.group.pinned, true);
    assert.equal(restored.frame.hibernated, true);
    assert.equal(restored.frame.loading, false);
    assert.equal(store.isShortcutsActive(), true);

    const initial = store.seedInitial({
        moduleKey: 'dashboard',
        label: 'Dashboard',
        url: `${ORIGIN}${PREFIX}/purchasing/dashboard`,
        pinned: false,
    });
    assert.deepEqual(store.groups().map((g) => g.groupId), [restored.group.groupId, initial.group.groupId]);
    assert.equal(store.activeTarget().groupId, initial.group.groupId);
});

test('sanitizePersistedPinnedList and sanitizeRecentlyClosedList enforce same-origin, security allowlist, deduplication, and caps', () => {
    const raw = [
        { url: `${ORIGIN}${PREFIX}/purchasing/shipments?_embed=1`, label: 'Shipments', moduleKey: 'shipments', closedAt: 100 },
        { url: `${ORIGIN}${PREFIX}/purchasing/shipments`, label: 'Shipments Dup', moduleKey: 'shipments', closedAt: 200 },
        { url: 'https://evil.example.com/phish', label: 'Evil', moduleKey: 'evil', closedAt: 300 },
        { url: 'javascript:alert(1)', label: 'XSS', moduleKey: 'xss', closedAt: 400 },
        { url: `${ORIGIN}${PREFIX}/login`, label: 'Login', moduleKey: 'login', closedAt: 500 },
        { url: `${ORIGIN}${PREFIX}/profile/security`, label: 'Security', moduleKey: 'security', closedAt: 600 },
        { url: `${ORIGIN}${PREFIX}/exports/abc/download`, label: 'Download', moduleKey: 'exports', closedAt: 700 },
        { url: `${ORIGIN}${PREFIX}/purchasing/quotations?signature=secret`, label: 'Signed', moduleKey: 'quotations', closedAt: 800 },
        { url: `${ORIGIN}${PREFIX}/purchasing/quotations`, label: 'Quotations', moduleKey: 'quotations', closedAt: 900 },
    ];

    const pinned = sanitizePersistedPinnedList(raw, { origin: ORIGIN, pathPrefix: PREFIX, maxPinned: DEFAULT_MAX_PINNED_SESSIONS });
    assert.equal(pinned.length, 2);
    assert.deepEqual(pinned.map((item) => item.url), [
        `${ORIGIN}${PREFIX}/purchasing/shipments`,
        `${ORIGIN}${PREFIX}/purchasing/quotations`,
    ]);

    const recent = sanitizeRecentlyClosedList(raw, { origin: ORIGIN, pathPrefix: PREFIX, maxEntries: DEFAULT_MAX_RECENTLY_CLOSED });
    assert.equal(recent.length, 2);
    assert.deepEqual(recent.map((item) => item.url), [
        `${ORIGIN}${PREFIX}/purchasing/shipments`,
        `${ORIGIN}${PREFIX}/purchasing/quotations`,
    ]);

    const many = Array.from({ length: 15 }, (_, idx) => ({
        url: `${ORIGIN}${PREFIX}/purchasing/purchase-orders/${idx + 1}`,
        label: `PO ${idx + 1}`,
        moduleKey: 'purchase-orders',
        closedAt: idx + 1,
    }));
    assert.equal(sanitizePersistedPinnedList(many, { origin: ORIGIN, pathPrefix: PREFIX }).length, DEFAULT_MAX_PINNED_SESSIONS);
    assert.equal(sanitizeRecentlyClosedList(many, { origin: ORIGIN, pathPrefix: PREFIX }).length, DEFAULT_MAX_RECENTLY_CLOSED);
});

test('workspace-shell.js wires pinned tabs, drag-and-drop reorder, recently closed recovery, and WCAG 2.5.7 keyboard controls', () => {
    const testDir = dirname(fileURLToPath(import.meta.url));
    const shellJs = readFileSync(resolve(testDir, '../../resources/js/workspace-shell.js'), 'utf8');
    const shellCss = readFileSync(resolve(testDir, '../../resources/css/workspace-shell.css'), 'utf8');

    assert.equal(shellJs.includes('adasi:workspace:pinned:'), true);
    assert.equal(shellJs.includes('adasi:workspace:recently-closed:'), true);
    assert.equal(shellJs.includes('requestTogglePinGroup'), true);
    assert.equal(shellJs.includes('requestMoveGroupByOffset'), true);
    assert.equal(shellJs.includes('reopenRecentlyClosed'), true);
    assert.equal(shellJs.includes("tablistEl.addEventListener('pointerdown'"), true);
    assert.equal(shellJs.includes("event.key === 'ArrowLeft'"), true);
    assert.equal(shellJs.includes("event.key === 'ArrowRight'"), true);
    assert.equal(shellJs.includes("event.code === 'KeyP'"), true);
    assert.equal(shellJs.includes("event.code !== 'KeyT'"), true);
    assert.equal(shellCss.includes('.workspace-session-group.is-dragging'), true);
    assert.equal(shellCss.includes('.workspace-session-group.is-last-pinned::after'), true);
    assert.equal(shellCss.includes('.ui-environment-tag'), true);
    assert.equal(shellJs.includes('buildHistoryProjection'), true);
    assert.equal(shellJs.includes('buildShortcutsHistoryProjection'), true);
    assert.equal(shellJs.includes('lastProjectedContextUrl'), true);
    assert.equal(shellJs.includes('resolvePopstateNavigation'), true);
    assert.equal(shellJs.includes('resolveContextUrl'), true);
    assert.equal(shellJs.includes('nextConfig.contextLinks'), true);
});

test('workspace-shell history projection preserves internalUrl and popstate ignores untrusted context descriptions without pushState loops', () => {
    const appUuid = '934f47ee-06a4-4f2d-a619-e7cf35e9d91b';
    const contextLinks = {
        enabled: true,
        appUuid,
        pathPrefix: 'v2/ADSI_PROD',
        sessionMap: [
            {
                action: 'purords410m000',
                route: 'purchasing.purchase-orders.show',
                logicalId: 'lid://adasi.portal.purchasing',
                pathTemplate: '/v2/ADSI_PROD/purchasing/purchase-orders/{id}',
                params: ['id'],
                queryAllowlist: ['tab'],
                hashedKeys: ['id'],
                description: 'Purchase Order Details',
            },
        ],
    };

    const internalUrl = `${ORIGIN}${PREFIX}/purchasing/purchase-orders/gwpZa2E78jMEB3zbrvNnYXP5?tab=items&return_url=%2Fv2%2FADSI_PROD%2Fpurchasing%2Fpurchase-orders`;
    const projection = buildHistoryProjection({
        internalUrl,
        origin: ORIGIN,
        contextLinks,
        frameId: 'frame-1',
        groupId: 'group-1',
        title: 'Purchase Order Details',
    });

    assert.equal(projection.state.internalUrl, internalUrl);
    assert.ok(projection.displayUrl.startsWith(`${ORIGIN}${PREFIX}/${appUuid}?favoriteContext=`));
    assert.equal(resolveContextUrl(projection.displayUrl, ORIGIN, contextLinks)?.internalUrl, `${ORIGIN}${PREFIX}/purchasing/purchase-orders/gwpZa2E78jMEB3zbrvNnYXP5?tab=items`);

    const disabledProjection = buildHistoryProjection({
        internalUrl,
        origin: ORIGIN,
        contextLinks: { ...contextLinks, enabled: false },
        frameId: 'frame-1',
        groupId: 'group-1',
        title: 'Purchase Order Details',
    });
    assert.equal(disabledProjection.displayUrl, internalUrl);

    // Live frame popstate must focus without pushing or replacing history
    const liveNav = resolvePopstateNavigation({
        eventState: { frameId: 'frame-1', url: projection.displayUrl },
        currentHref: projection.displayUrl,
        hash: '',
        origin: ORIGIN,
        contextLinks,
        menuPathTitles: new Map(),
        hasLiveFrame: (id) => id === 'frame-1',
    });
    assert.deepEqual(liveNav, { kind: 'activate-frame', frameId: 'frame-1' });

    // Cold-start/un-cached popstate with spoofed XSS description must ignore description and use replace mode (SEC-05)
    const spoofedPayload = encodeScv2Payload('<img onerror=alert(1)>', 'purords410m000', 'id=gwpZa2E78jMEB3zbrvNnYXP5&tab=items');
    const spoofedUrl = `${ORIGIN}${PREFIX}/${appUuid}?favoriteContext=${encodeURIComponent(spoofedPayload)}&LogicalId=${encodeURIComponent('lid://adasi.portal.purchasing')}`;
    const menuPathTitles = new Map([[`${PREFIX}/purchasing/purchase-orders/gwpZa2E78jMEB3zbrvNnYXP5`, 'Official PO Title']]);

    const coldNav = resolvePopstateNavigation({
        eventState: null,
        currentHref: spoofedUrl,
        hash: '',
        origin: ORIGIN,
        contextLinks,
        menuPathTitles,
        hasLiveFrame: () => false,
    });
    assert.equal(coldNav.kind, 'open-url');
    assert.equal(coldNav.historyMode, 'replace');
    assert.equal(coldNav.label, 'Official PO Title');
    assert.equal(coldNav.label.includes('<img'), false);
    assert.equal(coldNav.url, `${ORIGIN}${PREFIX}/purchasing/purchase-orders/gwpZa2E78jMEB3zbrvNnYXP5?tab=items`);

    // Malformed context URL at appUuid must never recurse into iframe loading
    const invalidPop = resolvePopstateNavigation({
        eventState: null,
        currentHref: `${ORIGIN}${PREFIX}/${appUuid}?favoriteContext=tampered`,
        hash: '',
        origin: ORIGIN,
        contextLinks,
        menuPathTitles,
        hasLiveFrame: () => false,
    });
    assert.deepEqual(invalidPop, { kind: 'ignore' });
});

test('shortcuts history stays at bare appUuid on fresh login and retains previous context URL after visiting pages', () => {
    const appUuid = '934f47ee-06a4-4f2d-a619-e7cf35e9d91b';
    const shortcutsUrl = `${ORIGIN}${PREFIX}/${appUuid}`;
    const contextLinks = {
        enabled: true,
        appUuid,
        pathPrefix: 'v2/ADSI_PROD',
        shortcutsUrl,
        sessionMap: [
            {
                action: 'purords000m000',
                route: 'purchasing.purchase-orders.index',
                logicalId: 'lid://adasi.portal.purchasing',
                pathTemplate: '/v2/ADSI_PROD/purchasing/purchase-orders',
                params: [],
                queryAllowlist: ['status'],
                hashedKeys: [],
                description: 'Purchase Order',
            },
            {
                action: 'purshps000m000',
                route: 'purchasing.shipments.index',
                logicalId: 'lid://adasi.portal.purchasing',
                pathTemplate: '/v2/ADSI_PROD/purchasing/shipments',
                params: [],
                queryAllowlist: ['status'],
                hashedKeys: [],
                description: 'Shipments & Logistics',
            },
        ],
    };

    // 1. Fresh login on Shortcuts -> clean bare appUuid (no #shortcuts, no ?favoriteContext=)
    const initialShortcuts = buildShortcutsHistoryProjection({
        lastContextUrl: null,
        origin: ORIGIN,
        contextLinks,
        dashboardUrl: `${ORIGIN}${PREFIX}/purchasing/dashboard`,
        shortcutsUrl,
        title: 'Shortcuts',
    });
    assert.equal(initialShortcuts.target, shortcutsUrl);
    assert.equal(initialShortcuts.state.shortcuts, true);
    assert.equal(initialShortcuts.state.lastContextUrl, null);

    // Back/reload onto bare appUuid resolves cleanly to Shortcuts
    assert.deepEqual(
        resolvePopstateNavigation({
            eventState: null,
            currentHref: shortcutsUrl,
            hash: '',
            origin: ORIGIN,
            contextLinks,
            menuPathTitles: new Map(),
            hasLiveFrame: () => false,
        }),
        { kind: 'shortcuts' }
    );

    // 2. Navigate from Shortcuts to Purchase Orders -> long context URL
    const poProjection = buildHistoryProjection({
        internalUrl: `${ORIGIN}${PREFIX}/purchasing/purchase-orders?status=active`,
        origin: ORIGIN,
        contextLinks,
        frameId: 'frame-po',
        groupId: 'group-po',
        title: 'Purchase Order',
    });
    assert.ok(poProjection.displayUrl.includes('favoriteContext='));

    // 3. Return to Shortcuts -> URL follows previous PO context URL (NOT dashboard#shortcuts)
    const backToShortcuts = buildShortcutsHistoryProjection({
        lastContextUrl: poProjection.displayUrl,
        origin: ORIGIN,
        contextLinks,
        dashboardUrl: `${ORIGIN}${PREFIX}/purchasing/dashboard`,
        shortcutsUrl,
        title: 'Shortcuts',
    });
    assert.equal(backToShortcuts.target, poProjection.displayUrl);
    assert.equal(backToShortcuts.state.shortcuts, true);
    assert.equal(backToShortcuts.state.lastContextUrl, poProjection.displayUrl);

    // 4. Open Shipments then return to Shortcuts -> URL now follows Shipments context URL
    const shpProjection = buildHistoryProjection({
        internalUrl: `${ORIGIN}${PREFIX}/purchasing/shipments?status=submitted`,
        origin: ORIGIN,
        contextLinks,
        frameId: 'frame-shp',
        groupId: 'group-shp',
        title: 'Shipments & Logistics',
    });
    const backAfterShipments = buildShortcutsHistoryProjection({
        lastContextUrl: shpProjection.displayUrl,
        origin: ORIGIN,
        contextLinks,
        dashboardUrl: `${ORIGIN}${PREFIX}/purchasing/dashboard`,
        shortcutsUrl,
        title: 'Shortcuts',
    });
    assert.equal(backAfterShipments.target, shpProjection.displayUrl);

    // 5. Cross-origin or forged lastContextUrl is rejected
    const forgedShortcuts = buildShortcutsHistoryProjection({
        lastContextUrl: 'https://evil.example/v2/ADSI_PROD/x?favoriteContext=abc',
        origin: ORIGIN,
        contextLinks,
        dashboardUrl: `${ORIGIN}${PREFIX}/purchasing/dashboard`,
        shortcutsUrl,
        title: 'Shortcuts',
    });
    assert.equal(forgedShortcuts.target, shortcutsUrl);

    // 6. When contextLinks disabled, legacy #shortcuts hash behavior stays preserved
    const legacyShortcuts = buildShortcutsHistoryProjection({
        lastContextUrl: poProjection.displayUrl,
        origin: ORIGIN,
        contextLinks: { ...contextLinks, enabled: false },
        dashboardUrl: `${ORIGIN}${PREFIX}/purchasing/dashboard`,
        shortcutsUrl,
        title: 'Shortcuts',
    });
    assert.equal(legacyShortcuts.target, `${ORIGIN}${PREFIX}/purchasing/dashboard#shortcuts`);
});

test('workspace-shell handles embedded login redirects via Session Ended modal and exposes getDirtyFrames', async () => {
    const { readFile } = await import('node:fs/promises');
    const source = await readFile(new URL('../../resources/js/workspace-shell.js', import.meta.url), 'utf8');

    const loginCheckIdx = source.indexOf("frameDoc.querySelector('[data-auth-login-page]')");
    const topLevelIdx = source.indexOf('if (isTopLevelOnlyUrl(frameHref, origin, pathPrefix))');
    assert.ok(loginCheckIdx > 0 && topLevelIdx > 0, 'both checks exist in onFrameLoad');
    assert.ok(
        loginCheckIdx < topLevelIdx,
        'login document detection in onFrameLoad must run before isTopLevelOnlyUrl so dirty tabs are not destroyed by breakoutToTop',
    );
    assert.match(source, /window\.AdasiSessionSync\?\.requestReconnect/);
    assert.match(source, /getDirtyFrames\(\)\s*\{[\s\S]*frame\.isDirty/);
});

test('frontend top-level and download classifiers stay aligned with non-shell document, export, template, dashboard, and UUID routes', () => {
    const downloadPaths = [
        `${ORIGIN}${PREFIX}/finance/drp/abc123/export`,
        `${ORIGIN}${PREFIX}/finance/master-invoices/export`,
        `${ORIGIN}${PREFIX}/supplier/price-history/export`,
        `${ORIGIN}${PREFIX}/local-invoice-documents/doc123`,
        `${ORIGIN}${PREFIX}/supplier-master-documents/doc123`,
        `${ORIGIN}${PREFIX}/ga-claim-documents/doc123`,
        `${ORIGIN}${PREFIX}/supplier-registrations/att123/documents/doc123`,
        `${ORIGIN}${PREFIX}/finance/payment-vouchers/pv123/documents/doc123`,
        `${ORIGIN}${PREFIX}/purchasing/payment-vouchers/pv123/documents/doc123`,
        `${ORIGIN}${PREFIX}/finance/local-procurement/import/po/template`,
        `${ORIGIN}${PREFIX}/purchasing/local-procurement/import/gr/template`,
    ];

    for (const url of downloadPaths) {
        assert.equal(isDownloadOrBinaryUrl(url, ORIGIN), true, `Expected download/binary match for ${url}`);
        assert.equal(isTopLevelOnlyUrl(url, ORIGIN, PREFIX), true, `Expected top-level match for ${url}`);
    }

    // Bare root /dashboard and unresolved portal.page UUIDs must break out to top-level,
    // while role dashboards remain shell-frameable.
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/dashboard`, ORIGIN, PREFIX), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}/dashboard`, ORIGIN, ''), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/934f47ee-06a4-4f2d-a619-e7cf35e9d91b`, ORIGIN, PREFIX), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/4e5e45a9-e738-4870-9deb-5efddec4dec9`, ORIGIN, PREFIX), true);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/purchasing/dashboard`, ORIGIN, PREFIX), false);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/finance/dashboard`, ORIGIN, PREFIX), false);
    assert.equal(isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/supplier/dashboard`, ORIGIN, PREFIX), false);
});

test('WorkspaceSessionStore openChildFrame deduplicates rapid double-clicks on an in-flight stagedNew child URL', () => {
    let now = 50_000;
    const store = new WorkspaceSessionStore({
        maxSessions: 12,
        maxLiveFrames: 6,
        staleAfterMs: 120_000,
        now: () => now,
        catalog: SAMPLE_CATALOG,
        indexPaths: SAMPLE_INDEX_PATHS,
    });

    const parent = store.seedInitial({
        moduleKey: 'purchase-orders',
        label: 'Purchase Order',
        url: `${ORIGIN}${PREFIX}/purchasing/purchase-orders`,
    });

    const childUrl = `${ORIGIN}${PREFIX}/purchasing/purchase-orders/POHASH99`;
    const first = store.openChildFrame({
        groupId: parent.group.groupId,
        sourceFrameId: parent.frame.frameId,
        label: 'PO-099',
        url: childUrl,
        stageOnly: true,
        showSessionWhileStaged: false,
    });
    const second = store.openChildFrame({
        groupId: parent.group.groupId,
        sourceFrameId: parent.frame.frameId,
        label: 'PO-099',
        url: childUrl,
        stageOnly: true,
        showSessionWhileStaged: false,
    });

    assert.equal(first.created, true);
    assert.equal(second.created, false);
    assert.equal(second.staged, true);
    assert.equal(second.frame.frameId, first.frame.frameId);
    assert.equal(parent.group.frames.length, 2, 'must not spawn duplicate staged child frames');
});

test('WorkspaceNavQueue supports resetSlotTimer and defers slot timeout while document is hidden', () => {
    const harness = createFakeTimerHarness();
    let hidden = false;
    const timeouts = [];

    const queue = new WorkspaceNavQueue({
        maxConcurrent: 2,
        slotTimeoutMs: 10000,
        visibilityGraceMs: 4000,
        isDocumentHidden: () => hidden,
        timers: harness.timers,
        onSlotTimeout: (entry, reason) => timeouts.push({ frameId: entry.frameId, reason }),
    });

    queue.enqueue({ frameId: 'f1', groupId: 'g1', label: 'Tab 1', url: `${ORIGIN}${PREFIX}/purchasing/requisitions` });
    harness.advanceBy(8000);
    assert.equal(queue.resetSlotTimer('f1'), true);
    harness.advanceBy(8000);
    assert.deepEqual(timeouts, [], 'resetSlotTimer extends deadline cleanly');

    // Switch browser tab to background right before expiry: must not destroy healthy loading tab while hidden.
    hidden = true;
    harness.advanceBy(5000);
    assert.deepEqual(timeouts, [], 'must defer timeout while document is hidden');

    // Return to foreground: grace window runs before failing if still stuck.
    hidden = false;
    queue.notifyVisibilityRestored();
    harness.advanceBy(3900);
    assert.deepEqual(timeouts, [], 'must honor visibility grace window after foregrounding');
    harness.advanceBy(200);
    assert.deepEqual(timeouts, [{ frameId: 'f1', reason: 'timeout' }]);
});

test('createEmbedReadinessController resolves via DOM-to-load fallback when window.onload stalls on a subresource', async () => {
    const harness = createFakeTimerHarness();
    let readyDetail = null;

    const ctrl = createEmbedReadinessController({
        origin: ORIGIN,
        maxDomLoadWaitMs: 5000,
        maxDataWaitMs: 12000,
        timers: harness.timers,
        onReady: (detail) => { readyDetail = detail; },
    });

    ctrl.markDomReady();
    harness.advanceBy(4900);
    assert.equal(ctrl.isReady, false);

    // Subresource stalls past maxDomLoadWaitMs -> promotes windowLoaded and settles after 1 rAF paint.
    harness.advanceBy(200);
    assert.equal(ctrl.isReady, true);
    const result = await ctrl.whenReady();
    assert.equal(result.reason, 'settled');
    assert.equal(readyDetail.reason, 'settled');
});

test('workspace-shell and embed-bridge wire early boot ack, inaccessible-frame probing, error listener, and Retry toast', async () => {
    const { readFile } = await import('node:fs/promises');
    const shellSrc = await readFile(new URL('../../resources/js/workspace-shell.js', import.meta.url), 'utf8');
    const bridgeSrc = await readFile(new URL('../../resources/js/workspace-embed-bridge.js', import.meta.url), 'utf8');

    assert.match(bridgeSrc, /shell\.notifyEmbedBooted\?\.\(window\)/);
    assert.match(shellSrc, /notifyEmbedBooted\(frameWin\)/);
    assert.match(shellSrc, /handleInaccessibleFrameLoad/);
    assert.match(shellSrc, /probeSessionStatus/);
    assert.match(shellSrc, /cleanupAbortedFrame/);
    assert.match(shellSrc, /addEventListener\('error'/);
    assert.match(shellSrc, /retryFailedNavigation/);
    assert.match(shellSrc, /announceLiveStatus\(message\)/);
});

test('workspace-shell-core supports subdirectory basePath prefixes for top-level detection, module matching, and child navigation', () => {
    const subOrigin = 'http://localhost';
    const subBase = '/adasi_portal_supplier/public';
    const subPrefix = `${subBase}/v2/ADSI_PROD`;

    // Top-level-only detection works both with leading slash and bare pathPrefix.
    for (const prefixVariant of [subPrefix, subPrefix.slice(1)]) {
        assert.equal(isTopLevelOnlyUrl(`${subOrigin}${subPrefix}/dashboard`, subOrigin, prefixVariant), true);
        assert.equal(
            isTopLevelOnlyUrl(`${subOrigin}${subPrefix}/934f47ee-06a4-4f2d-a619-e7cf35e9d91b`, subOrigin, prefixVariant),
            true
        );
        assert.equal(isTopLevelOnlyUrl(`${subOrigin}${subBase}/login`, subOrigin, prefixVariant), true);
        assert.equal(isTopLevelOnlyUrl(`${subOrigin}${subPrefix}/purchasing/dashboard`, subOrigin, prefixVariant), false);
        assert.equal(isTopLevelOnlyUrl(`${subOrigin}${subPrefix}/purchasing/purchase-orders`, subOrigin, prefixVariant), false);
    }

    const subCatalog = [
        { key: 'dashboard', label: 'Dashboard', href: `${subOrigin}${subPrefix}/purchasing/dashboard` },
        { key: 'purchase-orders', label: 'Purchase Order', href: `${subOrigin}${subPrefix}/purchasing/purchase-orders` },
    ];
    const subIndexPaths = [
        `${subPrefix}/purchasing/dashboard`,
        `${subPrefix}/purchasing/purchase-orders`,
    ];

    assert.equal(
        resolveModuleKey(`${subOrigin}${subPrefix}/purchasing/purchase-orders/POHASH99`, subCatalog),
        'purchase-orders'
    );

    const childNav = classifyInternalNavigation({
        currentUrl: `${subOrigin}${subPrefix}/purchasing/purchase-orders`,
        targetUrl: `${subOrigin}${subPrefix}/purchasing/purchase-orders/POHASH99`,
        origin: subOrigin,
        pathPrefix: subPrefix,
        indexPaths: subIndexPaths,
    });
    assert.equal(childNav, 'join-child');

    const filterNav = classifyInternalNavigation({
        currentUrl: `${subOrigin}${subPrefix}/purchasing/purchase-orders`,
        targetUrl: `${subOrigin}${subPrefix}/purchasing/purchase-orders?status=open`,
        origin: subOrigin,
        pathPrefix: subPrefix,
        indexPaths: subIndexPaths,
    });
    assert.equal(filterNav, 'in-place');

    const topLevelNav = classifyInternalNavigation({
        currentUrl: `${subOrigin}${subPrefix}/purchasing/purchase-orders`,
        targetUrl: `${subOrigin}${subBase}/login`,
        origin: subOrigin,
        pathPrefix: subPrefix,
        indexPaths: subIndexPaths,
    });
    assert.equal(topLevelNav, 'top-level');
});

test('ERP duplicate session badges omit # on first tab, use parenthetical index on duplicates, extract context hints, and keep WCAG target sizes in compact desktop bar', async () => {
    assert.equal(formatSessionDuplicateBadge(1, 1), '');
    assert.equal(formatSessionDuplicateBadge(1, 3), '');
    assert.equal(formatSessionDuplicateBadge(2, 3), '(2)');
    assert.equal(formatSessionDuplicateBadge(3, 3), '(3)');

    assert.equal(
        formatSessionContextHint(`${ORIGIN}${PREFIX}/purchasing/purchase-orders?_embed=1&status=submitted&search=ADSI`),
        'status: submitted · "ADSI"',
    );
    assert.equal(
        formatSessionContextHint(`${ORIGIN}${PREFIX}/purchasing/purchase-orders?supplier=ABCDEF1234567890`, {
            childTitle: 'PO-2026-0091',
            parentTitle: 'Purchase Orders',
        }),
        'PO-2026-0091',
    );
    assert.equal(formatSessionContextHint(`${ORIGIN}${PREFIX}/purchasing/purchase-orders?_embed=1&status=all`), '');

    const { readFile } = await import('node:fs/promises');
    const shellSrc = await readFile(new URL('../../resources/js/workspace-shell.js', import.meta.url), 'utf8');
    const wsCss = await readFile(new URL('../../resources/css/workspace-shell.css', import.meta.url), 'utf8');
    const appCss = await readFile(new URL('../../resources/css/app.css', import.meta.url), 'utf8');

    assert.doesNotMatch(shellSrc, /`#\$\{group\.duplicateIndex\}`/);
    assert.match(shellSrc, /formatSessionDuplicateBadge\(group\.duplicateIndex,\s*group\.duplicateTotal\)/);
    assert.match(shellSrc, /formatSessionContextHint\(/);

    // Infor LN proportional desktop bar aligns with sidebar-control and slims desktop topbar without locking hybrid touchscreens via any-pointer.
    assert.doesNotMatch(wsCss, /@media\s*\(\s*any-pointer:\s*coarse\s*\)/);
    assert.match(wsCss, /@media\s*\(min-width:\s*992px\)\s*and\s*\(pointer:\s*fine\)\s*\{[^}]*html\[data-workspace-shell="true"\]\s*\{\s*--topbar-height:\s*40px;/s);
    assert.match(appCss, /html\[data-workspace-shell="true"\] \.sidebar-control\s*\{[^}]*height:\s*var\(--ui-density-sessionbar-min,\s*2\.875rem\)/s);
    assert.match(wsCss, /\.workspace-session__close,\s*\.workspace-session__menu-btn\s*\{[^}]*width:\s*1\.5rem;\s*height:\s*1\.5rem;/s);
    assert.match(wsCss, /@media\s*\(pointer:\s*coarse\),\s*\(max-width:\s*991\.98px\)[\s\S]*min-height:\s*2\.75rem;/);

    const dupRule = wsCss.match(/\.workspace-session__dup-index\s*\{[^}]*\}/)?.[0] || '';
    assert.ok(dupRule && !dupRule.includes('border:'), 'Duplicate badge must be clean inline text without heavy box border');
    assert.ok(dupRule.includes('tabular-nums'), 'Duplicate badge must preserve tabular-nums');
});

test('resolveGroupSessionMenuItems marks group activeFrameId with checkmark, protects pinned parent, and updates cleanly after closing a child', () => {
    let now = 60_000;
    const store = new WorkspaceSessionStore({
        maxSessions: 12,
        maxLiveFrames: 6,
        now: () => (now += 50),
        catalog: SAMPLE_CATALOG,
        indexPaths: SAMPLE_INDEX_PATHS,
    });

    const qt = store.openWorkspace({
        moduleKey: 'quotations',
        label: 'Quotation',
        url: `${ORIGIN}${PREFIX}/purchasing/quotations`,
    });
    const childA = store.openChildFrame({
        sourceFrameId: qt.frame.frameId,
        label: 'Quotation: REQ/11/2026/001',
        url: `${ORIGIN}${PREFIX}/purchasing/quotations/Q001`,
    });
    const childB = store.openChildFrame({
        sourceFrameId: qt.frame.frameId,
        label: 'Quotation: REQ/11/2026/003',
        url: `${ORIGIN}${PREFIX}/purchasing/quotations/Q003`,
    });
    const stagedChild = store.openChildFrame({
        sourceFrameId: qt.frame.frameId,
        label: 'Quotation: Loading',
        url: `${ORIGIN}${PREFIX}/purchasing/quotations/Q004`,
        stageOnly: true,
        showSessionWhileStaged: false,
    });
    assert.equal(stagedChild.staged, true);

    // Switch away to Shortcuts so Quotation collapses into a stacked group;
    // childB remains the group's remembered active session (group.activeFrameId).
    store.activateShortcuts();
    assert.equal(store.activeFrame(), null);

    let items = resolveGroupSessionMenuItems(store.getGroup(qt.group.groupId));
    assert.equal(items.length, 3, 'stagedNew frames must be omitted from the group dropdown');
    assert.deepEqual(
        items.map((item) => ({
            frameId: item.frameId,
            isCurrentInGroup: item.isCurrentInGroup,
            canClose: item.canClose,
            closesWholeGroup: item.closesWholeGroup,
        })),
        [
            { frameId: qt.frame.frameId, isCurrentInGroup: false, canClose: true, closesWholeGroup: true },
            { frameId: childA.frame.frameId, isCurrentInGroup: false, canClose: true, closesWholeGroup: false },
            { frameId: childB.frame.frameId, isCurrentInGroup: true, canClose: true, closesWholeGroup: false },
        ],
    );

    // Closing the group's remembered active child shifts checkmark to previous sibling without stealing Shortcuts focus.
    const closeRes = store.closeFrame(childB.frame.frameId);
    assert.equal(closeRes.closed, true);
    assert.equal(store.isShortcutsActive(), true);
    items = resolveGroupSessionMenuItems(store.getGroup(qt.group.groupId));
    assert.equal(items.length, 2);
    assert.equal(items[0].isCurrentInGroup, false);
    assert.equal(items[1].frameId, childA.frame.frameId);
    assert.equal(items[1].isCurrentInGroup, true);

    // Pinning the group protects parent close while keeping child close enabled.
    store.pinGroup(qt.group.groupId);
    items = resolveGroupSessionMenuItems(store.getGroup(qt.group.groupId));
    assert.equal(items[0].isPinnedProtected, true);
    assert.equal(items[0].canClose, false);
    assert.equal(items[1].isPinnedProtected, false);
    assert.equal(items[1].canClose, true);

    // Unpinning restores parent close and closing parent removes the whole group.
    store.unpinGroup(qt.group.groupId);
    const parentClose = store.closeFrame(qt.frame.frameId);
    assert.equal(parentClose.closed, true);
    assert.equal(store.getGroup(qt.group.groupId), null);
});

test('Session actions group dropdown implements Infor LN checklist, per-session close button, WCAG keyboard navigation, and accessible contrast', () => {
    const testDir = dirname(fileURLToPath(import.meta.url));
    const repoRoot = resolve(testDir, '../..');
    const sessionBarBlade = readFileSync(resolve(repoRoot, 'resources/views/partials/workspace-session-bar.blade.php'), 'utf8');
    const shellJs = readFileSync(resolve(repoRoot, 'resources/js/workspace-shell.js'), 'utf8');
    const wsCss = readFileSync(resolve(repoRoot, 'resources/css/workspace-shell.css'), 'utf8');
    const enNav = readFileSync(resolve(repoRoot, 'lang/en/navigation.php'), 'utf8');
    const idNav = readFileSync(resolve(repoRoot, 'lang/id/navigation.php'), 'utf8');

    assert.equal(sessionBarBlade.includes('data-workspace-icon="check"'), true);
    assert.equal(enNav.includes("'closed_announcement'"), true);
    assert.equal(idNav.includes("'closed_announcement'"), true);

    assert.equal(shellJs.includes('resolveGroupSessionMenuItems'), true);
    assert.equal(shellJs.includes("role', 'menuitemradio'"), true);
    assert.equal(shellJs.includes("aria-checked'"), true);
    assert.equal(shellJs.includes('data-workspace-group-page-close'), true);
    assert.equal(shellJs.includes('handleGroupPageClose'), true);
    assert.equal(shellJs.includes('onBeforeConfirmDirty'), true);
    assert.match(shellJs, /handleGroupPageClose\s*=\s*async[\s\S]{0,180}clearHoverMenuCloseTimer\(\);\s*tabMenuOpenedByHover\s*=\s*false;/);
    assert.match(shellJs, /document\.addEventListener\('keydown'[\s\S]{0,260}event\.key\s*!==\s*'Escape'[\s\S]{0,260}closeTabMenu\(\{\s*restoreFocus:\s*!tabMenuOpenedByHover\s*\}\)/);
    assert.equal(shellJs.includes("event.key === 'ArrowRight'"), true);
    assert.equal(shellJs.includes("event.key === 'ArrowLeft'"), true);
    assert.equal(shellJs.includes("event.key === 'Delete'"), true);
    assert.equal(shellJs.includes("badgeText: subFrame.hibernated ? (i18n.hibernatedBadge || 'Hibernated') : (isCurr ? '●' : '')"), false);

    assert.equal(wsCss.includes('.workspace-session-menu--group-pages'), true);
    assert.equal(wsCss.includes('.workspace-session-menu__row'), true);
    assert.equal(wsCss.includes('.workspace-session-menu__check-slot'), true);
    assert.equal(wsCss.includes('.workspace-session-menu__close'), true);
    assert.equal(wsCss.includes('.workspace-session-menu__pin-lock'), true);
    assert.equal(wsCss.includes('color: var(--ui-primary-text);'), true, 'Checkmark must use --ui-primary-text for AA contrast in dark mode');
    assert.equal(wsCss.includes('--workspace-menu-row-hover-bg: var(--md-surface-container-high);'), true, 'Dark mode hover must step up a tonal tier above --ui-menu-bg');
    assert.equal(wsCss.includes('scale(0.9'), false, 'Must never reintroduce scale press bounce');
    assert.equal(wsCss.includes('transition: all'), false, 'Must never use transition: all');
});

test('group-pages menu marks the current page by the check icon alone, with no fill that the generic menu item rule can win back', () => {
    const css = readFileSync(new URL('../../resources/css/workspace-shell.css', import.meta.url), 'utf8');
    const scope = '.workspace-session-menu--group-pages';
    const currentBlock = new RegExp(
        `${scope.replaceAll('.', '\\.')} \\.workspace-session-menu__item--group-page:hover,\\s*`
        + `${scope.replaceAll('.', '\\.')} \\.workspace-session-menu__item--group-page\\.is-current \\{\\s*background: transparent;`,
    );
    assert.match(css, currentBlock, 'Current/hovered group-page button must be transparent under a scoped selector');

    // Hover/focus feedback on the current row must stay: no override may blank the row fill.
    for (const selector of [
        `${scope} .workspace-session-menu__row.is-current`,
        `${scope} .workspace-session-menu__row.is-current:hover`,
        `${scope} .workspace-session-menu__row.is-current:focus-within`,
    ]) {
        assert.equal(css.includes(selector), false, `${selector} would suppress the hover/focus fill on the current row`);
    }
    assert.match(css, /\.workspace-session-menu__row:hover,\s*\.workspace-session-menu__row:focus-within \{\s*background: var\(--workspace-menu-row-hover-bg\);/);

    // The unscoped override used to lose to `.workspace-session-menu__item.is-current` (same specificity, declared later).
    assert.equal(
        /^\.workspace-session-menu__item--group-page\.is-current\s*[,{]/m.test(css),
        false,
        'Unscoped .is-current override is defeated by source order; keep it scoped under the group-pages menu',
    );
    assert.equal(css.includes('.workspace-session-menu__item.is-current'), true, 'Generic current fill still exists for the other menus');
});

test('capUsageMap keeps the usage payload within the 50-entry server limit and never evicts the module just opened', () => {
    const usage = {};
    for (let i = 0; i < 80; i += 1) {
        usage[`/module/${i}`] = { count: i === 0 ? 1 : 5 + i, lastUsedAt: 1000 + i };
    }

    // Already within the limit: returned untouched.
    const small = { '/a': { count: 1, lastUsedAt: 1 } };
    assert.equal(capUsageMap(small), small);

    // Over the limit: capped to 50, least-used entries are evicted first.
    const capped = capUsageMap(usage);
    assert.equal(Object.keys(capped).length, 50);
    assert.equal('/module/0' in capped, false, 'lowest count is evicted');
    assert.equal('/module/79' in capped, true, 'highest count survives');

    // The just-opened module has the lowest count but must survive.
    const kept = capUsageMap(usage, { keepPath: '/module/0' });
    assert.equal(Object.keys(kept).length, 50);
    assert.equal('/module/0' in kept, true);

    // Equal counts: the oldest lastUsedAt goes first.
    const ties = {};
    for (let i = 0; i < 51; i += 1) ties[`/t/${i}`] = { count: 3, lastUsedAt: 100 + i };
    const tied = capUsageMap(ties);
    assert.equal(Object.keys(tied).length, 50);
    assert.equal('/t/0' in tied, false);

    // Non-object input is normalised to an empty map.
    assert.deepEqual(capUsageMap(null), {});
    assert.deepEqual(capUsageMap([1, 2]), {});
});

test('canonicalizeShortcutModulePath and mergeWorkspaceShortcutsState preserve Frequently Used, Favorites, Bookmarks, and Layout across logout and prefix switches', () => {
    // 1. Path canonicalization across prefix on/off
    assert.equal(
        canonicalizeShortcutModulePath('/purchasing/requisitions', { origin: ORIGIN, pathPrefix: PREFIX }),
        `${PREFIX}/purchasing/requisitions`,
    );
    assert.equal(
        canonicalizeShortcutModulePath(`${PREFIX}/purchasing/requisitions`, { origin: ORIGIN, pathPrefix: PREFIX }),
        `${PREFIX}/purchasing/requisitions`,
    );
    assert.equal(
        canonicalizeShortcutModulePath(`${PREFIX}/purchasing/requisitions`, { origin: ORIGIN, pathPrefix: '' }),
        '/purchasing/requisitions',
    );

    // 2. Cold localStorage (e.g. new browser/device or cleared cache) hydrates full state from server
    const hydrated = mergeWorkspaceShortcutsState({
        localState: {
            hasUsageKey: false,
            hasFavoritesKey: false,
            hasBookmarksKey: false,
            hasLayoutKey: false,
        },
        serverState: {
            updatedAt: 5000,
            usage: {
                '/purchasing/requisitions': { count: 7, lastUsedAt: 4800 },
                '/purchasing/purchase-orders': { count: 3, lastUsedAt: 4500 },
                '/login': { count: 99, lastUsedAt: 4999 }, // forbidden top-level security path
            },
            favorites: ['/purchasing/requisitions', '/profile/security'],
            favoritesInitialized: true,
            bookmarks: [
                {
                    url: `${ORIGIN}/purchasing/purchase-orders?status=active`,
                    label: 'Active POs',
                    moduleKey: 'purchase-orders',
                    createdAt: 4200,
                },
                {
                    url: 'javascript:alert(1)',
                    label: 'Bad',
                },
            ],
            layout: {
                weights: { favorites: 25, bookmarks: 25, frequent: 50 },
                minimized: { favorites: false, bookmarks: true, frequent: false },
                minimizedOrder: ['bookmarks'],
            },
        },
        origin: ORIGIN,
        pathPrefix: PREFIX,
    });

    assert.equal(hydrated.needsServerSync, false);
    assert.equal(hydrated.updatedAt, 5000);
    assert.deepEqual(hydrated.usage, {
        [`${PREFIX}/purchasing/requisitions`]: { count: 7, lastUsedAt: 4800 },
        [`${PREFIX}/purchasing/purchase-orders`]: { count: 3, lastUsedAt: 4500 },
    });
    assert.deepEqual(hydrated.favorites, [`${PREFIX}/purchasing/requisitions`]);
    assert.equal(hydrated.favoritesInitialized, true);
    assert.equal(hydrated.bookmarks.length, 1);
    assert.equal(hydrated.bookmarks[0].url, `${ORIGIN}${PREFIX}/purchasing/purchase-orders?status=active`);
    assert.equal(hydrated.layout.minimized.bookmarks, true);
    assert.equal(Math.round(hydrated.layout.weights.frequent), 50);

    // 3. Existing localStorage with newer edits merges max counts and flags needsServerSync
    const mergedNewerLocal = mergeWorkspaceShortcutsState({
        localState: {
            updatedAt: 8000,
            hasUsageKey: true,
            hasFavoritesKey: true,
            hasBookmarksKey: false,
            hasLayoutKey: false,
            usage: {
                [`${PREFIX}/purchasing/requisitions`]: { count: 10, lastUsedAt: 7900 },
                [`${PREFIX}/purchasing/shipments`]: { count: 2, lastUsedAt: 7800 },
            },
            favorites: [`${PREFIX}/purchasing/shipments`],
        },
        serverState: {
            updatedAt: 5000,
            usage: {
                [`${PREFIX}/purchasing/requisitions`]: { count: 7, lastUsedAt: 4800 },
                [`${PREFIX}/purchasing/purchase-orders`]: { count: 3, lastUsedAt: 4500 }, // removed locally at t=8000
            },
            favorites: [`${PREFIX}/purchasing/requisitions`],
            favoritesInitialized: true,
        },
        origin: ORIGIN,
        pathPrefix: PREFIX,
    });

    assert.equal(mergedNewerLocal.needsServerSync, true);
    assert.deepEqual(mergedNewerLocal.usage, {
        [`${PREFIX}/purchasing/requisitions`]: { count: 10, lastUsedAt: 7900 },
        [`${PREFIX}/purchasing/shipments`]: { count: 2, lastUsedAt: 7800 },
    });
    assert.deepEqual(mergedNewerLocal.favorites, [`${PREFIX}/purchasing/shipments`]);
});

test('resolveDragTargetZoneIndex supports multi-slot sweeps in both directions without ping-pong oscillation across mixed tab widths', () => {
    const uniformSlots = [
        { left: 0, width: 100 },
        { left: 104, width: 100 },
        { left: 208, width: 100 },
        { left: 312, width: 100 },
        { left: 416, width: 100 },
    ];

    // Single fast drag right jumps from index 0 straight to index 2 or end (index 4)
    assert.equal(resolveDragTargetZoneIndex({
        currentIndex: 0,
        virtualLeft: 165, // vRight = 265 > slot[2].mid (258 + 2)
        virtualWidth: 100,
        slotBoxes: uniformSlots,
        hysteresisPx: 2,
    }), 2);
    assert.equal(resolveDragTargetZoneIndex({
        currentIndex: 0,
        virtualLeft: 390, // vRight = 490 > slot[4].mid (466 + 2)
        virtualWidth: 100,
        slotBoxes: uniformSlots,
        hysteresisPx: 2,
    }), 4);

    // Single fast drag left jumps from index 4 straight to index 1 or index 0
    assert.equal(resolveDragTargetZoneIndex({
        currentIndex: 4,
        virtualLeft: 145, // vLeft < slot[1].mid (154 - 2)
        virtualWidth: 100,
        slotBoxes: uniformSlots,
        hysteresisPx: 2,
    }), 1);
    assert.equal(resolveDragTargetZoneIndex({
        currentIndex: 4,
        virtualLeft: 40, // vLeft < slot[0].mid (50 - 2)
        virtualWidth: 100,
        slotBoxes: uniformSlots,
        hysteresisPx: 2,
    }), 0);

    // Mixed width: narrow tab (100px) crossing wide expanded group (260px) does not ping-pong at swap boundary
    const beforeNarrowPastWide = [
        { left: 0, width: 100 },
        { left: 104, width: 260 },
        { left: 368, width: 100 },
    ];
    const swapTarget = resolveDragTargetZoneIndex({
        currentIndex: 0,
        virtualLeft: 137, // vRight = 237 > slot[1].mid (234 + 2)
        virtualWidth: 100,
        slotBoxes: beforeNarrowPastWide,
        hysteresisPx: 2,
    });
    assert.equal(swapTarget, 1);

    const afterNarrowPastWide = [
        { left: 0, width: 260 },
        { left: 264, width: 100 },
        { left: 368, width: 100 },
    ];
    assert.equal(resolveDragTargetZoneIndex({
        currentIndex: 1,
        virtualLeft: 137,
        virtualWidth: 100,
        slotBoxes: afterNarrowPastWide,
        hysteresisPx: 2,
    }), 1);

    // Mixed width: wide expanded group (260px) crossing two narrow tabs (100px each)
    const beforeWidePastNarrow = [
        { left: 0, width: 260 },
        { left: 264, width: 100 },
        { left: 368, width: 100 },
    ];
    assert.equal(resolveDragTargetZoneIndex({
        currentIndex: 0,
        virtualLeft: 165, // vRight = 425 > slot[2].mid (418 + 2)
        virtualWidth: 260,
        slotBoxes: beforeWidePastNarrow,
        hysteresisPx: 2,
    }), 2);

    const afterWidePastNarrow = [
        { left: 0, width: 100 },
        { left: 104, width: 100 },
        { left: 208, width: 260 },
    ];
    assert.equal(resolveDragTargetZoneIndex({
        currentIndex: 2,
        virtualLeft: 165,
        virtualWidth: 260,
        slotBoxes: afterWidePastNarrow,
        hysteresisPx: 2,
    }), 2);
});

test('WorkspaceSessionStore.moveGroupByOffset supports jumping to zone extremes and arbitrary multi-slot targets within zone', () => {
    const store = new WorkspaceSessionStore({
        maxSessions: 10,
        maxPinnedSessions: 4,
        catalog: SAMPLE_CATALOG,
        indexPaths: SAMPLE_INDEX_PATHS,
    });

    const p1 = store.openWorkspace({ moduleKey: 'dashboard', label: 'Dashboard', url: `${ORIGIN}${PREFIX}/purchasing/dashboard` }).group;
    const p2 = store.openWorkspace({ moduleKey: 'dashboard', label: 'Dashboard 2', url: `${ORIGIN}${PREFIX}/purchasing/dashboard?tab=2`, forceNew: true }).group;
    const u1 = store.openWorkspace({ moduleKey: 'quotations', label: 'Quotation', url: `${ORIGIN}${PREFIX}/purchasing/quotations` }).group;
    const u2 = store.openWorkspace({ moduleKey: 'shipments', label: 'Shipments', url: `${ORIGIN}${PREFIX}/purchasing/shipments` }).group;
    const u3 = store.openWorkspace({ moduleKey: 'reports', label: 'Reports', url: `${ORIGIN}${PREFIX}/purchasing/reports` }).group;
    const u4 = store.openWorkspace({ moduleKey: 'quotations', label: 'Quotation 2', url: `${ORIGIN}${PREFIX}/purchasing/quotations?tab=2`, forceNew: true }).group;

    store.pinGroup(p1.groupId);
    store.pinGroup(p2.groupId);

    const u1Bounds = store.canMoveGroup(u1.groupId);
    assert.equal(u1Bounds.zoneTotal, 4);

    // Jump unpinned u1 to end of unpinned zone (+zoneTotal clamps cleanly to last unpinned slot)
    const toEnd = store.moveGroupByOffset(u1.groupId, u1Bounds.zoneTotal);
    assert.equal(toEnd.moved, true);
    assert.deepEqual(
        store.groups().map((g) => g.groupId),
        [p1.groupId, p2.groupId, u2.groupId, u3.groupId, u4.groupId, u1.groupId],
    );

    // Jump u1 back to start of unpinned zone (-zoneTotal stops at first unpinned slot without crossing into pinned)
    const toStart = store.moveGroupByOffset(u1.groupId, -u1Bounds.zoneTotal);
    assert.equal(toStart.moved, true);
    assert.deepEqual(
        store.groups().map((g) => g.groupId),
        [p1.groupId, p2.groupId, u1.groupId, u2.groupId, u3.groupId, u4.groupId],
    );

    // Multi-slot intermediate move (u4 jumps 2 slots left past u3 and u2)
    assert.equal(store.moveGroupByOffset(u4.groupId, -2).moved, true);
    assert.deepEqual(
        store.groups().map((g) => g.groupId),
        [p1.groupId, p2.groupId, u1.groupId, u4.groupId, u2.groupId, u3.groupId],
    );
});

test('workspace-shell.js and workspace-shell.css bind pointer capture to tablistEl, auto-scroll tablistEl, guard iframes, and support Alt+Shift+Home/End', () => {
    const testDir = dirname(fileURLToPath(import.meta.url));
    const shellJs = readFileSync(resolve(testDir, '../../resources/js/workspace-shell.js'), 'utf8');
    const shellCss = readFileSync(resolve(testDir, '../../resources/css/workspace-shell.css'), 'utf8');

    assert.equal(shellJs.includes('tablistEl.setPointerCapture?.(tabDragState.pointerId)'), true);
    assert.equal(shellJs.includes('tablistEl.releasePointerCapture?.(captureId)'), true);
    assert.equal(shellJs.includes('groupEl.setPointerCapture'), false);
    assert.equal(shellJs.includes('resolveDragTargetZoneIndex'), true);
    assert.equal(shellJs.includes('readUntransformedZoneBoxes'), true);
    assert.equal(shellJs.includes('tablistEl.scrollLeft'), true);
    assert.equal(shellJs.includes('viewportEl.scrollLeft'), false);
    assert.equal(shellJs.includes('is-dragging-workspace-session'), true);
    assert.equal(shellJs.includes("event.key === 'Home'"), true);
    assert.equal(shellJs.includes("event.key === 'End'"), true);
    assert.equal(shellCss.includes('body.is-dragging-workspace-session .workspace-frame'), true);
});

test('embedded workspace iframes defer local toast center and bind parent AdasiToast before flushing queued flashes', async () => {
    const testDir = dirname(fileURLToPath(import.meta.url));
    const appJs = readFileSync(resolve(testDir, '../../resources/js/app.js'), 'utf8');

    assert.match(appJs, /isWorkspaceEmbedFrame/);
    const embedGuardPos = appJs.indexOf('if (!isWorkspaceEmbedFrame)');
    const registerCallPos = appJs.indexOf('registerToastCenter(Alpine');
    const bridgeImportPos = appJs.indexOf("import('./workspace-embed-bridge')");
    assert.ok(embedGuardPos !== -1 && registerCallPos > embedGuardPos && bridgeImportPos > embedGuardPos, 'app.js must guard registerToastCenter so embedded iframes do not swallow flashes before workspace-embed-bridge loads');
    assert.match(appJs, /__adasiToastQueue[\s\S]*window\.AdasiToast\.show/);

    const { bootWorkspaceEmbedBridge } = await import('../../resources/js/workspace-embed-bridge.js');
    const prevWindow = globalThis.window;
    const prevDocument = globalThis.document;
    const prevWindowCtor = globalThis.Window;

    const shownToasts = [];
    const MockWindow = function MockWindow() {};
    const parentWindow = new MockWindow();
    parentWindow.location = {
        origin: 'http://adasi_portal_supplier.test',
        href: 'http://adasi_portal_supplier.test/v1/ADSI_DEV/934f47ee-06a4-4f2d-a619-e7cf35e9d91b',
    };
    parentWindow.AdasiWorkspaceShell = {
        showToast: (options) => {
            shownToasts.push(options);
            return `toast-${shownToasts.length}`;
        },
        syncPreferencesFromEmbed: () => {},
        notifyEmbedBooted: () => {},
        notifyEmbedReady: () => {},
    };

    const childWindow = new MockWindow();
    Object.assign(childWindow, {
        self: null,
        top: parentWindow,
        parent: parentWindow,
        location: {
            origin: 'http://adasi_portal_supplier.test',
            href: 'http://adasi_portal_supplier.test/v1/ADSI_DEV/purchasing/master-data/reference-prices?_embed=1',
        },
        history: {
            pushState: () => {},
            replaceState: () => {},
        },
        addEventListener: () => {},
        __adasiToastQueue: [
            { type: 'error', title: 'Action could not be completed', message: 'Overlap error' },
        ],
    });
    childWindow.self = childWindow;

    globalThis.Window = MockWindow;
    globalThis.window = childWindow;
    globalThis.document = {
        addEventListener: () => {},
    };

    try {
        assert.equal(childWindow.AdasiToast, undefined);
        const shell = bootWorkspaceEmbedBridge();
        assert.ok(shell, 'bootWorkspaceEmbedBridge must connect to parent shell');
        assert.ok(childWindow.AdasiToast, 'bootWorkspaceEmbedBridge must bind window.AdasiToast even when initially undefined');

        for (const queued of childWindow.__adasiToastQueue.splice(0)) {
            childWindow.AdasiToast.show(queued);
        }

        assert.equal(shownToasts.length, 1);
        assert.equal(shownToasts[0].type, 'error');
        assert.equal(shownToasts[0].message, 'Overlap error');
    } finally {
        if (prevWindow === undefined) delete globalThis.window;
        else globalThis.window = prevWindow;
        if (prevDocument === undefined) delete globalThis.document;
        else globalThis.document = prevDocument;
        if (prevWindowCtor === undefined) delete globalThis.Window;
        else globalThis.Window = prevWindowCtor;
    }
});

test('bootEmbedReadiness waits for boot AG Grid fetch and trackPromise before emitting adasi:embed-ready', async () => {
    let resolveGridFetch;
    const gridFetchPromise = new Promise((resolve) => { resolveGridFetch = resolve; });
    let resolveGridModule;
    const gridModulePromise = new Promise((resolve) => { resolveGridModule = resolve; });

    const readyEvents = [];
    const doc = Object.assign(new EventTarget(), {
        readyState: 'complete',
        documentElement: { dataset: { workspaceEmbed: 'true' } },
    });
    const win = {
        document: doc,
        top: {},
        location: { origin: ORIGIN, href: `${ORIGIN}/purchasing/purchase-orders?_embed=1` },
        fetch: () => gridFetchPromise,
        Request: class FakeRequest {},
        CustomEvent: class FakeCustomEvent { constructor(type) { this.type = type; } },
        dispatchEvent: (ev) => readyEvents.push(ev.type),
        addEventListener: () => {},
        setTimeout,
        clearTimeout,
        requestAnimationFrame: (fn) => setTimeout(fn, 0),
    };
    win.self = win;

    const readiness = bootEmbedReadiness(win);
    assert.ok(readiness, 'bootEmbedReadiness must boot inside an embedded iframe');

    readiness.trackPromise(gridModulePromise);
    const pendingFetch = win.fetch('/purchasing/purchase-orders/grid-data?page=1');
    assert.equal(readiness.isReady, false, 'must stay pending while AG Grid module and boot grid-data fetch are in flight');

    resolveGridModule();
    await new Promise((resolve) => setTimeout(resolve, 40));
    assert.equal(readiness.isReady, false, 'must stay pending while boot grid-data fetch is still unresolved');

    resolveGridFetch({ ok: true, status: 200 });
    await pendingFetch;
    await new Promise((resolve) => setTimeout(resolve, 140));
    assert.equal(readiness.isReady, true, 'must settle cleanly once AG Grid module and boot grid-data fetch complete');
    assert.deepEqual(readyEvents, ['adasi:embed-ready']);
});

test('workspace-shell.js consumes single-RTT workspace_config, prioritizes active embed, staggers background tabs, and preempts on activation', () => {
    const testDir = dirname(fileURLToPath(import.meta.url));
    const shellJs = readFileSync(resolve(testDir, '../../resources/js/workspace-shell.js'), 'utf8');
    const authJs = readFileSync(resolve(testDir, '../../resources/js/auth.js'), 'utf8');

    assert.equal(shellJs.includes('detail.workspace_config || parseWorkspaceConfigFromDocument(detail.document)'), true);
    assert.equal(shellJs.includes('const pendingLocaleSyncFrames = new Map();'), true);
    assert.equal(shellJs.includes('syncedLocaleFrames.get(frameId) !== attempt'), true);
    assert.equal(shellJs.includes('prepareLocale?.(option.dataset?.localeOption || option.value)'), true);
    assert.equal(shellJs.includes('await syncFrameLocale(activeFrameId, activeIframe, syncPayload, { seq });'), true);
    assert.equal(shellJs.includes('for (const frameId of backgroundFrameIds)'), true);
    assert.equal(shellJs.includes('pendingLocaleSyncFrames.delete(frameId);'), true);
    assert.equal(shellJs.includes('syncLocaleIfNeeded(res.frame.frameId, activeIframe, activeWin, activeDoc);'), true);
    assert.equal(authJs.includes("hasMarker('form[data-locale-switcher], [data-locale-option]')"), true);
});

test('resolveActiveSidebarLinks highlights only the specific link when sibling routes share a moduleKey', () => {
    const localSupplierLinks = [
        { url: `${ORIGIN}${PREFIX}/local-supplier/dashboard`, key: 'dashboard' },
        { url: `${ORIGIN}${PREFIX}/local-supplier/invoices/create`, key: 'invoices' },
        { url: `${ORIGIN}${PREFIX}/local-supplier/invoices`, key: 'invoices' },
        { url: `${ORIGIN}${PREFIX}/local-supplier/purchase-orders`, key: 'purchase-orders' },
    ];

    // Invoice Register list highlights only Invoice Register (never Submit Invoice)
    assert.deepEqual(
        resolveActiveSidebarLinks(localSupplierLinks, {
            activeUrl: `${ORIGIN}${PREFIX}/local-supplier/invoices?status=SUBMITTED`,
            activeKey: 'invoices',
            catalog: SAMPLE_CATALOG,
            origin: ORIGIN,
        }),
        [false, false, true, false],
    );

    // Submit Invoice highlights only Submit Invoice (longest path match wins over /invoices prefix)
    assert.deepEqual(
        resolveActiveSidebarLinks(localSupplierLinks, {
            activeUrl: `${ORIGIN}${PREFIX}/local-supplier/invoices/create`,
            activeKey: 'invoices',
            catalog: SAMPLE_CATALOG,
            origin: ORIGIN,
        }),
        [false, true, false, false],
    );

    // Invoice detail / revision / receipt highlights only Invoice Register
    assert.deepEqual(
        resolveActiveSidebarLinks(localSupplierLinks, {
            activeUrl: `${ORIGIN}${PREFIX}/local-supplier/invoices/AbCd1234`,
            activeKey: 'invoices',
            catalog: SAMPLE_CATALOG,
            origin: ORIGIN,
        }),
        [false, false, true, false],
    );

    // GA Claims vs Submit Claim share moduleKey "claims" and remain distinct
    const gaLinks = [
        { url: `${ORIGIN}${PREFIX}/ga/dashboard`, key: 'dashboard' },
        { url: `${ORIGIN}${PREFIX}/ga/claims`, key: 'claims' },
        { url: `${ORIGIN}${PREFIX}/ga/claims/create`, key: 'claims' },
    ];
    assert.deepEqual(
        resolveActiveSidebarLinks(gaLinks, {
            activeUrl: `${ORIGIN}${PREFIX}/ga/claims`,
            activeKey: 'claims',
            catalog: SAMPLE_CATALOG,
            origin: ORIGIN,
        }),
        [false, true, false],
    );
    assert.deepEqual(
        resolveActiveSidebarLinks(gaLinks, {
            activeUrl: `${ORIGIN}${PREFIX}/ga/claims/create`,
            activeKey: 'claims',
            catalog: SAMPLE_CATALOG,
            origin: ORIGIN,
        }),
        [false, false, true],
    );

    // Non-prefix sibling overview views still fall back to moduleKey matching
    assert.deepEqual(
        resolveActiveSidebarLinks(
            [
                { url: `${ORIGIN}${PREFIX}/purchasing/comparison/inter-supplier`, key: 'comparison' },
                { url: `${ORIGIN}${PREFIX}/purchasing/shipments`, key: 'shipments' },
            ],
            {
                activeUrl: `${ORIGIN}${PREFIX}/purchasing/comparison/historical`,
                activeKey: 'comparison',
                catalog: SAMPLE_CATALOG,
                origin: ORIGIN,
            },
        ),
        [true, false],
    );

    // Empty activeUrl clears all active highlights
    assert.deepEqual(
        resolveActiveSidebarLinks(localSupplierLinks, {
            activeUrl: '',
            activeKey: null,
            catalog: SAMPLE_CATALOG,
            origin: ORIGIN,
        }),
        [false, false, false, false],
    );
});

test('bootWorkspaceEmbedBridge preserves _embed=1 on un-prevented [data-server-tab] fallback clicks without opening a workspace tab', async () => {
    const { bootWorkspaceEmbedBridge } = await import('../../resources/js/workspace-embed-bridge.js');
    const saved = {
        window: globalThis.window,
        Window: globalThis.Window,
        document: globalThis.document,
        HTMLFormElement: globalThis.HTMLFormElement,
    };

    const docListeners = new Map();
    const winListeners = new Map();
    const shellCalls = { openUrl: [], handleEmbedLinkClick: [], openedUrls: [] };
    const parentShell = {
        showToast: () => {},
        openChatDrawer: () => {},
        openChatConversation: () => {},
        openLightbox: () => {},
        openSmartPanel: () => {},
        breakoutToTop: (url) => shellCalls.openedUrls.push(url),
        openUrl: (url) => shellCalls.openUrl.push(url),
        handleEmbedLinkClick: (...args) => {
            shellCalls.handleEmbedLinkClick.push(args);
            return 'handled';
        },
        syncPreferencesFromEmbed: () => {},
        dismissFloatingOverlays: () => {},
        notifyEmbedBooted: () => {},
        notifyEmbedReady: () => {},
    };

    const fakeDoc = {
        title: 'Inter-Supplier Comparison',
        addEventListener(type, handler, capture = false) {
            const list = docListeners.get(type) ?? [];
            list.push({ handler, capture: Boolean(capture) });
            docListeners.set(type, list);
        },
    };
    class FakeWindow {}
    const fakeWin = Object.assign(new FakeWindow(), {
        location: { origin: ORIGIN, href: `${ORIGIN}/v1/ADSI_DEV/purchasing/comparison/inter-supplier?_embed=1` },
        document: fakeDoc,
        history: {
            pushState() {},
            replaceState() {},
        },
        addEventListener(type, handler) {
            const list = winListeners.get(type) ?? [];
            list.push(handler);
            winListeners.set(type, list);
        },
        parent: {
            location: { origin: ORIGIN },
            AdasiWorkspaceShell: parentShell,
        },
        AdasiPortal: { pathPrefix: 'v1/ADSI_DEV', httpPrefix: '/v1/ADSI_DEV' },
    });
    fakeWin.self = fakeWin;
    globalThis.window = fakeWin;
    globalThis.Window = FakeWindow;
    globalThis.document = fakeDoc;
    globalThis.HTMLFormElement = class FakeForm {};

    try {
        const booted = bootWorkspaceEmbedBridge();
        assert.equal(booted, parentShell);

        const attributes = new Map([
            ['href', '/v1/ADSI_DEV/purchasing/comparison/historical?currency=USD'],
            ['data-server-tab', ''],
            ['data-tab-name', 'historical'],
        ]);
        const tabAnchor = {
            get href() {
                return new URL(attributes.get('href'), fakeWin.location.href).toString();
            },
            set href(value) {
                attributes.set('href', String(value));
            },
            hasAttribute: (name) => attributes.has(name),
            getAttribute: (name) => attributes.get(name) ?? null,
            setAttribute: (name, value) => attributes.set(name, String(value)),
            closest: (selector) => (selector === 'a[href]' ? tabAnchor : null),
        };

        let defaultPrevented = false;
        const clickEvent = {
            target: tabAnchor,
            button: 0,
            metaKey: false,
            ctrlKey: false,
            shiftKey: false,
            altKey: false,
            get defaultPrevented() {
                return defaultPrevented;
            },
            preventDefault() {
                defaultPrevented = true;
            },
            stopImmediatePropagation() {},
        };

        for (const { handler, capture } of docListeners.get('click') ?? []) {
            if (!capture) handler(clickEvent);
        }

        assert.equal(defaultPrevented, false, 'fallback native navigation stays un-prevented');
        assert.equal(shellCalls.handleEmbedLinkClick.length, 0, 'must never spawn a new WorkspaceShell tab for a server-tab link');
        const resolved = new URL(tabAnchor.getAttribute('href'), fakeWin.location.href);
        assert.equal(resolved.searchParams.get('_embed'), '1', 'fallback [data-server-tab] href must carry _embed=1 to avoid X-Frame-Options: DENY');
        assert.equal(resolved.searchParams.get('currency'), 'USD');
    } finally {
        if (saved.window === undefined) delete globalThis.window;
        else globalThis.window = saved.window;
        if (saved.Window === undefined) delete globalThis.Window;
        else globalThis.Window = saved.Window;
        if (saved.document === undefined) delete globalThis.document;
        else globalThis.document = saved.document;
        if (saved.HTMLFormElement === undefined) delete globalThis.HTMLFormElement;
        else globalThis.HTMLFormElement = saved.HTMLFormElement;
    }
});

test('resolveShortcutContextMenuItems matches Infor LN section grouping across all three panes', () => {
    const frequentNotFav = resolveShortcutContextMenuItems({
        pane: 'frequent',
        isFavorite: false,
        canLocateInMenu: true,
        canFavorite: true,
    });
    assert.deepEqual(
        frequentNotFav.map((group) => group.map((item) => item.id)),
        [
            ['open-item', 'open-new-window', 'locate-in-menu'],
            ['delete-item', 'delete-all-items'],
            ['toggle-favorite'],
        ],
    );
    assert.equal(frequentNotFav[1][1].danger, true);
    assert.equal(frequentNotFav[2][0].isFavorite, false);

    const frequentFav = resolveShortcutContextMenuItems({
        pane: 'frequent',
        isFavorite: true,
        canLocateInMenu: true,
        canFavorite: true,
    });
    assert.equal(frequentFav[2][0].isFavorite, true);
    assert.equal(frequentFav[2][0].current, true);

    const bookmarkNoSidebarMatch = resolveShortcutContextMenuItems({
        pane: 'bookmarks',
        isFavorite: false,
        canLocateInMenu: false,
        canFavorite: true,
    });
    assert.deepEqual(
        bookmarkNoSidebarMatch.map((group) => group.map((item) => item.id)),
        [
            ['open-item', 'open-new-window'],
            ['delete-item', 'delete-all-items'],
            ['toggle-favorite'],
        ],
    );

    const favoritePane = resolveShortcutContextMenuItems({
        pane: 'favorites',
        isFavorite: true,
        canLocateInMenu: true,
        canFavorite: true,
    });
    assert.deepEqual(
        favoritePane.map((group) => group.map((item) => item.id)),
        [
            ['open-item', 'open-new-window', 'locate-in-menu'],
            ['delete-item', 'delete-all-items'],
        ],
    );
});

test('Shortcuts item contextmenu CSS, templates, locate-in-menu wiring, and contrast rules stay intact', () => {
    const testDir = dirname(fileURLToPath(import.meta.url));
    const repoRoot = resolve(testDir, '../..');
    const wsCss = readFileSync(resolve(repoRoot, 'resources/css/workspace-shell.css'), 'utf8');
    const appCss = readFileSync(resolve(repoRoot, 'resources/css/app.css'), 'utf8');
    const sessionBarBlade = readFileSync(resolve(repoRoot, 'resources/views/partials/workspace-session-bar.blade.php'), 'utf8');
    const appBlade = readFileSync(resolve(repoRoot, 'resources/views/layouts/app.blade.php'), 'utf8');

    assert.equal(wsCss.includes('.workspace-shortcuts__row.is-context-selected'), true);
    assert.equal(wsCss.includes('outline: 2px solid var(--md-on-primary);'), true);
    assert.equal(wsCss.includes('.workspace-shortcuts__empty'), true);
    assert.equal(wsCss.includes('@media (forced-colors: active)'), true);
    assert.equal(appCss.includes('.sidebar-link.is-located'), true);
    assert.equal(appCss.includes(':root[data-shell="slate"] .sidebar .sidebar-link.is-located'), true);

    for (const icon of ['arrow-up-right', 'external-link', 'panel-left', 'ellipsis-vertical', 'trash-2', 'star']) {
        assert.equal(sessionBarBlade.includes(`data-workspace-icon="${icon}"`), true, `missing icon template ${icon}`);
    }
    assert.equal(appBlade.includes('x-on:ui-sidebar-locate.window'), true);
});

test('bootWorkspaceShell supports right-click, Shift+F10, row trigger, and all six shortcut context actions cleanly', async () => {
    const testDir = dirname(fileURLToPath(import.meta.url));
    const repoRoot = resolve(testDir, '../..');
    const saved = {
        window: globalThis.window,
        document: globalThis.document,
        HTMLElement: globalThis.HTMLElement,
        HTMLButtonElement: globalThis.HTMLButtonElement,
        CustomEvent: globalThis.CustomEvent,
        localStorage: globalThis.localStorage,
        CSS: globalThis.CSS,
    };

    class MiniClassList {
        constructor(el, initial = []) {
            this.el = el;
            this.set = new Set(initial.filter(Boolean));
        }
        add(...names) { names.forEach((n) => this.set.add(n)); }
        remove(...names) { names.forEach((n) => this.set.delete(n)); }
        toggle(name, force) {
            if (force === undefined) {
                if (this.set.has(name)) this.set.delete(name);
                else this.set.add(name);
            } else if (force) this.set.add(name);
            else this.set.delete(name);
        }
        contains(name) { return this.set.has(name); }
        toString() { return Array.from(this.set).join(' '); }
    }

    function simpleMatch(el, token) {
        if (!token || token === '*') return true;
        const attrNot = token.match(/:not\(\[([^\]]+)\]\)/);
        let base = token;
        let excludedAttr = null;
        if (attrNot) {
            excludedAttr = attrNot[1];
            base = token.replace(attrNot[0], '');
        }
        if (excludedAttr && el.hasAttribute(excludedAttr)) return false;

        const idMatch = base.match(/#([A-Za-z0-9_-]+)/);
        if (idMatch && el.id !== idMatch[1]) return false;

        const classMatches = Array.from(base.matchAll(/\.([A-Za-z0-9_-]+)/g)).map((m) => m[1]);
        const attrMatches = Array.from(base.matchAll(/\[([^\]=]+)(?:="([^"]*)")?\]/g)).map((m) => [m[1], m[2]]);
        const tagPart = base
            .replace(/#[A-Za-z0-9_-]+/g, '')
            .replace(/\.[A-Za-z0-9_-]+/g, '')
            .replace(/\[[^\]]+\]/g, '')
            .trim();

        if (tagPart && el.tagName.toLowerCase() !== tagPart.toLowerCase()) return false;
        if (classMatches.some((cls) => !el.classList.contains(cls))) return false;
        for (const [k, v] of attrMatches) {
            if (!el.hasAttribute(k)) return false;
            if (v !== undefined && el.getAttribute(k) !== v) return false;
        }
        return true;
    }

    function selectorMatches(el, selector) {
        return selector.split(',').some((part) => {
            const tokens = part.trim().replace(/:scope\s*>\s*/g, '').split(/\s+/).filter(Boolean);
            if (!tokens.length || !simpleMatch(el, tokens[tokens.length - 1])) return false;
            let cur = el.parentNode;
            for (let i = tokens.length - 2; i >= 0; i -= 1) {
                while (cur && !simpleMatch(cur, tokens[i])) cur = cur.parentNode;
                if (!cur) return false;
                cur = cur.parentNode;
            }
            return true;
        });
    }

    class MiniElement {
        constructor(tagName = 'div') {
            this.tagName = String(tagName).toUpperCase();
            this.attrs = new Map();
            this.classList = new MiniClassList(this);
            this.style = { setProperty: () => {}, removeProperty: () => {} };
            this.children = [];
            this.parentNode = null;
            this.listeners = new Map();
            this.hidden = false;
            this.disabled = false;
            this.tabIndex = 0;
            this._text = '';
            this.dataset = new Proxy({}, {
                get: (_t, prop) => {
                    const attr = `data-${String(prop).replace(/[A-Z]/g, (m) => `-${m.toLowerCase()}`)}`;
                    return this.attrs.get(attr);
                },
                set: (_t, prop, val) => {
                    const attr = `data-${String(prop).replace(/[A-Z]/g, (m) => `-${m.toLowerCase()}`)}`;
                    this.attrs.set(attr, String(val));
                    return true;
                },
                deleteProperty: (_t, prop) => {
                    const attr = `data-${String(prop).replace(/[A-Z]/g, (m) => `-${m.toLowerCase()}`)}`;
                    this.attrs.delete(attr);
                    return true;
                },
            });
        }
        get className() { return this.classList.toString(); }
        set className(val) { this.classList = new MiniClassList(this, String(val || '').split(/\s+/)); }
        get parentElement() { return this.parentNode; }
        get firstElementChild() { return this.children[0] || null; }
        get firstChild() { return this.children[0] || null; }
        get isConnected() {
            let cur = this;
            while (cur) {
                if (cur === doc.body || cur === doc.documentElement) return true;
                cur = cur.parentNode;
            }
            return false;
        }
        get id() { return this.getAttribute('id') || ''; }
        set id(v) { this.setAttribute('id', v); }
        get textContent() { return this.children.length ? this._text + this.children.map((c) => c.textContent).join('') : this._text; }
        set textContent(v) { this._text = String(v ?? ''); this.children = []; }
        get attributes() {
            return Array.from(this.attrs.entries()).map(([name, value]) => ({ name, value }));
        }
        setAttribute(k, v) {
            if (k === 'hidden') this.hidden = true;
            this.attrs.set(k, String(v));
        }
        getAttribute(k) { return this.attrs.has(k) ? this.attrs.get(k) : null; }
        hasAttribute(k) { return k === 'hidden' ? this.hidden || this.attrs.has('hidden') : this.attrs.has(k); }
        removeAttribute(k) {
            if (k === 'hidden') this.hidden = false;
            this.attrs.delete(k);
        }
        appendChild(child) {
            if (child.parentNode) child.remove();
            child.parentNode = this;
            this.children.push(child);
            return child;
        }
        append(...nodes) { nodes.forEach((n) => this.appendChild(n)); }
        before(node) {
            if (!this.parentNode) return;
            const idx = this.parentNode.children.indexOf(this);
            if (idx !== -1) {
                node.parentNode = this.parentNode;
                this.parentNode.children.splice(idx, 0, node);
            }
        }
        remove() {
            if (!this.parentNode) return;
            const idx = this.parentNode.children.indexOf(this);
            if (idx !== -1) this.parentNode.children.splice(idx, 1);
            this.parentNode = null;
        }
        replaceChildren(...nodes) {
            this.children.forEach((c) => { c.parentNode = null; });
            this.children = [];
            nodes.forEach((n) => this.appendChild(n));
        }
        cloneNode(deep = false) {
            const copy = new MiniElement(this.tagName);
            copy.className = this.className;
            for (const [k, v] of this.attrs) copy.attrs.set(k, v);
            copy._text = this._text;
            if (deep) this.children.forEach((c) => copy.appendChild(c.cloneNode(true)));
            return copy;
        }
        querySelectorAll(selector) {
            const out = [];
            const walk = (node) => {
                for (const c of node.children) {
                    if (selectorMatches(c, selector)) out.push(c);
                    walk(c);
                }
            };
            walk(this);
            return out;
        }
        querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
        matches(selector) { return selectorMatches(this, selector); }
        closest(selector) {
            let cur = this;
            while (cur) {
                if (selectorMatches(cur, selector)) return cur;
                cur = cur.parentNode;
            }
            return null;
        }
        contains(node) {
            let cur = node;
            while (cur) {
                if (cur === this) return true;
                cur = cur.parentNode;
            }
            return false;
        }
        getBoundingClientRect() { return { left: 100, top: 200, width: 200, height: 180, right: 300, bottom: 380 }; }
        addEventListener(type, fn, capture = false) {
            const arr = this.listeners.get(type) ?? [];
            arr.push({ fn, capture: Boolean(capture) });
            this.listeners.set(type, arr);
        }
        removeEventListener(type, fn) {
            const arr = this.listeners.get(type) ?? [];
            this.listeners.set(type, arr.filter((entry) => entry.fn !== fn));
        }
        dispatchEvent(evt) {
            evt.target ??= this;
            const chain = [];
            let cur = this;
            while (cur) {
                chain.unshift(cur);
                cur = cur.parentNode;
            }
            chain.unshift(doc);
            for (const node of chain) {
                if (evt._stopped) break;
                for (const h of node.listeners?.get(evt.type) ?? []) {
                    if (h.capture && !evt._stoppedImmediately) h.fn(evt);
                }
            }
            for (let i = chain.length - 1; i >= 0; i -= 1) {
                if (evt._stopped) break;
                for (const h of chain[i].listeners?.get(evt.type) ?? []) {
                    if (!h.capture && !evt._stoppedImmediately) h.fn(evt);
                }
            }
            return !evt.defaultPrevented;
        }
        focus() { doc.activeElement = this; }
        click() {
            this.dispatchEvent({
                type: 'click',
                target: this,
                button: 0,
                detail: 1,
                defaultPrevented: false,
                preventDefault() { this.defaultPrevented = true; },
                stopPropagation() { this._stopped = true; },
                stopImmediatePropagation() { this._stopped = true; this._stoppedImmediately = true; },
            });
        }
    }

    class MiniButton extends MiniElement { constructor() { super('button'); } }

    const storeData = new Map();
    const fakeStorage = {
        getItem: (k) => (storeData.has(k) ? storeData.get(k) : null),
        setItem: (k, v) => storeData.set(k, String(v)),
    };

    const doc = {
        hidden: false,
        title: 'ADASI Portal',
        activeElement: null,
        documentElement: new MiniElement('html'),
        body: new MiniElement('body'),
        listeners: new Map(),
        createElement: (tag) => (tag === 'button' ? new MiniButton() : new MiniElement(tag)),
        addEventListener(type, fn, capture = false) {
            const arr = this.listeners.get(type) ?? [];
            arr.push({ fn, capture: Boolean(capture) });
            this.listeners.set(type, arr);
        },
        removeEventListener(type, fn) {
            const arr = this.listeners.get(type) ?? [];
            this.listeners.set(type, arr.filter((entry) => entry.fn !== fn));
        },
        querySelector: (s) => doc.body.querySelector(s),
        querySelectorAll: (s) => doc.body.querySelectorAll(s),
        getElementById: (id) => doc.body.querySelector(`[id="${id}"]`),
    };
    doc.documentElement.appendChild(doc.body);

    function el(tag, attrs = {}, children = []) {
        const node = tag === 'button' ? new MiniButton() : new MiniElement(tag);
        for (const [k, v] of Object.entries(attrs)) {
            if (k === 'class') node.className = v;
            else node.setAttribute(k, v);
        }
        for (const child of children) {
            if (typeof child === 'string') node.textContent = child;
            else node.appendChild(child);
        }
        return node;
    }

    const qaShipLink = el('a', { href: `${ORIGIN}${PREFIX}/purchasing/shipments`, class: 'sidebar-link', 'data-quick-access': '' }, ['Shipments QA']);
    const canonicalShipLink = el('a', { href: `${ORIGIN}${PREFIX}/purchasing/shipments`, class: 'sidebar-link' }, ['Shipments']);
    const poLink = el('a', { href: `${ORIGIN}${PREFIX}/purchasing/purchase-orders`, class: 'sidebar-link' }, ['Purchase Orders']);
    const sidebarEl = el('aside', { id: 'sidebar' }, [
        el('div', { class: 'sidebar-heading' }, ['Procurement']),
        qaShipLink,
        canonicalShipLink,
        poLink,
    ]);
    const tabMenuEl = el('div', { class: 'workspace-session-menu', hidden: '', role: 'menu', 'aria-label': 'Session actions', 'data-workspace-session-menu': '' });
    const shortcutsSelectBtn = el('button', { type: 'button', role: 'tab', 'aria-selected': 'true', 'data-workspace-shortcuts-select': '' }, ['Shortcuts']);
    const shortcutsListEl = el('div', { 'data-workspace-sessionlist': '' });
    const tabbarEl = el('div', { 'data-workspace-sessionbar': '' }, [shortcutsSelectBtn, shortcutsListEl]);
    const shortcutsFavUl = el('ul', { 'data-shortcuts-favorites': '' });
    const shortcutsBmUl = el('ul', { 'data-shortcuts-bookmarks': '' });
    const shortcutsFreqUl = el('ul', { 'data-shortcuts-frequent': '' });
    const favToggleBtn = el('button', { type: 'button', 'data-shortcuts-pane-toggle': 'favorites' }, ['Minimize']);
    const freqToggleBtn = el('button', { type: 'button', 'data-shortcuts-pane-toggle': 'frequent' }, ['Minimize']);
    const shortcutsPanel = el('section', { 'data-workspace-panel': 'shortcuts' }, [
        el('div', { 'data-shortcuts-board': '' }, [
            el('section', { 'data-shortcuts-pane': 'favorites' }, [favToggleBtn, shortcutsFavUl]),
            el('section', { 'data-shortcuts-pane': 'bookmarks' }, [shortcutsBmUl]),
            el('section', { 'data-shortcuts-pane': 'frequent' }, [freqToggleBtn, shortcutsFreqUl]),
        ]),
    ]);
    const stageEl = el('main', { 'data-workspace-stage': '' }, [
        el('div', { 'data-workspace-frames': '' }, [shortcutsPanel]),
    ]);
    const liveRegionEl = el('span', { 'data-workspace-live-region': '' });
    const tplRoot = el('div');
    ['x', 'check', 'layers', 'square-stack', 'chevron-down', 'chevron-right', 'copy', 'refresh-cw', 'external-link', 'compass', 'star', 'bookmark', 'pin', 'pin-off', 'rotate-ccw', 'arrow-left', 'arrow-right', 'trash-2', 'arrow-up-right', 'panel-left', 'ellipsis-vertical'].forEach((name) => {
        const tpl = el('template', { 'data-workspace-icon': name });
        tpl.content = { firstElementChild: el('svg', { class: 'ui-icon', 'aria-hidden': 'true' }) };
        tplRoot.appendChild(tpl);
    });
    doc.body.append(sidebarEl, tabbarEl, tabMenuEl, stageEl, liveRegionEl, tplRoot);

    const winListeners = new Map();
    const openedWindows = [];
    const locateEvents = [];
    const shortTimers = new Map();
    let timerSeq = 1;
    let confirmAllResult = false;
    const confirmCalls = [];
    const flushShortTimers = () => {
        for (const [id, fn] of Array.from(shortTimers.entries())) {
            shortTimers.delete(id);
            fn();
        }
    };

    const scopeSuffix = '42:import';
    fakeStorage.setItem(`adasi:workspace:usage:${scopeSuffix}`, JSON.stringify({
        [`${PREFIX}/purchasing/shipments`]: { count: 9, lastUsedAt: 2000 },
        [`${PREFIX}/purchasing/purchase-orders`]: { count: 3, lastUsedAt: 1000 },
    }));
    fakeStorage.setItem(`adasi:workspace:favorites:${scopeSuffix}`, JSON.stringify([]));
    fakeStorage.setItem(`adasi:workspace:bookmarks:${scopeSuffix}`, JSON.stringify([
        { url: `${ORIGIN}${PREFIX}/purchasing/purchase-orders?status=open`, label: 'Open POs', moduleKey: 'purchase-orders', createdAt: 500 },
    ]));

    class FakeCustomEvent { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } }

    const fakeWin = {
        location: { origin: ORIGIN, href: `${ORIGIN}${PREFIX}/purchasing/dashboard`, assign: () => {} },
        innerWidth: 1366,
        innerHeight: 900,
        document: doc,
        localStorage: fakeStorage,
        history: { replaceState: () => {}, pushState: () => {} },
        matchMedia: () => ({ matches: false }),
        getComputedStyle: () => ({ transitionDuration: '0ms', transitionDelay: '0ms', columnGap: '4px', gap: '4px', getPropertyValue: () => '' }),
        requestAnimationFrame: (cb) => { cb(); return 1; },
        setTimeout: (fn, ms = 0) => {
            const id = timerSeq++;
            if (ms <= 500 && typeof fn === 'function') shortTimers.set(id, fn);
            return id;
        },
        clearTimeout: (id) => { shortTimers.delete(id); },
        open: (url, target, features) => { openedWindows.push({ url, target, features }); return null; },
        addEventListener: (type, fn) => {
            const arr = winListeners.get(type) ?? [];
            arr.push(fn);
            winListeners.set(type, arr);
        },
        dispatchEvent: (evt) => {
            if (evt.type === 'ui-sidebar-locate') locateEvents.push(evt.detail);
            return true;
        },
        AdasiAlert: {
            confirmDanger: async (opts) => {
                confirmCalls.push(opts);
                return { isConfirmed: confirmAllResult };
            },
        },
        AdasiWorkspaceShellConfig: {
            enabled: true,
            initialMode: 'shortcuts',
            userId: 42,
            portalScope: 'import',
            pathPrefix: PREFIX.slice(1),
            menuPathTitles: {
                [`${PREFIX}/purchasing/shipments`]: 'Shipments',
                [`${PREFIX}/purchasing/purchase-orders`]: 'Purchase Orders',
            },
            indexPaths: [`${PREFIX}/purchasing/shipments`, `${PREFIX}/purchasing/purchase-orders`],
            i18n: {
                favorites: 'Favorites',
                bookmarks: 'Bookmarks',
                frequentlyUsed: 'Frequently Used',
                openItem: 'Open Item',
                openItemNewWindow: 'Open Item in new Window',
                locateInMenu: 'Locate in menu',
                deleteItem: 'Delete Item',
                deleteAllItems: 'Delete All Items...',
                addFavorite: 'Add to Favorites',
                removeFavorite: 'Remove from Favorites',
                shortcutActionsFor: 'Shortcut actions: :label',
                deleteAllConfirmTitle: 'Delete all items from :pane?',
                deleteAllConfirmText: 'All shortcuts in the :pane list will be removed.',
                deleteAllConfirmAction: 'Delete All',
                cancel: 'Cancel',
                emptyFavorites: 'No favorites yet.',
                emptyBookmarks: 'No bookmarked sessions yet.',
            },
        },
    };

    globalThis.window = fakeWin;
    globalThis.document = doc;
    globalThis.HTMLElement = MiniElement;
    globalThis.HTMLButtonElement = MiniButton;
    globalThis.CustomEvent = FakeCustomEvent;
    globalThis.localStorage = fakeStorage;
    globalThis.CSS = { escape: (s) => String(s) };

    try {
        const { bootWorkspaceShell } = await import(pathToFileURL(resolve(repoRoot, 'resources/js/workspace-shell.js')).href);
        bootWorkspaceShell();
        assert.equal(doc.title, 'Shortcuts – ADASI Supplier Portal');

        const firstFreqRow = shortcutsFreqUl.querySelector('.workspace-shortcuts__row');
        const firstFreqBtn = firstFreqRow?.querySelector('.workspace-shortcuts__item');
        assert.ok(firstFreqRow && firstFreqBtn);
        assert.match(firstFreqBtn.textContent, /Shipments/);

        // 1. Right-click opens context menu with all 3 groups and highlights row
        let ctxDefaultPrevented = false;
        firstFreqBtn.dispatchEvent({
            type: 'contextmenu',
            target: firstFreqBtn,
            clientX: 240,
            clientY: 310,
            defaultPrevented: false,
            preventDefault() { ctxDefaultPrevented = true; this.defaultPrevented = true; },
            stopPropagation() { this._stopped = true; },
            stopImmediatePropagation() { this._stopped = true; this._stoppedImmediately = true; },
        });
        assert.equal(ctxDefaultPrevented, true);
        assert.equal(tabMenuEl.hidden, false);
        assert.equal(firstFreqRow.classList.contains('is-context-selected'), true);
        assert.deepEqual(
            tabMenuEl.querySelectorAll('[role="menuitem"]').map((m) => m.dataset.shortcutMenuAction),
            ['open-item', 'open-new-window', 'locate-in-menu', 'delete-item', 'delete-all-items', 'toggle-favorite'],
        );
        assert.equal(tabMenuEl.querySelectorAll('[role="separator"]').length, 2);

        // 2. Open Item in new Window uses window.open with noopener,noreferrer and clean canonical URL
        tabMenuEl.querySelector('[data-shortcut-menu-action="open-new-window"]').click();
        assert.equal(tabMenuEl.classList.contains('is-closing'), true);
        assert.equal(firstFreqRow.classList.contains('is-context-selected'), false);
        flushShortTimers();
        assert.equal(tabMenuEl.hidden, true);
        assert.equal(openedWindows.length, 1);
        assert.equal(openedWindows[0].url, `${ORIGIN}${PREFIX}/purchasing/shipments`);
        assert.equal(openedWindows[0].target, '_blank');
        assert.equal(openedWindows[0].features, 'noopener,noreferrer');

        // 3. Keyboard Shift+F10 re-opens menu & Locate in menu targets canonical sidebar link (not Quick Access duplicate)
        const currentFreqRow = shortcutsFreqUl.querySelector('.workspace-shortcuts__row');
        const currentFreqBtn = currentFreqRow.querySelector('.workspace-shortcuts__item');
        currentFreqBtn.focus();
        currentFreqBtn.dispatchEvent({
            type: 'keydown',
            key: 'F10',
            shiftKey: true,
            target: currentFreqBtn,
            defaultPrevented: false,
            preventDefault() { this.defaultPrevented = true; },
            stopPropagation() { this._stopped = true; },
            stopImmediatePropagation() { this._stopped = true; this._stoppedImmediately = true; },
        });
        assert.equal(tabMenuEl.hidden, false);
        tabMenuEl.querySelector('[data-shortcut-menu-action="locate-in-menu"]').click();
        assert.equal(locateEvents.length, 1);
        assert.equal(locateEvents[0].targetEl, canonicalShipLink);

        // 4. Add to Favorites -> adds Shipments to Favorites, and row trigger toggles -> Remove from Favorites
        const menuTrigger = shortcutsFreqUl.querySelector('[data-shortcuts-menu-trigger]');
        menuTrigger.click();
        assert.equal(menuTrigger.getAttribute('aria-expanded'), 'true');
        tabMenuEl.querySelector('[data-shortcut-menu-action="toggle-favorite"]').click();
        assert.equal(shortcutsFavUl.querySelectorAll('.workspace-shortcuts__row').length, 1);

        const nextMenuTrigger = shortcutsFreqUl.querySelector('[data-shortcuts-menu-trigger]');
        nextMenuTrigger.click();
        assert.match(tabMenuEl.querySelector('[data-shortcut-menu-action="toggle-favorite"]').textContent, /Remove from Favorites/);

        // 5. Delete Item removes ONLY Shipments from Frequently Used, preserves POs & Favorites, moves focus
        tabMenuEl.querySelector('[data-shortcut-menu-action="delete-item"]').click();
        assert.equal(shortcutsFreqUl.querySelectorAll('.workspace-shortcuts__row').length, 1);
        assert.match(shortcutsFreqUl.querySelector('.workspace-shortcuts__item').textContent, /Purchase Orders/);
        assert.equal(shortcutsFavUl.querySelectorAll('.workspace-shortcuts__row').length, 1);
        assert.equal(doc.activeElement, shortcutsFreqUl.querySelector('.workspace-shortcuts__item'));

        // 6. Delete All Items... opens confirmation; Cancel retains items, Confirm empties pane with empty-state notice
        shortcutsFreqUl.querySelector('[data-shortcuts-menu-trigger]').click();
        confirmAllResult = false;
        tabMenuEl.querySelector('[data-shortcut-menu-action="delete-all-items"]').click();
        await Promise.resolve();
        await Promise.resolve();
        assert.equal(confirmCalls.length, 1);
        assert.match(confirmCalls[0].title, /Frequently Used/);
        assert.equal(shortcutsFreqUl.querySelectorAll('.workspace-shortcuts__row').length, 1, 'cancelled bulk delete must keep rows');

        shortcutsFreqUl.querySelector('[data-shortcuts-menu-trigger]').click();
        confirmAllResult = true;
        tabMenuEl.querySelector('[data-shortcut-menu-action="delete-all-items"]').click();
        await Promise.resolve();
        await Promise.resolve();
        assert.equal(shortcutsFreqUl.querySelectorAll('.workspace-shortcuts__row').length, 0);
        assert.ok(shortcutsFreqUl.querySelector('.workspace-shortcuts__empty'), 'emptied pane must render explicit empty state');
        assert.equal(doc.activeElement, freqToggleBtn, 'focus moves safely to pane header control when last item is cleared');

        // 7. Open Item launches inside Workspace Shell (iframe mounted with _embed=1 and commits tab group on load)
        const api = fakeWin.AdasiWorkspaceShell;
        shortcutsFavUl.querySelector('[data-shortcuts-menu-trigger]').click();
        tabMenuEl.querySelector('[data-shortcut-menu-action="open-item"]').click();
        const mountedFrame = stageEl.querySelector('iframe');
        assert.ok(mountedFrame, 'Open Item must mount workspace iframe inside stage');
        assert.match(String(mountedFrame.src || ''), /\/purchasing\/shipments\?_embed=1$/);
        mountedFrame.contentWindow = { location: { href: mountedFrame.src }, document: { title: 'Shipments' } };
        api.notifyEmbedReady(mountedFrame.contentWindow);
        flushShortTimers();
        assert.equal(shortcutsListEl.querySelectorAll('[data-workspace-group]').length, 1);
        assert.equal(doc.title, 'Shipments – ADASI Supplier Portal');

        // 8. Switching back to Shortcuts updates document.title dynamically
        shortcutsSelectBtn.click();
        assert.equal(doc.title, 'Shortcuts – ADASI Supplier Portal');
    } finally {
        if (saved.window === undefined) delete globalThis.window; else globalThis.window = saved.window;
        if (saved.document === undefined) delete globalThis.document; else globalThis.document = saved.document;
        if (saved.HTMLElement === undefined) delete globalThis.HTMLElement; else globalThis.HTMLElement = saved.HTMLElement;
        if (saved.HTMLButtonElement === undefined) delete globalThis.HTMLButtonElement; else globalThis.HTMLButtonElement = saved.HTMLButtonElement;
        if (saved.CustomEvent === undefined) delete globalThis.CustomEvent; else globalThis.CustomEvent = saved.CustomEvent;
        if (saved.localStorage === undefined) delete globalThis.localStorage; else globalThis.localStorage = saved.localStorage;
        if (saved.CSS === undefined) delete globalThis.CSS; else globalThis.CSS = saved.CSS;
    }
});

test('resolveSidebarContextMenuItems returns Infor LN open/new-window/favorite sections for sidebar leaf links', () => {
    const notFav = resolveSidebarContextMenuItems({ isFavorite: false, canFavorite: true });
    assert.deepEqual(
        notFav.map((group) => group.map((item) => item.id)),
        [
            ['open-item', 'open-new-window'],
            ['toggle-favorite'],
        ],
    );
    assert.equal(notFav[1][0].isFavorite, false);
    assert.equal(notFav[1][0].current, false);

    const fav = resolveSidebarContextMenuItems({ isFavorite: true, canFavorite: true });
    assert.equal(fav[1][0].isFavorite, true);
    assert.equal(fav[1][0].current, true);

    const noFav = resolveSidebarContextMenuItems({ isFavorite: false, canFavorite: false });
    assert.deepEqual(
        noFav.map((group) => group.map((item) => item.id)),
        [['open-item', 'open-new-window']],
    );
});

test('bootWorkspaceEmbedBridge waits for adasi:workspace-shell-ready when SSR initial iframe runs before parent shell finishes booting', async () => {
    const previous = { window: globalThis.window, document: globalThis.document, HTMLFormElement: globalThis.HTMLFormElement };
    const { bootWorkspaceEmbedBridge } = await import('../../resources/js/workspace-embed-bridge.js');
    const bootedNotified = [];
    const readyNotified = [];
    const parentWin = new EventTarget();
    Object.assign(parentWin, {
        location: { origin: 'http://adasi_portal_supplier.test', href: 'http://adasi_portal_supplier.test/v1/ADSI_DEV/employee/claims' },
        AdasiWorkspaceShell: null,
    });
    const childWin = new EventTarget();
    const childDoc = Object.assign(new EventTarget(), {
        title: 'Claim Detail',
        documentElement: { dataset: { workspaceEmbed: 'true' } },
    });
    Object.assign(childWin, {
        top: parentWin,
        parent: parentWin,
        document: childDoc,
        location: {
            origin: 'http://adasi_portal_supplier.test',
            href: 'http://adasi_portal_supplier.test/v1/ADSI_DEV/employee/claims/0vl4MN9q?_embed=1',
            assign() {},
        },
        history: { pushState() {}, replaceState() {} },
        AdasiPortal: { pathPrefix: 'v1/ADSI_DEV', httpPrefix: '/v1/ADSI_DEV' },
    });
    childWin.self = childWin;
    globalThis.window = childWin;
    globalThis.document = childDoc;
    globalThis.HTMLFormElement = class {};

    try {
        assert.equal(bootWorkspaceEmbedBridge(), null, 'returns null while parent shell is not booted yet');

        const shellApi = {
            syncPreferencesFromEmbed() {},
            notifyEmbedBooted(win) { bootedNotified.push(win); },
            notifyEmbedReady(win) { readyNotified.push(win); },
            notifyDirty() {},
            notifyMutation() {},
            notifyEmbedNavigated() {},
            handleEmbedLinkClick: () => 'in-place',
            breakoutToTop() {},
            openSmartPanel() {},
        };
        parentWin.AdasiWorkspaceShell = shellApi;
        parentWin.dispatchEvent(new Event('adasi:workspace-shell-ready'));

        assert.equal(bootedNotified.length, 1, 'embed bridge finishes booting once parent shell emits ready event');
        assert.equal(readyNotified.length, 1);
        assert.equal(bootWorkspaceEmbedBridge(), shellApi, 'subsequent calls are idempotent');
    } finally {
        if (previous.window === undefined) delete globalThis.window; else globalThis.window = previous.window;
        if (previous.document === undefined) delete globalThis.document; else globalThis.document = previous.document;
        if (previous.HTMLFormElement === undefined) delete globalThis.HTMLFormElement; else globalThis.HTMLFormElement = previous.HTMLFormElement;
    }
});

test('isTopLevelOnlyUrl allows projected session context URLs inside shell while keeping resource and bare UUIDs top-level', () => {
    const appUuid = '934f47ee-06a4-4f2d-a619-e7cf35e9d91b';
    const sessionCtx = encodeScv2Payload('Create Local PO', 'finlpro100m000', '');
    const resourceCtx = encodeScv2Payload('Security Settings', 'resprfsec0r000', '', TYPE_RESOURCE);

    assert.equal(
        isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/${appUuid}?favoriteContext=${encodeURIComponent(sessionCtx)}&LogicalId=lid%3A%2F%2Fadasi.portal.finance`, ORIGIN, PREFIX),
        false,
        'type=session context URL must stay inside workspace shell instead of breaking out to top'
    );
    assert.equal(
        isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/${appUuid}?favoriteContext=${encodeURIComponent(resourceCtx)}&LogicalId=lid%3A%2F%2Fadasi.portal.shared`, ORIGIN, PREFIX),
        true,
        'type=resource context URL must remain top-level-only'
    );
    assert.equal(
        isTopLevelOnlyUrl(`${ORIGIN}${PREFIX}/${appUuid}`, ORIGIN, PREFIX),
        true,
        'bare appUuid shortcuts URL remains top-level-only'
    );
});

test('embed bridge projects anchors and keeps in-place, download, and security resource clicks off portal.page iframe 403', async () => {
    const { bootWorkspaceEmbedBridge } = await import('../../resources/js/workspace-embed-bridge.js');
    const previous = {
        window: globalThis.window,
        document: globalThis.document,
        HTMLFormElement: globalThis.HTMLFormElement,
    };

    const appUuid = '934f47ee-06a4-4f2d-a619-e7cf35e9d91b';
    const contextLinks = {
        enabled: true,
        linkProjection: true,
        appUuid,
        basePath: '',
        pathPrefix: '/v1/ADSI_DEV',
        sessionMap: [
            {
                action: 'finlpro100m000',
                route: 'finance.local-procurement.create',
                logicalId: 'lid://adasi.portal.finance',
                pathTemplate: '/v1/ADSI_DEV/finance/local-procurement/create',
                params: [],
                queryAllowlist: [],
                hashedKeys: [],
                description: 'Create Local PO',
            },
        ],
        resourceMap: [
            {
                action: 'resatt4100r000',
                route: 'attachments.show',
                logicalId: 'lid://adasi.portal.shared',
                pathTemplate: '/v1/ADSI_DEV/attachments/{attachment}',
                params: ['attachment'],
                queryAllowlist: ['download'],
                hashedKeys: ['attachment'],
                description: 'Attachment Document',
            },
            {
                action: 'resprfsec0r000',
                route: 'profile.security',
                logicalId: 'lid://adasi.portal.shared',
                pathTemplate: '/v1/ADSI_DEV/profile/security',
                params: [],
                queryAllowlist: [],
                hashedKeys: [],
                description: 'Security Settings',
            },
        ],
    };

    const makeFakeAnchor = (href) => {
        const attrs = new Map([['href', href]]);
        const anchor = {
            nodeType: 1,
            tagName: 'A',
            dataset: {},
            textContent: 'Link',
            get href() { return attrs.get('href') || ''; },
            set href(val) { attrs.set('href', String(val)); },
            getAttribute: (name) => attrs.get(name) ?? null,
            setAttribute: (name, val) => attrs.set(name, String(val)),
            hasAttribute: (name) => attrs.has(name),
            closest: (sel) => (sel === 'a[href]' ? anchor : null),
            matches: (sel) => sel === 'a[href]',
            querySelector: () => null,
        };
        return anchor;
    };

    const createAnchor = makeFakeAnchor('http://adasi_portal_supplier.test/v1/ADSI_DEV/finance/local-procurement/create');
    const downloadAnchor = makeFakeAnchor('http://adasi_portal_supplier.test/v1/ADSI_DEV/attachments/AbCdEfGhIjKlMnOpQrStUvWx?download=1');
    const securityAnchor = makeFakeAnchor('http://adasi_portal_supplier.test/v1/ADSI_DEV/profile/security');
    const allAnchors = [createAnchor, downloadAnchor, securityAnchor];

    const assignedUrls = [];
    const breakoutUrls = [];
    const embedClickArgs = [];

    const parentWin = new EventTarget();
    Object.assign(parentWin, {
        location: { origin: ORIGIN, href: `${ORIGIN}/v1/ADSI_DEV/${appUuid}` },
        AdasiWorkspaceShellConfig: { contextLinks },
        AdasiWorkspaceShell: {
            syncPreferencesFromEmbed() {},
            notifyEmbedBooted() {},
            notifyEmbedReady() {},
            notifyDirty() {},
            notifyMutation() {},
            notifyEmbedNavigated() {},
            handleEmbedLinkClick(_win, url) {
                embedClickArgs.push(url);
                return 'in-place';
            },
            breakoutToTop(url) { breakoutUrls.push(url); },
            openSmartPanel() {},
        },
    });

    const childWin = new EventTarget();
    const childDoc = Object.assign(new EventTarget(), {
        title: 'Local PO',
        documentElement: { dataset: { workspaceEmbed: 'true' } },
        querySelectorAll: (sel) => (sel === 'a[href]' ? allAnchors : []),
    });
    Object.assign(childWin, {
        top: parentWin,
        parent: parentWin,
        document: childDoc,
        location: {
            origin: ORIGIN,
            href: `${ORIGIN}/v1/ADSI_DEV/finance/local-procurement?_embed=1`,
            assign(url) { assignedUrls.push(url); },
        },
        history: { pushState() {}, replaceState() {} },
        AdasiPortal: { pathPrefix: 'v1/ADSI_DEV', httpPrefix: '/v1/ADSI_DEV' },
    });
    childWin.self = childWin;
    globalThis.window = childWin;
    globalThis.document = childDoc;
    globalThis.HTMLFormElement = class {};

    try {
        bootWorkspaceEmbedBridge();

        // All 3 anchors are projected on boot
        assert.equal(createAnchor.getAttribute('href'), projectPortalLink('http://adasi_portal_supplier.test/v1/ADSI_DEV/finance/local-procurement/create', ORIGIN, contextLinks));
        assert.equal(downloadAnchor.getAttribute('href'), projectPortalLink('http://adasi_portal_supplier.test/v1/ADSI_DEV/attachments/AbCdEfGhIjKlMnOpQrStUvWx?download=1', ORIGIN, contextLinks));
        assert.equal(securityAnchor.getAttribute('href'), projectPortalLink('http://adasi_portal_supplier.test/v1/ADSI_DEV/profile/security', ORIGIN, contextLinks));

        const dispatchClick = (anchor) => {
            const ev = new Event('click', { cancelable: true });
            Object.defineProperty(ev, 'target', { value: anchor });
            Object.defineProperty(ev, 'button', { value: 0 });
            childDoc.dispatchEvent(ev);
            return ev;
        };

        // 1. In-place session link navigates iframe to internalUrl?_embed=1 (never portal.page&_embed=1)
        const evCreate = dispatchClick(createAnchor);
        assert.equal(evCreate.defaultPrevented, true);
        assert.deepEqual(embedClickArgs, ['http://adasi_portal_supplier.test/v1/ADSI_DEV/finance/local-procurement/create']);
        assert.equal(assignedUrls[0], 'http://adasi_portal_supplier.test/v1/ADSI_DEV/finance/local-procurement/create?_embed=1');
        assert.ok(!assignedUrls[0].includes(appUuid), 'must never assign portal.page with _embed=1');

        // 2. Projected resource download navigates iframe directly to internal download URL (avoids portal.page iframe 403)
        const evDownload = dispatchClick(downloadAnchor);
        assert.equal(evDownload.defaultPrevented, true);
        assert.equal(assignedUrls[1], 'http://adasi_portal_supplier.test/v1/ADSI_DEV/attachments/AbCdEfGhIjKlMnOpQrStUvWx?download=1');

        // 2b. Voucher .print?download=1 link does NOT call breakoutToTop (stays inside page as binary download)
        const voucherDownloadAnchor = makeFakeAnchor('http://adasi_portal_supplier.test/v1/ADSI_DEV/finance/vouchers/AbCdEfGhIjKlMnOpQrStUvWx/print?download=1');
        const evVoucherDownload = dispatchClick(voucherDownloadAnchor);
        assert.equal(evVoucherDownload.defaultPrevented, false);
        assert.equal(breakoutUrls.length, 0, '.print?download=1 must never trigger breakoutToTop');

        // 3. Projected security resource breaks out to top window
        const evSecurity = dispatchClick(securityAnchor);
        assert.equal(evSecurity.defaultPrevented, true);
        assert.deepEqual(breakoutUrls, ['http://adasi_portal_supplier.test/v1/ADSI_DEV/profile/security']);

        // 4. mailto: and tel: links without target get target="_blank" so WorkspaceShell iframes never navigate away
        const mailtoAnchor = makeFakeAnchor('mailto:finance-local@adasi.co.id?subject=Refund');
        const telAnchor = makeFakeAnchor('tel:+6282136753958');
        const evMailto = dispatchClick(mailtoAnchor);
        const evTel = dispatchClick(telAnchor);
        assert.equal(evMailto.defaultPrevented, false);
        assert.equal(evTel.defaultPrevented, false);
        assert.equal(mailtoAnchor.getAttribute('target'), '_blank');
        assert.equal(mailtoAnchor.getAttribute('rel'), 'noopener noreferrer');
        assert.equal(telAnchor.getAttribute('target'), '_blank');
        assert.equal(telAnchor.getAttribute('rel'), 'noopener noreferrer');
    } finally {
        if (previous.window === undefined) delete globalThis.window; else globalThis.window = previous.window;
        if (previous.document === undefined) delete globalThis.document; else globalThis.document = previous.document;
        if (previous.HTMLFormElement === undefined) delete globalThis.HTMLFormElement; else globalThis.HTMLFormElement = previous.HTMLFormElement;
    }
});

test('formatDirtyExitConfirm returns null when clean and formats leave vs logout prompts with session overflow', () => {
    assert.equal(formatDirtyExitConfirm({ dirtyFrames: [], mode: 'leave' }), null);

    const leaveCopy = formatDirtyExitConfirm({
        dirtyFrames: [{ title: 'Purchase Orders' }, { title: 'Shipments' }],
        mode: 'leave',
        i18n: {
            leaveDirtyTitle: 'Unsaved work',
            leaveDirtyConfirm: ':count dirty (:sessions). Continue?',
            leaveDirtyAction: 'Leave now',
            cancel: 'Stay',
        },
    });
    assert.equal(leaveCopy.title, 'Unsaved work');
    assert.equal(leaveCopy.text, '2 dirty (Purchase Orders, Shipments). Continue?');
    assert.equal(leaveCopy.confirmButtonText, 'Leave now');
    assert.equal(leaveCopy.cancelButtonText, 'Stay');

    const logoutCopy = formatDirtyExitConfirm({
        dirtyFrames: [
            { title: 'PO 1' },
            { title: 'PO 2' },
            { title: 'PO 3' },
            { title: 'PO 4' },
            { title: 'PO 5' },
        ],
        mode: 'logout',
    });
    assert.match(logoutCopy.text, /5 open sessions have unsaved changes/);
    assert.match(logoutCopy.text, /PO 1, PO 2, PO 3 \(\+2\)/);
    assert.equal(logoutCopy.confirmButtonText, 'Sign out anyway');

    const singleLogoutCopy = formatDirtyExitConfirm({
        dirtyFrames: [{ title: 'PO 1' }],
        mode: 'logout',
    });
    assert.match(singleLogoutCopy.text, /1 open session has unsaved changes/);
});

test('forwardSignalToFrames forwards negotiation signals to live mounted iframes and skips disconnected or throwing frames', () => {
    class MockSignalEvent {
        constructor(type, init = {}) {
            this.type = type;
            this.detail = init.detail;
        }
    }

    const received = [];
    const liveFrame = {
        isConnected: true,
        contentWindow: {
            closed: false,
            CustomEvent: MockSignalEvent,
            dispatchEvent(evt) {
                received.push({ target: 'live', evt });
            },
        },
    };
    const detachedFrame = {
        isConnected: false,
        contentWindow: {
            closed: false,
            CustomEvent: MockSignalEvent,
            dispatchEvent() {
                throw new Error('detached iframe must not receive signals');
            },
        },
    };
    const closedWinFrame = {
        isConnected: true,
        contentWindow: {
            closed: true,
            CustomEvent: MockSignalEvent,
            dispatchEvent() {
                throw new Error('closed window must not receive signals');
            },
        },
    };
    const nullWinFrame = { isConnected: true, contentWindow: null };
    const throwingFrame = {
        isConnected: true,
        contentWindow: {
            closed: false,
            CustomEvent: MockSignalEvent,
            dispatchEvent() {
                throw new DOMException('Blocked a frame with origin', 'SecurityError');
            },
        },
    };

    const signal = {
        v: 1,
        conversation: 'convHash1',
        negotiation: 'negHash1',
        last_message_id: 99,
        offer_version: 3,
        status: 'COUNTERED',
        occurred_at: '2026-12-18T02:00:00Z',
    };

    const frames = new Map([
        ['f-detached', detachedFrame],
        ['f-closed', closedWinFrame],
        ['f-null', nullWinFrame],
        ['f-throwing', throwingFrame],
        ['f-live', liveFrame],
    ]);

    const delivered = forwardSignalToFrames(frames, signal, MockSignalEvent);
    assert.equal(delivered, 1);
    assert.equal(received.length, 1);
    assert.equal(received[0].evt.type, 'adasi:negotiation-signal');
    assert.deepEqual(received[0].evt.detail, signal);
    assert.equal(forwardSignalToFrames(frames, null, MockSignalEvent), 0);

    const shellSource = readFileSync(new URL('../../resources/js/workspace-shell.js', import.meta.url), 'utf8');
    assert.match(shellSource, /broadcastNegotiationSignal\s*\(\s*signal\s*\)/);
});

test('forwardSignalStateToFrames forwards realtime signal state to live mounted iframes and skips disconnected or throwing frames', () => {
    class MockStateEvent {
        constructor(type, init = {}) {
            this.type = type;
            this.detail = init.detail;
        }
    }

    const received = [];
    const liveFrame = {
        isConnected: true,
        contentWindow: {
            closed: false,
            CustomEvent: MockStateEvent,
            dispatchEvent(evt) {
                received.push(evt);
            },
        },
    };
    const detachedFrame = {
        isConnected: false,
        contentWindow: {
            closed: false,
            CustomEvent: MockStateEvent,
            dispatchEvent() {
                throw new Error('detached iframe must not receive signal state');
            },
        },
    };
    const closedWinFrame = {
        isConnected: true,
        contentWindow: {
            closed: true,
            CustomEvent: MockStateEvent,
            dispatchEvent() {
                throw new Error('closed window must not receive signal state');
            },
        },
    };
    const nullWinFrame = { isConnected: true, contentWindow: null };
    const throwingFrame = {
        isConnected: true,
        contentWindow: {
            closed: false,
            CustomEvent: MockStateEvent,
            dispatchEvent() {
                throw new DOMException('Blocked a frame with origin', 'SecurityError');
            },
        },
    };

    const frames = new Map([
        ['f-detached', detachedFrame],
        ['f-closed', closedWinFrame],
        ['f-null', nullWinFrame],
        ['f-throwing', throwingFrame],
        ['f-live', liveFrame],
    ]);

    const delivered = forwardSignalStateToFrames(frames, { connected: true, state: 'connected' }, MockStateEvent);
    assert.equal(delivered, 1);
    assert.equal(received.length, 1);
    assert.equal(received[0].type, 'adasi:negotiation-signal-state');
    assert.deepEqual(received[0].detail, { connected: true, state: 'connected' });
    assert.equal(forwardSignalStateToFrames(frames, null, MockStateEvent), 0);

    const shellSource = readFileSync(new URL('../../resources/js/workspace-shell.js', import.meta.url), 'utf8');
    assert.match(shellSource, /broadcastNegotiationSignalState\s*\(/);
    assert.match(shellSource, /getNegotiationSignalState\s*\(/);
    assert.match(shellSource, /forwardSignalStateToFrames\s*\(/);
});

test('isPortalPagePath unconditionally detects portal.page UUID paths regardless of favoriteContext payload', async () => {
    const core = await import('../../resources/js/workspace-shell-core.js');
    assert.equal(typeof core.isPortalPagePath, 'function', 'isPortalPagePath must be exported');

    const appUuid = '934f47ee-06a4-4f2d-a619-e7cf35e9d91b';
    const sessionCtx = encodeScv2Payload('Create Local PO', 'finlpro100m000', '');
    const resourceCtx = encodeScv2Payload('Security Settings', 'resprfsec0r000', '', TYPE_RESOURCE);

    assert.equal(core.isPortalPagePath(`${ORIGIN}${PREFIX}/${appUuid}?favoriteContext=${encodeURIComponent(sessionCtx)}`, ORIGIN, PREFIX), true);
    assert.equal(core.isPortalPagePath(`${ORIGIN}${PREFIX}/${appUuid}?favoriteContext=${encodeURIComponent(resourceCtx)}`, ORIGIN, PREFIX), true);
    assert.equal(core.isPortalPagePath(`${ORIGIN}${PREFIX}/${appUuid}?favoriteContext=invalid`, ORIGIN, PREFIX), true);
    assert.equal(core.isPortalPagePath(`${ORIGIN}${PREFIX}/${appUuid}`, ORIGIN, PREFIX), true);
    assert.equal(core.isPortalPagePath(`${ORIGIN}/adasi_portal_supplier/public${PREFIX}/${appUuid}`, ORIGIN, `/adasi_portal_supplier/public${PREFIX}`), true);
    assert.equal(core.isPortalPagePath(`${ORIGIN}${PREFIX}/purchasing/shipments`, ORIGIN, PREFIX), false);
    assert.equal(core.isPortalPagePath(`${ORIGIN}${PREFIX}/purchasing/shipments/${appUuid}`, ORIGIN, PREFIX), false);
    assert.equal(core.isPortalPagePath(`https://evil.example${PREFIX}/${appUuid}`, ORIGIN, PREFIX), false);
});

test('workspace-navigation resolves projected session/resource URLs and never appends _embed=1 onto portal.page', async () => {
    const {
        resolveEmbedSafeNavigation,
        navigateInWorkspaceOrTop,
        navigateDrillInWorkspaceOrTop,
    } = await import('../../resources/js/workspace-navigation.js');

    const appUuid = '934f47ee-06a4-4f2d-a619-e7cf35e9d91b';
    const contextLinks = {
        enabled: true,
        linkProjection: true,
        appUuid,
        basePath: '',
        pathPrefix: '/v1/ADSI_DEV',
        sessionMap: [{
            action: 'finlpro100m000',
            route: 'finance.local-procurement.create',
            logicalId: 'lid://adasi.portal.finance',
            pathTemplate: '/v1/ADSI_DEV/finance/local-procurement/create',
            params: [],
            queryAllowlist: [],
            hashedKeys: [],
            description: 'Create Local PO',
        }],
        resourceMap: [
            {
                action: 'resatt4100r000',
                route: 'attachments.show',
                logicalId: 'lid://adasi.portal.shared',
                pathTemplate: '/v1/ADSI_DEV/attachments/{attachment}',
                params: ['attachment'],
                queryAllowlist: ['download'],
                hashedKeys: ['attachment'],
                description: 'Attachment Document',
            },
            {
                action: 'resprfsec0r000',
                route: 'profile.security',
                logicalId: 'lid://adasi.portal.shared',
                pathTemplate: '/v1/ADSI_DEV/profile/security',
                params: [],
                queryAllowlist: [],
                hashedKeys: [],
                description: 'Security Settings',
            },
        ],
    };

    const assigned = [];
    const breakouts = [];
    const handledLinks = [];
    const drilled = [];
    const parentWin = {
        location: { origin: ORIGIN, href: `${ORIGIN}/v1/ADSI_DEV/${appUuid}` },
        AdasiWorkspaceShellConfig: { contextLinks },
        AdasiWorkspaceShell: {
            breakoutToTop(url) { breakouts.push(url); },
            handleEmbedLinkClick(_win, url) {
                handledLinks.push(url);
                return 'in-place';
            },
            openChildFrame(_win, url) {
                drilled.push(url);
                return true;
            },
            openUrl() {},
        },
    };
    const embedWin = {
        top: parentWin,
        parent: parentWin,
        document: { documentElement: { dataset: { workspaceEmbed: 'true' } } },
        location: {
            origin: ORIGIN,
            href: `${ORIGIN}/v1/ADSI_DEV/finance/local-procurement?_embed=1`,
            assign(url) { assigned.push(url); },
        },
        AdasiPortal: { pathPrefix: 'v1/ADSI_DEV', httpPrefix: '/v1/ADSI_DEV' },
    };
    embedWin.self = embedWin;

    const sessionCtxUrl = projectPortalLink(`${ORIGIN}/v1/ADSI_DEV/finance/local-procurement/create`, ORIGIN, contextLinks);
    const downloadCtxUrl = projectPortalLink(`${ORIGIN}/v1/ADSI_DEV/attachments/AbCdEfGhIjKlMnOpQrStUvWx?download=1`, ORIGIN, contextLinks);
    const securityCtxUrl = projectPortalLink(`${ORIGIN}/v1/ADSI_DEV/profile/security`, ORIGIN, contextLinks);
    const unresolvableSessionCtx = encodeScv2Payload('Other Role', 'admusr0000m000', '');
    const unresolvableCtxUrl = `${ORIGIN}/v1/ADSI_DEV/${appUuid}?favoriteContext=${encodeURIComponent(unresolvableSessionCtx)}&LogicalId=lid%3A%2F%2Fadasi.portal.admin`;

    assert.deepEqual(resolveEmbedSafeNavigation(sessionCtxUrl, embedWin), {
        mode: 'assign',
        url: `${ORIGIN}/v1/ADSI_DEV/finance/local-procurement/create?_embed=1`,
        binary: false,
    });
    assert.deepEqual(resolveEmbedSafeNavigation(downloadCtxUrl, embedWin), {
        mode: 'assign',
        url: `${ORIGIN}/v1/ADSI_DEV/attachments/AbCdEfGhIjKlMnOpQrStUvWx?download=1`,
        binary: true,
    });
    assert.deepEqual(resolveEmbedSafeNavigation(securityCtxUrl, embedWin), {
        mode: 'breakout',
        url: `${ORIGIN}/v1/ADSI_DEV/profile/security`,
        binary: false,
    });
    const unresolvablePlan = resolveEmbedSafeNavigation(unresolvableCtxUrl, embedWin);
    assert.equal(unresolvablePlan.mode, 'breakout');
    assert.ok(!unresolvablePlan.url.includes('_embed=1'), 'unresolvable portal.page must never receive _embed=1');

    const navResult = await navigateInWorkspaceOrTop(sessionCtxUrl, { win: embedWin });
    assert.equal(navResult.url, `${ORIGIN}/v1/ADSI_DEV/finance/local-procurement/create?_embed=1`);
    assert.equal(assigned[0], `${ORIGIN}/v1/ADSI_DEV/finance/local-procurement/create?_embed=1`);
    assert.deepEqual(handledLinks, [`${ORIGIN}/v1/ADSI_DEV/finance/local-procurement/create`]);

    await navigateInWorkspaceOrTop(downloadCtxUrl, { win: embedWin });
    assert.equal(assigned[1], `${ORIGIN}/v1/ADSI_DEV/attachments/AbCdEfGhIjKlMnOpQrStUvWx?download=1`);

    await navigateInWorkspaceOrTop(unresolvableCtxUrl, { win: embedWin });
    assert.equal(breakouts[0], unresolvableCtxUrl);

    await navigateDrillInWorkspaceOrTop(sessionCtxUrl, { win: embedWin });
    assert.deepEqual(drilled, [`${ORIGIN}/v1/ADSI_DEV/finance/local-procurement/create`]);
});

test('embed bridge blocks unresolvable portal.page clicks, resolves form redirects, targets portal.page forms _top, and avoids portal.page history _embed=1', async () => {
    const { bootWorkspaceEmbedBridge } = await import('../../resources/js/workspace-embed-bridge.js');
    const previous = {
        window: globalThis.window,
        document: globalThis.document,
        HTMLFormElement: globalThis.HTMLFormElement,
    };

    const appUuid = '934f47ee-06a4-4f2d-a619-e7cf35e9d91b';
    const contextLinks = {
        enabled: true,
        linkProjection: true,
        appUuid,
        basePath: '',
        pathPrefix: '/v1/ADSI_DEV',
        sessionMap: [{
            action: 'finlpro100m000',
            route: 'finance.local-procurement.create',
            logicalId: 'lid://adasi.portal.finance',
            pathTemplate: '/v1/ADSI_DEV/finance/local-procurement/create',
            params: [],
            queryAllowlist: [],
            hashedKeys: [],
            description: 'Create Local PO',
        }],
        resourceMap: [{
            action: 'resprfsec0r000',
            route: 'profile.security',
            logicalId: 'lid://adasi.portal.shared',
            pathTemplate: '/v1/ADSI_DEV/profile/security',
            params: [],
            queryAllowlist: [],
            hashedKeys: [],
            description: 'Security Settings',
        }],
    };

    const makeAnchor = (href) => {
        const attrs = new Map([['href', href]]);
        const anchor = {
            nodeType: 1,
            tagName: 'A',
            dataset: {},
            textContent: 'Link',
            get href() { return attrs.get('href') || ''; },
            set href(val) { attrs.set('href', String(val)); },
            getAttribute: (name) => attrs.get(name) ?? null,
            setAttribute: (name, val) => attrs.set(name, String(val)),
            hasAttribute: (name) => attrs.has(name),
            closest: (sel) => (sel === 'a[href]' ? anchor : null),
            matches: (sel) => sel === 'a[href]',
            querySelector: () => null,
        };
        return anchor;
    };

    class FakeForm {
        constructor(action) {
            this.attrs = new Map([['method', 'get'], ['action', action]]);
            this.appended = [];
            this.target = '';
        }
        hasAttribute(name) { return this.attrs.has(name); }
        getAttribute(name) { return this.attrs.get(name) ?? null; }
        querySelector() { return null; }
        appendChild(node) { this.appended.push(node); }
    }

    const assignedUrls = [];
    const breakoutUrls = [];
    const replacedHistoryUrls = [];

    const parentWin = new EventTarget();
    Object.assign(parentWin, {
        location: { origin: ORIGIN, href: `${ORIGIN}/v1/ADSI_DEV/${appUuid}` },
        AdasiWorkspaceShellConfig: { contextLinks },
        AdasiWorkspaceShell: {
            syncPreferencesFromEmbed() {},
            notifyEmbedBooted() {},
            notifyEmbedReady() {},
            notifyDirty() {},
            notifyMutation() {},
            notifyEmbedNavigated() {},
            handleEmbedLinkClick() { return 'in-place'; },
            breakoutToTop(url) { breakoutUrls.push(url); },
            openSmartPanel() {},
        },
    });

    const childWin = new EventTarget();
    const childDoc = Object.assign(new EventTarget(), {
        title: 'Local PO',
        documentElement: { dataset: { workspaceEmbed: 'true' } },
        querySelectorAll: () => [],
        createElement: (tag) => ({ tagName: tag.toUpperCase(), name: '', type: '', value: '' }),
    });
    Object.assign(childWin, {
        top: parentWin,
        parent: parentWin,
        document: childDoc,
        location: {
            origin: ORIGIN,
            href: `${ORIGIN}/v1/ADSI_DEV/finance/local-procurement?_embed=1`,
            assign(url) { assignedUrls.push(url); },
        },
        history: {
            pushState(_s, _u, url) { replacedHistoryUrls.push(url); },
            replaceState(_s, _u, url) { replacedHistoryUrls.push(url); },
        },
        AdasiPortal: { pathPrefix: 'v1/ADSI_DEV', httpPrefix: '/v1/ADSI_DEV' },
    });
    childWin.self = childWin;
    globalThis.window = childWin;
    globalThis.document = childDoc;
    globalThis.HTMLFormElement = FakeForm;

    try {
        bootWorkspaceEmbedBridge();

        const unresolvableSessionCtx = encodeScv2Payload('Admin Users', 'admusr0000m000', '');
        const unresolvableUrl = `${ORIGIN}/v1/ADSI_DEV/${appUuid}?favoriteContext=${encodeURIComponent(unresolvableSessionCtx)}&LogicalId=lid%3A%2F%2Fadasi.portal.admin`;
        const sessionCtxUrl = projectPortalLink(`${ORIGIN}/v1/ADSI_DEV/finance/local-procurement/create`, ORIGIN, contextLinks);
        const securityCtxUrl = projectPortalLink(`${ORIGIN}/v1/ADSI_DEV/profile/security`, ORIGIN, contextLinks);

        // 1. Unresolvable portal.page click breaks out to top and never appends _embed=1
        const badAnchor = makeAnchor(unresolvableUrl);
        const badClick = new Event('click', { cancelable: true });
        Object.defineProperty(badClick, 'target', { value: badAnchor });
        Object.defineProperty(badClick, 'button', { value: 0 });
        childDoc.dispatchEvent(badClick);
        assert.equal(badClick.defaultPrevented, true);
        assert.equal(breakoutUrls[0], unresolvableUrl);
        assert.equal(assignedUrls.length, 0);

        // 2. adasi:form-success resolves projected session URL to internalUrl?_embed=1
        const formSuccessSession = new CustomEvent('adasi:form-success', { cancelable: true, detail: { redirect: sessionCtxUrl } });
        childDoc.dispatchEvent(formSuccessSession);
        assert.equal(formSuccessSession.defaultPrevented, true);
        assert.equal(assignedUrls[0], `${ORIGIN}/v1/ADSI_DEV/finance/local-procurement/create?_embed=1`);

        // 3. adasi:form-success breaks out for projected security resource and unresolvable portal.page
        const formSuccessSecurity = new CustomEvent('adasi:form-success', { cancelable: true, detail: { redirect: securityCtxUrl } });
        childDoc.dispatchEvent(formSuccessSecurity);
        assert.equal(formSuccessSecurity.defaultPrevented, true);
        assert.equal(breakoutUrls[1], `${ORIGIN}/v1/ADSI_DEV/profile/security`);

        const formSuccessBad = new CustomEvent('adasi:form-success', { cancelable: true, detail: { redirect: unresolvableUrl } });
        childDoc.dispatchEvent(formSuccessBad);
        assert.equal(formSuccessBad.defaultPrevented, true);
        assert.equal(breakoutUrls[2], unresolvableUrl);

        // 4. GET form targeting portal.page switches to _top instead of injecting hidden _embed=1
        const portalForm = new FakeForm(unresolvableUrl);
        const submitEv = new Event('submit', { cancelable: true });
        Object.defineProperty(submitEv, 'target', { value: portalForm });
        childDoc.dispatchEvent(submitEv);
        assert.equal(portalForm.target, '_top');
        assert.equal(portalForm.appended.length, 0);

        // 5. history.replaceState resolves projected session URL before appending _embed=1 and leaves unresolvable portal.page untouched
        childWin.history.replaceState({}, '', sessionCtxUrl);
        assert.equal(replacedHistoryUrls[0], `${ORIGIN}/v1/ADSI_DEV/finance/local-procurement/create?_embed=1`);

        childWin.history.replaceState({}, '', unresolvableUrl);
        assert.equal(replacedHistoryUrls[1], unresolvableUrl);
        assert.ok(!String(replacedHistoryUrls[1]).includes('_embed=1'));
    } finally {
        if (previous.window === undefined) delete globalThis.window; else globalThis.window = previous.window;
        if (previous.document === undefined) delete globalThis.document; else globalThis.document = previous.document;
        if (previous.HTMLFormElement === undefined) delete globalThis.HTMLFormElement; else globalThis.HTMLFormElement = previous.HTMLFormElement;
    }
});
