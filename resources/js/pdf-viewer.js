/**
 * Unified same-tab PDF and safe-document preview / download controller.
 *
 * - Inside WorkspaceShell: opens PDF/image bytes in an internal workspace child tab (`print-preview.show`).
 * - Outside WorkspaceShell: opens `<dialog data-pdf-viewer-modal>` on top of the current page.
 * - Non-previewable files (xlsx, docx, zip, etc.): triggers a direct silent Blob download.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, `eval`, or `window.open(..., '_blank')`.
 */
import {
    extractSafeContentDispositionFilename,
    handleBinaryFetchAuthOrHtml,
    readResponseHeader,
    sanitizeDownloadFilename,
    supportsInlinePreviewPath,
} from './document-url-classifier.js';
import { isSameOriginHttpUrl } from './origin-validator.js';
import { toInternalPortalUrl } from './portal-link-resolver.js';
import { putPrintJob, resolveTopWindow } from './print-job-store.js';

const SAFE_IMAGE_MIME_RE = /^image\/(?:png|jpeg|jpg|gif|webp)$/i;
const PRINT_PREVIEW_PLACEHOLDER = 'printjobplaceholder';

const boundModals = new WeakSet();
const modalStateMap = new WeakMap();

export const extractFilename = extractSafeContentDispositionFilename;

function resolveOrigin(win) {
    return win?.location?.origin || (typeof window !== 'undefined' ? window.location?.origin : '') || 'http://localhost';
}

function resolveWorkspaceShell(win) {
    if (!win) return null;
    if (win.AdasiWorkspaceShell) return win.AdasiWorkspaceShell;
    try {
        if (win.parent && win.parent !== win && win.parent.location?.origin === win.location?.origin) {
            return win.parent.AdasiWorkspaceShell || null;
        }
    } catch {
        // Cross-origin parent cannot be inspected.
    }
    return null;
}

export function resolveDocumentPreviewUrl(rawUrl, originOrWin = null) {
    if (typeof rawUrl !== 'string' || !rawUrl.trim()) return null;
    const win = typeof originOrWin === 'object' && originOrWin ? originOrWin : null;
    const origin = typeof originOrWin === 'string' ? originOrWin : resolveOrigin(win);
    const internalRaw = win ? toInternalPortalUrl(rawUrl, win) : rawUrl;
    if (!isSameOriginHttpUrl(internalRaw, origin)) return null;

    let parsed;
    try {
        parsed = new URL(internalRaw, origin);
    } catch {
        return null;
    }

    if (supportsInlinePreviewPath(parsed.href, origin) && !parsed.searchParams.has('inline') && !parsed.searchParams.has('download')) {
        parsed.searchParams.set('inline', '1');
    }

    return parsed.toString();
}

function detectMimeAndRenderMode(contentType, firstBytes) {
    const mime = String(contentType || '').split(';', 2)[0].trim().toLowerCase();
    if (/\btext\/html\b/i.test(mime)) {
        return { mode: 'html', mime: 'text/html' };
    }
    const hasPdfMagic = firstBytes && firstBytes.length >= 5
        && firstBytes[0] === 0x25 && firstBytes[1] === 0x50 && firstBytes[2] === 0x44
        && firstBytes[3] === 0x46 && firstBytes[4] === 0x2D;
    if (mime === 'application/pdf' || hasPdfMagic) {
        return { mode: 'pdf', mime: 'application/pdf' };
    }
    if (SAFE_IMAGE_MIME_RE.test(mime)) {
        return { mode: 'image', mime };
    }
    return { mode: 'download', mime: mime || 'application/octet-stream' };
}

export function triggerBlobDownload(blob, filename = 'document.pdf', win = globalThis.window) {
    const doc = win?.document;
    const URLObj = win?.URL || globalThis.URL;
    if (!doc || typeof URLObj?.createObjectURL !== 'function') return false;

    const blobUrl = URLObj.createObjectURL(blob);
    const link = doc.createElement('a');
    link.href = blobUrl;
    link.download = sanitizeDownloadFilename(filename, 'document.pdf');
    link.hidden = true;
    doc.body?.appendChild?.(link);
    link.click();
    link.remove?.();
    const delay = typeof win.setTimeout === 'function' ? win.setTimeout.bind(win) : setTimeout;
    delay(() => URLObj.revokeObjectURL(blobUrl), 60_000);
    return true;
}

