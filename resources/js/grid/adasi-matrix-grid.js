/**
 * AdasiMatrixGrid — shared keyboard/sticky/validation layer for native
 * `<form>` + `<table>` matrix editors (`table[data-adasi-matrix]`).
 *
 * The table stays a plain Laravel form: names, old(), @error, async submit and
 * server-side (BCMath) calculation are untouched. This module only adds:
 *  - Excel/Infor-style cell navigation: Arrow keys, Enter / Shift+Enter, F2
 *    (edit mode) and Esc (cancel the in-progress cell edit). Tab keeps the
 *    native order so row actions stay reachable and nothing traps focus.
 *  - Guards: IME composition, number inputs (arrows never spin values),
 *    <select> and open comboboxes/listboxes (AdasiSelect, material search).
 *  - Sticky offsets measured by ResizeObserver: header cells marked
 *    `data-matrix-sticky="start|end"` + `data-matrix-col="<key>"` publish
 *    `--ui-sticky-col-left` / `--ui-sticky-col-right` to every cell sharing
 *    the key, replacing hardcoded pixel offsets.
 *  - One validation popover for `aria-invalid` cells and one floating notes
 *    popover engine (`[data-matrix-note-*]`), both text-only (no innerHTML).
 */

export const MATRIX_SELECTOR = 'table[data-adasi-matrix]';

const CONTROL_SELECTOR = [
    'input:not([type="hidden"]):not([type="file"]):not([type="checkbox"]):not([type="radio"]):not([type="button"]):not([type="submit"])',
    'select',
    '[data-matrix-cell]',
].join(', ');

const TEXT_INPUT_TYPES = new Set(['text', 'search', 'tel', 'url', 'email', 'password', '']);
const ERROR_TEXT_SELECTOR = '[data-matrix-cell-error], .ui-field-error, .invalid-feedback';
const NOTE_SCROLL_SELECTOR = '.ui-table-sticky, [data-matrix-scroll]';

const registry = new WeakMap();
let notePopoverSequence = 0;
let errorSequence = 0;

/* ------------------------------------------------------------------ */
/* Pure helpers (unit tested without a DOM)                            */
/* ------------------------------------------------------------------ */

/**
 * Builds the visual grid of a row list, honouring rowspan/colspan.
 * `rows` is an array of arrays of `{ rowSpan, colSpan }`-like objects.
 * Returns `{ entries, map }` where `map[row][col]` is the covering entry.
 */
export function buildCellLayout(rows) {
    const map = [];
    const entries = [];
    rows.forEach((cells, rowIndex) => {
        map[rowIndex] ??= [];
        let col = 0;
        cells.forEach((cell) => {
            while (map[rowIndex][col]) col += 1;
            const rowSpan = Math.max(1, Number(cell?.rowSpan) || 1);
            const colSpan = Math.max(1, Number(cell?.colSpan) || 1);
            const entry = { cell, row: rowIndex, col, rowSpan, colSpan };
            for (let r = 0; r < rowSpan && rowIndex + r < rows.length; r += 1) {
                map[rowIndex + r] ??= [];
                for (let c = 0; c < colSpan; c += 1) map[rowIndex + r][col + c] = entry;
            }
            entries.push(entry);
            col += colSpan;
        });
    });
    return { entries, map };
}

/** Cumulative sticky offsets for a list of measured widths (px). */
export function computeStickyOffsets(widths) {
    let running = 0;
    return widths.map((width) => {
        const offset = Math.round(running * 100) / 100;
        running += Number.isFinite(width) && width > 0 ? width : 0;
        return offset;
    });
}

function isTextLike(control) {
    if (control?.tagName !== 'INPUT') return false;
    return TEXT_INPUT_TYPES.has(String(control.type || '').toLowerCase());
}

function isButtonLike(control) {
    const role = control?.getAttribute?.('role');
    return control?.tagName === 'BUTTON' || control?.tagName === 'A' || role === 'button' || role === 'switch';
}

