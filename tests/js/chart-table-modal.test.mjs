import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {
    bootChartToolbar,
    getChartTableDataRows,
    printChartTableDialog,
    serializeTableToTsv,
    syncChartTableDialog,
} from '../../resources/js/charts/toolbar.js';
import { buildExportMetaLine } from '../../resources/js/charts/export-frame.js';
import { paymentForecastModule } from '../../resources/js/alpine/finance-ga.js';

function createCell(text, { colspan = 1 } = {}) {
    return {
        textContent: text,
        getAttribute(name) {
            return name === 'colspan' ? String(colspan) : null;
        },
    };
}

function createRow(cells, { hidden = false, display = '', attrs = {} } = {}) {
    return {
        hidden,
        style: { display },
        hasAttribute(name) {
            return Object.prototype.hasOwnProperty.call(attrs, name) || (name === 'hidden' && hidden);
        },
        querySelectorAll(sel) {
            return sel === 'th, td' ? cells : [];
        },
    };
}

function createTableMock(headRows, bodyRows) {
    const tbody = {
        querySelectorAll(sel) {
            return sel === 'tr' ? bodyRows : [];
        },
    };
    return {
        querySelector(sel) {
            if (sel === '[data-adasi-chart-table-body]' || sel === '.ui-chart-table-wrap tbody' || sel === 'tbody') {
                return tbody;
            }
            return null;
        },
        querySelectorAll(sel) {
            if (sel === 'thead tr') return headRows;
            return [];
        },
    };
}

test('getChartTableDataRows and serializeTableToTsv skip hidden SSR rows, empty placeholders, and normalize whitespace', () => {
    const table = createTableMock(
        [createRow([createCell('Period'), createCell('Invoices'), createCell('Amount')])],
        [
            createRow([createCell('Week 1\n  01/10 - 07/10'), createCell('3 invoices'), createCell('Rp 10.000')]),
            createRow([createCell('SSR Duplicate')], { display: 'none' }),
            createRow([createCell('Hidden Row')], { hidden: true }),
            createRow([createCell('No data rows available.', { colspan: 3 })], { attrs: { 'data-chart-table-empty-row': '' } }),
            createRow([createCell('Week 2\t08/10 - 14/10'), createCell('1 invoice'), createCell('Rp 5.000')]),
        ],
    );

    assert.equal(getChartTableDataRows(table).length, 2);
    assert.equal(
        serializeTableToTsv(table),
        [
            'Period\tInvoices\tAmount',
            'Week 1 01/10 - 07/10\t3 invoices\tRp 10.000',
            'Week 2 08/10 - 14/10\t1 invoice\tRp 5.000',
        ].join('\n'),
    );

    const emptyTable = createTableMock(
        [createRow([createCell('Period'), createCell('Value')])],
        [createRow([createCell('Empty', { colspan: 2 })])],
    );
    assert.equal(getChartTableDataRows(emptyTable).length, 0);
    assert.equal(serializeTableToTsv(emptyTable), '');
});

