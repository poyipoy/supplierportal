/**
 * Copy support for ADASI AG Grid (Community has no clipboard module):
 *
 * - Text inside a cell can be selected with the mouse (`enableCellTextSelection`) and copied natively.
 * - Ctrl/Cmd+C on the focused cell copies the primary text shown in that cell (e.g. a PO number),
 *   unless the user already selected text, in which case the browser keeps its native behaviour.
 * - Ctrl/Cmd+Shift+C and the Actions menu copy the checked rows as TSV (header row + visible
 *   columns, displayed values) ready to paste into a spreadsheet.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { resolveCellPayload } from './adasi-ag-renderers.js';

export const COPY_SKIP_COL_IDS = new Set(['ag-Grid-SelectionColumn', '__drill', 'actions']);

const EMPTY_PLACEHOLDER = '—';
const FORMULA_START = /^[=+\-@]/;
const PLAIN_NUMBER = /^[+-]?[\d.,\s]+%?$/;
const FIELD_SELECTOR = 'input, textarea, select, [contenteditable="true"], [role="combobox"]';

/** Collapse a displayed value into a single line; the "no value" placeholder becomes empty. */
function normalizeDisplayText(value) {
    const text = String(value ?? '').replace(/\s+/g, ' ').trim();
    return text === EMPTY_PLACEHOLDER ? '' : text;
}

/**
 * Spreadsheet apps evaluate pasted text that starts with `=`, `+`, `-` or `@`; prefix a quote
 * unless the value is a plain (possibly negative) number.
 */
export function neutralizeSpreadsheetFormula(text) {
    const value = String(text ?? '');
    return FORMULA_START.test(value) && !PLAIN_NUMBER.test(value) ? `'${value}` : value;
}

/** Primary displayed text of an AG Grid cell element (subtitle of stacked cells excluded). */
export function readCellCopyText(cellEl) {
    if (!cellEl) return '';
    const primary = cellEl.querySelector?.('.ui-ag-cell__primary');
    if (primary) return normalizeDisplayText(primary.textContent);
    const full = String(cellEl.textContent ?? '');
    const subtitle = String(cellEl.querySelector?.('.ui-ag-cell__subtitle')?.textContent ?? '');
    return normalizeDisplayText(subtitle && full.endsWith(subtitle) ? full.slice(0, -subtitle.length) : full);
}

/** True while the user has a non-collapsed text selection (e.g. after dragging over a cell). */
export function hasActiveTextSelection(win) {
    const selection = win?.getSelection?.();
    if (!selection) return false;
    return selection.isCollapsed === false && String(selection.toString?.() ?? '') !== '';
}

function displayedValue(row, field) {
    const payload = resolveCellPayload({ data: row }, field);
    if (payload === null || payload === undefined) return '';
    if (typeof payload !== 'object') return normalizeDisplayText(payload);
    const value = payload.formatted ?? payload.label ?? payload.raw ?? '';
    return normalizeDisplayText(Array.isArray(value) ? value.join(', ') : value);
}

/** TSV (header + rows) of the given grid rows for `columns` = [{ field, header }]. */
export function buildSelectedRowsTsv({ columns = [], rows = [] } = {}) {
    if (!Array.isArray(columns) || columns.length === 0 || !Array.isArray(rows) || rows.length === 0) return '';
    const line = (values) => values.map((value) => neutralizeSpreadsheetFormula(value)).join('\t');
    const lines = [line(columns.map((col) => normalizeDisplayText(col.header || col.field)))];
    for (const row of rows) {
        lines.push(line(columns.map((col) => displayedValue(row, col.field))));
    }
    return lines.join('\r\n');
}

function visibleCopyColumns(gridApi) {
    const columns = [];
    for (const col of gridApi?.getAllDisplayedColumns?.() || []) {
        const colId = String(col?.getColId?.() || col?.colId || '');
        if (!colId || COPY_SKIP_COL_IDS.has(colId)) continue;
        const def = col?.getColDef?.() || {};
        columns.push({ field: String(def.field || colId), header: def.headerName || colId });
    }
    return columns;
}

async function writeClipboard(text, doc, win) {
    try {
        if (typeof win?.navigator?.clipboard?.writeText === 'function') {
            await win.navigator.clipboard.writeText(text);
            return true;
        }
    } catch {
        // Fall through to the legacy path (insecure context or permission denied).
    }
    const field = doc?.createElement?.('textarea');
    if (!field || typeof doc.execCommand !== 'function') return false;
    field.value = text;
    field.setAttribute('readonly', '');
    field.style.position = 'fixed';
    field.style.opacity = '0';
    doc.body?.appendChild?.(field);
    field.select?.();
    let copied = false;
    try {
        copied = Boolean(doc.execCommand('copy'));
    } catch {
        copied = false;
    }
    field.remove?.();
    return copied;
}

export function createGridCopyController({
    container, viewportEl, doc, win, i18n = {}, getGridApi, announce = () => {}, listen,
}) {
    const t = i18n?.toolbar || {};
    let selectedRows = [];

    const notify = (message, { error = false } = {}) => {
        announce(message);
        const toast = error ? win?.AdasiToast?.error : win?.AdasiToast?.success;
        if (typeof toast === 'function') toast.call(win.AdasiToast, message);
    };

    const copyText = async (text, successMessage) => {
        const ok = await writeClipboard(text, doc, win);
        notify(ok ? successMessage : (t.copy_failed || 'Could not copy to the clipboard.'), { error: !ok });
        return ok;
    };

    const copySelectedRows = async () => {
        if (selectedRows.length === 0) {
            notify(t.copy_select_rows || 'Check at least one row to copy.', { error: true });
            return false;
        }
        const tsv = buildSelectedRowsTsv({ columns: visibleCopyColumns(getGridApi?.()), rows: selectedRows });
        if (tsv === '') return false;
        const template = t.copied_rows || 'Rows copied to the clipboard: :count.';
        return copyText(tsv, template.replace(':count', String(selectedRows.length)));
    };

    listen(container, 'adasi:ag-grid:selection-change', (event) => {
        selectedRows = Array.isArray(event?.detail?.selectedRows) ? event.detail.selectedRows : [];
    });

    // Focused cell: Ctrl/Cmd+C. Native copy stays in charge of selected text and form fields.
    listen(viewportEl, 'keydown', (event) => {
        if (event.defaultPrevented || event.altKey || event.shiftKey || !(event.ctrlKey || event.metaKey)) return;
        if (String(event.key || '').toLowerCase() !== 'c') return;
        const cellEl = event.target;
        if (!cellEl?.classList?.contains?.('ag-cell') || cellEl.classList.contains('ag-cell-inline-editing')) return;
        if (hasActiveTextSelection(win)) return;
        const text = readCellCopyText(cellEl);
        if (text === '') return;
        event.preventDefault();
        void copyText(text, t.copied_cell || 'Copied to the clipboard.');
    });

    // Checked rows: Ctrl/Cmd+Shift+C anywhere inside this grid outside form fields.
    listen(container, 'keydown', (event) => {
        if (event.defaultPrevented || event.altKey || !event.shiftKey || !(event.ctrlKey || event.metaKey)) return;
        if (String(event.key || '').toLowerCase() !== 'c') return;
        if (event.target?.closest?.(FIELD_SELECTOR) || event.target?.isContentEditable) return;
        event.preventDefault();
        void copySelectedRows();
    });

    return Object.freeze({ copySelectedRows });
}
