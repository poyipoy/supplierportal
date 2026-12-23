/**
 * Shared helpers & Pure-DOM text/numeric cell editor for ADASI AG Grid quick inline editing.
 * Re-exports `createInlineSelectEditorClass` and `createInlineDateEditorClass` for unified imports.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, `eval`,
 * and zero native browser date inputs.
 */

import { formatTemplate } from './adasi-ag-dom.js';
export { createInlineSelectEditorClass } from './adasi-ag-inline-select-editor.js';
export { createInlineDateEditorClass } from './adasi-ag-inline-date-editor.js';

const START_KEYS_ALLOWED = new Set(['Enter', 'F2', 'Tab']);

export function isImeComposing(event) {
    return Boolean(event?.isComposing || event?.keyCode === 229);
}

export function isCancelKey(event) {
    return event?.key === 'Escape';
}

export function isSaveHotkey(event) {
    return Boolean((event?.ctrlKey || event?.metaKey) && !event?.altKey && String(event?.key || '').toLowerCase() === 's');
}

export function shouldAllowEditorStartKey(eventKey) {
    if (eventKey === null || eventKey === undefined || eventKey === '') return true;
    return START_KEYS_ALLOWED.has(eventKey);
}

export function findSiblingEditableColumn(api, node, currentColumn, backwards = false) {
    if (!api || !node || typeof api.getAllDisplayedColumns !== 'function') return null;
    const cols = api.getAllDisplayedColumns() || [];
    const currentId = currentColumn?.getColId?.() || currentColumn?.colId || '';
    const startIdx = cols.findIndex((col) => (col?.getColId?.() || col?.colId || '') === currentId);
    if (startIdx === -1) return null;

    const delta = backwards ? -1 : 1;
    for (let i = startIdx + delta; i >= 0 && i < cols.length; i += delta) {
        const candidate = cols[i];
        if (typeof candidate?.isCellEditable === 'function' && candidate.isCellEditable(node)) {
            return candidate;
        }
    }
    return null;
}

export function resolveEditorContext(params) {
    const inlineCfg = params?.inlineConfig || params?.colDef?.inline || {};
    const rowId = params?.node?.data?.id !== undefined && params?.node?.data?.id !== null
        ? String(params.node.data.id)
        : '';
    const colKey = String(params?.column?.getColId?.() || params?.colDef?.colId || params?.colDef?.field || '');
    const initialRaw = typeof params?.getInitialEditValue === 'function'
        ? params.getInitialEditValue(rowId, colKey, params)
        : (params?.value ?? null);
    const cellError = typeof params?.getCellError === 'function'
        ? params.getCellError(rowId, colKey)
        : null;
    const baselineMeta = typeof params?.getBaselineMeta === 'function'
        ? params.getBaselineMeta(rowId)
        : null;

    return {
        inlineCfg,
        rowId,
        colKey,
        initialValue: initialRaw === null || initialRaw === undefined ? '' : String(initialRaw),
        cellError,
        baselineMeta,
        headerName: String(params?.colDef?.headerName || colKey),
    };
}

export function restoreCellFocus(params) {
    const api = params?.api;
    if (!api) return;
    if (typeof params.rowIndex === 'number' && params.column) {
        api.setFocusedCell?.(params.rowIndex, params.column, params.node?.rowPinned || null);
    }
}

export function commitAndMoveTab(params, backwards, win, markCommitted, onTabMove) {
    markCommitted();
    const api = params?.api;
    const nextCol = findSiblingEditableColumn(api, params?.node, params?.column, backwards);
    api?.stopEditing?.(false);

    const runFocus = () => {
        if (nextCol && typeof params?.rowIndex === 'number') {
            const colId = nextCol.getColId?.() || nextCol.colId;
            api?.ensureColumnVisible?.(nextCol);
            api?.setFocusedCell?.(params.rowIndex, nextCol, params.node?.rowPinned || null);
            api?.startEditingCell?.({ rowIndex: params.rowIndex, colKey: colId, rowPinned: params.node?.rowPinned || null });
        } else {
            restoreCellFocus(params);
        }
        onTabMove?.(params, nextCol);
    };

    if (typeof win?.requestAnimationFrame === 'function') {
        win.requestAnimationFrame(runFocus);
    } else {
        setTimeout(runFocus, 0);
    }
}

