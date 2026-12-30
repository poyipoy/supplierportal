/**
 * Pure state, filtering, grouping, navigation, and geometry helpers for the Arrival Schedule Calendar.
 * Zero DOM dependencies so all business/interaction invariants are directly unit-testable in Node.
 */

export const MAX_VISIBLE_CELL_CHIPS = 2;
export const LOCAL_SEARCH_THRESHOLD = 5;
export const DEFAULT_INSPECTOR_WIDTH = 376;
export const MIN_INSPECTOR_WIDTH = 280;
export const MAX_INSPECTOR_WIDTH = 560;
export const MIN_GRID_WIDTH = 520;
export const SPLITTER_TRACK_WIDTH = 10;
export const INSPECTOR_KEYBOARD_STEP = 16;
export const INSPECTOR_KEYBOARD_LARGE_STEP = 32;

export const VALID_FILTER_KINDS = Object.freeze(['all', 'shipment', 'po']);
export const VALID_ENTRY_KINDS = Object.freeze([
    'po_estimate',
    'po_arrival',
    'shipment_estimate',
    'shipment_arrival',
]);

const ISO_DATE_RE = /^\d{4}-\d{2}-\d{2}$/;

export function isIsoDate(value) {
    return typeof value === 'string' && ISO_DATE_RE.test(value);
}

export function addDaysIso(isoDate, deltaDays) {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(isoDate || ''));
    if (!match) return '';
    const d = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]) + Number(deltaDays || 0)));
    const y = d.getUTCFullYear();
    const m = String(d.getUTCMonth() + 1).padStart(2, '0');
    const day = String(d.getUTCDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
}

export function normalizeEntryKind(rawKind) {
    return VALID_ENTRY_KINDS.includes(rawKind) ? rawKind : 'po_estimate';
}

export function normalizeFilterState(raw = {}) {
    const kind = VALID_FILTER_KINDS.includes(raw?.kind) ? raw.kind : 'all';
    const hideSuperseded = Boolean(raw?.hideSuperseded);
    return { kind, hideSuperseded };
}

export function matchesEntryFilter(entry, { kind = 'all', hideSuperseded = false, query = '' } = {}) {
    if (!entry || typeof entry !== 'object') return false;
    if (kind === 'shipment' && entry.category !== 'shipment') return false;
    if (kind === 'po' && entry.category !== 'po') return false;
    if (hideSuperseded && Boolean(entry.superseded)) return false;

    const q = String(query ?? '').trim().toLowerCase();
    if (q !== '') {
        const number = String(entry.number ?? '').toLowerCase();
        const supplier = String(entry.supplier ?? '').toLowerCase();
        if (!number.includes(q) && !supplier.includes(q)) {
            return false;
        }
    }

    return true;
}

export function filterDayEntries(entries, filterState = {}) {
    if (!Array.isArray(entries) || entries.length === 0) return [];
    return entries.filter((entry) => matchesEntryFilter(entry, filterState));
}

export function groupDayEntries(entries) {
    const groups = {
        arrived: [],
        shipment_estimate: [],
        po_estimate: [],
    };
    if (!Array.isArray(entries)) return groups;

    for (const entry of entries) {
        if (!entry) continue;
        if (entry.stage === 'arrived') {
            groups.arrived.push(entry);
        } else if (entry.kind === 'shipment_estimate') {
            groups.shipment_estimate.push(entry);
        } else {
            groups.po_estimate.push(entry);
        }
    }
    return groups;
}

export function countEntryCategories(entries) {
    const counts = {
        total: 0,
        shipments: 0,
        pos: 0,
        superseded: 0,
        arrived: 0,
        estimated: 0,
    };
    if (!Array.isArray(entries)) return counts;

    for (const entry of entries) {
        if (!entry) continue;
        counts.total += 1;
        if (entry.category === 'shipment') counts.shipments += 1;
        else counts.pos += 1;
        if (entry.stage === 'arrived') counts.arrived += 1;
        else counts.estimated += 1;
        if (entry.superseded) counts.superseded += 1;
    }
    return counts;
}

export function computeMonthCounts(daysMap = {}, filterState = {}) {
    const { kind, hideSuperseded } = normalizeFilterState(filterState);
    let all = 0;
    let shipment = 0;
    let po = 0;
    let superseded = 0;
    let visibleTotal = 0;
    let visibleShipments = 0;
    let visiblePos = 0;

    for (const entries of Object.values(daysMap || {})) {
        if (!Array.isArray(entries)) continue;
        for (const entry of entries) {
            if (!entry) continue;
            if (entry.superseded) superseded += 1;
            if (hideSuperseded && entry.superseded) continue;

            all += 1;
            if (entry.category === 'shipment') shipment += 1;
            else po += 1;

            if (matchesEntryFilter(entry, { kind, hideSuperseded })) {
                visibleTotal += 1;
                if (entry.category === 'shipment') visibleShipments += 1;
                else visiblePos += 1;
            }
        }
    }

    return {
        all,
        shipment,
        po,
        superseded,
        visibleTotal,
        visibleShipments,
        visiblePos,
    };
}

