import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { clearValidationErrors, errorKeyToFieldNames, fieldNameToErrorKey, findFieldForErrorKey, flattenErrors, handleValidationErrors, isSameOriginUrl, submitAsync } from '../../resources/js/async-form-submit.js';

test('Laravel error keys map to the input names used by the forms', () => {
    assert.deepEqual(errorKeyToFieldNames('email'), ['email', 'email[]']);
    assert.equal(errorKeyToFieldNames('invoice.0')[0], 'invoice[]');
    assert.ok(errorKeyToFieldNames('invoice.0').includes('invoice[0]'));
    assert.equal(errorKeyToFieldNames('questionnaire.child_labor')[0], 'questionnaire[child_labor]');
    assert.ok(errorKeyToFieldNames('questionnaire.child_labor').includes('questionnaire'));
    assert.deepEqual(errorKeyToFieldNames(''), []);
    assert.deepEqual(errorKeyToFieldNames(null), []);
});

test('an input name maps back to its Laravel error key, so picking a new file clears the right summary entry', () => {
    assert.equal(fieldNameToErrorKey('file'), 'file');
    assert.equal(fieldNameToErrorKey('invoice[]'), 'invoice');
    assert.equal(fieldNameToErrorKey('attachments[1][]'), 'attachments.1');
    assert.equal(fieldNameToErrorKey('items[0][material_id]'), 'items.0.material_id');
    assert.equal(fieldNameToErrorKey(undefined), '');
});

for (const status of [413, 422]) test(`${status} error restores the form without removing the selected upload`, async () => {
    const prior = Object.fromEntries(['window', 'document', 'fetch', 'FormData', 'CustomEvent'].map((key) => [key, globalThis[key]]));
    const events = [];
    const selected = { name: 'documents.zip', size: 70 * 1024 * 1024 };
    const element = () => ({ setAttribute() {}, append() {}, replaceChildren() {}, focus() {}, scrollIntoView() {} });
    const summary = element();
    const input = { name: 'file', type: 'file', files: [selected], closest: () => element() };
    const form = {
        action: 'http://portal.test/upload', dataset: {},
        setAttribute() {}, removeAttribute() {}, getAttribute: () => 'POST',
        querySelectorAll: () => [],
        querySelector: (selector) => selector === '[data-async-error-summary]' ? summary : selector.includes('file') ? input : null,
        dispatchEvent: (event) => events.push(event),
    };
    let buttonsReset = false;
    let loaderHidden = false;
    try {
        globalThis.window = {
            location: { origin: 'http://portal.test' }, requestAnimationFrame: (callback) => callback(),
            AdasiI18n: { t: (key) => key }, AdasiLoader: { show: () => 1, hide: () => { loaderHidden = true; } },
            AdasiButton: { resetForm: () => { buttonsReset = true; } },
        };
        globalThis.document = { createElement: element, querySelector: () => null };
        globalThis.FormData = class { append() {} };
        globalThis.CustomEvent = class { constructor(type, options) { this.type = type; this.detail = options?.detail; } };
        globalThis.fetch = async () => ({ ok: false, status, json: async () => {
            if (status === 413) throw new Error('HTML response');
            return { errors: { email: ['This email is already registered.'] } };
        } });
        await submitAsync(form);
        const error = events.find((event) => event.type === 'adasi:form-errors');
        assert.deepEqual(error?.detail.errors, status === 413 ? { file: ['js.async_form.too_large'] } : { email: ['This email is already registered.'] });
        assert.equal(form.dataset.asyncSubmitting, undefined);
        assert.equal(loaderHidden, true);
        assert.equal(buttonsReset, true);
        assert.deepEqual(input.files, [selected]);
        assert.equal(summary.hidden, false);
    } finally {
        Object.assign(globalThis, prior);
    }
});

