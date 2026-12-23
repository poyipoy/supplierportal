import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const readRepo = (rel) => readFileSync(new URL(`../../${rel}`, import.meta.url), 'utf8');

import {
    centsToInputValue,
    computePph23Cents,
    computeVerificationTotalsCents,
    evaluateSectionAChecks,
    formatIdrCurrency,
    resolveContextualNoteState,
    resolvePdfViewerApi,
    resolveSafeInlineDocumentUrl,
    toCents,
    triggerFullFramePreview,
} from '../../resources/js/finance-invoice-verification.js';

test('toCents and formatIdrCurrency maintain exact integer-cent precision for large IDR invoices', () => {
    assert.equal(toCents('125000000.50'), 12500000050);
    assert.equal(toCents('0'), 0);
    assert.equal(toCents(''), 0);
    assert.equal(centsToInputValue(12500000050), '125000000.50');
    assert.equal(formatIdrCurrency(10900000000), 'Rp 109.000.000');
    assert.equal(formatIdrCurrency(-500000), '-Rp 5.000');
});

test('computePph23Cents and computeVerificationTotalsCents match SESUAI vs TIDAK_SESUAI and deductions', () => {
    assert.equal(computePph23Cents('100000000', '2'), 200000000);
    assert.equal(computePph23Cents('5000000.00', '1.5'), 7500000);

    const matched = computeVerificationTotalsCents({
        dppCents: 10000000000, // Rp 100,000,000
        invoicePpnCents: 1100000000, // Rp 11,000,000
        ppnStatus: 'SESUAI',
        verifiedPpnRaw: '9999999', // must be ignored when SESUAI
        pph23Applicable: true,
        pph23BaseRaw: '100000000',
        pph23RateRaw: '2',
        pph23AmountRaw: '2000000',
        pph42Applicable: true,
        pph42AmountRaw: '500000',
        pph21Applicable: false,
        pph21AmountRaw: '900000', // ignored because unchecked
    });

    assert.equal(matched.ppnCents, 1100000000);
    assert.equal(matched.totalPphCents, 250000000);
    assert.equal(matched.netPayableCents, 10850000000);
    assert.equal(matched.isNetPositive, true);

    const mismatchZero = computeVerificationTotalsCents({
        dppCents: 100000000, // Rp 1,000,000
        invoicePpnCents: 11000000,
        ppnStatus: 'TIDAK_SESUAI',
        verifiedPpnRaw: '0',
        pph23Applicable: true,
        pph23AmountRaw: '1000000',
    });

    assert.equal(mismatchZero.ppnCents, 0);
    assert.equal(mismatchZero.netPayableCents, 0);
    assert.equal(mismatchZero.isNetPositive, false);
});

test('resolveContextualNoteState reveals and marks required on NOT_OK or 3-Way variance', () => {
    assert.deepEqual(
        resolveContextualNoteState({ selectedValue: 'OK', hasValue: false, hasError: false, isRequiredVariance: false, manuallyExpanded: false }),
        { expanded: false, required: false, tone: 'optional' },
    );

    assert.deepEqual(
        resolveContextualNoteState({ selectedValue: 'NOT_OK', hasValue: false, hasError: false, isRequiredVariance: false, manuallyExpanded: false }),
        { expanded: true, required: true, tone: 'required' },
    );

    assert.deepEqual(
        resolveContextualNoteState({ selectedValue: 'OK', hasValue: false, hasError: false, isRequiredVariance: true, manuallyExpanded: false }),
        { expanded: true, required: true, tone: 'required' },
    );

    assert.deepEqual(
        resolveContextualNoteState({ selectedValue: 'OK', hasValue: true, hasError: false, isRequiredVariance: false, manuallyExpanded: false }),
        { expanded: true, required: false, tone: 'optional' },
    );
});

test('evaluateSectionAChecks detects missing notes on NOT_OK or GR variance', () => {
    const varianceMissingNote = evaluateSectionAChecks([
        { key: 'invoice_check', value: 'OK', note: '', varianceRequired: false },
        { key: 'tax_invoice_check', value: 'NOT_APPLICABLE', note: '', varianceRequired: false },
        { key: 'po_check', value: 'OK', note: '', varianceRequired: false },
        { key: 'delivery_note_check', value: 'OK', note: '', varianceRequired: false },
        { key: 'gr_check', value: 'OK', note: '   ', varianceRequired: true },
    ]);

    assert.equal(varianceMissingNote.checkedCount, 5);
    assert.equal(varianceMissingNote.allChecked, true);
    assert.equal(varianceMissingNote.allEligiblePass, false);
    assert.deepEqual(varianceMissingNote.missingRequiredNotes, ['gr_check']);

    const ready = evaluateSectionAChecks([
        { key: 'invoice_check', value: 'OK', note: '', varianceRequired: false },
        { key: 'tax_invoice_check', value: 'NOT_APPLICABLE', note: '', varianceRequired: false },
        { key: 'po_check', value: 'OK', note: '', varianceRequired: false },
        { key: 'delivery_note_check', value: 'NOT_APPLICABLE', note: '', varianceRequired: false },
        { key: 'gr_check', value: 'OK', note: 'Selisih pembulatan diterima sesuai konfirmasi GR.', varianceRequired: true },
    ]);

    assert.equal(ready.allEligiblePass, true);
    assert.deepEqual(ready.missingRequiredNotes, []);
});

