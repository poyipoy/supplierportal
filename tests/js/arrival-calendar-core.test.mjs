import test from 'node:test';
import assert from 'node:assert/strict';

import {
    DEFAULT_INSPECTOR_WIDTH,
    MAX_INSPECTOR_WIDTH,
    MAX_VISIBLE_CELL_CHIPS,
    MIN_INSPECTOR_WIDTH,
    addDaysIso,
    clampInspectorWidth,
    computeMonthCounts,
    countEntryCategories,
    effectiveInspectorMaxWidth,
    filterDayEntries,
    findAdjacentActiveDay,
    findNearestActiveDay,
    formatDayTotal,
    formatTemplate,
    groupDayEntries,
    isIsoDate,
    normalizeEntryKind,
    normalizeFilterState,
    resolveInitialSelectedDay,
    safeHref,
} from '../../resources/js/arrival-calendar-core.js';

const sampleDays = {
    '2026-12-02': [
        { kind: 'shipment_estimate', category: 'shipment', stage: 'estimated', number: 'SHP/11/2026/004', supplier: 'PT. Krakatau Steel Intl', superseded: false },
        { kind: 'shipment_estimate', category: 'shipment', stage: 'estimated', number: 'SHP/11/2026/017', supplier: 'PT. Supplier Satu', superseded: false },
        { kind: 'po_estimate', category: 'po', stage: 'estimated', number: 'PO/11/2026/012', supplier: 'PT. Supplier Satu', superseded: true },
    ],
    '2026-12-08': [
        { kind: 'shipment_arrival', category: 'shipment', stage: 'arrived', number: 'SHP/11/2026/001', supplier: 'PT. Nippon Steel Trading', superseded: false },
        { kind: 'po_arrival', category: 'po', stage: 'arrived', number: 'PO/11/2026/002', supplier: 'PT. Posco Indonesia', superseded: false },
        { kind: 'shipment_estimate', category: 'shipment', stage: 'estimated', number: 'SHP/11/2026/005', supplier: 'PT. Nippon Steel Trading', superseded: false },
        { kind: 'po_estimate', category: 'po', stage: 'estimated', number: 'PO/11/2026/004', supplier: 'PT. Nippon Steel Trading', superseded: false },
    ],
    '2026-12-12': [
        { kind: 'po_estimate', category: 'po', stage: 'estimated', number: 'PO/11/2026/021', supplier: 'PT. Posco Indonesia', superseded: true },
    ],
};

test('normalizeFilterState validates allowed kinds and coerces hideSuperseded', () => {
    assert.deepEqual(normalizeFilterState(), { kind: 'all', hideSuperseded: false });
    assert.deepEqual(normalizeFilterState({ kind: 'shipment', hideSuperseded: 1 }), { kind: 'shipment', hideSuperseded: true });
    assert.deepEqual(normalizeFilterState({ kind: 'bogus', hideSuperseded: false }), { kind: 'all', hideSuperseded: false });
});

test('filterDayEntries filters by kind, superseded flag, and local number/supplier query without mutating input', () => {
    const original = sampleDays['2026-12-02'];
    const snapshot = structuredClone(original);

    assert.equal(filterDayEntries(original, { kind: 'all', hideSuperseded: false }).length, 3);
    assert.equal(filterDayEntries(original, { kind: 'shipment', hideSuperseded: false }).length, 2);
    assert.equal(filterDayEntries(original, { kind: 'po', hideSuperseded: false }).length, 1);
    assert.equal(filterDayEntries(original, { kind: 'all', hideSuperseded: true }).length, 2);
    assert.equal(filterDayEntries(original, { kind: 'po', hideSuperseded: true }).length, 0);

    const bySupplier = filterDayEntries(original, { kind: 'all', query: 'krakatau' });
    assert.deepEqual(bySupplier.map((e) => e.number), ['SHP/11/2026/004']);

    const byNumber = filterDayEntries(original, { kind: 'all', query: '012' });
    assert.deepEqual(byNumber.map((e) => e.number), ['PO/11/2026/012']);

    assert.deepEqual(original, snapshot, 'input array must remain untouched');
});

test('groupDayEntries separates arrived, expected shipments, and expected POs in deterministic order', () => {
    const grouped = groupDayEntries(sampleDays['2026-12-08']);
    assert.deepEqual(grouped.arrived.map((e) => e.number), ['SHP/11/2026/001', 'PO/11/2026/002']);
    assert.deepEqual(grouped.shipment_estimate.map((e) => e.number), ['SHP/11/2026/005']);
    assert.deepEqual(grouped.po_estimate.map((e) => e.number), ['PO/11/2026/004']);
});

test('computeMonthCounts updates totals cleanly when toggling hideSuperseded and kind', () => {
    const allCounts = computeMonthCounts(sampleDays, { kind: 'all', hideSuperseded: false });
    assert.deepEqual(allCounts, {
        all: 8,
        shipment: 4,
        po: 4,
        superseded: 2,
        visibleTotal: 8,
        visibleShipments: 4,
        visiblePos: 4,
    });

    const hiddenSupCounts = computeMonthCounts(sampleDays, { kind: 'po', hideSuperseded: true });
    assert.deepEqual(hiddenSupCounts, {
        all: 6,
        shipment: 4,
        po: 2,
        superseded: 2,
        visibleTotal: 2,
        visibleShipments: 0,
        visiblePos: 2,
    });

    assert.deepEqual(countEntryCategories(sampleDays['2026-12-02']), {
        total: 3,
        shipments: 2,
        pos: 1,
        superseded: 1,
        arrived: 0,
        estimated: 3,
    });
});

