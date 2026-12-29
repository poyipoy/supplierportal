import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { installI18n } from './i18n-fixture.mjs';

// Only the pure helpers: remaining time and queue place shown in the import modal.
function helpers(locale) {
    const source = readFileSync(new URL('../../resources/js/local-procurement-import.js', import.meta.url), 'utf8')
        .replace("import { t as globalT } from './i18n.js';", 'const globalT = (...args) => window.AdasiI18n.t(...args);')
        .replace(/^export /gm, '');
    const window = installI18n({}, locale);
    const document = { getElementById: () => null, querySelectorAll: () => [], addEventListener() {}, readyState: 'complete' };
    const context = { window, document, console };
    vm.runInNewContext(`${source}\nwindow.__helpers = { formatRemaining, queueHelp };`, context);
    return window.__helpers;
}

test('remaining time is shown in seconds under a minute and in whole minutes above it', () => {
    const { formatRemaining } = helpers('en');
    assert.equal(formatRemaining(42), 'About 42 s left');
    assert.equal(formatRemaining(61), 'About 2 min left');
    assert.equal(formatRemaining(0), '');
    assert.equal(formatRemaining(null), '');
    assert.equal(helpers('id').formatRemaining(130), 'Sekitar 3 mnt lagi');
});

test('a waiting import names its place in the queue before the usual help', () => {
    const { queueHelp } = helpers('en');
    assert.match(queueHelp({ queue_position: 3 }), /^Position 3 in the queue\. The file is waiting for review\./);
    assert.equal(queueHelp({ queue_position: null }), queueHelp({}));
});
