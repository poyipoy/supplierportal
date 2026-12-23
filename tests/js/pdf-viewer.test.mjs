import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    bootPdfViewer,
    openBlobPreview,
    openDocumentPreview,
    resolveDocumentPreviewUrl,
} from '../../resources/js/pdf-viewer.js';
import { executeRowGridAction } from '../../resources/js/grid/adasi-ag-row-commands.js';
import { classifyPortalDocumentAction } from '../../resources/js/document-url-classifier.js';
import { putPrintJob } from '../../resources/js/print-job-store.js';

const ORIGIN = 'http://localhost:8000';

function createModalFixture(doc) {
    const attrs = new Map();
    const listeners = new Map();
    const createChild = (tag = 'div') => {
        const childAttrs = new Map();
        const childListeners = new Map();
        const childClasses = new Set();
        return {
            tagName: tag.toUpperCase(),
            hidden: false,
            textContent: '',
            href: '',
            download: '',
            src: '',
            dataset: {},
            classList: {
                add: (...names) => names.forEach((n) => childClasses.add(n)),
                remove: (...names) => names.forEach((n) => childClasses.delete(n)),
                toggle: (n, f) => (f ? childClasses.add(n) : childClasses.delete(n)),
                contains: (n) => childClasses.has(n),
            },
            setAttribute(k, v) {
                childAttrs.set(k, String(v));
                if (k === 'src') this.src = String(v);
                if (k === 'href') this.href = String(v);
            },
            getAttribute: (k) => childAttrs.get(k) ?? null,
            removeAttribute(k) {
                childAttrs.delete(k);
                if (k === 'src') this.src = '';
            },
            addEventListener(type, fn) {
                if (!childListeners.has(type)) childListeners.set(type, []);
                childListeners.get(type).push(fn);
            },
            dispatchEvent(ev) {
                (childListeners.get(ev.type) || []).forEach((fn) => fn(ev));
            },
            click() {
                this.dispatchEvent({ type: 'click', preventDefault() {} });
            },
            focus() { doc.activeElement = this; },
        };
    };

    const titleEl = createChild('h3');
    const statusEl = createChild('p');
    const frameEl = createChild('iframe');
    let printed = 0;
    frameEl.contentWindow = {
        focus() {},
        print() { printed += 1; },
    };
    const imgEl = createChild('img');
    const printBtn = createChild('button');
    const downloadBtn = createChild('button');
    const closeBtn = createChild('button');

    const modal = {
        tagName: 'DIALOG',
        open: false,
        modalShown: false,
        get printed() { return printed; },
        titleEl,
        statusEl,
        frameEl,
        imgEl,
        printBtn,
        downloadBtn,
        closeBtn,
        setAttribute: (k, v) => attrs.set(k, String(v)),
        getAttribute: (k) => attrs.get(k) ?? null,
        showModal() { this.open = true; this.modalShown = true; },
        close() {
            this.open = false;
            (listeners.get('close') || []).forEach((fn) => fn({ type: 'close', target: modal }));
        },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, []);
            listeners.get(type).push(fn);
        },
        querySelector(sel) {
            if (sel === '[data-pdf-modal-title]') return titleEl;
            if (sel === '[data-pdf-modal-status]') return statusEl;
            if (sel === '[data-pdf-modal-frame]') return frameEl;
            if (sel === '[data-pdf-modal-image]') return imgEl;
            if (sel === '[data-pdf-modal-print]') return printBtn;
            if (sel === '[data-pdf-modal-download]') return downloadBtn;
            if (sel === '[data-ui-modal-close]') return closeBtn;
            return null;
        },
    };
    return modal;
}

