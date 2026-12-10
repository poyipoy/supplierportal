import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

import {
    MAX_LOCAL_IN_VALUES,
    compareDecimalStrings,
    filterAndSortLocalRows,
    matchesCriterion,
    sortLocalRows,
} from '../../resources/js/grid/adasi-ag-local-match.js';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const fixture = JSON.parse(readFileSync(join(root, 'tests', 'fixtures', 'grid', 'qbe-parity-cases.json'), 'utf8'));

const columns = [
    { field: 'name', type: 'text', searchable: true, filter: true },
    { field: 'code', type: 'text', searchable: true, filter: true },
    { field: 'qty', type: 'number', filter: true },
    { field: 'due_date', type: 'date', filter: true },
    { field: 'created_at', type: 'datetime', filter: true },
    { field: 'status', type: 'status', filter: true, allowedValues: ['open', 'closed', 'draft'] },
    { field: 'is_active', type: 'boolean', filter: true },
];
const columnMetaMap = Object.fromEntries(columns.map((c) => [c.field, c]));

const rows = fixture.rows.map((r) => ({
    id: r.id,
    cells: {
        name: { type: 'text', raw: r.name, formatted: r.name ?? '—' },
        code: { type: 'text', raw: r.code, formatted: r.code ?? '—' },
        qty: { type: 'number', raw: r.qty, formatted: r.qty ?? '—' },
        due_date: { type: 'date', raw: r.due_date, formatted: r.due_date ?? '—' },
        created_at: { type: 'datetime', raw: r.created_at, formatted: r.created_at ?? '—' },
        status: { type: 'status', raw: r.status, label: r.status ?? '—', tone: 'neutral' },
        is_active: { type: 'boolean', raw: r.is_active, formatted: String(r.is_active ?? '') },
    },
}));

test('shared QBE parity fixture matches every case in local matcher', () => {
    for (const tc of fixture.cases) {
        const result = filterAndSortLocalRows(rows, {
            search: tc.search || '',
            filters: tc.filters || {},
            sort: tc.sort || [],
            columns,
            columnMetaMap,
            locale: 'en',
            businessTimezone: fixture.business_timezone,
        });
        assert.deepEqual(
            result.map((r) => r.id),
            tc.expected,
            `Mismatch on parity case "${tc.name}"`,
        );
    }
});

test('exact decimal comparison avoids IEEE-754 float precision drift on large IDR values', () => {
    assert.equal(compareDecimalStrings('9007199254740993.00', '9007199254740992.00'), 1);
    assert.equal(compareDecimalStrings('-0.00', '0'), 0);
    assert.equal(compareDecimalStrings('-10.5', '-2.5'), -1);
    assert.equal(compareDecimalStrings('10.5000', '10.5'), 0);
});

test('in operator enforces 50-value ceiling and reads cell raw values only', () => {
    const values = Array.from({ length: 60 }, (_, i) => `v${i + 1}`);
    assert.equal(MAX_LOCAL_IN_VALUES, 50);
    assert.equal(matchesCriterion('v50', { op: 'in', values }, { type: 'text' }), true);
    assert.equal(matchesCriterion('v51', { op: 'in', values }, { type: 'text' }), false);
});

test('stable sort caps at 3 keys, uses Intl.Collator numeric ordering, and preserves SSR order on ties', () => {
    const sample = [
        { id: 'a', cells: { grp: { raw: 'g1' }, code: { raw: 'ITEM-10' } } },
        { id: 'b', cells: { grp: { raw: 'g1' }, code: { raw: 'ITEM-2' } } },
        { id: 'c', cells: { grp: { raw: 'g1' }, code: { raw: 'ITEM-2' } } },
    ];
    const sorted = sortLocalRows(sample, [
        { col: 'grp', dir: 'asc' },
        { col: 'code', dir: 'asc' },
    ], {
        columnMetaMap: { grp: { type: 'text' }, code: { type: 'text' } },
        locale: 'en',
    });
    assert.deepEqual(sorted.map((r) => r.id), ['b', 'c', 'a']);
});

test('status columns with explicit filter: "text" support text QBE operators while filter: "select" uses enum matching', () => {
    assert.equal(
        matchesCriterion('PENDING_VERIFICATION', { op: 'contains', val: 'verif' }, { type: 'status', filter: 'text' }),
        true,
    );
    assert.equal(
        matchesCriterion('VERIFIED', { op: 'starts', val: 'pend' }, { type: 'status', filter: 'text' }),
        false,
    );
    assert.equal(
        matchesCriterion('active', { op: 'eq', val: 'active' }, { type: 'text', filter: 'select' }),
        true,
    );
    assert.equal(
        matchesCriterion('active', { op: 'eq', val: 'inactive' }, { type: 'text', filter: 'select' }),
        false,
    );
});
