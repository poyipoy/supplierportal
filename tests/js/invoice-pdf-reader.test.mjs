import test from 'node:test';
import assert from 'node:assert/strict';
import { PDFDocument, StandardFonts } from 'pdf-lib';
import { createLatestRead, readPdfText } from '../../resources/js/invoice-pdf-reader.js';
import { parseInvoicePdf } from '../../resources/js/invoice-pdf-parse.js';

// Node runs pdf.js with its in-process worker; the browser engine is exercised in the browser.
const loadEngine = async () => ({
    pdfjs: await import('pdfjs-dist/legacy/build/pdf.mjs'),
    createWorker: () => null,
});
const read = (file, options = {}) => readPdfText(file, { loadEngine, ...options });

const pdfFile = (bytes, name = 'INV-001.pdf') => new File([bytes], name, { type: 'application/pdf' });

async function textPdf(pages) {
    const document = await PDFDocument.create();
    const font = await document.embedFont(StandardFonts.Helvetica);
    for (const lines of pages) {
        const page = document.addPage([595, 842]);
        lines.forEach((line, index) => page.drawText(line, { x: 50, y: 780 - index * 20, size: 11, font }));
    }
    return document.save();
}

// Smallest PNG: one transparent pixel.
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64');

async function imagePdf() {
    const document = await PDFDocument.create();
    const image = await document.embedPng(PNG);
    document.addPage([595, 842]).drawImage(image, { x: 50, y: 500, width: 200, height: 200 });
    return document.save();
}

// Standard security handler with random owner and user keys: the empty password never matches.
const encryptedPdf = () => Buffer.from([
    '%PDF-1.4',
    '1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj',
    '2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj',
    '3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] >> endobj',
    `4 0 obj << /Filter /Standard /V 1 /R 2 /P -4 /O <${'ab'.repeat(32)}> /U <${'cd'.repeat(32)}> >> endobj`,
    'trailer << /Root 1 0 R /Encrypt 4 0 R /ID [<00112233445566778899aabbccddeeff> <00112233445566778899aabbccddeeff>] >>',
    '%%EOF',
].join('\n'), 'latin1');

const fails = (code) => (error) => {
    assert.equal(error.code, code, String(error.stack));
    return true;
};

// An engine whose document never finishes loading, to prove the work is really stopped.
function hangingEngine() {
    const stopped = { task: 0, worker: 0 };
    const engine = async () => ({
        pdfjs: {
            getDocument: () => ({ promise: new Promise(() => {}), destroy: async () => { stopped.task += 1; } }),
            PDFWorker: { create: () => ({ destroy() {} }) },
        },
        createWorker: () => ({ addEventListener() {}, terminate: () => { stopped.worker += 1; } }),
    });
    return { engine, stopped };
}

test('reads the text of a normal PDF with positions the parser can use', async () => {
    const file = pdfFile(await textPdf([['Invoice No: INV-001', 'Invoice Date: 12/05/2026', 'DPP : 1.000.000', 'PPN : 110.000']]));

    const result = await read(file);
    const suggestions = parseInvoicePdf(result.pages);

    assert.equal(result.pagesRead, 1);
    assert.equal(suggestions.invoiceNumber.value, 'INV-001');
    assert.equal(suggestions.invoiceDate.value, '2026-05-12');
    assert.equal(suggestions.dpp.value, '1000000');
    assert.equal(suggestions.vat.value, '110000');
});

test('only the first three pages are read', async () => {
    const file = pdfFile(await textPdf([['page one'], ['page two'], ['page three'], ['page four'], ['page five']]));

    const result = await read(file);
    const text = result.pages.flat().map((item) => item.str).join(' ');

    assert.equal(result.pagesRead, 3);
    assert.equal(result.totalPages, 5);
    assert.match(text, /page three/);
    assert.doesNotMatch(text, /page four|page five/);
});

test('a scanned PDF, a locked PDF and garbage bytes are reported, not guessed', async () => {
    await assert.rejects(read(pdfFile(await imagePdf())), fails('no-text'));
    await assert.rejects(read(pdfFile(encryptedPdf())), fails('unreadable'));
    await assert.rejects(read(pdfFile(Buffer.from('this is not a pdf at all'))), fails('unreadable'));
});

