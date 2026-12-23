/**
 * Workspace print preview tab: embeds the document handed over through print-job-store.js
 * with Print & Download toolbar controls. Shows an expiry notice after a full reload.
 */
import { getPrintJob } from './print-job-store';
import { triggerBlobDownload } from './pdf-viewer';

const SAFE_IMAGE_MIME_RE = /^image\/(?:png|jpeg|jpg|gif|webp)$/i;
const ALLOWED_MIME_RE = /^(?:application\/pdf|image\/(?:png|jpeg|jpg|gif|webp))$/i;

export function bootPrintPreview(root = document, win = window) {
    const host = root.querySelector?.('[data-print-preview]');
    if (!host || host.dataset.printPreviewBooted === 'true') return;
    host.dataset.printPreviewBooted = 'true';

    const statusEl = host.querySelector('[data-print-preview-status]');
    const expiredEl = host.querySelector('[data-print-preview-expired]');
    const frameEl = host.querySelector('[data-print-preview-frame]');
    const imgWrapEl = host.querySelector('[data-print-preview-image-wrap]');
    const imgEl = host.querySelector('[data-print-preview-image]');
    const printBtn = host.querySelector('[data-print-preview-print]');
    const downloadBtn = host.querySelector('[data-print-preview-download]');
    const entry = getPrintJob(win, host.dataset.printJob);

    const safeMime = String(entry?.mimeType || entry?.blob?.type || '').split(';', 2)[0].trim().toLowerCase();
    if (!entry || (!frameEl && !imgEl) || typeof win.URL?.createObjectURL !== 'function' || !ALLOWED_MIME_RE.test(safeMime)) {
        if (statusEl) statusEl.hidden = true;
        if (expiredEl) expiredEl.hidden = false;
        if (printBtn) printBtn.disabled = true;
        if (downloadBtn) downloadBtn.disabled = true;
        return;
    }

    const objectUrl = win.URL.createObjectURL(entry.blob);
    const isImage = SAFE_IMAGE_MIME_RE.test(safeMime);

    if (isImage && imgEl) {
        if (frameEl) frameEl.hidden = true;
        if (imgWrapEl) imgWrapEl.hidden = false;
        imgEl.setAttribute('src', objectUrl);
        imgEl.hidden = false;
    } else if (frameEl) {
        if (imgWrapEl) imgWrapEl.hidden = true;
        if (imgEl) imgEl.hidden = true;
        frameEl.src = objectUrl;
        frameEl.hidden = false;
    }

    if (statusEl) statusEl.hidden = true;

    printBtn?.addEventListener('click', () => {
        if (!isImage && frameEl) {
            try {
                frameEl.contentWindow?.focus?.();
                if (typeof frameEl.contentWindow?.print === 'function') {
                    frameEl.contentWindow.print();
                    return;
                }
            } catch {
                // Fallback below if browser restricts print on frame.
            }
        }
        win.print?.();
    });

    downloadBtn?.addEventListener('click', () => {
        triggerBlobDownload(entry.blob, entry.filename || 'document.pdf', win);
    });

    win.addEventListener('pagehide', () => win.URL.revokeObjectURL(objectUrl), { once: true });
}
