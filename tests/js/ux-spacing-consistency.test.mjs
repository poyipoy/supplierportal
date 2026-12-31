import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const ROOT = fileURLToPath(new URL('../../', import.meta.url));
const read = (relPath) => readFileSync(new URL(`../../${relPath}`, import.meta.url), 'utf8').replace(/\r\n/g, '\n');

function walkFiles(relDir, exts, excludeDirs = []) {
    const out = [];
    const stack = [path.join(ROOT, relDir)];
    while (stack.length > 0) {
        const dir = stack.pop();
        for (const entry of readdirSync(dir, { withFileTypes: true })) {
            const fullPath = path.join(dir, entry.name);
            if (entry.isDirectory()) {
                if (!excludeDirs.includes(entry.name)) {
                    stack.push(fullPath);
                }
            } else if (exts.some((ext) => entry.name.endsWith(ext))) {
                out.push(path.relative(ROOT, fullPath).replace(/\\/g, '/'));
            }
        }
    }
    return out.sort();
}

test('ui-label matches x-ui.* 6px label-to-control rhythm and bundled 600 semibold weight', () => {
    const appCss = read('resources/css/app.css');
    const block = appCss.match(/\.ui-label\s*\{([^}]+)\}/);
    assert.ok(block, 'Expected .ui-label rule in resources/css/app.css');
    assert.match(block[1], /margin-bottom:\s*0\.375rem;/, '.ui-label margin-bottom must match tw:gap-1.5 (0.375rem)');
    assert.match(block[1], /font-weight:\s*600;/, '.ui-label must use bundled Source Sans Pro 600 semibold weight');
});

test('no unbundled font-weight 500 or tw:font-medium remains in CSS, Blade, or JS sources', () => {
    const cssOffenders = [];
    for (const relPath of walkFiles('resources/css', ['.css'])) {
        if (/font-weight:\s*500\b/.test(read(relPath))) {
            cssOffenders.push(relPath);
        }
    }
    assert.deepEqual(cssOffenders, [], `Found unbundled font-weight: 500 in CSS: ${cssOffenders.join(', ')}`);

    const utilityOffenders = [];
    for (const relPath of [
        ...walkFiles('resources/views', ['.blade.php']),
        ...walkFiles('resources/js', ['.js', '.mjs']),
    ]) {
        if (/\btw:font-medium\b/.test(read(relPath))) {
            utilityOffenders.push(relPath);
        }
    }
    assert.deepEqual(utilityOffenders, [], `Found unbundled tw:font-medium in Blade/JS: ${utilityOffenders.join(', ')}`);
});