test('resolveSafeInlineDocumentUrl rejects cross-origin URLs and adds inline=1', () => {
    assert.equal(
        resolveSafeInlineDocumentUrl('https://portal.local/local-invoice-documents/abc123', 'https://portal.local'),
        'https://portal.local/local-invoice-documents/abc123?inline=1',
    );
    assert.equal(
        resolveSafeInlineDocumentUrl('https://evil.example/local-invoice-documents/abc123', 'https://portal.local'),
        null,
    );
});

test('CSS containment prevents tw:sr-only overflow from corrupting record-workspace height', () => {
    const css = readRepo('resources/css/invoice-verification.css');
    const recordCss = readRepo('resources/css/flush/record.css');

    // Every container hosting tw:sr-only (position: absolute) inside the verification workspace
    // must establish a positioning context so Blink does not place them on <html> scrollHeight.
    assert.match(css, /\.ui-invoice-verify__fieldset-reset\s*\{[^}]*position:\s*relative\b/s);
    assert.match(css, /\.ui-invoice-verify__check-notes\s*\{[^}]*position:\s*relative\b/s);
    assert.match(css, /\.ui-invoice-verify__tax-inputs\s*\{[^}]*position:\s*relative\b/s);

    // Record workspace split panes under data-record-fill="true" must also isolate absolute descendants.
    assert.match(recordCss, /\.ui-record-ws\[data-record-fill="true"\]\s+\.ui-record-ws__top\s*\{[^}]*position:\s*relative\b/s);
    assert.match(recordCss, /\.ui-record-ws\[data-record-fill="true"\]\s+\.ui-record-ws__bottom\s*\{[^}]*position:\s*relative\b/s);
});

test('desktop layout keeps mobile context toggle hidden and aligns Section A columns consistently', () => {
    const workspaceBlade = readRepo('resources/views/finance/invoices/partials/_verification_workspace.blade.php');
    const css = readRepo('resources/css/invoice-verification.css');

    // Must not attach .ui-invoice-verify__mobile-toggle directly onto <x-ui.button> (which emits tw:inline-flex later in app.css).
    assert.doesNotMatch(workspaceBlade, /<x-ui\.button[\s\S]*?class="[^"]*ui-invoice-verify__mobile-toggle[^"]*"/s);
    assert.match(workspaceBlade, /<div\s+class="ui-invoice-verify__mobile-toggle">/);

    // Header and check rows must share deterministic grid columns instead of auto tracks.
    assert.match(css, /\.ui-invoice-verify__checks-head\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\)\s+14\.5rem\s+8\.75rem\s*;/s);
    assert.match(css, /\.ui-invoice-verify__check-row\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\)\s+14\.5rem\s+8\.75rem\s*;/s);
});

test('narrow and mobile viewports stack toolbar actions below a full-width stepper without squeezing', () => {
    const css = readRepo('resources/css/invoice-verification.css');

    assert.match(
        css,
        /@container\s+invoice-verify\s*\(max-width:\s*920px\)[\s\S]*?\.ui-invoice-verify__toolbar-strip\s*\{[^}]*flex-direction:\s*column\b/s,
    );
    assert.match(
        css,
        /@media\s*\(max-width:\s*60rem\)[\s\S]*?\.ui-invoice-verify__toolbar-strip\s*\{[^}]*flex-direction:\s*column\b/s,
    );
});

test('Open Full Frame uses registered AdasiPdfViewer API instead of undefined AdasiPdfPreview', async () => {
    const js = readRepo('resources/js/finance-invoice-verification.js');

    assert.doesNotMatch(js, /\bAdasiPdfPreview\b/);
    assert.match(js, /win\.AdasiPdfViewer\?\.resolveDocumentPreviewUrl\b/);

    let receivedOpts = null;
    const loadingCalls = [];
    const btn = {
        dataset: {
            docUrl: '/local-invoice-documents/doc-123',
            docTitle: 'Invoice - INVOICE-0123.pdf',
            docName: 'INVOICE-0123.pdf',
        },
    };
    const fakeWin = {
        AdasiPdfViewer: {
            openDocumentPreview: async (opts) => {
                receivedOpts = opts;
                return true;
            },
        },
        AdasiButton: {
            startLoading: (el) => loadingCalls.push(['start', el]),
            stopLoading: (el) => loadingCalls.push(['stop', el]),
        },
    };

    assert.equal(resolvePdfViewerApi(fakeWin), fakeWin.AdasiPdfViewer);
    const result = await triggerFullFramePreview(btn, fakeWin);
    assert.equal(result, true);
    assert.deepEqual(receivedOpts, {
        url: '/local-invoice-documents/doc-123',
        title: 'Invoice - INVOICE-0123.pdf',
        filename: 'INVOICE-0123.pdf',
    });
    assert.equal(btn.dataset.previewActive, undefined);
    assert.deepEqual(loadingCalls, [['start', btn], ['stop', btn]]);
});


