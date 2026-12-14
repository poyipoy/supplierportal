import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import {
    navigateDrillInWorkspaceOrTop,
    navigateInWorkspaceOrTop,
} from '../../resources/js/workspace-navigation.js';
import {
    classifyInternalNavigation,
    WorkspaceSessionStore,
} from '../../resources/js/workspace-shell-core.js';

const ORIGIN = 'http://adasi_portal_supplier.test';
const CATALOG = [
    { key: 'drp-supplier', label: 'DRP Supplier', href: `${ORIGIN}/finance/drp/supplier` },
    { key: 'invoices', label: 'Invoices', href: `${ORIGIN}/finance/invoices` },
];

test('openChildFrame keeps drill-downs in one workspace group and replaces clean trailing children at the same depth', () => {
    const store = new WorkspaceSessionStore({
        origin: ORIGIN,
        catalog: CATALOG,
        maxSessions: 8,
    });

    const parentOpen = store.openWorkspace({
        moduleKey: 'drp-supplier',
        label: 'DRP Batch 001',
        url: `${ORIGIN}/finance/drp/abc111`,
    });
    const groupId = parentOpen.group.groupId;
    const parentId = parentOpen.frame.frameId;
    assert.equal(store.groups().length, 1);

    const childA = store.openChildFrame({
        groupId,
        sourceFrameId: parentId,
        label: 'Line 1',
        url: `${ORIGIN}/finance/drp/abc111/lines/101`,
        replaceAtChildDepth: true,
    });
    assert.equal(store.groups().length, 1);
    assert.deepEqual(store.getGroup(groupId).frames.map((f) => f.frameId), [parentId, childA.frame.frameId]);

    // Drilling to another line from parent P replaces clean child A (no tab stacking at depth 1).
    const childB = store.openChildFrame({
        groupId,
        sourceFrameId: parentId,
        label: 'Line 2',
        url: `${ORIGIN}/finance/drp/abc111/lines/102`,
        replaceAtChildDepth: true,
    });
    assert.equal(store.groups().length, 1);
    assert.deepEqual(childB.closedFrameIds, [childA.frame.frameId]);
    assert.deepEqual(store.getGroup(groupId).frames.map((f) => f.frameId), [parentId, childB.frame.frameId]);

    // Drilling deeper from B keeps B and opens depth-2 child C inside the same group.
    const childC = store.openChildFrame({
        groupId,
        sourceFrameId: childB.frame.frameId,
        label: 'Invoice 102',
        url: `${ORIGIN}/finance/invoices/inv102`,
        replaceAtChildDepth: true,
    });
    assert.deepEqual(store.getGroup(groupId).frames.map((f) => f.frameId), [parentId, childB.frame.frameId, childC.frame.frameId]);

    // Dirty trailing child C must NEVER be discarded when drilling from parent P.
    childC.frame.isDirty = true;
    const childD = store.openChildFrame({
        groupId,
        sourceFrameId: parentId,
        label: 'Line 3',
        url: `${ORIGIN}/finance/drp/abc111/lines/103`,
        replaceAtChildDepth: true,
    });
    assert.deepEqual(childD.closedFrameIds, []);
    assert.ok(store.getGroup(groupId).frames.some((f) => f.frameId === childC.frame.frameId));
    assert.ok(store.getGroup(groupId).frames.some((f) => f.frameId === childD.frame.frameId));
});

test('navigateDrillInWorkspaceOrTop calls parentShell.openChildFrame with replaceAtChildDepth inside embedded frames', async () => {
    const childCalls = [];
    const parentWin = {
        location: { origin: ORIGIN },
        AdasiWorkspaceShell: {
            openChildFrame: (frameWin, url, label, opts) => {
                childCalls.push({ frameWin, url, label, opts });
                return true;
            },
            openUrl: () => {
                throw new Error('openUrl should not be called when openChildFrame succeeds');
            },
        },
    };
    const embedWin = {
        self: null,
        top: parentWin,
        parent: parentWin,
        location: { origin: ORIGIN, href: `${ORIGIN}/finance/drp/abc111?_embed=1` },
        document: { documentElement: { dataset: { workspaceEmbed: 'true' } } },
    };
    embedWin.self = embedWin;

    const result = await navigateDrillInWorkspaceOrTop('/finance/drp/abc111/lines/101', {
        win: embedWin,
        label: 'Line 101',
        replaceAtChildDepth: true,
    });

    assert.equal(result.navigated, true);
    assert.equal(result.inShell, true);
    assert.equal(childCalls.length, 1);
    assert.equal(childCalls[0].url, `${ORIGIN}/finance/drp/abc111/lines/101`);
    assert.equal(childCalls[0].label, 'Line 101');
    assert.deepEqual(childCalls[0].opts, { replaceAtChildDepth: true });
});