test('syncChartTableDialog formats 0/1/N rows without (s), mirrors clean scope, toggles empty/loading states, and guards mock frameEl', () => {
    // Minimal mock frameEl safety (mirrors scorecard-navigation.test.mjs & chart-tooltip-axis.test.mjs)
    assert.equal(syncChartTableDialog(null), 0);
    assert.equal(syncChartTableDialog({ querySelector: () => null }), 0);

    let bodyRows = [];
    const attrs = { copy: {}, print: {}, csv: {} };
    const makeBtn = (bucket) => ({
        setAttribute(k, v) { bucket[k] = v; },
        getAttribute(k) { return bucket[k] ?? null; },
    });
    const countEl = {
        textContent: '',
        dataset: { rowsZero: '0 rows', rowsOne: '1 row', rowsOther: ':count rows' },
    };
    const scopeOut = { textContent: '' };
    const wrapEl = { hidden: false };
    const emptyEl = {
        hidden: true,
        textContent: '',
        dataset: { loadingText: 'Loading table data...', emptyText: 'No data rows available.' },
    };

    const tbody = {
        querySelectorAll(sel) {
            return sel === 'tr' ? bodyRows : [];
        },
    };
    const dialogEl = {
        querySelector(sel) {
            if (sel === '[data-adasi-chart-table-body]') return tbody;
            if (sel === '[data-chart-table-count]') return countEl;
            if (sel === '[data-chart-table-scope]') return scopeOut;
            if (sel === '[data-chart-table-wrap]') return wrapEl;
            if (sel === '[data-chart-table-empty]') return emptyEl;
            if (sel === '[data-chart-action="copy-table"]') return makeBtn(attrs.copy);
            if (sel === '[data-chart-action="print-table"]') return makeBtn(attrs.print);
            if (sel === '[data-chart-action="export-csv"]') return makeBtn(attrs.csv);
            return null;
        },
    };
    const frameEl = {
        dataset: {
            chartState: 'loading',
            chartSubtitle: 'Clean subtitle',
            chartFormulaVersion: 'secret-v9.9',
        },
        querySelector(sel) {
            if (sel === 'dialog[data-adasi-chart-table-dialog]') return dialogEl;
            if (sel === '[data-adasi-chart-scope]') return { textContent: '  6M · 12 suppliers  ' };
            return null;
        },
    };

    assert.equal(syncChartTableDialog(frameEl, { hasCsvData: false }), 0);
    assert.equal(countEl.textContent, '0 rows');
    assert.equal(scopeOut.textContent, '6M · 12 suppliers');
    assert.equal(scopeOut.textContent.includes('secret-v9.9'), false);
    assert.equal(wrapEl.hidden, true);
    assert.equal(emptyEl.hidden, false);
    assert.equal(emptyEl.textContent, 'Loading table data...');
    assert.equal(attrs.copy['aria-disabled'], 'true');
    assert.equal(attrs.print['aria-disabled'], 'true');
    assert.equal(attrs.csv['aria-disabled'], 'true');

    frameEl.dataset.chartState = 'empty';
    syncChartTableDialog(frameEl, { hasCsvData: false });
    assert.equal(emptyEl.textContent, 'No data rows available.');

    bodyRows = [createRow([createCell('PT Alpha'), createCell('91')])];
    frameEl.dataset.chartState = 'ready';
    assert.equal(syncChartTableDialog(frameEl, { hasCsvData: true }), 1);
    assert.equal(countEl.textContent, '1 row');
    assert.equal(wrapEl.hidden, false);
    assert.equal(emptyEl.hidden, true);
    assert.equal(attrs.copy['aria-disabled'], 'false');
    assert.equal(attrs.print['aria-disabled'], 'false');
    assert.equal(attrs.csv['aria-disabled'], 'false');

    bodyRows = [
        createRow([createCell('PT Alpha'), createCell('91')]),
        createRow([createCell('PT Beta'), createCell('84')]),
    ];
    assert.equal(syncChartTableDialog(frameEl, { hasCsvData: true }), 2);
    assert.equal(countEl.textContent, '2 rows');
});

