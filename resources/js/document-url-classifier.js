import { isSameOriginHttpUrl } from './origin-validator.js';

const INLINE_QUERY_PATH_RE = /(\/shared\/pdf\/|\/receipt\/print$|\/attachments\/|\/local-invoice-documents\/|\/ga-claim-documents\/|\/supplier-master-documents\/|\/payment-vouchers\/[^/]+\/documents\/|\/drafts\/[^/]+\/documents\/|\/supplier-registrations\/[^/]+\/documents\/)/i;
const PRINT_OR_PREVIEW_PATH_RE = /(\/shared\/pdf\/|\/receipt\/print$|\/print$|\/attachments\/|\/local-invoice-documents\/|\/ga-claim-documents\/|\/supplier-master-documents\/|\/payment-vouchers\/[^/]+\/documents\/|\/drafts\/[^/]+\/documents\/|\/supplier-registrations\/[^/]+\/documents\/)/i;
const DOWNLOAD_EXPORT_PATH_RE = /\/exports\/[^/]+\/download$/i;
const PRINT_ACTION_KEY_RE = /^(?:print|view_.*pdf|export_)/i;
const AUTH_CHALLENGE_PATH_RE = /\/(?:login|confirm-password|two-factor-challenge|sso)\b/i;

function resolveOrigin(winOrOrigin) {
    if (typeof winOrOrigin === 'string' && winOrOrigin) {
        return winOrOrigin;
    }
    return winOrOrigin?.location?.origin || (typeof window !== 'undefined' ? window.location?.origin : '') || 'http://localhost';
}

function parseSameOriginUrl(rawUrl, origin) {
    if (!isSameOriginHttpUrl(rawUrl, origin)) {
        return null;
    }
    try {
        return new URL(String(rawUrl).trim(), origin);
    } catch {
        return null;
    }
}

export function isDownloadFlagActive(parsedUrl) {
    if (!parsedUrl?.searchParams?.has?.('download')) {
        return false;
    }
    const val = String(parsedUrl.searchParams.get('download') || '').trim().toLowerCase();
    return val !== '0' && val !== 'false';
}

export function supportsInlinePreviewPath(rawUrl, originOrWin = null) {
    const parsed = parseSameOriginUrl(rawUrl, resolveOrigin(originOrWin));
    if (!parsed) return false;
    const cleanPath = parsed.pathname.replace(/\/+$/, '') || '/';
    return INLINE_QUERY_PATH_RE.test(cleanPath);
}

/**
 * Classifies a same-origin portal document/print action URL as `'download'`, `'preview'`, or `null`.
 * Matches against `URL.pathname` (never arbitrary query-string text) to avoid spoofing.
 */
export function classifyPortalDocumentAction(rawUrl, { key = '', icon = '', origin = null } = {}) {
    const parsed = parseSameOriginUrl(rawUrl, resolveOrigin(origin));
    if (!parsed) return null;

    const cleanPath = parsed.pathname.replace(/\/+$/, '') || '/';
    const actionKey = String(key || '').trim();
    const actionIcon = String(icon || '').trim().toLowerCase();

    if (
        isDownloadFlagActive(parsed)
        || DOWNLOAD_EXPORT_PATH_RE.test(cleanPath)
        || /^download$/i.test(actionKey)
        || actionIcon === 'download'
    ) {
        return 'download';
    }

    if (
        PRINT_OR_PREVIEW_PATH_RE.test(cleanPath)
        || PRINT_ACTION_KEY_RE.test(actionKey)
        || actionIcon === 'printer'
    ) {
        return 'preview';
    }

    return null;
}

export function sanitizeDownloadFilename(rawName, fallback = 'document.pdf') {
    const clean = String(rawName || '')
        .split(/[\\/]/)
        .pop()
        ?.replace(/[\x00-\x1F\x7F"]/g, '')
        .trim();
    return clean || fallback;
}

export function extractSafeContentDispositionFilename(disposition, fallbackUrl = '', defaultName = 'document.pdf') {
    if (typeof disposition === 'string' && disposition) {
        const match = disposition.match(/filename\*?=(?:UTF-8'')?["']?([^"';\r\n]+)["']?/i);
        if (match && match[1]) {
            try {
                return sanitizeDownloadFilename(decodeURIComponent(match[1]), defaultName);
            } catch {
                return sanitizeDownloadFilename(match[1], defaultName);
            }
        }
    }
    if (typeof fallbackUrl === 'string' && fallbackUrl) {
        try {
            const parsed = new URL(fallbackUrl, 'http://localhost');
            const tail = parsed.pathname.split('/').filter(Boolean).pop();
            if (tail && /\.[a-z0-9]{2,5}$/i.test(tail)) {
                return sanitizeDownloadFilename(tail, defaultName);
            }
        } catch {
            // Ignore malformed URL when extracting fallback filename.
        }
    }
    return defaultName;
}

export function readResponseHeader(headers, name) {
    if (!headers) return '';
    if (typeof headers.get === 'function') {
        return headers.get(name) || headers.get(name.toLowerCase()) || '';
    }
    return headers[name] || headers[name.toLowerCase()] || '';
}

/**
 * Verifies a binary document fetch did not hit session expiry, CSRF 419, cross-origin redirect,
 * or HTML login/confirmation challenge redirects.
 */
export async function handleBinaryFetchAuthOrHtml(response, hostWin) {
    const origin = resolveOrigin(hostWin);
    if (response.status === 401 || response.status === 419) {
        hostWin?.AdasiSessionSync?.handleActionResponse?.(response);
        return { blocked: true, reason: `http_${response.status}` };
    }

    const contentType = readResponseHeader(response.headers, 'Content-Type');
    const isHtmlLike = /\b(?:text\/html|application\/xhtml\+xml)\b/i.test(contentType);
    const hasCrossOriginRedirect = Boolean(response.redirected && response.url && !isSameOriginHttpUrl(response.url, origin));
    if (hasCrossOriginRedirect) {
        return { blocked: true, reason: 'cross_origin_redirect' };
    }

    const redirectedToAuthPath = Boolean(response.redirected && response.url && AUTH_CHALLENGE_PATH_RE.test(response.url));
    if (!isHtmlLike && !redirectedToAuthPath) {
        return { blocked: false };
    }

    const sessionSync = hostWin?.AdasiSessionSync;
    if (typeof sessionSync?.probeSessionStatus === 'function') {
        try {
            const probe = await sessionSync.probeSessionStatus();
            if (probe?.authenticated === false) {
                if (typeof sessionSync.requestReconnect === 'function') {
                    sessionSync.requestReconnect(false, { reason: probe.reason, reconnectable: probe.reconnectable });
                } else {
                    sessionSync.handleActionResponse?.({ status: 401, url: response.url });
                }
                return { blocked: true, reason: 'session_ended' };
            }
            if (probe?.authenticated === true && response.redirected && isSameOriginHttpUrl(response.url, origin)) {
                if (typeof hostWin?.AdasiNavigateUrl === 'function') {
                    hostWin.AdasiNavigateUrl(response.url);
                } else if (hostWin?.location && typeof hostWin.location.assign === 'function') {
                    hostWin.location.assign(response.url);
                }
                return { blocked: true, reason: 'challenge_redirect' };
            }
        } catch {
            // Fall through to generic session sync fallback.
        }
    }

    sessionSync?.handleActionResponse?.({ status: 401, url: response.url });
    return { blocked: true, reason: 'html_response' };
}
