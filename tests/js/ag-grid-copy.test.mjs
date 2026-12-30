import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    buildSelectedRowsTsv,
    createGridCopyController,
    hasActiveTextSelection,
    neutralizeSpreadsheetFormula,
    readCellCopyText,
} from '../../resources/js/grid/adasi-ag-copy.js';

function fakeCell({ primary = null, subtitle = null, text = '', inlineEditing = false } = {}) {
    const classes = new Set(['ag-cell']);
    if (inlineEditing) classes.add('ag-cell-inline-editing');
    const primaryEl = primary === null ? null : { textContent: primary };
    const subtitleEl = subtitle === null ? null : { textContent: subtitle };
    return {
        classList: { contains: (name) => classes.has(name) },
        textContent: text || `${primary ?? ''}${subtitle ?? ''}`,
        querySelector(sel) {
            if (sel === '.ui-ag-cell__primary') return primaryEl;
            if (sel === '.ui-ag-cell__subtitle') return subtitleEl;
            return null;
        },
        closest() { return null; },
    };
}

function createHarness({ selectionText = '', clipboard = 'ok' } = {}) {
    const listeners = new Map();
    const written = [];
    const toasts = [];
    const announced = [];
    const el = (name) => ({
        addEventListener(type, fn) { listeners.set(`${name}:${type}`, fn); },
    });
    const container = el('container');
    const viewportEl = el('viewport');
    const win = {
        getSelection: () => ({ isCollapsed: selectionText === '', toString: () => selectionText }),
        navigator: {
            clipboard: clipboard === 'ok'
                ? { writeText: async (text) => { written.push(text); } }
                : { writeText: async () => { throw new Error('denied'); } },
        },
        AdasiToast: {
            success(msg) { toasts.push(['success', msg]); },
            error(msg) { toasts.push(['error', msg]); },
        },
    };
    const gridApi = {
        getAllDisplayedColumns: () => [
            { getColId: () => 'ag-Grid-SelectionColumn', getColDef: () => ({}) },
            { getColId: () => '__drill', getColDef: () => ({}) },
            { getColId: () => 'po_number', getColDef: () => ({ field: 'po_number', headerName: 'PO No' }) },
            { getColId: () => 'supplier', getColDef: () => ({ field: 'supplier', headerName: 'Supplier' }) },
            { getColId: () => 'actions', getColDef: () => ({ field: 'actions', headerName: 'Action' }) },
        ],
    };
    const ctrl = createGridCopyController({
        container,
        viewportEl,
        doc: {},
        win,
        i18n: { toolbar: { copied_cell: 'Copied.', copied_rows: ':count row(s) copied.', copy_select_rows: 'Check a row.', copy_failed: 'Copy failed.' } },
        getGridApi: () => gridApi,
        announce: (msg) => announced.push(msg),
        listen: (target, type, fn) => target.addEventListener(type, fn),
    });
    const fire = (name, type, event) => listeners.get(`${name}:${type}`)(event);
    const keyEvent = (overrides) => ({
        key: 'c', ctrlKey: true, shiftKey: false, altKey: false, metaKey: false, defaultPrevented: false,
        prevented: false,
        preventDefault() { this.prevented = true; },
        ...overrides,
    });
    return { ctrl, fire, keyEvent, written, toasts, announced };
}

const flush = () => new Promise((resolve) => setImmediate(resolve));

test('readCellCopyText returns only the primary text and ignores subtitle and the empty placeholder', () => {
    assert.equal(readCellCopyText(fakeCell({ primary: ' PO-2026-0001 ', subtitle: 'Draft' })), 'PO-2026-0001');
    assert.equal(readCellCopyText(fakeCell({ text: 'Rp 1.500.000' })), 'Rp 1.500.000');
    assert.equal(readCellCopyText(fakeCell({ text: 'Open Draft', subtitle: 'Draft' })), 'Open');
    assert.equal(readCellCopyText(fakeCell({ primary: '—' })), '');
    assert.equal(readCellCopyText(null), '');
});

test('neutralizeSpreadsheetFormula quotes formula-looking text but keeps plain numbers', () => {
    assert.equal(neutralizeSpreadsheetFormula('=SUM(A1)'), "'=SUM(A1)");
    assert.equal(neutralizeSpreadsheetFormula('@cmd'), "'@cmd");
    assert.equal(neutralizeSpreadsheetFormula('-cmd|x'), "'-cmd|x");
    assert.equal(neutralizeSpreadsheetFormula('-1.250,50'), '-1.250,50');
    assert.equal(neutralizeSpreadsheetFormula('+62 21'), '+62 21');
    assert.equal(neutralizeSpreadsheetFormula('PO-1'), 'PO-1');
});

