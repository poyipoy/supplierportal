/**
 * QC-01 inspection entry form (qc/inspections/create, `[data-qc-inspection-form]`): one table row per material.
 *
 * The form stays a plain Laravel form. Field names, old() values, the server rules and the file-preserving
 * submit (async-form-submit.js) are untouched. This module only adds:
 *  - the difference from the order beside each measurement, with live counts and an overall result;
 *  - filters and a search that hide rows. A hidden row keeps its values and is still submitted, because the
 *    server refuses an inspection that misses a line;
 *  - copy of the ordered sizes per line, and the defect type and photo picker under a line marked NG;
 *  - one check of every line before the confirmation, ending on the first line that needs work.
 */
import { announceFormError as announce } from './form-a11y.js';
import { bootAdasiMatrixGrids } from './grid/adasi-matrix-grid.js';
import { resolveRecordFillHeight } from './record-workspace.js';

export const QC_FORM_SELECTOR = '[data-qc-inspection-form]';

const SCALE = 10000;
/** 999999.9999, the largest measurement the server accepts (StoreQcInspectionRequest). */
const MAX_SCALED = 9999999999;
const BOOTED = new WeakSet();

/* ------------------------------------------------------------------ */
/* Pure helpers (unit tested without a DOM)                            */
/* ------------------------------------------------------------------ */

/** Four-decimal value as an integer, so 0.1 + 0.2 style noise never tips a comparison. Null without a number. */
export function toScaled(value) {
    const text = String(value ?? '').trim();
    if (text === '') return null;
    const number = Number(text);
    return Number.isFinite(number) ? Math.round(number * SCALE) : null;
}

/** Same rule as QcItem::measurements(): a difference exactly at the limit stays inside it. Null for a value that cannot be saved. */
export function compareToOrder(actual, ordered, limitPercent) {
    const measured = toScaled(actual);
    const order = toScaled(ordered);
    if (!(measured > 0) || !(order > 0)) return null;
    const delta = measured - order;
    return { percent: (delta * 100) / order, over: Math.abs(delta) * 100 > limitPercent * order };
}

export function formatPercent(percent, decimalMark = '.') {
    const rounded = Math.round(Math.abs(percent) * 100) / 100;
    if (rounded === 0) return '0';
    return `${percent < 0 ? '-' : '+'}${String(rounded).replace('.', decimalMark)}`;
}

/** 'missing', 'range' or null when the measurement can be saved. `badInput` is text the browser could not read. */
export function checkMeasurement({ value, required, badInput = false }) {
    if (badInput) return 'range';
    if (String(value ?? '').trim() === '') return required ? 'missing' : null;
    const scaled = toScaled(value);
    return scaled !== null && scaled >= 1 && scaled <= MAX_SCALED ? null : 'range';
}

/** Validate non-negative integer good_qty / ng_qty pair against OK/NG result. */
export function checkQtySplit({ goodValue, ngValue, isNg }) {
    const parseNonNegInt = (raw) => {
        const text = String(raw ?? '').trim();
        if (!/^\d+$/.test(text)) return null;
        const n = Number(text);
        return Number.isSafeInteger(n) && n >= 0 && n <= 999999 ? n : null;
    };
    const good = parseNonNegInt(goodValue);
    const ng = parseNonNegInt(ngValue);
    const issues = [];
    if (good === null) issues.push({ field: 'good', kind: 'qtyRange' });
    if (ng === null) issues.push({ field: 'ng', kind: 'qtyRange' });
    if (ng !== null) {
        if (isNg && ng < 1) issues.push({ field: 'ng', kind: 'ngQtyRequired' });
        if (!isNg && ng > 0) issues.push({ field: 'ng', kind: 'ngQtyMustBeZero' });
    }
    return issues;
}

/** Same rule as StoreQcInspectionRequest: an NG line has a defect type, and the open type says nothing without a note. */
export function checkDefect({ isNg, type, note, openType }) {
    if (!isNg) return null;
    if (!type) return 'defectMissing';
    return type === openType && String(note ?? '').trim() === '' ? 'defectNoteMissing' : null;
}

export function matchesFilter(line, filter, query) {
    const states = { pending: !line.measured, over: line.over, ng: line.ng };
    const words = String(query || '').toLowerCase().split(/\s+/).filter(Boolean);
    return (states[filter] ?? true) && words.every((word) => line.search.includes(word));
}

