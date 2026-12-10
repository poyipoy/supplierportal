/**
 * Pure client-side QBE filter, global search, and multi-sort matcher for `<x-ui.ag-grid mode="local">`.
 *
 * Parity target: `App\Support\Grid\GridQueryApplier` + `GridCriterionNormalizer` on MySQL `utf8mb4_unicode_ci`.
 * Always reads values from `row.cells[col].raw` (never formatted display text).
 * Leaf module (zero DOM, zero internal grid imports).
 */

export const MAX_LOCAL_SORT_COLUMNS = 3;
export const MAX_LOCAL_IN_VALUES = 50;
const MAX_DECIMAL_SIGNIFICANT_DIGITS = 30;
const DEFAULT_BUSINESS_TZ = 'Asia/Jakarta';

const DECIMAL_RE = /^[+-]?\d+(?:\.\d+)?$/;
const DATE_RE = /^(\d{4})-(\d{2})-(\d{2})$/;
const DATETIME_RE = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?(?:\.\d{1,6})?(Z|[+-](?:0\d|1[0-4]):[0-5]\d)?$/i;

const tzFormatterCache = new Map();
const collatorCache = new Map();

function getTzFormatter(timeZone) {
    const key = timeZone || DEFAULT_BUSINESS_TZ;
    let fmt = tzFormatterCache.get(key);
    if (!fmt) {
        fmt = new Intl.DateTimeFormat('en-US', {
            timeZone: key,
            hourCycle: 'h23',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
        });
        tzFormatterCache.set(key, fmt);
    }
    return fmt;
}

function getCollator(locale) {
    const key = String(locale || 'en');
    let collator = collatorCache.get(key);
    if (!collator) {
        collator = new Intl.Collator(key, { sensitivity: 'base', numeric: true });
        collatorCache.set(key, collator);
    }
    return collator;
}

/**
 * Case- and accent-insensitive normalization approximating MySQL `utf8mb4_unicode_ci`.
 */
export function normalizeLocalText(value) {
    if (value === null || value === undefined) return '';
    return String(value).normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase('en');
}

function normalizeExactText(value) {
    return normalizeLocalText(value).replace(/ +$/g, '');
}

function isValidCalendarDate(year, month, day) {
    if (year < 1000 || year > 9999 || month < 1 || month > 12 || day < 1 || day > 31) return false;
    const d = new Date(Date.UTC(year, month - 1, day));
    return d.getUTCFullYear() === year && d.getUTCMonth() === month - 1 && d.getUTCDate() === day;
}

export function parseStrictDate(value) {
    if (typeof value !== 'string') return null;
    const trimmed = value.trim();
    const m = DATE_RE.exec(trimmed);
    if (!m) return null;
    const y = Number(m[1]);
    const mo = Number(m[2]);
    const d = Number(m[3]);
    return isValidCalendarDate(y, mo, d) ? trimmed : null;
}

export function parseStrictDecimal(value) {
    if (typeof value === 'number') {
        if (!Number.isFinite(value)) return null;
        return parseStrictDecimal(String(value));
    }
    if (typeof value !== 'string') return null;
    const trimmed = value.trim();
    if (!DECIMAL_RE.test(trimmed)) return null;
    const digitsOnly = trimmed.replace(/[+.-]/g, '').replace(/^0+/, '');
    if (digitsOnly.length > MAX_DECIMAL_SIGNIFICANT_DIGITS) return null;
    return trimmed.startsWith('+') ? trimmed.slice(1) : trimmed;
}

function splitDecimalParts(decimalStr) {
    const neg = decimalStr.startsWith('-');
    const unsigned = neg ? decimalStr.slice(1) : decimalStr;
    const dot = unsigned.indexOf('.');
    const intRaw = dot === -1 ? unsigned : unsigned.slice(0, dot);
    const fracRaw = dot === -1 ? '' : unsigned.slice(dot + 1);
    const intPart = intRaw.replace(/^0+/, '') || '0';
    const fracPart = fracRaw.replace(/0+$/, '');
    const isZero = intPart === '0' && fracPart === '';
    return { neg: isZero ? false : neg, intPart, fracPart };
}

/**
 * Exact arbitrary-precision decimal string comparison (BCMath parity, zero float rounding).
 */
