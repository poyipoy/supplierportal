import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { adasiFileUploadComponent } from '../../resources/js/file-upload.js';
import { adasiLocalInvoiceWizard } from '../../resources/js/alpine/procurement-admin.js';

const blade = readFileSync(new URL('../../resources/views/local-invoices/form.blade.php', import.meta.url), 'utf8');

const origDocument = globalThis.document;
const origWindow = globalThis.window;
const origCustomEvent = globalThis.CustomEvent;

test.afterEach(() => {
    globalThis.document = origDocument;
    globalThis.window = origWindow;
    globalThis.CustomEvent = origCustomEvent;
});

function wizardFixture({ retainedPo = 0, retainedGr = 0, retainedTax = 0, isPkp = false, requiresDeliveryNote = false, reducedMotion = false } = {}) {
    const focus = [];
    const scroll = [];
    const centered = [];
    const inputs = Object.fromEntries(['invoice', 'tax_invoice', 'purchase_order', 'goods_receipt', 'delivery_note', 'supporting'].map(type => {
        const id = `file_${type}`;
        const input = {
            id, files: type === 'invoice' ? [{}] : [], kept: 0, events: [],
            addEventListener() {}, removeAttribute() {},
            dispatchEvent(event) { input.events.push(event); return true; },
            closest: () => ({
                querySelectorAll: () => Array(input.kept).fill({}),
                querySelector: () => ({ focus: () => focus.push(id) }),
                scrollIntoView: options => centered.push([id, options.block]),
            }),
        };
        return [id, input];
    }));
    inputs.file_purchase_order.kept = retainedPo;
    inputs.file_goods_receipt.kept = retainedGr;
    inputs.file_tax_invoice.kept = retainedTax;
    const heading = { attributes: {}, setAttribute(name, value) { this.attributes[name] = value; }, focus: () => focus.push('heading') };
    globalThis.document = { getElementById: id => inputs[id], querySelector: selector => (selector.includes('h2') ? { ...heading, selector } : null) };
    globalThis.window = { scrollTo: value => scroll.push(value), matchMedia: () => ({ matches: reducedMotion }), dispatchEvent() {} };
    globalThis.CustomEvent = class { constructor(type, init) { this.type = type; this.detail = init?.detail; } };
    const state = adasiLocalInvoiceWizard({
        isPkp,
        requiresDeliveryNote,
        existingPoCount: retainedPo,
        existingGrCount: retainedGr,
        existingTaxCount: retainedTax,
        labels: {
            physicalInvoice: 'local_invoice.form.physical_invoice',
            taxInvoice: 'local_invoice.form.tax_invoice',
            purchaseOrder: 'local_invoice.form.purchase_order',
            goodsReceipt: 'local_invoice.form.goods_receipt',
            deliveryNote: 'local_invoice.form.delivery_note',
            requiredProgress: ':done/:total',
            missingFiles: 'local_invoice.form.missing_files',
            rowMissing: 'local_invoice.form.row_missing',
        },
    });
    state.$nextTick = callback => callback();
    state.init();
    return { state, inputs, focus, scroll, centered, heading };
}

test('non-PKP tax presence stays false while optional tax does not block navigation or steal missing-file focus', () => {
    const { state, inputs, focus } = wizardFixture();
    assert.equal(state.hasTax, false);
    state.goToStep(2);
    assert.equal(focus.at(-1), 'file_purchase_order');
    inputs.file_purchase_order.files = [{}];
    inputs.file_goods_receipt.files = [{}];
    state.goToStep(2);
    assert.equal(state.step, 2);
    assert.equal(state.hasTax, false);
});

test('PKP requires real new or retained tax documents and removal invalidates completeness', () => {
    const { state, inputs, focus } = wizardFixture({ isPkp: true, retainedPo: 1, retainedGr: 1, retainedTax: 1 });
    assert.equal(state.hasTax, true);
    assert.equal(state.isStep1Complete, true);
    inputs.file_tax_invoice.kept = 0;
    state.goToStep(2);
    assert.equal(state.step, 1);
    assert.equal(focus.at(-1), 'file_tax_invoice');
    inputs.file_tax_invoice.files = [{}];
    state.goToStep(2);
    assert.equal(state.step, 2);
});

// Arrays built inside the vm context belong to another realm; copy them before deep comparison.
const ids = list => [...list].map(doc => doc.id);

test('required documents follow the PKP and delivery-note rules, in page order, with a progress count', () => {
    const plain = wizardFixture().state;
    assert.deepEqual(ids(plain.requiredDocuments), ['file_invoice', 'file_purchase_order', 'file_goods_receipt']);
    assert.deepEqual(ids(plain.missingDocuments), ['file_purchase_order', 'file_goods_receipt']);
    assert.equal(plain.requiredProgressText, '1/3');

    const strict = wizardFixture({ isPkp: true, requiresDeliveryNote: true, retainedPo: 1 }).state;
    assert.deepEqual(ids(strict.requiredDocuments), ['file_invoice', 'file_tax_invoice', 'file_purchase_order', 'file_goods_receipt', 'file_delivery_note']);
    assert.deepEqual(ids(strict.missingDocuments), ['file_tax_invoice', 'file_goods_receipt', 'file_delivery_note']);
    assert.equal(strict.requiredProgressText, '2/5');
});

