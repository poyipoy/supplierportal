/**
 * Reads the text of an invoice PDF with pdf.js, in the browser only: nothing is rendered, sent or logged.
 * pdf.js is loaded on the first read. The file is untrusted, so pages, items and time are bounded.
 */

const MAX_PAGES = 3;
const MAX_ITEMS_PER_PAGE = 3000;
const TIME_LIMIT_MS = 10000;
// The upload limit of the local invoice form.
const MAX_BYTES = 5 * 1024 * 1024;

// Text extraction only: no scripting, XFA, fonts, images, WebAssembly, rendering or extra requests.
const DOCUMENT_OPTIONS = {
    verbosity: 0,
    enableXfa: false,
    disableFontFace: true,
    useSystemFonts: false,
    useWasm: false,
    useWorkerFetch: false,
    isOffscreenCanvasSupported: false,
    isImageDecoderSupported: false,
    maxImageSize: 0,
    disableWorkerRendering: true,
};

export class PdfReadError extends Error {
    /** @param {'too-large'|'unreadable'|'no-text'|'timeout'|'aborted'} code */
    constructor(code, cause) {
        super(code, { cause });
        this.code = code;
    }
}

async function loadBrowserEngine() {
    const [pdfjs, { default: PdfWorker }] = await Promise.all([
        import('pdfjs-dist/legacy/build/pdf.mjs'),
        // Bundled by Vite as a .js file on our own origin: not every host serves .mjs as a script.
        import('pdfjs-dist/legacy/build/pdf.worker.min.mjs?worker'),
    ]);

    return { pdfjs, createWorker: () => new PdfWorker() };
}

/** Text items chunk by chunk, so a small hostile file cannot fill the memory before the limit applies. */
async function pageItems(page, stopped) {
    const reader = page.streamTextContent().getReader();
    const items = [];
    while (items.length < MAX_ITEMS_PER_PAGE && !stopped()) {
        const { value, done } = await reader.read();
        if (done) return items;
        items.push(...value.items.slice(0, MAX_ITEMS_PER_PAGE - items.length));
    }
    // Not awaited: a busy worker may never confirm. pdf.js requires an Error as the reason.
    reader.cancel(new Error('Enough text was read')).catch(() => {});

    return items;
}

async function extract(document, stopped) {
    const pages = [];
    const pagesRead = Math.min(document.numPages, MAX_PAGES);
    for (let number = 1; number <= pagesRead && !stopped(); number += 1) {
        const page = await document.getPage(number);
        const [a, b, c, d, e, f] = page.getViewport({ scale: 1 }).transform;
        const items = await pageItems(page, stopped);
        // Viewport coordinates: y grows downward and a rotated page reads upright.
        pages.push(items.filter((item) => item.str?.trim()).map((item) => {
            const [, , , , x, y] = item.transform;
            return { str: item.str, x: a * x + c * y + e, y: b * x + d * y + f, width: item.width, height: item.height };
        }));
    }
    if (!pages.some((items) => items.length > 0)) throw new PdfReadError('no-text');

    return { pages, pagesRead, totalPages: document.numPages };
}

export async function readPdfText(file, {
    loadEngine = loadBrowserEngine,
    timeLimitMs = TIME_LIMIT_MS,
    maxBytes = MAX_BYTES,
    signal,
} = {}) {
    if (file.size > maxBytes) throw new PdfReadError('too-large');
    if (signal?.aborted) throw new PdfReadError('aborted');

    const held = {};
    let stopped = false;
    let stop;
    const stopping = new Promise((resolve, reject) => {
        stop = (code) => {
            stopped = true;
            reject(new PdfReadError(code));
        };
    });
    const timer = setTimeout(() => stop('timeout'), timeLimitMs);
    const abort = () => stop('aborted');
    signal?.addEventListener('abort', abort, { once: true });

    const work = (async () => {
        const { pdfjs, createWorker } = await loadEngine();
        const data = new Uint8Array(await file.arrayBuffer());
        if (stopped) return null;

        held.port = createWorker();
        // A worker that cannot start (blocked, wrong type) would otherwise wait out the limit.
        held.port?.addEventListener('error', () => stop('unreadable'));
        held.worker = held.port ? pdfjs.PDFWorker.create({ port: held.port, verbosity: 0 }) : undefined;
        held.task = pdfjs.getDocument({ ...DOCUMENT_OPTIONS, data, worker: held.worker });

        return extract(await held.task.promise, () => stopped);
    })();

    try {
        return await Promise.race([work, stopping]);
    } catch (error) {
        throw error instanceof PdfReadError ? error : new PdfReadError('unreadable', error);
    } finally {
        clearTimeout(timer);
        signal?.removeEventListener('abort', abort);
        work.catch(() => {});
        held.task?.destroy().catch(() => {});
        held.worker?.destroy();
        // Ends the thread even when a hostile file keeps it too busy to answer the destroy above.
        held.port?.terminate();
    }
}

/** One read per upload slot: a newer file or a removal cancels the older one, which then resolves null. */
export function createLatestRead(options = {}) {
    let controller = null;

    const cancel = () => {
        controller?.abort();
        controller = null;
    };

    return {
        cancel,
        async read(file) {
            cancel();
            const own = new AbortController();
            controller = own;
            try {
                const result = await readPdfText(file, { ...options, signal: own.signal });
                return controller === own ? result : null;
            } catch (error) {
                if (controller !== own) return null;
                throw error;
            }
        },
    };
}
