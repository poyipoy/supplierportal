import test from 'node:test';
import assert from 'node:assert/strict';
import { vendorChangeForm, openVendorDocumentsTab, unsavedFieldNames, guardPeerBeforeSubmit } from '../../resources/js/vendor-change-form.js';

// Event is global in Node 18+, but keep the fixture self-contained.
globalThis.Event ??= class Event { constructor(type, init = {}) { this.type = type; this.bubbles = Boolean(init.bubbles); } };

function field(name, original, value = original) {
    const events = [];
    return {
        name,
        value,
        dataset: { changeOriginal: original },
        events,
        focused: false,
        dispatchEvent(event) { events.push(event.type); return true; },
        focus() { this.focused = true; },
    };
}

function mountForm(fields) {
    const root = {
        dataset: {
            statusNone: 'No changes yet.',
            statusOne: ':count field changed.',
            statusMany: ':count fields changed.',
        },
        querySelectorAll(selector) {
            assert.equal(selector, '[data-change-original]');
            return fields;
        },
    };
    const component = vendorChangeForm();
    component.$el = root;
    component.init();
    return component;
}

test('a form prefilled with the master values has no changes and a disabled submit state', () => {
    const form = mountForm([field('company_name', 'PT Baja'), field('phone', '021-1')]);

    assert.equal(form.changedCount, 0);
    assert.equal(form.hasChanges, false);
    assert.equal(form.statusText, 'No changes yet.');
    assert.equal(form.isChanged('phone'), false);
});

test('editing a field marks only that field and counts it', () => {
    const phone = field('phone', '021-1');
    const form = mountForm([field('company_name', 'PT Baja'), phone]);

    phone.value = '021-2';
    form.track();

    assert.equal(form.isChanged('phone'), true);
    assert.equal(form.isChanged('company_name'), false);
    assert.equal(form.hasChanges, true);
    assert.equal(form.statusText, '1 field changed.');
});

test('surrounding whitespace and Windows line endings do not count as a change', () => {
    const address = field('address', 'Jl. Industri 4\nBekasi', '  Jl. Industri 4\r\nBekasi ');
    const form = mountForm([address]);

    assert.equal(form.hasChanges, false);
});

test('a value restored by hand is no longer marked changed', () => {
    const name = field('company_name', 'PT Baja');
    const form = mountForm([name]);

    name.value = 'PT Baja Baru';
    form.track();
    assert.equal(form.hasChanges, true);

    name.value = 'PT Baja';
    form.track();
    assert.equal(form.hasChanges, false);
});

test('several changes use the plural status template', () => {
    const form = mountForm([field('a', '1', '2'), field('b', 'x', 'y'), field('c', 'p')]);

    assert.equal(form.changedCount, 2);
    assert.equal(form.statusText, '2 fields changed.');
});

test('old input after a failed submit starts as changed', () => {
    const form = mountForm([field('pic_email', 'old@example.com', 'new@example.com')]);

    assert.equal(form.isChanged('pic_email'), true);
});

test('revert restores every changed field, notifies listeners and focuses the first field', () => {
    const first = field('company_name', 'PT Baja');
    const changed = field('vendor_category', 'Barang', 'Jasa');
    const form = mountForm([first, changed]);

    form.revert();

    assert.equal(changed.value, 'Barang');
    assert.deepEqual(changed.events, ['input', 'change']);
    assert.deepEqual(first.events, [], 'unchanged fields are left alone');
    assert.equal(form.hasChanges, false);
    assert.equal(first.focused, true);
});

test('openVendorDocumentsTab opens the documents tab, preselects the bank declaration type and focuses it', () => {
    let clicked = false;
    const typeSelect = {
        value: '',
        options: [{ value: 'NIB' }, { value: 'SURAT_PERNYATAAN_REKENING' }],
        events: [],
        focused: false,
        dispatchEvent(event) { this.events.push(event.type); return true; },
        scrollIntoView() {},
        focus() { this.focused = true; },
    };
    const doc = {
        getElementById(id) {
            if (id === 'vendor-documents-tab') return { click() { clicked = true; } };
            if (id === 'document_type') return typeSelect;
            return null;
        },
    };

    assert.equal(openVendorDocumentsTab(doc), true);
    assert.equal(clicked, true);
    assert.equal(typeSelect.value, 'SURAT_PERNYATAAN_REKENING');
    assert.deepEqual(typeSelect.events, ['change']);
    assert.equal(typeSelect.focused, true);
});

test('openVendorDocumentsTab is a no-op without the documents tab', () => {
    assert.equal(openVendorDocumentsTab({ getElementById: () => null }), false);
});

function peerFixture({ peerFields = [], confirm = true } = {}) {
    const peer = { querySelectorAll: () => peerFields };
    const submits = [];
    const asked = [];
    const form = {
        dataset: { peerForm: 'peer', peerTitle: 'Unsent input', peerText: 'Will be lost', peerContinue: 'Submit anyway', peerBack: 'Back' },
        requestSubmit(submitter) { submits.push({ submitter, confirmedDuringResubmit: state.peerConfirmed }); },
    };
    const state = { peerConfirmed: false };
    const doc = { getElementById: (id) => (id === 'peer' ? peer : null) };
    const alert = { confirmDanger(options) { asked.push(options); return Promise.resolve({ isConfirmed: confirm }); } };
    const event = { submitter: { id: 'submit-btn' }, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
    return { form, state, doc, alert, event, submits, asked };
}

test('unsavedFieldNames lists fields that differ from their original, including filled bank fields', () => {
    const form = { querySelectorAll: () => [field('account_number', '', '123'), field('account_holder_name', ''), field('phone', '021', '021 ')] };

    assert.deepEqual(unsavedFieldNames(form), ['account_number']);
    assert.deepEqual(unsavedFieldNames(null), []);
});

test('submit goes ahead untouched when the other form has no unsent input', () => {
    const f = peerFixture({ peerFields: [field('account_number', '')] });

    assert.equal(guardPeerBeforeSubmit(f.event, f.form, f.state, { doc: f.doc, alert: f.alert }), true);
    assert.equal(f.event.defaultPrevented, false);
    assert.equal(f.asked.length, 0);
});

test('unsent input in the other form stops the submit and asks with a danger confirm (Cancel focused)', async () => {
    const f = peerFixture({ peerFields: [field('account_number', '', '987')], confirm: false });

    const pending = guardPeerBeforeSubmit(f.event, f.form, f.state, { doc: f.doc, alert: f.alert });

    assert.equal(f.event.defaultPrevented, true, 'the page must not reload before the user answers');
    assert.deepEqual(f.asked, [{ title: 'Unsent input', text: 'Will be lost', confirmText: 'Submit anyway', cancelText: 'Back' }]);
    assert.equal(await pending, false);
    assert.equal(f.submits.length, 0, 'declining keeps both forms as they are');
});

test('confirming resubmits once with the same submitter, bypassing the guard only for that submit', async () => {
    const f = peerFixture({ peerFields: [field('pic_name', 'Budi', 'Sari')], confirm: true });

    await guardPeerBeforeSubmit(f.event, f.form, f.state, { doc: f.doc, alert: f.alert });

    assert.deepEqual(f.submits, [{ submitter: { id: 'submit-btn' }, confirmedDuringResubmit: true }]);
    assert.equal(f.state.peerConfirmed, false, 'the next submit is guarded again');
});