test('a blocked Next marks every empty required row and centers the first one', () => {
    const { state, inputs, centered } = wizardFixture();
    state.goToStep(2);
    assert.equal(state.step, 1);
    for (const id of ['file_purchase_order', 'file_goods_receipt']) {
        assert.equal(inputs[id].events.length, 1);
        assert.equal(inputs[id].events[0].type, 'adasi:file-upload-missing');
        assert.equal(inputs[id].events[0].detail.message, 'local_invoice.form.row_missing');
    }
    assert.equal(inputs.file_invoice.events.length, 0);
    assert.equal(inputs.file_tax_invoice.events.length, 0);
    assert.deepEqual(centered.at(-1), ['file_purchase_order', 'center']);
});

test('changing step moves focus to the new step heading', () => {
    const { state, focus } = wizardFixture({ retainedPo: 1, retainedGr: 1 });
    state.goToStep(2);
    assert.equal(state.step, 2);
    assert.equal(focus.at(-1), 'heading');
    state.goToStep(1);
    assert.equal(state.step, 1);
    assert.equal(focus.at(-1), 'heading');
});

test('the sidebar checklist is gone and every document row uses the row variant', () => {
    assert.doesNotMatch(blade, /Item Faktur Pajak/);
    assert.match(blade, /variant="row"/);
    assert.match(blade, /<x-ui\.action-bar/);
    assert.doesNotMatch(blade, /animate-pulse/);
});

test('the wizard requires both PO and GR and focuses the first missing upload', () => {
    const { state, inputs, focus } = wizardFixture();
    state.goToStep(2);
    assert.equal(state.step, 1);
    assert.equal(focus.at(-1), 'file_purchase_order');
    inputs.file_purchase_order.files = [{}];
    state.goToStep(2);
    assert.equal(focus.at(-1), 'file_goods_receipt');
    inputs.file_goods_receipt.files = [{}, {}, {}, {}, {}];
    state.goToStep(2);
    assert.equal(state.step, 2);
    assert.equal(state.errorMessage, '');
});

test('removing saved references invalidates completeness instead of using stale initial counts', () => {
    const { state, inputs } = wizardFixture({ retainedPo: 1, retainedGr: 1 });
    assert.equal(state.isStep1Complete, true);
    inputs.file_purchase_order.kept = 0;
    state.goToStep(2);
    assert.equal(state.step, 1);
    assert.equal(state.hasPo, false);
    inputs.file_purchase_order.files = [{}];
    inputs.file_goods_receipt.kept = 0;
    state.checkFiles();
    assert.equal(state.hasPo, true);
    assert.equal(state.hasGr, false);
});

test('a combined retained and new GR selection cannot exceed five', () => {
    const { state, inputs } = wizardFixture({ retainedPo: 1, retainedGr: 4 });
    inputs.file_goods_receipt.files = [{}];
    state.checkFiles();
    assert.equal(state.isStep1Complete, true);
    inputs.file_goods_receipt.files.push({});
    state.goToStep(2);
    assert.equal(state.step, 1);
    assert.equal(state.hasGr, false);
});

test('wizard navigation respects reduced motion', () => {
    const { state, scroll } = wizardFixture({ retainedPo: 1, retainedGr: 1, reducedMotion: true });
    state.goToStep(2);
    assert.equal(scroll.at(-1).behavior, 'auto');
});

test('drop, replace and remove publish actual counts to the invoice wizard', () => {
    const previousTransfer = globalThis.DataTransfer;
    globalThis.DataTransfer = class {
        files = [];
        items = { add: file => this.files.push(file) };
    };
    try {
        const { state: wizard } = wizardFixture({ retainedPo: 1, retainedGr: 1 });
        const uploader = adasiFileUploadComponent({ multiple: false, maxFiles: 1, allowedExtensions: ['pdf'], existingFiles: [{ id: 1, name: 'old.pdf' }] });
        uploader.$refs = { fileInput: { id: 'file_purchase_order', files: [] } };
        uploader.$dispatch = (_, detail) => wizard.updateFileCount(detail);
        uploader.removeExistingFile(0);
        assert.equal(wizard.hasPo, false);
        const file = { name: 'replacement.PDF', size: 1024 };
        uploader.handleDrop({ dataTransfer: { files: [file] } });
        assert.equal(wizard.hasPo, true);
        assert.deepEqual(uploader.$refs.fileInput.files, [file]);
        uploader.removeStagedFile(0);
        assert.equal(wizard.hasPo, false);
    } finally {
        globalThis.DataTransfer = previousTransfer;
    }
});

test('indexed GR validation errors preserve the selected PDFs', () => {
    const previousTransfer = globalThis.DataTransfer;
    globalThis.DataTransfer = class {
        files = [];
        items = { add: file => this.files.push(file) };
    };
    try {
        const listeners = {};
        const uploader = adasiFileUploadComponent({ multiple: true, maxFiles: 5, allowedExtensions: ['pdf'] });
        uploader.$refs = { fileInput: { id: 'file_goods_receipt', name: 'goods_receipt[]', files: [], form: { addEventListener: (name, listener) => { listeners[name] = listener; } } } };
        uploader.bindAsyncFormErrors(uploader.$refs.fileInput);
        const files = [{ name: 'GR-1.pdf', size: 1024 }, { name: 'GR-2.pdf', size: 1024 }];
        uploader.handleFiles(files);
        listeners['adasi:form-errors']({ detail: { errors: { 'goods_receipt.1': ['Invalid PDF structure'] } } });
        assert.equal(uploader.clientError, 'Invalid PDF structure');
        assert.deepEqual(uploader.$refs.fileInput.files, files);
        assert.equal(uploader.totalFilesCount, 2);
    } finally {
        globalThis.DataTransfer = previousTransfer;
    }
});