function createDocEnv({ withShell = false, fetchImpl } = {}) {
    const revokedUrls = [];
    const createdUrls = [];
    const childFrames = [];
    const toastErrors = [];
    const downloads = [];
    const windowOpens = [];

    const doc = {
        activeElement: null,
        listeners: new Map(),
        body: { appendChild() {} },
        createElement(tag) {
            const el = {
                tagName: tag.toUpperCase(),
                href: '',
                download: '',
                hidden: false,
                removed: false,
                click() { downloads.push({ href: this.href, download: this.download }); },
                remove() { this.removed = true; },
            };
            return el;
        },
        addEventListener(type, fn) {
            if (!this.listeners.has(type)) this.listeners.set(type, []);
            this.listeners.get(type).push(fn);
        },
        querySelector(sel) {
            return sel === '[data-pdf-viewer-modal]' ? modal : null;
        },
    };

    const modal = createModalFixture(doc);
    let urlSeq = 0;

    const win = {
        Map,
        Object,
        Blob,
        location: { origin: ORIGIN, href: `${ORIGIN}/finance/vouchers/abc` },
        document: doc,
        crypto: globalThis.crypto,
        open: (...args) => { windowOpens.push(args); return null; },
        URL: {
            createObjectURL: (blob) => {
                const u = `blob:${ORIGIN}/${++urlSeq}`;
                createdUrls.push({ u, blob });
                return u;
            },
            revokeObjectURL: (u) => { revokedUrls.push(u); },
        },
        setTimeout: (fn) => { fn(); return 1; },
        clearTimeout() {},
        fetch: fetchImpl,
        AdasiToast: {
            error: (msg) => toastErrors.push(msg),
            success() {},
        },
        AdasiI18n: { t: (k) => k },
        AdasiModal: {
            show: (el) => el.showModal(),
            hide: (el) => el.close(),
        },
        Element: class {},
        ...(withShell ? {
            AdasiWorkspaceShell: {
                openChildFrame: (_w, url, label) => {
                    childFrames.push({ url, label });
                    return true;
                },
            },
        } : {}),
    };
    win.top = win;
    win.parent = win;

    return { win, doc, modal, revokedUrls, createdUrls, childFrames, toastErrors, downloads, windowOpens };
}

test('resolveDocumentPreviewUrl adds inline=1 cleanly for same-origin document and print endpoints', () => {
    assert.equal(
        resolveDocumentPreviewUrl('/finance/invoices/abc/receipt/print', ORIGIN),
        `${ORIGIN}/finance/invoices/abc/receipt/print?inline=1`,
    );
    assert.equal(
        resolveDocumentPreviewUrl('/attachments/xyz?foo=1', ORIGIN),
        `${ORIGIN}/attachments/xyz?foo=1&inline=1`,
    );
    assert.equal(
        resolveDocumentPreviewUrl('javascript:alert(1)', ORIGIN),
        null,
    );
    assert.equal(
        resolveDocumentPreviewUrl('https://evil.example/a.pdf', ORIGIN),
        null,
    );
});

test('openDocumentPreview opens WorkspaceShell child preview tab for PDF when shell is active without window.open', async () => {
    const env = createDocEnv({
        withShell: true,
        fetchImpl: async () => ({
            ok: true,
            status: 200,
            headers: new Map([
                ['content-type', 'application/pdf'],
                ['content-disposition', 'inline; filename="Receipt_001.pdf"'],
            ]),
            arrayBuffer: async () => new Uint8Array([37, 80, 68, 70]).buffer,
        }),
    });

    const ok = await openDocumentPreview({
        url: '/finance/invoices/abc/receipt/print',
        title: 'Receipt 001',
        filename: 'Receipt_001.pdf',
    }, env.win);

    assert.equal(ok, true);
    assert.equal(env.windowOpens.length, 0, 'must NEVER call window.open');
    assert.equal(env.childFrames.length, 1);
    assert.match(env.childFrames[0].url, /\/print\/preview\/[a-z0-9]+/);
});

test('openDocumentPreview opens in-page modal viewer outside WorkspaceShell with print and download controls', async () => {
    const env = createDocEnv({
        withShell: false,
        fetchImpl: async () => ({
            ok: true,
            status: 200,
            headers: new Map([
                ['content-type', 'application/pdf'],
                ['content-disposition', 'inline; filename="PO_001.pdf"'],
            ]),
            arrayBuffer: async () => new Uint8Array([37, 80, 68, 70]).buffer,
        }),
    });

    const ok = await openDocumentPreview({
        url: '/shared/pdf/purchase-order/po123',
        title: 'PO 001',
    }, env.win);

    assert.equal(ok, true);
    assert.equal(env.windowOpens.length, 0, 'must NEVER call window.open outside WorkspaceShell');
    assert.equal(env.modal.modalShown, true);
    assert.equal(env.modal.titleEl.textContent, 'PO 001');
    const previewBlobUrl = env.modal.frameEl.src;
    assert.match(previewBlobUrl, /^blob:/);

    env.modal.printBtn.click();
    assert.equal(env.modal.printed, 1);

    env.modal.downloadBtn.click();
    assert.equal(env.downloads.length, 1);
    assert.equal(env.downloads[0].download, 'PO_001.pdf');

    env.modal.close();
    assert.equal(env.revokedUrls.includes(previewBlobUrl), true, 'preview blob object URL must be revoked on modal close');
});