test('interactive non-label controls and wrapping check/radio labels expose cursor affordances in app.css and auth.css', () => {
    for (const cssPath of ['resources/css/app.css', 'resources/css/auth.css']) {
        const css = read(cssPath);
        assert.match(css, /select:not\(:disabled\)[\s\S]*?cursor:\s*pointer;/, `${cssPath} must set cursor: pointer on enabled <select>`);
        assert.match(css, /summary,[\s\S]*?cursor:\s*pointer;/, `${cssPath} must set cursor: pointer on <summary>`);
        assert.match(css, /label:has\(>\s*input\[type="checkbox"\]:not\(:disabled\)\)/, `${cssPath} must set cursor: pointer on labels wrapping enabled checkboxes`);
        assert.match(css, /label:has\(>\s*input\[type="radio"\]:not\(:disabled\)\)/, `${cssPath} must set cursor: pointer on labels wrapping enabled radios`);
        assert.match(css, /input:disabled,[\s\S]*?textarea:disabled,[\s\S]*?\[aria-disabled="true"\]\s*\{[\s\S]*?cursor:\s*not-allowed;/, `${cssPath} must set cursor: not-allowed on disabled inputs, textareas, and ARIA controls`);
    }
});

test('shared form field components prevent grid row stretching and enforce size="sm" height parity', () => {
    for (const relPath of [
        'resources/views/components/ui/input.blade.php',
        'resources/views/components/ui/select.blade.php',
        'resources/views/components/ui/textarea.blade.php',
        'resources/views/components/ui/date-picker.blade.php',
        'resources/views/components/ui/date-range-picker.blade.php',
        'resources/views/components/ui/time-picker.blade.php',
        'resources/views/components/ui/searchable-select.blade.php',
        'resources/views/components/ui/multi-select.blade.php',
    ]) {
        const src = read(relPath);
        assert.match(src, /tw:content-start/, `${relPath} outer grid must include tw:content-start so label-to-input gaps never stretch beside taller siblings`);
    }

    const dateRange = read('resources/views/components/ui/date-range-picker.blade.php');
    assert.match(dateRange, /<div data-calendar-enhanced hidden class="tw:grid tw:gap-1\.5">/, 'date-range-picker enhanced wrapper must keep 6px label-to-trigger gap');

    for (const relPath of [
        'resources/views/components/ui/select.blade.php',
        'resources/views/components/ui/time-picker.blade.php',
        'resources/views/components/ui/date-picker.blade.php',
    ]) {
        const src = read(relPath);
        assert.doesNotMatch(src, /calc\(1\.5em\+0\.5rem\+2px\)/, `${relPath} must use var(--ui-control-height-sm) instead of calc(1.5em+0.5rem+2px)`);
        assert.match(src, /tw:min-h-\[var\(--ui-control-height-sm\)\]/, `${relPath} size="sm" must match --ui-control-height-sm`);
    }

    const datePicker = read('resources/views/components/ui/date-picker.blade.php');
    assert.match(datePicker, /ui-calendar-trigger--sm/, 'x-ui.date-picker must emit ui-calendar-trigger--sm (34px) for size="sm"');

    const select = read('resources/views/components/ui/select.blade.php');
    assert.match(select, /ui-select--sm/, 'x-ui.select must emit ui-select--sm when size="sm"');
});

test('action-bar button groups use the standard 8px (tw:gap-2) rhythm', () => {
    const actionBar = read('resources/views/components/ui/action-bar.blade.php');
    assert.match(actionBar, /ui-action-bar__left[^"]*tw:gap-2\b/, 'action-bar left group must use tw:gap-2');
    assert.match(actionBar, /ui-action-bar__right[^"]*tw:gap-2\b/, 'action-bar right group must use tw:gap-2');
    assert.doesNotMatch(actionBar, /ui-action-bar__(?:left|right)[^"]*tw:gap-2\.5/, 'action-bar button groups must not diverge to tw:gap-2.5');
});

test('password toggles, select clear buttons, and chat unread badge use crisp control radius instead of pill capsules', () => {
    for (const relPath of [
        'resources/views/auth/login.blade.php',
        'resources/views/auth/confirm-password.blade.php',
        'resources/views/auth/supplier-register.blade.php',
        'resources/views/auth/supplier-registration-access.blade.php',
        'resources/views/components/ui/searchable-select.blade.php',
        'resources/views/components/ui/multi-select.blade.php',
    ]) {
        const src = read(relPath);
        assert.doesNotMatch(
            src,
            /<button\b[^>]*tw:rounded-(?:ui-)?full[^>]*(?:togglePassword|togglePass|toggleConfirmPass|toggle\(\)|clearAndFocusTrigger|clearAllAndFocusTrigger|clearSearchAndFocus)|<button\b[^>]*(?:togglePassword|togglePass|toggleConfirmPass|toggle\(\)|clearAndFocusTrigger|clearAllAndFocusTrigger|clearSearchAndFocus)[^>]*tw:rounded-(?:ui-)?full/s,
            `${relPath} inline toggle/clear buttons must use tw:rounded-ui-sm rather than pill radius`,
        );
    }

    const convList = read('resources/js/chat-drawer/conversation-list.js');
    assert.doesNotMatch(convList, /tw:rounded-full\s+tw:bg-error/, 'chat unread badge must use crisp tw:rounded-ui-sm badge token');
});

test('filter-bar advanced heading defaults to h2 and menu-access skeletons use ui-skeleton', () => {
    const filterBar = read('resources/views/components/ui/filter-bar.blade.php');
    assert.doesNotMatch(filterBar, /<h4\b/, 'filter-bar must not skip heading levels with hardcoded <h4>');
    assert.match(filterBar, /'advancedHeadingLevel'\s*=>\s*'h2'/, 'filter-bar advanced heading should default to h2');

    for (const relPath of [
        'resources/views/admin/menu-access/_audit_dialog.blade.php',
        'resources/views/admin/menu-access/_left_pane.blade.php',
        'resources/views/admin/menu-access/_tree_pane.blade.php',
    ]) {
        const src = read(relPath);
        assert.doesNotMatch(src, /tw:animate-pulse/, `${relPath} must use .ui-skeleton instead of raw tw:animate-pulse`);
        assert.match(src, /ui-skeleton/, `${relPath} loading placeholder must use .ui-skeleton`);
    }
});

test('no translucent semantic/surface opacity tints, opacity text modifiers, low-contrast focus rings, or inline micro px fonts remain in views or JS', () => {
    const translucentRe = /\btw:(?:[\w-\[\]:]+:)*bg-(?:primary|error|warning|success|info|surface-low|surface-container(?:-high)?)(?:-container)?\/(?:5|10|15|20|25|30|40|50|\[0\.[^\]]+\])/;
    const translucentOffenders = [];
    for (const relPath of [
        ...walkFiles('resources/views', ['.blade.php'], ['pdf']),
        ...walkFiles('resources/js', ['.js', '.mjs']),
    ]) {
        if (translucentRe.test(read(relPath))) {
            translucentOffenders.push(relPath);
        }
    }
    assert.deepEqual(
        translucentOffenders,
        [],
        `Found translucent semantic/surface background opacity tints (use solid semantic *-container or surface tokens instead): ${translucentOffenders.join(', ')}`,
    );

    const textOpacityRe = /\btw:(?:[\w-\[\]:]+:)*text-(?:on-surface(?:-variant)?|outline(?:-variant|-strong)?)\/(?:\d+|\[[^\]]+\])/;
    const textOpacityOffenders = [];
    for (const relPath of [
        ...walkFiles('resources/views', ['.blade.php'], ['pdf']),
        ...walkFiles('resources/js', ['.js', '.mjs']),
    ]) {
        if (textOpacityRe.test(read(relPath))) {
            textOpacityOffenders.push(relPath);
        }
    }
    assert.deepEqual(
        textOpacityOffenders,
        [],
        `Found faded text/icon opacity modifiers (use solid semantic foreground tokens instead): ${textOpacityOffenders.join(', ')}`,
    );

    const lowContrastFocusOffenders = [];
    for (const relPath of walkFiles('resources/views', ['.blade.php'])) {
        if (/tw:focus:ring-primary\/20/.test(read(relPath))) {
            lowContrastFocusOffenders.push(relPath);
        }
    }
    assert.deepEqual(lowContrastFocusOffenders, [], `Found low-contrast tw:focus:ring-primary/20: ${lowContrastFocusOffenders.join(', ')}`);

    const microFontOffenders = [];
    for (const relPath of walkFiles('resources/views', ['.blade.php'], ['pdf'])) {
        const src = read(relPath);
        if (/\btw:text-\[1[01]px\]/.test(src) || /font-size:\s*(?:[0-9]|1[01])px\b/i.test(src)) {
            microFontOffenders.push(relPath);
        }
    }
    assert.deepEqual(microFontOffenders, [], `Found micro <12px font size in views: ${microFontOffenders.join(', ')}`);
});

test('supplier registration other_bank_name has explicit border color and local-invoices form avoids raw inline svg', () => {
    const registerBlade = read('resources/views/auth/supplier-register.blade.php');
    assert.match(
        registerBlade,
        /id="other_bank_name"[\s\S]{0,600}tw:border-outline-strong/,
        'supplier-register #other_bank_name must specify explicit tw:border-outline-strong border token',
    );

    const invoiceForm = read('resources/views/local-invoices/form.blade.php');
    assert.doesNotMatch(invoiceForm, /<svg\b/, 'local-invoices/form.blade.php must use Icon::html / <x-ui.icon> rather than raw inline <svg>');
});

test('local-supplier context and local-invoices detail keep sequential heading hierarchy', () => {
    const contextView = read('resources/views/local-supplier/context.blade.php');
    assert.doesNotMatch(contextView, /<h3\b/, 'local-supplier/context.blade.php must not skip from h1 to h3');
    assert.match(contextView, /<h2\b/, 'local-supplier/context.blade.php cards should use sequential h2 headings');

    const invoiceDetail = read('resources/views/local-invoices/detail.blade.php');
    assert.doesNotMatch(invoiceDetail, /<h4\b/, 'local-invoices/detail.blade.php must not skip to h4 inside panes without intermediate h2/h3');
});

test('fixed double-gap label wrappers keep 6px label-to-control spacing inside grid/space-y parents', () => {
    for (const [relPath, pattern] of [
        ['resources/views/admin/negotiation-settings/edit.blade.php', /<legend class="ui-label tw:mb-0\b/],
        ['resources/views/finance/ga-claims/show.blade.php', /for="finance-revision-reason" class="ui-label tw:mb-0\b/],
        ['resources/views/ga/claims/partials/claim-extras.blade.php', /<div>\s*<label for="stl-revision-reason" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">/],
        ['resources/views/purchasing/pr/_mobile_item_editor.blade.php', /for="mmMaterialSearch" class="ui-label tw:mb-0\b/],
    ]) {
        assert.match(read(relPath), pattern, `${relPath} must avoid double-gap .ui-label margin inside flex/grid/space-y gap wrapper`);
    }
});

test('notifications index uses crisp badge-danger token, unread vs read weight contrast, solid unread tint, x-ui.button, focus ring, and accessible unread cue', () => {
    const src = read('resources/views/notifications/index.blade.php');
    assert.doesNotMatch(src, /tw:font-semibold'\s*:\s*'tw:font-semibold/, 'notifications/index must keep unread semibold vs read normal hierarchy');
    assert.match(src, /\$isUnread\s*\?\s*'tw:font-semibold'\s*:\s*'tw:font-normal'/, 'read notifications must use tw:font-normal');
    assert.match(src, /tw:rounded-ui-sm tw:bg-badge-danger tw:px-1\.5 tw:text-ui-xs tw:font-bold tw:text-badge-danger-foreground/, 'unread count badge must use crisp dark-mode-safe badge-danger token');
    assert.doesNotMatch(src, /tw:bg-primary\/\[0\.03\]/, 'unread row must use solid semantic container token instead of arbitrary translucent alpha');
    assert.match(src, /<x-ui\.button type="submit" variant="outline" size="sm">/, 'mark-all-read action must use standard <x-ui.button>');
    assert.match(src, /notifications\.read[\s\S]{0,120}\bui-focus-ring\b/, 'notification feed item links must keep visible ui-focus-ring');
    assert.doesNotMatch(src, /<span\b[^>]*aria-label=/, 'notifications/index must not attach aria-label to a generic role-less <span>');
    assert.match(src, /<span class="tw:sr-only">\{\{ __\('common\.review\.unread'\) \}\}<\/span>/, 'unread indicator must provide sr-only text alongside aria-hidden dot');
});

test('zero deprecated tw:bg-surface-container-low or lowest aliases remain across Blade and JS (DESIGN.md §3.2)', () => {
    const deprecatedRe = /\btw:(?:[\w-]+:)*bg-surface-container-low(?:est)?\b/;
    const offenders = [];
    for (const relPath of [
        ...walkFiles('resources/views', ['.blade.php'], ['pdf']),
        ...walkFiles('resources/js', ['.js', '.mjs']),
    ]) {
        if (deprecatedRe.test(read(relPath))) {
            offenders.push(relPath);
        }
    }
    assert.deepEqual(offenders, [], `Found deprecated tw:bg-surface-container-low(est) aliases (use tw:bg-surface-low): ${offenders.join(', ')}`);
});

test('PR mobile script uses Icon::html and ui-tabular-nums (no raw SVG or font-mono) and supplier views avoid inline font-size overrides', () => {
    const prScript = read('resources/views/purchasing/pr/_material_shape_script.blade.php');
    assert.doesNotMatch(prScript, /<svg\b/, 'purchasing/pr/_material_shape_script.blade.php must render icons via Icon::html');
    assert.match(prScript, /Icon::html\(/, 'purchasing/pr/_material_shape_script.blade.php should pre-render Lucide icons with Icon::html');
    assert.doesNotMatch(prScript, /\btw:font-mono\b/, 'purchasing/pr/_material_shape_script.blade.php HS code must use ui-tabular-nums per DESIGN.md §3.6');

    for (const relPath of [
        'resources/views/supplier/po/show.blade.php',
        'resources/views/supplier/quotations/create.blade.php',
    ]) {
        assert.doesNotMatch(read(relPath), /style="[^"]*font-size\s*:/i, `${relPath} must use tw:text-ui-* utilities instead of inline style="font-size: ..."`);
    }
});

test('normalized button-group gaps, field gaps, and small control heights stay consistent across views and CSS', () => {
    assert.match(read('resources/views/conversations/workspace.blade.php'), /tw:gap-2"\s+role="region"[\s\S]{0,160}data-negotiation-actions-mount/, 'negotiation actions mount must use tw:gap-2');
    assert.match(read('resources/css/negotiation-workspace.css'), /\.ui-button--sm\s*\{\s*min-height:\s*var\(--ui-control-height-sm,\s*2\.125rem\);/, 'negotiation-workspace .ui-button--sm must use --ui-control-height-sm (34px)');

    const supplierPoShow = read('resources/views/supplier/po/show.blade.php');
    assert.match(supplierPoShow, /id="bulk_estimated_ready_date"[\s\S]{0,200}size="sm"/, 'bulk progress modal date picker must pass size="sm" beside ui-select--sm');
    assert.match(supplierPoShow, /id="estimated_ready_date_\{\{ \$p\['award_id'\] \}\}"[\s\S]{0,200}size="sm"/, 'single-item progress modal date picker must pass size="sm" beside ui-select--sm');

    const histContent = read('resources/views/purchasing/comparison/_historical_content.blade.php');
    assert.doesNotMatch(histContent, /\bui-label tw:mb-1\b/, '_historical_content.blade.php must not shrink .ui-label margin with tw:mb-1');
    assert.doesNotMatch(histContent, /<x-ui\.(?:searchable-select|multi-select)\b[\s\S]{0,800}\bclass="tw:gap-1"/, '_historical_content.blade.php selects must preserve default tw:gap-1.5 rhythm');

    assert.match(read('resources/views/supplier-audits/_answers-readonly.blade.php'), /<div class="tw:flex tw:gap-2">\s*<x-ui\.button[^>]*expandAll/, '_answers-readonly.blade.php button pair must use tw:gap-2');
    assert.match(read('resources/views/supplier/shipments/_preshipment_form.blade.php'), /<div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">\s*<x-ui\.button/, '_preshipment_form.blade.php action button group must use tw:gap-2');
    assert.match(read('resources/views/ga/employees/show.blade.php'), /tw:inline-flex tw:flex-wrap tw:items-center tw:justify-end tw:gap-2/, 'ga/employees/show.blade.php row action group must use tw:gap-2');
    assert.match(read('resources/views/admin/menu-access/_audit_dialog.blade.php'), /tw:inline-flex tw:flex-wrap tw:items-center tw:gap-2" role="group"/, '_audit_dialog.blade.php button group must use tw:gap-2');
    assert.doesNotMatch(read('resources/views/admin/menu-access/_tree_pane.blade.php'), /tw:gap-1\.5">\s*(?:<button|<template)/, '_tree_pane.blade.php button groups must use tw:gap-2');

    assert.match(read('resources/views/components/ui/ag-grid-print-dialog.blade.php'), /header-text-field" class="tw:col-span-full tw:grid tw:gap-1\.5"/, 'ag-grid-print-dialog header-text field must use tw:gap-1.5');
    assert.match(read('resources/views/purchasing/comparison/_evaluation_header.blade.php'), /class="tw:grid tw:min-w-36 tw:gap-1\.5"/, '_evaluation_header.blade.php currency wrapper must use tw:gap-1.5');
    assert.match(read('resources/views/procurement/_order_qty_control.blade.php'), /class="tw:mt-2 tw:grid tw:gap-1\.5 tw:text-start"/, '_order_qty_control.blade.php label+input wrapper must use tw:gap-1.5');

    assert.doesNotMatch(read('resources/views/conversations/show.blade.php'), /\btw:h-7\b/, 'conversations/show.blade.php must use standard <x-ui.button size="sm"> instead of raw 28px tw:h-7 buttons');
    assert.doesNotMatch(read('resources/views/partials/chat-drawer.blade.php'), /\btw:h-7\b/, 'partials/chat-drawer.blade.php must use standard <x-ui.button size="sm"> instead of raw 28px tw:h-7 buttons');
    assert.doesNotMatch(read('resources/js/chat-drawer/messages.js'), /\btw:h-7\b/, 'chat-drawer/messages.js load-older control must use --ui-control-height-sm instead of 28px tw:h-7');
});

test('price-history, vendor-profile, and all layouts.auth views preserve sequential headings and mobile-visible h1', () => {
    assert.doesNotMatch(read('resources/views/supplier/price-history/historical.blade.php'), /<h6\b/, 'supplier/price-history/historical.blade.php must not skip to <h6>');
    assert.doesNotMatch(read('resources/views/local-supplier/vendor-profile/show.blade.php'), /<h3\b/, 'local-supplier/vendor-profile/show.blade.php must not render unparented <h3> inside vendor-change pane');

    const authViews = walkFiles('resources/views', ['.blade.php'])
        .filter((relPath) => !relPath.startsWith('resources/views/errors/'))
        .filter((relPath) => /@extends\('layouts\.auth'\)/.test(read(relPath)));

    assert.ok(authViews.length >= 12, `Expected >= 12 non-error layouts.auth views, found ${authViews.length}`);

    for (const relPath of authViews) {
        const src = read(relPath);
        const isPlain = /@section\('plain-layout'/.test(src);
        const hasCustomBrandPanel = /@section\('brand-panel'\)/.test(src);
        const hasPageHeadingSection = /@section\('page-heading'/.test(src);

        if (!isPlain && !hasCustomBrandPanel) {
            assert.ok(hasPageHeadingSection, `${relPath} extends layouts.auth and must declare @section('page-heading', ...) so mobile keeps a visible <h1>`);
        }

        const contentStart = src.indexOf("@section('content')");
        assert.ok(contentStart !== -1, `${relPath} must define @section('content')`);
        const contentSection = src.slice(contentStart);
        assert.match(contentSection, /<h1\b/, `${relPath} must render a visible <h1> inside @section('content')`);

        if (hasCustomBrandPanel) {
            const brandStart = src.indexOf("@section('brand-panel')");
            const brandEnd = src.indexOf('@endsection', brandStart);
            const brandSection = src.slice(brandStart, brandEnd);
            assert.doesNotMatch(brandSection, /<h1\b/, `${relPath} must not hide <h1> inside desktop-only brand-panel`);
            assert.match(brandSection, /\btw:hidden\b[\s\S]*\btw:lg:flex\b/, `${relPath} desktop brand-panel must stay hidden below lg so mobile shows the form first`);
        }
    }
});

test('no non-token tw:rounded-lg/xl/2xl/3xl surface overrides remain across non-PDF Blade views and JS', () => {
    const offenders = [];
    for (const relPath of [
        ...walkFiles('resources/views', ['.blade.php'], ['pdf']),
        ...walkFiles('resources/js', ['.js', '.mjs']),
    ]) {
        if (/\btw:rounded-(?:lg|xl|2xl|3xl)\b/.test(read(relPath))) {
            offenders.push(relPath);
        }
    }
    assert.deepEqual(offenders, [], `Found non-token tw:rounded-lg/xl/2xl/3xl radius (use tw:rounded-ui-md/sm): ${offenders.join(', ')}`);
});

test('chat-drawer html.js, mark_paid modal, historical PR mode, PR forms, PO show, and supplier registration edit keep WCAG contrast, semantics, and spacing invariants', () => {
    const chatHtml = read('resources/js/chat-drawer/html.js');
    assert.doesNotMatch(chatHtml, /ACTION_NEUTRAL\s*=\s*'[^']*\btw:border-outline(?:\s|')/, 'chat-drawer neutral action must use tw:border-outline-strong (>= 3:1)');
    assert.doesNotMatch(chatHtml, /tw:bg-success(?=\s|')/, 'chat-drawer success action must use decoupled tw:bg-button-success token');
    assert.match(chatHtml, /tw:bg-button-success\s+tw:text-button-success-foreground/, 'chat-drawer success action must use dark-mode-safe button-success token');

    const markPaid = read('resources/views/finance/drp/_mark_paid_modal.blade.php');
    assert.doesNotMatch(markPaid, /<h5\b/, '_mark_paid_modal must use sequential <h2> modal title rather than skipped <h5>');
    assert.match(markPaid, /<h2 id="markPaidModalTitle-/, '_mark_paid_modal title must be <h2>');
    assert.doesNotMatch(markPaid, /\btw:opacity-80\b/, '_mark_paid_modal settled card must not drop on-surface-variant below 4.5:1 via tw:opacity-80');
    assert.match(markPaid, /<label for="custom_amount_\{\{ \$batchHash \}\}_\{\{ \$item->id \}\}"/, '_mark_paid_modal custom amount label must link explicitly via for/id');

    const histPr = read('resources/views/purchasing/comparison/_historical_pr_mode.blade.php');
    assert.match(histPr, /<div class="tw:grid tw:gap-1\.5">\s*<label for="historicalPrChartItemDisplay"/, '_historical_pr_mode chart item label+zoom must use tw:gap-1.5');
    assert.match(histPr, /data-toggle="[^"]*tw:min-h-\[var\(--ui-control-height-sm\)\][^"]*tw:border-outline-strong/, '_historical_pr_mode drawer toggle must use 34px height token and >= 3:1 outline-strong border');

    const supplierPoShow = read('resources/views/supplier/po/show.blade.php');
    assert.match(supplierPoShow, /<div class="tw:inline-flex tw:gap-2 tw:justify-end">/, 'supplier/po/show row action buttons must use tw:gap-2');

    const prMobile = read('resources/views/purchasing/pr/_mobile_item_editor.blade.php');
    assert.doesNotMatch(prMobile, /id="mm(?:WeightNeeded|HsCode|Remark)"[^>]*\btw:mt-1\b/, '_mobile_item_editor controls under .ui-label must not add double-gap tw:mt-1');

    const prShow = read('resources/views/purchasing/pr/show.blade.php');
    assert.doesNotMatch(prShow, /id="remove-supplier-reason"[\s\S]{0,300}class="ui-textarea tw:mt-1"/, 'purchasing/pr/show remove-supplier textarea under .ui-label must not add double-gap tw:mt-1');

    const consolidate = read('resources/views/purchasing/po/consolidate-awards.blade.php');
    assert.match(consolidate, /id="consolidationArrival"[\s\S]{0,400}size="sm"/, 'consolidate-awards date-picker must match adjacent ui-select--sm height');

    const regEdit = read('resources/views/auth/supplier-registration-edit.blade.php');
    assert.doesNotMatch(regEdit, /<div class="form-section-title">/, 'supplier-registration-edit must use semantic <h2> section headings instead of fake <div> headings');
    assert.match(regEdit, /<label for="revision_notes"/, 'supplier-registration-edit #revision_notes textarea must have an associated <label for="revision_notes">');
    assert.match(regEdit, /tw:has-\[:checked\]:text-on-primary-container/, 'supplier-registration-edit checked radio option must pair bg-primary-container with text-on-primary-container');

    const regWizardJs = read('resources/js/alpine/supplier-registration-wizard.js');
    assert.match(regWizardJs, /localeBtnClass[\s\S]{0,180}tw:border-outline-strong/, 'supplier-registration-wizard active locale button must use tw:border-outline-strong');

    const invoiceForm = read('resources/views/local-invoices/form.blade.php');
    assert.match(invoiceForm, /id="summary-match-chip"[\s\S]{0,260}data-icon-error=/, 'local-invoices/form must pass Icon::html via data-icon-* attributes so ceiling validation script stays pure JS');
});
