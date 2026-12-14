import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    computeLinesThumb,
    lineDetailTarget,
    matchPrLineFilter,
    resolvePrDetailColumnMap,
} from '../../resources/js/pr-infor-form.js';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

test('lines rail thumb: proportional size, clamped offset, and boundary flags', () => {
    const top = computeLinesThumb({ scrollTop: 0, scrollHeight: 1000, clientHeight: 250, trackHeight: 200 });
    assert.deepEqual(top, { max: 750, size: 50, offset: 0, atStart: true, atEnd: false });

    const end = computeLinesThumb({ scrollTop: 750, scrollHeight: 1000, clientHeight: 250, trackHeight: 200 });
    assert.equal(end.offset, 150);
    assert.equal(end.atEnd, true);

    // Nothing to scroll: both ends reached, thumb never larger than its track.
    const none = computeLinesThumb({ scrollTop: 0, scrollHeight: 200, clientHeight: 250, trackHeight: 12 });
    assert.equal(none.max, 0);
    assert.equal(none.size, 12);
    assert.equal(none.atStart && none.atEnd, true);
});

test('Requisition Lines: filter row is visible by default and both pages carry the Infor rail', () => {
    const thead = read('resources/views/purchasing/pr/_infor_lines_thead.blade.php');
    assert.match(thead, /<tr class="ui-infor-form__lines-filter-row" data-pr-line-filter-row>/);
    for (const page of ['create', 'edit']) {
        const blade = read(`resources/views/purchasing/pr/${page}.blade.php`);
        assert.match(blade, /data-pr-line-filter-toggle\s+aria-pressed="true"/, `${page}: corner toggle starts pressed`);
        assert.match(blade, /data-pr-lines-wrap/, `${page}: rail wrap marker`);
        assert.match(blade, /@include\('purchasing\.pr\._infor_lines_scroll'\)/, `${page}: rail partial`);
    }
    const rail = read('resources/views/purchasing/pr/_infor_lines_scroll.blade.php');
    for (const kind of ['first', 'prev-page', 'up', 'down', 'next-page', 'last']) {
        assert.match(rail, new RegExp(`'${kind}' =>`), `rail button ${kind}`);
    }
    assert.match(rail, /role="scrollbar"[^>]*aria-controls="prTableContainer"/);
});

test('line detail navigation: first/prev/next/last clamp to the visible lines', () => {
    const rows = ['a', 'b', 'c'];
    assert.equal(lineDetailTarget(rows, 'b', 'first'), 'a');
    assert.equal(lineDetailTarget(rows, 'b', 'prev'), 'a');
    assert.equal(lineDetailTarget(rows, 'a', 'prev'), 'a');
    assert.equal(lineDetailTarget(rows, 'b', 'next'), 'c');
    assert.equal(lineDetailTarget(rows, 'c', 'next'), 'c');
    assert.equal(lineDetailTarget(rows, 'a', 'last'), 'c');
    // A row hidden by the filter row falls back to the first visible line; no lines -> nothing.
    assert.equal(lineDetailTarget(rows, 'gone', 'next'), 'b');
    assert.equal(lineDetailTarget([], 'a', 'next'), null);
    assert.equal(lineDetailTarget(rows, 'a', 'sideways'), null);
});

test('line detail: every line row has the drill arrow and both pages host the detail bar', () => {
    const row = read('resources/views/purchasing/pr/_item_row.blade.php');
    assert.match(row, /data-pr-line-detail-open/);
    const thead = read('resources/views/purchasing/pr/_infor_lines_thead.blade.php');
    for (const tab of ['item', 'quantity', 'remark']) {
        assert.match(thead, new RegExp(`data-pr-detail-tab="${tab}"`), `header cells map to the ${tab} tab`);
    }
    for (const page of ['create', 'edit']) {
        const blade = read(`resources/views/purchasing/pr/${page}.blade.php`);
        assert.match(blade, /@include\('purchasing\.pr\._infor_line_detail_bar'\)/, `${page}: detail bar partial`);
    }
    const bar = read('resources/views/purchasing/pr/_infor_line_detail_bar.blade.php');
    assert.match(bar, /role="tablist"/);
    assert.equal((bar.match(/data-pr-line-detail-close/g) || []).length, 1);
});