test('submits to the attribute action URL, not a same-named form control that shadows the IDL property', async () => {
    // A <input name="action"> (or id="action") inside a <form> shadows the native
    // HTMLFormElement.action getter in real browsers: form.action then returns the
    // input element instead of the URL string. form.getAttribute('action') is immune
    // to this because it reads the raw content attribute, bypassing named-item lookup.
    const prior = Object.fromEntries(['window', 'document', 'fetch', 'FormData', 'CustomEvent'].map((key) => [key, globalThis[key]]));
    let requestedUrl = null;
    const shadowingActionInput = { toString: () => '[object HTMLInputElement]' };
    const form = {
        action: shadowingActionInput,
        dataset: {},
        getAttribute: (name) => (name === 'action' ? 'http://portal.test/supplier/quotations/abc123' : 'POST'),
        setAttribute() {}, removeAttribute() {},
        querySelectorAll: () => [],
        querySelector: () => null,
        dispatchEvent() {},
    };
    try {
        globalThis.window = {
            location: { origin: 'http://portal.test', assign() {} },
            requestAnimationFrame: (callback) => callback(),
            AdasiI18n: { t: (key) => key },
            AdasiLoader: { show: () => 1, hide() {} },
            AdasiButton: { resetForm() {} },
        };
        globalThis.document = { createElement: () => ({ setAttribute() {}, append() {}, replaceChildren() {} }), querySelector: () => null };
        globalThis.FormData = class { append() {} };
        globalThis.CustomEvent = class { constructor(type, options) { this.type = type; this.detail = options?.detail; } };
        globalThis.fetch = async (url) => {
            requestedUrl = url;
            return { ok: true, redirected: false, json: async () => ({ redirect: '/supplier/quotations/period/1' }) };
        };
        await submitAsync(form);
        assert.equal(requestedUrl, 'http://portal.test/supplier/quotations/abc123');
    } finally {
        Object.assign(globalThis, prior);
    }
});

test('only same-origin http(s) redirects are followed', () => {
    const origin = 'https://portal.example.test';

    assert.equal(isSameOriginUrl('https://portal.example.test/supplier/register/success', origin), true);
    assert.equal(isSameOriginUrl('/supplier/registration/status', origin), true);
    assert.equal(isSameOriginUrl('https://evil.example.test/phish', origin), false);
    assert.equal(isSameOriginUrl('//evil.example.test/phish', origin), false);
    assert.equal(isSameOriginUrl('javascript:alert(1)', origin), false);
    assert.equal(isSameOriginUrl('http://portal.example.test/insecure-downgrade', origin), false);
});

test('validation errors flatten to the first message per field, in server order', () => {
    assert.deepEqual(
        flattenErrors({
            nib: ['NIB is required.', 'NIB must be 13 digits.'],
            'questionnaire.msds': ['Select Yes or No.'],
            empty: [],
        }),
        [
            { key: 'nib', message: 'NIB is required.' },
            { key: 'questionnaire.msds', message: 'Select Yes or No.' },
        ],
    );
    assert.deepEqual(flattenErrors(null), []);
    assert.deepEqual(flattenErrors('oops'), []);
});

test('non-upload validation keeps a useful summary and associates the field with its inline error', () => {
    const previous = { window: globalThis.window, document: globalThis.document, CustomEvent: globalThis.CustomEvent };
    const attributes = new Map([['aria-describedby', 'rate-hint']]);
    let inline;
    const summary = { setAttribute() {}, replaceChildren(...nodes) { this.children = nodes; }, scrollIntoView() {}, focus() {} };
    const field = {
        id: 'annual-rate-USD-2024', name: 'rates[USD]', type: 'text', value: '0',
        closest: () => null, parentElement: { classList: { contains: () => false } },
        setAttribute: (name, value) => attributes.set(name, value), getAttribute: (name) => attributes.get(name) ?? null,
        insertAdjacentElement: (position, note) => { inline = note; },
    };
    const form = {
        dataset: { asyncFilesHint: 'false' }, dispatchEvent() {},
        querySelector: (selector) => selector === '[data-async-error-summary]' ? summary : selector.includes('rates[USD]') ? field : null,
    };
    try {
        globalThis.window = { requestAnimationFrame: (callback) => callback(), AdasiI18n: { t: (key) => key } };
        globalThis.document = { createElement: () => ({ setAttribute() {}, append() {} }) };
        globalThis.CustomEvent = class { constructor(type) { this.type = type; } };
        handleValidationErrors(form, { 'rates.USD': ['USD must be greater than zero.'] });
        assert.equal(summary.children.some((node) => node.textContent === 'js.async_form.files_kept'), false);
        assert.equal(inline.textContent, 'USD must be greater than zero.');
        assert.ok(attributes.get('aria-describedby').split(' ').includes(inline.id));
        assert.ok(attributes.get('aria-describedby').includes('rate-hint'));
        assert.equal(field.value, '0');
    } finally {
        Object.assign(globalThis, previous);
    }
});