test('a file over the form limit is refused before pdf.js is loaded', async () => {
    let loaded = false;
    const file = pdfFile(new Uint8Array(2048));

    await assert.rejects(readPdfText(file, { maxBytes: 1024, loadEngine: async () => { loaded = true; } }), fails('too-large'));

    assert.equal(loaded, false);
});

test('the time limit covers loading and reading and stops the worker', async () => {
    const file = pdfFile(new Uint8Array(16));
    await assert.rejects(readPdfText(file, { timeLimitMs: 20, loadEngine: () => new Promise(() => {}) }), fails('timeout'));

    const { engine, stopped } = hangingEngine();
    await assert.rejects(readPdfText(file, { timeLimitMs: 20, loadEngine: engine }), fails('timeout'));
    assert.deepEqual(stopped, { task: 1, worker: 1 });
});

test('a newer file cancels the older read, and its late result never appears', async () => {
    const hanging = hangingEngine();
    let engine = hanging.engine;
    const latest = createLatestRead({ loadEngine: () => engine() });

    const first = latest.read(pdfFile(new Uint8Array(16), 'old.pdf'));
    await new Promise((resolve) => setTimeout(resolve, 10));
    engine = loadEngine;
    const second = latest.read(pdfFile(await textPdf([['Invoice No: NEW-1']]), 'NEW-1.pdf'));

    assert.equal(await first, null);
    assert.deepEqual(hanging.stopped, { task: 1, worker: 1 });
    assert.equal(parseInvoicePdf((await second).pages).invoiceNumber.value, 'NEW-1');
});

test('removing the file cancels the read', async () => {
    const { engine, stopped } = hangingEngine();
    const latest = createLatestRead({ loadEngine: engine });

    const pending = latest.read(pdfFile(new Uint8Array(16)));
    await new Promise((resolve) => setTimeout(resolve, 10));
    latest.cancel();

    assert.equal(await pending, null);
    assert.deepEqual(stopped, { task: 1, worker: 1 });
});

test('a page with endless text stops being read at the item limit', async () => {
    const seen = { chunks: 0, reason: null };
    // Every chunk carries 1000 items and the stream never ends on its own (20 chunks ends the test).
    const stream = () => new ReadableStream({
        pull(controller) {
            seen.chunks += 1;
            if (seen.chunks > 20) return controller.close();
            controller.enqueue({
                items: Array.from({ length: 1000 }, () => ({ str: 'x', transform: [1, 0, 0, 1, 0, 0], width: 5, height: 10 })),
            });
        },
        cancel(reason) {
            seen.reason = reason;
        },
    });
    const page = {
        getViewport: () => ({ transform: [1, 0, 0, -1, 0, 842] }),
        streamTextContent: stream,
        getTextContent: async () => { throw new Error('the whole page must not be collected at once'); },
    };
    const engine = async () => ({
        pdfjs: {
            getDocument: () => ({
                promise: Promise.resolve({ numPages: 1, getPage: async () => page }),
                destroy: async () => {},
            }),
            PDFWorker: { create: () => ({ destroy() {} }) },
        },
        createWorker: () => null,
    });

    const result = await readPdfText(pdfFile(new Uint8Array(16)), { loadEngine: engine });

    assert.equal(result.pages[0].length, 3000);
    assert.ok(seen.chunks < 6, `${seen.chunks} chunks were produced`);
    assert.ok(seen.reason instanceof Error, 'the stream is cancelled with an Error');
});

test('a worker that cannot start ends the read at once instead of waiting for the limit', async () => {
    let fail;
    const engine = async () => ({
        pdfjs: {
            getDocument: () => ({ promise: new Promise(() => {}), destroy: async () => {} }),
            PDFWorker: { create: () => ({ destroy() {} }) },
        },
        createWorker: () => ({ addEventListener: (name, listener) => { if (name === 'error') fail = listener; }, terminate() {} }),
    });

    const pending = readPdfText(pdfFile(new Uint8Array(16)), { loadEngine: engine, timeLimitMs: 5000 });
    await new Promise((resolve) => setTimeout(resolve, 10));
    fail(new Event('error'));

    await assert.rejects(pending, fails('unreadable'));
});