function buildPreviewTabUrl(jobId, title, win) {
    const template = win?.document?.querySelector?.('meta[name="adasi-print-preview-url"]')?.getAttribute?.('content')
        || win?.AdasiWorkspaceShellConfig?.printPreviewUrl
        || '';
    let path;
    if (template && template.includes(PRINT_PREVIEW_PLACEHOLDER)) {
        path = template.replace(PRINT_PREVIEW_PLACEHOLDER, jobId);
    } else {
        const prefix = String(win?.AdasiPortal?.httpPrefix || '').replace(/\/+$/, '');
        path = `${prefix}/print/preview/${jobId}`;
    }
    const target = new URL(path, resolveOrigin(win));
    if (title) {
        target.searchParams.set('title', title);
    }
    return target.toString();
}

function resolveModalHostWindow(win) {
    const top = resolveTopWindow(win);
    if (top?.document?.querySelector?.('[data-pdf-viewer-modal]')) {
        return top;
    }
    if (win?.document?.querySelector?.('[data-pdf-viewer-modal]')) {
        return win;
    }
    return null;
}

function cleanupModalBlob(modal, hostWin) {
    const state = modalStateMap.get(modal);
    if (!state) return;
    if (state.objectUrl) {
        try {
            (hostWin?.URL || globalThis.URL)?.revokeObjectURL?.(state.objectUrl);
        } catch {
            // Ignore cleanup error during teardown.
        }
        state.objectUrl = '';
    }
    state.blob = null;
    state.filename = 'document.pdf';
    state.mode = '';
    const frameEl = modal.querySelector?.('[data-pdf-modal-frame]');
    const imgWrapEl = modal.querySelector?.('[data-pdf-modal-image-wrap]');
    const imgEl = modal.querySelector?.('[data-pdf-modal-image]');
    if (frameEl) {
        frameEl.removeAttribute?.('src');
        frameEl.hidden = true;
    }
    if (imgWrapEl) {
        imgWrapEl.hidden = true;
    }
    if (imgEl) {
        imgEl.removeAttribute?.('src');
        imgEl.hidden = true;
    }
    hostWin?.document?.documentElement?.removeAttribute?.('data-pdf-printing-image');
}

function ensureModalBindings(modal, hostWin) {
    if (boundModals.has(modal)) return;
    boundModals.add(modal);

    const printBtn = modal.querySelector?.('[data-pdf-modal-print]');
    const downloadBtn = modal.querySelector?.('[data-pdf-modal-download]');
    const closeBtn = modal.querySelector?.('[data-ui-modal-close]');

    printBtn?.addEventListener?.('click', () => {
        const state = modalStateMap.get(modal);
        if (!state?.blob) return;
        if (state.mode === 'pdf') {
            const frameEl = modal.querySelector?.('[data-pdf-modal-frame]');
            try {
                frameEl?.contentWindow?.focus?.();
                if (typeof frameEl?.contentWindow?.print === 'function') {
                    frameEl.contentWindow.print();
                    return;
                }
            } catch {
                // Fallback below if browser restricts print on frame.
            }
        }
        if (state.mode === 'image' && typeof hostWin?.print === 'function') {
            const docEl = hostWin.document?.documentElement;
            const clearPrintAttr = () => docEl?.removeAttribute?.('data-pdf-printing-image');
            docEl?.setAttribute?.('data-pdf-printing-image', 'true');
            hostWin.addEventListener?.('afterprint', clearPrintAttr, { once: true });
            try {
                hostWin.print();
            } finally {
                hostWin.setTimeout?.(clearPrintAttr, 1500);
            }
            return;
        }
        if (typeof hostWin?.print === 'function') {
            hostWin.print();
        }
    });

    downloadBtn?.addEventListener?.('click', () => {
        const state = modalStateMap.get(modal);
        if (!state?.blob) return;
        triggerBlobDownload(state.blob, state.filename || 'document.pdf', hostWin);
    });

    closeBtn?.addEventListener?.('click', () => {
        if (typeof hostWin?.AdasiModal?.hide === 'function') {
            hostWin.AdasiModal.hide(modal);
        } else if (typeof modal.close === 'function') {
            modal.close();
        }
    });

    modal.addEventListener?.('close', () => cleanupModalBlob(modal, hostWin));
}

