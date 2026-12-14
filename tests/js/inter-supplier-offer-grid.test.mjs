import test from 'node:test';
import assert from 'node:assert/strict';

import {
    computeDirtyState,
    computeMatrixFillHeight,
    computeMatrixScrollThumb,
    computeMatrixSummary,
    computeViewCounts,
    findNextUnselectedRowId,
    matchesMatrixFilters,
    pickLowestTargets,
    pickSupplierTargets,
    rowPrItemId,
} from '../../resources/js/inter-supplier-offer-grid.js';

test('rowPrItemId reads benchmark meta and falls back to the row id', () => {
    assert.equal(rowPrItemId({ id: 'benchmark-12', meta: { pr_item_id: 12 } }), '12');
    assert.equal(rowPrItemId({ id: 'offer-7-q3', meta: {} }), '7');
    assert.equal(rowPrItemId({ id: 'benchmark-44' }), '44');
    assert.equal(rowPrItemId({ id: 'something-else' }), '');
    assert.equal(rowPrItemId(null), '');
});

test('computeMatrixFillHeight fills full viewport height when overview sits above the matrix', () => {
    // Overview pushes matrix below fold (measureFillHeight ~26px), so matrix uses viewport minus section chrome.
    assert.equal(
        computeMatrixFillHeight({ measuredFill: 26, viewportHeight: 650, chromeHeight: 122 }),
        528,
    );
    // When measuredFill exceeds viewport minus chrome, use the larger value.
    assert.equal(
        computeMatrixFillHeight({ measuredFill: 600, viewportHeight: 650, chromeHeight: 122 }),
        600,
    );
    // Floor prevents collapsing below usable minimum on short windows.
    assert.equal(
        computeMatrixFillHeight({ measuredFill: 100, viewportHeight: 350, chromeHeight: 122 }),
        288,
    );
});

test('computeMatrixScrollThumb calculates rail thumb geometry and boundary flags', () => {
    const start = computeMatrixScrollThumb({ scrollTop: 0, scrollHeight: 1000, clientHeight: 250, trackHeight: 200 });
    assert.equal(start.max, 750);
    assert.equal(start.size, 50);
    assert.equal(start.offset, 0);
    assert.equal(start.atStart, true);
    assert.equal(start.atEnd, false);

    const end = computeMatrixScrollThumb({ scrollTop: 750, scrollHeight: 1000, clientHeight: 250, trackHeight: 200 });
    assert.equal(end.offset, 150);
    assert.equal(end.atStart, false);
    assert.equal(end.atEnd, true);

    const noOverflow = computeMatrixScrollThumb({ scrollTop: 0, scrollHeight: 200, clientHeight: 250, trackHeight: 200 });
    assert.equal(noOverflow.max, 0);
    assert.equal(noOverflow.atStart, true);
    assert.equal(noOverflow.atEnd, true);
});

test('matchesMatrixFilters composes overview material, Search modal criteria (All Fields and per-column Exact Match), and Views filters', () => {
    const rows = [
        { materialId: '1', materialName: 'SKD11', dimensions: '30 x 300 x 2000 mm', selectionStatusText: 'Unselected', searchText: 'skd11 30 x 300 x 2000 mm', spreadHigh: true, isSelected: false, isPoLocked: false, isSelectable: true },
        { materialId: '2', materialName: 'S45C', dimensions: '20 x 200 x 1000 mm', selectionStatusText: 'Selected: PT Alpha', searchText: 's45c 20 x 200 x 1000 mm', spreadHigh: false, isSelected: true, isPoLocked: false, isSelectable: true },
        { materialId: '3', materialName: 'SKD11H', dimensions: '50 x 300 x 2000 mm', selectionStatusText: 'PO created', searchText: 'skd11h 50 x 300 x 2000 mm', spreadHigh: false, isSelected: false, isPoLocked: true, isSelectable: false },
    ];

    assert.equal(matchesMatrixFilters(rows[0], { materialId: '', query: 'skd11', view: 'unselected' }), true);
    assert.equal(matchesMatrixFilters(rows[1], { materialId: '', query: 'skd11', view: 'all' }), false);
    assert.equal(matchesMatrixFilters(rows[2], { materialId: '', query: 'skd11', view: 'unselected' }), false, 'PO locked rows are not unselected');
    assert.equal(matchesMatrixFilters(rows[2], { materialId: '', query: 'skd11', view: 'selected' }), true, 'PO locked rows count as selected');
    assert.equal(matchesMatrixFilters(rows[0], { materialId: '2', query: '', view: 'high_spread' }), false);

    // Per-column search + Exact Match
    assert.equal(matchesMatrixFilters(rows[0], { query: 'skd11', searchField: 'material', exact: true }), true);
    assert.equal(matchesMatrixFilters(rows[2], { query: 'skd11', searchField: 'material', exact: true }), false);
    assert.equal(matchesMatrixFilters(rows[2], { query: 'skd11', searchField: 'material', exact: false }), true);
    assert.equal(matchesMatrixFilters(rows[1], { query: '20 x 200 x 1000 mm', searchField: 'dimensions', exact: true }), true);
    assert.equal(matchesMatrixFilters(rows[1], { query: 'PT Alpha', searchField: 'status', exact: false }), true);

    assert.deepEqual(computeViewCounts(rows, { query: 'skd11' }), {
        all: 2,
        unselected: 1,
        high_spread: 1,
        selected: 1,
    });
    assert.deepEqual(computeViewCounts(rows, { query: 'skd11', searchField: 'material', exact: true }), {
        all: 1,
        unselected: 1,
        high_spread: 1,
        selected: 0,
    });
});