/** Photos of a line that went back to OK are not sent, so only NG lines count. */
export function summarizeLines(lines) {
    const ngLines = lines.filter((line) => line.ng);
    const started = lines.some((line) => line.touched);
    return {
        total: lines.length,
        measured: lines.filter((line) => line.measured).length,
        over: lines.filter((line) => line.over).length,
        ng: ngLines.length,
        photos: ngLines.reduce((sum, line) => sum + line.photos, 0),
        result: ngLines.length > 0 ? 'ng' : (started ? 'ok' : null),
    };
}

/** Line and field of a Laravel error key, or null when the error is about the whole inspection. */
export function errorTarget(key) {
    const match = /^(items|attachments)\.(\d+)(?:\.(\w+))?$/.exec(String(key ?? ''));
    if (!match) return null;
    return { index: Number(match[2]), field: match[1] === 'attachments' ? 'photos' : (match[3] ?? null) };
}

export function fillText(template, values) {
    return String(template ?? '').replace(/:([a-z]+)/g, (token, name) => (name in values ? String(values[name]) : token));
}

/* ------------------------------------------------------------------ */
/* DOM helpers                                                         */
/* ------------------------------------------------------------------ */

/** Replaces tokens in attributes and text, including the content of nested <template> elements (Alpine x-for). */
function replaceTokens(root, tokens) {
    const fill = (value) => Object.entries(tokens).reduce((text, [token, replacement]) => text.replaceAll(token, replacement), value);
    if (root.nodeType === Node.TEXT_NODE) {
        root.data = fill(root.data);
        return;
    }
    [...(root.attributes ?? [])].forEach((attribute) => {
        attribute.value = fill(attribute.value);
    });
    if (root instanceof HTMLTemplateElement) replaceTokens(root.content, tokens);
    root.childNodes.forEach((child) => replaceTokens(child, tokens));
}

function readLine(body) {
    return {
        body,
        index: Number(body.dataset.index),
        shippedQty: Math.max(0, Number.parseInt(body.dataset.shippedQty || '0', 10) || 0),
        search: body.dataset.search || '',
        measures: [...body.querySelectorAll('.actual-input')].map((input) => {
            const caption = input.closest('td').querySelector('.ui-qc-lines__ordered');
            return {
                input,
                caption,
                ordered: caption.querySelector('.spec-val').dataset.val,
                difference: caption.querySelector('[data-qc-difference]'),
            };
        }),
        ngOption: body.querySelector('input[type="radio"][value="ng"]'),
        goodQtyInput: body.querySelector('[data-qc-good-qty]'),
        ngQtyInput: body.querySelector('[data-qc-ng-qty]'),
        notes: body.querySelector('[data-qc-notes]'),
        evidence: null,
        photos: 0,
        measured: false,
        over: false,
        ng: false,
        touched: false,
    };
}

const problemOf = ({ input }) => checkMeasurement({
    value: input.value,
    required: input.required,
    badInput: input.validity.badInput,
});

/* ------------------------------------------------------------------ */
/* Form                                                                */
/* ------------------------------------------------------------------ */

export function bootQcInspectionForm(root = document) {
    return [...root.querySelectorAll(QC_FORM_SELECTOR)].map((form) => attachForm(form)).filter(Boolean);
}

