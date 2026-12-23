import test from 'node:test';
import assert from 'node:assert/strict';

import { applyProxySelection, isLookupProxy, resolveLookupUrl, seedProxySelection, syncBrowseFieldDisplay } from '../../resources/js/lookup-proxy.js';

class FakeEl extends EventTarget {
    constructor(tagName, props = {}) {
        super();
        this.tagName = tagName;
        this.dataset = {};
        this.events = [];
        Object.assign(this, props);
    }

    dispatchEvent(event) {
        this.events.push(event.type);
        return super.dispatchEvent(event);
    }
}

const option = (value, textContent, selected = false) => ({ value, textContent, selected });

function fakeSelect({ multiple = false, options = [] } = {}) {
    const select = new FakeEl('SELECT', { multiple });
    select.options = options;
    select.appendChild = (node) => select.options.push(node);
    select.ownerDocument = { createElement: () => ({ value: '', textContent: '', selected: false }) };
    return select;
}

function withDocument(map, run) {
    const previous = globalThis.document;
    globalThis.document = { querySelector: (selector) => map[selector] ?? null };
    try {
        return run();
    } finally {
        globalThis.document = previous;
    }
}

function proxyField(dataset) {
    const field = new FakeEl('DIV');
    field.dataset = { lookupEntity: 'historical_materials', ...dataset };
    return field;
}

test('fields without data-lookup-proxy-for are left to the normal browse path', () => {
    const field = proxyField({});
    assert.equal(isLookupProxy(field), false);
    assert.equal(seedProxySelection(field, new Map()), false);
    assert.equal(applyProxySelection(field, [{ value: 'x' }], 'select'), false);
});

test('seed reads the selected options of a multiple select target', () => {
    const select = fakeSelect({ multiple: true, options: [option('', 'Choose'), option('SKD11|Flat', 'SKD11 (Flat)', true), option('S45C|Round', 'S45C', false)] });
    const field = proxyField({ lookupProxyFor: '#mat' });
    const map = new Map();
    withDocument({ '#mat': select }, () => seedProxySelection(field, map));
    assert.deepEqual([...map.keys()], ['SKD11|Flat']);
    assert.equal(map.get('SKD11|Flat').label, 'SKD11 (Flat)');
});

test('apply selects picked values, appends missing options and fires input + change', () => {
    const select = fakeSelect({ multiple: true, options: [option('SKD11|Flat', 'SKD11 (Flat)', true), option('S45C|Round', 'S45C')] });
    const field = proxyField({ lookupProxyFor: '#mat' });
    withDocument({ '#mat': select }, () => applyProxySelection(field, [
        { value: 'S45C|Round', label: 'S45C' },
        { value: 'SKD61|Hollow', label: 'SKD61 (Hollow)' },
    ], 'multi'));

    assert.deepEqual(select.options.filter((o) => o.selected).map((o) => o.value), ['S45C|Round', 'SKD61|Hollow']);
    assert.equal(select.options.at(-1).textContent, 'SKD61 (Hollow)');
    assert.deepEqual(select.events, ['input', 'change']);
    assert.deepEqual(field.events, ['adasi:lookup-picked']);
});

test('a single select keeps only the first pick', () => {
    const select = fakeSelect({ options: [option('a', 'A', true), option('b', 'B')] });
    const field = proxyField({ lookupProxyFor: '#sup' });
    withDocument({ '#sup': select }, () => applyProxySelection(field, [{ value: 'b' }, { value: 'a' }], 'select'));
    assert.deepEqual(select.options.filter((o) => o.selected).map((o) => o.value), ['b']);
});

test('input target receives the value, the label target the label, and submit fires when requested', () => {
    const form = new FakeEl('FORM');
    const hidden = new FakeEl('INPUT', { value: '', form });
    const label = new FakeEl('INPUT', { value: '' });
    const field = proxyField({ lookupEntity: 'comparison_prs', lookupProxyFor: '#prId', lookupProxyLabel: '#prSearch', lookupProxySubmit: '' });
    withDocument({ '#prId': hidden, '#prSearch': label }, () => applyProxySelection(field, [{ value: 'HASH123', label: 'REQ/11/2026/022' }], 'select'));

    assert.equal(hidden.value, 'HASH123');
    assert.equal(label.value, 'REQ/11/2026/022');
    assert.deepEqual(form.events, ['submit']);

    const seeded = new Map();
    withDocument({ '#prId': hidden, '#prSearch': label }, () => seedProxySelection(field, seeded));
    assert.equal(seeded.get('HASH123').label, 'REQ/11/2026/022');
});

test('a cancelled adasi:lookup-picked leaves the target untouched', () => {
    const select = fakeSelect({ options: [option('a', 'A', true), option('b', 'B')] });
    const field = proxyField({ lookupProxyFor: '#sup' });
    field.addEventListener('adasi:lookup-picked', (event) => event.preventDefault());
    withDocument({ '#sup': select }, () => applyProxySelection(field, [{ value: 'b' }], 'select'));
    assert.deepEqual(select.options.filter((o) => o.selected).map((o) => o.value), ['a']);
    assert.deepEqual(select.events, []);
});