test('computeMatrixSummary totals selected items, distinct supplier POs, and estimated IDR', () => {
    const summary = computeMatrixSummary([
        { prItemId: '1', isPoLocked: false, isSelectable: true, selectedOffer: { supplierId: '10', amountIdr: '1500000' } },
        { prItemId: '2', isPoLocked: false, isSelectable: true, selectedOffer: { supplierId: '10', amountIdr: '500000' } },
        { prItemId: '3', isPoLocked: false, isSelectable: true, selectedOffer: { supplierId: '20', amountIdr: '250000' } },
        { prItemId: '4', isPoLocked: false, isSelectable: true, selectedOffer: null },
        { prItemId: '5', isPoLocked: true, isSelectable: false, selectedOffer: null },
    ]);

    assert.equal(summary.totalItems, 5);
    assert.equal(summary.lockedPoItems, 1);
    assert.equal(summary.selectableSelectedCount, 3);
    assert.equal(summary.totalSelectedCount, 4);
    assert.equal(summary.unawardedSelectableCount, 1);
    assert.equal(summary.unawardedTotalCount, 1);
    assert.equal(summary.supplierPoCount, 2);
    assert.equal(summary.estimatedTotalIdr, 2250000);
});

test('computeDirtyState detects added, removed, and changed selections', () => {
    const initial = new Map([['1', '101'], ['2', '202']]);
    assert.equal(computeDirtyState(initial, new Map([['1', '101'], ['2', '202']])), false);
    assert.equal(computeDirtyState(initial, new Map([['1', '101'], ['2', '203']])), true);
    assert.equal(computeDirtyState(initial, new Map([['1', '101']])), true);
    assert.equal(computeDirtyState(initial, new Map([['1', '101'], ['2', '202'], ['3', '301']])), true);
});

test('pickLowestTargets and pickSupplierTargets respect unselected mode and row scope', () => {
    const rows = [
        {
            prItemId: '1',
            isSelectable: true,
            isPoLocked: false,
            selectedQuotationItemId: '102',
            offers: [
                { quotationItemId: '101', supplierId: '10', priceIdr: '40000', isLowest: true, isSelectable: true },
                { quotationItemId: '102', supplierId: '20', priceIdr: '45000', isLowest: false, isSelectable: true },
            ],
        },
        {
            prItemId: '2',
            isSelectable: true,
            isPoLocked: false,
            selectedQuotationItemId: '',
            offers: [
                { quotationItemId: '201', supplierId: '10', priceIdr: '52000', isLowest: false, isSelectable: true },
                { quotationItemId: '202', supplierId: '20', priceIdr: '48000', isLowest: true, isSelectable: true },
            ],
        },
        {
            prItemId: '3',
            isSelectable: false,
            isPoLocked: true,
            selectedQuotationItemId: '',
            offers: [
                { quotationItemId: '301', supplierId: '10', priceIdr: '30000', isLowest: true, isSelectable: false },
            ],
        },
    ];

    assert.deepEqual([...pickLowestTargets(rows, { onlyUnselected: true })], [['2', '202']]);
    assert.deepEqual([...pickLowestTargets(rows, { onlyUnselected: false })], [['1', '101'], ['2', '202']]);
    assert.deepEqual([...pickSupplierTargets(rows, '10')], [['1', '101'], ['2', '201']]);
    assert.deepEqual([...pickSupplierTargets([rows[1]], '10')], [['2', '201']], 'filtered subset scopes bulk picks');
});

test('findNextUnselectedRowId advances past current row and wraps around', () => {
    const rows = [
        { materialId: '1', isSelectable: true, isSelected: false, isPoLocked: false },
        { materialId: '2', isSelectable: true, isSelected: true, isPoLocked: false },
        { materialId: '3', isSelectable: true, isSelected: false, isPoLocked: false },
    ];

    assert.equal(findNextUnselectedRowId(rows, null), '1');
    assert.equal(findNextUnselectedRowId(rows, '1'), '3');
    assert.equal(findNextUnselectedRowId(rows, '3'), '1', 'wraps to first unselected row');
    assert.equal(findNextUnselectedRowId([rows[1]], '2'), null);
});