export function compareDecimalStrings(a, b) {
    const pa = splitDecimalParts(a);
    const pb = splitDecimalParts(b);
    if (pa.neg !== pb.neg) return pa.neg ? -1 : 1;
    let mag = 0;
    if (pa.intPart.length !== pb.intPart.length) {
        mag = pa.intPart.length < pb.intPart.length ? -1 : 1;
    } else if (pa.intPart !== pb.intPart) {
        mag = pa.intPart < pb.intPart ? -1 : 1;
    } else {
        const maxFrac = Math.max(pa.fracPart.length, pb.fracPart.length);
        const fa = pa.fracPart.padEnd(maxFrac, '0');
        const fb = pb.fracPart.padEnd(maxFrac, '0');
        if (fa !== fb) mag = fa < fb ? -1 : 1;
    }
    return pa.neg ? -mag : mag;
}

function wallClockToUtcMs(year, month, day, hour, minute, second, timeZone) {
    const guessUtc = Date.UTC(year, month - 1, day, hour, minute, second);
    const offsetAt = (utcMs) => {
        const parts = {};
        for (const p of getTzFormatter(timeZone).formatToParts(new Date(utcMs))) {
            if (p.type !== 'literal') parts[p.type] = Number(p.value);
        }
        const asUtc = Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour % 24, parts.minute, parts.second);
        return asUtc - utcMs;
    };
    const off1 = offsetAt(guessUtc);
    const off2 = offsetAt(guessUtc - off1);
    return guessUtc - off2;
}

export function parseDateTimeInput(value, businessTimezone = DEFAULT_BUSINESS_TZ) {
    if (typeof value !== 'string') return null;
    const dateOnly = parseStrictDate(value);
    if (dateOnly !== null) {
        const [y, mo, d] = dateOnly.split('-').map(Number);
        const startMs = wallClockToUtcMs(y, mo, d, 0, 0, 0, businessTimezone);
        const nextUtc = new Date(Date.UTC(y, mo - 1, d + 1));
        const nextStartMs = wallClockToUtcMs(
            nextUtc.getUTCFullYear(),
            nextUtc.getUTCMonth() + 1,
            nextUtc.getUTCDate(),
            0, 0, 0,
            businessTimezone,
        );
        return { isDay: true, startMs, nextStartMs };
    }

    const trimmed = value.trim();
    const m = DATETIME_RE.exec(trimmed);
    if (!m) return null;
    const y = Number(m[1]);
    const mo = Number(m[2]);
    const d = Number(m[3]);
    const hh = Number(m[4]);
    const mm = Number(m[5]);
    const ss = m[6] ? Number(m[6]) : 0;
    const tzToken = m[7] || '';

    if (!isValidCalendarDate(y, mo, d) || hh > 23 || mm > 59 || ss > 59) return null;

    if (tzToken) {
        if (tzToken.toUpperCase() === 'Z') {
            return { isDay: false, startMs: Date.UTC(y, mo - 1, d, hh, mm, ss), nextStartMs: null };
        }
        const sign = tzToken[0] === '-' ? -1 : 1;
        const oh = Number(tzToken.slice(1, 3));
        const om = Number(tzToken.slice(4, 6));
        if ((sign === 1 && oh === 14 && om > 0) || (sign === -1 && (oh > 12 || (oh === 12 && om > 0)))) {
            return null;
        }
        const offsetMs = sign * ((oh * 60 + om) * 60 * 1000);
        return { isDay: false, startMs: Date.UTC(y, mo - 1, d, hh, mm, ss) - offsetMs, nextStartMs: null };
    }

    return {
        isDay: false,
        startMs: wallClockToUtcMs(y, mo, d, hh, mm, ss, businessTimezone),
        nextStartMs: null,
    };
}

