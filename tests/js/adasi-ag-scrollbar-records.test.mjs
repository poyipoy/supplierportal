import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import { resolveRecordTop } from '../../resources/js/grid/adasi-ag-scrollbar.js';

const fixed = { rowHeight: 40, count: 50, maxTop: 40 * 50 - 400 };

test('steps move whole rows from an aligned position', () => {
    assert.equal(resolveRecordTop({ ...fixed, top: 0, steps: 1 }), 40);
    assert.equal(resolveRecordTop({ ...fixed, top: 80, steps: 3 }), 200);
    assert.equal(resolveRecordTop({ ...fixed, top: 200, steps: -3 }), 80);
});

test('a half-scrolled top row is completed first, never leaving a partial row', () => {
    // Top at 90 px: row 2 (80 px) is half hidden.
    assert.equal(resolveRecordTop({ ...fixed, top: 90, steps: 1 }), 120);
    assert.equal(resolveRecordTop({ ...fixed, top: 90, steps: -1 }), 80);
});

test('steps clamp to the first row and to the bottom-aligned last position', () => {
    assert.equal(resolveRecordTop({ ...fixed, top: 40, steps: -5 }), 0);
    assert.equal(resolveRecordTop({ ...fixed, top: 1560, steps: 9 }), fixed.maxTop);
});

test('snap without steps goes to the nearest row boundary (track click, thumb drag)', () => {
    assert.equal(resolveRecordTop({ ...fixed, top: 95 }), 80);
    assert.equal(resolveRecordTop({ ...fixed, top: 105 }), 120);
});

test('variable row heights use the grid row offsets (autoHeight rows)', () => {
    const tops = [0, 40, 120, 160, 260, 300];
    const args = { count: tops.length, rowTopAt: (i) => tops[i], rowHeight: 40, maxTop: 300 };
    assert.equal(resolveRecordTop({ ...args, top: 40, steps: 1 }), 120);
    assert.equal(resolveRecordTop({ ...args, top: 130, steps: 1 }), 160);
    assert.equal(resolveRecordTop({ ...args, top: 130, steps: -1 }), 120);
    assert.equal(resolveRecordTop({ ...args, top: 200 }), 160);
});

test('viewport rail intercepts the wheel and never scrolls by raw pixels', () => {
    const src = readFileSync(new URL('../../resources/js/grid/adasi-ag-scrollbar.js', import.meta.url), 'utf8');
    assert.match(src, /bind\(viewportEl, 'wheel'/);
    assert.match(src, /WHEEL_ROWS_PER_TICK/);
    assert.match(src, /capture: true/);
    assert.doesNotMatch(src, /scrollByDelta/);
});
