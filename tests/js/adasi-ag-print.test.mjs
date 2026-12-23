import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    BUILT_IN_PRINT_DEFAULTS,
    buildListReportPayload,
    cellText,
    choiceTemplate,
    mergePdfDocuments,
    printableColumns,
    resolvePrintableDocuments,
    sortPrintRows,
} from '../../resources/js/grid/adasi-ag-print.js';
import { classifyRowCommands } from '../../resources/js/grid/adasi-ag-row-commands.js';
import { getPrintJob, putPrintJob } from '../../resources/js/print-job-store.js';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const win = { location: { href: 'https://portal.test/v2/list', origin: 'https://portal.test' } };

const column = (colId, headerName, cellClass = '') => ({
    getColId: () => colId,
    getColDef: () => ({ field: colId, headerName, cellClass }),
});

test('choiceTemplate follows the Laravel trans_choice subset used in lang/*/table.php', () => {
    const template = '{1} :count record selected|[2,*] :count records selected';
    assert.equal(choiceTemplate(template, 1), ':count record selected');
    assert.equal(choiceTemplate(template, 7), ':count records selected');
});

test('cellText prints exactly what the grid shows, including stacked subtitles', () => {
    const row = { cells: { po: { raw: 'PO/1', formatted: 'PO/1', subtitle: 'Supplier A' }, qty: { raw: 3, formatted: '3.00' } }, plain: 'x' };
    assert.equal(cellText(row, 'po'), 'PO/1\nSupplier A');
    assert.equal(cellText(row, 'qty'), '3.00');
    assert.equal(cellText(row, 'plain'), 'x');
    assert.equal(cellText(row, 'missing'), '');
});

test('sortPrintRows sorts numerically on raw values and respects direction', () => {
    const rows = [{ cells: { amt: { raw: '10' } } }, { cells: { amt: { raw: '2' } } }, { cells: { amt: { raw: '33' } } }];
    assert.deepEqual(sortPrintRows(rows, 'amt', 'asc').map((r) => r.cells.amt.raw), ['2', '10', '33']);
    assert.deepEqual(sortPrintRows(rows, 'amt', 'desc').map((r) => r.cells.amt.raw), ['33', '10', '2']);
    assert.deepEqual(sortPrintRows(rows, '', 'desc'), rows, 'grid order is kept without a sort column');
});

test('printableColumns drops checkbox, drill and actions columns and right-aligns numeric cells', () => {
    const api = {
        getAllDisplayedColumns: () => [column('ag-Grid-SelectionColumn', ''), column('__drill', ''), column('pr_number', 'PR Number'), column('amount', 'Amount', 'ui-ag-cell--numeric ui-tabular-nums')],
        getColumns: () => [column('pr_number', 'PR Number'), column('hidden_col', 'Hidden'), column('actions', 'Actions')],
    };
    assert.deepEqual(printableColumns(api, 'visible').map((c) => [c.field, c.align]), [['pr_number', 'left'], ['amount', 'right']]);
    assert.deepEqual(printableColumns(api, 'all').map((c) => c.field), ['pr_number', 'hidden_col']);
});

test('buildListReportPayload matches the PrintListReportRequest contract', () => {
    const rows = [{ cells: { a: { raw: 'B', formatted: 'B' } } }, { cells: { a: { raw: 'A', formatted: 'A' } } }];
    const payload = buildListReportPayload({
        rows,
        columns: [{ field: 'a', label: 'Col A', align: 'left' }],
        options: { ...BUILT_IN_PRINT_DEFAULTS, sort_by: 'a', header_text: false, header_text_value: 'ignored' },
        title: 'Purchase Requisitions',
    });
    assert.deepEqual(payload, {
        title: 'Purchase Requisitions',
        paper: 'a4',
        orientation: 'portrait',
        header_text: null,
        lines: true,
        columns: [{ label: 'Col A', align: 'left' }],
        rows: [['A'], ['B']],
    });
});

