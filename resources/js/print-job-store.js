/**
 * In-memory hand-off of generated print PDFs between the grid frame that builds them and the
 * workspace preview tab that shows them. Lives on the top same-origin window, so it survives the
 * grid frame being hibernated and disappears on a full reload (the preview tab then reports expiry).
 * Every stored object is created in the top window's realm so it never depends on a closed frame.
 */

const REGISTRY_KEY = 'AdasiPrintJobs';
const MAX_JOBS = 8;
const JOB_ID_RE = /^[a-z0-9]{16,64}$/;
const ALLOWED_PRINT_JOB_MIME_RE = /^(?:application\/pdf|image\/(?:png|jpeg|jpg|gif|webp))$/i;

export function resolveTopWindow(win) {
    try {
        const top = win?.top;
        if (top && top.document && top.location?.origin === win.location?.origin) return top;
    } catch {
        // Cross-origin parent: keep the job on this window.
    }
    return win;
}

function registry(host) {
    if (!host) return null;
    let jobs = host[REGISTRY_KEY];
    if (!(jobs instanceof host.Map)) {
        jobs = new host.Map();
        try {
            Object.defineProperty(host, REGISTRY_KEY, { value: jobs, configurable: true });
        } catch {
            return null;
        }
    }
    return jobs;
}

export function createJobId(win) {
    const bytes = new Uint8Array(16);
    win.crypto.getRandomValues(bytes);
    return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

/** Stores document bytes and returns the job id, or null when no registry is available. */
export function putPrintJob(win, bytes, { title = '', filename = 'document.pdf', mimeType = 'application/pdf' } = {}) {
    const host = resolveTopWindow(win);
    const jobs = registry(host);
    if (!jobs || typeof host.Blob !== 'function') return null;
    const safeMime = String(mimeType || 'application/pdf').split(';', 2)[0].trim().toLowerCase();
    if (!ALLOWED_PRINT_JOB_MIME_RE.test(safeMime)) return null;
    const id = createJobId(win);
    const entry = new host.Object();
    entry.blob = new host.Blob([bytes], { type: safeMime });
    entry.mimeType = safeMime;
    entry.title = String(title);
    entry.filename = String(filename);
    jobs.set(id, entry);
    while (jobs.size > MAX_JOBS) {
        jobs.delete(jobs.keys().next().value);
    }
    return id;
}

export function getPrintJob(win, id) {
    if (!JOB_ID_RE.test(String(id || ''))) return null;
    for (const candidate of [win, win?.opener]) {
        if (!candidate) continue;
        try {
            const host = resolveTopWindow(candidate);
            const jobs = host?.[REGISTRY_KEY];
            const entry = jobs && typeof jobs.get === 'function' ? jobs.get(id) : null;
            if (entry?.blob) return entry;
        } catch {
            // Opener navigated away or is cross-origin.
        }
    }
    return null;
}