function openInPageModalPreview({ blob, title = '', filename = 'document.pdf', mode = 'pdf' }, win) {
    const hostWin = resolveModalHostWindow(win);
    const modal = hostWin?.document?.querySelector?.('[data-pdf-viewer-modal]');
    const URLObj = hostWin?.URL || win?.URL || globalThis.URL;
    if (!modal || typeof URLObj?.createObjectURL !== 'function') {
        return triggerBlobDownload(blob, filename, win);
    }

    ensureModalBindings(modal, hostWin);
    cleanupModalBlob(modal, hostWin);

    const objectUrl = URLObj.createObjectURL(blob);
    modalStateMap.set(modal, {
        blob,
        filename: sanitizeDownloadFilename(filename, 'document.pdf'),
        objectUrl,
        mode,
    });

    const titleEl = modal.querySelector?.('[data-pdf-modal-title]');
    const statusEl = modal.querySelector?.('[data-pdf-modal-status]');
    const frameEl = modal.querySelector?.('[data-pdf-modal-frame]');
    const imgWrapEl = modal.querySelector?.('[data-pdf-modal-image-wrap]');
    const imgEl = modal.querySelector?.('[data-pdf-modal-image]');

    const displayTitle = title || sanitizeDownloadFilename(filename, 'PDF');
    if (titleEl) titleEl.textContent = displayTitle;
    if (statusEl) statusEl.hidden = true;

    if (mode === 'image' && imgEl) {
        if (frameEl) frameEl.hidden = true;
        if (imgWrapEl) imgWrapEl.hidden = false;
        imgEl.setAttribute('src', objectUrl);
        imgEl.setAttribute('alt', displayTitle);
        imgEl.hidden = false;
    } else if (frameEl) {
        if (imgWrapEl) imgWrapEl.hidden = true;
        if (imgEl) imgEl.hidden = true;
        frameEl.setAttribute('src', objectUrl);
        frameEl.setAttribute('title', displayTitle);
        frameEl.hidden = false;
    }

    if (typeof hostWin.AdasiModal?.show === 'function') {
        hostWin.AdasiModal.show(modal);
    } else if (typeof modal.showModal === 'function' && !modal.open) {
        modal.showModal();
    }
    return true;
}

export async function openBlobPreview({ blob = null, bytes = null, title = '', filename = 'document.pdf', mimeType = '' } = {}, win = globalThis.window) {
    const hostWin = win || globalThis.window;
    const rawMimeInput = mimeType || blob?.type || 'application/octet-stream';
    const resolvedMime = String(rawMimeInput).split(';', 2)[0].trim().toLowerCase() || 'application/octet-stream';
    const rawBlob = blob || (bytes ? new (hostWin?.Blob || Blob)([bytes], { type: resolvedMime }) : null);
    if (!rawBlob) return false;

    let headSlice = null;
    if (bytes) {
        headSlice = new Uint8Array(bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes)).subarray(0, 8);
    } else if (typeof rawBlob.slice === 'function' && typeof rawBlob.slice(0, 8).arrayBuffer === 'function') {
        headSlice = new Uint8Array(await rawBlob.slice(0, 8).arrayBuffer());
    } else if (typeof rawBlob.arrayBuffer === 'function') {
        headSlice = new Uint8Array(await rawBlob.arrayBuffer()).subarray(0, 8);
    }

    const detected = detectMimeAndRenderMode(resolvedMime, headSlice);

    if (detected.mode === 'html') {
        return false;
    }
    if (detected.mode === 'download') {
        return triggerBlobDownload(rawBlob, filename, hostWin);
    }

    const safeName = sanitizeDownloadFilename(filename);
    const shell = resolveWorkspaceShell(hostWin);
    if (shell && typeof shell.openChildFrame === 'function') {
        const buffer = bytes || (typeof rawBlob.arrayBuffer === 'function' ? await rawBlob.arrayBuffer() : null);
        if (buffer) {
            const jobId = putPrintJob(hostWin, buffer, {
                title: title || safeName,
                filename: safeName,
                mimeType: detected.mime,
            });
            if (jobId) {
                const targetUrl = buildPreviewTabUrl(jobId, title || safeName, hostWin);
                const template = hostWin?.AdasiI18n?.t?.('table.print_dialog.tab_label')
                    || hostWin?.document?.querySelector?.('[data-pdf-viewer-modal]')?.dataset?.labelTabPrefix
                    || 'Print: :title';
                const tabLabel = String(template).replace(':title', () => title || safeName);
                if (shell.openChildFrame(hostWin, targetUrl, tabLabel)) {
                    return true;
                }
            }
        }
    }

    return openInPageModalPreview({
        blob: rawBlob,
        title,
        filename,
        mode: detected.mode,
    }, hostWin);
}