function caretAt(control, edge) {
    if (!isTextLike(control)) return true;
    let start;
    let end;
    try {
        start = control.selectionStart;
        end = control.selectionEnd;
    } catch {
        return true;
    }
    if (typeof start !== 'number' || typeof end !== 'number') return true;
    if (start !== end) return false;
    return edge === 'start' ? start === 0 : end === String(control.value ?? '').length;
}

/**
 * Maps a keydown to a grid intent, or null when the browser/page owns the key.
 * Intents: up, down, left, right, edit, cancel.
 */
export function resolveKeyIntent(event, control, { editing = false } = {}) {
    if (!event || !control || event.defaultPrevented) return null;
    if (event.isComposing || event.keyCode === 229) return null;
    if (event.altKey || event.ctrlKey || event.metaKey) return null;
    if (control.tagName === 'TEXTAREA') return null;
    if (control.getAttribute?.('aria-expanded') === 'true') return null;

    switch (event.key) {
        case 'F2':
            return 'edit';
        case 'Escape':
            return 'cancel';
        case 'Enter':
            if (isButtonLike(control)) return null;
            if (control.tagName === 'SELECT' && editing) return null;
            return event.shiftKey ? 'up' : 'down';
        case 'ArrowUp':
        case 'ArrowDown':
            if (event.shiftKey) return null;
            if (control.tagName === 'SELECT' && editing) return null;
            return event.key === 'ArrowUp' ? 'up' : 'down';
        case 'ArrowLeft':
        case 'ArrowRight':
            if (event.shiftKey || editing) return null;
            return caretAt(control, event.key === 'ArrowLeft' ? 'start' : 'end')
                ? (event.key === 'ArrowLeft' ? 'left' : 'right')
                : null;
        default:
            return null;
    }
}

/**
 * Finds the next navigable entry from `from` in `direction` on a layout map.
 * `hasControl(entry)` decides whether a cell can take focus.
 */
export function findTargetEntry(map, from, direction, hasControl) {
    if (!from) return null;
    if (direction === 'left' || direction === 'right') {
        const row = map[from.row] || [];
        const step = direction === 'left' ? -1 : 1;
        for (let col = direction === 'left' ? from.col - 1 : from.col + from.colSpan; col >= 0 && col < row.length; col += step) {
            const entry = row[col];
            if (entry && entry !== from && hasControl(entry)) return entry;
        }
        return null;
    }
    const step = direction === 'up' ? -1 : 1;
    for (let rowIndex = direction === 'up' ? from.row - 1 : from.row + from.rowSpan; rowIndex >= 0 && rowIndex < map.length; rowIndex += step) {
        const entry = map[rowIndex]?.[from.col];
        if (entry && entry !== from && hasControl(entry)) return entry;
    }
    return null;
}

/* ------------------------------------------------------------------ */
/* DOM helpers                                                          */
/* ------------------------------------------------------------------ */

function isVisible(element) {
    if (!element || element.hidden || element.closest?.('[hidden]')) return false;
    if (typeof element.getClientRects === 'function' && element.isConnected) {
        return element.getClientRects().length > 0;
    }
    return true;
}

export function isNavigableControl(element) {
    if (!element?.matches?.(CONTROL_SELECTOR)) return false;
    const explicit = element.hasAttribute('data-matrix-cell');
    if (element.disabled || element.getAttribute('aria-disabled') === 'true') return false;
    if (!explicit && (element.readOnly || element.tabIndex < 0)) return false;
    if (element.classList?.contains('tw:sr-only')) return false;
    return isVisible(element);
}

function cellControls(cell) {
    return Array.from(cell?.querySelectorAll?.(CONTROL_SELECTOR) || [])
        .filter((control) => !control.closest('[data-matrix-note-popover]') && isNavigableControl(control));
}

function bodyRows(table) {
    return Array.from(table.tBodies || []).flatMap((body) => Array.from(body.rows || []));
}

function dispatchValueEvents(control) {
    control.dispatchEvent(new Event('input', { bubbles: true }));
    control.dispatchEvent(new Event('change', { bubbles: true }));
}

function hasOpenListbox(cell) {
    return Array.from(cell?.querySelectorAll?.('[role="listbox"]') || [])
        .some((listbox) => !listbox.hidden && !listbox.classList.contains('tw:hidden') && listbox.childElementCount > 0);
}

