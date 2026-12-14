import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { EDGE_LOCKED_RESIZE_CLASS, bindEdgeToEdgeColumns, computeTrailingGap } from '../../resources/js/grid/adasi-ag-autosize.js';

const widths = new Map();
const col = (id, width) => ({ getColId: () => id, getActualWidth: () => widths.get(id) ?? width });

function fakeApi({ viewport = 1000, center = [], all = center } = {}) {
    const listeners = new Map();
    const resized = [];
    return {
        resized,
        listeners,
        getHorizontalPixelRange: () => ({ left: 0, right: viewport }),
        getDisplayedCenterColumns: () => center,
        getAllDisplayedColumns: () => all,
        setColumnWidths: (list, finished, source) => {
            resized.push({ list, finished, source });
            list.forEach(({ key, newWidth }) => widths.set(key, newWidth));
        },
        addEventListener: (type, fn) => listeners.set(type, fn),
        removeEventListener: (type) => listeners.delete(type),
        isDestroyed: () => false,
    };
}

function fakeHandle(colId) {
    const classes = new Set();
    return { colId, classList: { add: (c) => classes.add(c), remove: (c) => classes.delete(c), contains: (c) => classes.has(c) } };
}

function fakeRoot(handles) {
    return {
        querySelectorAll(selector) {
            if (selector === `.${EDGE_LOCKED_RESIZE_CLASS}`) return handles.filter((h) => h.classList.contains(EDGE_LOCKED_RESIZE_CLASS));
            const match = selector.match(/col-id="([^"]+)"/);
            return match ? handles.filter((h) => h.colId === match[1]) : [];
        },
    };
}

test('computeTrailingGap is the empty width right of the center columns, never negative', () => {
    widths.clear();
    assert.equal(computeTrailingGap(fakeApi({ viewport: 1000, center: [col('a', 300), col('b', 400)] })), 300);
    assert.equal(computeTrailingGap(fakeApi({ viewport: 500, center: [col('a', 300), col('b', 400)] })), 0);
    assert.equal(computeTrailingGap(fakeApi({ viewport: 0, center: [col('a', 300)] })), 0);
});

test('the last data column absorbs the gap and only its resize handle is locked', () => {
    widths.clear();
    const selection = col('ag-Grid-SelectionColumn', 40);
    const drill = col('__drill', 36);
    const pr = col('pr_number', 200);
    const status = col('status', 150);
    const api = fakeApi({ viewport: 900, center: [pr, status], all: [selection, drill, pr, status] });
    const handles = [fakeHandle('pr_number'), fakeHandle('status')];

    bindEdgeToEdgeColumns({ api, rootEl: fakeRoot(handles), win: null });

    assert.deepEqual(api.resized, [{ list: [{ key: 'status', newWidth: 700 }], finished: true, source: undefined }]);
    assert.equal(computeTrailingGap(api), 0);
    assert.deepEqual(handles.map((h) => h.classList.contains(EDGE_LOCKED_RESIZE_CLASS)), [false, true]);

    // A column move makes pr_number last: the lock follows it and the old handle is released.
    api.getAllDisplayedColumns = () => [selection, drill, status, pr];
    api.getDisplayedCenterColumns = () => [status, pr];
    api.listeners.get('displayedColumnsChanged')({ type: 'displayedColumnsChanged' });
    assert.deepEqual(handles.map((h) => h.classList.contains(EDGE_LOCKED_RESIZE_CLASS)), [true, false]);
});

test('mid-drag resize events are ignored and overflowing columns are left alone', () => {
    widths.clear();
    const api = fakeApi({ viewport: 400, center: [col('a', 300), col('b', 300)] });
    bindEdgeToEdgeColumns({ api, rootEl: fakeRoot([]), win: null });
    assert.equal(api.resized.length, 0);
    api.listeners.get('columnResized')({ type: 'columnResized', finished: false });
    assert.equal(api.resized.length, 0);
});

test('a grid api without events (tests, mocks) gets a no-op binding', () => {
    assert.equal(typeof bindEdgeToEdgeColumns({ api: {} }), 'function');
});

test('grid boot wires edge-to-edge columns and the stylesheet hides the locked handle', () => {
    const grid = readFileSync(new URL('../../resources/js/grid/adasi-ag-grid.js', import.meta.url), 'utf8');
    const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    assert.match(grid, /bindEdgeToEdgeColumns\(\{ api: gridApi, rootEl: viewportEl, win \}\)/);
    assert.match(css, /\.ui-ag-grid \.ag-header-cell-resize\.ui-ag-resize--edge-locked \{\s*display: none !important;/);
});
