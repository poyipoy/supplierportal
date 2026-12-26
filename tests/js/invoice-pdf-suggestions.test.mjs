import test from 'node:test';
import assert from 'node:assert/strict';
import { bootInvoicePdfSuggestions } from '../../resources/js/invoice-pdf-suggestions.js';

const MESSAGES = {
    suggestion: 'Read: :value',
    matches: 'Matches',
    vat_differs: 'Differs: :value',
    number_file_name: 'Rename to :file',
    number_file_name_unfit: 'Unfit',
    number_locked: 'Locked :number :file',
    tax_number_file_name: 'Rename the tax file to :file',
    tax_number_locked: 'Tax locked :number',
    reading: 'Reading PDF...',
    unreadable: 'Unreadable',
    found: 'Found: :fields',
    none: 'None',
    fields: {
        invoiceNumber: 'number', invoiceDate: 'date', dpp: 'DPP', vat: 'VAT', taxInvoiceNumber: 'tax number',
    },
};

// Just enough DOM for the module: attributes, `tag#id[attr="value"]:last-child` lookups and bubbling events.
class Node {
    constructor(tag, attributes = {}, ...children) {
        this.tagName = tag.toUpperCase();
        this.attributes = attributes;
        this.children = children;
        this.listeners = {};
        this.textContent = '';
        this.value = '';
        this.hidden = false;
        this.readOnly = false;
        this.files = [];
        for (const child of children) child.parent = this;
    }

    get id() { return this.attributes.id; }

    get dataset() {
        return Object.fromEntries(Object.entries(this.attributes)
            .filter(([name]) => name.startsWith('data-'))
            .map(([name, value]) => [name.slice(5).replace(/-(\w)/g, (m, letter) => letter.toUpperCase()), value]));
    }