test('adasi:form-success bubbles and skips default assign when prevented by embed bridge', async () => {
    const prior = Object.fromEntries(['window', 'document', 'fetch', 'FormData', 'CustomEvent'].map((key) => [key, globalThis[key]]));
    let assignedUrl = null;
    let capturedEvent = null;
    const form = {
        action: 'http://portal.test/purchasing/payment-vouchers',
        dataset: {},
        getAttribute: (name) => (name === 'action' ? 'http://portal.test/purchasing/payment-vouchers' : 'POST'),
        setAttribute() {}, removeAttribute() {},
        querySelectorAll: () => [],
        querySelector: () => null,
        dispatchEvent: (event) => {
            capturedEvent = event;
            if (event.type === 'adasi:form-success') {
                event.defaultPrevented = true;
            }
        },
    };
    try {
        globalThis.window = {
            location: { origin: 'http://portal.test', assign: (url) => { assignedUrl = url; } },
            requestAnimationFrame: (callback) => callback(),
            AdasiI18n: { t: (key) => key },
            AdasiLoader: { show: () => 1, hide() {} },
            AdasiButton: { resetForm() {} },
        };
        globalThis.document = { createElement: () => ({ setAttribute() {}, append() {}, replaceChildren() {} }), querySelector: () => null };
        globalThis.FormData = class { append() {} };
        globalThis.CustomEvent = class {
            constructor(type, options) {
                this.type = type;
                this.bubbles = Boolean(options?.bubbles);
                this.cancelable = Boolean(options?.cancelable);
                this.detail = options?.detail;
                this.defaultPrevented = false;
            }
        };
        globalThis.fetch = async () => ({
            ok: true,
            redirected: false,
            json: async () => ({ redirect: 'http://portal.test/purchasing/payment-vouchers/abc123' }),
        });
        await submitAsync(form);
        assert.equal(capturedEvent?.type, 'adasi:form-success');
        assert.equal(capturedEvent?.bubbles, true);
        assert.equal(capturedEvent?.cancelable, true);
        assert.equal(assignedUrl, null);
    } finally {
        Object.assign(globalThis, prior);
    }
});

test('findFieldForErrorKey skips hidden fallback inputs when a visible field shares the name', () => {
    const hidden = { type: 'hidden', name: 'preshipment[same_as_exporter]' };
    const checkbox = { type: 'checkbox', name: 'preshipment[same_as_exporter]' };
    const form = {
        querySelectorAll: () => [hidden, checkbox],
        querySelector: () => hidden,
    };

    assert.equal(findFieldForErrorKey(form, 'preshipment.same_as_exporter'), checkbox);
});

test('409 conflict dispatches cancelable adasi:form-conflict and skips default redirect when handled', async () => {
    const prior = Object.fromEntries(['window', 'document', 'fetch', 'FormData', 'CustomEvent'].map((key) => [key, globalThis[key]]));
    let assignedUrl = null;
    let capturedConflict = null;
    const form = {
        action: 'http://portal.test/supplier/quotations/abc123',
        dataset: {},
        getAttribute: (name) => (name === 'action' ? 'http://portal.test/supplier/quotations/abc123' : 'POST'),
        setAttribute() {}, removeAttribute() {},
        querySelectorAll: () => [],
        querySelector: () => null,
        dispatchEvent: (event) => {
            if (event.type === 'adasi:form-conflict') {
                capturedConflict = event;
                event.defaultPrevented = true;
            }
        },
    };
    try {
        globalThis.window = {
            location: { origin: 'http://portal.test', assign: (url) => { assignedUrl = url; } },
            requestAnimationFrame: (callback) => callback(),
            AdasiI18n: { t: (key) => key },
            AdasiLoader: { show: () => 1, hide() {} },
            AdasiButton: { resetForm() {} },
        };
        globalThis.document = { createElement: () => ({ setAttribute() {}, append() {}, replaceChildren() {} }), querySelector: () => null };
        globalThis.FormData = class { append() {} };
        globalThis.CustomEvent = class {
            constructor(type, options) {
                this.type = type;
                this.bubbles = Boolean(options?.bubbles);
                this.cancelable = Boolean(options?.cancelable);
                this.detail = options?.detail;
                this.defaultPrevented = false;
            }
        };
        globalThis.fetch = async () => ({
            ok: false,
            status: 409,
            json: async () => ({ code: 'pr_cancelled', message: 'PR cancelled', redirect: '/supplier/requests/abc123' }),
        });
        await submitAsync(form);
        assert.equal(capturedConflict?.type, 'adasi:form-conflict');
        assert.equal(capturedConflict?.detail?.status, 409);
        assert.equal(capturedConflict?.detail?.data?.code, 'pr_cancelled');
        assert.equal(assignedUrl, null);
    } finally {
        Object.assign(globalThis, prior);
    }
});

