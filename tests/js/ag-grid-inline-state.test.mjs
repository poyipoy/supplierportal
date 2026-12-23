import test from 'node:test';
import assert from 'node:assert/strict';
import { createInlineStateStore } from '../../resources/js/grid/adasi-ag-inline-state.js';

const columns = [
    { field: 'name', headerName: 'Name', inline: { editable: true, editor: 'text', required: true, nullable: false } },
    { field: 'notes', headerName: 'Notes', inline: { editable: true, editor: 'text', required: false, nullable: true } },
    {
        field: 'status',
        headerName: 'Status',
        inline: {
            editable: true,
            editor: 'select',
            options: [
                { value: 'active', label: 'Active', tone: 'success' },
                { value: 'inactive', label: 'Inactive', tone: 'neutral' },
            ],
        },
    },
    { field: 'code', headerName: 'Code' },
];

const row1 = {
    id: 'r1',
    cells: {
        name: { type: 'text', raw: 'Dept Alpha', formatted: 'Dept Alpha' },
        notes: { type: 'text', raw: null, formatted: '—' },
        status: { type: 'status', raw: 'active', formatted: 'Active', tone: 'success' },
    },
    meta: {
        inline: {
            editable: true,
            version: 'ver-r1-1',
            values: { name: 'Dept Alpha', notes: null, status: 'active' },
            disabled_fields: ['status'],
        },
    },
};

const row2 = {
    id: 'r2',
    cells: {
        name: { type: 'text', raw: 'Locked Row', formatted: 'Locked Row' },
        notes: { type: 'text', raw: 'Keep', formatted: 'Keep' },
        status: { type: 'status', raw: 'inactive', formatted: 'Inactive', tone: 'neutral' },
    },
    meta: {
        inline: {
            editable: false,
            version: 'ver-r2-1',
            values: { name: 'Locked Row', notes: 'Keep', status: 'inactive' },
        },
    },
};

test('inline state tracks edits, enforces disabled fields/rows, and clears dirty when reverted back to baseline', () => {
    const store = createInlineStateStore({ columns });
    store.hydrateRows([row1, row2]);

    assert.equal(store.isCellEditable('r1', 'name'), true);
    assert.equal(store.isCellEditable('r1', 'status'), false);
    assert.equal(store.isCellEditable('r1', 'code'), false);
    assert.equal(store.isCellEditable('r2', 'name'), false);
    assert.equal(store.isDirty(), false);

    // Null baseline vs empty string on nullable column is clean (no false positive).
    store.stageCell('r1', 'notes', '   ');
    assert.equal(store.isDirty(), false);

    // Edit and edit back to baseline clears dirty flag cleanly.
    store.stageCell('r1', 'name', 'Dept Beta');
    assert.equal(store.isDirty(), true);
    assert.equal(store.isCellDirty('r1', 'name'), true);
    assert.equal(store.getValue('r1', 'name'), 'Dept Beta');

    store.stageCell('r1', 'name', '  Dept Alpha  ');
    assert.equal(store.isDirty(), false);
    assert.equal(store.isCellDirty('r1', 'name'), false);

    // Non-editable field ignores stageCell.
    store.stageCell('r1', 'status', 'inactive');
    assert.equal(store.isDirty(), false);
});

test('inline state builds minimal batch payloads and separates saved rows from validation/conflict errors', () => {
    const store = createInlineStateStore({ columns });
    const rowEditable2 = {
        ...row2,
        meta: { inline: { editable: true, version: 'ver-r2-1', values: { name: 'Dept 2', notes: 'Keep', status: 'inactive' } } },
    };
    const rowEditable3 = {
        id: 'r3',
        cells: { name: { raw: 'Dept 3' }, notes: { raw: null }, status: { raw: 'active' } },
        meta: { inline: { editable: true, version: 'ver-r3-1', values: { name: 'Dept 3', notes: null, status: 'active' } } },
    };

    store.hydrateRows([{ ...row1, meta: { inline: { editable: true, version: 'ver-r1-1', values: { name: 'Dept Alpha', notes: null, status: 'active' } } } }, rowEditable2, rowEditable3]);
    store.stageCell('r1', 'name', 'Dept Alpha New');
    store.stageCell('r2', 'name', 'Duplicate Name');
    store.stageCell('r3', 'status', 'inactive');

    const payload = store.buildBatchPayload();
    assert.equal(payload.rows.length, 3);
    assert.deepEqual(payload.rows[0], { id: 'r1', version: 'ver-r1-1', changes: { name: 'Dept Alpha New' } });

    const serverCurrentR3 = {
        id: 'r3',
        cells: { name: { raw: 'Dept 3 Updated' }, notes: { raw: null }, status: { raw: 'active' } },
        meta: { inline: { editable: true, version: 'ver-r3-2', values: { name: 'Dept 3 Updated', notes: null, status: 'active' } } },
    };

    const summary = store.applyBatchResponse({
        results: [
            {
                id: 'r1',
                status: 'saved',
                row: {
                    id: 'r1',
                    cells: { name: { raw: 'Dept Alpha New' }, notes: { raw: null }, status: { raw: 'active' } },
                    meta: { inline: { editable: true, version: 'ver-r1-2', values: { name: 'Dept Alpha New', notes: null, status: 'active' } } },
                },
            },
            {
                id: 'r2',
                status: 'validation_error',
                errors: { name: ['Name already taken.'] },
                message: 'Name already taken.',
            },
            {
                id: 'r3',
                status: 'conflict',
                message: 'Row changed on server.',
                current_row: serverCurrentR3,
            },
        ],
    });

    assert.equal(summary.saved, 1);
    assert.equal(summary.failed, 2);
    assert.equal(summary.conflicts, 1);
    assert.deepEqual(summary.firstErrorTarget, { rowId: 'r2', colKey: 'name' });

    // r1 was cleaned and updated to server version ver-r1-2.
    assert.equal(store.isRowDirty('r1'), false);
    assert.equal(store.getBaseline('r1')?.version, 'ver-r1-2');

    // r2 and r3 remain dirty with mapped errors.
    assert.equal(store.getCellError('r2', 'name'), 'Name already taken.');
    assert.equal(store.getRowErrors('r3')?.type, 'conflict');

    // Editing r2 clears its validation error banner/field highlight.
    store.stageCell('r2', 'name', 'Unique Dept 2');
    assert.equal(store.getCellError('r2', 'name'), null);

    // Reloading r3 from server discards r3 draft cleanly and hydrates version ver-r3-2.
    const accepted = store.acceptServerRow('r3');
    assert.equal(accepted?.id, 'r3');
    assert.equal(store.isRowDirty('r3'), false);
    assert.equal(store.getBaseline('r3')?.version, 'ver-r3-2');
    assert.equal(store.getValue('r3', 'name'), 'Dept 3 Updated');
});