function parseRowDateTimeMs(raw, businessTimezone = DEFAULT_BUSINESS_TZ) {
    if (raw === null || raw === undefined || raw === '') return null;
    if (typeof raw === 'number' && Number.isFinite(raw)) return raw;
    if (typeof raw !== 'string') return null;
    const trimmed = raw.trim();
    const m = DATETIME_RE.exec(trimmed);
    if (m) {
        const y = Number(m[1]);
        const mo = Number(m[2]);
        const d = Number(m[3]);
        const hh = Number(m[4]);
        const mm = Number(m[5]);
        const ss = m[6] ? Number(m[6]) : 0;
        const tzToken = m[7] || '';
        if (!isValidCalendarDate(y, mo, d) || hh > 23 || mm > 59 || ss > 59) return null;
        if (!tzToken || tzToken.toUpperCase() === 'Z') {
            return Date.UTC(y, mo - 1, d, hh, mm, ss);
        }
        const parsed = parseDateTimeInput(trimmed, businessTimezone);
        return parsed ? parsed.startMs : null;
    }
    const dateOnly = parseStrictDate(trimmed);
    if (dateOnly) {
        const [y, mo, d] = dateOnly.split('-').map(Number);
        return Date.UTC(y, mo - 1, d, 0, 0, 0);
    }
    return null;
}

export function parseStrictBoolean(value) {
    if (typeof value === 'boolean') return value;
    if (value === 1) return true;
    if (value === 0) return false;
    if (typeof value !== 'string') return null;
    const lower = value.trim().toLowerCase();
    if (lower === '1' || lower === 'true') return true;
    if (lower === '0' || lower === 'false') return false;
    return null;
}

export function resolveLocalColumnType(colMeta = {}) {
    const explicit = String(colMeta?.localType || '').toLowerCase();
    if (['text', 'number', 'date', 'datetime', 'enum', 'boolean'].includes(explicit)) return explicit;
    const type = String(colMeta?.type || '').toLowerCase();
    const filterType = String(colMeta?.filterType || (typeof colMeta?.filter === 'string' ? colMeta.filter : '')).toLowerCase();
    if (type === 'number' || type === 'money' || filterType === 'number') return 'number';
    if (type === 'datetime') return 'datetime';
    if (type === 'date' || filterType === 'date') return 'date';
    if (type === 'boolean' || filterType === 'boolean') return 'boolean';
    if (filterType === 'text') return 'text';
    if (type === 'status' || type === 'enum' || filterType === 'select' || filterType === 'enum') return 'enum';
    return 'text';
}

function getRawCellValue(row, colKey) {
    const cell = row?.cells?.[colKey];
    if (!cell || typeof cell !== 'object') return null;
    return cell.raw ?? null;
}

function normalizeInValues(rawValues) {
    if (!Array.isArray(rawValues)) return [];
    const seen = new Set();
    const out = [];
    for (const v of rawValues) {
        if (typeof v !== 'string' || v === '' || v.includes('\0')) continue;
        if (seen.has(v)) continue;
        seen.add(v);
        out.push(v);
        if (out.length >= MAX_LOCAL_IN_VALUES) break;
    }
    return out;
}

function matchText(raw, op, val, values) {
    if (raw === null || raw === undefined) return false;
    const cellStr = String(raw);
    if (op === 'in') {
        const list = normalizeInValues(values);
        if (list.length === 0) return true;
        const normCell = normalizeExactText(cellStr);
        return list.some((item) => normalizeExactText(item) === normCell);
    }
    if (val === null || val === undefined || val === '') return true;
    const needle = normalizeLocalText(val);
    const hay = normalizeLocalText(cellStr);
    if (op === 'contains') return hay.includes(needle);
    if (op === 'not_contains') return !hay.includes(needle);
    if (op === 'starts') return hay.startsWith(needle);
    if (op === 'ends') return hay.endsWith(needle);
    if (op === 'eq') return normalizeExactText(cellStr) === normalizeExactText(val);
    if (op === 'neq') return normalizeExactText(cellStr) !== normalizeExactText(val);
    return true;
}

