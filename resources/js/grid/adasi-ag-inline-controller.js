/**
 * Infor LN Buffered Quick Inline Editing Orchestrator for ADASI AG Grid.
 *
 * Coordinates dirty buffering, Command vs Input keyboard grammar, `Save (s)`,
 * `Save & Exit (e)`, `Revert (z)`, `Ctrl+S`/`Cmd+S`, batch `PATCH` submission,
 * per-cell errors, `409 Conflict` reload recovery, 3-choice window/filter/sort guards,
 * and `window.AdasiUnsaved` integration.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { cloneGridIcon, formatTemplate, isSafeGridUrl, setElHidden, syncGridFooterVisibility } from './adasi-ag-dom.js';
import { formatGridIsoDate, parseGridDateInput } from './adasi-ag-calendar-dom.js';
import { createInlineStateStore, resolveInlineOptions } from './adasi-ag-inline-state.js';
import { createInlineGuardDialog } from './adasi-ag-inline-dialog.js';
import { findSiblingEditableColumn } from './adasi-ag-inline-editors.js';
import { shouldIgnoreGridShortcut } from './adasi-ag-interactions.js';
import { areSingleKeyShortcutsEnabled } from './adasi-ag-toolbar.js';

export function createInlineGridController({
    container,
    viewportEl,
    gridId,
    config = {},
    columns = [],
    i18n = {},
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    fetchFn = null,
    getGridApi,
    getPrimaryGridId = null,
    announce = () => {},
    listen = () => {},
    onRowsUpdated = null,
} = {}) {
    const inlineEditUrl = isSafeGridUrl(config?.inlineEditUrl) ? String(config.inlineEditUrl).trim() : '';
    if (!inlineEditUrl) return null;

    const inlineExitUrl = isSafeGridUrl(config?.inlineExitUrl) ? String(config.inlineExitUrl).trim() : '';
    const t = i18n?.inline || {};
    const store = createInlineStateStore({ columns });
    const guardDialog = createInlineGuardDialog({ hostEl: container, doc, i18n });
    container.dataset.gridInlineEnabled = 'true';

    let lastHydratedRowsRef = null;
    if (Array.isArray(config.initialRows) && config.initialRows.length > 0) {
        lastHydratedRowsRef = config.initialRows;
        store.hydrateRows(config.initialRows);
    }

    let isSaving = false;
    let cellEditingCount = 0;
    let networkErrorMessage = null;
    let bannerDismissed = false;

    const saveBtns = Array.from(container.querySelectorAll?.('[data-adasi-grid-save]') || []);
    const saveExitBtns = Array.from(container.querySelectorAll?.('[data-adasi-grid-save-exit]') || []);
    const revertBtns = Array.from(container.querySelectorAll?.('[data-adasi-grid-revert]') || []);
    const statusEl = container.querySelector?.('[data-adasi-grid-inline-status]') || null;
    const bannerEl = container.querySelector?.('[data-adasi-grid-inline-banner]') || null;

    const buildStatusText = (summary = store.getSummary()) => {
        if (!summary.isDirty) return '';
        if (summary.dirtyCellCount === 1) {
            const fallbackOne = summary.dirtyRowCount === 1
                ? 'Modify: 1 unsaved cell in 1 row'
                : 'Modify: 1 unsaved cell in :rows rows';
            return formatTemplate(t.dirty_status_one || fallbackOne, { rows: summary.dirtyRowCount });
        }
        const fallbackMany = summary.dirtyRowCount === 1
            ? 'Modify: :cells unsaved cells in 1 row'
            : 'Modify: :cells unsaved cells in :rows rows';
        return formatTemplate(t.dirty_status_many || fallbackMany, {
            cells: summary.dirtyCellCount,
            rows: summary.dirtyRowCount,
        });
    };

    const setActionDisabled = (btn, disabled) => {
        btn.setAttribute('aria-disabled', disabled ? 'true' : 'false');
        if (btn.classList?.contains?.('ui-button')) {
            btn.disabled = Boolean(disabled);
        }
    };

    const focusCellTarget = (rowId, colKey = null) => {
        const api = getGridApi?.();
        if (!api) return;
        const rowNode = api.getRowNode?.(String(rowId));
        if (!rowNode || typeof rowNode.rowIndex !== 'number') return;

        const displayedCols = api.getAllDisplayedColumns?.() || [];
        let targetCol = colKey
            ? displayedCols.find((c) => (c?.getColId?.() || c?.colId) === String(colKey))
            : null;
        if (!targetCol) {
            targetCol = displayedCols.find((c) => typeof c?.isCellEditable === 'function' && c.isCellEditable(rowNode));
        }
        if (!targetCol) targetCol = displayedCols[0];
        if (!targetCol) return;

        api.ensureIndexVisible?.(rowNode.rowIndex);
        api.ensureColumnVisible?.(targetCol);
        api.setFocusedCell?.(rowNode.rowIndex, targetCol, null);
        if (store.isCellEditable(rowId, targetCol.getColId?.() || targetCol.colId)) {
            api.startEditingCell?.({ rowIndex: rowNode.rowIndex, colKey: targetCol.getColId?.() || targetCol.colId });
        }
    };

    const acceptServerRowAndRefresh = (rowId) => {
        const updatedRow = store.acceptServerRow(rowId);
        if (!updatedRow) return;
        bannerDismissed = false;
        const api = getGridApi?.();
        const node = api?.getRowNode?.(String(rowId));
        if (node && typeof node.setData === 'function') {
            node.setData(updatedRow);
        }
        api?.refreshCells?.({ force: true });
        onRowsUpdated?.([updatedRow]);
        syncUi();
        const msg = t.row_reloaded || 'Row reloaded with latest data.';
        announce(msg);
        win?.AdasiToast?.info?.(msg);
    };

    const renderBanner = (summary) => {
        if (!bannerEl || !doc) return;
        const hasNetworkErr = Boolean(networkErrorMessage);
        const hasRowErrors = summary.errorRowCount > 0;
        if (bannerDismissed || (!hasNetworkErr && !hasRowErrors)) {
            setElHidden(bannerEl, true);
            bannerEl.replaceChildren?.();
            return;
        }

        const card = doc.createElement('div');
        card.className = 'ui-ag-inline-banner__inner';

        const header = doc.createElement('div');
        header.className = 'ui-ag-inline-banner__header';

        const left = doc.createElement('div');
        left.className = 'ui-ag-inline-banner__title-group';
        const icon = cloneGridIcon(container, 'inline-error', doc) || cloneGridIcon(container, 'triangle-alert', doc);
        if (icon) left.appendChild(icon);

        const summarySpan = doc.createElement('span');
        summarySpan.className = 'ui-ag-inline-banner__summary';
        if (hasNetworkErr) {
            summarySpan.textContent = networkErrorMessage;
        } else {
            summarySpan.textContent = summary.errorRowCount === 1
                ? (t.banner_errors_one || '1 row needs attention.')
                : formatTemplate(t.banner_errors_many || ':count rows need attention.', { count: summary.errorRowCount });
        }
        left.appendChild(summarySpan);
        header.appendChild(left);

        const controls = doc.createElement('div');
        controls.className = 'ui-ag-inline-banner__actions';
        const firstErr = summary.errorEntries[0] || null;
        if (firstErr) {
            const firstCol = firstErr.fields?.keys?.().next?.().value || null;
            const jumpBtn = doc.createElement('button');
            jumpBtn.type = 'button';
            jumpBtn.className = 'ui-ag-inline-banner__btn ui-focus-ring';
            jumpBtn.textContent = t.jump_to_error || 'Jump to first error';
            jumpBtn.addEventListener('click', () => focusCellTarget(firstErr.id, firstCol === '_row' ? null : firstCol));
            controls.appendChild(jumpBtn);
        }
        const closeBtn = doc.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'ui-ag-inline-banner__close ui-focus-ring';
        closeBtn.setAttribute('data-inline-banner-dismiss', 'true');
        closeBtn.setAttribute('aria-label', i18n?.toolbar?.close || 'Close');
        const closeSvg = cloneGridIcon(container, 'x', doc);
        if (closeSvg) closeBtn.appendChild(closeSvg);
        else closeBtn.textContent = '\u00d7';
        closeBtn.addEventListener('click', () => {
            bannerDismissed = true;
            setElHidden(bannerEl, true);
            bannerEl.replaceChildren?.();
        });
        controls.appendChild(closeBtn);
        header.appendChild(controls);
        card.appendChild(header);

        if (summary.errorEntries.length > 0) {
            const list = doc.createElement('ul');
            list.className = 'ui-ag-inline-banner__list';
            for (const entry of summary.errorEntries.slice(0, 4)) {
                const li = doc.createElement('li');
                li.className = 'ui-ag-inline-banner__item';

                const msgSpan = doc.createElement('span');
                msgSpan.className = 'ui-ag-inline-banner__msg';
                msgSpan.textContent = entry.message || t.save_failed || 'Validation failed.';
                li.appendChild(msgSpan);

                if (entry.type === 'conflict' && entry.currentRow) {
                    const reloadBtn = doc.createElement('button');
                    reloadBtn.type = 'button';
                    reloadBtn.className = 'ui-ag-inline-banner__btn ui-ag-inline-banner__btn--conflict ui-focus-ring';
                    reloadBtn.setAttribute('data-inline-reload-row', String(entry.id));
                    reloadBtn.textContent = t.reload_latest || 'Reload latest row';
                    reloadBtn.addEventListener('click', () => acceptServerRowAndRefresh(entry.id));
                    li.appendChild(reloadBtn);
                }
                list.appendChild(li);
            }
            card.appendChild(list);
        }

        bannerEl.replaceChildren?.(card);
        setElHidden(bannerEl, false);
    };

    const renderStatusIndicator = (text, iconName) => {
        if (!statusEl) return;
        if (!doc || typeof doc.createElement !== 'function') {
            statusEl.textContent = text;
            return;
        }
        const nodes = [];
        const iconSvg = iconName ? cloneGridIcon(container, iconName, doc) : null;
        if (iconSvg) {
            const iconWrap = doc.createElement('span');
            iconWrap.className = 'ui-ag-statusbar__inline-icon';
            iconWrap.setAttribute('aria-hidden', 'true');
            iconWrap.appendChild(iconSvg);
            nodes.push(iconWrap);
        }
        const txt = doc.createElement('span');
        txt.className = 'ui-ag-statusbar__inline-text';
        txt.textContent = text;
        nodes.push(txt);
        if (typeof statusEl.replaceChildren === 'function') {
            statusEl.replaceChildren(...nodes);
        } else {
            statusEl.textContent = text;
        }
    };

    const syncUi = () => {
        const summary = store.getSummary();
        const dirty = summary.isDirty;

        container.dataset.gridInlineDirty = dirty ? 'true' : 'false';
        container.dataset.gridInlineSaving = isSaving ? 'true' : 'false';

        for (const btn of saveBtns) {
            setActionDisabled(btn, !dirty || isSaving);
            btn.classList?.toggle?.('is-busy', isSaving);
        }
        for (const btn of saveExitBtns) {
            setActionDisabled(btn, !dirty || isSaving);
        }
        for (const btn of revertBtns) {
            setActionDisabled(btn, !dirty || isSaving);
        }

        if (statusEl) {
            if (isSaving) {
                renderStatusIndicator(t.saving || 'Saving changes...', 'refresh-cw');
                setElHidden(statusEl, false);
            } else if (dirty) {
                renderStatusIndicator(buildStatusText(summary), 'pencil');
                setElHidden(statusEl, false);
            } else {
                statusEl.replaceChildren?.();
                statusEl.textContent = '';
                setElHidden(statusEl, true);
            }
            const footerEl = statusEl.closest?.('[data-adasi-grid-footer]')
                || container?.querySelector?.('[data-adasi-grid-footer]');
            syncGridFooterVisibility(footerEl);
        }

        renderBanner(summary);
        win?.AdasiUnsaved?.isDirty?.();
    };

    const buildDraftCellOverlay = (rowId, colKey, baseCell) => {
        const id = rowId !== null && rowId !== undefined ? String(rowId) : '';
        const key = String(colKey || '');
        const dirty = id !== '' && store.isCellDirty(id, key);
        const cellError = id !== '' ? store.getCellError(id, key) : null;
        const rowErr = id !== '' ? store.getRowErrors(id) : null;

        if (!dirty) {
            return { cell: baseCell, dirty: false, error: cellError, rowError: rowErr };
        }

        const nextVal = store.getValue(id, key);
        const colCfg = store.getColumnInlineConfig(key);
        const baseline = store.getBaseline(id);
        const editor = String(colCfg?.editor || 'text').toLowerCase();

        let overlayCell = baseCell ? { ...baseCell } : { type: 'text', raw: null, formatted: '—' };

        if (editor === 'select') {
            const opts = resolveInlineOptions({ colId: key, field: key, inline: colCfg }, baseline);
            const matched = opts.find((o) => String(o?.value ?? '') === String(nextVal ?? ''));
            if (nextVal === null || nextVal === '') {
                const emptyLabel = '—';
                if (overlayCell.type === 'status') {
                    overlayCell = { ...overlayCell, raw: nextVal, label: emptyLabel, formatted: emptyLabel, tone: 'neutral', subtitle: undefined };
                } else {
                    overlayCell = { ...overlayCell, raw: null, formatted: emptyLabel, subtitle: undefined, subtitle_tone: undefined };
                }
            } else if (matched) {
                if (overlayCell.type === 'status') {
                    overlayCell = {
                        ...overlayCell,
                        raw: matched.value,
                        label: matched.label,
                        formatted: matched.label,
                        tone: matched.tone || overlayCell.tone || 'neutral',
                        subtitle: undefined,
                    };
                } else {
                    overlayCell = {
                        ...overlayCell,
                        raw: matched.value,
                        formatted: matched.label,
                        subtitle: undefined,
                        subtitle_tone: undefined,
                    };
                }
            }
        } else if (editor === 'date') {
            const parsed = parseGridDateInput(nextVal);
            const formatted = parsed ? formatGridIsoDate(parsed.iso, { doc, win }) : (nextVal ? String(nextVal) : '—');
            overlayCell = { ...overlayCell, type: 'date', raw: nextVal, formatted };
        } else if (editor === 'number' || editor === 'decimal') {
            const hasVal = nextVal !== null && nextVal !== undefined && String(nextVal) !== '';
            const formatted = hasVal
                ? (overlayCell.unit ? `${String(nextVal)} ${overlayCell.unit}` : String(nextVal))
                : '—';
            overlayCell = { ...overlayCell, type: 'number', raw: nextVal, formatted };
        } else {
            const hasVal = nextVal !== null && nextVal !== undefined && String(nextVal) !== '';
            overlayCell = {
                ...overlayCell,
                type: overlayCell.type === 'link' ? 'text' : (overlayCell.type || 'text'),
                raw: nextVal,
                formatted: hasVal ? String(nextVal) : '—',
            };
        }

        return { cell: overlayCell, dirty: true, error: cellError, rowError: rowErr };
    };

    const readCsrfToken = () => String(doc?.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.('content') || '');

    const save = async () => {
        if (isSaving) return { ok: false, busy: true };
        networkErrorMessage = null;
        bannerDismissed = false;

        const api = getGridApi?.();
        if (api?.getEditingCells?.()?.length > 0) {
            api.stopEditing(false);
            await Promise.resolve();
        }

        const payload = store.buildBatchPayload();
        if (payload.rows.length === 0) {
            syncUi();
            return { ok: true, saved: 0 };
        }

        if (typeof fetchFn !== 'function') {
            return { ok: false };
        }

        isSaving = true;
        syncUi();

        try {
            const response = await fetchFn(inlineEditUrl, {
                method: 'PATCH',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': readCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(payload),
            });

            if (response.status === 401 || response.status === 419) {
                win?.AdasiSessionSync?.handleActionResponse?.(response);
                return { ok: false, sessionExpired: true };
            }

            let data = null;
            try {
                data = await response.json();
            } catch {
                data = null;
            }

            if (!data || !Array.isArray(data.results)) {
                networkErrorMessage = t.network_error || 'Connection error while saving changes. Your edits stay in your draft.';
                announce(networkErrorMessage);
                win?.AdasiToast?.error?.(networkErrorMessage);
                return { ok: false, networkError: true };
            }

            const outcome = store.applyBatchResponse(data);
            for (const [savedId, savedRow] of outcome.savedRows.entries()) {
                const node = api?.getRowNode?.(savedId);
                if (node && typeof node.setData === 'function') {
                    node.setData(savedRow);
                }
            }
            api?.refreshCells?.({ force: true });
            if (outcome.savedRows.size > 0) {
                onRowsUpdated?.([...outcome.savedRows.values()]);
            }

            const CustomEvt = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
            if (CustomEvt && container?.dispatchEvent) {
                container.dispatchEvent(new CustomEvt('adasi:ag-grid:inline-saved', {
                    bubbles: true,
                    detail: { gridId, outcome, summary: store.getSummary() },
                }));
            }

            if (outcome.failed === 0 && outcome.conflicts === 0 && !store.isDirty()) {
                const msg = outcome.saved === 1
                    ? (t.saved_one || 'Saved 1 row.')
                    : formatTemplate(t.saved_many || 'Saved :count rows.', { count: outcome.saved });
                announce(msg);
                win?.AdasiToast?.success?.(msg);
                return { ok: true, outcome };
            }

            if (outcome.saved > 0) {
                const failedTotal = outcome.failed + outcome.conflicts;
                const savedNoun = outcome.saved === 1 ? 'row' : 'rows';
                const failedNoun = failedTotal === 1 ? 'row needs' : 'rows need';
                const partialMsg = formatTemplate(t.partial_saved || `Saved :saved ${savedNoun}. :failed ${failedNoun} attention.`, {
                    saved: outcome.saved,
                    failed: failedTotal,
                });
                announce(partialMsg);
                win?.AdasiToast?.warning?.(partialMsg);
            } else {
                const failMsg = t.save_failed || 'Could not save some changes. Review highlighted cells.';
                announce(failMsg);
                win?.AdasiToast?.error?.(failMsg);
            }
            if (outcome.firstErrorTarget?.rowId) {
                focusCellTarget(outcome.firstErrorTarget.rowId, outcome.firstErrorTarget.colKey);
            }
            return { ok: false, outcome };
        } catch {
            networkErrorMessage = t.network_error || 'Connection error while saving changes. Your edits stay in your draft.';
            announce(networkErrorMessage);
            win?.AdasiToast?.error?.(networkErrorMessage);
            return { ok: false, networkError: true };
        } finally {
            isSaving = false;
            syncUi();
        }
    };

    const saveAndExit = async () => {
        const res = await save();
        if (!res.ok) return false;

        try {
            const shell = win?.parent && win.parent !== win ? win.parent.AdasiWorkspaceShell : null;
            if (shell && typeof shell.closeCurrentFrame === 'function') {
                const closed = await shell.closeCurrentFrame(win);
                if (closed === true) return true;
            }
        } catch { /* ignore cross-origin */ }

        if (inlineExitUrl && win?.location) {
            if (typeof win.AdasiNavigateUrl === 'function') {
                win.AdasiNavigateUrl(inlineExitUrl);
            } else {
                win.location.assign(inlineExitUrl);
            }
            return true;
        }
        return true;
    };

    const performRevertAll = () => {
        getGridApi?.()?.stopEditing?.(true);
        store.revertAll();
        networkErrorMessage = null;
        bannerDismissed = false;
        getGridApi?.()?.refreshCells?.({ force: true });
        syncUi();
        const msg = t.reverted || 'Unsaved changes discarded.';
        announce(msg);
        win?.AdasiToast?.info?.(msg);
    };

    const revertAllWithConfirm = async () => {
        if (!store.isDirty() || isSaving) return false;
        const statusText = buildStatusText();
        const confirmText = formatTemplate(
            t.revert_confirm_text || 'Discard all unsaved inline edits (:status)?',
            { status: statusText },
        );

        if (typeof win?.AdasiAlert?.confirmDanger === 'function') {
            const res = await win.AdasiAlert.confirmDanger({
                title: t.revert_confirm_title || 'Discard unsaved changes?',
                text: confirmText,
                confirmText: t.revert_confirm_button || 'Discard Changes',
                cancelText: t.guard_cancel || 'Cancel',
            });
            if (!res?.isConfirmed) return false;
        } else if (typeof win?.confirm === 'function' && !win.confirm(confirmText)) {
            return false;
        }
        performRevertAll();
        return true;
    };

    const guardTransition = async (proceedFn, { onCancel = null } = {}) => {
        if (!store.isDirty()) {
            return await proceedFn();
        }

        const choice = await guardDialog.promptChoice({ statusText: buildStatusText() });
        if (choice === 'save') {
            const res = await save();
            if (res.ok) {
                return await proceedFn();
            }
            onCancel?.();
            return false;
        }
        if (choice === 'discard') {
            performRevertAll();
            return await proceedFn();
        }
        onCancel?.();
        return false;
    };

    const handleTabToNextCell = (params) => {
        if (!params?.editing || !params.previousCellPosition) return params?.nextCellPosition ?? false;
        const api = params.api;
        const prev = params.previousCellPosition;
        const rowNode = api?.getDisplayedRowAtIndex?.(prev.rowIndex);
        const sibling = findSiblingEditableColumn(api, rowNode, prev.column, Boolean(params.backwards));
        if (sibling) {
            return { rowIndex: prev.rowIndex, column: sibling, rowPinned: prev.rowPinned || null };
        }
        api?.stopEditing?.(false);
        return true;
    };

    const isCellEditableEvent = (event) => {
        const cellEl = event?.target?.closest?.('.ag-cell[col-id]');
        const rowEl = cellEl?.closest?.('.ag-row[row-index]:not(.ag-row-pinned)');
        const idx = rowEl ? Number(rowEl.getAttribute('row-index')) : NaN;
        const colId = cellEl?.getAttribute?.('col-id') || '';
        if (!colId || !Number.isInteger(idx) || idx < 0) return false;
        const node = getGridApi?.()?.getDisplayedRowAtIndex?.(idx);
        return Boolean(node?.data?.id && store.isCellEditable(node.data.id, colId));
    };

    const isFocusedInOwnGrid = (target) => {
        if (!target) return false;
        if (container.contains?.(target)) return true;
        return Boolean(cellEditingCount > 0 && target.closest?.('.ag-custom-component-popup'));
    };

    const unregisterDirty = typeof win?.AdasiUnsaved?.registerDirtySource === 'function'
        ? win.AdasiUnsaved.registerDirtySource(() => store.isDirty())
        : null;

    for (const btn of saveBtns) listen(btn, 'click', (e) => { e.preventDefault(); if (btn.getAttribute('aria-disabled') !== 'true') void save(); });
    for (const btn of saveExitBtns) listen(btn, 'click', (e) => { e.preventDefault(); if (btn.getAttribute('aria-disabled') !== 'true') void saveAndExit(); });
    for (const btn of revertBtns) listen(btn, 'click', (e) => { e.preventDefault(); if (btn.getAttribute('aria-disabled') !== 'true') void revertAllWithConfirm(); });

    listen(doc, 'keydown', (event) => {
        if (event.defaultPrevented || event.isComposing || event.keyCode === 229) return;
        const keyLower = String(event.key || '').toLowerCase();

        if ((event.ctrlKey || event.metaKey) && !event.altKey && keyLower === 's') {
            if (!isFocusedInOwnGrid(event.target)) return;
            event.preventDefault();
            event.stopPropagation();
            void save();
            return;
        }

        if (guardDialog.isOpen() || cellEditingCount > 0 || shouldIgnoreGridShortcut(event, doc)) return;
        const primaryId = typeof getPrimaryGridId === 'function' ? getPrimaryGridId() : gridId;
        if (primaryId && primaryId !== gridId && !container.contains?.(event.target)) return;

        if (event.key === 'F2') {
            const focused = getGridApi?.()?.getFocusedCell?.();
            if (!focused || focused.rowPinned) return;
            const node = getGridApi?.()?.getDisplayedRowAtIndex?.(focused.rowIndex);
            const colId = focused.column?.getColId?.() || focused.column?.colId || '';
            if (node?.data?.id && store.isCellEditable(node.data.id, colId)) {
                event.preventDefault();
                getGridApi?.()?.startEditingCell?.({ rowIndex: focused.rowIndex, colKey: colId, key: 'F2' });
            }
            return;
        }

        if (!areSingleKeyShortcutsEnabled(win)) return;
        if (keyLower === 's') {
            if (store.isDirty() && !isSaving) {
                event.preventDefault();
                void save();
            }
        } else if (keyLower === 'e') {
            if (store.isDirty() && !isSaving) {
                event.preventDefault();
                void saveAndExit();
            }
        } else if (keyLower === 'z') {
            if (store.isDirty() && !isSaving) {
                event.preventDefault();
                void revertAllWithConfirm();
            }
        }
    });

    listen(container, 'adasi:ag-grid:loaded', (event) => {
        const rows = event?.detail?.rows;
        if (Array.isArray(rows) && rows !== lastHydratedRowsRef) {
            lastHydratedRowsRef = rows;
            store.hydrateRows(rows);
            networkErrorMessage = null;
            bannerDismissed = false;
            getGridApi?.()?.refreshCells?.({ force: true });
            syncUi();
        }
    });

    listen(container, 'click', (event) => {
        if (!store.isDirty()) return;
        const viewBtn = event.target?.closest?.('[data-adasi-grid-views-apply], [data-adasi-grid-views-reset], [data-adasi-grid-view-id]');
        if (!viewBtn || viewBtn.dataset.inlineGuardBypass === '1') return;
        event.preventDefault();
        event.stopImmediatePropagation();
        void guardTransition(() => {
            viewBtn.dataset.inlineGuardBypass = '1';
            try { viewBtn.click?.(); } finally { delete viewBtn.dataset.inlineGuardBypass; }
        });
    }, true);

    syncUi();

    return Object.freeze({
        isEnabled: () => true,
        isDirty: () => store.isDirty(),
        isSaving: () => isSaving,
        isEditing: () => cellEditingCount > 0 || Boolean(getGridApi?.()?.getEditingCells?.()?.length),
        isCellEditable: (rowId, colKey) => store.isCellEditable(rowId, colKey),
        isCellDirty: (rowId, colKey) => store.isCellDirty(rowId, colKey),
        isCellEditableEvent,
        getValue: (rowId, colKey) => store.getValue(rowId, colKey),
        getCellError: (rowId, colKey) => store.getCellError(rowId, colKey),
        getRowErrors: (rowId) => store.getRowErrors(rowId),
        getBaselineMeta: (rowId) => store.getBaseline(rowId),
        buildDraftCellOverlay,
        onCellEditingStarted: () => { cellEditingCount += 1; },
        onCellEditingStopped: () => { cellEditingCount = Math.max(0, cellEditingCount - 1); },
        onCellValueCommitted: ({ rowId, colKey, newValue }) => {
            if (!rowId || !colKey) return;
            bannerDismissed = false;
            store.stageCell(rowId, colKey, newValue);
            getGridApi?.()?.refreshCells?.({ rowNodes: [getGridApi?.()?.getRowNode?.(rowId)].filter(Boolean), force: true });
            syncUi();
        },
        handleTabToNextCell,
        save,
        saveAndExit,
        revertAll: revertAllWithConfirm,
        guardTransition,
        hydrateRows: (rows) => {
            lastHydratedRowsRef = rows;
            store.hydrateRows(rows);
            networkErrorMessage = null;
            bannerDismissed = false;
            syncUi();
        },
        getEditorSharedParams: () => ({
            i18n,
            doc,
            win,
            hostEl: container,
            onSaveShortcut: () => void save(),
        }),
        destroy() {
            unregisterDirty?.();
            guardDialog.destroy();
            win?.AdasiUnsaved?.isDirty?.();
        },
    });
}