test('modal form mounts generated error summary inside .modal-body with inline list buttons', () => {
    const previous = { window: globalThis.window, document: globalThis.document, CustomEvent: globalThis.CustomEvent };
    const createdNodes = [];
    let prependedToModalBody = null;
    let prependedToForm = false;

    const modalBody = {
        classList: { contains: (cls) => cls === 'modal-body' || cls === 'tw:grid' },
        prepend(node) {
            node.parentElement = modalBody;
            prependedToModalBody = node;
        },
    };

    const form = {
        dataset: {},
        dispatchEvent() {},
        prepend() { prependedToForm = true; },
        querySelector: (selector) => (selector === '.modal-body' ? modalBody : null),
    };

    try {
        globalThis.window = { requestAnimationFrame: (cb) => cb(), AdasiI18n: { t: (key) => key } };
        globalThis.document = {
            createElement: (tag) => {
                const node = {
                    tagName: tag.toUpperCase(),
                    children: [],
                    attributes: new Map(),
                    setAttribute(k, v) { this.attributes.set(k, v); },
                    append(...kids) { this.children.push(...kids); },
                    replaceChildren(...kids) { this.children = kids; },
                    focus() {},
                    scrollIntoView() {},
                };
                createdNodes.push(node);
                return node;
            },
        };
        globalThis.CustomEvent = class { constructor(type, opts) { this.type = type; this.detail = opts?.detail; } };

        handleValidationErrors(form, { sheet_name: ['Worksheet was not found.'] });

        assert.equal(prependedToForm, false);
        assert.ok(prependedToModalBody);
        assert.ok(prependedToModalBody.className.includes('tw:mb-0'));
        const buttonNode = createdNodes.find((n) => n.tagName === 'BUTTON');
        assert.ok(buttonNode?.className.includes('tw:inline'));
        assert.ok(buttonNode?.className.includes('tw:wrap-anywhere'));
    } finally {
        Object.assign(globalThis, previous);
    }
});

