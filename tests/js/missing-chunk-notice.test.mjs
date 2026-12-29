import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { installMissingChunkNotice } from '../../resources/js/missing-chunk-notice.js';

function fakeWindow({ dirty = false, toast = true } = {}) {
    const calls = { toasts: [], reloads: 0, confirmations: 0 };
    const win = new EventTarget();
    if (toast) win.AdasiToast = { show: (options) => calls.toasts.push(options) };
    win.AdasiUnsaved = { isDirty: () => dirty, showReloadConfirmation: () => { calls.confirmations += 1; } };
    win.location = { reload: () => { calls.reloads += 1; } };
    installMissingChunkNotice(win, (key) => key);
    return { win, calls };
}

test('a missing lazy file shows one notice and never reloads by itself', () => {
    const { win, calls } = fakeWindow();
    win.dispatchEvent(new Event('vite:preloadError'));
    win.dispatchEvent(new Event('vite:preloadError'));

    assert.equal(calls.toasts.length, 1);
    assert.equal(calls.toasts[0].autoClose, 0);
    assert.equal(calls.reloads, 0);
});

test('the reload action asks first when the page has unsaved input', () => {
    const clean = fakeWindow();
    clean.win.dispatchEvent(new Event('vite:preloadError'));
    clean.calls.toasts[0].actions[0].onClick();
    assert.equal(clean.calls.reloads, 1);

    const dirty = fakeWindow({ dirty: true });
    dirty.win.dispatchEvent(new Event('vite:preloadError'));
    dirty.calls.toasts[0].actions[0].onClick();
    assert.equal(dirty.calls.reloads, 0);
    assert.equal(dirty.calls.confirmations, 1);
});

test('a failure before the toast center starts is queued for it', () => {
    const { win } = fakeWindow({ toast: false });
    win.dispatchEvent(new Event('vite:preloadError'));
    assert.equal(win.__adasiToastQueue.length, 1);
});

test('app.js listens before the first lazy import can fail', () => {
    const app = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
    assert.ok(app.indexOf('installMissingChunkNotice();') > 0);
    assert.ok(app.indexOf('installMissingChunkNotice();') < app.indexOf('const pageComponents'));
});
