import test from 'node:test';
import assert from 'node:assert/strict';
import { readdir, readFile } from 'node:fs/promises';
import path from 'node:path';

const root = path.resolve(new URL('../../', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1'));

test('CSS density selectors cover AG Grid rows, kebab actions, status chips, spacing, and QBE height', async () => {
    const css = await readFile(path.join(root, 'resources/css/app.css'), 'utf8');

    for (const tier of ['spacious', 'comfortable', 'balanced', 'compact', 'dense']) {
        const blockRe = new RegExp(`:root\\[data-density="${tier}"\\]\\s*\\{([\\s\\S]*?)\\}`, 'm');
        const match = css.match(blockRe);
        assert.ok(match, `Missing :root[data-density="${tier}"] block`);
        assert.match(match[1], /--ui-density-ag-spacing:\s*\d+px;/, `${tier} must define --ui-density-ag-spacing`);
        assert.match(match[1], /--ui-density-ag-qbe-min:\s*[\d.]+rem;/, `${tier} must define --ui-density-ag-qbe-min`);
    }

    assert.match(css, /\.ui-ag-grid\s+\.ag-row\s+:is\(\.ui-data-action,\s*\.ui-ag-kebab-btn/, 'AG Grid row action buttons must bind to density tokens');
    assert.match(css, /\.ui-ag-grid\s+\.ag-row\s+\.ui-status-chip/, 'AG Grid row status chips must bind to density tokens');
    assert.match(css, /\.ui-ag-grid__toolbar-btn\s*\{[^}]*min-height:\s*var\(--ui-control-height-sm\)/, 'AG Grid toolbar buttons must match --ui-control-height-sm');
    assert.match(css, /\.ui-ag-grid\[data-grid-stale="true"\]/, 'Stale overlay CSS selector must exist');
    assert.match(css, /\.ui-ag-grid__viewport\s*\{[^}]*contain:\s*layout\s+style/, 'AG Grid viewport must isolate layout containment');
});

test('AG Grid runtime files and async-export.js contain zero raw innerHTML/outerHTML/insertAdjacentHTML/document.write sinks', async () => {
    const gridDir = path.join(root, 'resources/js/grid');
    const files = (await readdir(gridDir)).filter((name) => name.endsWith('.js')).map((name) => path.join(gridDir, name));
    files.push(path.join(root, 'public/assets/js/async-export.js'));

    const forbidden = /\.(?:innerHTML|outerHTML)\s*=|insertAdjacentHTML\s*\(|document\.write\s*\(/;
    for (const file of files) {
        const content = await readFile(file, 'utf8');
        assert.equal(forbidden.test(content), false, `Forbidden HTML sink detected in ${path.relative(root, file)}`);
    }
});

test('AG Grid transport settles InfiniteRowModel aborts, coalesces infinite reloads, and cancels qbeTimer across reload/pager/infinite', async () => {
    const transport = await readFile(path.join(root, 'resources/js/grid/adasi-ag-transport.js'), 'utf8');
    const theme = await readFile(path.join(root, 'resources/js/grid/adasi-ag-theme.js'), 'utf8');
    const tooltip = await readFile(path.join(root, 'resources/js/adasi-tooltip.js'), 'utf8');

    assert.match(theme, /export const STACKED_ROW_HEIGHTS\s*=\s*Object\.freeze/, 'STACKED_ROW_HEIGHTS must be exported');
    assert.match(transport, /clearQbeTimer\s*=\s*\(\)\s*=>\s*\{[\s\S]{0,120}clearTimeout\(state\.qbeTimer\)/, 'clearQbeTimer() helper must clear state.qbeTimer');
    assert.match(transport, /fetchPaginatedPage\s*=\s*async[\s\S]{0,160}clearQbeTimer\(\)/, 'fetchPaginatedPage() must cancel pending qbeTimer');
    assert.match(transport, /abortInfiniteGeneration\s*=\s*\(\)\s*=>\s*\{[\s\S]{0,80}clearQbeTimer\(\)/, 'abortInfiniteGeneration() must cancel pending qbeTimer');
    assert.match(transport, /reload\s*=\s*async[\s\S]{0,160}clearQbeTimer\(\)/, 'reload() must cancel pending qbeTimer');
    assert.match(transport, /state\.infinitePurgeTickActive/, 'infinite reload() must coalesce synchronous purgeInfiniteCache() bursts');
    assert.match(transport, /generation\s*!==\s*\(state\.infiniteGeneration\s*\|\|\s*0\)[\s\S]{0,120}params\.failCallback\(\)/, 'stale InfiniteRowModel generation must call params.failCallback()');
    assert.match(tooltip, /\.ui-ag-grid\s+\.ag-cell/, 'AdasiTooltip must skip virtualized AG Grid cells in eager overflow sweeps');
    assert.match(tooltip, /\.ui-ag-grid\s+\.ag-header/, 'AdasiTooltip must skip AG Grid header/QBE churn in MutationObserver sweeps');
});

test('Exports view uses Tier 1 AG Grid with visibility-gated adasi:ag-grid:refresh polling and zero raw HTML sinks', async () => {
    const blade = await readFile(path.join(root, 'resources/views/exports/index.blade.php'), 'utf8');

    assert.equal(/\btw:h-8\b/.test(blade), false, 'exports/index.blade.php must not use raw tw:h-8 row action buttons');
    assert.equal(blade.includes('pagination::bootstrap-5'), false, 'exports/index.blade.php must not pass legacy pagination::bootstrap-5');
    assert.equal(/<table\b/i.test(blade), false, 'exports/index.blade.php must not render legacy HTML <table>');
    assert.equal(/\.(?:innerHTML|outerHTML)\s*=|insertAdjacentHTML\s*\(|document\.write\s*\(/.test(blade), false, 'exports/index.blade.php must contain zero raw HTML sinks');
    assert.match(blade, /table-key="exports\.history"/, 'exports/index.blade.php must bind AG Grid table-key exports.history');
    assert.match(blade, /adasi:ag-grid:refresh/, 'exports/index.blade.php must refresh via adasi:ag-grid:refresh event');
    assert.match(blade, /document\.visibilityState\s*===\s*'visible'/, 'exports/index.blade.php must pause polling when tab is hidden');
    assert.match(blade, /data-export-icon="/, 'exports/index.blade.php must clone SVG icons from <template> elements');
});

async function walkBladeFiles(dir) {
    const entries = await readdir(dir, { withFileTypes: true });
    const out = [];
    for (const entry of entries) {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            if (['pdf', 'emails', 'mail'].includes(entry.name)) continue;
            out.push(...(await walkBladeFiles(full)));
        } else if (entry.name.endsWith('.blade.php') && !/(pdf|print|receipt)/i.test(entry.name)) {
            out.push(full);
        }
    }
    return out;
}

test('All non-PDF display Blade views route human date/time formatting through BusinessTime or RegionalDisplayFormatter', async () => {
    // Machine/input date formats (e.g. HTML date inputs, voucher codes, period keys) are permitted.
    const machineFormats = new Set(['Y-m-d', 'H:i', 'Y-m', 'ym', 'Y', 'c', 'U']);
    // Locked by RegionalInvoiceDetailCalendarTest.php:204 (`assertSame('30 Sep 2026 (Wednesday)', ...)`).
    const intentionalTestLockedBypass = new Set(['resources/views/finance/invoices/show.blade.php']);

    const viewsRoot = path.join(root, 'resources/views');
    const files = await walkBladeFiles(viewsRoot);
    const violations = [];

    for (const full of files) {
        const rel = path.relative(root, full).replace(/\\/g, '/');
        if (intentionalTestLockedBypass.has(rel)) continue;
        const src = await readFile(full, 'utf8');
        const matches = src.matchAll(/->format\s*\(\s*['"]([^'"]+)['"]\s*\)/g);
        for (const match of matches) {
            if (!machineFormats.has(match[1])) {
                violations.push(`${rel}: ->format('${match[1]}')`);
            }
        }
    }

    assert.deepEqual(violations, [], `Direct Carbon ->format() human-display bypass found:\n${violations.join('\n')}`);
});

test('AG Grid uses ADASI Calendar (zero native date inputs), v36 suppressFloatingFilterButton on select columns, and stays below 800 lines per module', async () => {
    const gridDir = path.join(root, 'resources/js/grid');
    const files = (await readdir(gridDir)).filter((name) => name.endsWith('.js'));

    for (const name of files) {
        const full = path.join(gridDir, name);
        const src = await readFile(full, 'utf8');
        const lineCount = src.split('\n').length;
        assert.ok(lineCount < 800, `${name} has ${lineCount} lines (must stay below 800-line ceiling)`);
        assert.equal(/type\s*=\s*['"]date['"]|setAttribute\(\s*['"]type['"]\s*,\s*['"]date['"]\s*\)|setInputType\(\s*['"]date['"]\s*\)/.test(src), false, `Native <input type="date"> forbidden in ${name}`);
    }

    const gridSrc = await readFile(path.join(gridDir, 'adasi-ag-grid.js'), 'utf8');
    const colsSrc = await readFile(path.join(gridDir, 'adasi-ag-columns.js'), 'utf8');
    const dateSrc = await readFile(path.join(gridDir, 'adasi-ag-date-input.js'), 'utf8');

    assert.match(gridSrc, /components:\s*\{\s*agDateInput:\s*createAdasiAgDateInputClass\(/, 'adasi-ag-grid.js must globally register agDateInput ADASI calendar component');
    assert.match(gridSrc, /popupParent:/, 'adasi-ag-grid.js must mount AG Grid popups outside the viewport to prevent clipping on empty/short tables');
    assert.match(colsSrc, /suppressFloatingFilterButton:\s*true/, 'select column filter must use AG Grid v36 colDef.suppressFloatingFilterButton');
    assert.match(colsSrc, /suppressHeaderFilterButton:\s*true/, 'select column filter must suppress redundant header filter icon');
    assert.equal(/suppressFilterButton:\s*true/.test(colsSrc), false, 'legacy v29 suppressFilterButton must not remain in floatingFilterComponentParams');
    assert.match(colsSrc, /MIN_DATE_QBE_WIDTH/, 'QBE-filterable date columns must enforce MIN_DATE_QBE_WIDTH');
    assert.match(colsSrc, /MIN_QBE_INPUT_WIDTH/, 'QBE-filterable text/number columns must enforce MIN_QBE_INPUT_WIDTH');
    assert.match(dateSrc, /ui-calendar-panel--single/, 'ADASI AG Grid date input must reuse .ui-calendar-panel--single tokens');
    assert.match(dateSrc, /ag-custom-component-popup/, 'ADASI AG Grid calendar panel must carry ag-custom-component-popup to prevent parent popup dismissal');
});