test('embed iframe form redirects preserve _embed=1 on both 200 fallback and 409 conflict', async () => {
    const prior = Object.fromEntries(['window', 'document', 'fetch', 'FormData', 'CustomEvent'].map((key) => [key, globalThis[key]]));
    const assignedUrls = [];
    const form = {
        action: 'http://adasi_portal_supplier.test/v1/ADSI_DEV/employee/claims/0vl4MN9q/settlement',
        dataset: {},
        getAttribute: (name) => (name === 'action' ? 'http://adasi_portal_supplier.test/v1/ADSI_DEV/employee/claims/0vl4MN9q/settlement' : 'POST'),
        setAttribute() {}, removeAttribute() {},
        querySelectorAll: () => [],
        querySelector: () => null,
        dispatchEvent() {},
    };
    const parentWin = { location: { origin: 'http://adasi_portal_supplier.test' } };
    const doc = {
        documentElement: { dataset: { workspaceEmbed: 'true' } },
        createElement: () => ({ setAttribute() {}, append() {}, replaceChildren() {} }),
        querySelector: () => null,
    };
    const win = {
        top: parentWin,
        parent: parentWin,
        document: doc,
        location: {
            origin: 'http://adasi_portal_supplier.test',
            href: 'http://adasi_portal_supplier.test/v1/ADSI_DEV/employee/claims/0vl4MN9q/settlement?_embed=1',
            assign: (url) => { assignedUrls.push(url); },
        },
        AdasiPortal: { pathPrefix: 'v1/ADSI_DEV', httpPrefix: '/v1/ADSI_DEV' },
        requestAnimationFrame: (callback) => callback(),
        AdasiI18n: { t: (key) => key },
        AdasiLoader: { show: () => 1, hide() {} },
        AdasiButton: { resetForm() {} },
        AdasiToast: { warning() {}, error() {} },
    };
    win.self = win;

    try {
        globalThis.window = win;
        globalThis.document = doc;
        globalThis.FormData = class { append() {} };
        globalThis.CustomEvent = class {
            constructor(type, options) {
                this.type = type;
                this.bubbles = Boolean(options?.bubbles);
                this.cancelable = Boolean(options?.cancelable);
                this.detail = options?.detail;
                this.defaultPrevented = false;
            }
        };

        globalThis.fetch = async () => ({
            ok: true,
            redirected: false,
            json: async () => ({ redirect: 'http://adasi_portal_supplier.test/v1/ADSI_DEV/employee/claims/0vl4MN9q' }),
        });
        await submitAsync(form);

        globalThis.fetch = async () => ({
            ok: false,
            status: 409,
            json: async () => ({ message: 'Conflict', redirect: '/v1/ADSI_DEV/employee/claims/0vl4MN9q' }),
        });
        await submitAsync(form);

        assert.deepEqual(assignedUrls, [
            'http://adasi_portal_supplier.test/v1/ADSI_DEV/employee/claims/0vl4MN9q?_embed=1',
            'http://adasi_portal_supplier.test/v1/ADSI_DEV/employee/claims/0vl4MN9q?_embed=1',
        ]);
    } finally {
        Object.assign(globalThis, prior);
    }
});

test('error summary spans all columns when mounted inside a multi-column tw:grid form', () => {
    const previous = { window: globalThis.window, document: globalThis.document, CustomEvent: globalThis.CustomEvent };
    let prependedSummary = null;

    const form = {
        dataset: {},
        classList: { contains: (cls) => cls === 'tw:grid' || cls === 'tw:lg:grid-cols-12' },
        dispatchEvent() {},
        prepend(node) {
            node.parentElement = form;
            prependedSummary = node;
        },
        querySelector: () => null,
        querySelectorAll: () => [],
    };

    try {
        globalThis.window = { requestAnimationFrame: (cb) => cb(), AdasiI18n: { t: (key) => key } };
        globalThis.document = {
            createElement: (tag) => ({
                tagName: tag.toUpperCase(),
                children: [],
                attributes: new Map(),
                setAttribute(k, v) { this.attributes.set(k, v); },
                append(...kids) { this.children.push(...kids); },
                replaceChildren(...kids) { this.children = kids; },
                focus() {},
                scrollIntoView() {},
            }),
        };
        globalThis.CustomEvent = class { constructor(type, opts) { this.type = type; this.detail = opts?.detail; } };

        handleValidationErrors(form, { description: ['The description field is required.'] });

        assert.ok(prependedSummary);
        assert.ok(prependedSummary.className.includes('tw:col-span-full'), 'grid error summary must span all columns');
        assert.ok(prependedSummary.className.includes('tw:min-w-0'));
        assert.ok(prependedSummary.className.includes('tw:mb-0'));
    } finally {
        Object.assign(globalThis, previous);
    }
});

function makeTestElement(tag, { readOnlyClassName = false } = {}) {
    const attributes = new Map();
    const el = {
        tagName: tag.toUpperCase(),
        children: [],
        attributes,
        hidden: false,
        textContent: '',
        focused: false,
        parentElement: null,
        setAttribute(k, v) {
            attributes.set(k, String(v));
            if (k === 'id') this.id = String(v);
        },
        getAttribute(k) {
            return attributes.has(k) ? attributes.get(k) : null;
        },
        removeAttribute(k) {
            attributes.delete(k);
        },
        append(...kids) {
            for (const kid of kids) {
                if (typeof kid === 'object' && kid !== null) kid.parentElement = this;
                this.children.push(kid);
            }
        },
        replaceChildren(...kids) {
            this.children = [];
            this.append(...kids);
        },
        focus() { this.focused = true; },
        scrollIntoView() {},
    };
    if (readOnlyClassName) {
        Object.defineProperty(el, 'className', {
            get() {
                return { baseVal: attributes.get('class') || '' };
            },
        });
    } else {
        el.className = '';
    }
    return el;
}

