/**
 * Infor LN "Print ..." dialog for ADASI AG Grid (Flush / Infor Unified grids).
 *
 * - Documents: every checked row exposes a server-authorized GET print action (row.actions[]); the
 *   browser fetches each PDF through its own route, middleware and policy, then pdf-lib merges them
 *   into one PDF. Nothing on the server re-implements document authorization.
 * - List report: the checked rows as displayed (formatted cell text) are POSTed to
 *   `print-preview.list-report`, which renders a monochrome A4/Letter PDF with dompdf.
 * - Output: a child tab in the same workspace session (print-preview.show) or a PDF download.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { formatTemplate, isSafeGridUrl } from './adasi-ag-dom.js';
import { resolveWorkspaceShell } from './adasi-ag-toolbar.js';
import { putPrintJob } from '../print-job-store.js';
import { openBlobPreview } from '../pdf-viewer.js';

export const MAX_PRINT_DOCUMENTS = 50;
export const MAX_PRINT_ROWS = 500;
export const MAX_PRINT_COLUMNS = 40;
const SKIP_COL_IDS = new Set(['ag-Grid-SelectionColumn', '__drill', 'actions']);
const JOB_PLACEHOLDER = 'printjobplaceholder';

export const BUILT_IN_PRINT_DEFAULTS = Object.freeze({
    device: 'preview',
    print_as: 'list',
    paper: 'a4',
    orientation: 'portrait',
    sort_by: '',
    sort_direction: 'asc',
    columns: 'visible',
    header_text: false,
    lines: true,
});

/** Laravel `trans_choice` subset: `{n} text|[a,b] text|[a,*] text`. */
export function choiceTemplate(template, count) {
    const segments = String(template || '').split('|');
    for (const segment of segments) {
        const exact = segment.match(/^\s*\{(\d+)\}\s*(.*)$/s);
        if (exact && Number(exact[1]) === count) return exact[2];
        const range = segment.match(/^\s*\[(\d+),(\d+|\*)\]\s*(.*)$/s);
        if (range && count >= Number(range[1]) && (range[2] === '*' || count <= Number(range[2]))) return range[3];
    }
    return segments[segments.length - 1].replace(/^\s*(\{\d+\}|\[\d+,(\d+|\*)\])\s*/, '');
}

export function isSameOriginUrl(url, win) {
    try {
        return new URL(url, win.location.href).origin === win.location.origin;
    } catch {
        return false;
    }
}

/** First server-authorized GET print action URL per row (same origin only). */
export function resolvePrintableDocuments(rows, { classify, drillKey = null, win } = {}) {
    const urls = (Array.isArray(rows) ? rows : []).map((row) => {
        const action = (classify?.(row, { drillKey })?.printActions || [])
            .find((a) => String(a.method || 'GET').toUpperCase() === 'GET' && isSafeGridUrl(a.url) && isSameOriginUrl(a.url, win));
        return action ? action.url : null;
    });
    const available = urls.filter(Boolean);
    return { urls, all: urls.length > 0 && available.length === urls.length, any: available.length > 0 };
}

export function cellText(row, field) {
    const cell = row?.cells?.[field];
    if (cell && typeof cell === 'object') {
        const main = cell.formatted ?? cell.label ?? (Array.isArray(cell.raw) ? cell.raw.join(', ') : cell.raw) ?? '';
        const subtitle = typeof cell.subtitle === 'string' && cell.subtitle.trim() !== '' ? `\n${cell.subtitle.trim()}` : '';
        return `${String(main)}${subtitle}`.slice(0, 1000);
    }
    const plain = cell ?? row?.[field];
    return plain === null || plain === undefined || typeof plain === 'object' ? '' : String(plain).slice(0, 1000);
}

function sortValue(row, field) {
    const cell = row?.cells?.[field];
    const raw = cell && typeof cell === 'object' ? (cell.raw ?? cell.formatted) : (cell ?? row?.[field]);
    return raw === null || raw === undefined ? '' : raw;
}

