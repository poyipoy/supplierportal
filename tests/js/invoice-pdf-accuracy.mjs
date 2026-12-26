/**
 * How often the invoice PDF suggestions are right, measured on real samples that never enter the repository.
 * Not a test (the name does not end in .test.mjs). It prints counts only: no contents, file names or names.
 *
 *   INVOICE_PDF_SAMPLE_DIR=/path/to/samples node tests/js/invoice-pdf-accuracy.mjs
 *
 * The directory holds the PDFs and expected.json:
 *
 *   [
 *     {
 *       "invoice": "a.pdf",
 *       "tax_invoice": "a-tax.pdf",
 *       "expected": {
 *         "invoice_number": "INV-001",
 *         "invoice_date": "2026-01-31",
 *         "dpp": "1000000.00",
 *         "vat": "110000.00",
 *         "tax_invoice_number": "01.00.26.00000000001"
 *       }
 *     }
 *   ]
 *
 * "invoice" or "tax_invoice" may be left out. In "expected", a field left out is not counted, and null means
 * that no suggestion should appear.
 */
import { readFile } from 'node:fs/promises';
import { join } from 'node:path';
import { suggestFromDocuments, toCents } from '../../resources/js/invoice-pdf-parse.js';
import { readPdfText } from '../../resources/js/invoice-pdf-reader.js';

const FIELDS = {
    invoice_number: { suggestion: 'invoiceNumber', same: (a, b) => a === b.trim() },
    invoice_date: { suggestion: 'invoiceDate', same: (a, b) => a === b },
    dpp: { suggestion: 'dpp', same: (a, b) => toCents(a) === toCents(b) },
    vat: { suggestion: 'vat', same: (a, b) => toCents(a) === toCents(b) },
    tax_invoice_number: { suggestion: 'taxInvoiceNumber', same: (a, b) => a.replace(/\D/g, '') === b.replace(/\D/g, '') },
};

const stop = (message) => {
    console.error(message);
    process.exit(1);
};

const directory = process.env.INVOICE_PDF_SAMPLE_DIR;
if (!directory) stop('Set INVOICE_PDF_SAMPLE_DIR to a directory holding the sample PDFs and expected.json.');

let samples;
try {
    samples = JSON.parse(await readFile(join(directory, 'expected.json'), 'utf8'));
} catch {
    // The parser's own message would quote the file.
    stop('INVOICE_PDF_SAMPLE_DIR needs a readable expected.json holding valid JSON.');
}
if (!Array.isArray(samples) || samples.length === 0) stop('expected.json must hold a non-empty list of samples.');

const loadEngine = async () => ({ pdfjs: await import('pdfjs-dist/legacy/build/pdf.mjs'), createWorker: () => null });
let unreadable = 0;

async function pagesOf(name) {
    if (!name) return null;
    try {
        const bytes = await readFile(join(directory, name));
        const file = { size: bytes.length, arrayBuffer: async () => new Uint8Array(bytes).buffer };

        return (await readPdfText(file, { loadEngine })).pages;
    } catch {
        unreadable += 1;

        return null;
    }
}

const totals = Object.fromEntries(Object.keys(FIELDS).map((field) => [field, { correct: 0, wrong: 0, none: 0 }]));

for (const sample of samples) {
    const suggestions = suggestFromDocuments({
        invoice: await pagesOf(sample.invoice),
        tax: await pagesOf(sample.tax_invoice),
    });
    for (const [field, { suggestion, same }] of Object.entries(FIELDS)) {
        const expected = sample.expected?.[field];
        if (expected === undefined) continue;

        const got = suggestions[suggestion]?.value ?? null;
        if (got === null) totals[field][expected === null ? 'correct' : 'none'] += 1;
        else totals[field][expected !== null && same(got, String(expected)) ? 'correct' : 'wrong'] += 1;
    }
}

const share = (count, total) => `${count} (${total ? Math.round((count / total) * 100) : 0}%)`;
console.log(`Samples: ${samples.length}. Files that could not be read: ${unreadable}.`);
console.log(['field', 'counted', 'correct', 'wrong', 'no suggestion'].map((cell) => cell.padEnd(20)).join(''));
for (const [field, { correct, wrong, none }] of Object.entries(totals)) {
    const counted = correct + wrong + none;
    console.log([field, counted, share(correct, counted), share(wrong, counted), share(none, counted)]
        .map((cell) => String(cell).padEnd(20)).join(''));
}