test('error summary enforces full-width span, WCAG heading binding, Lucide icon, and flex basis across layouts', () => {
    const previous = { window: globalThis.window, document: globalThis.document, CustomEvent: globalThis.CustomEvent };

    const scenarios = [
        { label: 'responsive md grid', classTokens: ['tw:grid', 'tw:md:grid-cols-12'], computedDisplay: 'grid', expectFlexBasis: false },
        { label: 'computed css grid without tw:grid class', classTokens: ['custom-form-grid'], computedDisplay: 'grid', expectFlexBasis: false },
        { label: 'flex form container', classTokens: ['tw:flex', 'tw:flex-wrap'], computedDisplay: 'flex', expectFlexBasis: true },
    ];

    try {
        globalThis.document = {
            createElement: (tag) => makeTestElement(tag),
            createElementNS: (_ns, tag) => makeTestElement(tag, { readOnlyClassName: true }),
        };
        globalThis.CustomEvent = class { constructor(type, opts) { this.type = type; this.detail = opts?.detail; } };

        for (const scenario of scenarios) {
            let prependedSummary = null;
            const form = {
                dataset: {},
                classList: { contains: (cls) => scenario.classTokens.includes(cls) },
                dispatchEvent() {},
                prepend(node) {
                    node.parentElement = form;
                    prependedSummary = node;
                },
                querySelector: () => null,
                querySelectorAll: () => [],
            };

            globalThis.window = {
                requestAnimationFrame: (cb) => cb(),
                AdasiI18n: { t: (key) => key },
                getComputedStyle: () => ({ display: scenario.computedDisplay }),
            };

            handleValidationErrors(form, { description: ['The description field is required.'] });

            assert.ok(prependedSummary, `${scenario.label}: summary created`);
            assert.ok(prependedSummary.className.includes('tw:col-span-full'), `${scenario.label}: missing tw:col-span-full`);
            assert.ok(prependedSummary.className.includes('tw:w-full'), `${scenario.label}: missing tw:w-full`);
            assert.ok(prependedSummary.className.includes('tw:min-w-0'), `${scenario.label}: missing tw:min-w-0`);
            assert.ok(prependedSummary.className.includes('tw:scroll-mt-20'), `${scenario.label}: missing tw:scroll-mt-20`);
            assert.ok(prependedSummary.className.includes('tw:rounded-ui-md'), `${scenario.label}: missing tw:rounded-ui-md`);
            assert.ok(prependedSummary.className.includes('tw:p-4'), `${scenario.label}: missing tw:p-4`);
            if (scenario.expectFlexBasis) {
                assert.ok(prependedSummary.className.includes('tw:basis-full'), `${scenario.label}: flex container needs tw:basis-full`);
            }

            const titleNode = prependedSummary.children[0];
            assert.ok(titleNode?.id, `${scenario.label}: summary heading must have an id`);
            assert.equal(prependedSummary.getAttribute('aria-labelledby'), titleNode.id, `${scenario.label}: summary must use aria-labelledby`);

            const iconNode = titleNode.children.find((child) => child.tagName === 'SVG');
            assert.ok(iconNode, `${scenario.label}: expected Lucide SVG error icon inside title`);
            assert.equal(iconNode.getAttribute('aria-hidden'), 'true');
            assert.ok((iconNode.getAttribute('class') || '').includes('tw:text-error'));
        }
    } finally {
        Object.assign(globalThis, previous);
    }
});