function matchNumber(raw, op, val, valTo, values) {
    if (op === 'in') {
        const parsed = normalizeInValues(values).map(parseStrictDecimal).filter((v) => v !== null);
        if (parsed.length === 0) return true;
        const cellDec = parseStrictDecimal(raw);
        if (cellDec === null) return false;
        return parsed.some((target) => compareDecimalStrings(cellDec, target) === 0);
    }
    if (op === 'between') {
        const from = val !== null && val !== undefined && val !== '' ? parseStrictDecimal(String(val)) : null;
        const to = valTo !== null && valTo !== undefined && valTo !== '' ? parseStrictDecimal(String(valTo)) : null;
        if ((val !== null && val !== undefined && val !== '' && from === null)
            || (valTo !== null && valTo !== undefined && valTo !== '' && to === null)
            || (from === null && to === null)) {
            return true;
        }
        const cellDec = parseStrictDecimal(raw);
        if (cellDec === null) return false;
        if (from !== null && compareDecimalStrings(cellDec, from) < 0) return false;
        if (to !== null && compareDecimalStrings(cellDec, to) > 0) return false;
        return true;
    }
    if (val === null || val === undefined || val === '') return true;
    const target = parseStrictDecimal(String(val));
    if (target === null) return true;
    const cellDec = parseStrictDecimal(raw);
    if (cellDec === null) return false;
    const cmp = compareDecimalStrings(cellDec, target);
    if (op === 'eq') return cmp === 0;
    if (op === 'neq') return cmp !== 0;
    if (op === 'gt') return cmp > 0;
    if (op === 'gte') return cmp >= 0;
    if (op === 'lt') return cmp < 0;
    if (op === 'lte') return cmp <= 0;
    return true;
}

function matchDate(raw, op, val, valTo, values) {
    if (op === 'in') {
        const parsed = normalizeInValues(values).map(parseStrictDate).filter((v) => v !== null);
        if (parsed.length === 0) return true;
        const cellDate = parseStrictDate(String(raw ?? ''));
        return cellDate !== null && parsed.includes(cellDate);
    }
    if (op === 'between') {
        const from = val !== null && val !== undefined && val !== '' ? parseStrictDate(String(val)) : null;
        const to = valTo !== null && valTo !== undefined && valTo !== '' ? parseStrictDate(String(valTo)) : null;
        if ((val !== null && val !== undefined && val !== '' && from === null)
            || (valTo !== null && valTo !== undefined && valTo !== '' && to === null)
            || (from === null && to === null)) {
            return true;
        }
        const cellDate = parseStrictDate(String(raw ?? ''));
        if (cellDate === null) return false;
        if (from !== null && cellDate < from) return false;
        if (to !== null && cellDate > to) return false;
        return true;
    }
    if (val === null || val === undefined || val === '') return true;
    const target = parseStrictDate(String(val));
    if (target === null) return true;
    const cellDate = parseStrictDate(String(raw ?? ''));
    if (cellDate === null) return false;
    if (op === 'eq') return cellDate === target;
    if (op === 'neq') return cellDate !== target;
    if (op === 'gt') return cellDate > target;
    if (op === 'gte') return cellDate >= target;
    if (op === 'lt') return cellDate < target;
    if (op === 'lte') return cellDate <= target;
    return true;
}

function matchDateTime(raw, op, val, valTo, businessTimezone) {
    if (op === 'between') {
        const from = val !== null && val !== undefined && val !== '' ? parseDateTimeInput(String(val), businessTimezone) : null;
        const to = valTo !== null && valTo !== undefined && valTo !== '' ? parseDateTimeInput(String(valTo), businessTimezone) : null;
        if ((val !== null && val !== undefined && val !== '' && from === null)
            || (valTo !== null && valTo !== undefined && valTo !== '' && to === null)
            || (from === null && to === null)) {
            return true;
        }
        const cellMs = parseRowDateTimeMs(raw, businessTimezone);
        if (cellMs === null) return false;
        if (from !== null && cellMs < from.startMs) return false;
        if (to !== null) {
            if (to.isDay) {
                if (cellMs >= to.nextStartMs) return false;
            } else if (cellMs > to.startMs) {
                return false;
            }
        }
        return true;
    }
    if (val === null || val === undefined || val === '') return true;
    const parsed = parseDateTimeInput(String(val), businessTimezone);
    if (parsed === null) return true;
    const cellMs = parseRowDateTimeMs(raw, businessTimezone);
    if (cellMs === null) return false;
    if (parsed.isDay) {
        if (op === 'eq') return cellMs >= parsed.startMs && cellMs < parsed.nextStartMs;
        if (op === 'neq') return cellMs < parsed.startMs || cellMs >= parsed.nextStartMs;
        if (op === 'gt') return cellMs >= parsed.nextStartMs;
        if (op === 'gte') return cellMs >= parsed.startMs;
        if (op === 'lt') return cellMs < parsed.startMs;
        if (op === 'lte') return cellMs < parsed.nextStartMs;
        return true;
    }
    if (op === 'eq') return cellMs === parsed.startMs;
    if (op === 'neq') return cellMs !== parsed.startMs;
    if (op === 'gt') return cellMs > parsed.startMs;
    if (op === 'gte') return cellMs >= parsed.startMs;
    if (op === 'lt') return cellMs < parsed.startMs;
    if (op === 'lte') return cellMs <= parsed.startMs;
    return true;
}