function reportPreviewError(win) {
    const message = win?.AdasiI18n?.t?.('js.toast.failed')
        || win?.document?.querySelector?.('[data-pdf-viewer-modal]')?.dataset?.labelFailed
        || 'Unable to load document';
    win?.AdasiToast?.error?.(message);
}

export async function openDocumentPreview({ url, title = '', filename = '' } = {}, win = globalThis.window) {
    const hostWin = win || globalThis.window;
    const previewUrl = resolveDocumentPreviewUrl(url, hostWin);
    if (!previewUrl) {
        reportPreviewError(hostWin);
        return false;
    }

    const fetchFn = hostWin?.fetch ? hostWin.fetch.bind(hostWin) : globalThis.fetch;
    if (typeof fetchFn !== 'function') return false;

    const token = hostWin?.AdasiLoader?.show?.();
    try {
        const response = await fetchFn(previewUrl, {
            credentials: 'same-origin',
            headers: {
                Accept: 'application/pdf, image/*, application/octet-stream, */*',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (!response.ok) {
            if (response.status === 401 || response.status === 419) {
                hostWin?.AdasiSessionSync?.handleActionResponse?.(response);
            }
            throw new Error(`HTTP ${response.status}`);
        }

        const guard = await handleBinaryFetchAuthOrHtml(response, hostWin);
        if (guard.blocked) {
            throw new Error(`Blocked preview response: ${guard.reason}`);
        }

        const contentType = readResponseHeader(response.headers, 'Content-Type');
        const disposition = readResponseHeader(response.headers, 'Content-Disposition');
        const arrayBuf = await response.arrayBuffer();
        const bytes = new Uint8Array(arrayBuf);
        const detected = detectMimeAndRenderMode(contentType, bytes.subarray(0, 8));

        if (detected.mode === 'html') {
            hostWin?.AdasiSessionSync?.handleActionResponse?.({ status: 401, url: response.url });
            throw new Error('Unexpected HTML response');
        }

        const resolvedName = sanitizeDownloadFilename(
            filename || extractFilename(disposition, previewUrl, detected.mode === 'pdf' ? 'document.pdf' : 'document'),
            'document.pdf',
        );
        const resolvedTitle = title || resolvedName;
        const blob = new (hostWin?.Blob || Blob)([bytes], { type: detected.mime });

        if (detected.mode === 'download') {
            return triggerBlobDownload(blob, resolvedName, hostWin);
        }

        return await openBlobPreview({
            blob,
            bytes,
            title: resolvedTitle,
            filename: resolvedName,
            mimeType: detected.mime,
        }, hostWin);
    } catch {
        reportPreviewError(hostWin);
        return false;
    } finally {
        if (token) {
            hostWin?.AdasiLoader?.hide?.(token, true);
        }
    }
}

export function bootPdfViewer(win = globalThis.window) {
    const doc = win?.document;
    if (!doc) return null;

    const api = Object.freeze({
        openDocumentPreview: (opts) => openDocumentPreview(opts, win),
        openBlobPreview: (opts) => openBlobPreview(opts, win),
        triggerBlobDownload: (blob, filename) => triggerBlobDownload(blob, filename, win),
        resolveDocumentPreviewUrl: (rawUrl) => resolveDocumentPreviewUrl(rawUrl, win),
    });

    win.AdasiPdfViewer = api;

    doc.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        const ElementCtor = win.Element || globalThis.Element;
        const link = ElementCtor && event.target instanceof ElementCtor
            ? event.target.closest('a[data-pdf-preview][href]')
            : event.target?.closest?.('a[data-pdf-preview][href]');
        if (!link) return;
        const href = link.getAttribute?.('href') || link.href || '';
        if (!href || href === '#') return;

        event.preventDefault();
        if (link.dataset?.previewActive === 'true') return;
        if (link.dataset) link.dataset.previewActive = 'true';
        if (win.AdasiButton?.startLoading) {
            win.AdasiButton.startLoading(link);
        }

        const title = link.dataset?.pdfTitle
            || link.getAttribute?.('title')
            || link.getAttribute?.('aria-label')
            || link.textContent?.trim()
            || '';
        const filename = link.dataset?.pdfFilename || '';

        void openDocumentPreview({ url: link.href || href, title, filename }, win).finally(() => {
            if (link.dataset) delete link.dataset.previewActive;
            if (win.AdasiButton?.stopLoading) {
                win.AdasiButton.stopLoading(link);
            }
        });
    });

    return api;
}
