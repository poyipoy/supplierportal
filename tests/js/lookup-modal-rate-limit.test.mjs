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

test('fetchLookupBlock accepts valid rows[] (empty, entity, export lookup) and rejects malformed HTTP 200 payloads', async () => {
    // 1. Valid empty rows[] succeeds
    const emptyRes = await fetchLookupBlock('/ui/lookups/suppliers', undefined, {
        fetchImpl: async () => response({ body: { entity: 'suppliers', rows: [], pagination: { total: 0 } } }),
        win: null,
    });
    assert.deepEqual(emptyRes.rows, []);
    assert.equal(emptyRes.total, 0);

    // 2. Valid export document lookup rows[] succeeds
    const exportRes = await fetchLookupBlock('/exports/document-lookup?export_key=purchasing.po', undefined, {
        fetchImpl: async () => response({
            body: {
                entity: 'export_documents',
                rows: [{ value: 'PO/12/2026/001', label: 'PO/12/2026/001', cells: { po_number: 'PO/12/2026/001' } }],
                pagination: { total: 1 },
            },
        }),
        win: null,
    });
    assert.equal(exportRes.rows.length, 1);
    assert.equal(exportRes.rows[0].value, 'PO/12/2026/001');
    assert.equal(exportRes.total, 1);

    // 3. Corrupted JSON rejects
    await assert.rejects(
        fetchLookupBlock('/ui/lookups/suppliers', undefined, {
            fetchImpl: async () => ({
                status: 200,
                ok: true,
                headers: { get: () => null },
                json: async () => { throw new SyntaxError('Unexpected end of JSON'); },
            }),
            win: null,
        }),
        SyntaxError,
    );

    // 4. Malformed HTTP 200 payloads (missing rows, AG Grid data[], non-array rows, non-object row elements, null, array) MUST reject
    const malformedBodies = [
        {},
        null,
        [],
        { data: [{ value: 'wrong-contract-key' }], pagination: { total: 1 } },
        { rows: null, pagination: { total: 0 } },
        { rows: 'not-an-array', pagination: { total: 1 } },
        { rows: { 0: { value: 'a' } }, pagination: { total: 1 } },
        { rows: [null], pagination: { total: 1 } },
        { rows: ['bad-row'], pagination: { total: 1 } },
    ];
    for (const body of malformedBodies) {
        await assert.rejects(
            fetchLookupBlock('/ui/lookups/suppliers', undefined, {
                fetchImpl: async () => response({ body }),
                win: null,
            }),
            /Invalid lookup response/,
            `Malformed payload ${JSON.stringify(body)} must reject instead of returning silent empty`,
        );
    }

    // 5. Valid rows[] when pagination is omitted must NOT drop rows to total=0
    const noPaginationWindow = createLookupRecordWindow({
        blockSize: LOOKUP_BLOCK_SIZE,
        fetchBlock: async () => fetchLookupBlock('/ui/lookups/suppliers', undefined, {
            fetchImpl: async () => response({ body: { rows: [{ value: 's1' }, { value: 's2' }] } }),
            win: null,
        }),
    });
    const noPaginationRes = await noPaginationWindow.load(0, 20);
    assert.deepEqual(noPaginationRes.rows.map((r) => r.value), ['s1', 's2']);
    assert.equal(noPaginationRes.total, 2);

    // 6. Unsafe or cross-origin lookup URLs must be rejected before invoking fetchImpl
    let unsafeCalled = false;
    const portalWin = { location: { origin: 'https://portal.test' } };
    for (const badUrl of ['https://evil.test/ui/lookups/suppliers', '//evil.test/x', '/\\evil.test/x', 'javascript:alert(1)']) {
        await assert.rejects(
            fetchLookupBlock(badUrl, undefined, {
                fetchImpl: async () => { unsafeCalled = true; return response({ body: { rows: [] } }); },
                win: portalWin,
            }),
            /Invalid lookup URL/,
            `fetchLookupBlock must refuse unsafe URL ${badUrl}`,
        );
    }
    assert.equal(unsafeCalled, false);
});

test('createLookupRecordWindow does not cache failed malformed blocks and recovers cleanly on retry/reset', async () => {
    let attempt = 0;
    const win = createLookupRecordWindow({
        blockSize: LOOKUP_BLOCK_SIZE,
        fetchBlock: async (page) => {
            attempt += 1;
            if (attempt === 1) {
                return fetchLookupBlock(`/ui/lookups/suppliers?page=${page}`, undefined, {
                    fetchImpl: async () => response({ body: { data: [{ value: 'bad-key' }] } }),
                    win: null,
                });
            }
            return fetchLookupBlock(`/ui/lookups/suppliers?page=${page}`, undefined, {
                fetchImpl: async () => response({ body: { rows: [{ value: 'sup1' }, { value: 'sup2' }], pagination: { total: 2 } } }),
                win: null,
            });
        },
    });

    await assert.rejects(win.load(0, 20), /Invalid lookup response/);
    assert.equal(win.total, null, 'failed fetch must not poison cached total');

    const recovered = await win.load(0, 20);
    assert.deepEqual(recovered.rows.map((r) => r.value), ['sup1', 'sup2']);
    assert.equal(recovered.total, 2);
});