test('bootChartToolbar handles export-csv, copy-table, and print-table inside dialog with statusbar feedback and print cleanup', async () => {
    const prevWindow = globalThis.window;
    const prevRaf = globalThis.requestAnimationFrame;

    const copiedTexts = [];
    let printCalls = 0;
    const winListeners = new Map();
    const docAttrs = new Map();
    const dialogAttrs = new Map();

    const docEl = {
        setAttribute(k, v) { docAttrs.set(k, v); },
        removeAttribute(k) { docAttrs.delete(k); },
    };
    const fakeWin = {
        isSecureContext: true,
        navigator: {
            clipboard: {
                async writeText(txt) {
                    copiedTexts.push(txt);
                },
            },
        },
        document: { documentElement: docEl },
        matchMedia: () => ({ matches: false }),
        addEventListener(type, fn) { winListeners.set(type, fn); },
        removeEventListener(type) { winListeners.delete(type); },
        setTimeout: () => 1,
        clearTimeout: () => {},
        print() {
            printCalls += 1;
            assert.equal(docAttrs.get('data-chart-table-printing'), 'true');
            assert.equal(dialogAttrs.get('data-chart-table-printing'), 'true');
        },
    };
    globalThis.window = fakeWin;
    globalThis.requestAnimationFrame = (fn) => fn();

    try {
        const table = createTableMock(
            [createRow([createCell('Supplier'), createCell('Score')])],
            [createRow([createCell('PT Alpha'), createCell('95')])],
        );
        const statusEl = { textContent: '' };
        const liveEl = { textContent: '' };
        const dialogListeners = new Map();

        const makeActionBtn = (action, extraDataset = {}) => {
            const btn = {
                disabled: false,
                dataset: { chartAction: action, ...extraDataset },
                getAttribute: () => null,
                setAttribute() {},
                closest(sel) {
                    if (sel === '[data-chart-action]') return btn;
                    if (sel === 'dialog[data-adasi-chart-table-dialog]') return dialogEl;
                    return null;
                },
            };
            return btn;
        };

        const csvBtn = makeActionBtn('export-csv', { feedbackOk: 'Downloaded CSV data.' });
        const copyBtn = makeActionBtn('copy-table', { feedbackOk: 'Copied table data.' });
        const printBtn = makeActionBtn('print-table');

        const dialogEl = {
            ownerDocument: fakeWin.document,
            setAttribute(k, v) { dialogAttrs.set(k, v); },
            removeAttribute(k) { dialogAttrs.delete(k); },
            contains(el) { return el === csvBtn || el === copyBtn || el === printBtn; },
            addEventListener(type, fn) { dialogListeners.set(type, fn); },
            removeEventListener(type) { dialogListeners.delete(type); },
            querySelector(sel) {
                if (sel === 'table') return table;
                if (sel === '[data-chart-table-status]') return statusEl;
                if (sel === '[data-adasi-chart-table-body]') return table.querySelector('tbody');
                return null;
            },
        };

        let clickHandler = null;
        const frameEl = {
            dataset: {},
            contains: () => true,
            addEventListener(type, fn) {
                if (type === 'click') clickHandler = fn;
            },
            querySelector(sel) {
                if (sel === 'dialog[data-adasi-chart-table-dialog]') return dialogEl;
                if (sel === '[data-adasi-chart-live]') return liveEl;
                return null;
            },
            querySelectorAll: () => [],
        };

        let csvExports = 0;
        bootChartToolbar(frameEl, {
            hasCsvData: () => true,
            onExportCsv: () => {
                csvExports += 1;
                return true;
            },
        });

        await clickHandler({ target: csvBtn, preventDefault() {} });
        assert.equal(csvExports, 1);
        assert.equal(statusEl.textContent, 'Downloaded CSV data.');
        assert.equal(liveEl.textContent, 'Downloaded CSV data.');

        await clickHandler({ target: copyBtn, preventDefault() {} });
        assert.deepEqual(copiedTexts, ['Supplier\tScore\nPT Alpha\t95']);
        assert.equal(statusEl.textContent, 'Copied table data.');
        assert.equal(copyBtn.dataset.copied, 'true');

        await clickHandler({ target: printBtn, preventDefault() {} });
        assert.equal(printCalls, 1);
        winListeners.get('afterprint')?.();
        assert.equal(docAttrs.has('data-chart-table-printing'), false);
        assert.equal(dialogAttrs.has('data-chart-table-printing'), false);

        dialogListeners.get('adasi:modal-hidden')?.();
        assert.equal(statusEl.textContent, '');
    } finally {
        globalThis.window = prevWindow;
        globalThis.requestAnimationFrame = prevRaf;
    }
});

test('printChartTableDialog returns false safely when print API is missing', () => {
    assert.equal(printChartTableDialog(null, {}), false);
    assert.equal(printChartTableDialog({}, { print: null }), false);
});

test('paymentForecastModule exposes CSP-safe table-modal getters, scope text, feedback cleanup, and dark-mode contrast pill', () => {
    const mod = paymentForecastModule({
        selectedMonth: '2026-10',
        monthLabels: { '2026-10': 'October 2026' },
        forecastUrl: '/finance/forecast',
        weeklyData: [{ start: '2026-10-01', end: '2026-10-07', week: 'Week 1', count: 2, period_amount: 1000, cumulative_amount: 1000 }],
        monthlyData: [],
        labels: { weekly: 'Weekly', monthly: 'Monthly' },
    });
    mod.$el = { dataset: {}, children: [] };
    mod.init();

    assert.equal(mod.hasNoData, false);
    assert.equal(mod.hasNoDataAttr, 'false');
    assert.equal(mod.forecastTableScopeText, 'Weekly · October 2026 · IDR');
    assert.equal(mod.rowCountClass({ count: 2 }), 'tw:bg-primary-container tw:text-primary-container-foreground');
    assert.equal(mod.rowCountClass({ count: 0 }), 'tw:bg-surface-container tw:text-on-surface-variant');

    mod.setTableFeedback('Copied table data.');
    assert.equal(mod.tableFeedbackText, 'Copied table data.');
    mod.clearTableFeedback();
    assert.equal(mod.tableFeedbackText, '');

    mod.setMode('monthly');
    assert.equal(mod.hasNoData, true);
    assert.equal(mod.hasNoDataAttr, 'true');
    assert.equal(mod.forecastTableScopeText, 'Monthly · IDR');
    mod.destroy();
});

