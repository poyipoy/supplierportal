import test from 'node:test';
import assert from 'node:assert/strict';

import { bootComparisonFlush, formatPeriodRange, periodRange } from '../../resources/js/comparison-flush.js';

function createZoomDomHarness({ disabledField = false, disabledTrigger = false, disabledDisplay = false } = {}) {
    class FakeElement {
        constructor({ attrs = [], classes = [], parent = null } = {}) {
            this.attrs = new Set(attrs);
            this.classes = new Set(classes);
            this.parent = parent;
            this.children = [];
            this.classList = { contains: (name) => this.classes.has(name) };
            this.clickCount = 0;
            this.disabled = false;
        }
        matches(selector) {
            return selector.split(',').map((part) => part.trim()).some((token) => {
                if (token.startsWith('.')) return this.classes.has(token.slice(1));
                if (token.startsWith('[') && token.endsWith(']')) return this.attrs.has(token.slice(1, -1));
                return false;
            });
        }
        closest(selector) {
            for (let cur = this; cur; cur = cur.parent) {
                if (cur.matches(selector)) return cur;
            }
            return null;
        }
        querySelector(selector) {
            for (const child of this.children) {
                if (child.matches(selector)) return child;
                const nested = child.querySelector(selector);
                if (nested) return nested;
            }
            return null;
        }
        click() {
            this.clickCount += 1;
        }
    }

    const wrapper = new FakeElement({ classes: ['ui-comparison-zoom'] });
    const display = new FakeElement({ attrs: ['data-comparison-zoom-display'], parent: wrapper });
    display.disabled = disabledDisplay;
    const proxy = new FakeElement({ attrs: ['data-ui-browse-field'], classes: disabledField ? ['is-disabled'] : [], parent: wrapper });
    const trigger = new FakeElement({ attrs: ['data-ui-browse-trigger'], parent: proxy });
    trigger.disabled = disabledTrigger;
    proxy.children.push(trigger);
    wrapper.children.push(display, proxy);

    return { FakeElement, wrapper, display, proxy, trigger };
}

test('periodRange spans the picked monthly periods', () => {
    assert.deepEqual(periodRange([
        { meta: { year: 2026, month: 3 } },
        { meta: { year: 2025, month: 11 } },
        { meta: { year: '2026', month: '1' } },
    ]), { from: '2025-11', to: '2026-03' });
});

test('periodRange treats a period without month as the whole year', () => {
    assert.deepEqual(periodRange([{ meta: { year: 2024, month: null } }]), { from: '2024-01', to: '2024-12' });
    assert.deepEqual(periodRange([{ meta: { year: 2024 } }, { meta: { year: 2025, month: 2 } }]), { from: '2024-01', to: '2025-02' });
});

test('periodRange ignores items without usable meta', () => {
    assert.equal(periodRange([]), null);
    assert.equal(periodRange(undefined), null);
    assert.equal(periodRange([{ meta: {} }, { meta: { year: 'x' } }, { meta: { year: 2025, month: 13 } }]), null);
    assert.deepEqual(periodRange([{ meta: { year: 2025, month: 13 } }, { meta: { year: 2025, month: 6 } }]), { from: '2025-06', to: '2025-06' });
});

test('formatPeriodRange renders one label for a single month and an en dash range otherwise', () => {
    assert.equal(formatPeriodRange('2025-09', '2025-09', 'en'), 'Sep 2025');
    assert.equal(formatPeriodRange('2025-09', '2026-12', 'en'), 'Sep 2025 – Dec 2026');
    assert.equal(formatPeriodRange('', '2026-12', 'en'), '');
    assert.equal(formatPeriodRange('2025-9', '2026-12', 'en'), '');
});

test('bootComparisonFlush activates comparison zoom displays on click and zoom keys', () => {
    const prevDocument = globalThis.document;
    const prevWindow = globalThis.window;
    const prevElement = globalThis.Element;

    const listeners = {};
    const openedCalls = [];
    const { FakeElement, display, proxy, trigger } = createZoomDomHarness();

    globalThis.Element = FakeElement;
    globalThis.document = {
        addEventListener: (type, handler) => {
            (listeners[type] ||= []).push(handler);
        },
        documentElement: { lang: 'en' },
    };
    globalThis.window = {
        AdasiLookupModal: {
            openForField: (fieldEl, triggerEl) => openedCalls.push([fieldEl, triggerEl]),
        },
    };

    try {
        bootComparisonFlush();
        const emit = (type, extra = {}) => {
            let prevented = false;
            const event = {
                type,
                target: display,
                preventDefault: () => { prevented = true; },
                ...extra,
            };
            (listeners[type] || []).forEach((handler) => handler(event));
            return prevented;
        };

        emit('click');
        assert.deepEqual(openedCalls.at(-1), [proxy, display]);

        for (const keyEvent of [
            { key: 'Enter' },
            { key: ' ' },
            { key: 'ArrowDown', altKey: true },
            { key: 'b', ctrlKey: true },
            { key: 'B', metaKey: true },
        ]) {
            openedCalls.length = 0;
            const prevented = emit('keydown', keyEvent);
            assert.equal(prevented, true);
            assert.deepEqual(openedCalls, [[proxy, display]]);
        }

        openedCalls.length = 0;
        assert.equal(emit('keydown', { key: 'Tab' }), false);
        assert.equal(emit('keydown', { key: 'b', ctrlKey: true, altKey: true }), false);
        assert.equal(openedCalls.length, 0);

        // Falls back to trigger click when AdasiLookupModal is not mounted yet.
        globalThis.window = {};
        emit('click');
        assert.equal(trigger.clickCount, 1);

        // Disabled field or trigger does not invoke lookup or click trigger.
        const disabledHarness = createZoomDomHarness({ disabledField: true });
        globalThis.window = {
            AdasiLookupModal: {
                openForField: (fieldEl, triggerEl) => openedCalls.push([fieldEl, triggerEl]),
            },
        };
        (listeners.click || []).forEach((handler) => handler({ type: 'click', target: disabledHarness.display, preventDefault: () => {} }));
        assert.equal(openedCalls.length, 0);
        assert.equal(disabledHarness.trigger.clickCount, 0);
    } finally {
        globalThis.document = prevDocument;
        globalThis.window = prevWindow;
        globalThis.Element = prevElement;
    }
});
