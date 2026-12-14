import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    buildCellLayout,
    computeStickyOffsets,
    findTargetEntry,
    isNavigableControl,
    positionFloating,
    resolveKeyIntent,
} from '../../resources/js/grid/adasi-matrix-grid.js';
import { formatOfferLength, parseOfferLength } from '../../resources/js/quotation-entry-form.js';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

const key = (name, extra = {}) => ({ key: name, defaultPrevented: false, isComposing: false, keyCode: 0, ...extra });

function control(tagName, { type = '', value = '', start = null, end = null, attrs = {} } = {}) {
    return {
        tagName,
        type,
        value,
        selectionStart: start,
        selectionEnd: end,
        getAttribute: (name) => (name in attrs ? attrs[name] : null),
    };
}

/* A quotation item is one <tbody> with a Requested row and an Offer row;
   No. and Material span both rows (rowspan="2"). Only Offer cells take input. */
function quotationRows(items = 2) {
    const rows = [];
    for (let item = 0; item < items; item += 1) {
        rows.push([
            { id: `number-${item}`, rowSpan: 2 },
            { id: `material-${item}`, rowSpan: 2 },
            { id: `requested-type-${item}` },
            { id: `requested-qty-${item}` },
            { id: `requested-price-${item}` },
        ]);
        rows.push([
            { id: `offer-type-${item}` },
            { id: `offer-qty-${item}`, control: true },
            { id: `offer-price-${item}`, control: true },
        ]);
    }
    return rows;
}

const hasControl = (entry) => entry.cell.control === true;
const entryById = (layout, id) => layout.entries.find((entry) => entry.cell.id === id);

test('buildCellLayout maps rowspan="2" paired rows onto one visual grid', () => {
    const layout = buildCellLayout(quotationRows(2));

    assert.equal(layout.entries.length, 16);
    assert.equal(layout.map.length, 4);
    // Offer row shares No./Material with the Requested row above it.
    assert.equal(layout.map[1][0].cell.id, 'number-0');
    assert.equal(layout.map[1][1].cell.id, 'material-0');
    assert.equal(layout.map[1][2].cell.id, 'offer-type-0');
    assert.equal(layout.map[1][3].cell.id, 'offer-qty-0');
    assert.equal(entryById(layout, 'offer-price-0').col, 4);
    // The next item starts a fresh pair; spans never leak across items.
    assert.equal(layout.map[2][0].cell.id, 'number-1');
    assert.equal(layout.map[3][0].cell.id, 'number-1');
    assert.equal(layout.map[3][3].cell.id, 'offer-qty-1');
});

test('buildCellLayout honours colspan and clamps spans to the row list', () => {
    const layout = buildCellLayout([
        [{ id: 'total', colSpan: 3 }, { id: 'qty' }, { id: 'tail', rowSpan: 5 }],
    ]);

    assert.deepEqual(layout.map[0].map((entry) => entry.cell.id), ['total', 'total', 'total', 'qty', 'tail']);
    assert.equal(entryById(layout, 'qty').col, 3);
    assert.equal(layout.map.length, 1, 'rowspan beyond the last row does not invent rows');
});

test('computeStickyOffsets accumulates measured widths and ignores unmeasured cells', () => {
    assert.deepEqual(computeStickyOffsets([48, 220, 104]), [0, 48, 268]);
    assert.deepEqual(computeStickyOffsets([48, 0, Number.NaN, 92.456]), [0, 48, 48, 48]);
    assert.deepEqual(computeStickyOffsets([33.333, 33.333]), [0, 33.33]);
    assert.deepEqual(computeStickyOffsets([]), []);
});

test('resolveKeyIntent leaves IME composition, modifiers and handled events to the browser', () => {
    const input = control('INPUT', { type: 'text', value: 'abc', start: 3, end: 3 });

    assert.equal(resolveKeyIntent(key('ArrowDown', { isComposing: true }), input), null);
    assert.equal(resolveKeyIntent(key('Enter', { keyCode: 229 }), input), null);
    assert.equal(resolveKeyIntent(key('ArrowDown', { ctrlKey: true }), input), null);
    assert.equal(resolveKeyIntent(key('ArrowDown', { altKey: true }), input), null);
    assert.equal(resolveKeyIntent(key('ArrowDown', { metaKey: true }), input), null);
    assert.equal(resolveKeyIntent(key('ArrowDown', { defaultPrevented: true }), input), null);
    assert.equal(resolveKeyIntent(key('ArrowDown', { shiftKey: true }), input), null);
    assert.equal(resolveKeyIntent(key('Tab'), input), null, 'Tab keeps the native focus order');
    assert.equal(resolveKeyIntent(null, input), null);
    assert.equal(resolveKeyIntent(key('ArrowDown'), null), null);
});

