import test from 'node:test';
import assert from 'node:assert/strict';
import { adasiMultiSelect } from '../../resources/js/alpine/ui-primitives.js';

const origWindow = globalThis.window;
const origDocument = globalThis.document;
const origCustomEvent = globalThis.CustomEvent;
const origEvent = globalThis.Event;
const origMatchMedia = globalThis.matchMedia;

test.afterEach(() => {
    globalThis.window = origWindow;
    globalThis.document = origDocument;
    globalThis.CustomEvent = origCustomEvent;
    globalThis.Event = origEvent;
    globalThis.matchMedia = origMatchMedia;
});

function extractMultiSelectState({ selectedValues = [], options = [], disabled = false, placeholder = 'Choose...', disabledPlaceholder = 'Choose PO first...' } = {}) {
    let triggerFocused = 0;
    let searchFocused = 0;
    const nativeOptions = [];
    const dispatchedEvents = [];

    globalThis.window = {
        AdasiI18n: { t: (_key, params) => `Date: ${params?.date ?? ''}` },
        matchMedia: () => ({ matches: globalThis.__reduceMotionForTest === true }),
    };
    globalThis.document = {
        createElement: (tag) => ({ tag, value: '', textContent: '', selected: false, attributes: {}, setAttribute(k, v) { this.attributes[k] = v; } }),
    };
    globalThis.CustomEvent = class CustomEvent {
        constructor(type, init = {}) {
            this.type = type;
            this.detail = init.detail;
        }
    };
    globalThis.Event = class Event {
        constructor(type, init = {}) {
            this.type = type;
            this.bubbles = Boolean(init.bubbles);
        }
    };
    globalThis.matchMedia = () => ({ matches: globalThis.__reduceMotionForTest === true });

    const state = adasiMultiSelect({
        selectedValues,
        options,
        disabled,
        placeholder,
        disabledPlaceholder,
        selectedStateText: 'Selected',
    });

    const listChildren = [];
    state.$refs = {
        triggerButton: { focus() { triggerFocused++; } },
        searchInput: { focus() { searchFocused++; } },
        optionsList: { children: listChildren },
        nativeMultiSelect: {
            replaceChildren() { nativeOptions.length = 0; },
            appendChild(el) { nativeOptions.push(el); },
            dispatchEvent(ev) { dispatchedEvents.push(ev); },
        },
    };
    state.$watch = () => {};
    state.$nextTick = (fn) => fn();
    state.init();

    return {
        state,
        get triggerFocused() { return triggerFocused; },
        get searchFocused() { return searchFocused; },
        listChildren,
        dispatchedEvents,
    };
}

test('multiSelect keyboard navigation and toggleHighlighted operate within filtered options', () => {
    const ctx = extractMultiSelectState({
        options: [
            { value: '1', label: 'GR-001', description: 'Steel Plate', amount: 1250000000, receipt_amount: 1250000000, quantityLabel: '10.000', uom: 'PCS', searchKeywords: 'gr-001 1250000000' },
            { value: '2', label: 'GR-002', description: 'Aluminum Bar', amount: 50000000, receipt_amount: 50000000, quantityLabel: '250', uom: 'KG', searchKeywords: 'gr-002 50000000' },
        ],
    });
    const scrolled = [];
    ctx.listChildren.push(
        { scrollIntoView(opts) { scrolled.push({ idx: 0, opts }); } },
        { scrollIntoView(opts) { scrolled.push({ idx: 1, opts }); } },
    );

    ctx.state.open = true;
    ctx.state.navigate(1);
    assert.equal(ctx.state.highlightedIndex, 0);
    ctx.state.navigate(-1);
    assert.equal(ctx.state.highlightedIndex, 1);
    assert.equal(scrolled.length, 2);

    ctx.state.toggleHighlighted();
    assert.deepEqual([...ctx.state.selectedValues], ['2']);

    ctx.state.navigateTo(0);
    assert.equal(ctx.state.highlightedIndex, 0);
    ctx.state.toggleHighlighted();
    assert.deepEqual([...ctx.state.selectedValues], ['2', '1']);
    assert.equal(ctx.state.totalAmount, 1300000000);
});

test('multiSelect close restores focus to trigger only when requested and handles long amount formatting', () => {
    const ctx = extractMultiSelectState({
        selectedValues: ['1'],
        options: [
            { value: '1', label: 'GR-3WAY-2026-000123456', amount: 1250000000.5, receipt_amount: 1250000000.5, quantityLabel: '10.000', uom: 'PCS', searchKeywords: 'gr-3way' },
        ],
    });

    assert.equal(ctx.state.summaryDisplay.badgeText, '1 GR');
    assert.equal(ctx.state.summaryDisplay.text, 'GR-3WAY-2026-000123456');
    assert.match(ctx.state.summaryDisplay.totalFormatted, /^Rp\s1\.250\.000\.000,50$/);

    ctx.state.open = true;
    ctx.state.close(false);
    assert.equal(ctx.state.open, false);
    assert.equal(ctx.triggerFocused, 0);

    ctx.state.open = true;
    ctx.state.close(true);
    assert.equal(ctx.state.open, false);
    assert.equal(ctx.triggerFocused, 1);
});

test('multiSelect toggle scrolls the opened popover into view without a second focus-induced scroll', () => {
    const ctx = extractMultiSelectState({
        options: [{ value: '1', label: 'P20', searchKeywords: 'p20' }],
    });
    const calls = [];
    const focusOptions = [];
    ctx.state.$refs.popover = { scrollIntoView(opts) { calls.push(opts); } };
    ctx.state.$refs.searchInput = { focus(opts) { focusOptions.push(opts); } };

    ctx.state.toggle();
    assert.equal(ctx.state.open, true);
    assert.equal(calls.length, 1);
    assert.equal(calls[0].block, 'nearest');
    assert.equal(calls[0].behavior, 'smooth');
    assert.equal(focusOptions.length, 1);
    assert.equal(focusOptions[0].preventScroll, true);

    ctx.state.toggle();
    assert.equal(ctx.state.open, false);
    assert.equal(calls.length, 1);
});

test('multiSelect skips smooth scrolling when reduced motion is requested', () => {
    const ctx = extractMultiSelectState({ options: [{ value: '1', label: 'P20', searchKeywords: 'p20' }] });
    const calls = [];
    ctx.state.$refs.popover = { scrollIntoView(opts) { calls.push(opts); } };
    globalThis.__reduceMotionForTest = true;
    try {
        ctx.state.revealPopover();
    } finally {
        delete globalThis.__reduceMotionForTest;
    }
    assert.equal(calls[0].behavior, 'auto');
});