function viewportOf(node) {
    return node?.ownerDocument?.defaultView || window;
}

/**
 * Places a fixed popover beside an anchor, flipping above when needed.
 * Returns false when the anchor scrolled out of its scrollport/viewport.
 */
export function positionFloating(popover, anchor, { width = 320, minWidth = 280, align = 'end' } = {}) {
    const view = viewportOf(anchor);
    const rect = anchor.getBoundingClientRect();
    if (rect.width === 0 && rect.height === 0) return false;
    const scrollport = anchor.closest(NOTE_SCROLL_SELECTOR);
    if (scrollport) {
        const port = scrollport.getBoundingClientRect();
        if (rect.right < port.left + 10 || rect.left > port.right - 10) return false;
    }
    if (rect.bottom < 0 || rect.top > view.innerHeight) return false;

    const padding = 8;
    const gap = 4;
    const popoverWidth = Math.min(width, Math.max(minWidth, view.innerWidth - (padding * 2)));
    const height = Math.min(popover.offsetHeight || popover.scrollHeight || 230, 280);
    const fitsBelow = rect.bottom + gap + height <= view.innerHeight - padding;
    const fitsAbove = rect.top - gap - height >= padding;
    const top = !fitsBelow && fitsAbove
        ? Math.max(padding, rect.top - gap - height)
        : Math.min(view.innerHeight - height - padding, rect.bottom + gap);
    let left = align === 'end' ? rect.right - popoverWidth : rect.left;
    if (left < padding) left = Math.max(padding, rect.left);
    if (left + popoverWidth > view.innerWidth - padding) left = Math.max(padding, view.innerWidth - popoverWidth - padding);

    Object.assign(popover.style, {
        position: 'fixed',
        top: `${Math.round(top)}px`,
        left: `${Math.round(left)}px`,
        bottom: 'auto',
        right: 'auto',
        width: `${popoverWidth}px`,
    });
    return true;
}

/* ------------------------------------------------------------------ */
/* Shared floating notes popover                                       */
/* ------------------------------------------------------------------ */

function noteParts(node) {
    const cell = node?.closest?.('td, th');
    if (!cell) return null;
    const popover = cell.querySelector('[data-matrix-note-popover]');
    if (!popover) return null;
    return {
        cell,
        popover,
        trigger: cell.querySelector('[data-matrix-note-trigger]'),
        draft: popover.querySelector('[data-matrix-note-draft]'),
        field: cell.querySelector('[data-matrix-note-field]'),
    };
}

/**
 * Attaches one notes-popover engine to a scope. Markup contract (per cell):
 * `[data-matrix-note-field]` (submitted textarea), `[data-matrix-note-trigger]`,
 * `[data-matrix-note-popover]` containing `[data-matrix-note-draft]`,
 * `[data-matrix-note-save]` and `[data-matrix-note-cancel]`.
 * Emits `adasi:matrix-note-open` and `adasi:matrix-note-commit` (bubbling).
 */