    matches(selector) {
        const [, tag, id, attribute, value, last] = /^([a-z]+)?(?:#([\w-]+))?(?:\[([\w-]+)(?:="([^"]*)")?\])?(:last-child)?$/.exec(selector);

        return (!tag || this.tagName === tag.toUpperCase())
            && (!id || this.id === id)
            && (!attribute || (attribute in this.attributes && (value === undefined || this.attributes[attribute] === value)))
            && (!last || this.parent?.children.at(-1) === this);
    }

    querySelector(selector) {
        for (const child of this.children) {
            const found = child.matches(selector) ? child : child.querySelector(selector);
            if (found) return found;
        }

        return null;
    }

    closest(selector) {
        for (let node = this; node; node = node.parent) {
            if (node.matches(selector)) return node;
        }

        return null;
    }

    addEventListener(type, listener) { (this.listeners[type] ??= []).push(listener); }

    setAttribute(name, value) { this.attributes[name] = String(value); }

    getAttribute(name) { return this.attributes[name] ?? null; }

    dispatchEvent(event) {
        for (let node = this; node; node = node.parent) {
            for (const listener of node.listeners[event.type] ?? []) {
                listener({ type: event.type, target: this, detail: event.detail });
            }
        }

        return true;
    }

    focus() { this.focused = true; }
}

const el = (tag, attributes, ...children) => new Node(tag, attributes, ...children);

function slot(name) {
    return el('div', { 'data-pdf-suggestion': name },
        el('span', { 'data-pdf-suggestion-text': '' }),
        el('button', { 'data-pdf-suggestion-use': '' }),
        el('p', { 'data-pdf-suggestion-warning': '' }, el('svg', {}), el('span', {})));
}

const tick = (ms = 10) => new Promise((resolve) => setTimeout(resolve, ms));

/** The form as the partials render it, with a reader whose results the test hands out. */
function setup({ viewOverrides = {} } = {}) {
    const inputs = {
        invoiceNumber: el('input', { id: 'invoice-number' }),
        invoiceDate: el('input', { name: 'invoice_date' }),
        dpp: el('input', { id: 'invoice-amount' }),
        vat: el('input', { id: 'tax-amount' }),
        taxInvoiceNumber: el('input', { id: 'tax_invoice_number' }),
    };
    const files = { invoice: el('input', { id: 'file_invoice' }), tax: el('input', { id: 'file_tax_invoice' }) };
    const script = el('script', { 'data-invoice-pdf-messages': '' });
    script.textContent = JSON.stringify(MESSAGES);
    const announcer = el('p', { 'data-invoice-pdf-announcer': '' });
    const invoiceStatus = el('p', { 'data-pdf-reading-status': 'invoice' }, el('span', { 'data-pdf-reading-status-text': '' }));
    const taxStatus = el('p', { 'data-pdf-reading-status': 'tax_invoice' }, el('span', { 'data-pdf-reading-status-text': '' }));
    const step2Notice = el('div', { 'data-pdf-step2-notice': '' }, el('span', { 'data-pdf-step2-notice-text': '' }));
    const slots = Object.fromEntries(Object.keys(inputs).map((name) => [name, slot(name)]));
    const form = el('form', {},
        el('div', { 'data-invoice-pdf-reading': '' }, script, announcer),
        files.invoice,
        files.tax,
        invoiceStatus,
        taxStatus,
        step2Notice,
        ...Object.values(inputs),
        ...Object.values(slots));
    const root = el('body', {}, form);
    root.documentElement = { lang: 'en' };

    const changes = [];
    for (const [name, input] of Object.entries(inputs)) {
        for (const type of ['input', 'change']) input.addEventListener(type, () => changes.push(`${name}:${type}`));
    }

    // One reader per source, in the module's order: invoice, then tax invoice.
    const readers = [];
    const createReader = () => {
        const reader = {
            pending: [],
            read(file) {
                const wanted = { file };
                const promise = new Promise((resolve, reject) => Object.assign(wanted, { resolve, reject }));
                reader.pending.push(wanted);
                // As the real latest-read does: an older read resolves null once a newer one starts.
                return promise.then((result) => (reader.pending.at(-1) === wanted ? result : null));
            },
            cancel() {
                reader.pending.push({ file: null });
            },
        };
        readers.push(reader);

        return reader;
    };

    const viewListeners = {};
    const view = {
        addEventListener: (type, listener) => { (viewListeners[type] ??= []).push(listener); },
        emit: (type, detail) => { (viewListeners[type] ?? []).forEach((fn) => fn({ type, detail })); },
        ...viewOverrides,
    };

    bootInvoicePdfSuggestions(root, { createReader, view });

    const choose = async (source, name) => {
        const input = files[source];
        input.files = name ? [{ name }] : [];
        input.dispatchEvent({ type: 'adasi:files-changed', detail: { id: input.id } });
        await tick();
    };
    // A text line per entry, as the reader returns it.
    const finish = async (source, lines, index = -1) => {
        const reader = readers[source === 'invoice' ? 0 : 1];
        const pages = [lines.map((str, row) => ({ str, x: 40, y: 60 + row * 18, width: str.length * 5, height: 10 }))];
        reader.pending.at(index).resolve({ pages });
        await tick();
    };

    return {
        inputs, files, slots, form, announcer, invoiceStatus, taxStatus, step2Notice, view, changes, readers, choose, finish,
        statusText: (node) => node.querySelector('[data-pdf-reading-status-text]').textContent,
        step2Text: () => step2Notice.querySelector('[data-pdf-step2-notice-text]').textContent,
        text: (name) => slots[name].querySelector('[data-pdf-suggestion-text]').textContent,
        button: (name) => slots[name].querySelector('[data-pdf-suggestion-use]'),
        warning: (name) => slots[name].querySelector('[data-pdf-suggestion-warning]'),
        warningText: (name) => slots[name].querySelector('[data-pdf-suggestion-warning]').querySelector('span:last-child').textContent,
    };
}

const INVOICE_LINES = ['Invoice No: INV-1', 'DPP : 1.000.000'];
const TAX_LINES = ['Kode dan Nomor Seri Faktur Pajak: 04002600000000001'];
const TAX_NUMBER = '04.00.26.00000000001';

test('nothing is filled without a click, and Use sets the value and fires input and change', async () => {
    const page = setup();
    await page.choose('invoice', 'INV-1.pdf');
    await page.finish('invoice', INVOICE_LINES);

    assert.equal(page.text('dpp'), 'Read: Rp 1.000.000');
    assert.deepEqual(Object.values(page.inputs).map((input) => input.value), ['', '', '', '', '']);
    assert.deepEqual(page.changes, []);

    page.button('dpp').dispatchEvent({ type: 'click' });
    await tick();

    assert.equal(page.inputs.dpp.value, '1000000');
    assert.deepEqual(page.changes, ['dpp:input', 'dpp:change']);
    assert.equal(page.inputs.dpp.focused, true);
    assert.equal(page.text('dpp'), 'Matches');
    assert.equal(page.button('dpp').hidden, true);
});

test('an invoice number that the file name contradicts has a warning and no button', async () => {
    const page = setup();
    await page.choose('invoice', 'scan.pdf');
    await page.finish('invoice', INVOICE_LINES);

    assert.equal(page.button('invoiceNumber').hidden, true);
    assert.equal(page.warning('invoiceNumber').hidden, false);
    assert.equal(page.warningText('invoiceNumber'), 'Rename to INV-1.pdf');
});

test('a tax number that the tax file name contradicts has a warning and no button', async () => {
    for (const name of ['scan.pdf', 'faktur.pdf', '04.00.26.00000000002.pdf', '04002600000000001 (1).pdf']) {
        const page = setup();
        await page.choose('tax', name);
        await page.finish('tax', TAX_LINES);

        assert.equal(page.button('taxInvoiceNumber').hidden, true, name);
        assert.equal(page.warning('taxInvoiceNumber').hidden, false, name);
        assert.equal(page.warningText('taxInvoiceNumber'), `Rename the tax file to ${TAX_NUMBER}.pdf`, name);
    }
});

test('a tax file name with the same digits, or the server generic name, allows Use', async () => {
    for (const name of ['04002600000000001.pdf', 'FP 04.00.26.00000000001.PDF', 'tax_invoice_3.pdf']) {
        const page = setup();
        await page.choose('tax', name);
        await page.finish('tax', TAX_LINES);

        assert.equal(page.button('taxInvoiceNumber').hidden, false, name);
        assert.equal(page.warning('taxInvoiceNumber').hidden, true, name);
    }
});

test('a readonly number is compared, warned about and never offered', async () => {
    const page = setup();
    page.inputs.invoiceNumber.readOnly = true;
    page.inputs.invoiceNumber.value = 'INV-OLD';
    page.inputs.taxInvoiceNumber.readOnly = true;
    page.inputs.taxInvoiceNumber.value = '04.00.26.00000000009';
    await page.choose('invoice', 'INV-OLD.pdf');
    await page.finish('invoice', INVOICE_LINES);
    await page.choose('tax', '04002600000000001.pdf');
    await page.finish('tax', TAX_LINES);

    assert.equal(page.button('invoiceNumber').hidden, true);
    assert.equal(page.warningText('invoiceNumber'), 'Locked INV-OLD INV-OLD.pdf');
    assert.equal(page.button('taxInvoiceNumber').hidden, true);
    assert.equal(page.warningText('taxInvoiceNumber'), 'Tax locked 04.00.26.00000000009');
});

test('removing the file clears its suggestions', async () => {
    const page = setup();
    await page.choose('invoice', 'INV-1.pdf');
    await page.finish('invoice', INVOICE_LINES);
    assert.equal(page.slots.dpp.hidden, false);

    await page.choose('invoice', null);

    assert.equal(page.slots.dpp.hidden, true);
    assert.equal(page.slots.invoiceNumber.hidden, true);
});

test('a late result of an older file is not shown', async () => {
    const page = setup();
    await page.choose('invoice', 'OLD-1.pdf');
    await page.choose('invoice', 'NEW-1.pdf');

    await page.finish('invoice', ['Invoice No: NEW-1']);
    await page.finish('invoice', ['Invoice No: OLD-1', 'DPP : 9.999.999'], 0);

    assert.equal(page.text('invoiceNumber'), 'Read: NEW-1');
    assert.equal(page.slots.dpp.hidden, true);
});

test('two files finishing together are both announced', async () => {
    const page = setup();
    await page.choose('invoice', 'INV-1.pdf');
    await page.choose('tax', 'scan.pdf');
    await page.finish('invoice', INVOICE_LINES);
    await page.finish('tax', TAX_LINES);
    await tick(150);

    assert.equal(page.announcer.textContent, 'Found: number, DPP Found: tax number');
});

test('an unreadable file beside a readable one keeps both sentences', async () => {
    const page = setup();
    await page.choose('invoice', 'INV-1.pdf');
    await page.choose('tax', 'scan.pdf');
    await page.finish('invoice', INVOICE_LINES);
    page.readers[1].pending.at(-1).reject(new Error('unreadable'));
    await tick(150);

    assert.equal(page.announcer.textContent, 'Found: number, DPP Unreadable');
});

test('shows immediate reading state, visual 0-match status, Step 2 notice, and preserves state on locale change', async () => {
    const page = setup();
    await page.choose('invoice', 'blank.pdf');

    assert.equal(page.invoiceStatus.hidden, false);
    assert.equal(page.invoiceStatus.getAttribute('aria-busy'), 'true');
    assert.equal(page.statusText(page.invoiceStatus), 'Reading PDF...');
    assert.equal(page.step2Notice.hidden, false);
    assert.equal(page.step2Text(), 'Reading PDF...');

    await page.finish('invoice', ['Random cover page without invoice numbers']);

    assert.equal(page.invoiceStatus.hidden, false);
    assert.equal(page.invoiceStatus.getAttribute('aria-busy'), 'false');
    assert.equal(page.statusText(page.invoiceStatus), 'None');
    assert.equal(page.step2Notice.hidden, false);
    assert.equal(page.step2Text(), 'None');

    const idScript = el('script', { 'data-invoice-pdf-messages': '' });
    idScript.textContent = JSON.stringify({ ...MESSAGES, reading: 'Membaca...', unreadable: 'Gagal baca', none: 'Kosong' });
    page.view.emit('adasi:locale-changed', { locale: 'id', document: el('div', {}, idScript) });

    assert.equal(page.statusText(page.invoiceStatus), 'Kosong', 'locale switch keeps none state instead of overwriting with unreadable');
    assert.equal(page.step2Text(), 'Kosong');
});

test('uses AdasiPreferences.displayDate for suggested invoice date when available', async () => {
    const page = setup({
        viewOverrides: {
            AdasiPreferences: {
                displayDate: (iso, mode) => (mode === 'human' ? `PREF:${iso}` : iso),
            },
        },
    });
    await page.choose('invoice', 'INV-1.pdf');
    await page.finish('invoice', ['Invoice Date: 18 Dec 2026']);

    assert.equal(page.text('invoiceDate'), 'Read: PREF:2026-12-18');
});