test('resolveKeyIntent maps Excel/Infor keys to grid intents', () => {
    const input = control('INPUT', { type: 'text', value: '12', start: 2, end: 2 });

    assert.equal(resolveKeyIntent(key('ArrowDown'), input), 'down');
    assert.equal(resolveKeyIntent(key('ArrowUp'), input), 'up');
    assert.equal(resolveKeyIntent(key('Enter'), input), 'down');
    assert.equal(resolveKeyIntent(key('Enter', { shiftKey: true }), input), 'up');
    assert.equal(resolveKeyIntent(key('F2'), input), 'edit');
    assert.equal(resolveKeyIntent(key('Escape'), input), 'cancel');
});

test('number inputs navigate with arrows instead of spinning their value', () => {
    const number = control('INPUT', { type: 'number', value: '4.25' });

    assert.equal(resolveKeyIntent(key('ArrowUp'), number), 'up');
    assert.equal(resolveKeyIntent(key('ArrowDown'), number), 'down');
    assert.equal(resolveKeyIntent(key('ArrowLeft'), number), 'left');
    assert.equal(resolveKeyIntent(key('ArrowRight'), number), 'right');
    assert.equal(resolveKeyIntent(key('ArrowLeft'), number, { editing: true }), null, 'F2 edit mode keeps the caret keys');
});

test('text inputs only leave the cell horizontally from the caret boundary', () => {
    const middle = control('INPUT', { type: 'text', value: 'abc', start: 1, end: 1 });
    const start = control('INPUT', { type: 'text', value: 'abc', start: 0, end: 0 });
    const end = control('INPUT', { type: 'text', value: 'abc', start: 3, end: 3 });
    const selected = control('INPUT', { type: 'text', value: 'abc', start: 0, end: 3 });

    assert.equal(resolveKeyIntent(key('ArrowLeft'), middle), null);
    assert.equal(resolveKeyIntent(key('ArrowRight'), middle), null);
    assert.equal(resolveKeyIntent(key('ArrowLeft'), start), 'left');
    assert.equal(resolveKeyIntent(key('ArrowRight'), start), null);
    assert.equal(resolveKeyIntent(key('ArrowRight'), end), 'right');
    assert.equal(resolveKeyIntent(key('ArrowLeft'), selected), null, 'a selection is edited, not left');
});

test('select, open comboboxes, textareas and buttons keep their own keys', () => {
    const select = control('SELECT');
    const combobox = control('INPUT', { type: 'text', attrs: { 'aria-expanded': 'true' } });
    const textarea = control('TEXTAREA');
    const button = control('BUTTON');
    const toggle = control('BUTTON', { attrs: { role: 'switch' } });

    assert.equal(resolveKeyIntent(key('ArrowDown'), select), 'down', 'a closed select moves between cells');
    assert.equal(resolveKeyIntent(key('ArrowDown'), select, { editing: true }), null, 'F2 lets arrows change the option');
    assert.equal(resolveKeyIntent(key('Enter'), select, { editing: true }), null);
    assert.equal(resolveKeyIntent(key('ArrowDown'), combobox), null, 'AdasiSelect / material search listbox owns arrows');
    assert.equal(resolveKeyIntent(key('ArrowDown'), textarea), null);
    assert.equal(resolveKeyIntent(key('Enter'), button), null, 'Enter activates buttons');
    assert.equal(resolveKeyIntent(key('Enter'), toggle), null, 'Enter activates the availability switch');
    assert.equal(resolveKeyIntent(key('ArrowDown'), toggle), 'down');
});