export function attachNotePopovers(scope) {
    if (!scope || scope.dataset.matrixNotesReady === 'true') return () => {};
    scope.dataset.matrixNotesReady = 'true';
    const doc = scope.ownerDocument || document;
    const view = viewportOf(scope);
    let open = null;

    const close = ({ restoreFocus = false } = {}) => {
        if (!open) return;
        const { popover, trigger } = open;
        popover.hidden = true;
        trigger?.setAttribute('aria-expanded', 'false');
        open = null;
        if (restoreFocus) trigger?.focus({ preventScroll: true });
    };

    const reposition = () => {
        if (open && !positionFloating(open.popover, open.trigger)) close();
    };

    const openFor = (parts) => {
        close();
        if (!parts.trigger || parts.trigger.disabled) return;
        if (parts.draft && parts.field) parts.draft.value = parts.field.value || '';
        if (!parts.popover.id) {
            notePopoverSequence += 1;
            parts.popover.id = `adasi-matrix-note-${notePopoverSequence}`;
        }
        parts.trigger.setAttribute('aria-controls', parts.popover.id);
        parts.popover.hidden = false;
        parts.trigger.setAttribute('aria-expanded', 'true');
        open = parts;
        parts.cell.dispatchEvent(new CustomEvent('adasi:matrix-note-open', { bubbles: true, detail: { ...parts } }));
        if (!positionFloating(parts.popover, parts.trigger)) {
            close();
            return;
        }
        parts.draft?.focus({ preventScroll: true });
    };

    const commit = (parts) => {
        const value = String(parts.draft?.value || '').trim();
        if (parts.field && parts.field.value !== value) {
            parts.field.value = value;
            dispatchValueEvents(parts.field);
        }
        parts.cell.dispatchEvent(new CustomEvent('adasi:matrix-note-commit', { bubbles: true, detail: { ...parts, value } }));
        close({ restoreFocus: true });
    };

    const onClick = (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;
        const trigger = target.closest('[data-matrix-note-trigger]');
        if (trigger && scope.contains(trigger)) {
            const parts = noteParts(trigger);
            if (!parts) return;
            event.preventDefault();
            if (open?.popover === parts.popover) close({ restoreFocus: true });
            else openFor(parts);
            return;
        }
        const save = target.closest('[data-matrix-note-save]');
        if (save && open?.popover.contains(save)) {
            event.preventDefault();
            commit(open);
            return;
        }
        const cancel = target.closest('[data-matrix-note-cancel]');
        if (cancel && open?.popover.contains(cancel)) {
            event.preventDefault();
            close({ restoreFocus: true });
        }
    };

    const onOutside = (event) => {
        if (!open) return;
        const target = event.target instanceof Element ? event.target : null;
        if (target && (open.popover.contains(target) || open.trigger?.contains(target))) return;
        close();
    };

    const onKeydown = (event) => {
        if (!open || !open.popover.contains(event.target) || event.isComposing) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            close({ restoreFocus: true });
        } else if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
            event.preventDefault();
            commit(open);
        }
    };

    scope.addEventListener('click', onClick);
    scope.addEventListener('keydown', onKeydown);
    doc.addEventListener('pointerdown', onOutside, true);
    doc.addEventListener('scroll', reposition, true);
    view.addEventListener('resize', reposition);

    return () => {
        close();
        scope.removeEventListener('click', onClick);
        scope.removeEventListener('keydown', onKeydown);
        doc.removeEventListener('pointerdown', onOutside, true);
        doc.removeEventListener('scroll', reposition, true);
        view.removeEventListener('resize', reposition);
        delete scope.dataset.matrixNotesReady;
    };
}

/* ------------------------------------------------------------------ */
/* Grid                                                                 */
/* ------------------------------------------------------------------ */

export class AdasiMatrixGrid {
    constructor(table) {
        this.table = table;
        this.doc = table.ownerDocument || document;
        this.view = viewportOf(table);
        this.editing = null;
        this.focusSnapshot = new WeakMap();
        this.errorPopover = null;
        this.offsets = new Map();
        this.frame = 0;
        this.cleanups = [];

        this.onKeydown = this.onKeydown.bind(this);
        this.onFocusIn = this.onFocusIn.bind(this);
        this.onFocusOut = this.onFocusOut.bind(this);
        this.onPointerOver = this.onPointerOver.bind(this);
        this.onPointerOut = this.onPointerOut.bind(this);
        this.hideError = this.hideError.bind(this);

        table.addEventListener('keydown', this.onKeydown);
        table.addEventListener('focusin', this.onFocusIn);
        table.addEventListener('focusout', this.onFocusOut);
        table.addEventListener('pointerover', this.onPointerOver);
        table.addEventListener('pointerout', this.onPointerOut);
        this.doc.addEventListener('scroll', this.hideError, true);
        this.cleanups.push(attachNotePopovers(table));

        this.adoptServerErrors(table);
        this.observeSticky();
        table.dataset.adasiMatrixReady = 'true';
    }

    /* Navigation --------------------------------------------------- */

    layout() {
        return buildCellLayout(bodyRows(this.table).map((row) => Array.from(row.cells || [])));
    }

