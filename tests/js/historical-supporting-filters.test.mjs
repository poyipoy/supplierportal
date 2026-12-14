import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';

const scriptsPath = path.resolve('resources/views/purchasing/comparison/_scripts.blade.php');
const viewPath = path.resolve('resources/views/purchasing/comparison/_historical_content.blade.php');
const scriptsSource = fs.readFileSync(scriptsPath, 'utf8');
const viewSource = fs.readFileSync(viewPath, 'utf8');

test('Supporting Data uses inline AG Grid Filter Row instead of a separate filter modal or chip strip', () => {
    assert.equal(viewSource.includes('historicalSupportingFilterBtn'), false, 'modal Filter button must be removed');
    assert.equal(viewSource.includes('historicalSupportingFilterModal'), false, 'filter modal dialog must be removed');
    assert.equal(viewSource.includes('historicalSupportingFilterChips'), false, 'duplicate custom filter chip strip must be removed');
    assert.equal(viewSource.includes('historicalNoDataAdjustFiltersBtn'), false, 'modal adjust-filters recovery button must be removed');
    assert.equal(scriptsSource.includes('AdasiHistoricalSupportingFilters'), false, 'legacy modal filter helper must be removed');

    // Supporting Data is a records-window AG Grid with Filter Row (QBE) enabled by default and toolbar sort command.
    assert.match(viewSource, /<x-ui\.ag-grid\s+id="historicalSupportingTable"[\s\S]*?mode="records"[\s\S]*?drill-action="detail"[\s\S]*?command-bar[\s\S]*?data-period-fields=/);
    const gridTag = viewSource.match(/<x-ui\.ag-grid\s+id="historicalSupportingTable"[\s\S]*?>/)?.[0] || '';
    assert.equal(gridTag.includes(':qbe="false"'), false, 'Supporting Data grid must keep Filter Row (QBE) enabled');
    assert.equal(gridTag.includes(':qbe-open="false"'), false, 'Supporting Data grid must open with Filter Row visible');
    assert.equal(viewSource.includes("'filter' => false"), false, 'Supporting columns must preserve QBE column meta instead of forcing filter=false');

    assert.match(viewSource, /<x-slot:tools>[\s\S]*?id="historicalSortPoDateBtn"[\s\S]*?commandfor="historicalSupportingTable"[\s\S]*?command="--sort-po-date"[\s\S]*?data-sort-po-date-label[\s\S]*?<\/x-slot:tools>/);
    assert.match(scriptsSource, /url\.searchParams\.set\('include_grid', '1'\)/);
    assert.match(scriptsSource, /grid\.setExtraParams\(latestSupportingParams\)/);
    assert.match(scriptsSource, /periodChanged[\s\S]*grid\.clearFilters\?\.\(\)/, 'switching between monthly and yearly clears stale Filter Row criteria');
    assert.equal(/historicalTableBody|historicalTableHead|historicalMultiSummaryBody/.test(scriptsSource), false, 'supporting rows must not be rebuilt with innerHTML');
    assert.match(scriptsSource, /if \(!\('commandForElement' in HTMLButtonElement\.prototype\)\)/);

    // Export modal binds directly to #historicalSupportingTable via grid-source/grid-map instead of deleted modal DOM inputs.
    assert.match(viewSource, /export-key="purchasing\.price-history"[\s\S]*?grid-source="#historicalSupportingTable"[\s\S]*?:grid-map="\[/);
    assert.equal(viewSource.includes('historicalFilterCategories'), false, 'export filter-selectors must not reference deleted modal inputs');
    assert.equal(viewSource.includes('historicalSupportingFilterForm'), false, 'export filter-selectors must not reference deleted modal form');

    // Company-Wide Reference: per-row columns behind an aria-pressed toggle, details in a References-menu dialog.
    assert.match(viewSource, /id="historicalCompanyRefToggle"[\s\S]*?aria-pressed="false"/);
    assert.match(viewSource, /<x-slot:references>[\s\S]*?modal="#historicalCompanyReferenceDialog"/);
    assert.match(scriptsSource, /companyRefToggle\.setAttribute\('aria-pressed'/);

    // Sticky scrolled table sorting must reorder synchronously without ViewTransition top-layer overlays
    const cssSource = fs.readFileSync(path.resolve('resources/css/app.css'), 'utf8');
    assert.equal(scriptsSource.includes('startViewTransition'), false, 'scrolled supporting table sort must not invoke startViewTransition');
    assert.equal(scriptsSource.includes('ui-table--sorting'), false, 'scrolled supporting table sort must not toggle .ui-table--sorting');
    assert.equal(cssSource.includes('view-transition-name: match-element'), false, 'table rows must not promote into top-layer view transitions over sticky headers');
});

test('AdasiHistoricalPoDateSort toggles asc/desc, maps aria-sort, checks single-page reorder, and moves existing rows via moveBefore/append', () => {
    const start = scriptsSource.indexOf('// <historical-po-date-sort>');
    const end = scriptsSource.indexOf('// </historical-po-date-sort>');
    assert.ok(start >= 0 && end > start, 'historical-po-date-sort marker block must exist');
    const sandbox = { window: {} };
    vm.runInNewContext(scriptsSource.slice(start, end), sandbox);
    const sortHelper = sandbox.window.AdasiHistoricalPoDateSort;

    assert.equal(sortHelper.normalizeDir(undefined), 'desc');
    assert.equal(sortHelper.normalizeDir('ASC'), 'asc');
    assert.equal(sortHelper.normalizeDir('invalid'), 'desc');
    assert.equal(sortHelper.toggleDir('desc'), 'asc');
    assert.equal(sortHelper.toggleDir('asc'), 'desc');
    assert.equal(sortHelper.ariaSortFor('desc'), 'descending');
    assert.equal(sortHelper.ariaSortFor('asc'), 'ascending');

    assert.equal(sortHelper.canReorderClientSide({ last_page: 1, total: 4 }, 4), true);
    assert.equal(sortHelper.canReorderClientSide({ last_page: 2, total: 51 }, 50), false);
    assert.equal(sortHelper.canReorderClientSide({ last_page: 1, total: 1 }, 1), false);

    // Prefers moveBefore when available
    const moved = [];
    const tbodyMoveBefore = { moveBefore: (node, ref) => moved.push([node, ref]) };
    sortHelper.reorderRows(tbodyMoveBefore, ['row3', 'row2', 'row1']);
    assert.deepEqual(moved, [['row3', null], ['row2', null], ['row1', null]]);

    // Falls back to append when moveBefore is absent
    const appended = [];
    const tbodyAppend = { append: (node) => appended.push(node) };
    sortHelper.reorderRows(tbodyAppend, ['row3', 'row2', 'row1']);
    assert.deepEqual(appended, ['row3', 'row2', 'row1']);

    const msg = sortHelper.formatAnnouncement('Sorted by :column, :direction, :count rows.', {
        column: 'PO Date',
        directionLabel: 'Oldest first',
        count: 8,
    });
    assert.equal(msg, 'Sorted by PO Date, Oldest first, 8 rows.');
});