function attachForm(form) {
    if (BOOTED.has(form)) return null;
    BOOTED.add(form);

    const doc = form.ownerDocument;
    const win = doc.defaultView;
    const find = (selector) => form.querySelector(selector);
    const config = JSON.parse(find('[data-qc-inspection-config]').textContent);
    const { text } = config;
    const matrix = bootAdasiMatrixGrids(form)[0];
    const lines = [...form.querySelectorAll('[data-qc-line]')].map(readLine);
    const lineOf = (element) => {
        const body = element?.closest?.('[data-qc-line]');
        return body ? lines.find((line) => line.body === body) : null;
    };
    const search = find('[data-qc-find]');
    const scroller = find('.ui-qc-entry__scroll');
    const edited = new WeakSet();
    let filter = 'all';
    let shownTimer = null;
    let confirming = false;

    /* Messages -------------------------------------------------------- */

    /**
     * A control with `data-error` has its own message line under it, so the text is on screen without focus.
     * The other cells use the popover of the matrix. An empty message clears both.
     */
    const showError = (control, message) => {
        const note = control?.dataset.error ? doc.getElementById(control.dataset.error) : null;
        if (!note) {
            matrix.setCellError(control, message);
            return;
        }
        note.textContent = message;
        note.hidden = message === '';
        control.setAttribute('aria-invalid', String(message !== ''));
        if (message === '') control.removeAttribute('aria-describedby');
        else control.setAttribute('aria-describedby', note.id);
    };

    /* State ---------------------------------------------------------- */

    const refreshLine = (line) => {
        line.over = false;
        line.measures.forEach(({ input, ordered, caption, difference }) => {
            const result = compareToOrder(input.value, ordered, config.limitPercent);
            const percent = result ? formatPercent(result.percent, config.decimalMark) : '0';
            difference.textContent = percent === '0' ? '' : ` (${percent}%)`;
            caption.toggleAttribute('data-over', Boolean(result?.over));
            line.over ||= Boolean(result?.over);
        });
        // A material without a shape has no size to require, only its weight.
        const required = line.measures.filter(({ input }) => input.required);
        const counted = required.length > 0 ? required : line.measures;
        line.measured = counted.every((measure) => measure.input.value !== '' && problemOf(measure) === null);
        line.ng = Boolean(line.ngOption?.checked);
        line.touched = line.ng || line.measures.some(({ input }) => input.value !== '' || input.validity.badInput);
    };

    const setStatus = (name, visible, values) => {
        const node = find(`[data-qc-status="${name}"]`);
        node.hidden = !visible;
        node.textContent = fillText(text[{ measured: 'measured', ng: 'ngLines', photos: 'photoCount' }[name]], values);
    };

    const renderSummary = () => {
        const summary = summarizeLines(lines);
        const counts = { all: summary.total, pending: summary.total - summary.measured, over: summary.over, ng: summary.ng };
        Object.entries(counts).forEach(([name, count]) => {
            find(`[data-qc-count="${name}"]`).textContent = String(count);
        });
        form.querySelectorAll('[data-qc-overall]').forEach((node) => {
            node.hidden = node.dataset.qcOverall !== (summary.result ?? 'none');
        });
        setStatus('measured', true, { count: summary.measured, total: summary.total });
        setStatus('ng', summary.ng > 0, { count: summary.ng });
        setStatus('photos', summary.ng > 0, { count: summary.photos, limit: config.photoLimit });
    };

    /* NG defect type and photos --------------------------------------- */

    const evidenceOf = (line) => {
        if (line.evidence) return line.evidence;
        const row = doc.importNode(find('[data-qc-evidence-template]').content, true).querySelector('[data-qc-evidence]');
        replaceTokens(row, { __INDEX__: String(line.index), __LINE__: String(line.index + 1) });
        const defect = row.querySelector('[data-qc-defect]');
        if ([...defect.options].some((option) => option.value === line.body.dataset.defect)) defect.value = line.body.dataset.defect;
        line.body.append(row); // Alpine starts the picker by itself when the row enters the page.
        line.evidence = { row, defect, input: row.querySelector('input[type="file"]') };
        return line.evidence;
    };

    /** A line back to OK keeps its defect type and photos but does not send them, so a wrong click costs nothing. */
    const syncEvidence = (line) => {
        if (!line.ng && !line.evidence) return;
        const { row, defect, input } = evidenceOf(line);
        row.hidden = !line.ng;
        defect.disabled = !line.ng;
        input.disabled = !line.ng;
        if (!line.ng) [defect, line.notes].forEach((control) => showError(control, ''));
    };

    const explainPhoto = (line, message) => {
        evidenceOf(line).input.dispatchEvent(new CustomEvent('adasi:file-upload-missing', { detail: { message } }));
    };

    /** The picker shows one of its two buttons: choose while there is no photo, add once there is. */
    const focusPhotos = (line) => [...evidenceOf(line).row.querySelectorAll('[data-file-upload-trigger]')]
        .find((button) => button.offsetParent !== null)?.focus();

    /* Filters -------------------------------------------------------- */

    const applyFilter = (next = filter) => {
        filter = next;
        form.querySelectorAll('[data-qc-filter]').forEach((button) => {
            button.setAttribute('aria-pressed', String(button.dataset.qcFilter === filter));
        });
        lines.forEach((line) => {
            line.body.hidden = !matchesFilter(line, filter, search.value);
        });
        const shown = lines.filter((line) => !line.body.hidden).length;
        find('[data-qc-no-match]').hidden = shown > 0;
        scroller.scrollTop = 0;
        // Spoken once the typing stops. form-a11y.js also clears whatever is announced during an input event.
        win.clearTimeout(shownTimer);
        shownTimer = win.setTimeout(() => announce(fillText(text.shown, { count: shown, total: lines.length }), { doc }), 400);
    };

    const showAllLines = () => {
        search.value = '';
        applyFilter('all');
    };

    /* Copy from PO ---------------------------------------------------- */

    /** Fills the ordered sizes of one line. It never touches OK/NG and never submits. */
    const copyOrder = (button) => {
        const line = lineOf(button);
        Object.entries(JSON.parse(button.dataset.spec)).forEach(([dimension, value]) => {
            const input = doc.getElementById(`actual-${line.index}-${dimension}`);
            input.value = value;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        });
        announce(text.copied, { doc });
    };

    /* Save ------------------------------------------------------------ */

    const problemsOf = (line) => {
        const qtyProblems = line.goodQtyInput && line.ngQtyInput
            ? checkQtySplit({
                goodValue: line.goodQtyInput.value,
                ngValue: line.ngQtyInput.value,
                isNg: line.ng,
            }).map(({ field, kind }) => ({
                line,
                control: field === 'good' ? line.goodQtyInput : line.ngQtyInput,
                kind,
            }))
            : [];
        const defect = line.evidence?.defect;
        const defectProblem = checkDefect({ isNg: line.ng, type: defect?.value, note: line.notes.value, openType: config.openDefect });

        return [
            ...line.measures
                .map((measure) => ({ line, control: measure.input, kind: problemOf(measure) }))
                .filter(({ kind }) => kind !== null),
            ...qtyProblems,
            ...(defectProblem ? [{ line, control: defectProblem === 'defectMissing' ? defect : line.notes, kind: defectProblem }] : []),
            ...(line.ng && line.photos === 0 ? [{ line, control: null, kind: 'photo' }] : []),
        ];
    };

    const showProblems = (problems) => {
        if (problems.some(({ line }) => line.body.hidden)) showAllLines();
        problems.forEach(({ line, control, kind }) => {
            if (kind === 'photo') explainPhoto(line, fillText(text.photoNeeded, { line: line.index + 1 }));
            else showError(control, text[kind]);
        });
        const count = new Set(problems.map(({ line }) => line)).size;
        win.AdasiToast?.error?.(fillText(text.incomplete, { count }));
        const [first] = problems;
        if (first.control) first.control.focus();
        else focusPhotos(first.line);
    };

    const save = async () => {
        if (confirming) return;
        const summary = summarizeLines(lines);
        const limit = config.photoLimit;
        // Checked first: no amount of work on the lines can make this one fit.
        if (summary.ng > limit) {
            win.AdasiToast?.error?.(fillText(text.tooManyNg, { limit, count: summary.ng }));
            return;
        }
        const problems = lines.flatMap(problemsOf);
        if (problems.length > 0) {
            showProblems(problems);
            return;
        }
        // PHP drops the files above its limit without an error, so they have to be counted here.
        if (summary.photos > limit) {
            win.AdasiToast?.error?.(fillText(text.tooManyPhotos, { limit, count: summary.photos }));
            return;
        }
        if (!form.reportValidity()) return;

        confirming = true;
        const answer = await win.AdasiAlert.confirm({
            title: text.confirmTitle,
            text: [
                fillText(text.confirmLines, { total: summary.total, ok: summary.total - summary.ng, ng: summary.ng }),
                ...(summary.over > 0 ? [fillText(text.confirmOver, { count: summary.over })] : []),
                text.confirmBody,
            ].join('\n'),
            type: 'warning',
            confirmText: text.confirmYes,
            cancelText: text.confirmNo,
        });
        confirming = false;
        // requestSubmit(), not submit(): the async submit keeps the photos when the server refuses the save.
        if (answer.isConfirmed) form.requestSubmit();
    };

    /* Server answers --------------------------------------------------- */

    const clearErrors = () => lines.forEach((line) => {
        line.body.querySelectorAll('[data-matrix-error-id], [data-error]').forEach((control) => showError(control, ''));
    });

    const showServerErrors = (errors) => Object.entries(errors).forEach(([key, messages]) => {
        const target = errorTarget(key);
        const line = target && lines[target.index];
        if (!line) return;
        const message = String([].concat(messages)[0] ?? '');
        if (target.field === 'photos') {
            if (line.ng) explainPhoto(line, message);
            return;
        }
        showError(line.body.querySelector(`[name="items[${target.index}][${target.field}]"]`), message);
    });

    /* Height ----------------------------------------------------------- */

    /**
     * On the flush surface the table takes the rest of the window, so its header and the status bar stay in view.
     * Stacked lines (narrow, header hidden by qc-inspection.css) scroll with the page instead.
     */
    const fit = () => {
        const asTable = win.getComputedStyle(matrix.table.tHead).display !== 'none';
        const height = asTable && doc.documentElement.dataset.surface === 'flush'
            ? resolveRecordFillHeight({
                viewportWidth: win.innerWidth,
                viewportHeight: win.innerHeight,
                offsetTop: form.getBoundingClientRect().top + win.scrollY,
            })
            : null;
        form.toggleAttribute('data-fill', height !== null);
        if (height === null) return;
        form.style.setProperty('--ui-qc-entry-height', `${height}px`);
        // Page padding below the form would still scroll the window: take it off once.
        const overflow = doc.documentElement.scrollHeight - win.innerHeight;
        if (overflow > 0 && overflow < height / 2) form.style.setProperty('--ui-qc-entry-height', `${height - overflow}px`);
    };

    /* Events ----------------------------------------------------------- */

    form.addEventListener('input', (event) => {
        if (event.target === search) {
            applyFilter();
            return;
        }
        const line = lineOf(event.target);
        if (!line) return;
        edited.add(event.target);
        if (event.target.dataset.matrixErrorId || event.target.dataset.error) showError(event.target, '');
        // Another type may not need the note any more.
        if (event.target === line.evidence?.defect) showError(line.notes, '');
        refreshLine(line);
        renderSummary();
    });

    form.addEventListener('change', (event) => {
        const line = event.target.type === 'radio' ? lineOf(event.target) : null;
        if (!line) return;
        refreshLine(line);
        if (line.goodQtyInput && line.ngQtyInput) {
            if (line.ng) {
                const currentNg = Number.parseInt(line.ngQtyInput.value, 10);
                if (!Number.isFinite(currentNg) || currentNg < 1) {
                    line.ngQtyInput.value = '1';
                    line.goodQtyInput.value = String(Math.max(0, line.shippedQty - 1));
                }
            } else {
                line.goodQtyInput.value = String(line.shippedQty);
                line.ngQtyInput.value = '0';
            }
            if (line.goodQtyInput.dataset.matrixErrorId) matrix.clearCellError(line.goodQtyInput);
            if (line.ngQtyInput.dataset.matrixErrorId) matrix.clearCellError(line.ngQtyInput);
        }
        syncEvidence(line);
        renderSummary();
    });

    // A value is judged when the inspector leaves the cell, not while typing, and never for a cell only passed through.
    form.addEventListener('focusout', (event) => {
        const control = event.target;
        if (!edited.has(control)) return;
        if (control.matches('.actual-input')) {
            const kind = checkMeasurement({ value: control.value, required: control.required, badInput: control.validity.badInput });
            if (kind === null) return;
            matrix.setCellError(control, text[kind]);
            announce(`${control.getAttribute('aria-label')}: ${text[kind]}`, { doc, field: control });
            return;
        }
        if (control.matches('[data-qc-good-qty], [data-qc-ng-qty]')) {
            const line = lineOf(control);
            if (!line || !line.goodQtyInput || !line.ngQtyInput) return;
            const fieldKey = control === line.goodQtyInput ? 'good' : 'ng';
            const issue = checkQtySplit({
                goodValue: line.goodQtyInput.value,
                ngValue: line.ngQtyInput.value,
                isNg: line.ng,
            }).find((item) => item.field === fieldKey);
            if (!issue) return;
            matrix.setCellError(control, text[issue.kind]);
            announce(`${control.getAttribute('aria-label')}: ${text[issue.kind]}`, { doc, field: control });
        }
    });

    form.addEventListener('click', (event) => {
        const button = event.target.closest('button');
        if (!button) return;
        if (button.id === 'btnSubmit') save();
        else if (button.matches('.qc-copy-spec')) copyOrder(button);
        else if (button.dataset.qcFilter) applyFilter(button.dataset.qcFilter);
        else if (button.matches('[data-qc-show-all]')) showAllLines();
    });

    search.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        lines.find((line) => !line.body.hidden)?.measures[0]?.input.focus();
    });

    form.addEventListener('adasi:files-changed', (event) => {
        const line = lineOf(event.target);
        if (!line) return;
        line.photos = event.detail.count;
        renderSummary();
    });

    form.addEventListener('adasi:form-clear-errors', clearErrors);
    form.addEventListener('adasi:form-errors', (event) => showServerErrors(event.detail.errors));
    form.addEventListener('adasi:reveal-field', (event) => {
        const target = errorTarget(event.detail.key);
        const line = target && lines[target.index];
        if (!line) return;
        if (line.body.hidden) showAllLines();
        // The shared code finds no input for `attachments.N`, so the summary link needs this focus.
        if (target.field === 'photos' && line.ng) focusPhotos(line);
    });

    lines.forEach((line) => {
        refreshLine(line);
        syncEvidence(line);
    });
    renderSummary();
    fit();
    win.addEventListener('resize', fit);
    win.addEventListener('load', fit, { once: true });

    return { form, fit };
}