test('documents print only when every checked row has a same-origin server print action', () => {
    const row = (url) => ({ id: url || 'none', actions: url ? [{ key: 'print_pdf', label: 'Print', url, method: 'GET' }] : [] });
    const all = resolvePrintableDocuments([row('/po/1/pdf'), row('https://portal.test/po/2/pdf')], { classify: classifyRowCommands, win });
    assert.equal(all.all, true);
    assert.deepEqual(all.urls, ['/po/1/pdf', 'https://portal.test/po/2/pdf']);

    const partial = resolvePrintableDocuments([row('/po/1/pdf'), row(null)], { classify: classifyRowCommands, win });
    assert.deepEqual([partial.all, partial.any], [false, true]);

    const foreign = resolvePrintableDocuments([row('https://evil.test/x.pdf')], { classify: classifyRowCommands, win });
    assert.deepEqual([foreign.all, foreign.any], [false, false], 'cross-origin print URLs are never fetched');
});

test('mergePdfDocuments returns a single PDF untouched and merges several pages in order', async () => {
    const single = new Uint8Array([37, 80, 68, 70]).buffer;
    assert.deepEqual(Array.from(await mergePdfDocuments([single])), [37, 80, 68, 70]);

    const added = [];
    const fakeLib = {
        PDFDocument: {
            create: async () => ({
                copyPages: async (src) => src.pages,
                addPage: (page) => added.push(page),
                setTitle: (title) => added.push(`title:${title}`),
                save: async () => new Uint8Array([1]),
            }),
            load: async (buffer) => ({ pages: [`p${buffer}`], getPageIndices: () => [0] }),
        },
    };
    await mergePdfDocuments(['a', 'b'], { title: 'PO' }, async () => fakeLib);
    assert.deepEqual(added, ['pa', 'pb', 'title:PO']);
});

test('print jobs live on the top window and are readable from a sibling frame or the opener', () => {
    const top = { Map, Object, Blob, document: {}, location: { origin: 'https://portal.test' } };
    top.top = top;
    const gridFrame = { top, crypto: globalThis.crypto, location: { origin: 'https://portal.test' } };
    const previewFrame = { top, location: { origin: 'https://portal.test' } };

    const id = putPrintJob(gridFrame, new Uint8Array([37, 80]), { title: 'PR', filename: 'pr.pdf' });
    assert.match(id, /^[a-f0-9]{32}$/);
    assert.equal(getPrintJob(previewFrame, id)?.filename, 'pr.pdf');
    assert.equal(getPrintJob(previewFrame, 'deadbeef'), null, 'malformed ids are ignored');
    assert.equal(getPrintJob({ top: {}, opener: gridFrame, location: { origin: 'https://portal.test' } }, id)?.title, 'PR');

    for (let i = 0; i < 10; i += 1) putPrintJob(gridFrame, new Uint8Array([i]));
    assert.equal(getPrintJob(previewFrame, id), null, 'old jobs are evicted');
});

test('print dialog markup, lazy preview module and native-print removal stay wired', () => {
    const grid = read('resources/views/components/ui/ag-grid.blade.php');
    const dialog = read('resources/views/components/ui/ag-grid-print-dialog.blade.php');
    const rowCommands = read('resources/js/grid/adasi-ag-row-commands.js');
    const printJs = read('resources/js/grid/adasi-ag-print.js');
    const app = read('resources/js/app.js');

    assert.match(grid, /aria-haspopup="dialog"\s+aria-controls="\{\{ \$resolvedId \}\}-print"/);
    assert.match(grid, /<x-ui\.ag-grid-print-dialog/);
    assert.match(dialog, /aria-labelledby="\{\{ \$titleId \}\}"/);
    assert.match(dialog, /data-print-action="print"/);
    assert.match(dialog, /data-print-action="preview"/);
    assert.match(dialog, /data-print-defaults="save"/);
    assert.doesNotMatch(rowCommands, /win\.print\(\)/, 'the toolbar never opens the browser print dialog');
    assert.doesNotMatch(rowCommands, /['"]_blank['"]/, 'row commands use same-tab preview/download instead of opening new browser tabs for portal docs');
    assert.doesNotMatch(printJs, /win\.open\(/, 'ag-print never opens a new browser window or tab outside workspace shell');
    assert.doesNotMatch(printJs.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, ''), /innerHTML|outerHTML|insertAdjacentHTML|document\.write/);
    assert.ok(printJs.split('\n').length < 800);
    assert.match(app, /hasMarker\('\[data-print-preview\]'\)\) import\('\.\/print-preview'\)/);
    assert.doesNotMatch(app, /^import[^\n]*'\.\/print-preview'/m);
});