test('findTargetEntry walks paired rows and skips read-only Requested cells', () => {
    const layout = buildCellLayout(quotationRows(3));
    const offerQty0 = entryById(layout, 'offer-qty-0');
    const offerQty1 = entryById(layout, 'offer-qty-1');
    const offerPrice1 = entryById(layout, 'offer-price-1');

    assert.equal(findTargetEntry(layout.map, offerQty0, 'down', hasControl)?.cell.id, 'offer-qty-1');
    assert.equal(findTargetEntry(layout.map, offerQty1, 'down', hasControl)?.cell.id, 'offer-qty-2');
    assert.equal(findTargetEntry(layout.map, offerQty1, 'up', hasControl)?.cell.id, 'offer-qty-0');
    assert.equal(findTargetEntry(layout.map, offerQty0, 'up', hasControl), null, 'nothing editable above the first offer');
    assert.equal(findTargetEntry(layout.map, offerQty1, 'right', hasControl)?.cell.id, 'offer-price-1');
    assert.equal(findTargetEntry(layout.map, offerPrice1, 'left', hasControl)?.cell.id, 'offer-qty-1');
    assert.equal(findTargetEntry(layout.map, offerQty1, 'left', hasControl), null, 'sticky No./Material/Row Type hold no inputs');
    assert.equal(findTargetEntry(layout.map, offerPrice1, 'right', hasControl), null);
    assert.equal(findTargetEntry(layout.map, null, 'down', hasControl), null);
});

test('findTargetEntry steps over a colspan cell from its far edge', () => {
    const layout = buildCellLayout([
        [{ id: 'wide', colSpan: 2, control: true }, { id: 'next', control: true }],
        [{ id: 'a', control: true }, { id: 'b', control: true }, { id: 'c', control: true }],
    ]);
    const wide = entryById(layout, 'wide');

    assert.equal(findTargetEntry(layout.map, wide, 'right', hasControl)?.cell.id, 'next');
    assert.equal(findTargetEntry(layout.map, wide, 'down', hasControl)?.cell.id, 'a');
    assert.equal(findTargetEntry(layout.map, entryById(layout, 'b'), 'up', hasControl)?.cell.id, 'wide');
});

test('isNavigableControl skips disabled, read-only, hidden and screen-reader-only controls', () => {
    const element = (overrides = {}) => ({
        disabled: false,
        readOnly: false,
        tabIndex: 0,
        hidden: false,
        isConnected: false,
        attrs: {},
        classes: new Set(),
        matches: () => true,
        hasAttribute(name) { return name in this.attrs; },
        getAttribute(name) { return this.attrs[name] ?? null; },
        closest: () => null,
        get classList() { return { contains: (name) => this.classes.has(name) }; },
        ...overrides,
    });

    assert.equal(isNavigableControl(element()), true);
    assert.equal(isNavigableControl(element({ matches: () => false })), false);
    assert.equal(isNavigableControl(element({ disabled: true })), false);
    assert.equal(isNavigableControl(element({ attrs: { 'aria-disabled': 'true' } })), false);
    assert.equal(isNavigableControl(element({ readOnly: true })), false);
    assert.equal(isNavigableControl(element({ tabIndex: -1 })), false);
    assert.equal(isNavigableControl(element({ readOnly: true, attrs: { 'data-matrix-cell': '' } })), true, 'explicit cells stay reachable');
    assert.equal(isNavigableControl(element({ classes: new Set(['tw:sr-only']) })), false);
    assert.equal(isNavigableControl(element({ hidden: true })), false);
    assert.equal(isNavigableControl(element({ closest: (selector) => (selector === '[hidden]' ? {} : null) })), false);
    assert.equal(isNavigableControl(null), false);
});

