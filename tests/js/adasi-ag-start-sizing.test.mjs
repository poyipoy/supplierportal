import test from 'node:test';
import assert from 'node:assert/strict';
import { buildAutoSizeStrategy, createAutoSizeScheduler } from '../../resources/js/grid/adasi-ag-autosize.js';

function harness({ now = 1_000 } = {}) {
    const frames = [];
    const clock = { now };
    const viewportEl = { clientWidth: 1200 };
    const options = { rowData: [], rowHeight: 28, pinnedBottomRowData: [] };
    const passes = [];
    const setOptions = [];
    const columns = [{ colId: 'po_number' }, { colId: 'supplier' }].map(({ colId }) => ({ getColId: () => colId, isUserSized: () => false }));
    const api = {
        getGridOption: (key) => options[key],
        setGridOption: (key, value) => setOptions.push([key, value]),
        getAllDisplayedColumns: () => columns,
        autoSizeColumns: ({ colIds }) => passes.push({ colIds, rows: options.rowData.length }),
    };
    const win = {
        document: { fonts: { status: 'loaded' } },
        requestAnimationFrame: (fn) => frames.push(fn),
        cancelAnimationFrame: (id) => { frames[id - 1] = null; },
    };
    const sizer = createAutoSizeScheduler({ getGridApi: () => api, getColumns: () => [], state: { destroyed: false }, viewportEl, win });
    const paint = () => frames.splice(0).forEach((fn) => fn?.());
    return { api, clock, columns, options, paint, passes, setOptions, sizer, viewportEl, win };
}

/** Date.now() is the settle clock; tests move it by hand. */
function withClock(clock, run) {
    const real = Date.now;
    Date.now = () => clock.now;
    try { run(); } finally { Date.now = real; }
}

test('the first rows are fitted before the browser paints and only once', () => {
    const h = harness();
    withClock(h.clock, () => {
        h.sizer.schedule();
        h.options.rowData = [{ id: 1 }, { id: 2 }];
        h.sizer.fitFirstRows();
        assert.deepEqual(h.passes, [{ colIds: ['po_number', 'supplier'], rows: 2 }], 'the pass runs at once, with the rows in place');

        h.paint();
        h.sizer.schedule();
        h.paint();
        assert.equal(h.passes.length, 1, 'a pass with nothing new to measure is left out');
    });
});

test('columns slide again after the first rows are in place', () => {
    const h = harness();
    withClock(h.clock, () => {
        h.options.rowData = [{ id: 1 }];
        h.sizer.fitFirstRows();
        h.sizer.fitFirstRows();
        assert.deepEqual(h.setOptions, [['suppressColumnMoveAnimation', false]]);
    });
});

test('AG Grid skips its own start-up pass only while every width input is unchanged', () => {
    const h = harness();
    const ask = (reason = 'dataChanged') => h.sizer.shouldAutoSizeColumns({ reason, api: h.api, columns: h.columns });
    const changes = {
        'a new row': () => { h.options.rowData = [...h.options.rowData, { id: 9 }]; },
        'a replaced row': () => { h.options.rowData = [{ id: 1 }, ...h.options.rowData.slice(1)]; },
        'another viewport width': () => { h.viewportEl.clientWidth = 900; },
        'another density': () => { h.options.rowHeight = 44; },
        'the web font': () => { h.win.document.fonts.status = 'loading'; },
        'a totals row': () => { h.options.pinnedBottomRowData = [{ cells: { total: '10' } }]; },
        'a hidden column': () => { h.columns.pop(); },
        'a pinned column': () => { h.columns[0].getPinned = () => 'left'; },
        'a sorted column': () => { h.columns[0].getSort = () => 'asc'; },
        'a filtered column': () => { h.columns[0].isFilterActive = () => true; },
    };
    withClock(h.clock, () => {
        h.options.rowData = [{ id: 1 }, { id: 2 }];
        h.sizer.fitFirstRows();
        assert.equal(ask(), false, 'nothing changed since the first rows were fitted');
        Object.entries(changes).forEach(([name, change]) => {
            change();
            assert.equal(ask(), true, `${name} is measured`);
            assert.equal(ask(), false, `${name} is measured once`);
        });
    });
});

test('after the start every pass runs, because an edit changes a cell without replacing its row', () => {
    const h = harness();
    withClock(h.clock, () => {
        h.options.rowData = [{ id: 1 }];
        h.sizer.fitFirstRows();
        h.clock.now += 501;
        assert.equal(h.sizer.shouldAutoSizeColumns({ reason: 'dataChanged', api: h.api }), true);
        h.sizer.schedule();
        h.paint();
        h.sizer.schedule();
        h.paint();
        assert.equal(h.passes.length, 3);
        assert.equal(h.sizer.shouldAutoSizeColumns({ reason: 'viewportChanged', api: h.api }), false, 'scrolling never re-fits columns');
    });
});

test('only grids that hold all their rows hand the decision to the sizer', () => {
    const shouldAutoSizeColumns = () => true;
    assert.equal(buildAutoSizeStrategy({ mode: 'records', shouldAutoSizeColumns }).shouldAutoSizeColumns, shouldAutoSizeColumns);
    assert.equal('shouldAutoSizeColumns' in buildAutoSizeStrategy({ mode: 'infinite', shouldAutoSizeColumns }), false);
    assert.equal('shouldAutoSizeColumns' in buildAutoSizeStrategy({ mode: 'records' }), false);
});