test('classifyInternalNavigation keeps cross-module detail and index links inside the same workspace group', () => {
    const indexPaths = [
        '/purchasing/requisitions',
        '/purchasing/purchase-orders',
        '/finance/overpayments',
    ];

    assert.equal(
        classifyInternalNavigation({
            currentUrl: `${ORIGIN}/purchasing/requisitions/req1`,
            targetUrl: `${ORIGIN}/purchasing/purchase-orders/po1`,
            currentModuleKey: 'requisitions',
            targetModuleKey: 'purchase-orders',
            sourceRole: 'child',
            parentUrl: `${ORIGIN}/purchasing/requisitions`,
            indexPaths,
            origin: ORIGIN,
        }),
        'join-child',
    );

    assert.equal(
        classifyInternalNavigation({
            currentUrl: `${ORIGIN}/finance/drp/batch1/lines/9`,
            targetUrl: `${ORIGIN}/finance/overpayments?q=DRP-01`,
            currentModuleKey: 'drp-supplier',
            targetModuleKey: 'overpayments',
            sourceRole: 'child',
            parentUrl: `${ORIGIN}/finance/drp/supplier`,
            indexPaths,
            origin: ORIGIN,
        }),
        'join-child',
    );

    assert.equal(
        classifyInternalNavigation({
            currentUrl: `${ORIGIN}/purchasing/requisitions/req1`,
            targetUrl: `${ORIGIN}/purchasing/requisitions`,
            currentModuleKey: 'requisitions',
            targetModuleKey: 'requisitions',
            sourceRole: 'child',
            parentUrl: `${ORIGIN}/purchasing/requisitions?return_url=%2Fpurchasing%2Fdashboard`,
            indexPaths,
            origin: ORIGIN,
        }),
        'focus-parent',
    );
});

test('openChildFrame deduplicates ancestor frames that differ only by return_url while keeping distinct query tabs', () => {
    const store = new WorkspaceSessionStore({
        origin: ORIGIN,
        catalog: CATALOG,
        maxSessions: 8,
    });

    const parentOpen = store.openWorkspace({
        moduleKey: 'drp-supplier',
        label: 'PR Index',
        url: `${ORIGIN}/purchasing/requisitions`,
    });
    const groupId = parentOpen.group.groupId;
    const parentId = parentOpen.frame.frameId;

    const detailOpen = store.openChildFrame({
        groupId,
        sourceFrameId: parentId,
        label: 'Detail PR',
        url: `${ORIGIN}/purchasing/requisitions/req1?return_url=%2Fpurchasing%2Frequisitions`,
        replaceAtChildDepth: true,
    });
    const lineOpen = store.openChildFrame({
        groupId,
        sourceFrameId: detailOpen.frame.frameId,
        label: 'PR Line 1',
        url: `${ORIGIN}/purchasing/requisitions/req1/lines/10`,
        replaceAtChildDepth: true,
    });
    assert.equal(store.getGroup(groupId).frames.length, 3);

    // Navigating back to Detail PR without ?return_url focuses the existing frame instead of opening a 4th tab.
    const backToDetail = store.openChildFrame({
        groupId,
        sourceFrameId: lineOpen.frame.frameId,
        label: 'Detail PR',
        url: `${ORIGIN}/purchasing/requisitions/req1`,
        replaceAtChildDepth: true,
    });
    assert.equal(backToDetail.created, false);
    assert.equal(backToDetail.frame.frameId, detailOpen.frame.frameId);
    assert.equal(store.getGroup(groupId).frames.length, 3);

    // Different real query params (e.g. ?tab=quotations) must stay distinct and not be conflated.
    const tabOpen = store.openChildFrame({
        groupId,
        sourceFrameId: lineOpen.frame.frameId,
        label: 'Detail PR Quotations',
        url: `${ORIGIN}/purchasing/requisitions/req1?tab=quotations`,
        replaceAtChildDepth: true,
    });
    assert.equal(tabOpen.created, true);
    assert.notEqual(tabOpen.frame.frameId, detailOpen.frame.frameId);
});

