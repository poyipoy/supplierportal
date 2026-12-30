/**
 * Shared pure formatting, safe DOM construction, and HTTP helpers for Negotiation Workspace Wave 2.
 * Zero innerHTML from untrusted data; decimal strings formatted without binary float drift.
 */

export function el(doc, tag, className = '', text = null) {
    const node = doc.createElement(tag);
    if (className) {
        node.className = className;
    }
    if (text !== null && text !== undefined) {
        node.textContent = String(text);
    }
    return node;
}

const SVG_NS = 'http://www.w3.org/2000/svg';
const LUCIDE_ICON_NODES = Object.freeze({
    'chevron-up': [['path', { d: 'm18 15-6-6-6 6' }]],
    'chevron-down': [['path', { d: 'm6 9 6 6 6-6' }]],
    'rotate-ccw': [
        ['path', { d: 'M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8' }],
        ['path', { d: 'M3 3v5h5' }],
    ],
    paperclip: [
        ['path', { d: 'M13.234 20.252 21 12.3' }],
        ['path', { d: 'm16 6-8.414 8.586a2 2 0 0 0 0 2.828 2 2 0 0 0 2.828 0l8.414-8.586a4 4 0 0 0 0-5.656 4 4 0 0 0-5.656 0l-8.415 8.585a6 6 0 1 0 8.486 8.486' }],
    ],
    lock: [
        ['rect', { width: '18', height: '11', x: '3', y: '11', rx: '2', ry: '2' }],
        ['path', { d: 'M7 11V7a5 5 0 0 1 10 0v4' }],
    ],
    'git-compare-arrows': [
        ['circle', { cx: '5', cy: '6', r: '3' }],
        ['path', { d: 'M12 6h5a2 2 0 0 1 2 2v7' }],
        ['path', { d: 'm15 9-3-3 3-3' }],
        ['circle', { cx: '19', cy: '18', r: '3' }],
        ['path', { d: 'M12 18H7a2 2 0 0 1-2-2V9' }],
        ['path', { d: 'm9 15 3 3-3 3' }],
    ],
    check: [['path', { d: 'M20 6 9 17l-5-5' }]],
    'check-check': [
        ['path', { d: 'M18 6 7 17l-5-5' }],
        ['path', { d: 'm22 10-7.5 7.5L13 16' }],
    ],
    users: [
        ['path', { d: 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2' }],
        ['circle', { cx: '9', cy: '7', r: '4' }],
        ['path', { d: 'M22 21v-2a4 4 0 0 0-3-3.87' }],
        ['path', { d: 'M16 3.13a4 4 0 0 1 0 7.75' }],
    ],
    send: [
        ['path', { d: 'M14.536 21.686a.5.5 0 0 0 .937-.024l6.5-19a.496.496 0 0 0-.635-.635l-19 6.5a.5.5 0 0 0-.024.937l7.93 3.18a2 2 0 0 1 1.112 1.11z' }],
        ['path', { d: 'm21.854 2.147-10.94 10.939' }],
    ],
    search: [
        ['circle', { cx: '11', cy: '11', r: '8' }],
        ['path', { d: 'm21 21-4.3-4.3' }],
    ],
    x: [
        ['path', { d: 'M18 6 6 18' }],
        ['path', { d: 'm6 6 12 12' }],
    ],
    radio: [
        ['path', { d: 'M4.9 19.1C1 15.2 1 8.8 4.9 4.9' }],
        ['path', { d: 'M7.8 16.2c-2.3-2.3-2.3-6.1 0-8.5' }],
        ['circle', { cx: '12', cy: '12', r: '2' }],
        ['path', { d: 'M16.2 7.8c2.3 2.3 2.3 6.1 0 8.5' }],
        ['path', { d: 'M19.1 4.9C23 8.8 23 15.1 19.1 19' }],
    ],
    clock: [
        ['circle', { cx: '12', cy: '12', r: '10' }],
        ['polyline', { points: '12 6 12 12 16 14' }],
    ],
    'refresh-cw': [
        ['path', { d: 'M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8' }],
        ['path', { d: 'M21 3v5h-5' }],
        ['path', { d: 'M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16' }],
        ['path', { d: 'M8 16H3v5' }],
    ],
    'alert-triangle': [
        ['path', { d: 'm21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3' }],
        ['path', { d: 'M12 9v4' }],
        ['path', { d: 'M12 17h.01' }],
    ],
    'wifi-off': [
        ['path', { d: 'M12 20h.01' }],
        ['path', { d: 'M8.5 16.429a5 5 0 0 1 7 0' }],
        ['path', { d: 'M5 12.859a10 10 0 0 1 5.17-2.69' }],
        ['path', { d: 'M19 12.859a10 10 0 0 0-2.007-1.523' }],
        ['path', { d: 'M2 8.82a15 15 0 0 1 4.177-2.643' }],
        ['path', { d: 'M22 8.82a15 15 0 0 0-11.288-3.764' }],
        ['path', { d: 'm2 2 20 20' }],
    ],
    info: [
        ['circle', { cx: '12', cy: '12', r: '10' }],
        ['path', { d: 'M12 16v-4' }],
        ['path', { d: 'M12 8h.01' }],
    ],
    'message-square': [
        ['path', { d: 'M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z' }],
    ],
    download: [
        ['path', { d: 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4' }],
        ['polyline', { points: '7 10 12 15 17 10' }],
        ['line', { x1: '12', x2: '12', y1: '15', y2: '3' }],
    ],
    'trash-2': [
        ['path', { d: 'M3 6h18' }],
        ['path', { d: 'M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6' }],
        ['path', { d: 'M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2' }],
        ['line', { x1: '10', x2: '10', y1: '11', y2: '17' }],
        ['line', { x1: '14', x2: '14', y1: '11', y2: '17' }],
    ],
});

/**
 * Pure DOM Lucide inline SVG builder (zero innerHTML). Returns null on mock DOMs without createElementNS.
 */
export function createLucideIcon(doc, name, size = 14) {
    const shapes = LUCIDE_ICON_NODES[name];
    if (!doc || !shapes || typeof doc.createElementNS !== 'function') return null;
    const svg = doc.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', String(size));
    svg.setAttribute('height', String(size));
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    for (const [tag, attrs] of shapes) {
        const node = doc.createElementNS(SVG_NS, tag);
        for (const [k, v] of Object.entries(attrs)) {
            node.setAttribute(k, String(v));
        }
        svg.append(node);
    }
    return svg;
}

export function isSafeSameOriginUrl(rawUrl, baseURI = 'http://localhost/') {
    if (typeof rawUrl !== 'string' || rawUrl.trim() === '') return false;
    try {
        const base = new URL(baseURI || 'http://localhost/');
        const parsed = new URL(rawUrl.trim(), base);
        return parsed.origin === base.origin && (parsed.protocol === 'http:' || parsed.protocol === 'https:');
    } catch {
        return false;
    }
}

export function resolveSafeSameOriginHref(rawUrl, baseURI = 'http://localhost/') {
    if (!isSafeSameOriginUrl(rawUrl, baseURI)) return null;
    try {
        const base = new URL(baseURI || 'http://localhost/');
        return new URL(rawUrl.trim(), base).href;
    } catch {
        return null;
    }
}

export function readCsrfToken(doc) {
    try {
        return doc?.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.('content') || '';
    } catch {
        return '';
    }
}

export function formatDecimalString(value, { decimals = 2, trimTrailingZeros = false, locale = 'en' } = {}) {
    if (value === null || value === undefined || value === '') return null;
    const raw = String(value).trim();
    if (!/^-?\d+(?:\.\d+)?$/.test(raw)) return raw;

    const negative = raw.startsWith('-');
    const unsigned = negative ? raw.slice(1) : raw;
    const [intRaw, fracRaw = ''] = unsigned.split('.');
    const intClean = intRaw.replace(/^0+(?=\d)/, '') || '0';

    let frac = fracRaw;
    if (decimals !== null) {
        if (frac.length > decimals) {
            frac = frac.slice(0, decimals);
        } else {
            frac = frac.padEnd(decimals, '0');
        }
    }
    if (trimTrailingZeros && frac !== '') {
        frac = frac.replace(/0+$/, '');
    }

    const useIdSeparators = String(locale || '').toLowerCase().startsWith('id');
    const thousandsSep = useIdSeparators ? '.' : ',';
    const decimalSep = useIdSeparators ? ',' : '.';
    const grouped = intClean.replace(/\B(?=(\d{3})+(?!\d))/g, thousandsSep);
    const sign = negative && (intClean !== '0' || (frac !== '' && !/^0+$/.test(frac))) ? '-' : '';

    return frac === '' ? `${sign}${grouped}` : `${sign}${grouped}${decimalSep}${frac}`;
}

export function formatBytes(size) {
    const n = Number(size);
    if (!Number.isFinite(n) || n < 0) return '-';
    if (n < 1024) return `${Math.round(n)} B`;
    if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
    return `${(n / (1024 * 1024)).toFixed(2)} MB`;
}

export function parseRetryAfterSeconds(response, nowMs = Date.now()) {
    const raw = response?.headers?.get?.('Retry-After') ?? response?.headers?.get?.('retry-after');
    if (!raw) return 5;
    const trimmed = String(raw).trim();
    if (/^\d+$/.test(trimmed)) {
        return Math.max(1, Math.min(300, Number(trimmed)));
    }
    const parsed = Date.parse(trimmed);
    if (Number.isFinite(parsed)) {
        return Math.max(1, Math.min(300, Math.ceil((parsed - nowMs) / 1000)));
    }
    return 5;
}

export function canonicalPayloadString(value) {
    const normalize = (node) => {
        if (node === null || node === undefined || typeof node !== 'object') {
            return node;
        }
        if (Array.isArray(node)) {
            return node.map(normalize);
        }
        const sorted = {};
        for (const key of Object.keys(node).sort()) {
            const v = node[key];
            if (v !== undefined) {
                sorted[key] = normalize(v);
            }
        }
        return sorted;
    };
    return JSON.stringify(normalize(value));
}

export function notifySessionExpired(response, win = typeof window !== 'undefined' ? window : null, { mode = 'action' } = {}) {
    if (!response || (response.status !== 401 && response.status !== 419)) return false;
    try {
        const sessionSync = win?.AdasiSessionSync;
        if (mode === 'poll' && typeof sessionSync?.handlePollResponse === 'function') {
            sessionSync.handlePollResponse(response);
        } else if (typeof sessionSync?.handleActionResponse === 'function') {
            sessionSync.handleActionResponse(response);
        } else if (typeof sessionSync?.handlePollResponse === 'function') {
            sessionSync.handlePollResponse(response);
        } else if (typeof sessionSync?.handleExpiredResponse === 'function') {
            sessionSync.handleExpiredResponse(response);
        } else if (typeof sessionSync?.notifyExpired === 'function') {
            sessionSync.notifyExpired({ status: response.status });
        }
    } catch {
        // Session sync overlay is optional in headless tests.
    }
    return true;
}

export function extractShortChatTime(fullTime, shortTime = '') {
    if (typeof shortTime === 'string' && shortTime.trim() !== '') {
        return shortTime.trim();
    }
    const raw = String(fullTime ?? '').trim();
    if (raw === '') return '';
    const segments = raw.split(', ');
    const last = segments[segments.length - 1] ?? raw;
    return /\d{1,2}:\d{2}/.test(last) ? last.trim() : raw;
}

export function extractErrorMessage(payload, fallback = 'Request failed.') {
    if (!payload || typeof payload !== 'object') return fallback;
    if (payload.errors && typeof payload.errors === 'object') {
        const flat = Object.values(payload.errors)
            .flat()
            .filter((item) => typeof item === 'string' && item.trim() !== '');
        if (flat.length > 0) return flat.join(' ');
    }
    if (typeof payload.message === 'string' && payload.message.trim() !== '') {
        return payload.message.trim();
    }
    return fallback;
}