test('buildSelectedRowsTsv emits header and displayed values on one line per row', () => {
    const columns = [{ field: 'po_number', header: 'PO No' }, { field: 'supplier', header: 'Supplier' }];
    const rows = [
        { id: '1', cells: { po_number: { type: 'link', raw: 'PO-1', formatted: 'PO-1' }, supplier: { type: 'text', formatted: 'PT\tA\nB', subtitle: 'x' } } },
        { id: '2', cells: { po_number: { type: 'link', raw: 'PO-2', formatted: 'PO-2' }, supplier: { type: 'text', formatted: '=HYPERLINK("x")' } } },
        { id: '3', supplier: 'Direct' },
    ];
    assert.equal(
        buildSelectedRowsTsv({ columns, rows }),
        ['PO No\tSupplier', 'PO-1\tPT A B', 'PO-2\t\'=HYPERLINK("x")', '\tDirect'].join('\r\n'),
    );
    assert.equal(buildSelectedRowsTsv({ columns, rows: [] }), '');
});

test('hasActiveTextSelection is true only for a non-collapsed, non-empty selection', () => {
    assert.equal(hasActiveTextSelection({ getSelection: () => ({ isCollapsed: false, toString: () => 'PO-1' }) }), true);
    assert.equal(hasActiveTextSelection({ getSelection: () => ({ isCollapsed: true, toString: () => '' }) }), false);
    assert.equal(hasActiveTextSelection({}), false);
});

test('Ctrl+C on a focused cell copies its primary text and shows feedback', async () => {
    const h = createHarness();
    const event = h.keyEvent({ target: fakeCell({ primary: 'PO-77', subtitle: 'sub' }) });
    h.fire('viewport', 'keydown', event);
    await flush();
    assert.equal(event.prevented, true);
    assert.deepEqual(h.written, ['PO-77']);
    assert.deepEqual(h.toasts, [['success', 'Copied.']]);
    assert.deepEqual(h.announced, ['Copied.']);
});

test('Ctrl+C leaves native copy alone for selected text, inline editing, empty cells and Ctrl+Shift', async () => {
    const withSelection = createHarness({ selectionText: 'PO' });
    const e1 = withSelection.keyEvent({ target: fakeCell({ primary: 'PO-77' }) });
    withSelection.fire('viewport', 'keydown', e1);
    assert.equal(e1.prevented, false);

    const h = createHarness();
    const editing = h.keyEvent({ target: fakeCell({ primary: 'PO-77', inlineEditing: true }) });
    h.fire('viewport', 'keydown', editing);
    const empty = h.keyEvent({ target: fakeCell({ primary: '—' }) });
    h.fire('viewport', 'keydown', empty);
    const shifted = h.keyEvent({ shiftKey: true, target: fakeCell({ primary: 'PO-77' }) });
    h.fire('viewport', 'keydown', shifted);
    const notCell = h.keyEvent({ target: { classList: { contains: () => false } } });
    h.fire('viewport', 'keydown', notCell);
    await flush();
    assert.deepEqual([editing.prevented, empty.prevented, shifted.prevented, notCell.prevented], [false, false, false, false]);
    assert.deepEqual(h.written, []);
});

test('Ctrl+Shift+C copies checked rows as TSV without checkbox, drill and actions columns', async () => {
    const h = createHarness();
    h.fire('container', 'adasi:ag-grid:selection-change', {
        detail: { selectedRows: [{ id: '1', cells: { po_number: { formatted: 'PO-1' }, supplier: { formatted: 'ACME' } } }] },
    });
    const event = h.keyEvent({ shiftKey: true, key: 'C', target: { closest: () => null } });
    h.fire('container', 'keydown', event);
    await flush();
    assert.equal(event.prevented, true);
    assert.deepEqual(h.written, ['PO No\tSupplier\r\nPO-1\tACME']);
    assert.deepEqual(h.toasts, [['success', '1 row(s) copied.']]);
});

test('copying checked rows without a selection or inside a form field does nothing harmful', async () => {
    const h = createHarness();
    assert.equal(await h.ctrl.copySelectedRows(), false);
    assert.deepEqual(h.toasts, [['error', 'Check a row.']]);

    const inField = h.keyEvent({ shiftKey: true, target: { closest: () => ({}) } });
    h.fire('container', 'keydown', inField);
    assert.equal(inField.prevented, false);
});

test('clipboard failure is reported as an error and never as success', async () => {
    const h = createHarness({ clipboard: 'denied' });
    const event = h.keyEvent({ target: fakeCell({ primary: 'PO-1' }) });
    h.fire('viewport', 'keydown', event);
    await flush();
    assert.deepEqual(h.toasts, [['error', 'Copy failed.']]);
});

test('grid runtime enables cell text selection and no longer opens rows on double-click', () => {
    const grid = readFileSync(new URL('../../resources/js/grid/adasi-ag-grid.js', import.meta.url), 'utf8');
    const rowCommands = readFileSync(new URL('../../resources/js/grid/adasi-ag-row-commands.js', import.meta.url), 'utf8');
    assert.match(grid, /enableCellTextSelection:\s*true/);
    assert.match(grid, /hasActiveTextSelection\(win\)/);
    assert.match(grid, /createGridCopyController\(/);
    assert.doesNotMatch(rowCommands, /'dblclick'/);
});
