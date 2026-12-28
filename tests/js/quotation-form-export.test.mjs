import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { exportEntries, errorMessages, fileNameFrom, resolveExportUrl, runExport } from '../../resources/js/quotation-form-export.js';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

const formData = (pairs) => {
    const data = new FormData();
    for (const [key, value] of pairs) data.append(key, value);
    return data;
};

test('export entries drop files, action, and _method override but keep every entered field', () => {
    const entries = exportEntries(formData([
        ['_token', 'csrf'],
        ['_method', 'PUT'],
        ['action', 'submitted'],
        ['items[0][pr_item_id]', '7'],
        ['items[0][available_length_input]', '2300-2500'],
        ['items[0][mtc_file]', new File(['x'], 'mtc.pdf', { type: 'application/pdf' })],
        ['items[0][notes]', ''],
    ]));
    assert.deepEqual([...entries.entries()], [
        ['_token', 'csrf'],
        ['items[0][pr_item_id]', '7'],
        ['items[0][available_length_input]', '2300-2500'],
        ['items[0][notes]', ''],
    ]);
});

test('resolveExportUrl normalizes same-host URLs to avoid scheme mismatch', () => {
    const originalWindow = globalThis.window;
    globalThis.window = { location: { origin: 'https://portal.test', host: 'portal.test' } };
    try {
        assert.equal(
            resolveExportUrl('http://portal.test/v2/ADSI_PRD/purchasing/requisitions/export-form'),
            '/v2/ADSI_PRD/purchasing/requisitions/export-form'
        );
        assert.equal(resolveExportUrl('https://other.test/export'), 'https://other.test/export');
        assert.equal(resolveExportUrl('/relative/export'), '/relative/export');
    } finally {
        globalThis.window = originalWindow;
    }
});

test('runExport normalizes both primary and fallback URLs on same-host HTTPS', async () => {
    const originalWindow = globalThis.window;
    globalThis.window = { location: { origin: 'https://portal.test', host: 'portal.test' } };
    try {
        const fetched = [];
        const fallbacks = [];
        const result = await runExport({
            form: fakeForm(),
            url: 'http://portal.test/v2/ADSI_PRD/purchasing/requisitions/export-form',
            fallbackUrl: 'http://portal.test/v2/ADSI_PRD/purchasing/requisitions/import-template',
            formDataFactory: () => formData([['items[0][material_name]', 'SKD11']]),
            fetchImpl: async (url) => {
                fetched.push(url);
                return new Response(JSON.stringify({ message: 'Rate limited' }), { status: 429, headers: { 'Content-Type': 'application/json' } });
            },
            notify: () => {},
            download: () => {},
            fallbackDownload: (url) => fallbacks.push(url),
        });
        assert.equal(result.ok, false);
        assert.equal(result.fallback, true);
        assert.deepEqual(fetched, ['/v2/ADSI_PRD/purchasing/requisitions/export-form']);
        assert.deepEqual(fallbacks, ['/v2/ADSI_PRD/purchasing/requisitions/import-template']);
    } finally {
        globalThis.window = originalWindow;
    }
});

test('error messages are flattened, de-duplicated and bounded', () => {
    assert.deepEqual(errorMessages({ 'items.0.price_per_kg': ['Bad price'], 'items.1.price_per_kg': ['Bad price', 'Other'] }), ['Bad price', 'Other']);
    assert.equal(errorMessages(Object.fromEntries(Array.from({ length: 9 }, (_, i) => [`f${i}`, [`m${i}`]]))).length, 5);
    assert.deepEqual(errorMessages(null), []);
});

test('the download name comes from Content-Disposition, else the fallback', () => {
    assert.equal(fileNameFrom('attachment; filename=template_import_quotation_REQ_10_2026_900.xlsx', 'x.xlsx'), 'template_import_quotation_REQ_10_2026_900.xlsx');
    assert.equal(fileNameFrom('attachment; filename="a b.xlsx"', 'x.xlsx'), 'a b.xlsx');
    assert.equal(fileNameFrom("attachment; filename*=UTF-8''q%20f.xlsx", 'x.xlsx'), 'q f.xlsx');
    assert.equal(fileNameFrom(null, 'x.xlsx'), 'x.xlsx');
});

const fakeForm = () => ({ values: { 'items[0][price_per_kg]': 'abc' }, submitted: false, reset() { this.values = {}; }, submit() { this.submitted = true; } });

