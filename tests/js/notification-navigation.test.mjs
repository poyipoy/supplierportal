import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { navigateInWorkspaceOrTop } from '../../resources/js/workspace-navigation.js';
import { readCssWithImports } from './helpers/read-css.mjs';

const read = (path) => (path.endsWith('.css')
    ? readCssWithImports(new URL(`../../${path}`, import.meta.url))
    : readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8'));

function createFakeWindow({ href = 'https://portal.adasi.test/purchasing/dashboard', shell = null } = {}) {
    const parsed = new URL(href);
    const assigned = [];
    const opened = [];

    const win = {
        location: {
            href: parsed.href,
            origin: parsed.origin,
            assign(nextUrl) {
                assigned.push(nextUrl);
                this.href = nextUrl;
            },
        },
        AdasiWorkspaceShell: shell === true
            ? {
                openUrl(nextUrl) {
                    opened.push(nextUrl);
                },
            }
            : shell,
    };

    return { win, assigned, opened };
}

test('navigateInWorkspaceOrTop opens same-origin notification targets inside WorkspaceShell without refreshing top window', async () => {
    const { win, assigned, opened } = createFakeWindow({ shell: true });

    const relativeResult = await navigateInWorkspaceOrTop('/purchasing/purchase-orders/abc123?tab=docs#timeline', { win });
    assert.deepEqual(relativeResult, {
        navigated: true,
        inShell: true,
        url: 'https://portal.adasi.test/purchasing/purchase-orders/abc123?tab=docs#timeline',
    });
    assert.deepEqual(opened, ['https://portal.adasi.test/purchasing/purchase-orders/abc123?tab=docs#timeline']);
    assert.deepEqual(assigned, []);

    const absoluteResult = await navigateInWorkspaceOrTop('https://portal.adasi.test/supplier/shipments/xyz789', { win });
    assert.deepEqual(absoluteResult, {
        navigated: true,
        inShell: true,
        url: 'https://portal.adasi.test/supplier/shipments/xyz789',
    });
    assert.deepEqual(opened, [
        'https://portal.adasi.test/purchasing/purchase-orders/abc123?tab=docs#timeline',
        'https://portal.adasi.test/supplier/shipments/xyz789',
    ]);
    assert.deepEqual(assigned, []);
});

test('navigateInWorkspaceOrTop awaits ensureShell when WorkspaceShell is still booting', async () => {
    const { win, assigned } = createFakeWindow({ shell: null });
    const opened = [];

    const result = await navigateInWorkspaceOrTop('/finance/invoices/invHash', {
        win,
        ensureShell: async () => ({
            openUrl(nextUrl) {
                opened.push(nextUrl);
            },
        }),
    });

    assert.deepEqual(result, {
        navigated: true,
        inShell: true,
        url: 'https://portal.adasi.test/finance/invoices/invHash',
    });
    assert.deepEqual(opened, ['https://portal.adasi.test/finance/invoices/invHash']);
    assert.deepEqual(assigned, []);
});

test('navigateInWorkspaceOrTop falls back to top-level navigation when WorkspaceShell is unavailable', async () => {
    const { win, assigned, opened } = createFakeWindow({ shell: null });

    const result = await navigateInWorkspaceOrTop('/purchasing/quotations/qHash', {
        win,
        ensureShell: async () => null,
    });

    assert.deepEqual(result, {
        navigated: true,
        inShell: false,
        url: 'https://portal.adasi.test/purchasing/quotations/qHash',
    });
    assert.deepEqual(opened, []);
    assert.deepEqual(assigned, ['https://portal.adasi.test/purchasing/quotations/qHash']);
});

test('navigateInWorkspaceOrTop never routes cross-origin or unsafe URLs into WorkspaceShell', async () => {
    const { win, assigned, opened } = createFakeWindow({ shell: true });

    const jsResult = await navigateInWorkspaceOrTop('javascript:alert(1)', { win });
    assert.deepEqual(jsResult, { navigated: false, inShell: false, url: null });
    assert.deepEqual(opened, []);
    assert.deepEqual(assigned, []);

    const emptyResult = await navigateInWorkspaceOrTop('', { win });
    assert.deepEqual(emptyResult, { navigated: false, inShell: false, url: null });

    const crossOriginResult = await navigateInWorkspaceOrTop('https://external.example.com/notice', { win });
    assert.deepEqual(crossOriginResult, {
        navigated: true,
        inShell: false,
        url: 'https://external.example.com/notice',
    });
    assert.deepEqual(opened, []);
    assert.deepEqual(assigned, ['https://external.example.com/notice']);
});

test('realtime toast and navbar notification handlers route through WorkspaceShell instead of refreshing the browser', () => {
    const appLayout = read('resources/views/layouts/app.blade.php');
    const readState = read('resources/js/notification-center/read-state.js');
    const appJs = read('resources/js/app.js');

    assert.doesNotMatch(appLayout, /window\.location\.href\s*=\s*data\.redirect/);
    assert.match(appLayout, /markReadAndRedirect\s*\(\s*readUrl,\s*notification\.id\s*\)/);
    assert.match(appLayout, /window\.AdasiNavigateUrl/);
    assert.match(appLayout, /window\.syncNotificationReadState/);

    assert.doesNotMatch(readState, /window\.location\.href\s*=\s*data\.redirect/);
    assert.match(readState, /openNotificationTarget\(data\.redirect\)/);
    assert.match(readState, /syncNotificationReadState\(data,\s*item\.dataset\.notificationId/);
    assert.match(readState, /closeNotificationDropdown\(item\)/);
    assert.match(readState, /if\s*\(!inWorkspaceShell\)\s*\{[\s\S]*window\.location\.reload\(\);/);

    assert.match(appJs, /window\.AdasiNavigateUrl\s*=\s*\(url\)\s*=>\s*navigateInWorkspaceOrTop/);
    assert.match(appJs, /ensureWorkspaceShell/);
});

test('navigateInWorkspaceOrTop delegates to parent WorkspaceShell or preserves _embed=1 when called inside an embed iframe', async () => {
    const opened = [];
    const assigned = [];
    const parentWin = {
        location: { origin: 'http://adasi_portal_supplier.test', href: 'http://adasi_portal_supplier.test/v1/ADSI_DEV/employee/claims' },
        AdasiWorkspaceShell: {
            openUrl(url) { opened.push(url); },
        },
    };
    const embedWin = {
        top: parentWin,
        parent: parentWin,
        document: { documentElement: { dataset: { workspaceEmbed: 'true' } } },
        location: {
            origin: 'http://adasi_portal_supplier.test',
            href: 'http://adasi_portal_supplier.test/v1/ADSI_DEV/employee/claims/0vl4MN9q/settlement?_embed=1',
            assign(url) { assigned.push(url); },
        },
        AdasiPortal: { pathPrefix: 'v1/ADSI_DEV', httpPrefix: '/v1/ADSI_DEV' },
    };
    embedWin.self = embedWin;

    const viaParent = await navigateInWorkspaceOrTop('/v1/ADSI_DEV/employee/claims/0vl4MN9q', { win: embedWin });
    assert.deepEqual(viaParent, {
        navigated: true,
        inShell: true,
        url: 'http://adasi_portal_supplier.test/v1/ADSI_DEV/employee/claims/0vl4MN9q',
    });
    assert.deepEqual(opened, ['http://adasi_portal_supplier.test/v1/ADSI_DEV/employee/claims/0vl4MN9q']);
    assert.deepEqual(assigned, []);

    parentWin.AdasiWorkspaceShell = null;
    const fallbackEmbed = await navigateInWorkspaceOrTop('/v1/ADSI_DEV/employee/claims/0vl4MN9q', { win: embedWin });
    assert.deepEqual(fallbackEmbed, {
        navigated: true,
        inShell: false,
        url: 'http://adasi_portal_supplier.test/v1/ADSI_DEV/employee/claims/0vl4MN9q?_embed=1',
    });
    assert.deepEqual(assigned, ['http://adasi_portal_supplier.test/v1/ADSI_DEV/employee/claims/0vl4MN9q?_embed=1']);
});

test('notification popover panel eliminates colored left stripes, widens to 800px, and honors WCAG 2.2 AA and dark tonal elevation', () => {
    const css = read('resources/css/app.css');
    const navbar = read('resources/views/partials/navbar.blade.php');
    const notificationCenter = read('resources/js/notification-center.js');
    const notificationPanel = read('resources/js/notification-center/panel.js');
    const notificationBadges = read('resources/js/notification-center/badges.js');
    const panel = read('resources/views/partials/notification-panel.blade.php');
    const appLayout = read('resources/views/layouts/app.blade.php');

    // No colored left stripes on tabs or unread items.
    assert.doesNotMatch(css, /\.notification-menu\s+\.notification-tab\[aria-selected="true"\]::before/);
    assert.doesNotMatch(css, /border-inline-start:\s*3px solid/);
    assert.doesNotMatch(css, /box-shadow:\s*inset 3px 0 0/);
    assert.match(css, /\.notification-menu\s+:is\(\.nav-link,\s*\.notification-tab\)\[aria-selected="true"\]\s*\{[^}]*background:\s*var\(--md-primary-container\);[^}]*border-color:\s*var\(--md-primary\);[^}]*color:\s*var\(--md-on-primary-container\);[^}]*font-weight:\s*600;/s);

    // 800px panel width, 216px sidebar, specificity override over [data-ui-dropdown-menu][popover], and <= 840px viewport clamp.
    assert.match(css, /\.notification-dropdown\s*\{[^}]*width:\s*min\(800px,\s*calc\(100vw - 2rem\)\);[^}]*border:\s*1px solid var\(--md-outline\);[^}]*background:\s*var\(--ui-menu-bg\);/s);
    assert.match(css, /\.notification-panel,\s*\.notification-skeleton\s*\{[^}]*grid-template-columns:\s*216px minmax\(0,\s*1fr\);/s);
    assert.match(css, /\.notification-dropdown\[data-ui-dropdown-menu\]\[popover\]\s*\{[^}]*padding:\s*0;[^}]*width:\s*min\(800px,\s*calc\(100vw - 2rem\)\);[^}]*max-width:\s*calc\(100vw - 1rem\);/s);
    assert.match(css, /@media\s*\(max-width:\s*840px\)\s*\{\s*\.notification-dropdown\[data-ui-dropdown-menu\]\[popover\]:popover-open\s*\{[^}]*position-area:\s*none;[^}]*inset-inline:\s*0\.5rem;/s);

    // Mobile horizontal scrollable category strip keeps labels visible without visually hiding them.
    const narrowBlockMatch = css.match(/@container notif-panel \(max-width:\s*30rem\)\s*\{([\s\S]*?)\n\}/);
    assert.ok(narrowBlockMatch, 'narrow container query block exists');
    assert.match(narrowBlockMatch[1], /flex-direction:\s*row;/);
    assert.match(narrowBlockMatch[1], /overflow-x:\s*auto;/);
    assert.doesNotMatch(narrowBlockMatch[1], /clip-path:\s*inset\(50%\)/);

    // Dark elevation, coarse pointer 44px touch targets, reduced motion, and forced-colors support.
    assert.match(css, /:root\[data-theme="dark"\]\s+\.notification-item:hover[\s\S]*?background:\s*var\(--md-surface-container-high\);/);
    assert.match(css, /@media\s*\(pointer:\s*coarse\)\s*\{[\s\S]*?\.notification-icon-action,\s*\.notification-item__mark\s*\{\s*block-size:\s*44px;\s*inline-size:\s*44px;/);
    assert.match(css, /@media\s*\(prefers-reduced-motion:\s*reduce\)\s*\{[\s\S]*?\.notification-menu\s+:is\(\.nav-link,\s*\.notification-tab\)[\s\S]*?transition:\s*none;/);
    assert.match(css, /@media\s*\(forced-colors:\s*active\)\s*\{[\s\S]*?\.notification-menu\s+\.notification-tab\[aria-selected="true"\]\s*\{[\s\S]*?forced-color-adjust:\s*none;/);

    // Semantics, tooltips, skeletons, retry, and polling/realtime parity in Blade.
    assert.match(navbar, /aria-haspopup="dialog"/);
    assert.match(navbar, /id="topbarNotificationPopover"[^>]*role="dialog"/);
    assert.doesNotMatch(navbar, /id="topbarNotificationPopover"[^>]*\btw:(?:shadow-ui-1|border-outline-variant)\b/);
    assert.match(navbar, /data-notification-skeleton-template/);
    assert.match(navbar, /data-notification-error-template/);
    assert.match(navbar, /data-notification-retry/);
    assert.match(notificationCenter, /window\.syncNotificationPollingState\s*=\s*syncNotificationPollingState;/);
    assert.match(notificationBadges, /function syncNotificationHeader\(/);
    assert.match(notificationPanel, /function syncNotificationTablistOrientation\(/);

    assert.match(panel, /for="notificationUnreadFilter"/);
    assert.match(panel, /id="notificationUnreadFilter"/);
    assert.match(panel, /data-notification-close/);
    assert.match(panel, /data-notification-active-title/);
    assert.match(panel, /\$formatter->timestamp\(/);
    assert.match(panel, /data-ui-tooltip="/);
    assert.doesNotMatch(panel, /class="notification-(?:icon-action|item__mark)[^"]*"[^>]*\btitle="/);

    assert.match(appLayout, /window\.syncNotificationPollingState\s*\(\s*data\s*\)/);
    assert.match(appLayout, /createNotificationItem\(\s*notification,\s*category,\s*readUrl,\s*paneCategory === 'all'\s*\)/);
    assert.match(appLayout, /mark\.dataset\.uiTooltip\s*=\s*markLabel/);

    // Verify computed WCAG 2.2 AA contrast across all 10 themes (5 accents x light/dark).
    const selectorBlock = (selector) => {
        const start = css.indexOf(`${selector} {`);
        assert.notEqual(start, -1, `Missing selector ${selector}`);
        return css.slice(start, css.indexOf('}', start) + 1);
    };
    const rawDecl = (block, name) => block.match(new RegExp(`${name.replace(/[-]/g, '\\-')}:\\s*([^;]+);`))?.[1]?.trim() ?? null;
    const resolver = (mode, accent) => {
        const layers = [selectorBlock(':root')];
        if (mode === 'dark') layers.push(selectorBlock(':root[data-theme="dark"]'));
        if (accent !== 'brand') layers.push(selectorBlock(`:root[data-accent="${accent}"]`));
        if (mode === 'dark' && accent !== 'brand') layers.push(selectorBlock(`:root[data-theme="dark"][data-accent="${accent}"]`));
        const lookup = (name) => {
            let raw = null;
            for (const layer of layers) {
                const candidate = rawDecl(layer, name);
                if (candidate !== null) raw = candidate;
            }
            if (/^#[0-9a-fA-F]{6}$/.test(raw)) return raw;
            const match = raw?.match(/^var\((--[a-z0-9-]+)\)$/i);
            return match ? lookup(match[1]) : raw;
        };
        return lookup;
    };
    const hexToRgb = (hex) => [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16));
    const mix = (fg, bg, weight) => {
        const a = hexToRgb(fg);
        const b = hexToRgb(bg);
        return `#${a.map((c, i) => Math.round(c * weight + b[i] * (1 - weight)).toString(16).padStart(2, '0')).join('')}`;
    };
    const lum = (hex) => hexToRgb(hex)
        .map((c) => c / 255)
        .map((c) => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4))
        .reduce((sum, c, i) => sum + c * [0.2126, 0.7152, 0.0722][i], 0);
    const ratio = (a, b) => (Math.max(lum(a), lum(b)) + 0.05) / (Math.min(lum(a), lum(b)) + 0.05);

    for (const mode of ['light', 'dark']) {
        for (const accent of ['brand', 'slate', 'indigo', 'teal', 'violet']) {
            const t = resolver(mode, accent);
            const menuBg = t('--ui-menu-bg');
            const sidebarBg = t('--md-surface-container-low');
            const hoverBg = mode === 'dark' ? t('--md-surface-container-high') : t('--md-surface-container-low');
            const unreadBg = mix(t('--md-primary'), menuBg, mode === 'dark' ? 0.10 : 0.05);
            const unreadHoverBg = mix(t('--md-primary'), menuBg, mode === 'dark' ? 0.16 : 0.09);

            assert.ok(ratio(t('--md-on-primary-container'), t('--md-primary-container')) >= 4.5, `${mode}/${accent} active tab text`);
            assert.ok(ratio(t('--md-primary'), sidebarBg) >= 3.0, `${mode}/${accent} active tab perimeter border`);
            assert.ok(ratio(t('--md-on-surface'), unreadBg) >= 4.5, `${mode}/${accent} unread title`);
            assert.ok(ratio(t('--md-on-surface-variant'), unreadBg) >= 4.5, `${mode}/${accent} unread meta`);
            assert.ok(ratio(t('--md-primary'), unreadBg) >= 3.0, `${mode}/${accent} unread icon/dot`);
            assert.ok(ratio(t('--md-on-surface-variant'), unreadHoverBg) >= 4.5, `${mode}/${accent} unread hover meta`);
            assert.ok(ratio(t('--md-on-surface-variant'), hoverBg) >= 4.5, `${mode}/${accent} read hover meta`);
        }
    }
});
