import test from 'node:test';
import assert from 'node:assert/strict';
import { projectPortalLink } from '../../resources/js/portal-context-url.js';
import { activePortalContextLinks, toInternalPortalUrl } from '../../resources/js/portal-link-resolver.js';
import { isFullPageNavigation, isPdfDownloadLink } from '../../resources/js/adasi-loader.js';

const origin = 'http://localhost:8000';
const appUuid = '934f47ee-06a4-4f2d-a619-e7cf35e9d91b';
const contextLinks = {
    enabled: true,
    linkProjection: true,
    appUuid,
    basePath: '',
    pathPrefix: '/v1/ADSI_DEV',
    sessionMap: [{
        action: 'purqtn0000m000',
        route: 'purchasing.quotations.index',
        logicalId: 'lid://adasi.portal.purchasing',
        pathTemplate: '/v1/ADSI_DEV/purchasing/quotations',
        params: [],
        queryAllowlist: ['page', 'status'],
        hashedKeys: [],
        description: 'Quotations',
    }],
    resourceMap: [
        {
            action: 'respoexpd0r000',
            route: 'purchasing.export.purchase-orders.detail',
            logicalId: 'lid://adasi.portal.purchasing',
            pathTemplate: '/v1/ADSI_DEV/purchasing/export/purchase-orders/{purchaseOrder}',
            params: ['purchaseOrder'],
            queryAllowlist: [],
            hashedKeys: ['purchaseOrder'],
            description: 'Purchase Order Detail Export',
        },
        {
            action: 'resfinrcp0r000',
            route: 'finance.invoices.receipt.print',
            logicalId: 'lid://adasi.portal.finance',
            pathTemplate: '/v1/ADSI_DEV/finance/invoices/{invoice}/receipt/print',
            params: ['invoice'],
            queryAllowlist: [],
            hashedKeys: ['invoice'],
            description: 'Invoice Receipt',
        },
    ],
};
const hash = 'p24lNrbD9MOoGAEqx8PY4YJKP5VnjvkmQ7w106Zz';
const shellWindow = (links = contextLinks) => ({ location: { origin, href: `${origin}/v1/ADSI_DEV/purchasing/quotations` }, AdasiWorkspaceShellConfig: { contextLinks: links } });

test('toInternalPortalUrl restores the internal URL of projected page and resource links, query included', () => {
    const win = shellWindow();
    const listUrl = `${origin}/v1/ADSI_DEV/purchasing/quotations?page=2&status=submitted`;
    const projectedList = projectPortalLink(listUrl, origin, contextLinks);
    assert.match(projectedList, /favoriteContext=/);
    assert.equal(toInternalPortalUrl(projectedList, win), listUrl, 'pagination fetches the list, not the GET-only portal page');

    const exportUrl = `${origin}/v1/ADSI_DEV/purchasing/export/purchase-orders/${hash}`;
    const projectedExport = projectPortalLink(exportUrl, origin, contextLinks);
    assert.match(projectedExport, /favoriteContext=/);
    assert.equal(toInternalPortalUrl(projectedExport, win), exportUrl, 'async export POSTs to the export route');
});

test('toInternalPortalUrl reads the shell config from a same-origin parent and passes everything else through', () => {
    const projected = projectPortalLink(`${origin}/v1/ADSI_DEV/purchasing/quotations?page=3`, origin, contextLinks);
    const parent = shellWindow();
    const embed = { location: { origin }, parent };
    assert.equal(activePortalContextLinks(embed), contextLinks);
    assert.equal(toInternalPortalUrl(projected, embed), `${origin}/v1/ADSI_DEV/purchasing/quotations?page=3`);

    assert.equal(toInternalPortalUrl('/purchasing/quotations?page=2', shellWindow()), '/purchasing/quotations?page=2');
    assert.equal(toInternalPortalUrl(projected, { location: { origin } }), projected, 'no shell config: unchanged');
    assert.equal(toInternalPortalUrl(projected, shellWindow({ ...contextLinks, enabled: false })), projected);
    const tampered = projected.replace(/favoriteContext=[^&]+/, 'favoriteContext=bogus');
    assert.equal(toInternalPortalUrl(tampered, shellWindow()), tampered, 'unresolvable links are never rewritten');
    assert.equal(toInternalPortalUrl(null, shellWindow()), null);
});