export function getActiveDays(daysMap = {}, filterState = {}) {
    const active = [];
    const normalized = normalizeFilterState(filterState);
    if (!daysMap || typeof daysMap !== 'object') return active;
    const keys = Object.keys(daysMap).sort();
    for (const key of keys) {
        if (!Object.prototype.hasOwnProperty.call(daysMap, key)) continue;
        const filtered = filterDayEntries(daysMap[key], normalized);
        if (filtered.length > 0) {
            active.push(key);
        }
    }
    return active;
}

export function resolveInitialSelectedDay({
    daysMap = {},
    today = '',
    month = '',
    preferredDay = '',
    filterState = {},
} = {}) {
    if (preferredDay && month && preferredDay.startsWith(`${month}-`)) {
        return preferredDay;
    }
    if (today && month && today.startsWith(`${month}-`)) {
        return today;
    }
    const active = getActiveDays(daysMap, filterState);
    if (active.length > 0) return active[0];

    const rawKeys = Object.keys(daysMap || {}).sort();
    if (rawKeys.length > 0) return rawKeys[0];

    return month ? `${month}-01` : '';
}

export function findAdjacentActiveDay(daysMap = {}, currentDay = '', direction = 1, filterState = {}) {
    const active = getActiveDays(daysMap, filterState);
    if (active.length === 0 || !currentDay) return null;

    if (direction < 0) {
        let prev = null;
        for (const day of active) {
            if (day < currentDay) prev = day;
            else break;
        }
        return prev;
    }

    for (const day of active) {
        if (day > currentDay) return day;
    }
    return null;
}

export function findNearestActiveDay(daysMap = {}, targetDay = '', filterState = {}) {
    const active = getActiveDays(daysMap, filterState);
    if (active.length === 0) return null;
    if (!targetDay) return active[0];

    for (const day of active) {
        if (day >= targetDay) return day;
    }
    return active[active.length - 1];
}

export function effectiveInspectorMaxWidth(containerWidth = 1280) {
    const safeContainer = Number.isFinite(Number(containerWidth)) && Number(containerWidth) > 0
        ? Math.floor(Number(containerWidth))
        : 1280;
    const maxFromContainer = Math.max(
        MIN_INSPECTOR_WIDTH,
        safeContainer - MIN_GRID_WIDTH - SPLITTER_TRACK_WIDTH,
    );
    return Math.min(MAX_INSPECTOR_WIDTH, maxFromContainer);
}

export function clampInspectorWidth(rawWidth, containerWidth = 1280) {
    const numeric = Number(rawWidth);
    const base = Number.isFinite(numeric) ? Math.round(numeric) : DEFAULT_INSPECTOR_WIDTH;
    const effectiveMax = effectiveInspectorMaxWidth(containerWidth);
    return Math.min(effectiveMax, Math.max(MIN_INSPECTOR_WIDTH, base));
}

export function formatTemplate(template, vars = {}) {
    return String(template ?? '').replace(/:([a-zA-Z0-9_]+)/g, (match, key) => (
        Object.prototype.hasOwnProperty.call(vars, key) ? String(vars[key]) : match
    ));
}

export function formatDayTotal(count, i18n = {}) {
    const n = Number(count) || 0;
    if (n === 0) return String(i18n.day_total_zero ?? '0');
    if (n === 1) return String(i18n.day_total_one ?? '1');
    return formatTemplate(i18n.day_total_other ?? ':count', { count: n });
}

export function safeHref(rawUrl, baseOrigin = (typeof window !== 'undefined' ? window.location?.origin : '')) {
    const value = String(rawUrl ?? '').replace(/[\u0000-\u001f\u007f]+/g, '').trim();
    if (value === '') return '#';

    // Reject protocol-relative (`//host`), backslash-relative (`/\host`, `\\host`), or stray backslashes.
    if (value.startsWith('//') || value.startsWith('/\\') || value.startsWith('\\') || value.includes('\\')) {
        return '#';
    }

    const normalizedOrigin = typeof baseOrigin === 'string' ? baseOrigin.trim() : '';
    const hasTrustedOrigin = normalizedOrigin !== '' && normalizedOrigin !== 'null';

    // Relative same-origin path: validate cleanly through URL parser so authority confusion is impossible.
    if (value.startsWith('/')) {
        try {
            const syntheticOrigin = hasTrustedOrigin ? normalizedOrigin : 'https://same-origin.invalid';
            const parsed = new URL(value, syntheticOrigin);
            const expected = new URL(syntheticOrigin);
            if (!['http:', 'https:'].includes(parsed.protocol) || parsed.origin !== expected.origin) {
                return '#';
            }
            return `${parsed.pathname}${parsed.search}${parsed.hash}`;
        } catch {
            return '#';
        }
    }

    // Absolute HTTP(S) URLs are accepted ONLY when strictly matching the active same-origin tuple.
    if (/^https?:\/\//i.test(value) && hasTrustedOrigin) {
        try {
            const expected = new URL(normalizedOrigin);
            const parsed = new URL(value);
            if (
                expected.origin === 'null'
                || parsed.origin === 'null'
                || !['http:', 'https:'].includes(parsed.protocol)
                || parsed.origin !== expected.origin
            ) {
                return '#';
            }
            return `${parsed.pathname}${parsed.search}${parsed.hash}`;
        } catch {
            return '#';
        }
    }

    return '#';
}