    onKeydown(event) {
        const control = event.target;
        if (!(control instanceof Element) || !isNavigableControl(control)) return;
        const cell = control.closest('td, th');
        if (!cell || control.closest(MATRIX_SELECTOR) !== this.table || !cell.closest('tbody')) return;
        if (hasOpenListbox(cell) || this.table.dataset.matrixNavigation === 'off') return;

        const intent = resolveKeyIntent(event, control, { editing: this.editing === control });
        if (!intent) return;

        if (intent === 'edit') {
            event.preventDefault();
            this.editing = this.editing === control ? null : control;
            this.table.toggleAttribute('data-matrix-editing', this.editing !== null);
            return;
        }
        if (intent === 'cancel') {
            const snapshot = this.focusSnapshot.get(control);
            const wasEditing = this.editing === control;
            this.stopEditing();
            if (snapshot !== undefined && 'value' in control && control.value !== snapshot) {
                event.preventDefault();
                control.value = snapshot;
                dispatchValueEvents(control);
                if (isTextLike(control) || control.type === 'number') {
                    try { control.select(); } catch { /* Not selectable. */ }
                }
            } else if (wasEditing) {
                event.preventDefault();
            }
            return;
        }

        // Arrows never spin numbers or change a closed <select>. Enter on the last
        // row keeps its native meaning (forms that allow implicit submit still save).
        const moved = this.move(control, intent);
        if (moved || event.key !== 'Enter') event.preventDefault();
    }

    move(control, direction) {
        const layout = this.layout();
        const cell = control.closest('td, th');
        const from = layout.entries.find((entry) => entry.cell === cell);
        if (!from) return null;
        const controls = cellControls(cell);
        const index = controls.indexOf(control);
        if (direction === 'left' && index > 0) return this.focusControl(controls[index - 1]);
        if (direction === 'right' && index >= 0 && index < controls.length - 1) return this.focusControl(controls[index + 1]);

        const entry = findTargetEntry(layout.map, from, direction, (candidate) => cellControls(candidate.cell).length > 0);
        if (!entry) return null;
        const targets = cellControls(entry.cell);
        const next = direction === 'left'
            ? targets[targets.length - 1]
            : targets[Math.min(Math.max(index, 0), targets.length - 1)];
        return this.focusControl(next);
    }

    focusControl(control) {
        if (!control) return null;
        this.stopEditing();
        control.focus({ preventScroll: false });
        if (isTextLike(control) || control.type === 'number') {
            try { control.select(); } catch { /* Some input types cannot select. */ }
        }
        return control;
    }

    stopEditing() {
        if (!this.editing) return;
        this.editing = null;
        this.table.removeAttribute('data-matrix-editing');
    }

    onFocusIn(event) {
        const control = event.target;
        if (!(control instanceof Element) || !isNavigableControl(control)) return;
        if ('value' in control) this.focusSnapshot.set(control, control.value);
        if (this.editing && this.editing !== control) this.stopEditing();
        this.showErrorFor(control);
    }

    onFocusOut(event) {
        if (event.target === this.editing) this.stopEditing();
        this.hideError();
    }

    onPointerOver(event) {
        const control = event.target instanceof Element ? event.target.closest('[aria-invalid="true"]') : null;
        if (!control || !this.table.contains(control)) return;
        const active = this.doc.activeElement;
        if (active && active !== control && this.table.contains(active)) return;
        this.showErrorFor(control);
    }

    onPointerOut(event) {
        const control = event.target instanceof Element ? event.target.closest('[aria-invalid="true"]') : null;
        if (control && this.doc.activeElement !== control) this.hideError();
    }

    /* Validation popover ------------------------------------------- */