test('an empty pick never submits the form', () => {
    const form = new FakeEl('FORM');
    const hidden = new FakeEl('INPUT', { value: 'OLD', form });
    const field = proxyField({ lookupProxyFor: '#prId', lookupProxySubmit: '' });
    withDocument({ '#prId': hidden }, () => applyProxySelection(field, [], 'select'));
    assert.equal(hidden.value, '');
    assert.deepEqual(form.events, []);
});

test('resolveLookupUrl adds live params from controls and drops empty ones', async () => {
    const { resolveLookupUrl } = await import('../../resources/js/lookup-proxy.js');
    const field = proxyField({ lookupUrl: '/v2/ADASI_PRD/ui/lookups/historical_materials?x=1', lookupParamsFrom: '{"supplier":"#sup","bad key":"#sup"}' });
    const select = { value: 'AbC123' };
    assert.equal(withDocument({ '#sup': select }, () => resolveLookupUrl(field)), '/v2/ADASI_PRD/ui/lookups/historical_materials?x=1&supplier=AbC123');
    select.value = '';
    assert.equal(withDocument({ '#sup': select }, () => resolveLookupUrl(field)), '/v2/ADASI_PRD/ui/lookups/historical_materials?x=1');
    assert.equal(resolveLookupUrl(proxyField({ lookupUrl: '/plain' })), '/plain');
});

test('a select inside x-ui.searchable-select is set through set-select-value, not by option writes', () => {
    const select = fakeSelect({ options: [option('', 'All'), option('SKD11|Flat', 'SKD11')] });
    select.id = 'vsBestMaterialSelect';
    select.closest = (sel) => (sel === '[x-data^="searchableSelect"]' ? {} : null);
    const field = proxyField({ lookupProxyFor: '#vsBestMaterialSelect' });
    const seen = [];
    const previousWindow = globalThis.window;
    globalThis.window = new EventTarget();
    globalThis.window.addEventListener('set-select-value', (event) => seen.push(event.detail));
    try {
        withDocument({ '#vsBestMaterialSelect': select }, () => applyProxySelection(field, [{ value: 'SKD11|Flat' }], 'select'));
    } finally {
        globalThis.window = previousWindow;
    }
    assert.deepEqual(seen, [{ id: 'vsBestMaterialSelect', value: 'SKD11|Flat' }]);
    assert.deepEqual(select.events, []);
    assert.equal(select.options[1].selected, false);
});

test('the native select of x-ui.multi-select is set through set-multi-value, not by option writes', () => {
    const select = fakeSelect({ multiple: true, options: [option('SKD11|Flat', 'SKD11'), option('S45C|Round', 'S45C')] });
    select.id = 'historicalMaterialSelect';
    select.getAttribute = (name) => (name === 'x-ref' ? 'nativeMultiSelect' : null);
    const field = proxyField({ lookupProxyFor: '#historicalMaterialSelect' });
    const seen = [];
    const previousWindow = globalThis.window;
    globalThis.window = new EventTarget();
    globalThis.window.addEventListener('set-multi-value', (event) => seen.push(event.detail));
    try {
        withDocument({ '#historicalMaterialSelect': select }, () => applyProxySelection(field, [{ value: 'SKD11|Flat' }, { value: 'S45C|Round' }], 'multi'));
    } finally {
        globalThis.window = previousWindow;
    }
    assert.deepEqual(seen, [{ id: 'historicalMaterialSelect', values: ['SKD11|Flat', 'S45C|Round'] }]);
    assert.deepEqual(select.events, []);
    assert.equal(select.options.some((o) => o.selected), false);
});

function browseField({ value = '', labels, textMode = false } = {}) {
    const clear = { hidden: false };
    const input = { value };
    const display = textMode ? input : { value: 'stale' };
    const field = {
        dataset: labels === undefined ? {} : { lookupLabels: labels },
        querySelector: (selector) => (selector.includes('clear') ? clear : display),
    };
    input.closest = () => field;
    return { input, display, clear };
}

test('a value written by script shows its label and toggles the clear button', () => {
    const picked = browseField({ value: '7', labels: '{"7":"November 2026"}' });
    syncBrowseFieldDisplay(picked.input);
    assert.equal(picked.display.value, 'November 2026');
    assert.equal(picked.clear.hidden, false);

    const reset = browseField({ value: '', labels: '{"7":"November 2026"}' });
    syncBrowseFieldDisplay(reset.input);
    assert.equal(reset.display.value, '');
    assert.equal(reset.clear.hidden, true);

    const unknown = browseField({ value: '9', labels: 'not json' });
    syncBrowseFieldDisplay(unknown.input);
    assert.equal(unknown.display.value, '9');

    const typed = browseField({ value: 'REQ/11', textMode: true });
    syncBrowseFieldDisplay(typed.input);
    assert.equal(typed.input.value, 'REQ/11');

    assert.doesNotThrow(() => syncBrowseFieldDisplay({ value: 'x' }));
});

test('lookup params skip empty and disabled controls', () => {
    const field = { dataset: {
        lookupUrl: '/exports/document-lookup?export_key=purchasing.pr',
        lookupParamsFrom: '{"period_id":"#period","start_date":"#start","status":"#status","BAD KEY":"#period"}',
    } };
    const url = withDocument({
        '#period': { value: ' 7 ' },
        '#start': { value: '2026-11-01', disabled: true },
        '#status': { value: '' },
    }, () => resolveLookupUrl(field));
    assert.equal(url, '/exports/document-lookup?export_key=purchasing.pr&period_id=7');
});