test('positionFloating flips above near the viewport bottom and hides when the anchor scrolls away', () => {
    const view = { innerWidth: 1280, innerHeight: 720 };
    const anchor = (rect, scrollport = null) => ({
        ownerDocument: { defaultView: view },
        getBoundingClientRect: () => ({ width: rect.right - rect.left, height: rect.bottom - rect.top, ...rect }),
        closest: () => scrollport,
    });
    const popover = () => ({ offsetHeight: 200, scrollHeight: 200, style: {} });

    const below = popover();
    assert.equal(positionFloating(below, anchor({ top: 100, bottom: 134, left: 600, right: 700 })), true);
    assert.equal(below.style.top, '138px');
    assert.equal(below.style.left, '380px', 'aligned to the trigger end');
    assert.equal(below.style.width, '320px');
    assert.equal(below.style.position, 'fixed');

    const above = popover();
    assert.equal(positionFloating(above, anchor({ top: 650, bottom: 684, left: 600, right: 700 })), true);
    assert.equal(above.style.top, '446px');

    const start = popover();
    positionFloating(start, anchor({ top: 100, bottom: 134, left: 600, right: 700 }), { width: 280, minWidth: 160, align: 'start' });
    assert.equal(start.style.left, '600px');

    const port = { getBoundingClientRect: () => ({ left: 0, right: 500 }) };
    assert.equal(positionFloating(popover(), anchor({ top: 100, bottom: 134, left: 600, right: 700 }, port)), false, 'outside the horizontal scrollport');
    assert.equal(positionFloating(popover(), anchor({ top: -80, bottom: -40, left: 10, right: 60 })), false, 'scrolled above the viewport');
    assert.equal(positionFloating(popover(), anchor({ top: 0, bottom: 0, left: 0, right: 0 })), false, 'collapsed anchor');
});

test('quotation offer length parsing is unchanged by the module move', () => {
    assert.deepEqual(parseOfferLength(''), { valid: true, empty: true, isRange: false });
    assert.deepEqual(parseOfferLength(' 2300 '), { valid: true, empty: false, isRange: false, exact: 2300 });
    assert.deepEqual(parseOfferLength('2300 - 2500'), { valid: true, empty: false, isRange: true, min: 2300, max: 2500 });
    assert.deepEqual(parseOfferLength('2300–2500'), { valid: true, empty: false, isRange: true, min: 2300, max: 2500 });
    assert.equal(parseOfferLength('2500-2300').reason, 'reversed');
    assert.equal(parseOfferLength('0').reason, 'positive');
    assert.equal(parseOfferLength('abc').reason, 'format');
    assert.equal(formatOfferLength(parseOfferLength('2300.50 - 2500')), '2300.5-2500');
    assert.equal(formatOfferLength(parseOfferLength('')), '');
});

test('matrix pages opt in through markup and keep sticky columns measured, not hardcoded', () => {
    const prThead = read('resources/views/purchasing/pr/_infor_lines_thead.blade.php');
    const prCreate = read('resources/views/purchasing/pr/create.blade.php') + prThead;
    const prEdit = read('resources/views/purchasing/pr/edit.blade.php') + prThead;
    const quotation = read('resources/views/supplier/quotations/create.blade.php');
    const annual = read('resources/views/admin/exchange-rates/_annual_matrix.blade.php');
    const css = read('resources/css/app.css');

    for (const [name, source] of [['pr/create', prCreate], ['pr/edit', prEdit], ['quotation', quotation], ['annual', annual]]) {
        assert.match(source, /data-adasi-matrix/, `${name} opts into AdasiMatrixGrid`);
        assert.match(source, /data-matrix-sticky="start"/, `${name} marks its frozen columns`);
        assert.doesNotMatch(source, /<style\b/, `${name} keeps no inline <style>`);
    }
    assert.doesNotMatch(annual, /\bon(?:keydown|input)=/, 'annual matrix key filtering lives in exchange-rates.js');
    assert.match(annual, /tw:sticky tw:left-0/, 'the Currency column stays frozen');
    assert.match(annual, /expected_revision/);
    assert.match(annual, /annualRates/);
    assert.match(quotation, /rowspan="2"/, 'quotation keeps paired Requested/Offer rows');
    assert.match(quotation, /data-async-submit/);
    assert.match(quotation, /data-quotation-availability-guard/);
    assert.match(css, /left: var\(--ui-sticky-col-left, 48px\);/);
    assert.match(css, /left: var\(--ui-sticky-col-left, var\(--q-col-number\)\);/);
});

test('notes popovers and cell errors never write markup from user data', () => {
    const grid = read('resources/js/grid/adasi-matrix-grid.js');
    const quotation = read('resources/js/quotation-entry-form.js');

    for (const [name, source] of [['grid', grid], ['quotation', quotation]]) {
        assert.doesNotMatch(source, /\.innerHTML\s*=|insertAdjacentHTML|outerHTML\s*=/, `${name} must build DOM with textContent/templates`);
    }
    assert.match(grid, /popover\.textContent = message/);
});