test('Requisition Lines: colspan Order Quantity aligns line detail headers and supports quantity/unit QBE filters without HS badge or kg addon', () => {
    const heads = [
        { colSpan: 1, textContent: 'Line', dataset: {} },
        { colSpan: 1, textContent: '*Material', dataset: { prDetailTab: 'item' } },
        { colSpan: 1, textContent: 'Shape', dataset: { prDetailTab: 'item' } },
        { colSpan: 2, textContent: '*Order Quantity', dataset: { prDetailTab: 'quantity' } },
        { colSpan: 1, textContent: 'Thickness (mm)', dataset: { prDetailTab: 'quantity' } },
        { colSpan: 1, textContent: 'Remark', dataset: { prDetailTab: 'remark' } },
    ];
    const mapped = resolvePrDetailColumnMap(heads);
    assert.equal(mapped.length, 7);
    assert.deepEqual(mapped[3], { tab: 'quantity', label: '*Order Quantity' });
    assert.deepEqual(mapped[4], { tab: 'quantity', label: '*Order Quantity' });
    assert.deepEqual(mapped[5], { tab: 'quantity', label: 'Thickness (mm)' });
    assert.deepEqual(mapped[6], { tab: 'remark', label: 'Remark' });

    const sampleRow = { line: '1', material: 'SKD11', hs_code: '7228.30.90', grade: 'Alloy', shape: 'Flat', quantity: '15', unit: 'kg', remark: 'urgent' };
    assert.equal(matchPrLineFilter(sampleRow, { quantity: '15' }), true);
    assert.equal(matchPrLineFilter(sampleRow, { quantity: '99' }), false);
    assert.equal(matchPrLineFilter(sampleRow, { unit: 'KG' }), true);
    assert.equal(matchPrLineFilter(sampleRow, { unit: 'box' }), false);
    assert.equal(matchPrLineFilter(sampleRow, { material: 'SKD' }), true);
    assert.equal(matchPrLineFilter(sampleRow, { material: 'SKD' }, { exactCols: new Set(['material']) }), false);
    assert.equal(matchPrLineFilter(sampleRow, { material: ' skd11 ' }, { exactCols: new Set(['material']) }), true);

    const rowBlade = read('resources/views/purchasing/pr/_item_row.blade.php');
    assert.doesNotMatch(rowBlade, /hs-status-badge/);
    assert.doesNotMatch(rowBlade, /<span class="ui-input-group-text">kg<\/span>/);
    assert.match(rowBlade, /data-lookup-entity="units"/);
    assert.match(rowBlade, /data-pr-detail-fixed-label=/);

    const totalsBlade = read('resources/views/purchasing/pr/_form_totals.blade.php');
    assert.match(totalsBlade, /<td colspan="2"[^>]*>\s*<span class="tw:sr-only">/);
});

test('Filter Row toggles and Search Modal contract match across PR and lookup surfaces', () => {
    for (const page of ['create', 'edit']) {
        const blade = read(`resources/views/purchasing/pr/${page}.blade.php`);
        assert.match(blade, /name="list-filter" size="xs" class="ui-filter-icon-on"/);
        assert.match(blade, /name="list-filter-off" size="xs" class="ui-filter-icon-off" hidden/);
    }
    const header = read('resources/views/purchasing/pr/_infor_form_header.blade.php');
    assert.match(header, /data-pr-line-cmd="toggle-filter-row"[\s\S]*ui-filter-icon-on[\s\S]*hidden[\s\S]*ui-filter-icon-off/);
    assert.match(header, /data-pr-line-cmd="toggle-find"[\s\S]*aria-haspopup="dialog"[\s\S]*aria-controls="prLinesSearchDialog"/);
    assert.match(header, /id="prLinesSearchDialog"/);
    assert.doesNotMatch(header, /data-pr-line-find\b/);

    const lookupBlade = read('resources/views/components/ui/lookup-modal.blade.php');
    const cornerSlice = lookupBlade.slice(lookupBlade.indexOf('data-lookup-corner-filter'), lookupBlade.indexOf('data-lookup-corner-dot'));
    assert.match(cornerSlice, /name="list-filter".*ui-filter-icon-on/);
    assert.match(cornerSlice, /name="list-filter-off".*ui-filter-icon-off" hidden/);
    assert.doesNotMatch(cornerSlice, /filter-x/);
});