export function sortPrintRows(rows, field, direction = 'asc') {
    const list = Array.isArray(rows) ? [...rows] : [];
    if (!field) return list;
    const sign = direction === 'desc' ? -1 : 1;
    return list.sort((a, b) => {
        const va = sortValue(a, field);
        const vb = sortValue(b, field);
        const na = Number(va);
        const nb = Number(vb);
        if (va !== '' && vb !== '' && Number.isFinite(na) && Number.isFinite(nb)) return (na - nb) * sign;
        return String(va).localeCompare(String(vb), undefined, { numeric: true, sensitivity: 'base' }) * sign;
    });
}

/** Printable data columns (visible or all) in display order, without checkbox/drill/actions. */
export function printableColumns(gridApi, which = 'visible') {
    const cols = which === 'all' ? (gridApi?.getColumns?.() || []) : (gridApi?.getAllDisplayedColumns?.() || []);
    return cols.map((col) => {
        const id = String(col?.getColId?.() || '');
        const def = col?.getColDef?.() || {};
        const field = String(def.field || id);
        const cellClass = Array.isArray(def.cellClass) ? def.cellClass.join(' ') : String(def.cellClass || '');
        return {
            id,
            field,
            label: String(def.headerName || '').trim(),
            align: cellClass.includes('ui-ag-cell--numeric') ? 'right' : 'left',
        };
    }).filter((col) => col.id && !SKIP_COL_IDS.has(col.id) && col.field && col.label !== '').slice(0, MAX_PRINT_COLUMNS);
}

export function buildListReportPayload({ rows, columns, options, title }) {
    const ordered = sortPrintRows(rows, options.sort_by, options.sort_direction).slice(0, MAX_PRINT_ROWS);
    return {
        title: String(title || '').slice(0, 150),
        paper: options.paper,
        orientation: options.orientation,
        header_text: options.header_text ? String(options.header_text_value || '').slice(0, 2000) : null,
        lines: Boolean(options.lines),
        columns: columns.map((col) => ({ label: col.label.slice(0, 120), align: col.align })),
        rows: ordered.map((row) => columns.map((col) => cellText(row, col.field))),
    };
}

export async function mergePdfDocuments(buffers, { title = '' } = {}, loadPdfLib = () => import('pdf-lib')) {
    if (buffers.length === 1) return new Uint8Array(buffers[0]);
    const { PDFDocument } = await loadPdfLib();
    const merged = await PDFDocument.create();
    for (const buffer of buffers) {
        const source = await PDFDocument.load(buffer, { ignoreEncryption: true });
        const pages = await merged.copyPages(source, source.getPageIndices());
        pages.forEach((page) => merged.addPage(page));
    }
    if (title) merged.setTitle(title);
    return merged.save();
}

function csrfToken(doc) {
    return doc?.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.('content')?.trim() || '';
}

function isPdfResponse(response) {
    return String(response.headers?.get?.('content-type') || '').toLowerCase().includes('application/pdf');
}

function slugify(value) {
    return String(value || 'print').normalize('NFKD').replace(/[^\w\s-]/g, '').trim().replace(/[\s_]+/g, '-').toLowerCase().slice(0, 80) || 'print';
}