test('resolveInitialSelectedDay chooses today in current month, else first active day, else day 1', () => {
    assert.equal(
        resolveInitialSelectedDay({ daysMap: sampleDays, today: '2026-12-05', month: '2026-12' }),
        '2026-12-05',
    );
    assert.equal(
        resolveInitialSelectedDay({ daysMap: sampleDays, today: '2026-10-28', month: '2026-12' }),
        '2026-12-02',
    );
    assert.equal(
        resolveInitialSelectedDay({ daysMap: {}, today: '2026-10-28', month: '2026-12' }),
        '2026-12-01',
    );
    assert.equal(
        resolveInitialSelectedDay({ daysMap: sampleDays, today: '2026-10-28', month: '2026-12', preferredDay: '2026-12-08' }),
        '2026-12-08',
    );
});

test('findAdjacentActiveDay and findNearestActiveDay respect active calendar filters', () => {
    assert.equal(findAdjacentActiveDay(sampleDays, '2026-12-08', -1), '2026-12-02');
    assert.equal(findAdjacentActiveDay(sampleDays, '2026-12-08', 1), '2026-12-12');
    assert.equal(findAdjacentActiveDay(sampleDays, '2026-12-02', -1), null);
    assert.equal(findAdjacentActiveDay(sampleDays, '2026-12-12', 1), null);

    // Hiding superseded removes 2026-12-12 (which only had a superseded PO estimate).
    assert.equal(
        findAdjacentActiveDay(sampleDays, '2026-12-08', 1, { kind: 'all', hideSuperseded: true }),
        null,
    );

    assert.equal(findNearestActiveDay(sampleDays, '2026-12-05'), '2026-12-08');
    assert.equal(findNearestActiveDay(sampleDays, '2026-12-20'), '2026-12-12');
    assert.equal(findNearestActiveDay(sampleDays, '2026-12-20', { kind: 'all', hideSuperseded: true }), '2026-12-08');
    assert.equal(findNearestActiveDay({}, '2026-12-05'), null);
});

test('clampInspectorWidth keeps both month grid and inspector readable across container sizes', () => {
    assert.equal(MAX_VISIBLE_CELL_CHIPS, 2);
    assert.equal(clampInspectorWidth(DEFAULT_INSPECTOR_WIDTH, 1400), DEFAULT_INSPECTOR_WIDTH);
    assert.equal(clampInspectorWidth(100, 1400), MIN_INSPECTOR_WIDTH);
    assert.equal(clampInspectorWidth(900, 1400), MAX_INSPECTOR_WIDTH);
    // On a 900px container: max = 900 - 520 - 10 = 370px
    assert.equal(effectiveInspectorMaxWidth(900), 370);
    assert.equal(clampInspectorWidth(500, 900), 370);
    assert.equal(clampInspectorWidth(NaN, 1400), DEFAULT_INSPECTOR_WIDTH);
    assert.equal(addDaysIso('2028-02-28', 1), '2028-02-29');
    assert.equal(addDaysIso('2026-10-01', -1), '2026-09-30');
    assert.equal(addDaysIso('invalid', 1), '');
});

test('formatTemplate, formatDayTotal, safeHref, normalizeEntryKind, and isIsoDate enforce security invariants', () => {
    assert.equal(formatTemplate(':shipments shipments, :pos POs', { shipments: 3, pos: 2 }), '3 shipments, 2 POs');
    assert.equal(formatDayTotal(0, { day_total_zero: '0 arrivals' }), '0 arrivals');
    assert.equal(formatDayTotal(1, { day_total_one: '1 arrival' }), '1 arrival');
    assert.equal(formatDayTotal(9, { day_total_other: ':count arrivals' }), '9 arrivals');

    // Relative same-origin paths pass cleanly
    assert.equal(safeHref('/purchasing/shipments/abc?tab=1#top'), '/purchasing/shipments/abc?tab=1#top');
    assert.equal(safeHref('/v1/ADSI_DEV/supplier/purchase-orders/xyz'), '/v1/ADSI_DEV/supplier/purchase-orders/xyz');
    // Same-origin absolute URL normalizes to relative path
    assert.equal(
        safeHref('https://portal.example.test/shipments/abc?view=1', 'https://portal.example.test'),
        '/shipments/abc?view=1',
    );
    // Cross-origin, protocol-relative, backslash-relative, opaque, and executable schemes are rejected
    assert.equal(safeHref('https://evil.example/shipments/abc', 'https://portal.example.test'), '#');
    assert.equal(safeHref('https://portal.example.test/shipments/abc', ''), '#');
    assert.equal(safeHref('https://portal.example.test/shipments/abc', 'null'), '#');
    assert.equal(safeHref('javascript:alert(1)', 'https://portal.example.test'), '#');
    assert.equal(safeHref('java\tscript:alert(1)', 'https://portal.example.test'), '#');
    assert.equal(safeHref('data:text/html,<script>alert(1)</script>', 'https://portal.example.test'), '#');
    assert.equal(safeHref('//evil.example/phish', 'https://portal.example.test'), '#');
    assert.equal(safeHref('/\\evil.example/phish', 'https://portal.example.test'), '#');
    assert.equal(safeHref('\\\\evil.example\\phish', 'https://portal.example.test'), '#');
    assert.equal(safeHref('/safe\\..\\evil', 'https://portal.example.test'), '#');

    // Entry kind allowlist and ISO date guard
    assert.equal(normalizeEntryKind('shipment_arrival'), 'shipment_arrival');
    assert.equal(normalizeEntryKind('po_estimate" onclick="alert(1)'), 'po_estimate');
    assert.equal(normalizeEntryKind('constructor'), 'po_estimate');
    assert.equal(isIsoDate('2026-10-28'), true);
    assert.equal(isIsoDate('2026-10-28"]'), false);
    assert.equal(isIsoDate('__proto__'), false);
});