function matchEnum(raw, op, val, values, colMeta) {
    const allowed = Array.isArray(colMeta?.allowedValues) && colMeta.allowedValues.length > 0
        ? new Set(colMeta.allowedValues.map(String))
        : null;
    if (op === 'in') {
        const list = normalizeInValues(values).filter((v) => !allowed || allowed.has(v));
        if (list.length === 0) return true;
        if (raw === null || raw === undefined) return false;
        const normCell = normalizeExactText(String(raw));
        return list.some((item) => normalizeExactText(item) === normCell);
    }
    if (val === null || val === undefined || val === '') return true;
    if (allowed && !allowed.has(String(val))) return true;
    if (raw === null || raw === undefined) return false;
    if (op === 'eq') return normalizeExactText(String(raw)) === normalizeExactText(String(val));
    if (op === 'neq') return normalizeExactText(String(raw)) !== normalizeExactText(String(val));
    return true;
}

function matchBoolean(raw, op, val) {
    if (val === null || val === undefined || val === '') return true;
    const target = parseStrictBoolean(val);
    if (target === null) return true;
    const cellBool = parseStrictBoolean(raw);
    if (cellBool === null) return false;
    if (op === 'eq') return cellBool === target;
    if (op === 'neq') return cellBool !== target;
    return true;
}

/**
 * Evaluate a single `GridFilterCriterion` against one cell's `raw` value.
 */
export function matchesCriterion(raw, criterion, colMeta = {}, { businessTimezone = DEFAULT_BUSINESS_TZ } = {}) {
    if (!criterion || typeof criterion !== 'object') return true;
    const op = String(criterion.op || '');
    if (!op) return true;

    const colType = resolveLocalColumnType(colMeta);

    if (op === 'empty') {
        if (raw === null || raw === undefined) return true;
        if (colType === 'text') return typeof raw === 'string' && raw.trim() === '';
        return raw === '';
    }
    if (op === 'not_empty') {
        if (raw === null || raw === undefined) return false;
        if (colType === 'text') return !(typeof raw === 'string' && raw.trim() === '');
        return raw !== '';
    }

    const val = criterion.val ?? null;
    const valTo = criterion.val_to ?? criterion.valTo ?? null;
    const values = criterion.values ?? [];

    if (colType === 'number') return matchNumber(raw, op, val, valTo, values);
    if (colType === 'date') return matchDate(raw, op, val, valTo, values);
    if (colType === 'datetime') return matchDateTime(raw, op, val, valTo, businessTimezone);
    if (colType === 'enum') return matchEnum(raw, op, val, values, colMeta);
    if (colType === 'boolean') return matchBoolean(raw, op, val);
    return matchText(raw, op, val, values);
}

/**
 * Global search across all columns with `searchable === true` (literal `contains` on `cell.raw`).
 */
export function matchesGlobalSearch(row, search, columns = []) {
    const trimmed = typeof search === 'string' ? search.trim() : '';
    if (!trimmed) return true;
    const searchableKeys = columns
        .filter((col) => col && col.searchable === true)
        .map((col) => String(col.field || col.colId || ''))
        .filter(Boolean);
    if (searchableKeys.length === 0) return true;
    const needle = normalizeLocalText(trimmed);
    return searchableKeys.some((key) => {
        const raw = getRawCellValue(row, key);
        if (raw === null || raw === undefined) return false;
        return normalizeLocalText(String(raw)).includes(needle);
    });
}

