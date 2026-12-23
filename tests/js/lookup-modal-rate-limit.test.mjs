import test from 'node:test';
import assert from 'node:assert/strict';

import {
    LOOKUP_BLOCK_SIZE,
    LOOKUP_DEFAULT_WINDOW,
    computeLookupWindowSize,
    createLookupRateLimitRetry,
    createLookupRecordWindow,
    fetchLookupBlock,
    lookupRetryAfterSeconds,
} from '../../resources/js/lookup-modal-window.js';

const response = ({ status = 200, headers = {}, body = {} } = {}) => ({
    status,
    ok: status >= 200 && status < 300,
    headers: { get: (name) => headers[name] ?? null },
    json: async () => body,
});

test('a full window of the largest size costs one request per query, not three', async () => {
    const maxWindow = computeLookupWindowSize(100000, 20);
    assert.equal(maxWindow, 50);
    assert.equal(LOOKUP_BLOCK_SIZE >= maxWindow, true, 'one block must cover the biggest window');
    assert.equal(LOOKUP_DEFAULT_WINDOW <= LOOKUP_BLOCK_SIZE, true);

    const fetched = [];
    const win = createLookupRecordWindow({
        blockSize: LOOKUP_BLOCK_SIZE,
        fetchBlock: async (page) => {
            fetched.push(page);
            return { rows: Array.from({ length: LOOKUP_BLOCK_SIZE }, (_, i) => ({ value: `r${i}` })), total: 400 };
        },
    });
    const first = await win.load(0, maxWindow);
    assert.equal(first.rows.length, maxWindow);
    assert.deepEqual(fetched, [1]);

    win.reset();
    await win.load(0, maxWindow);
    assert.deepEqual(fetched, [1, 1], 'every filter change is exactly one request');
});

test('Retry-After is honoured, bounded, and defaults safely', () => {
    assert.equal(lookupRetryAfterSeconds('9'), 9);
    assert.equal(lookupRetryAfterSeconds('8.2'), 9);
    assert.equal(lookupRetryAfterSeconds('99999'), 60);
    for (const raw of [null, undefined, '', '0', '-3', 'Wed, 16 Dec 2026 09:26:33 GMT']) {
        assert.equal(lookupRetryAfterSeconds(raw), 5, `default for ${String(raw)}`);
    }
});

test('fetchLookupBlock turns a 429 into a retryable error carrying Retry-After', async () => {
    const fetchImpl = async () => response({ status: 429, headers: { 'Retry-After': '9' } });
    await assert.rejects(
        fetchLookupBlock('/x', undefined, { fetchImpl, win: null }),
        (err) => err.status === 429 && err.retryAfter === 9,
    );
});

test('fetchLookupBlock keeps the session hand-over, other failures, and the success shape', async () => {
    const handled = [];
    const win = { AdasiSessionSync: { handleActionResponse: (res) => handled.push(res.status) } };
    await assert.rejects(
        fetchLookupBlock('/x', undefined, { fetchImpl: async () => response({ status: 419 }), win }),
        (err) => err.name === 'AbortError',
    );
    assert.deepEqual(handled, [419]);

    await assert.rejects(
        fetchLookupBlock('/x', undefined, { fetchImpl: async () => response({ status: 500 }), win }),
        (err) => err.message === 'HTTP 500' && err.status === undefined,
    );

    const ok = await fetchLookupBlock('/x', undefined, {
        fetchImpl: async () => response({ body: { rows: [{ value: 'a' }], pagination: { total: '7' } } }),
        win,
    });
    assert.deepEqual(ok.rows, [{ value: 'a' }]);
    assert.equal(ok.total, 7);
});

test('rate-limit retry waits out Retry-After, runs once per schedule, and is bounded', () => {
    const timers = [];
    const cleared = [];
    let retried = 0;
    const retry = createLookupRateLimitRetry({
        retry: () => { retried += 1; },
        setTimer: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
        clearTimer: (id) => cleared.push(id),
        maxRetries: 2,
    });

    assert.equal(retry.schedule(new Error('HTTP 500')), null, 'only 429 is retryable');
    assert.equal(retry.schedule({ status: 429, retryAfter: 9 }), 9);
    assert.equal(timers[0].ms, 9000);
    timers[0].fn();
    assert.equal(retried, 1);

    assert.equal(retry.schedule({ status: 429, retryAfter: 4 }), 4);
    timers[1].fn();
    assert.equal(retried, 2);

    assert.equal(retry.schedule({ status: 429, retryAfter: 4 }), null, 'bounded: a third 429 falls back to the generic error');
    assert.equal(timers.length, 2, 'no extra timer once exhausted');

    retry.reset();
    assert.equal(retry.schedule({ status: 429, retryAfter: 1 }), 1, 'a successful load re-arms the retry');
});

test('rate-limit retry cancels a pending timer when the user reloads or closes the dialog', () => {
    const cleared = [];
    const retry = createLookupRateLimitRetry({
        retry: () => assert.fail('must not fire after cancel'),
        setTimer: () => 42,
        clearTimer: (id) => cleared.push(id),
    });
    retry.schedule({ status: 429, retryAfter: 9 });
    retry.cancel();
    retry.cancel();
    assert.deepEqual(cleared, [42], 'cancelled once, idempotent afterwards');
});