test('navigateInWorkspaceOrTop joins via handleEmbedLinkClick inside iframes and falls back cleanly on top window', async () => {
    const calls = { handleEmbedLinkClick: [], openUrl: [] };
    const parentWin = {
        location: { origin: ORIGIN },
        AdasiWorkspaceShell: {
            handleEmbedLinkClick: (...args) => {
                calls.handleEmbedLinkClick.push(args);
                return 'handled';
            },
            openUrl: (url) => calls.openUrl.push(url),
        },
    };
    const embedWin = {
        self: null,
        top: parentWin,
        parent: parentWin,
        location: { origin: ORIGIN, href: `${ORIGIN}/purchasing/requisitions?_embed=1` },
        document: { documentElement: { dataset: { workspaceEmbed: 'true' } } },
    };
    embedWin.self = embedWin;

    const embedRes = await navigateInWorkspaceOrTop('/purchasing/requisitions/req1', {
        win: embedWin,
        label: 'REQ/12/2026/001',
    });
    assert.equal(embedRes.navigated, true);
    assert.equal(embedRes.inShell, true);
    assert.equal(calls.handleEmbedLinkClick.length, 1);
    assert.equal(calls.handleEmbedLinkClick[0][1], `${ORIGIN}/purchasing/requisitions/req1`);
    assert.equal(calls.handleEmbedLinkClick[0][2], 'REQ/12/2026/001');
    assert.equal(calls.openUrl.length, 0);

    // Top-level calls (or explicit newWorkspace Ctrl+Click) still use openUrl.
    const topWin = {
        self: null,
        top: null,
        location: { origin: ORIGIN, href: `${ORIGIN}/purchasing/requisitions` },
        document: { documentElement: { dataset: {} } },
        AdasiWorkspaceShell: {
            openUrl: (url) => calls.openUrl.push(url),
        },
    };
    topWin.self = topWin;
    topWin.top = topWin;

    const topRes = await navigateInWorkspaceOrTop('/purchasing/purchase-orders/po1', { win: topWin });
    assert.equal(topRes.inShell, true);
    assert.deepEqual(calls.openUrl, [`${ORIGIN}/purchasing/purchase-orders/po1`]);
});

test('navigateDrillInWorkspaceOrTop falls back to handleEmbedLinkClick rather than spawning a detached group when openChildFrame is missing', async () => {
    const calls = { handleEmbedLinkClick: [], openUrl: [] };
    const parentWin = {
        location: { origin: ORIGIN },
        AdasiWorkspaceShell: {
            handleEmbedLinkClick: (...args) => {
                calls.handleEmbedLinkClick.push(args);
                return 'handled';
            },
            openUrl: (url) => calls.openUrl.push(url),
        },
    };
    const embedWin = {
        self: null,
        top: parentWin,
        parent: parentWin,
        location: { origin: ORIGIN, href: `${ORIGIN}/purchasing/requisitions/req1?_embed=1` },
        document: { documentElement: { dataset: { workspaceEmbed: 'true' } } },
    };
    embedWin.self = embedWin;

    const result = await navigateDrillInWorkspaceOrTop('/purchasing/requisitions/req1/lines/5', {
        win: embedWin,
        label: 'PR Line 5',
    });
    assert.equal(result.navigated, true);
    assert.equal(result.inShell, true);
    assert.equal(calls.handleEmbedLinkClick.length, 1);
    assert.equal(calls.openUrl.length, 0);
});

test('workspace-shell.css styles expanded active groups as one unified white capsule with visible close button on active tab', () => {
    const css = readFileSync(new URL('../../resources/css/workspace-shell.css', import.meta.url), 'utf8');
    assert.match(css, /\.workspace-session-group\.is-expanded\.is-active\s*\{[^}]*background:\s*var\(--ui-workspace-bg\);/s);
    assert.match(css, /\.workspace-session-group\.is-expanded\.is-active\s+\.workspace-session\s*\{[^}]*background:\s*transparent;/s);
    assert.match(css, /\.workspace-session\.is-active\s*>\s*\.workspace-session__close\s*,/s);
});
