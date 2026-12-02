import { installI18n } from './i18n-fixture.mjs';
import test from 'node:test';
import assert from 'node:assert/strict';

// Mock minimal DOM environment
function createMockDOM(pathname = '/local-supplier/invoices/create', scopeMeta = null) {
    const listeners = {};
    const elements = [];

    const mockDocument = {
        title: 'Test Page',
        querySelector(selector) {
            if (selector === 'meta[name="portal-scope"]') {
                return scopeMeta ? { content: scopeMeta } : null;
            }
            return null;
        },
        querySelectorAll(selector) {
            return elements.filter(el => {
                if (selector === 'form') return el.tagName === 'FORM';
                return false;
            });
        },
        addEventListener(event, fn) {
            listeners[event] = listeners[event] || [];
            listeners[event].push(fn);
        },
        readyState: 'complete',
    };

    const mockWindow = {
        location: { pathname, href: 'http://localhost' + pathname },
        history: {
            pushState(state, title, url) {
                mockWindow.history.state = state;
            },
            state: null,
        },
        addEventListener(event, fn) {
            listeners[event] = listeners[event] || [];
            listeners[event].push(fn);
        },
    };

    return { mockWindow, mockDocument, elements, listeners };
}

test('unsaved-change language follows account locale independently of portal scope', () => {
    const english = installI18n({}, 'en');
    const indonesian = installI18n({}, 'id');
    assert.equal(english.AdasiI18n.t('js.navigation.leave_title'), 'Leave this page?');
    assert.equal(indonesian.AdasiI18n.t('js.navigation.leave_title'), 'Tinggalkan halaman ini?');
});

test('snapshot and dirty diff correctly identifies untouched, modified, and reverted states', () => {
    function getFormSnapshot(fields, rows = 0) {
        const parts = [];
        if (rows > 0) parts.push(`__rows__:${rows}`);
        for (const [key, val] of Object.entries(fields)) {
            parts.push(`${key}:${val}`);
        }
        return parts.join('||');
    }

    const initialFields = {
        invoice_number: '',
        invoice_amount: '',
        ppn_scheme: '11%',
        local_purchase_order_id: '',
        'goods_receipt_ids[]': '[]',
        file_invoice: '[]',
    };

    const initialSnapshot = getFormSnapshot(initialFields, 0);

    // 1. Untouched form
    assert.equal(getFormSnapshot(initialFields, 0) === initialSnapshot, true);

    // 2. Modified DPP
    const modifiedFields = { ...initialFields, invoice_amount: '5000000' };
    assert.equal(getFormSnapshot(modifiedFields, 0) === initialSnapshot, false);

    // 3. User re-clears DPP back to empty
    const revertedFields = { ...modifiedFields, invoice_amount: '' };
    assert.equal(getFormSnapshot(revertedFields, 0) === initialSnapshot, true);

    // 4. File uploaded
    const fileUploadedFields = { ...initialFields, file_invoice: '[invoice.pdf_102400]' };
    assert.equal(getFormSnapshot(fileUploadedFields, 0) === initialSnapshot, false);

    // 5. Dynamic item row added
    assert.equal(getFormSnapshot(initialFields, 1) === initialSnapshot, false);
});

test('a submit that never leaves the page re-arms the unsaved-changes guard', async () => {
    // Regression: the capture-phase submit listener disabled the guard for every submit, including ones
    // cancelled by client validation or answered with a 422, so the next Cancel click dropped the input.
    const { readFileSync } = await import('node:fs');
    const { runInNewContext } = await import('node:vm');
    const source = readFileSync(new URL('../../resources/js/unsaved-changes.js', import.meta.url), 'utf8');
    const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

    const docListeners = {};
    const documentStub = {
        readyState: 'complete',
        title: 'Test',
        addEventListener(type, fn) { (docListeners[type] ||= []).push(fn); },
        querySelector: () => null,
        querySelectorAll: () => [],
    };
    const windowStub = installI18n({
        location: { pathname: '/finance/payment-vouchers/create', href: 'http://localhost/finance/payment-vouchers/create' },
        history: { state: null, pushState() {} },
        addEventListener() {},
        dispatchEvent() {},
    });
    class HTMLFormElement {}
    runInNewContext(source, {
        window: windowStub, document: documentStub, HTMLFormElement, CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init?.detail; } },
        setTimeout, clearTimeout, console,
    });
    const unsaved = windowStub.AdasiUnsaved;
    const fire = (type, event) => (docListeners[type] || []).forEach((fn) => fn(event));
    const submitEvent = (form, prevented) => ({ target: form, defaultPrevented: prevented });

    // Cancelled by client validation (calendar required date): guard comes back.
    unsaved.markDirty();
    const plainForm = { dataset: {} };
    fire('submit', submitEvent(plainForm, true));
    assert.equal(unsaved.isDirty(), false, 'suspended while handlers decide');
    await sleep(5);
    assert.equal(unsaved.isDirty(), true, 'blocked submit re-arms the guard');

    // Native submit that navigates: guard stays off.
    fire('submit', submitEvent(plainForm, false));
    await sleep(5);
    assert.equal(unsaved.isDirty(), false, 'successful native submit keeps the guard off');

    // Async submit answered with 422: off while in flight, back on after settle.
    unsaved.markDirty();
    const asyncForm = { dataset: { asyncSubmitting: 'true' } };
    fire('submit', submitEvent(asyncForm, true));
    await sleep(5);
    assert.equal(unsaved.isDirty(), false, 'in-flight async submit keeps the guard off');
    delete asyncForm.dataset.asyncSubmitting;
    fire('adasi:form-settled', { target: asyncForm });
    await sleep(5);
    assert.equal(unsaved.isDirty(), true, 'server rejection re-arms the guard');

    // Async submit accepted for background processing: settle is followed by form-processing, guard stays off.
    asyncForm.dataset.asyncSubmitting = 'true';
    fire('submit', submitEvent(asyncForm, true));
    await sleep(5);
    delete asyncForm.dataset.asyncSubmitting;
    fire('adasi:form-settled', { target: asyncForm });
    fire('adasi:form-processing', { target: asyncForm });
    await sleep(5);
    assert.equal(unsaved.isDirty(), false, 'accepted async submit keeps the guard off');
});