export function createGridPrintController({
    container, gridId, config, i18n = {}, doc, win, getGridApi = () => null, classify = null, drillKey = null,
    fetchImpl = null, announce = () => {}, listen,
}) {
    const dialog = doc?.getElementById?.(`${gridId}-print`);
    if (!dialog || !config?.listReportUrl || !config?.previewUrl) return null;

    const t = i18n?.print_dialog || {};
    const doFetch = fetchImpl || win.fetch?.bind(win);
    const q = (selector) => dialog.querySelector(selector);
    const field = (name) => dialog.querySelector(`[data-print-field="${name}"]`);
    const radios = Array.from(dialog.querySelectorAll('[data-print-field="print_as"]'));
    const commandBtns = Array.from(dialog.querySelectorAll('[data-print-action]'));
    const statusEl = q('[data-print-status]');
    const summaryEl = q('[data-print-summary]');
    const noteEl = q('[data-print-as-note]');
    const listOptionsEl = q('[data-print-list-options]');
    const headerFieldEl = q('[data-print-header-text-field]');
    const headerTextEl = q('[data-print-header-text]');
    const helpEl = q('[data-print-help]');
    const helpToggle = q('[data-print-help-toggle]');
    const whereEl = q('[data-print-device-where]');
    const commentEl = q('[data-print-device-comment]');
    const deviceStatusEl = q('[data-print-device-status]');
    const baseTitle = dialog.dataset.printTitle || '';

    let rows = [];
    let documents = { urls: [], all: false, any: false };
    let busy = false;
    let savedDefaults;

    const setStatus = (message) => { if (statusEl) statusEl.textContent = message || ''; };

    const readOptions = () => ({
        device: field('device')?.value === 'download' ? 'download' : 'preview',
        print_as: radios.find((r) => r.checked)?.value === 'document' && documents.all ? 'document' : 'list',
        paper: field('paper')?.value || 'a4',
        orientation: field('orientation')?.value || 'portrait',
        sort_by: field('sort_by')?.value || '',
        sort_direction: field('sort_direction')?.value || 'asc',
        columns: field('columns')?.value || 'visible',
        header_text: Boolean(field('header_text')?.checked),
        lines: Boolean(field('lines')?.checked),
        header_text_value: headerTextEl?.value || '',
    });

    const syncDevice = () => {
        const device = field('device')?.value === 'download' ? 'download' : 'preview';
        if (whereEl) whereEl.textContent = whereEl.dataset[device] || '';
        if (commentEl) commentEl.textContent = commentEl.dataset[device] || '';
    };

    const syncHeaderText = () => {
        const on = Boolean(field('header_text')?.checked);
        field('header_text')?.setAttribute('aria-expanded', on ? 'true' : 'false');
        if (headerFieldEl) headerFieldEl.hidden = !on;
    };

    const syncPrintAs = () => {
        const docRadio = radios.find((r) => r.value === 'document');
        if (docRadio) docRadio.disabled = !documents.all;
        if (!documents.all) {
            const listRadio = radios.find((r) => r.value === 'list');
            if (listRadio) listRadio.checked = true;
        }
        const isDocument = readOptions().print_as === 'document';
        listOptionsEl?.querySelectorAll?.('input, select, textarea')?.forEach?.((el) => { el.disabled = isDocument; });
        if (noteEl) {
            const message = isDocument ? noteEl.dataset.fixed : (documents.any && !documents.all ? noteEl.dataset.partial : '');
            noteEl.textContent = message || '';
            noteEl.hidden = !message;
        }
    };

    const fillSortOptions = () => {
        const select = field('sort_by');
        if (!select) return;
        const current = select.value;
        Array.from(select.options).slice(1).forEach((opt) => opt.remove());
        for (const col of printableColumns(getGridApi(), 'all')) {
            const opt = doc.createElement('option');
            opt.value = col.field;
            opt.textContent = col.label;
            select.appendChild(opt);
        }
        select.value = Array.from(select.options).some((o) => o.value === current) ? current : '';
    };

    const applyOptions = (values) => {
        const merged = { ...BUILT_IN_PRINT_DEFAULTS, ...(values || {}) };
        for (const name of ['device', 'paper', 'orientation', 'sort_direction', 'columns']) {
            const el = field(name);
            if (el && Array.from(el.options).some((o) => o.value === merged[name])) el.value = merged[name];
        }
        const sortEl = field('sort_by');
        if (sortEl) sortEl.value = Array.from(sortEl.options).some((o) => o.value === merged.sort_by) ? merged.sort_by : '';
        radios.forEach((r) => { r.checked = r.value === merged.print_as; });
        if (field('header_text')) field('header_text').checked = Boolean(merged.header_text);
        if (field('lines')) field('lines').checked = Boolean(merged.lines);
        syncDevice();
        syncHeaderText();
        syncPrintAs();
    };

    const requestJson = async (method, body = null) => {
        if (!config.defaultsUrl || typeof doFetch !== 'function') throw new Error('unavailable');
        const response = await doFetch(config.defaultsUrl, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(method === 'GET' ? {} : { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken(doc) }),
            },
            body: body ? JSON.stringify(body) : undefined,
        });
        if (!response.ok) throw new Error(`HTTP ${response.status}`);
        return response.json();
    };

    const loadDefaults = async () => {
        try {
            const json = await requestJson('GET');
            savedDefaults = json?.defaults || null;
        } catch {
            savedDefaults = null;
        }
        return savedDefaults;
    };

    const runDefaultsCommand = async (command) => {
        const toast = win.AdasiToast;
        try {
            if (command === 'save') {
                const { header_text_value: _ignored, ...values } = readOptions();
                const json = await requestJson('PUT', values);
                savedDefaults = json?.defaults || null;
                toast?.success?.(t.defaults_saved);
            } else if (command === 'clear') {
                await requestJson('DELETE');
                savedDefaults = null;
                applyOptions(BUILT_IN_PRINT_DEFAULTS);
                toast?.success?.(t.defaults_cleared);
            } else {
                applyOptions(await loadDefaults());
                toast?.info?.(t.defaults_loaded);
            }
        } catch {
            toast?.error?.(t.defaults_failed);
        }
    };

    const setBusy = (flag) => {
        busy = Boolean(flag);
        dialog.setAttribute('aria-busy', busy ? 'true' : 'false');
        commandBtns.forEach((btn) => btn.setAttribute('aria-disabled', busy ? 'true' : 'false'));
        if (deviceStatusEl) deviceStatusEl.textContent = busy ? (t.generating || '') : (t.status_ready || '');
    };

    const fetchDocuments = async (urls) => {
        const buffers = [];
        for (let i = 0; i < urls.length; i += 1) {
            setStatus(formatTemplate(t.progress, { current: i + 1, total: urls.length }));
            const response = await doFetch(urls[i], {
                credentials: 'same-origin',
                headers: { Accept: 'application/pdf', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (response.status === 401 || response.status === 419) {
                win?.AdasiSessionSync?.handleActionResponse?.(response);
            }
            if (!response.ok || !isPdfResponse(response)) {
                throw new Error(formatTemplate(t.document_failed, { status: response.status }));
            }
            buffers.push(await response.arrayBuffer());
        }
        return buffers;
    };

    const fetchListReport = async (options, title) => {
        setStatus(t.generating);
        const columns = printableColumns(getGridApi(), options.columns);
        const response = await doFetch(config.listReportUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/pdf',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken(doc),
            },
            body: JSON.stringify(buildListReportPayload({ rows, columns, options, title })),
        });
        if (response.status === 401 || response.status === 419) {
            win?.AdasiSessionSync?.handleActionResponse?.(response);
        }
        if (!response.ok || !isPdfResponse(response)) throw new Error(t.failed);
        return new Uint8Array(await response.arrayBuffer());
    };

    const deliver = async (bytes, { device, title }) => {
        const filename = `${slugify(title)}.pdf`;
        if (device === 'download') {
            const url = win.URL.createObjectURL(new win.Blob([bytes], { type: 'application/pdf' }));
            const link = doc.createElement('a');
            link.href = url;
            link.download = filename;
            link.hidden = true;
            doc.body.appendChild(link);
            link.click();
            link.remove();
            win.setTimeout(() => win.URL.revokeObjectURL(url), 60_000);
            win.AdasiToast?.success?.(t.download_started);
            return true;
        }
        const jobId = putPrintJob(win, bytes, { title, filename });
        if (jobId) {
            const target = new URL(config.previewUrl.replace(JOB_PLACEHOLDER, jobId), win.location.href);
            target.searchParams.set('title', title);
            const label = formatTemplate(t.tab_label, { title });
            const shell = resolveWorkspaceShell(win);
            if (shell && typeof shell.openChildFrame === 'function' && shell.openChildFrame(win, target.toString(), label)) {
                return true;
            }
        }
        return openBlobPreview({ bytes, title, filename, mimeType: 'application/pdf' }, win);
    };

    const run = async (mode) => {
        if (busy || rows.length === 0) return false;
        const options = readOptions();
        const device = mode === 'preview' ? 'preview' : options.device;
        const isDocument = options.print_as === 'document';
        const limit = isDocument ? MAX_PRINT_DOCUMENTS : MAX_PRINT_ROWS;
        if (rows.length > limit) {
            setStatus(formatTemplate(t.too_many, { max: limit }));
            win.AdasiToast?.warning?.(formatTemplate(t.too_many, { max: limit }));
            return false;
        }
        const title = baseTitle || t.title_generic || 'Print';
        setBusy(true);
        try {
            const bytes = isDocument
                ? await mergePdfDocuments(await fetchDocuments(documents.urls), { title })
                : await fetchListReport(options, title);
            if (!(await deliver(bytes, { device, title }))) throw new Error(t.failed);
            setStatus('');
            announce(device === 'download' ? t.download_started : formatTemplate(t.tab_label, { title }));
            close();
            return true;
        } catch (error) {
            const message = error?.message && !/^HTTP \d+$/.test(error.message) ? error.message : t.failed;
            setStatus(message);
            win.AdasiToast?.error?.(message);
            return false;
        } finally {
            setBusy(false);
        }
    };

    const show = () => {
        if (typeof win.AdasiModal?.show === 'function') win.AdasiModal.show(dialog);
        else if (typeof dialog.showModal === 'function' && !dialog.open) dialog.showModal();
    };

    function close() {
        if (typeof win.AdasiModal?.hide === 'function') win.AdasiModal.hide(dialog);
        else if (typeof dialog.close === 'function' && dialog.open) dialog.close();
    }

    const open = (selectedRows = []) => {
        rows = Array.isArray(selectedRows) ? selectedRows.filter((row) => row && row.id !== '__adasi_totals__') : [];
        if (rows.length === 0) {
            win.AdasiToast?.info?.(t.no_selection);
            return false;
        }
        documents = resolvePrintableDocuments(rows, { classify, drillKey, win });
        fillSortOptions();
        if (summaryEl) summaryEl.textContent = formatTemplate(choiceTemplate(t.selection_summary, rows.length), { count: rows.length });
        setStatus('');
        applyOptions(savedDefaults === undefined ? (documents.all ? { print_as: 'document' } : null) : savedDefaults);
        show();
        if (savedDefaults === undefined) {
            void loadDefaults().then((defaults) => { if (defaults && dialog.open) applyOptions(defaults); });
        }
        return true;
    };

    commandBtns.forEach((btn) => listen(btn, 'click', () => {
        if (btn.getAttribute('aria-disabled') === 'true') return;
        void run(btn.dataset.printAction);
    }));
    dialog.querySelectorAll('[data-print-defaults]').forEach((item) => listen(item, 'click', () => {
        void runDefaultsCommand(item.dataset.printDefaults);
    }));
    listen(field('device'), 'change', syncDevice);
    listen(field('header_text'), 'change', syncHeaderText);
    radios.forEach((radio) => listen(radio, 'change', syncPrintAs));
    listen(helpToggle, 'click', () => {
        const expanded = helpToggle.getAttribute('aria-expanded') === 'true';
        helpToggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
        if (helpEl) helpEl.hidden = expanded;
    });
    listen(dialog, 'cancel', (event) => { if (busy) event.preventDefault(); });

    return Object.freeze({ open, close, run, isBusy: () => busy, element: dialog, container });
}