export function filterLocalRows(rows = [], {
    search = '',
    filters = {},
    columns = [],
    columnMetaMap = {},
    businessTimezone = DEFAULT_BUSINESS_TZ,
} = {}) {
    if (!Array.isArray(rows) || rows.length === 0) return [];
    const activeEntries = Object.entries(filters || {}).filter(([key, crit]) => key && crit && typeof crit === 'object');
    const trimmedSearch = typeof search === 'string' ? search.trim() : '';
    if (!trimmedSearch && activeEntries.length === 0) return rows.slice();

    return rows.filter((row) => {
        if (trimmedSearch && !matchesGlobalSearch(row, trimmedSearch, columns)) return false;
        for (const [colKey, criterion] of activeEntries) {
            const colMeta = columnMetaMap[colKey] || {};
            if (colMeta.filter === false && colMeta.filterable === false) continue;
            const raw = getRawCellValue(row, colKey);
            if (!matchesCriterion(raw, criterion, colMeta, { businessTimezone })) return false;
        }
        return true;
    });
}

function compareValuesForSort(aRaw, bRaw, colType, { locale, businessTimezone }) {
    const aNull = aRaw === null || aRaw === undefined || (colType !== 'text' && aRaw === '');
    const bNull = bRaw === null || bRaw === undefined || (colType !== 'text' && bRaw === '');
    if (aNull && bNull) return 0;
    if (aNull) return -1; // MySQL: NULLs sort first when ASC, last when DESC
    if (bNull) return 1;

    if (colType === 'number') {
        const da = parseStrictDecimal(aRaw);
        const db = parseStrictDecimal(bRaw);
        if (da === null && db === null) return 0;
        if (da === null) return -1;
        if (db === null) return 1;
        return compareDecimalStrings(da, db);
    }

    if (colType === 'date') {
        const da = parseStrictDate(String(aRaw));
        const db = parseStrictDate(String(bRaw));
        if (da === null && db === null) return 0;
        if (da === null) return -1;
        if (db === null) return 1;
        return da < db ? -1 : (da > db ? 1 : 0);
    }

    if (colType === 'datetime') {
        const ma = parseRowDateTimeMs(aRaw, businessTimezone);
        const mb = parseRowDateTimeMs(bRaw, businessTimezone);
        if (ma === null && mb === null) return 0;
        if (ma === null) return -1;
        if (mb === null) return 1;
        return ma < mb ? -1 : (ma > mb ? 1 : 0);
    }

    if (colType === 'boolean') {
        const ba = parseStrictBoolean(aRaw);
        const bb = parseStrictBoolean(bRaw);
        if (ba === bb) return 0;
        if (ba === null) return -1;
        if (bb === null) return 1;
        return ba ? 1 : -1;
    }

    return getCollator(locale).compare(String(aRaw), String(bRaw));
}

/**
 * Stable multi-column sort (up to 3 keys), preserving SSR order on ties.
 */
export function sortLocalRows(rows = [], sortSpecs = [], {
    columnMetaMap = {},
    locale = 'en',
    businessTimezone = DEFAULT_BUSINESS_TZ,
} = {}) {
    if (!Array.isArray(rows) || rows.length <= 1) return Array.isArray(rows) ? rows.slice() : [];
    const specs = Array.isArray(sortSpecs)
        ? sortSpecs
            .filter((entry) => entry && typeof entry.col === 'string' && (entry.dir === 'asc' || entry.dir === 'desc'))
            .slice(0, MAX_LOCAL_SORT_COLUMNS)
        : [];
    if (specs.length === 0) return rows.slice();

    const decorated = rows.map((row, index) => ({ row, index }));
    decorated.sort((left, right) => {
        for (const { col, dir } of specs) {
            const colMeta = columnMetaMap[col] || {};
            const colType = resolveLocalColumnType(colMeta);
            const cmp = compareValuesForSort(
                getRawCellValue(left.row, col),
                getRawCellValue(right.row, col),
                colType,
                { locale, businessTimezone },
            );
            if (cmp !== 0) return dir === 'desc' ? -cmp : cmp;
        }
        return left.index - right.index;
    });
    return decorated.map((item) => item.row);
}

export function filterAndSortLocalRows(rows = [], options = {}) {
    const filtered = filterLocalRows(rows, options);
    return sortLocalRows(filtered, options.sort || [], options);
}