test('date-picker inline errors anchor outside hidden native input and mirror ARIA + focus onto visible trigger', () => {
    const previous = { window: globalThis.window, document: globalThis.document, CustomEvent: globalThis.CustomEvent };

    const insertedAfterPicker = [];
    const insertedAfterNativeInput = [];
    const summary = makeTestElement('div');
    const dialog = { open: true };

    const nativeWrapper = {
        hidden: true,
        classList: { contains: () => false },
    };
    const enhancedWrapper = {
        hidden: false,
        classList: { contains: () => false },
    };
    const calendarTrigger = makeTestElement('button');
    calendarTrigger.id = 'claim_date_trigger';

    const datePicker = {
        tagName: 'DIV',
        querySelector: (selector) => {
            if (selector === '[data-calendar-enhanced]') return enhancedWrapper;
            if (selector === '[data-calendar-trigger]') return calendarTrigger;
            if (selector === '[data-calendar-native]') return nativeWrapper;
            return null;
        },
        insertAdjacentElement(pos, node) {
            insertedAfterPicker.push({ pos, node });
            node.removed = false;
            node.remove = () => { node.removed = true; };
        },
    };

    const dateInput = makeTestElement('input');
    dateInput.id = 'claim_date';
    dateInput.name = 'claim_date';
    dateInput.type = 'date';
    dateInput.parentElement = nativeWrapper;
    dateInput.closest = (selector) => {
        if (selector.includes('dialog')) return dialog;
        if (selector.includes('[data-adasi-date-picker]')) return datePicker;
        if (selector.includes('[data-calendar-native]')) return nativeWrapper;
        return null;
    };
    dateInput.insertAdjacentElement = (pos, node) => {
        insertedAfterNativeInput.push({ pos, node });
    };

    const trackedInvalidNodes = [dateInput, calendarTrigger];
    const form = {
        dataset: {},
        classList: { contains: () => false },
        dispatchEvent() {},
        querySelector: (selector) => {
            if (selector === '[data-async-error-summary]') return summary;
            if (selector.includes('claim_date')) return dateInput;
            return null;
        },
        querySelectorAll: (selector) => {
            if (selector === '[data-async-error]') return insertedAfterPicker.map((entry) => entry.node);
            if (selector === '[data-async-invalid]') return trackedInvalidNodes.filter((n) => n.attributes.has('data-async-invalid'));
            if (selector.includes('claim_date')) return [dateInput];
            return [];
        },
    };

    try {
        globalThis.window = { requestAnimationFrame: (cb) => cb(), AdasiI18n: { t: (key) => key } };
        globalThis.document = {
            createElement: (tag) => makeTestElement(tag),
            createElementNS: (_ns, tag) => makeTestElement(tag, { readOnlyClassName: true }),
        };
        globalThis.CustomEvent = class { constructor(type, opts) { this.type = type; this.detail = opts?.detail; } };

        handleValidationErrors(form, { claim_date: ['The claim date field is required.'] });

        assert.equal(insertedAfterNativeInput.length, 0, 'must not insert inline error inside hidden [data-calendar-native]');
        assert.equal(insertedAfterPicker.length, 1, 'must insert inline error after visible [data-adasi-date-picker]');
        assert.equal(insertedAfterPicker[0].pos, 'afterend');
        assert.equal(insertedAfterPicker[0].node.textContent, 'The claim date field is required.');

        assert.equal(calendarTrigger.getAttribute('aria-invalid'), 'true', 'visible date trigger must carry aria-invalid');
        assert.ok(
            (calendarTrigger.getAttribute('aria-describedby') || '').includes(insertedAfterPicker[0].node.id),
            'visible date trigger aria-describedby must reference inline error id',
        );
        assert.equal(calendarTrigger.focused, true, 'must focus visible calendar trigger instead of hidden native input');
        assert.equal(dateInput.focused, false);

        clearValidationErrors(form);

        assert.equal(insertedAfterPicker[0].node.removed, true, 'clearValidationErrors must remove date-picker inline error');
        assert.equal(calendarTrigger.getAttribute('aria-invalid'), null, 'clearValidationErrors must clear aria-invalid on trigger');
        assert.equal(calendarTrigger.getAttribute('aria-describedby'), null, 'clearValidationErrors must clear aria-describedby on trigger');
    } finally {
        Object.assign(globalThis, previous);
    }
});

