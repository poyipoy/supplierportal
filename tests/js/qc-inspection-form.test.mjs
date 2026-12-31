import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import {
    checkDefect,
    checkMeasurement,
    checkQtySplit,
    compareToOrder,
    errorTarget,
    fillText,
    formatPercent,
    matchesFilter,
    summarizeLines,
    toScaled,
} from '../../resources/js/qc-inspection-form.js';

const source = readFileSync(new URL('../../resources/js/qc-inspection-form.js', import.meta.url), 'utf8');

test('a measurement is compared with the order the same way as on the saved inspection', () => {
    assert.deepEqual(compareToOrder('10.5', '10', 5), { percent: 5, over: false }, 'exactly at the limit stays inside it');
    assert.deepEqual(compareToOrder('10.51', '10', 5), { percent: 5.1, over: true });
    assert.deepEqual(compareToOrder('9.5', '10', 5), { percent: -5, over: false });
    assert.deepEqual(compareToOrder('9.4', '10', 5), { percent: -6, over: true });
    assert.deepEqual(compareToOrder('12', '12', 5), { percent: 0, over: false });
    // 0.1 + 0.2 style inputs must not tip a value over the limit.
    assert.deepEqual(compareToOrder('0.315', '0.3', 5), { percent: 5, over: false });
});

test('nothing is compared without a measurement or an exact ordered size', () => {
    assert.equal(compareToOrder('', '10', 5), null);
    assert.equal(compareToOrder('abc', '10', 5), null);
    assert.equal(compareToOrder('10', '', 5), null, 'an ordered length range has no single value');
    assert.equal(compareToOrder('10', '0', 5), null);
    assert.equal(compareToOrder('-4', '10', 5), null, 'a value the server refuses is marked invalid, not judged');
    assert.equal(toScaled(''), null);
    assert.equal(toScaled('12.5'), 125000);
});

test('percentages keep two decimals, the sign and the decimal mark of the user', () => {
    assert.equal(formatPercent(8.333333, '.'), '+8.33');
    assert.equal(formatPercent(-8.5, ','), '-8,5');
    assert.equal(formatPercent(0, '.'), '0');
    assert.equal(formatPercent(0.001, '.'), '0', 'a difference too small to show has no sign');
});

test('a measurement must be there when required and within the range the server accepts', () => {
    assert.equal(checkMeasurement({ value: '', required: true }), 'missing');
    assert.equal(checkMeasurement({ value: '', required: false }), null);
    assert.equal(checkMeasurement({ value: '', required: false, badInput: true }), 'range');
    assert.equal(checkMeasurement({ value: '0', required: true }), 'range');
    assert.equal(checkMeasurement({ value: '-1', required: false }), 'range');
    assert.equal(checkMeasurement({ value: '1000000', required: true }), 'range');
    assert.equal(checkMeasurement({ value: '999999.9999', required: true }), null);
    assert.equal(checkMeasurement({ value: '0.0001', required: true }), null);
});

test('filters narrow the list by state and by text', () => {
    const line = { search: '3 skd11 round 50 x 300', measured: false, over: true, ng: false };
    assert.equal(matchesFilter(line, 'all', ''), true);
    assert.equal(matchesFilter(line, 'pending', ''), true);
    assert.equal(matchesFilter(line, 'over', ''), true);
    assert.equal(matchesFilter(line, 'ng', ''), false);
    assert.equal(matchesFilter(line, 'all', '  SKD11 '), true);
    assert.equal(matchesFilter(line, 'all', 'skd11 300'), true, 'every word has to match, in any order');
    assert.equal(matchesFilter(line, 'all', 'skd11 flat'), false);
    assert.equal(matchesFilter(line, 'ng', 'skd11'), false);
});

test('the summary counts lines, photos of NG lines and the overall result', () => {
    const line = (values) => ({ measured: false, over: false, ng: false, photos: 0, touched: false, ...values });
    assert.deepEqual(summarizeLines([line(), line()]), { total: 2, measured: 0, over: 0, ng: 0, photos: 0, result: null });
    assert.equal(summarizeLines([line({ touched: true }), line()]).result, 'ok');
    assert.deepEqual(summarizeLines([
        line({ measured: true, touched: true }),
        line({ measured: true, over: true, touched: true, ng: true, photos: 2 }),
        // Photos chosen before the line went back to OK are not sent, so they do not count.
        line({ photos: 4 }),
    ]), { total: 3, measured: 2, over: 1, ng: 1, photos: 2, result: 'ng' });
});

test('a server error key points at its line', () => {
    assert.deepEqual(errorTarget('items.3.actual_width'), { index: 3, field: 'actual_width' });
    assert.deepEqual(errorTarget('attachments.12'), { index: 12, field: 'photos' });
    assert.deepEqual(errorTarget('attachments.12.0'), { index: 12, field: 'photos' });
    assert.equal(errorTarget('attachments'), null, 'a refusal of the whole inspection belongs to no line');
    assert.equal(errorTarget('items'), null);
});

test('copy fills named placeholders', () => {
    assert.equal(fillText(':measured of :total measured', { measured: 3, total: 45 }), '3 of 45 measured');
    assert.equal(fillText(':unknown stays', {}), ':unknown stays');
});

test('the form is sent through requestSubmit, so a refused save keeps the photos', () => {
    assert.match(source, /\.requestSubmit\(\)/);
    assert.doesNotMatch(source, /\bform\.submit\(\)/, 'form.submit() skips the file-preserving submit and reloads the page');
    assert.doesNotMatch(source, /innerHTML/);
});

test('an NG line needs its defect type, and only the open type needs a note', () => {
    const check = (values) => checkDefect({ isNg: true, type: '', note: '', openType: 'other', ...values });
    assert.equal(check({}), 'defectMissing');
    assert.equal(check({ type: 'rust' }), null, 'a named type says enough');
    assert.equal(check({ type: 'other' }), 'defectNoteMissing');
    assert.equal(check({ type: 'other', note: ' \n ' }), 'defectNoteMissing');
    assert.equal(check({ type: 'other', note: 'Oil stain' }), null);
    assert.equal(check({ isNg: false }), null, 'an OK line has no defect');
    assert.equal(check({ isNg: false, type: 'other' }), null, 'a type chosen before the line went back to OK is not judged');
});

test('good_qty and ng_qty split enforces OK vs NG invariants', () => {
    assert.deepEqual(checkQtySplit({ goodValue: '15', ngValue: '0', isNg: false }), []);
    assert.deepEqual(checkQtySplit({ goodValue: '14', ngValue: '1', isNg: true }), []);
    assert.deepEqual(checkQtySplit({ goodValue: '0', ngValue: '5', isNg: true }), []);
    assert.deepEqual(checkQtySplit({ goodValue: '14', ngValue: '1', isNg: false }), [{ field: 'ng', kind: 'ngQtyMustBeZero' }]);
    assert.deepEqual(checkQtySplit({ goodValue: '15', ngValue: '0', isNg: true }), [{ field: 'ng', kind: 'ngQtyRequired' }]);
    assert.deepEqual(checkQtySplit({ goodValue: '-1', ngValue: '0', isNg: false }), [{ field: 'good', kind: 'qtyRange' }]);
});