test('Blade and CSS contracts enforce Infor LN chart table modal, remove inline details disclosures, and hide formula slugs', () => {
    const chartBlade = fs.readFileSync('resources/views/components/ui/chart.blade.php', 'utf8');
    const financeOverview = fs.readFileSync('resources/views/finance/_dashboard_overview.blade.php', 'utf8');
    const chartCss = fs.readFileSync('resources/css/chart-analytics.css', 'utf8');
    const flushDashboardCss = fs.readFileSync('resources/css/flush/dashboard.css', 'utf8');
    const flushQcCss = fs.readFileSync('resources/css/flush/qc.css', 'utf8');

    for (const [name, src] of [['chart.blade.php', chartBlade], ['finance/_dashboard_overview.blade.php', financeOverview]]) {
        assert.match(src, /class="ui-native-dialog ui-infor-dialog ui-infor-dialog--xl ui-chart-table-dialog"/, name);
        assert.match(src, /closedby="any"/, name);
        assert.match(src, /ui-infor-dialog__commands/, name);
        assert.match(src, /ui-infor-dialog__statusbar/, name);
        assert.doesNotMatch(src, /<details\b/, `${name} must not render inline <details>`);
        assert.doesNotMatch(src, /data-adasi-chart-table-disclosure/, `${name} must not use legacy disclosure hook`);
        assert.doesNotMatch(src, /ui-chart-aa__details/, `${name} must not use legacy forecast details class`);
        assert.doesNotMatch(src, /\bmodal-footer\b/, `${name} must not render .modal-footer inside .ui-infor-dialog`);
        assert.doesNotMatch(src, /\brole="dialog"\b/, `${name} must not add redundant role="dialog" on native <dialog>`);
        assert.doesNotMatch(src, /\baria-modal=/, `${name} must not add redundant aria-modal on native <dialog>`);
    }

    assert.doesNotMatch(chartBlade, /implode\([^)]*\$formulaVersion/, 'chart.blade.php must hide $formulaVersion from subtitle');
    assert.doesNotMatch(financeOverview, />finance-forecast-v1\.0</, 'finance/_dashboard_overview.blade.php must hide formula chip');
    assert.doesNotMatch(chartCss, /\.ui-chart-aa__details\b|\.ui-chart-aa__summary\b/, 'dead details CSS must be removed');
    assert.match(chartCss, /\.ui-chart-aa--deferred:has\(> dialog\[open\]\)/, 'deferred dialog Top-Layer guard must exist');
    assert.match(chartCss, /html\[data-chart-table-printing="true"\]/, 'isolated print mode must use unified attribute');
    assert.doesNotMatch(flushDashboardCss, /details\[open\]/, 'flush/dashboard.css must drop obsolete details[open]');
    assert.doesNotMatch(flushQcCss, /details\[open\]/, 'flush/qc.css must drop obsolete details[open]');
    assert.equal(buildExportMetaLine({ subtitle: 'Sub', formulaVersion: 'v1.0', scopeText: 'Scope' }), 'Sub · Scope');
    assert.match(chartCss, /\.ui-chart-table-wrap--dialog tbody td\.ui-chart-table-dialog__empty-cell/, 'empty cell must beat tbody td specificity');
    assert.match(chartCss, /\.ui-chart-aa__heading-group,\s*\.ui-chart-aa__titles\s*\{\s*flex:\s*0 0 auto;/, 'narrow container must reset flex-basis on .ui-chart-aa__titles');
    assert.match(chartBlade, /data-error-text=/, 'chart.blade.php must expose data-error-text for AJAX error state');
    assert.match(financeOverview, /focusgroup="toolbar wrap"/, 'paymentForecastChart toolbar must support focusgroup');
    assert.match(financeOverview, /x-on:adasi:modal-show="preloadTableTools"/, 'paymentForecastChart modal must preload toolbar helpers on show');

    const scorecardIdx = fs.readFileSync('resources/views/scorecard/index.blade.php', 'utf8');
    const interSupplier = fs.readFileSync('resources/views/purchasing/comparison/_inter_supplier_content.blade.php', 'utf8');
    const qcFigures = fs.readFileSync('resources/views/qc/_dashboard_figures.blade.php', 'utf8');
    assert.doesNotMatch(scorecardIdx, />Delta \(A - B\)</, 'scorecard H2H table must localize Difference header');
    assert.doesNotMatch(interSupplier, /<th scope="col">Items<\/th>/, 'comparison scatter table must localize Items header');
    assert.doesNotMatch(qcFigures, /<x-slot:scope>Top 10<\/x-slot:scope>/, 'QC Top 10 scope must be localized');
});

test('syncChartTableDialog displays error state text when chart fetch fails and paymentForecastModule handles 0/1/N rows cleanly', () => {
    const emptyEl = {
        hidden: true,
        textContent: '',
        dataset: {
            loadingText: 'Loading table data...',
            emptyText: 'No data rows available.',
            errorText: 'Could not load the latest data.',
        },
    };
    const wrapEl = { hidden: false };
    const countEl = {
        textContent: '',
        dataset: { rowsZero: '0 rows', rowsOne: '1 row', rowsOther: ':count rows' },
    };
    const dialogEl = {
        querySelector(sel) {
            if (sel === '[data-adasi-chart-table-body]') return { querySelectorAll: () => [] };
            if (sel === '[data-chart-table-count]') return countEl;
            if (sel === '[data-chart-table-wrap]') return wrapEl;
            if (sel === '[data-chart-table-empty]') return emptyEl;
            return null;
        },
    };
    const frameEl = {
        dataset: { chartState: 'error', errorFallback: 'Could not load the latest data.' },
        querySelector(sel) {
            if (sel === 'dialog[data-adasi-chart-table-dialog]') return dialogEl;
            return null;
        },
    };
    assert.equal(syncChartTableDialog(frameEl), 0);
    assert.equal(wrapEl.hidden, true);
    assert.equal(emptyEl.hidden, false);
    assert.equal(emptyEl.textContent, 'Could not load the latest data.');

    const mod = paymentForecastModule({
        selectedMonth: '2026-10',
        monthLabels: { '2026-10': 'October 2026' },
        forecastUrl: '/finance/forecast',
        weeklyData: [],
        monthlyData: [{ start: '2026-10-01', end: '2026-10-31', month: 'Oct 2026', count: 1, period_amount: 1000, cumulative_amount: 1000 }],
        labels: {
            weekly: 'Weekly',
            monthly: 'Monthly',
            rowsZero: '0 rows',
            weeks: 'Showing :count weeks (Week 1 to Week :count)',
            weeksOne: 'Showing 1 week (Week 1)',
            months: 'Showing :count months',
            monthsOne: 'Showing 1 month',
        },
    });
    mod.$el = { dataset: {}, children: [] };
    mod.init();
    assert.equal(mod.periodDetailCountText, '0 rows');
    mod.weeklyData = [{ start: '2026-10-01', end: '2026-10-07', week: 'Week 1', count: 1, period_amount: 1000, cumulative_amount: 1000 }];
    assert.equal(mod.periodDetailCountText, 'Showing 1 week (Week 1)');
    mod.setMode('monthly');
    assert.equal(mod.periodDetailCountText, 'Showing 1 month');
    mod.destroy();
});

test('resources/js/charts files contain zero innerHTML, zero prose semicolons in strings, and zero statistical jargon', () => {
    const walk = (dir) => fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const full = path.join(dir, entry.name);
        return entry.isDirectory() ? walk(full) : (entry.name.endsWith('.js') ? [full] : []);
    });

    const bannedCopy = /P10-P90|P25-P75|\bIQR\b|\(P50\)|Pareto frontier|Pareto optimal|Zero dual-axis|\bLow n\b|Normalized weights|weight redistributed|\(s\)/i;

    for (const file of walk('resources/js/charts')) {
        const src = fs.readFileSync(file, 'utf8');
        assert.doesNotMatch(src, /\.innerHTML\b/, `${file} must never use innerHTML`);
        // Inspect string literals (excluding comments) for banned jargon and prose semicolons.
        const withoutComments = src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/.*$/gm, '');
        for (const match of withoutComments.matchAll(/(['"`])((?:\\.|(?!\1)[^\\])*)\1/g)) {
            const literal = match[2];
            assert.doesNotMatch(literal, bannedCopy, `${file} contains banned chart jargon in string literal: ${literal}`);
            if (!literal.includes(';')) continue;
            if (/charset=|text\/csv/i.test(literal)) continue;
            assert.fail(`${file} contains prose semicolon in string literal: ${literal}`);
        }
    }
});