test('claim create, ga settlement, and payment voucher views declare full-width wrappers and mounted async summary slots', () => {
    const repoRoot = resolve(import.meta.dirname, '..', '..');

    const claimCreate = readFileSync(resolve(repoRoot, 'resources/views/employee/claims/create.blade.php'), 'utf8');
    assert.match(claimCreate, /tw:mx-auto[^"]*tw:w-full/, 'employee/claims/create outer wrapper needs tw:w-full for WorkspaceShell flex embeds');
    assert.match(claimCreate, /tw:lg:col-span-8[\s\S]*?<div\s+data-async-error-summary\s+hidden><\/div>/, 'employee/claims/create must mount data-async-error-summary inside main column');

    const gaSettlement = readFileSync(resolve(repoRoot, 'resources/views/ga/settlements/form.blade.php'), 'utf8');
    assert.match(gaSettlement, /tw:mx-auto[^"]*tw:w-full/, 'ga/settlements/form outer wrapper needs tw:w-full for WorkspaceShell flex embeds');
    assert.match(gaSettlement, /tw:lg:col-span-8[\s\S]*?<div\s+data-async-error-summary\s+hidden><\/div>/, 'ga/settlements/form must mount data-async-error-summary inside main column');

    const paymentVoucher = readFileSync(resolve(repoRoot, 'resources/views/payment-vouchers/create.blade.php'), 'utf8');
    assert.match(paymentVoucher, /tw:mx-auto[^"]*tw:w-full[^"]*tw:max-w-5xl/, 'payment-vouchers/create outer wrapper needs tw:w-full');
});

test('validation errors on hidden-backed browse fields mark, place inline error below, and focus the visible display input', () => {
    const previous = {
        window: globalThis.window,
        document: globalThis.document,
        CustomEvent: globalThis.CustomEvent,
    };

    const insertedAfterBrowse = [];
    const dialog = { open: true };
    const displayInput = makeTestElement('input');
    displayInput.id = 'grUploadPurchaseOrder';
    displayInput.type = 'text';

    const browseField = {
        attributes: new Map(),
        querySelector(selector) {
            if (selector.includes('[data-ui-browse-display]')) return displayInput;
            return null;
        },
        insertAdjacentElement(pos, node) {
            insertedAfterBrowse.push({ pos, node });
            node.removed = false;
            node.remove = () => { node.removed = true; };
        },
    };

    const hiddenInput = makeTestElement('input');
    hiddenInput.id = 'grUploadPurchaseOrder_value';
    hiddenInput.name = 'purchase_order';
    hiddenInput.type = 'hidden';
    hiddenInput.closest = (selector) => {
        if (selector.includes('dialog')) return dialog;
        if (selector.includes('[data-ui-browse-field]')) return browseField;
        return null;
    };

    const summary = makeTestElement('div');
    summary.id = 'uploadGrSummary';
    summary.setAttribute('data-async-error-summary', '');

    const tracked = [hiddenInput, displayInput];
    const form = {
        dataset: {},
        classList: { contains: () => false },
        dispatchEvent() {},
        querySelector: (selector) => {
            if (selector === '[data-async-error-summary]') return summary;
            if (selector.includes('purchase_order')) return hiddenInput;
            return null;
        },
        querySelectorAll: (selector) => {
            if (selector === '[data-async-error]') return insertedAfterBrowse.map((entry) => entry.node);
            if (selector === '[data-async-invalid]') return tracked.filter((n) => n.attributes.has('data-async-invalid'));
            if (selector.includes('purchase_order')) return [hiddenInput];
            return [];
        },
    };

    try {
        globalThis.window = { requestAnimationFrame: (cb) => cb(), AdasiI18n: { t: (key) => key } };
        globalThis.document = {
            createElement: (tag) => makeTestElement(tag),
            createElementNS: (_ns, tag) => makeTestElement(tag, { readOnlyClassName: true }),
        };
        globalThis.CustomEvent = class { constructor(type, opts) { this.type = type; this.detail = opts?.detail; } };

        handleValidationErrors(form, { purchase_order: ['The purchase order field is required.'] });

        assert.equal(insertedAfterBrowse.length, 1, 'inline error must render after [data-ui-browse-field]');
        assert.equal(displayInput.getAttribute('aria-invalid'), 'true');
        assert.ok((displayInput.getAttribute('aria-describedby') || '').includes(insertedAfterBrowse[0].node.id));
        assert.equal(displayInput.focused, true, 'must focus visible browse display input instead of hidden input');
        assert.equal(hiddenInput.focused, false);

        clearValidationErrors(form);
        assert.equal(displayInput.getAttribute('aria-invalid'), null);
        assert.equal(insertedAfterBrowse[0].node.removed, true);
    } finally {
        Object.assign(globalThis, previous);
    }
});
