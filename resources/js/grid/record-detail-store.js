/**
 * In-memory hand-off of visible grid row snapshots between a grid frame and the universal
 * Record Line Detail child tab (`grid-record-detail.show`). Lives on the same-origin top window
 * (mirroring `print-job-store.js`) with a sessionStorage fallback for non-shell standalone tabs.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { createJobId, resolveTopWindow } from '../print-job-store.js';
import { isSameOriginGridUrl } from './adasi-ag-dom.js';

const REGISTRY_KEY = 'AdasiRecordDetails';
const STORAGE_PREFIX = 'adasi:record_detail:';
const MAX_JOBS = 12;
const JOB_ID_RE = /^[a-z0-9]{16,64}$/;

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

function sanitizeFields(fields) {
    if (!Array.isArray(fields)) return [];
    return fields.map((field) => ({
        id: String(field?.id ?? ''),
        label: String(field?.label ?? ''),
        value: String(field?.value ?? '—'),
        numeric: Boolean(field?.numeric),
    }));
}

function sanitizeRows(rows) {
    if (!Array.isArray(rows)) return [];
    return rows.map((row) => ({
        id: String(row?.id ?? ''),
        label: String(row?.label ?? ''),
        fields: sanitizeFields(row?.fields),
        detailUrl: typeof row?.detailUrl === 'string' && row.detailUrl.startsWith('/') && !row.detailUrl.startsWith('//')
            ? row.detailUrl
            : null,
        detailLabel: typeof row?.detailLabel === 'string' ? row.detailLabel : '',
    }));
}

export function putRecordDetailJob(win, payload = {}, { persistStandalone = false } = {}) {
    if (!win) return null;
    const host = resolveTopWindow(win);
    const jobs = registry(host);
    const id = createJobId(win);
    const rows = sanitizeRows(payload.rows);
    const total = rows.length;
    const rawIndex = Number(payload.currentIndex);
    const currentIndex = total > 0 && Number.isInteger(rawIndex)
        ? Math.min(total - 1, Math.max(0, rawIndex))
        : 0;
    const serverWindow = payload.serverWindow && typeof payload.serverWindow === 'object'
        ? {
            offset: Math.max(0, Number(payload.serverWindow.offset) || 0),
            total: Math.max(total, Number(payload.serverWindow.total) || total),
        }
        : null;

    const entry = host && typeof host.Object === 'function' ? new host.Object() : {};
    entry.title = String(payload.title || '');
    entry.parentTitle = String(payload.parentTitle || '');
    entry.sourceUrl = typeof payload.sourceUrl === 'string' && isSameOriginGridUrl(payload.sourceUrl, win)
        ? payload.sourceUrl.trim()
        : '';
    entry.rows = rows;
    entry.currentIndex = currentIndex;
    entry.serverWindow = serverWindow;

    if (jobs) {
        jobs.set(id, entry);
        while (jobs.size > MAX_JOBS) {
            jobs.delete(jobs.keys().next().value);
        }
    }

    if (persistStandalone) {
        try {
            win.sessionStorage?.setItem(`${STORAGE_PREFIX}${id}`, JSON.stringify(entry));
        } catch {
            // Storage quota or private browsing; top-window registry still holds it when embedded.
        }
    }

    return id;
}

export function getRecordDetailJob(win, id) {
    const cleanId = String(id || '').trim();
    if (!JOB_ID_RE.test(cleanId)) return null;

    for (const candidate of [win, win?.opener]) {
        if (!candidate) continue;
        try {
            const host = resolveTopWindow(candidate);
            const jobs = host?.[REGISTRY_KEY];
            const entry = jobs && typeof jobs.get === 'function' ? jobs.get(cleanId) : null;
            if (entry && Array.isArray(entry.rows)) return entry;
        } catch {
            // Opener navigated away or is cross-origin.
        }
    }

    try {
        const raw = win?.sessionStorage?.getItem(`${STORAGE_PREFIX}${cleanId}`);
        if (raw) {
            const parsed = JSON.parse(raw);
            if (parsed && Array.isArray(parsed.rows)) return parsed;
        }
    } catch {
        // Ignore malformed storage payload.
    }

    return null;
}

export function updateRecordDetailIndex(win, id, index) {
    const entry = getRecordDetailJob(win, id);
    if (!entry || !Array.isArray(entry.rows) || entry.rows.length === 0) return null;
    const bounded = Math.min(entry.rows.length - 1, Math.max(0, Number(index) || 0));
    entry.currentIndex = bounded;
    try {
        const key = `${STORAGE_PREFIX}${String(id || '').trim()}`;
        if (win?.sessionStorage?.getItem(key) !== null) {
            win.sessionStorage.setItem(key, JSON.stringify(entry));
        }
    } catch {
        // Ignore storage failure.
    }
    return entry;
}
