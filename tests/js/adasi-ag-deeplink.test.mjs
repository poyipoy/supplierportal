import test from 'node:test';
import assert from 'node:assert/strict';
import { applyInitialGridFilters, sanitizeInitialFilters } from '../../resources/js/grid/adasi-ag-deeplink.js';
import { gridFiltersToAgFilterModel } from '../../resources/js/grid/adasi-ag-personalize-state.js';

const meta = {
    status: { field: 'status', type: 'status', filter: 'select' },
    estimated_arrival: { field: 'estimated_arrival', type: 'date', filter: 'date' },
    actions: { field: 'actions', type: 'actions', filter: false },
    created_at: { field: 'created_at', type: 'datetime' },
};

test('only filterable columns with a known operator and a value survive', () => {
    assert.equal(sanitizeInitialFilters([], meta), null, 'PHP renders an empty array for no filters');
    assert.equal(sanitizeInitialFilters(null, meta), null);
    assert.deepEqual(sanitizeInitialFilters({
        status: { op: 'eq', val: ' waiting_qc ' },
        estimated_arrival: { op: 'between', val: '2026-01-01' },
        actions: { op: 'eq', val: 'x' },
        created_at: { op: 'eq', val: '2026-01-01' },
        unknown: { op: 'eq', val: 'x' },
    }, meta), { status: { op: 'eq', val: 'waiting_qc' } });
    assert.equal(sanitizeInitialFilters({ status: { op: 'drop table', val: 'x' } }, meta), null);
    assert.equal(sanitizeInitialFilters({ status: { op: 'eq', val: '   ' } }, meta), null);
    assert.deepEqual(sanitizeInitialFilters({ status: { op: 'in', values: ['active', '', null] } }, meta), { status: { op: 'in', values: ['active'] } });
});

function fakeGrid({ qbeVisible = false, savedFilters = {} } = {}) {
    const calls = { model: undefined, qbe: [], chips: 0, applying: [] };
    const state = { filters: { ...savedFilters }, page: 3, qbeVisible, destroyed: false };
    return {
        calls,
        state,
        args: {
            state,
            getGridApi: () => ({ setFilterModel: (model) => { calls.model = model; } }),
            columnMetaMap: meta,
            setQbeVisible: (visible, opts) => { calls.qbe.push([visible, opts]); state.qbeVisible = visible; },
            syncQbeChips: () => { calls.chips += 1; },
            setApplyingView: (flag) => { calls.applying.push(flag); },
            loadConverter: async () => ({ gridFiltersToAgFilterModel }),
        },
    };
}

test('a deep link replaces the saved view filters, opens the filter row and is not a layout change', async () => {
    const g = fakeGrid({ savedFilters: { estimated_arrival: { op: 'gte', val: '2026-01-01' } } });
    await applyInitialGridFilters({ ...g.args, filters: { status: { op: 'eq', val: 'waiting_qc' } } });

    assert.deepEqual(g.state.filters, { status: { op: 'eq', val: 'waiting_qc' } });
    assert.equal(g.state.page, 1);
    assert.deepEqual(g.calls.qbe, [[true, { silent: true }]]);
    assert.deepEqual(g.calls.model, { status: { filterType: 'text', type: 'equals', filter: 'waiting_qc' } });
    assert.equal(g.calls.chips, 1);
    assert.deepEqual(g.calls.applying, [true, false], 'applied under the view-state guard so no dirty cache is written');
});

test('nothing happens without filters or after the grid was destroyed', async () => {
    const g = fakeGrid({ savedFilters: { status: { op: 'eq', val: 'active' } } });
    await applyInitialGridFilters({ ...g.args, filters: null });
    g.state.destroyed = true;
    await applyInitialGridFilters({ ...g.args, filters: { status: { op: 'eq', val: 'completed' } } });
    assert.deepEqual(g.state.filters, { status: { op: 'eq', val: 'active' } });
    assert.equal(g.calls.model, undefined);
});
