import assert from 'node:assert/strict';
import test from 'node:test';
import { formatGrouped, fromPasted, fromPlain, toPlain } from '../../resources/js/grouped-amount-input.js';

test('groups thousands while typing and keeps two decimals', () => {
    assert.equal(formatGrouped('150000000'), '150.000.000');
    assert.equal(formatGrouped('1.500,'), '1.500,');
    assert.equal(formatGrouped('1500,509'), '1.500,50');
    assert.equal(formatGrouped('007'), '7');
    assert.equal(formatGrouped(''), '');
});

test('submits a plain decimal and restores a stored one', () => {
    assert.equal(toPlain('150.000.000,5'), '150000000.5');
    assert.equal(toPlain('1.500,'), '1500');
    assert.equal(fromPlain('150000000.00'), '150.000.000');
    assert.equal(fromPlain('1500.50'), '1.500,50');
});

test('reads pasted amounts in either convention', () => {
    assert.equal(fromPasted('Rp 1.500.000'), '1.500.000');
    assert.equal(fromPasted('1,500,000.50'), '1.500.000,50');
    assert.equal(fromPasted('1500.50'), '1.500,50');
});
