import assert from 'node:assert/strict';
import { test } from 'node:test';

import { mergePicked } from '../../resources/js/supplier-audit-assign.js';

test('the zoom returns the full selection: kept lines stay in order, new picks are appended', () => {
    assert.deepEqual(mergePicked(['b', 'a'], ['a', 'c', 'b']), ['b', 'a', 'c']);
});

test('a supplier unticked in the zoom leaves the lines, and picks are not duplicated', () => {
    assert.deepEqual(mergePicked(['a', 'b'], ['b', 'c', 'c']), ['b', 'c']);
    assert.deepEqual(mergePicked(['a'], []), []);
});
