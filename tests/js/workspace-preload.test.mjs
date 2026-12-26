import assert from 'node:assert/strict';
import test from 'node:test';
import { bootEmbedReadiness } from '../../resources/js/embed-readiness.js';
import { createMenuPreloader } from '../../resources/js/workspace-preload.js';

const ORIGIN = 'http://localhost';

/** Clock that only moves when the test says so. */
function fakeClock() {
    let now = 0;
    let seq = 0;
    const jobs = new Map();
    return {
        setTimeout: (fn, ms) => { jobs.set(++seq, { at: now + ms, fn }); return seq; },
        clearTimeout: (id) => jobs.delete(id),
        advance(ms) {
            now += ms;
            for (const [id, job] of [...jobs].sort((a, b) => a[1].at - b[1].at)) {
                if (job.at <= now && jobs.delete(id)) job.fn();
            }
        },
    };
}

function setup(options = {}) {
    const clock = fakeClock();
    const log = [];
    const preloader = createMenuPreloader({
        dwellMs: 65,
        ttlMs: 10000,
        timers: clock,
        mount: (url) => { log.push(`mount ${url}`); return { url }; },
        discard: (page) => log.push(`discard ${page.url}`),
        ...options,
    });
    return { clock, log, preloader };
}

test('a menu page loads once the pointer has rested on its link and is handed over exactly once', () => {
    const { clock, log, preloader } = setup();

    preloader.point('/orders');
    clock.advance(64);
    assert.deepEqual(log, [], 'nothing loads before the dwell time has passed');
    clock.advance(1);
    assert.deepEqual(log, ['mount /orders']);

    preloader.point('/orders');
    assert.deepEqual(log, ['mount /orders'], 'pointing at the same link again must not load the page twice');

    assert.deepEqual(preloader.take('/orders'), { url: '/orders' });
    assert.equal(preloader.take('/orders'), null, 'the caller owns the page after the first take');
    clock.advance(20000);
    assert.deepEqual(log, ['mount /orders'], 'a page that was handed over is never discarded by the preloader');
});

test('moving the pointer across the menu loads nothing', () => {
    const { clock, log, preloader } = setup();
    for (const url of ['/a', '/b', '/c', '/d']) {
        preloader.point(url);
        clock.advance(30);
        preloader.leave();
    }
    clock.advance(1000);
    assert.deepEqual(log, []);
});

test('at most one page is held, and it is dropped after its time to live', () => {
    const { clock, log, preloader } = setup();
    preloader.point('/a');
    clock.advance(65);
    preloader.point('/b');
    clock.advance(65);
    assert.deepEqual(log, ['mount /a', 'discard /a', 'mount /b']);

    preloader.leave();
    clock.advance(9999);
    assert.equal(log.length, 3, 'a page stays available for a moment after the pointer left');
    clock.advance(1);
    assert.equal(log.at(-1), 'discard /b');
    assert.equal(preloader.take('/b'), null);
});

test('opening another page discards the held one', () => {
    const { clock, log, preloader } = setup();
    preloader.point('/a');
    clock.advance(65);
    assert.equal(preloader.take('/b'), null);
    assert.deepEqual(log, ['mount /a', 'discard /a']);
});

test('a page waits while the shell is busy and starts only if the pointer is still on the link', () => {
    let free = false;
    const { clock, log, preloader } = setup({ canStart: () => free });

    preloader.point('/a');
    clock.advance(65);
    assert.deepEqual(log, []);
    free = true;
    preloader.resume();
    assert.deepEqual(log, ['mount /a']);
    preloader.clear();

    free = false;
    preloader.point('/b');
    clock.advance(65);
    preloader.leave();
    free = true;
    preloader.resume();
    assert.deepEqual(log, ['mount /a', 'discard /a'], 'the pointer had left, so nothing may load');
});

test('pressing the button starts the load at once, and clear() leaves nothing behind', () => {
    const { clock, log, preloader } = setup();
    preloader.point('/a', 0);
    assert.deepEqual(log, ['mount /a']);
    preloader.clear();
    clock.advance(20000);
    assert.deepEqual(log, ['mount /a', 'discard /a']);
    assert.equal(preloader.take('/a'), null);
});

function embeddedWindow(href) {
    const sent = [];
    const win = {
        document: Object.assign(new EventTarget(), {
            readyState: 'complete',
            documentElement: { dataset: { workspaceEmbed: 'true' } },
        }),
        top: {},
        location: { origin: ORIGIN, href },
        history: { state: { kept: true }, replaceState(state, _title, url) { win.location.href = url; win.history.state = state; } },
        fetch: async (input, init) => {
            sent.push({ url: String(input), prefetch: new Headers(init?.headers).get('X-Adasi-Prefetch'), accept: new Headers(init?.headers).get('Accept') });
            return { ok: true, status: 200 };
        },
        Headers,
        Request: class FakeRequest {},
        CustomEvent: class FakeCustomEvent { constructor(type) { this.type = type; } },
        dispatchEvent: () => {},
        addEventListener: () => {},
        setTimeout,
        clearTimeout,
        requestAnimationFrame: (fn) => setTimeout(fn, 0),
    };
    win.self = win;
    return { win, sent };
}

