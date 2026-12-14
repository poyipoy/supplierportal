/**
 * Workspace print preview tab: embeds the PDF handed over through print-job-store.js in the
 * browser's own PDF viewer (Print, Download, zoom). Shows an expiry notice after a full reload.
 */
import { getPrintJob } from './print-job-store';

export function bootPrintPreview(root = document, win = window) {
    const host = root.querySelector?.('[data-print-preview]');
    if (!host || host.dataset.printPreviewBooted === 'true') return;
    host.dataset.printPreviewBooted = 'true';

    const statusEl = host.querySelector('[data-print-preview-status]');
    const expiredEl = host.querySelector('[data-print-preview-expired]');
    const frameEl = host.querySelector('[data-print-preview-frame]');
    const entry = getPrintJob(win, host.dataset.printJob);

    if (!entry || !frameEl || typeof win.URL?.createObjectURL !== 'function') {
        if (statusEl) statusEl.hidden = true;
        if (expiredEl) expiredEl.hidden = false;
        return;
    }

    const objectUrl = win.URL.createObjectURL(entry.blob);
    frameEl.src = objectUrl;
    frameEl.hidden = false;
    if (statusEl) statusEl.hidden = true;
    win.addEventListener('pagehide', () => win.URL.revokeObjectURL(objectUrl), { once: true });
}