test('the page loader recognises projected receipt downloads as PDF downloads, not page navigations', () => {
    const win = shellWindow();
    const receipt = projectPortalLink(`${origin}/v1/ADSI_DEV/finance/invoices/${hash}/receipt/print`, origin, contextLinks);
    assert.match(receipt, /favoriteContext=/);
    const link = {
        href: receipt,
        target: '',
        hasAttribute: () => false,
        getAttribute: () => null,
    };

    assert.equal(isPdfDownloadLink(link, win), true);
    assert.equal(isFullPageNavigation(link, win), false, 'a full-page loader would never clear for a download');
});

test('resolvePortalLinkTarget resolves both favoriteContext URLs and page_registry uuidMap URLs preserving query and hash', async () => {
    const resolver = await import('../../resources/js/portal-link-resolver.js');
    assert.equal(typeof resolver.resolvePortalLinkTarget, 'function', 'resolvePortalLinkTarget must be exported');

    const pageUuid = '702cefd7-1ab5-4038-a3e3-39e604009343';
    const uuidMap = {
        [`/v1/ADSI_DEV/${pageUuid}`]: {
            key: 'requisitions',
            url: `${origin}/v1/ADSI_DEV/purchasing/requisitions`,
        },
    };
    const win = {
        location: { origin, href: `${origin}/v1/ADSI_DEV/purchasing/dashboard` },
        AdasiWorkspaceShellConfig: { contextLinks, uuidMap },
    };

    const sessionCtxUrl = projectPortalLink(`${origin}/v1/ADSI_DEV/purchasing/quotations?page=4&status=draft`, origin, contextLinks);
    assert.deepEqual(resolver.resolvePortalLinkTarget(sessionCtxUrl, win), {
        internalUrl: `${origin}/v1/ADSI_DEV/purchasing/quotations?page=4&status=draft`,
        kind: 'session',
        resolved: true,
    });

    const resourceCtxUrl = projectPortalLink(`${origin}/v1/ADSI_DEV/finance/invoices/${hash}/receipt/print`, origin, contextLinks);
    assert.deepEqual(resolver.resolvePortalLinkTarget(resourceCtxUrl, win), {
        internalUrl: `${origin}/v1/ADSI_DEV/finance/invoices/${hash}/receipt/print`,
        kind: 'resource',
        resolved: true,
    });

    const uuidUrl = `${origin}/v1/ADSI_DEV/${pageUuid}?status=open&_embed=1#rows`;
    assert.deepEqual(resolver.resolvePortalLinkTarget(uuidUrl, win), {
        internalUrl: `${origin}/v1/ADSI_DEV/purchasing/requisitions?status=open#rows`,
        kind: 'session',
        resolved: true,
    });

    const embedWin = { location: { origin }, parent: win };
    assert.deepEqual(resolver.resolvePortalLinkTarget(`/v1/ADSI_DEV/${pageUuid}?page=2`, embedWin), {
        internalUrl: `${origin}/v1/ADSI_DEV/purchasing/requisitions?page=2`,
        kind: 'session',
        resolved: true,
    });

    const unknownUuidUrl = `${origin}/v1/ADSI_DEV/934f47ee-06a4-4f2d-a619-e7cf35e9d91b?favoriteContext=bogus`;
    assert.deepEqual(resolver.resolvePortalLinkTarget(unknownUuidUrl, win), {
        internalUrl: unknownUuidUrl,
        kind: null,
        resolved: false,
    });
    assert.equal(resolver.toInternalPortalUrl(uuidUrl, win), `${origin}/v1/ADSI_DEV/purchasing/requisitions?status=open#rows`);
});