test('a page loaded ahead marks its reads as speculative until it is opened, then repeats only its list feed', async () => {
    const { win, sent } = embeddedWindow(`${ORIGIN}/orders?status=active&_embed=preload`);
    const readiness = bootEmbedReadiness(win);

    assert.equal(win.location.href, `${ORIGIN}/orders?status=active&_embed=1`, 'the page must not see or link to the marker');
    assert.deepEqual(win.history.state, { kept: true });

    const feed = `${ORIGIN}/orders/grid-data?page=1`;
    await win.fetch(feed, { headers: { Accept: 'application/json' }, signal: AbortSignal.abort() });
    await win.fetch('/orders/summary');
    await win.fetch('/orders/42/cancel', { method: 'POST' });
    await win.fetch('https://cdn.example.test/lib.js');
    assert.deepEqual(sent.map(({ url, prefetch }) => [url, prefetch]), [
        [feed, '1'],
        ['/orders/summary', '1'],
        ['/orders/42/cancel', null],
        ['https://cdn.example.test/lib.js', null],
    ]);
    assert.equal(sent[0].accept, 'application/json', 'existing headers must survive');

    sent.length = 0;
    const repeatListFeeds = readiness.adopt();
    await win.fetch('/orders/grid-data?page=2');
    assert.deepEqual(sent, [{ url: '/orders/grid-data?page=2', prefetch: null, accept: null }], 'an opened page is an ordinary page');

    sent.length = 0;
    await repeatListFeeds();
    assert.deepEqual(sent, [{ url: feed, prefetch: null, accept: 'application/json' }]);

    sent.length = 0;
    await readiness.adopt()();
    assert.deepEqual(sent, [], 'adopting twice must not repeat the feed again');
});

test('an embedded page tells the shell when the pointer reaches, leaves and presses a link that opens a record', async () => {
    const { bootWorkspaceEmbedBridge } = await import('../../resources/js/workspace-embed-bridge.js');
    const previous = { window: globalThis.window, document: globalThis.document, Window: globalThis.Window };
    const listeners = {};
    const told = [];
    class FakeWindow {}
    const parent = Object.assign(new FakeWindow(), {
        location: { origin: ORIGIN, href: `${ORIGIN}/` },
        AdasiWorkspaceShell: {
            showToast: () => {},
            syncPreferencesFromEmbed: () => {},
            notifyEmbedBooted: () => {},
            notifyEmbedReady: () => {},
            pointAtRecordLink: (link, options) => told.push(options?.pressed ? `press ${link.name}` : `reach ${link.name}`),
            leaveRecordLink: () => told.push('leave'),
        },
    });
    const child = Object.assign(new FakeWindow(), {
        top: parent,
        parent,
        location: { origin: ORIGIN, href: `${ORIGIN}/orders?_embed=1` },
        history: { pushState: () => {}, replaceState: () => {} },
        addEventListener: () => {},
    });
    child.self = child;
    globalThis.Window = FakeWindow;
    globalThis.window = child;
    globalThis.document = { addEventListener: (type, listener) => (listeners[type] ??= []).push(listener) };

    try {
        bootWorkspaceEmbedBridge();
        const record = { name: 'order 42', contains: (node) => node === record || node === icon };
        const icon = { closest: (selector) => (selector.includes('a[data-ag-drill="true"][href]') ? record : null) };
        const checkbox = { closest: () => null };
        const fire = (type, target, event = {}) => listeners[type].forEach((listener) => listener({
            target, relatedTarget: null, pointerType: 'mouse', button: 0, ...event,
        }));

        fire('pointerover', checkbox);
        fire('pointerdown', checkbox);
        assert.deepEqual(told, [], 'only links that open a record count');

        fire('pointerover', icon, { relatedTarget: checkbox });
        fire('pointerover', icon, { relatedTarget: icon });
        fire('pointerout', icon, { relatedTarget: icon });
        fire('pointerdown', icon, { button: 2 });
        fire('pointerdown', icon);
        fire('pointerout', icon, { relatedTarget: checkbox });
        fire('pointerover', icon, { pointerType: 'touch' });
        assert.deepEqual(told, ['reach order 42', 'press order 42', 'leave']);
    } finally {
        for (const [name, value] of Object.entries(previous)) {
            if (value === undefined) delete globalThis[name];
            else globalThis[name] = value;
        }
    }
});

test('an ordinary embedded page sends its requests unchanged', async () => {
    const { win, sent } = embeddedWindow(`${ORIGIN}/orders?_embed=1`);
    const readiness = bootEmbedReadiness(win);
    await win.fetch('/orders/grid-data?page=1');
    await readiness.adopt()();
    assert.deepEqual(sent, [{ url: '/orders/grid-data?page=1', prefetch: null, accept: null }]);
});