test('a 422 downloads the blank template fallback, reports a warning, and leaves the form untouched', async () => {
    const form = fakeForm();
    const before = JSON.stringify(form.values);
    const notices = [];
    const fallbacks = [];
    const result = await runExport({
        form,
        url: '/supplier/quotations/x/export-form',
        fallbackUrl: '/supplier/quotations/x/import-template',
        formDataFactory: () => formData([['items[0][price_per_kg]', 'abc']]),
        fetchImpl: async () => new Response(JSON.stringify({ message: 'Invalid', errors: { 'items.0.price_per_kg': ['The price must be a number.'] } }), { status: 422, headers: { 'Content-Type': 'application/json' } }),
        notify: (type, message) => notices.push([type, message]),
        download: () => assert.fail('no populated file on 422'),
        fallbackDownload: (url) => fallbacks.push(url),
    });
    assert.equal(result.ok, false);
    assert.equal(result.fallback, true);
    assert.deepEqual(fallbacks, ['/supplier/quotations/x/import-template']);
    assert.deepEqual(result.errors, ['The price must be a number.']);
    assert.equal(notices[0][0], 'warning');
    assert.match(notices[0][1], /you downloaded a blank template without your entered data/i);
    assert.match(notices[0][1], /The price must be a number\./);
    assert.equal(JSON.stringify(form.values), before);
    assert.equal(form.submitted, false);
});

test('a network or 500 failure downloads the blank template fallback and reports a warning', async () => {
    const form = fakeForm();
    const notices = [];
    const fallbacks = [];
    const result = await runExport({
        form,
        url: '/supplier/quotations/x/export-form',
        fallbackUrl: '/supplier/quotations/x/import-template',
        formDataFactory: () => formData([['items[0][price_per_kg]', '10']]),
        fetchImpl: async () => {
            throw new Error('network down');
        },
        notify: (type, message) => notices.push([type, message]),
        download: () => assert.fail('no populated file on network error'),
        fallbackDownload: (url) => fallbacks.push(url),
    });
    assert.equal(result.ok, false);
    assert.equal(result.fallback, true);
    assert.deepEqual(fallbacks, ['/supplier/quotations/x/import-template']);
    assert.equal(notices[0][0], 'warning');
    assert.match(notices[0][1], /you downloaded a blank template instead/i);
});

test('a 200 downloads the blob without submitting or resetting the form', async () => {
    const form = fakeForm();
    let request;
    const downloads = [];
    const result = await runExport({
        form,
        url: '/export-form',
        csrfToken: 'csrf',
        formDataFactory: () => formData([['_token', 'csrf'], ['action', 'draft'], ['items[0][pr_item_id]', '7']]),
        fetchImpl: async (url, init) => { request = { url, init }; return new Response(new Blob(['xlsx']), { status: 200, headers: { 'Content-Disposition': 'attachment; filename=f.xlsx' } }); },
        notify: () => {},
        download: (blob, name) => downloads.push(name),
    });
    assert.equal(result.ok, true);
    assert.equal(result.fallback, false);
    assert.deepEqual(downloads, ['f.xlsx']);
    assert.equal(request.init.method, 'POST');
    assert.equal(request.init.headers.Accept, 'application/json');
    assert.equal(request.init.headers['X-CSRF-TOKEN'], 'csrf');
    assert.equal(request.init.body.has('action'), false);
    assert.equal(form.submitted, false);
    assert.equal(JSON.stringify(form.values), JSON.stringify(fakeForm().values));
});

test('the quotation form wires the single Download Template item through a lazy DOM marker', () => {
    const view = read('resources/views/supplier/quotations/_import_controls.blade.php');
    assert.match(view, /data-quotation-form-export/);
    assert.match(view, /route\('supplier\.quotations\.export-form', \$pr\)/);
    assert.match(view, /data-fallback-url="\{\{\s*route\('supplier\.quotations\.import-template', \$pr\)\s*\}\}"/);
    assert.doesNotMatch(view, /export_form/);
    const app = read('resources/js/app.js');
    assert.match(app, /hasMarker\('\[data-quotation-form-export\]'\)\) import\('\.\/quotation-form-export'\)/);
    assert.doesNotMatch(app, /^import .*quotation-form-export/m);
});

test('a 409 conflict skips blank template fallback and dispatches adasi:form-conflict', async () => {
    const conflicts = [];
    const fallbacks = [];
    const form = {
        ...fakeForm(),
        dispatchEvent(event) {
            conflicts.push(event);
            event.preventDefault();
            return false;
        },
    };
    const result = await runExport({
        form,
        url: '/supplier/quotations/x/export-form',
        fallbackUrl: '/supplier/quotations/x/import-template',
        formDataFactory: () => formData([['items[0][price_per_kg]', '10']]),
        fetchImpl: async () => new Response(JSON.stringify({ code: 'invitation_cancelled', message: 'Cancelled' }), { status: 409, headers: { 'Content-Type': 'application/json' } }),
        notify: () => assert.fail('handled 409 conflict must not show fallback toast'),
        download: () => assert.fail('no file download on 409'),
        fallbackDownload: (url) => fallbacks.push(url),
    });
    assert.equal(result.ok, false);
    assert.equal(result.fallback, false);
    assert.equal(result.conflict, true);
    assert.deepEqual(fallbacks, []);
    assert.equal(conflicts.length, 1);
    assert.equal(conflicts[0].type, 'adasi:form-conflict');
});
