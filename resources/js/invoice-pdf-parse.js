/**
 * Finds the values a supplier types into the local invoice form in the text of an invoice PDF.
 * Pure functions: no DOM, no pdf.js. Text comes as pages of `{ str, x, y, width, height }` items with
 * `y` growing downward. Every result is a suggestion, so anything that can be read two ways is left out.
 */

const FIELDS = ['invoiceNumber', 'invoiceDate', 'dpp', 'vat', 'taxInvoiceNumber'];
// A tax invoice repeats these; its own number, date and tax base belong to a different document.
const TAX_DOCUMENT_FIELDS = ['vat', 'taxInvoiceNumber'];

// A hostile PDF can carry millions of characters; none of this is needed to find five values.
const MAX_ITEMS_PER_PAGE = 3000;
const MAX_TEXT_LENGTH = 300;
const MAX_CANDIDATES = 20;

const MONTHS = new Map(Object.entries({
    jan: 1, januari: 1, january: 1, feb: 2, februari: 2, february: 2, mar: 3, maret: 3, march: 3,
    apr: 4, april: 4, mei: 5, may: 5, jun: 6, juni: 6, june: 6, jul: 7, juli: 7, july: 7,
    agu: 8, agt: 8, ags: 8, agustus: 8, aug: 8, august: 8, sep: 9, sept: 9, september: 9,
    okt: 10, oktober: 10, oct: 10, october: 10, nov: 11, november: 11, nopember: 11,
    des: 12, desember: 12, dec: 12, december: 12,
}));