test('openDocumentPreview rejects HTML responses and falls back to silent download for Office binaries', async () => {
    const htmlEnv = createDocEnv({
        withShell: false,
        fetchImpl: async () => ({
            ok: true,
            status: 200,
            redirected: true,
            url: `${ORIGIN}/login`,
            headers: new Map([['content-type', 'text/html; charset=UTF-8']]),
            arrayBuffer: async () => new Uint8Array([60, 104, 116, 109, 108]).buffer,
        }),
    });

    const htmlOk = await openDocumentPreview({ url: '/shared/pdf/purchase-order/po123' }, htmlEnv.win);
    assert.equal(htmlOk, false);
    assert.equal(htmlEnv.modal.modalShown, false);
    assert.equal(htmlEnv.downloads.length, 0);
    assert.equal(htmlEnv.toastErrors.length, 1);

    const xlsxEnv = createDocEnv({
        withShell: false,
        fetchImpl: async () => ({
            ok: true,
            status: 200,
            headers: new Map([
                ['content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
                ['content-disposition', 'attachment; filename="rincian.xlsx"'],
            ]),
            arrayBuffer: async () => new Uint8Array([80, 75, 3, 4]).buffer,
        }),
    });

    const xlsxOk = await openDocumentPreview({ url: '/ga-claim-documents/doc1' }, xlsxEnv.win);
    assert.equal(xlsxOk, true);
    assert.equal(xlsxEnv.modal.modalShown, false);
    assert.equal(xlsxEnv.downloads.length, 1);
    assert.equal(xlsxEnv.downloads[0].download, 'rincian.xlsx');
    assert.equal(xlsxEnv.windowOpens.length, 0);
});

test('openBlobPreview opens local staged Blob without window.open and pdf-viewer.js contains zero unsafe sinks', async () => {
    const env = createDocEnv({ withShell: false });
    const fakeFile = new Blob(['%PDF-1.4'], { type: 'application/pdf' });
    const ok = await openBlobPreview({ blob: fakeFile, title: 'staged.pdf', filename: 'staged.pdf' }, env.win);

    assert.equal(ok, true);
    assert.equal(env.windowOpens.length, 0);
    assert.equal(env.modal.modalShown, true);
    assert.match(env.modal.frameEl.src, /^blob:/);

    const source = readFileSync(new URL('../../resources/js/pdf-viewer.js', import.meta.url), 'utf8')
        .replace(/\/\*[\s\S]*?\*\//g, '')
        .replace(/^\s*\/\/.*$/gm, '');
    assert.doesNotMatch(source, /innerHTML|outerHTML|insertAdjacentHTML|document\.write|\beval\(/);
});

test('bootPdfViewer intercepts [data-pdf-preview] link clicks in-app without window.open', async () => {
    let resolveFetch;
    const fetchPromise = new Promise((r) => { resolveFetch = r; });
    const env = createDocEnv({
        withShell: false,
        fetchImpl: async () => fetchPromise,
    });
    env.doc.readyState = 'complete';
    bootPdfViewer(env.win);

    const previewAnchor = {
        tagName: 'A',
        href: `${ORIGIN}/shared/pdf/purchase-order/po99`,
        textContent: 'Print PO PDF',
        dataset: { title: 'Purchase Order PO-099' },
        hasAttribute: () => false,
        getAttribute: (name) => (name === 'href' ? '/shared/pdf/purchase-order/po99' : null),
    };
    let prevented = false;
    const listeners = env.doc.listeners.get('click') || [];
    assert.equal(listeners.length >= 1, true);

    listeners[0]({
        button: 0,
        metaKey: false,
        ctrlKey: false,
        shiftKey: false,
        altKey: false,
        defaultPrevented: false,
        target: { closest: (sel) => (String(sel).includes('data-pdf-preview') ? previewAnchor : null) },
        preventDefault() { prevented = true; },
    });

    assert.equal(prevented, true);
    resolveFetch({
        ok: true,
        status: 200,
        headers: new Map([
            ['content-type', 'application/pdf'],
            ['content-disposition', 'inline; filename="PO-099.pdf"'],
        ]),
        arrayBuffer: async () => new Uint8Array([37, 80, 68, 70]).buffer,
    });
    await new Promise((r) => setTimeout(r, 0));

    assert.equal(env.modal.modalShown, true);
    assert.equal(env.modal.titleEl.textContent, 'Print PO PDF');
    assert.equal(env.windowOpens.length, 0);
});

test('executeRowGridAction routes portal PDF/document links to AdasiPdfViewer and download actions to AdasiLoader', () => {
    const previewCalls = [];
    const downloadCalls = [];
    const navigateCalls = [];
    const mockWin = {
        location: { origin: ORIGIN },
        AdasiPdfViewer: {
            openDocumentPreview: (opts) => { previewCalls.push(opts); return Promise.resolve(true); },
        },
        AdasiLoader: {
            download: (target) => downloadCalls.push(target.href),
        },
        AdasiNavigateUrl: (url) => navigateCalls.push(url),
    };

    const docPreviewOk = executeRowGridAction({
        action: { key: 'print_pdf', label: 'Print PO', url: '/shared/pdf/purchase-order/h1', method: 'GET', icon: 'printer' },
        rowData: { row_label: 'PO-2026-001' },
        win: mockWin,
        doc: {},
    });
    assert.equal(docPreviewOk, true);
    assert.equal(previewCalls.length, 1);
    assert.equal(previewCalls[0].url, '/shared/pdf/purchase-order/h1');
    assert.equal(downloadCalls.length, 0);

    const attachmentOk = executeRowGridAction({
        action: { key: 'view_attachment', label: 'Attachment', url: '/attachments/att-1', method: 'GET' },
        rowData: { row_label: 'PO-2026-001' },
        win: mockWin,
        doc: {},
    });
    assert.equal(attachmentOk, true);
    assert.equal(previewCalls.length, 2);
    assert.equal(previewCalls[1].url, '/attachments/att-1');

    const downloadOk = executeRowGridAction({
        action: { key: 'download', label: 'Download', url: '/finance/vouchers/v1/print?download=1', method: 'GET', icon: 'download' },
        rowData: { row_label: 'VCH-01' },
        win: mockWin,
        doc: {},
    });
    assert.equal(downloadOk, true);
    assert.deepEqual(downloadCalls, ['/finance/vouchers/v1/print?download=1']);
    assert.equal(navigateCalls.length, 0);

    let assignedUrl = null;
    const crossOriginOk = executeRowGridAction({
        action: { key: 'open', label: 'External', url: 'https://evil.example/phish', method: 'GET' },
        rowData: { row_label: 'PO-2026-001' },
        win: { ...mockWin, location: { origin: ORIGIN, assign: (u) => { assignedUrl = u; } } },
        doc: {},
    });
    assert.equal(crossOriginOk, false, 'cross-origin GET action must be rejected instead of open redirect');
    assert.equal(assignedUrl, null);
});

test('openBlobPreview never defaults empty MIME blobs to application/pdf and putPrintJob enforces allowlist', async () => {
    const binEnv = createDocEnv({ withShell: false });
    const officeBlob = new Blob([new Uint8Array([0x50, 0x4B, 0x03, 0x04])], { type: '' });
    const officeOk = await openBlobPreview({ blob: officeBlob, title: 'export.xlsx', filename: 'export.xlsx', mimeType: '' }, binEnv.win);
    assert.equal(officeOk, true);
    assert.equal(binEnv.modal.modalShown, false, 'unknown/empty MIME non-PDF bytes must fall back to silent download, never iframe');
    assert.equal(binEnv.downloads.length, 1);

    const pdfEnv = createDocEnv({ withShell: false });
    const magicPdfBlob = new Blob([new Uint8Array([0x25, 0x50, 0x44, 0x46, 0x2D, 0x31, 0x2E, 0x34])], { type: '' });
    const pdfOk = await openBlobPreview({ blob: magicPdfBlob, title: 'scanned.pdf', filename: 'scanned.pdf', mimeType: '' }, pdfEnv.win);
    assert.equal(pdfOk, true);
    assert.equal(pdfEnv.modal.modalShown, true, 'valid %PDF- magic bytes with empty MIME open in PDF preview');

    assert.equal(putPrintJob(pdfEnv.win, new Uint8Array([1, 2]), { mimeType: 'text/html' }), null);
    assert.equal(putPrintJob(pdfEnv.win, new Uint8Array([1, 2]), { mimeType: 'image/svg+xml' }), null);
    assert.notEqual(putPrintJob(pdfEnv.win, new Uint8Array([0x25, 0x50, 0x44, 0x46, 0x2D]), { mimeType: 'application/pdf' }), null);
});

test('classifyPortalDocumentAction matches pathname only and covers supplier registration documents', () => {
    assert.equal(classifyPortalDocumentAction('/dashboard?next=/attachments/123', { origin: ORIGIN }), null);
    assert.equal(classifyPortalDocumentAction('/supplier-registrations/att1/documents/doc1', { origin: ORIGIN }), 'preview');
    assert.equal(classifyPortalDocumentAction('/supplier-registrations/att1/documents/doc1?download=1', { origin: ORIGIN }), 'download');
    assert.equal(classifyPortalDocumentAction('https://evil.example/attachments/1', { origin: ORIGIN }), null);
});