export function cancelEditSession(params, markCancelled) {
    markCancelled();
    params?.api?.stopEditing?.(true);
    restoreCellFocus(params);
}

export function createInlineInputEditorClass({
    numeric = false,
    i18n = {},
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    onSaveShortcut = null,
    onTabMove = null,
} = {}) {
    const inlineT = i18n?.inline || {};

    return class AdasiInlineInputEditor {
        init(params) {
            this.params = params || {};
            this.ownerDoc = doc || params?.eGridDiv?.ownerDocument || document;
            this.ownerWin = win || this.ownerDoc?.defaultView || (typeof window !== 'undefined' ? window : null);
            this.cancelled = false;
            this.blocked = !shouldAllowEditorStartKey(this.params.eventKey);

            const ctx = resolveEditorContext(this.params);
            this.ctx = ctx;

            const wrap = this.ownerDoc.createElement('div');
            wrap.className = `ui-ag-inline-editor ui-ag-inline-editor--${numeric ? 'number' : 'text'}`;
            if (ctx.cellError) wrap.classList.add('is-invalid');

            const input = this.ownerDoc.createElement('input');
            input.type = 'text';
            input.className = 'ui-ag-inline-editor__input ui-focus-ring';
            if (numeric) {
                const scale = Number(ctx.inlineCfg?.scale ?? ctx.inlineCfg?.precision ?? 0);
                input.setAttribute('inputmode', scale > 0 || ctx.inlineCfg?.editor === 'decimal' ? 'decimal' : 'numeric');
                wrap.classList.add('ui-tabular-nums');
            }
            if (Number.isInteger(ctx.inlineCfg?.maxLength) && ctx.inlineCfg.maxLength > 0) {
                input.maxLength = ctx.inlineCfg.maxLength;
            }
            input.autocomplete = 'off';
            input.spellcheck = false;
            input.value = ctx.initialValue;
            input.setAttribute('aria-label', formatTemplate(inlineT.edit_input_label || 'Edit :column', { column: ctx.headerName }));
            if (ctx.inlineCfg?.required) input.setAttribute('aria-required', 'true');
            if (ctx.cellError) {
                input.setAttribute('aria-invalid', 'true');
                input.setAttribute('aria-description', String(ctx.cellError));
            }

            this.onKeyDown = (event) => {
                if (isImeComposing(event)) return;
                if (isSaveHotkey(event)) {
                    event.preventDefault();
                    event.stopPropagation();
                    this.cancelled = false;
                    onSaveShortcut?.();
                    return;
                }
                if (isCancelKey(event)) {
                    event.preventDefault();
                    event.stopPropagation();
                    cancelEditSession(this.params, () => { this.cancelled = true; });
                    return;
                }
                if (event.key === 'Tab') {
                    event.preventDefault();
                    event.stopPropagation();
                    commitAndMoveTab(this.params, Boolean(event.shiftKey), this.ownerWin, () => { this.cancelled = false; }, onTabMove);
                    return;
                }
                if (event.key === 'Enter') {
                    event.preventDefault();
                    event.stopPropagation();
                    this.cancelled = false;
                    this.params.api?.stopEditing?.(false);
                    restoreCellFocus(this.params);
                    return;
                }
                if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End', 'PageUp', 'PageDown', 'Backspace', 'Delete'].includes(event.key)) {
                    event.stopPropagation();
                }
            };

            input.addEventListener('keydown', this.onKeyDown);
            wrap.appendChild(input);

            this.gui = wrap;
            this.input = input;
        }

        getGui() {
            return this.gui;
        }

        afterGuiAttached() {
            if (this.blocked || !this.input) return;
            this.input.focus?.();
            this.input.select?.();
        }

        focusIn() {
            this.input?.focus?.();
        }

        getValue() {
            return this.input ? this.input.value : this.ctx.initialValue;
        }

        isCancelBeforeStart() {
            return this.blocked;
        }

        isCancelAfterEnd() {
            return this.cancelled;
        }

        destroy() {
            if (this.input && this.onKeyDown) {
                this.input.removeEventListener('keydown', this.onKeyDown);
            }
        }
    };
}