    /** Marks a cell control invalid with a text message (accessible description). */
    setCellError(control, message) {
        if (!control) return;
        const text = String(message || '').trim();
        if (!text) {
            this.clearCellError(control);
            return;
        }
        let note = control.dataset.matrixErrorId ? this.doc.getElementById(control.dataset.matrixErrorId) : null;
        if (!note) {
            errorSequence += 1;
            note = this.doc.createElement('span');
            note.id = `adasi-matrix-error-${errorSequence}`;
            note.hidden = true;
            note.dataset.matrixCellError = 'client';
            control.closest('td, th')?.append(note);
            control.dataset.matrixErrorId = note.id;
        }
        note.textContent = text;
        control.setAttribute('aria-invalid', 'true');
        const ids = new Set((control.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean));
        ids.add(note.id);
        control.setAttribute('aria-describedby', [...ids].join(' '));
        if (this.doc.activeElement === control) this.showErrorFor(control);
    }

    clearCellError(control) {
        if (!control) return;
        const id = control.dataset.matrixErrorId;
        if (id) {
            this.doc.getElementById(id)?.remove();
            delete control.dataset.matrixErrorId;
            const ids = (control.getAttribute('aria-describedby') || '').split(/\s+/).filter((value) => value && value !== id);
            if (ids.length) control.setAttribute('aria-describedby', ids.join(' '));
            else control.removeAttribute('aria-describedby');
        }
        control.removeAttribute('aria-invalid');
        if (this.doc.activeElement === control) this.hideError();
    }

    /** Server-rendered `@error` blocks marked `data-matrix-cell-error` become cell errors. */
    adoptServerErrors(root) {
        root.querySelectorAll?.('[data-matrix-cell-error]:not([data-matrix-cell-error="client"])').forEach((note) => {
            const control = cellControls(note.closest('td, th'))[0];
            if (!control || !note.textContent.trim()) return;
            if (!note.id) {
                errorSequence += 1;
                note.id = `adasi-matrix-error-${errorSequence}`;
            }
            control.setAttribute('aria-invalid', 'true');
            const ids = new Set((control.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean));
            ids.add(note.id);
            control.setAttribute('aria-describedby', [...ids].join(' '));
        });
    }

    /**
     * Text for the floating error popover. Returns '' when the cell already shows
     * its message inline, so a visible @error line is never repeated on top of itself.
     */
    messageFor(control) {
        const invalid = control.getAttribute('aria-invalid') === 'true' || control.classList.contains('is-invalid');
        if (!invalid) return '';
        const described = (control.getAttribute('aria-describedby') || '').split(/\s+/)
            .map((id) => (id ? this.doc.getElementById(id) : null))
            .filter((node) => node && (node.matches(ERROR_TEXT_SELECTOR) || node.hasAttribute('data-async-field-error')));
        const local = Array.from(control.closest('td, th')?.querySelectorAll(ERROR_TEXT_SELECTOR) || []);
        const nodes = [...new Set([...described, ...local])].filter((node) => node.textContent.trim());
        if (nodes.some((node) => node.dataset.matrixCellError !== 'client' && isVisible(node))) return '';
        const text = nodes.map((node) => node.textContent.trim());
        return [...new Set(text)].join(' ') || control.validationMessage || '';
    }

    ensureErrorPopover() {
        if (this.errorPopover?.isConnected) return this.errorPopover;
        const popover = this.doc.createElement('div');
        popover.className = 'ui-matrix-error-popover';
        popover.setAttribute('aria-hidden', 'true');
        popover.hidden = true;
        this.doc.body.append(popover);
        this.errorPopover = popover;
        return popover;
    }

    showErrorFor(control) {
        const message = this.messageFor(control);
        if (!message) {
            this.hideError();
            return;
        }
        const popover = this.ensureErrorPopover();
        popover.textContent = message;
        popover.hidden = false;
        if (!positionFloating(popover, control, { width: 280, minWidth: 160, align: 'start' })) this.hideError();
    }

    hideError() {
        if (this.errorPopover) this.errorPopover.hidden = true;
    }

    /* Sticky offsets ----------------------------------------------- */

