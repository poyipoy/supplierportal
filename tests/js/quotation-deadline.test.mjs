import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createDeadlineClock, formatRemaining } from '../../resources/js/quotation-deadline.js';

const fixture = JSON.parse(readFileSync(new URL('../Fixtures/quotation-deadline-cases.json', import.meta.url), 'utf8'));

function node(extra = {}) {
    const attrs = {};

    return {
        textContent: '',
        disabled: false,
        dataset: {},
        attrs,
        setAttribute(name, value) { attrs[name] = String(value); },
        removeAttribute(name) { delete attrs[name]; },
        getAttribute(name) { return attrs[name] ?? null; },
        closest: () => null,
        ...extra,
    };
}

function setup({ deadline = '2026-11-02T04:00:00Z', serverNow = '2026-11-02T03:00:00Z', clientSkewMs = 0, lock = true, cancelled = false } = {}) {
    let clientNow = Date.parse(serverNow) + clientSkewMs;
    const timers = [];
    const remaining = node();
    const reason = node();
    const form = node({ dataset: cancelled ? { quotationCancelled: 'true' } : {} });
    const button = node({ closest: (selector) => (selector === 'form' ? form : null) });
    const element = node({
        dataset: {
            deadlineAt: deadline,
            serverNow,
            copy: JSON.stringify(fixture.copy.en),
            ...(lock ? { deadlineLock: '#btnSubmitQuotation', deadlineReason: '#why', deadlineReasonText: 'Offers closed. Save a draft.' } : {}),
        },
        querySelector: () => remaining,
    });
    const doc = { getElementById: () => null, querySelector: (selector) => ({ '#btnSubmitQuotation': button, '#why': reason }[selector] ?? null) };
    const clock = createDeadlineClock({
        element,
        doc,
        now: () => clientNow,
        schedule: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
        cancel: () => {},
    });

    return {
        clock,
        remaining,
        reason,
        button,
        timers,
        advance(ms) { clientNow += ms; timers.at(-1).fn(); },
    };
}

test('the remaining time reads the same as the server renders it', () => {
    for (const { seconds, en, id } of fixture.cases) {
        assert.equal(formatRemaining(seconds, fixture.copy.en), en, `en ${seconds}`);
        assert.equal(formatRemaining(seconds, fixture.copy.id), id, `id ${seconds}`);
    }
});

test('the clock follows the server, not the computer, and wakes on the next minute', () => {
    const page = setup({ clientSkewMs: 3 * 3600_000 });

    assert.equal(page.remaining.textContent, '1 hour left');
    assert.equal(page.timers.at(-1).ms, 60_000);
    assert.equal(page.button.disabled, false);
    assert.equal(page.reason.textContent, '');
});

test('closing disables only the submit button and says why, at the deadline second', () => {
    const page = setup({ serverNow: '2026-11-02T03:59:59Z' });

    assert.equal(page.button.disabled, false);
    page.advance(1000);

    assert.equal(page.remaining.textContent, 'Offers closed');
    assert.equal(page.button.disabled, true);
    assert.equal(page.button.getAttribute('aria-describedby'), 'why');
    assert.equal(page.reason.textContent, 'Offers closed. Save a draft.');
});

test('the reason is written once so a screen reader hears it once', () => {
    const page = setup({ serverNow: '2026-11-02T04:00:00Z' });
    let writes = 0;
    let text = page.reason.textContent;
    Object.defineProperty(page.reason, 'textContent', { get: () => text, set: (value) => { writes += 1; text = value; } });

    page.clock.tick();
    page.clock.tick();

    assert.equal(writes, 0);
});

test('a button re-enabled by another script is closed again', () => {
    const page = setup({ serverNow: '2026-11-02T05:00:00Z' });
    page.button.disabled = false;
    page.clock.tick();

    assert.equal(page.button.disabled, true);
});

test('an extension reported by the server reopens the button unless the quotation was cancelled', () => {
    for (const cancelled of [false, true]) {
        const page = setup({ serverNow: '2026-11-02T05:00:00Z', cancelled });
        page.clock.update('2026-11-03T04:00:00Z', '2026-11-02T05:00:00Z');

        assert.equal(page.button.disabled, cancelled);
        assert.equal(page.reason.textContent, '');
        assert.equal(page.button.getAttribute('aria-describedby'), null);
    }
});

test('the page module never announces the countdown and uses no innerHTML', () => {
    const source = readFileSync(new URL('../../resources/js/quotation-deadline.js', import.meta.url), 'utf8');

    assert.doesNotMatch(source, /innerHTML|aria-live/);
    const component = readFileSync(new URL('../../resources/views/components/procurement/quotation-deadline.blade.php', import.meta.url), 'utf8');
    assert.doesNotMatch(component, /aria-live|role="status"/);
});

test('app.js loads the module only where a deadline is on the page', () => {
    const app = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');

    assert.match(app, /hasMarker\('\[data-quotation-deadline\], \[data-quotation-deadline-dialog\]'\)/);
    assert.match(app, /import\('\.\/quotation-deadline'\)/);
});