const NUMBER_LABELS = [
    /^(?:invoice\s*(?:no\.?|number|num\.?|nomor|#)|inv\.?\s*(?:no\.?|number|#))(?![a-z])/i,
    /^(?:nomor|nomer|no\.?)\s*(?:invoice|inv\.?|faktur\s+penjualan|tagihan)(?![a-z])/i,
    /^invoice(?=\s*[:#])/i,
];
const DATE_LABELS = [
    /^(?:invoice\s*date|inv\.?\s*date|date\s+of\s+invoice|(?:tanggal|tgl\.?)\s*(?:invoice|inv\.?|faktur(?!\s*pajak)(?:\s+penjualan)?|tagihan))(?![a-z])/i,
];
// Used only when no label names the invoice.
const PLAIN_DATE_LABELS = [/^(?:date|tanggal|tgl\.?)(?=\s*(?:[:(/]|$))/i];
// A plain date beside one of these belongs to another document or to a deadline.
const OTHER_DATE_OWNER = /\b(?:p\.?o\.?|purchase\s+order|surat\s+jalan|s\.?j\.?|delivery\s+(?:order|note)|d\.?[on]\.?|g\.?r\.?|goods\s+receipt|due|jatuh\s+tempo|payment|pembayaran)\b/i;
const DPP_LABELS = [/^(?:(?:total|jumlah)\s+)?(?:dpp|dasar\s+pengenaan\s+pajak|tax\s*base|taxable\s*(?:amount|base))(?![a-z])/i];
const VAT_LABELS = [/^(?:(?:total|jumlah)\s+)?(?:ppn|p\.p\.n\.?|vat|pajak\s+pertambahan\s+nilai)(?![a-z])/i];
const TAX_NUMBER_LABELS = [
    /^(?:kode\s+dan\s+)?(?:nomor|no\.?)\s*seri(?:\s*faktur(?:\s*pajak)?)?(?![a-z])/i,
    /^(?:nomor|no\.?)\s*faktur\s*pajak(?![a-z])/i,
    /^(?:faktur\s*pajak\s*(?:nomor|no\.?|number)|tax\s*invoice\s*(?:serial\s*)?(?:no\.?|number|#)|nsfp)(?![a-z])/i,
];
// The 11/12 base of a tax invoice is not the DPP of this form.
const OTHER_BASE = /nilai\s*lain|dpp\s*lain|11\s*\/\s*12/i;
// The same words as a second line of the DPP label.
const OTHER_BASE_CONTINUATION = /^(?:\(\s*(?:dpp\s*)?)?(?:nilai\s*lain|11\s*\/\s*12)/i;
// The form takes rupiah only.
const FOREIGN_CURRENCY = /\b(?:usd|eur|jpy|cny|rmb|sgd)\b|us\$|[$¥€]/i;
const SCALE_WORD = /^\s*(?:juta|jt|ribu|rb|miliar|milyar|billion|million|thousand)\b/i;
const AMOUNT_LIKE = /^(?:(?:rp\.?|idr) ?)?(?=(?:[.,]?\d){4})\d[\d.,]*(?: ?[,.]-)?$/i;
// How far a label's block reaches, in label heights, and how many rows of its column can betray line items.
const BLOCK_HEIGHTS = 3.5;
const COLUMN_ROWS = 6;
const FILLER = /^(?::|=|-|rp\.?|idr)$/i;
const FORMATTED_TAX_NUMBER = /(?<![\d.])(\d{3}\.\d{3}-\d{2}\.\d{8}|\d{2}\.\d{2}\.\d{2}\.\d{11})(?!\d)/g;

export function extractCandidates(pages) {
    const found = Object.fromEntries(FIELDS.map((field) => [field, []]));
    const lines = buildLines(pages);
    const context = documentContext(lines);
    const plainDates = [];

    const add = (list, candidate) => {
        if (candidate && list.length < MAX_CANDIDATES) list.push(candidate);
    };

    lines.forEach((line, lineIndex) => {
        const monthFirstHint = /\bmm\s*[/.-]\s*dd\b/i.test(line.text);

        line.cells.forEach((cell, cellIndex) => {
            const collect = (labels, list, read, options = {}) => {
                const label = labels.map((pattern) => pattern.exec(cell.text)).find(Boolean);
                if (!label) return;
                const { rest, currency } = afterLabel(cell.text.slice(label[0].length), options.percent);
                add(list, findValue(lines, lineIndex, cellIndex, rest, read, { ...options, currency }));
            };

            collect(NUMBER_LABELS, found.invoiceNumber, readInvoiceNumber);
            if (!monthFirstHint) {
                collect(DATE_LABELS, found.invoiceDate, (text) => readDate(text, context));
                if (!namesAnotherDate(lines, lineIndex, cell)) {
                    collect(PLAIN_DATE_LABELS, plainDates, (text) => readDate(text, context), { noUnder: true });
                }
            }
            const otherBase = OTHER_BASE.test(`${cell.text} ${line.cells[cellIndex + 1]?.text ?? ''}`)
                || [lineIndex - 1, lineIndex + 1].some((index) => inBlock(lines, lineIndex, index, cell)
                    && lines[index].cells.some((other) => OTHER_BASE_CONTINUATION.test(other.text)));
            if (!otherBase) {
                collect(DPP_LABELS, found.dpp, (text, state) => readAmount(text, state, context, 1n), { amount: true });
            }
            collect(VAT_LABELS, found.vat, (text, state) => readAmount(text, state, context, 0n), { amount: true, percent: true });
            collect(TAX_NUMBER_LABELS, found.taxInvoiceNumber, readTaxNumber);

            for (const match of cell.text.matchAll(FORMATTED_TAX_NUMBER)) {
                add(found.taxInvoiceNumber, readTaxNumber(match[1]));
            }
        });
    });

    if (found.invoiceDate.length === 0) found.invoiceDate = plainDates;

    return found;
}

/** One suggestion per field, or null when the documents name none or more than one value. */
export function resolveSuggestions(...sets) {
    const all = (field) => sets.flatMap((set) => set?.[field] ?? []);
    const result = Object.fromEntries(FIELDS.map((field) => {
        const candidates = all(field);
        const distinct = new Set(candidates.map((candidate) => candidate.value));
        return [field, distinct.size === 1 ? candidates[0] : null];
    }));

    // A VAT of 12% of the "DPP" shows that base to be the 11/12 one. The portal has no 12% scheme.
    if (result.dpp && all('vat').some((vat) => isTwelvePercent(vat.value, result.dpp.value))) result.dpp = null;

    return result;
}

/** Within one rupiah, in integers. */
function isTwelvePercent(vat, base) {
    const difference = toCents(vat) * 100n - toCents(base) * 12n;

    return difference <= 10000n && difference >= -10000n;
}

export function candidatesFor(source, pages) {
    const candidates = extractCandidates(pages);
    return source === 'tax'
        ? Object.fromEntries(TAX_DOCUMENT_FIELDS.map((field) => [field, candidates[field]]))
        : candidates;
}

export function suggestFromDocuments({ invoice = null, tax = null } = {}) {
    return resolveSuggestions(
        invoice ? candidatesFor('invoice', invoice) : null,
        tax ? candidatesFor('tax', tax) : null,
    );
}

export function parseInvoicePdf(pages) {
    return resolveSuggestions(extractCandidates(pages));
}

/** The number InvoiceFilenameParser derives from a file name, or null when the name sets none. */
export function numberRequiredByFileName(fileName) {
    let base = String(fileName ?? '').replace(/\.[^.]*$/, '').trim();
    if (base === '') return null;
    const cleaned = base.replace(/[-_]?(page|p|part|hal|halaman)[-_]?\d+$/i, '').replace(/\s*\(\d+\)$/, '').trim();
    if (cleaned !== '') base = cleaned;

    return /^invoice_\d+$/i.test(base) ? null : base;
}

/**
 * The digits InvoiceFilenameParser::parseTaxInvoiceNumber() takes from a file name, or null when it accepts
 * any typed number. A name without 16 or 17 digits is refused by the server, so it never equals a number.
 */
export function digitsRequiredByTaxFileName(fileName) {
    const base = String(fileName ?? '').replace(/\.[^.]*$/, '').trim();

    return /^tax_invoice_\d+$/i.test(base) ? null : base.replace(/\D/g, '');
}

/** Cents of a plain decimal string such as a number input holds, or null. Never goes through a float. */
export function toCents(value) {
    const match = /^(\d+)(?:\.(\d{1,2}))?$/.exec(String(value ?? '').trim());
    return match ? BigInt(match[1]) * 100n + BigInt((match[2] ?? '').padEnd(2, '0')) : null;
}

export function formatRupiah(value) {
    const [integer, fraction] = String(value).split('.');
    const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    return `Rp ${grouped}${fraction === undefined ? '' : `,${fraction.padEnd(2, '0')}`}`;
}

/* Layout */

function buildLines(pages) {
    return (Array.isArray(pages) ? pages : []).flatMap((items) => {
        const usable = (Array.isArray(items) ? items : [])
            .slice(0, MAX_ITEMS_PER_PAGE)
            .filter((item) => typeof item?.str === 'string' && Number.isFinite(item.x) && Number.isFinite(item.y))
            .map((item) => ({
                str: item.str.slice(0, MAX_TEXT_LENGTH),
                x: item.x,
                y: item.y,
                width: Number(item.width) || 0,
                height: Number(item.height) || 10,
            }))
            .filter((item) => item.str.trim() !== '')
            .sort((a, b) => a.y - b.y || a.x - b.x);

        const rows = [];
        for (const item of usable) {
            const row = rows.at(-1);
            if (row && item.y - row.y <= Math.max(2, item.height * 0.5)) row.items.push(item);
            else rows.push({ y: item.y, items: [item] });
        }

        return rows.map((row) => toLine(row));
    });
}

function toLine({ y, items }) {
    const cells = [];
    for (const item of items.sort((a, b) => a.x - b.x)) {
        const text = item.str.replace(/\s+/g, ' ').trim();
        const end = item.x + (item.width || text.length * item.height * 0.5);
        const cell = cells.at(-1);
        const gap = cell ? item.x - cell.end : 0;

        // Words sit a fraction of the font size apart; columns sit much further.
        if (cell && gap <= item.height * 0.9 && cell.text.length < MAX_TEXT_LENGTH) {
            cell.text += `${gap > item.height * 0.15 || /^\s/.test(item.str) || cell.spaced ? ' ' : ''}${text}`;
            cell.end = Math.max(cell.end, end);
            cell.spaced = /\s$/.test(item.str);
        } else {
            cells.push({ text, x: item.x, end, height: item.height, spaced: /\s$/.test(item.str) });
        }
    }

    return { y, cells, text: cells.map((cell) => cell.text).join(' ') };
}

/** Facts about the whole document that decide how a single value reads. */
function documentContext(lines) {
    const text = lines.map((line) => line.text).join('\n');
    const proves = (thousands, decimal) => new RegExp(
        `(?<![\\d.,])\\d{1,3}(?:(?:\\${thousands}\\d{3}){2,}(?!\\d)|(?:\\${thousands}\\d{3})+\\${decimal}\\d{1,2}(?!\\d))`,
    ).test(text);
    const dot = proves('.', ',');
    const comma = proves(',', '.');

    return {
        // A separator the document itself proves to group thousands, or null.
        thousands: dot === comma ? null : (dot ? '.' : ','),
        monthFirst: [...text.matchAll(/(?<!\d)(\d{1,2})([/.-])(\d{1,2})\2\d{4}(?!\d)/g)]
            .some((match) => Number(match[1]) <= 12 && Number(match[3]) > 12),
    };
}

/** What follows a label inside its own cell, without separators and format hints. */
function afterLabel(text, percent) {
    let rest = text.replace(/^\s*\/\s*[a-z. ]{1,40}?(?=\s*[:=]|$)/i, '');
    let currency = false;
    let previous = null;
    while (previous !== rest) {
        previous = rest;
        rest = rest.replace(/^[\s:=#]+/, '');
        const bracket = /^\([^)]{0,80}\)/.exec(rest);
        if (bracket) {
            currency ||= /\b(?:rp|idr)\b/i.test(bracket[0]);
            rest = rest.slice(bracket[0].length);
        }
        if (percent) rest = rest.replace(/^\d{1,2}(?:[.,]\d{1,2})?\s*%/, '');
    }

    return { rest: rest.trim(), currency };
}

/** Whether the line at `index` is near enough to the label's line, above or below, to belong to it. */
function inBlock(lines, lineIndex, index, label) {
    if (!lines[index]) return false;
    const distance = (lines[index].y - lines[lineIndex].y) * Math.sign(index - lineIndex);

    return distance > 0 && distance <= label.height * BLOCK_HEIGHTS;
}

function namesAnotherDate(lines, lineIndex, label) {
    return OTHER_DATE_OWNER.test(lines[lineIndex].text)
        || (inBlock(lines, lineIndex, lineIndex - 1, label) && OTHER_DATE_OWNER.test(lines[lineIndex - 1].text));
}

/** The value of a label: in its own cell, to its right, or under it. */
function findValue(lines, lineIndex, cellIndex, rest, read, state) {
    const line = lines[lineIndex];
    const label = line.cells[cellIndex];
    if (state.amount && FOREIGN_CURRENCY.test(label.text)) return null;
    if (rest !== '') return read(rest, state);

    let { currency } = state;
    for (const cell of line.cells.slice(cellIndex + 1)) {
        if (state.amount && FOREIGN_CURRENCY.test(cell.text)) return null;
        if (FILLER.test(cell.text)) {
            currency ||= /rp|idr/i.test(cell.text);
            continue;
        }
        // A colon aligned in its own column sits close enough to the value to join its cell.
        const value = read(cell.text.replace(/^[\s:=]+/, ''), { ...state, currency });
        if (value) return value;
        break;
    }
    if (state.noUnder) return null;

    const under = (index) => lines[index]?.cells.find(
        (cell) => (cell.x < label.end && cell.end > label.x) || Math.abs(cell.x - label.x) <= label.height,
    );
    for (let index = lineIndex + 1; index <= lineIndex + 2 && inBlock(lines, lineIndex, index, label); index += 1) {
        const cell = under(index);
        if (!cell) continue;
        const value = read(cell.text, { ...state, currency });
        if (!state.amount || !value) return value;
        // An amount with more amounts further down its column is a line item, not a total.
        for (let below = index + 1; below <= index + COLUMN_ROWS; below += 1) {
            if (AMOUNT_LIKE.test(under(below)?.text ?? '')) return null;
        }
        return value;
    }

    return null;
}

/* Values */

function readInvoiceNumber(text) {
    const tokens = text.replace(/ ?\/ ?/g, '/').split(' ');
    const taken = /\d/.test(tokens[0]) ? 1 : 2;
    // What follows still looks like part of the number: a cut number would be a wrong one.
    if (/[\d/\-–—]/.test(tokens[taken] ?? '')) return null;
    const value = tokens.slice(0, taken).join(' ');
    const plausible = value.length >= 3 && value.length <= 100 && /\d/.test(value)
        && /^[a-z0-9][a-z0-9./\\_ -]*$/i.test(value)
        && !/^(?:rp|idr)\b/i.test(value)
        && !/^\d{1,2}[/.-]\d{1,2}[/.-]\d{2,4}$/.test(value)
        && !/^\d{4}-\d{2}-\d{2}$/.test(value)
        && !/^\d{1,3}(?:\.\d{3})+$/.test(value);

    return plausible ? { value, raw: value } : null;
}

function readTaxNumber(text) {
    const match = /^\d[\d .-]{14,30}/.exec(text);
    const digits = match?.[0].replace(/\D/g, '') ?? '';
    let value = null;
    if (digits.length === 17) value = digits.replace(/^(\d{2})(\d{2})(\d{2})(\d{11})$/, '$1.$2.$3.$4');
    else if (digits.length === 16) value = digits.replace(/^(\d{3})(\d{3})(\d{2})(\d{8})$/, '$1.$2-$3.$4');

    return value ? { value, raw: match[0].trim() } : null;
}

function readDate(text, context) {
    const source = text.replace(/^(?:senin|selasa|rabu|kamis|jumat|sabtu|minggu|monday|tuesday|wednesday|thursday|friday|saturday|sunday),?\s*/i, '');
    let match;
    let parts = null;

    if ((match = /^(\d{4})-(\d{1,2})-(\d{1,2})(?!\d)/.exec(source))) {
        parts = [match[1], match[2], match[3]];
    } else if ((match = /^(\d{1,2}) ?([/.-]) ?(\d{1,2}) ?\2 ?(\d{4})(?!\d)/.exec(source))) {
        // Day first, as written in Indonesia, unless the document shows it writes the month first.
        const [day, month] = [Number(match[1]), Number(match[3])];
        if (day !== month && day <= 12 && context.monthFirst) return null;
        parts = [match[4], month, day];
    } else if ((match = /^(\d{1,2})(?:st|nd|rd|th)?[ ./-]{0,3}([a-z]{3,9})[ .,/-]{0,3}(\d{4})(?!\d)/i.exec(source))) {
        parts = [match[3], MONTHS.get(match[2].toLowerCase()), match[1]];
    } else if ((match = /^([a-z]{3,9})[ .-]{0,3}(\d{1,2})(?:st|nd|rd|th)?[ ,-]{1,3}(\d{4})(?!\d)/i.exec(source))) {
        parts = [match[3], MONTHS.get(match[1].toLowerCase()), match[2]];
    }
    if (!parts) return null;

    const [year, month, day] = parts.map(Number);
    const date = new Date(Date.UTC(year, month - 1, day));
    if (year < 2000 || year > 2100 || date.getUTCMonth() !== month - 1 || date.getUTCDate() !== day) return null;

    return { value: date.toISOString().slice(0, 10), raw: match[0] };
}

function readAmount(text, { currency }, context, minimumCents) {
    if (FOREIGN_CURRENCY.test(text)) return null;
    const prefix = /^(?:rp\.?|idr) ?/i.exec(text);
    const source = prefix ? text.slice(prefix[0].length) : text;
    const match = /^((?:\d{1,3}(?:[.,]\d{3})+|\d+)(?:[.,]\d{1,2})?)( ?[,.]-)?(?![\d%]|[.,]\d| ?%)/.exec(source);
    if (!match) return null;
    // More digits or a scale word after it: only part of the number was taken.
    const after = source.slice(match[0].length);
    if (/^\s*[.,']?\s*\d/.test(after) || SCALE_WORD.test(after)) return null;

    const parts = splitAmount(match[1], { rupiah: currency || Boolean(prefix), dashed: match[2]?.trim(), context });
    if (!parts) return null;

    const integer = parts[0].replace(/^0+(?=\d)/, '');
    const fraction = /^0*$/.test(parts[1]) ? '' : parts[1].padEnd(2, '0').replace(/0$/, '');
    if (integer.length > 18) return null;
    const value = fraction === '' ? integer : `${integer}.${fraction}`;

    return toCents(value) >= minimumCents ? { value, raw: match[0] } : null;
}

/** [integer digits, fraction digits], or null when the separators can be read two ways. */
function splitAmount(number, { rupiah, dashed, context }) {
    const separators = number.match(/[.,]/g) ?? [];
    // A bare short number is more likely a quantity, a line number or a year.
    if (separators.length === 0) return rupiah || dashed || number.length >= 5 ? [number, ''] : null;

    const last = separators.at(-1);
    const tail = number.slice(number.lastIndexOf(last) + 1);
    const grouped = (text, separator) => new RegExp(`^\\d{1,3}(?:\\${separator}\\d{3})+$`).test(text);

    if (new Set(separators).size === 2) {
        const head = number.slice(0, number.lastIndexOf(last));
        const thousands = last === '.' ? ',' : '.';
        return tail.length <= 2 && grouped(head, thousands) ? [head.replaceAll(thousands, ''), tail] : null;
    }
    if (separators.length > 1) return grouped(number, last) ? [number.replaceAll(last, ''), ''] : null;
    if (tail.length <= 2) return [number.slice(0, number.lastIndexOf(last)), tail];

    // One separator before three digits: thousands only when something else says so.
    const thousands = (last === '.' && (rupiah || dashed === ',-')) || context.thousands === last;
    return thousands && grouped(number, last) ? [number.replace(last, ''), ''] : null;
}