    syncSticky() {
        const headRow = Array.from(this.table.tHead?.rows || []).find((row) => row.querySelector('[data-matrix-sticky]'));
        if (!headRow) return;
        const cells = Array.from(headRow.cells);
        const measure = (cell) => cell.getBoundingClientRect().width;
        const starts = cells.filter((cell) => cell.dataset.matrixSticky === 'start');
        const ends = cells.filter((cell) => cell.dataset.matrixSticky === 'end').reverse();
        const left = computeStickyOffsets(starts.map(measure));
        const right = computeStickyOffsets(ends.map(measure));
        const offsets = new Map();
        starts.forEach((cell, index) => offsets.set(cell.dataset.matrixCol, ['--ui-sticky-col-left', `${left[index]}px`]));
        ends.forEach((cell, index) => offsets.set(cell.dataset.matrixCol, ['--ui-sticky-col-right', `${right[index]}px`]));
        this.offsets = offsets;
        this.applySticky(this.table);
    }

    applySticky(root) {
        if (!this.offsets.size) return;
        const cells = root.matches?.('[data-matrix-col]') ? [root] : [];
        root.querySelectorAll?.('[data-matrix-col]').forEach((cell) => cells.push(cell));
        cells.forEach((cell) => {
            const offset = this.offsets.get(cell.dataset.matrixCol);
            if (offset && cell.style.getPropertyValue(offset[0]) !== offset[1]) cell.style.setProperty(offset[0], offset[1]);
        });
    }

    observeSticky() {
        const schedule = () => {
            if (this.frame) return;
            this.frame = this.view.requestAnimationFrame(() => {
                this.frame = 0;
                this.syncSticky();
            });
        };
        schedule();
        const headCells = Array.from(this.table.tHead?.querySelectorAll('[data-matrix-sticky]') || []);
        if (headCells.length && typeof this.view.ResizeObserver === 'function') {
            const resizeObserver = new this.view.ResizeObserver(schedule);
            headCells.forEach((cell) => resizeObserver.observe(cell));
            this.cleanups.push(() => resizeObserver.disconnect());
        } else {
            this.view.addEventListener('resize', schedule);
            this.cleanups.push(() => this.view.removeEventListener('resize', schedule));
        }
        if (typeof this.view.MutationObserver === 'function') {
            // Rows added later (add/duplicate/import) receive the measured offsets and error wiring.
            const mutationObserver = new this.view.MutationObserver((records) => {
                records.forEach((record) => record.addedNodes.forEach((node) => {
                    if (node.nodeType !== 1) return;
                    this.applySticky(node);
                    this.adoptServerErrors(node);
                }));
            });
            mutationObserver.observe(this.table, { childList: true, subtree: true });
            this.cleanups.push(() => mutationObserver.disconnect());
        }
    }

    destroy() {
        this.table.removeEventListener('keydown', this.onKeydown);
        this.table.removeEventListener('focusin', this.onFocusIn);
        this.table.removeEventListener('focusout', this.onFocusOut);
        this.table.removeEventListener('pointerover', this.onPointerOver);
        this.table.removeEventListener('pointerout', this.onPointerOut);
        this.doc.removeEventListener('scroll', this.hideError, true);
        this.cleanups.splice(0).forEach((cleanup) => cleanup());
        this.errorPopover?.remove();
        if (this.frame) this.view.cancelAnimationFrame?.(this.frame);
        delete this.table.dataset.adasiMatrixReady;
        registry.delete(this.table);
    }
}

export function getAdasiMatrixGrid(table) {
    return table ? registry.get(table) || null : null;
}

export function bootAdasiMatrixGrids(root = document) {
    const tables = [];
    if (root?.matches?.(MATRIX_SELECTOR)) tables.push(root);
    root?.querySelectorAll?.(MATRIX_SELECTOR).forEach((table) => tables.push(table));
    return tables.map((table) => {
        if (!registry.has(table)) registry.set(table, new AdasiMatrixGrid(table));
        return registry.get(table);
    });
}

if (typeof window !== 'undefined' && !window.AdasiMatrixGrid) {
    window.AdasiMatrixGrid = Object.freeze({
        boot: bootAdasiMatrixGrids,
        get: getAdasiMatrixGrid,
        setCellError: (control, message) => getAdasiMatrixGrid(control?.closest?.(MATRIX_SELECTOR))?.setCellError(control, message),
        clearCellError: (control) => getAdasiMatrixGrid(control?.closest?.(MATRIX_SELECTOR))?.clearCellError(control),
    });
}
