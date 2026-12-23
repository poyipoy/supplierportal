/**
 * Selection-driven Infor LN Toolbar Command Bridge for ADASI AG Grid.
 *
 * Replaces the per-row Actions column in Flush Infor LN mode. All actions remain strictly
 * server-authorized via `row.actions[]` and `row.meta` (never fabricated client-side).
 *
 * Maps the checked row's server-authorized commands to:
 * - Toolbar Delete icon (`Del`)
 * - Toolbar Duplicate icon (`d`)
 * - Toolbar Print / Export menu (`p`)
 * - Toolbar Document Chain hierarchy icon (`network`, opens Smart Panel)
 * - Toolbar Text / Notes icon (`notebook-text`, opens PR Items Preview or notes popover)
 * - Toolbar Actions dropdown (dynamic top section for checked-row actions)
 * - Row double-click / Enter fallback (opens drill URL or executes row primary action; rows without one
 *   open the record zoom when the grid opts in with `record-dialog`)
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { cloneGridIcon, isSafeGridUrl, isSameOriginGridUrl, setElHidden } from './adasi-ag-dom.js';
import { classifyPortalDocumentAction } from '../document-url-classifier.js';
import {
    buildContextualActionLabel,
    executeMutatingGridAction,
    resolveRowContextLabel,
} from './adasi-ag-actions.js';
import { findDrillAction } from './adasi-ag-drill.js';
import { createGridPrintController } from './adasi-ag-print.js';
import { createMmtDialogController } from './adasi-ag-mmt-dialog.js';
import { createRecordDialogController } from './adasi-ag-record-dialog.js';

const DELETE_KEY_RE = /^(?:delete|remove|cancel|void)/i;
const DUPLICATE_KEY_RE = /^duplicate/i;
const PRINT_KEY_RE = /^(?:print|download|view_.*pdf|export_)/i;
const INTERACTIVE_ROW_TARGET = 'a, button, input, select, textarea, label, [role="button"], .ag-selection-checkbox, .ag-checkbox-input-wrapper, [data-order-qty-control], [data-ag-drill]';

let notesPopoverSeq = 0;

/**
 * Pure classifier mapping a single server row payload to Infor LN toolbar slots.
 */
export function classifyRowCommands(rowData, { drillKey = null } = {}) {
    const empty = {
        deleteAction: null,
        duplicateAction: null,
        printActions: [],
        smartPanelUrl: null,
        previewUrl: null,
        notesText: '',
        menuActions: [],
        primaryAction: null,
    };
    if (!rowData || typeof rowData !== 'object') return empty;

    const rawActions = Array.isArray(rowData.actions) ? rowData.actions : [];
    const safeActions = rawActions.filter((a) => a && typeof a === 'object' && isSafeGridUrl(a.url));
    const enabledActions = safeActions.filter((a) => a.disabled !== true);

    const deleteAction = enabledActions.find((a) => DELETE_KEY_RE.test(String(a.key || '')) || a.tone === 'danger') || null;
    const duplicateAction = enabledActions.find((a) => DUPLICATE_KEY_RE.test(String(a.key || ''))) || null;
    const printActions = enabledActions.filter((a) => PRINT_KEY_RE.test(String(a.key || '')) || a.icon === 'printer');

    const smartPanelUrl = typeof rowData.meta?.smart_panel_url === 'string' && isSafeGridUrl(rowData.meta.smart_panel_url)
        ? rowData.meta.smart_panel_url
        : null;
    const previewUrl = typeof rowData.meta?.items_preview_url === 'string' && isSafeGridUrl(rowData.meta.items_preview_url)
        ? rowData.meta.items_preview_url
        : null;

    const rawNotes = rowData.meta?.notes_text
        ?? rowData.cells?.notes?.raw
        ?? rowData.cells?.remark?.raw
        ?? rowData.cells?.remarks?.raw
        ?? '';
    const notesText = typeof rawNotes === 'string' && rawNotes.trim() !== '' && rawNotes.trim() !== '-'
        ? rawNotes.trim()
        : '';

    const drillAction = findDrillAction(rowData, drillKey);
    const primaryAction = drillAction
        || enabledActions.find((a) => a.primary === true)
        || enabledActions[0]
        || null;

    return {
        deleteAction,
        duplicateAction,
        printActions,
        smartPanelUrl,
        previewUrl,
        notesText,
        menuActions: safeActions,
        primaryAction,
    };
}

/**
 * Execute a server-authorized row action (GET navigation or cancelable mutating action).
 */
export function executeRowGridAction({
    action,
    rowData,
    triggerEl = null,
    hostEl = null,
    gridId = 'adasi-grid',
    i18n = {},
    onActionComplete = null,
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    fetchImpl = null,
} = {}) {
    if (!action || action.disabled === true || !isSafeGridUrl(action.url)) {
        return false;
    }

    const method = String(action.method || 'GET').toUpperCase();
    if (method === 'GET') {
        if (!isSameOriginGridUrl(action.url, win)) {
            return false;
        }
        const docActionKind = classifyPortalDocumentAction(action.url, {
            key: action.key,
            icon: action.icon,
            origin: win?.location?.origin,
        });

        if (docActionKind === 'download' && typeof win?.AdasiLoader?.download === 'function') {
            win.AdasiLoader.download({
                href: action.url,
                dataset: {},
                hasAttribute: (attr) => attr === 'data-download-file',
                getAttribute: () => null,
            });
            return true;
        }

        if (docActionKind === 'preview' && typeof win?.AdasiPdfViewer?.openDocumentPreview === 'function') {
            const rowLabel = resolveRowContextLabel(rowData);
            const title = [action.label, rowLabel].filter(Boolean).join(' — ') || action.label || rowLabel;
            void win.AdasiPdfViewer.openDocumentPreview({ url: action.url, title });
            return true;
        }

        if (typeof win?.AdasiDrillNavigate === 'function' && action.drill === true) {
            win.AdasiDrillNavigate(action.url, {
                label: resolveRowContextLabel(rowData),
                replaceAtChildDepth: true,
            });
            return true;
        }
        if (typeof win?.AdasiNavigateUrl === 'function') {
            win.AdasiNavigateUrl(action.url, { label: resolveRowContextLabel(rowData) });
            return true;
        }
        if (win?.location && typeof win.location.assign === 'function') {
            win.location.assign(action.url);
            return true;
        }
        return false;
    }

    const CustomEventCtor = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
    if (hostEl && typeof hostEl.dispatchEvent === 'function' && CustomEventCtor) {
        const beforeEvt = new CustomEventCtor('adasi:ag-grid:action', {
            bubbles: true,
            cancelable: true,
            detail: {
                action,
                rowData,
                buttonEl: triggerEl,
                triggerEl,
                gridId,
            },
        });
        if (!hostEl.dispatchEvent(beforeEvt)) {
            return true;
        }
    }

    void executeMutatingGridAction({
        action,
        buttonEl: triggerEl,
        rowData,
        i18n,
        onActionComplete,
        doc,
        win,
        fetchImpl,
    });
    return true;
}

function hidePopoverMenu(menuEl, doc, win) {
    if (!menuEl) return;
    if (typeof win?.AdasiDropdown?.hide === 'function') {
        win.AdasiDropdown.hide(menuEl, doc);
        return;
    }
    try { menuEl.hidePopover?.(); } catch { /* ignore */ }
}

export function createRowCommandsController({
    container,
    viewportEl,
    gridId = 'adasi-grid',
    drillKey = null,
    i18n = {},
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    fetchImpl = null,
    getGridApi = () => null,
    onActionComplete = null,
    onOpenSmartPanel = null,
    printConfig = null,
    mmtWorkspaceEl = null,
    loadMmtSatellite = null,
    recordDialog = false,
    shouldYieldToInlineEdit = null,
    announce = () => {},
    listen,
}) {
    if (!container || !doc) {
        return Object.freeze({
            actions: Object.freeze({}),
            syncCapabilities() {},
            syncSelection() {},
            destroy() {},
        });
    }

    const t = i18n?.toolbar || {};
    const recordGroupEl = container.querySelector?.('[data-command-group="record"]') || null;
    const duplicateBtn = container.querySelector?.('[data-adasi-grid-duplicate]') || null;
    const deleteBtn = container.querySelector?.('[data-adasi-grid-delete]') || null;
    const printRowBtn = container.querySelector?.('[data-adasi-grid-print-btn]') || null;
    const exportMenuWrap = container.querySelector?.('[data-export-menu-for]') || null;
    const exportMenuEl = exportMenuWrap?.querySelector?.('[data-ui-dropdown-menu]') || null;
    const docChainBtn = container.querySelector?.('[data-adasi-grid-doc-chain]') || null;
    const personalGroupEl = container.querySelector?.('[data-command-group="personal"]') || null;
    const textNotesBtn = container.querySelector?.('[data-adasi-grid-text-notes]') || null;
    const menusGroupEl = container.querySelector?.('[data-command-group="menus"]') || null;
    const actionsHost = container.querySelector?.('[data-adasi-grid-actions-host]') || null;
    const actionsTrigger = actionsHost?.querySelector?.('[data-ui-dropdown-trigger]') || null;
    const actionsMenu = actionsHost?.querySelector?.('[data-ui-dropdown-menu]') || null;
    const referencesHost = container.querySelector?.('[data-adasi-grid-references-host]') || null;
    const referencesTrigger = referencesHost?.querySelector?.('[data-ui-dropdown-trigger]') || null;
    const referencesMenu = referencesHost?.querySelector?.('[data-ui-dropdown-menu]') || null;
    const keepVisible = container.dataset?.gridInforUnified === 'true';
    const printDialog = keepVisible && printConfig
        ? createGridPrintController({ container, gridId, config: printConfig, i18n, doc, win, getGridApi, classify: classifyRowCommands, drillKey, fetchImpl, announce, listen })
        : null;
    const mmtDialog = keepVisible && mmtWorkspaceEl && loadMmtSatellite
        ? createMmtDialogController({
            container, mmtWorkspaceEl, i18n, doc, win, getGridApi, drillKey, classify: classifyRowCommands, loadSatellite: loadMmtSatellite, listen,
            runAction: (action, rowData, triggerEl) => executeRowGridAction({ action, rowData, triggerEl, hostEl: container, gridId, i18n, onActionComplete, doc, win, fetchImpl }),
        })
        : null;
    const recordZoom = keepVisible && recordDialog
        ? createRecordDialogController({
            container, viewportEl, gridId, doc, win, getGridApi, drillKey, listen,
            runAction: (action, rowData, triggerEl) => executeRowGridAction({ action, rowData, triggerEl, hostEl: container, gridId, i18n, onActionComplete, doc, win, fetchImpl }),
        })
        : null;

    const hasStaticCommands = Boolean(actionsMenu?.querySelector?.('li:not([data-adasi-dynamic-row-action])'));
    const hasCreateBtn = Boolean(recordGroupEl?.querySelector?.('[data-adasi-grid-create]'));

    let selectedRows = [];
    let currentRow = null;
    let currentClassified = classifyRowCommands(null, { drillKey });
    let capabilities = { delete: false, duplicate: false, print: false, smartPanel: false, textNotes: false, rowActions: false };

    // Lightweight Popover API notes preview for rows with notes/remarks (no items_preview_url).
    notesPopoverSeq += 1;
    const notesPopId = `${gridId}-row-notes-${notesPopoverSeq}`;
    let notesPopover = null;
    const ensureNotesPopover = () => {
        if (notesPopover) return notesPopover;
        notesPopover = doc.createElement('div');
        notesPopover.id = notesPopId;
        notesPopover.className = 'dropdown-menu ui-ag-notes-popover';
        notesPopover.setAttribute('popover', 'auto');
        notesPopover.setAttribute('role', 'dialog');
        notesPopover.setAttribute('aria-label', t.text_notes || 'Notes');
        container.appendChild(notesPopover);
        return notesPopover;
    };

    const showNotesPopover = (rowData, text) => {
        const pop = ensureNotesPopover();
        pop.replaceChildren();
        const titleEl = doc.createElement('div');
        titleEl.className = 'ui-ag-notes-popover__title';
        titleEl.textContent = resolveRowContextLabel(rowData) || (t.text_notes || 'Notes');
        const bodyEl = doc.createElement('p');
        bodyEl.className = 'ui-ag-notes-popover__body';
        bodyEl.textContent = text;
        pop.append(titleEl, bodyEl);
        if (textNotesBtn && typeof textNotesBtn.getBoundingClientRect === 'function' && pop.style) {
            const rect = textNotesBtn.getBoundingClientRect();
            pop.style.setProperty('--ui-notes-top', `${Math.round(rect.bottom + 4)}px`);
            pop.style.setProperty('--ui-notes-left', `${Math.max(8, Math.round(rect.left))}px`);
        }
        try { pop.showPopover?.(); } catch { /* ignore */ }
    };

    const setDisabled = (btn, disabled) => {
        if (!btn) return;
        btn.setAttribute('aria-disabled', disabled ? 'true' : 'false');
    };

    // Print (Infor LN `p`) opens the print dialog for the checked rows; it needs data and a selection.
    const updatePrintDisabled = () => {
        if (!printRowBtn) return;
        const hasRows = (Number(getGridApi?.()?.getDisplayedRowCount?.()) || 0) > 0;
        setDisabled(printRowBtn, !hasRows || selectedRows.length === 0);
    };

    const syncGroupVisibility = () => {
        if (keepVisible) {
            if (recordGroupEl) recordGroupEl.hidden = false;
            if (duplicateBtn) duplicateBtn.hidden = false;
            if (deleteBtn) deleteBtn.hidden = false;
            if (printRowBtn) printRowBtn.hidden = Boolean(exportMenuWrap);
            if (docChainBtn) docChainBtn.hidden = false;
            if (textNotesBtn) textNotesBtn.hidden = false;
            if (personalGroupEl) personalGroupEl.hidden = false;
            if (actionsHost) actionsHost.hidden = false;
            if (referencesHost) referencesHost.hidden = false;
            if (menusGroupEl) menusGroupEl.hidden = false;
            return;
        }
        if (duplicateBtn) duplicateBtn.hidden = !capabilities.duplicate;
        if (deleteBtn) deleteBtn.hidden = !capabilities.delete;
        if (recordGroupEl) {
            recordGroupEl.hidden = !(hasCreateBtn || capabilities.duplicate || capabilities.delete);
        }
        if (printRowBtn) {
            printRowBtn.hidden = Boolean(exportMenuWrap) || !capabilities.print;
        }
        if (docChainBtn) {
            docChainBtn.hidden = !capabilities.smartPanel;
        }
        if (textNotesBtn) {
            textNotesBtn.hidden = !capabilities.textNotes;
        }
        if (personalGroupEl && capabilities.textNotes) {
            personalGroupEl.hidden = false;
        }
        if (actionsHost) {
            const showActions = hasStaticCommands || capabilities.rowActions;
            actionsHost.hidden = !showActions;
            if (menusGroupEl && showActions) menusGroupEl.hidden = false;
        }
    };

    const buildDynamicMenuItem = (action, rowData, menuEl, triggerEl) => {
        const li = doc.createElement('li');
        li.setAttribute('role', 'none');
        li.setAttribute('data-adasi-dynamic-row-action', 'true');

        const isGet = String(action.method || 'GET').toUpperCase() === 'GET';
        const isDisabled = action.disabled === true;
        const item = doc.createElement(isGet && !isDisabled ? 'a' : 'button');
        item.className = 'dropdown-item ui-ag-command-item ui-focus-ring'
            + (action.tone === 'danger' ? ' ui-ag-action-menu__item--danger' : '');
        item.setAttribute('role', 'menuitem');
        item.setAttribute('data-ui-dropdown-item', 'true');
        item.setAttribute('data-ag-action-key', String(action.key || ''));

        const label = String(action.label || action.key || '').trim();
        const rowContext = resolveRowContextLabel(rowData);
        item.setAttribute('aria-label', buildContextualActionLabel(label, rowContext, i18n?.a11y?.action_with_context || ':action - :row'));

        if (item.tagName === 'BUTTON') {
            item.type = 'button';
            if (isDisabled) item.setAttribute('aria-disabled', 'true');
        } else {
            item.setAttribute('href', action.url);
            const docActionKind = classifyPortalDocumentAction(action.url, {
                key: action.key,
                icon: action.icon,
                origin: win?.location?.origin,
            });
            if (docActionKind === 'download') {
                item.setAttribute('data-download-file', 'true');
            } else if (docActionKind === 'preview') {
                item.setAttribute('data-pdf-preview', 'true');
            }
        }

        const iconName = action.icon || (action.tone === 'danger' ? 'trash-2' : (isGet ? 'arrow-right' : 'check'));
        const iconEl = cloneGridIcon(container, iconName, doc);
        if (iconEl) {
            iconEl.classList?.add?.('tw:shrink-0');
            item.appendChild(iconEl);
        }
        const textSpan = doc.createElement('span');
        textSpan.textContent = label;
        item.appendChild(textSpan);

        item.addEventListener('click', (event) => {
            if (isDisabled) {
                event.preventDefault();
                return;
            }
            if (isGet && (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0)) {
                return;
            }
            event.preventDefault();
            hidePopoverMenu(menuEl, doc, win);
            executeRowGridAction({
                action,
                rowData,
                triggerEl: triggerEl || item,
                hostEl: container,
                gridId,
                i18n,
                onActionComplete,
                doc,
                win,
                fetchImpl,
            });
        });

        li.appendChild(item);
        return li;
    };

    const createMenuSeparator = () => {
        const sep = doc.createElement('li');
        sep.setAttribute('role', 'separator');
        sep.className = 'dropdown-divider';
        sep.setAttribute('data-adasi-dynamic-row-action', 'true');
        return sep;
    };

    const dedupeDrillAliasActions = (actions) => {
        const seen = new Set();
        return actions.filter((action) => {
            const sig = `${String(action.method || 'GET').toUpperCase()}:${String(action.url || '')}`;
            if (drillKey && action.key === drillKey && seen.has(sig)) return false;
            seen.add(sig);
            return true;
        });
    };

    const rebuildDynamicMenus = () => {
        // Clear previous dynamic entries in Actions, References, and Print/Export menus.
        actionsMenu?.querySelectorAll?.('[data-adasi-dynamic-row-action]')?.forEach?.((el) => el.remove());
        referencesMenu?.querySelectorAll?.('[data-adasi-dynamic-row-action]')?.forEach?.((el) => el.remove());
        exportMenuEl?.querySelectorAll?.('[data-adasi-dynamic-row-action]')?.forEach?.((el) => el.remove());

        if (selectedRows.length === 1 && currentRow) {
            const visibleMenuActions = dedupeDrillAliasActions(currentClassified.menuActions);
            if (actionsMenu && visibleMenuActions.length > 0) {
                const firstStatic = actionsMenu.firstElementChild;
                const frag = doc.createDocumentFragment();
                const headingLi = doc.createElement('li');
                headingLi.setAttribute('role', 'presentation');
                headingLi.setAttribute('data-adasi-dynamic-row-action', 'true');
                headingLi.className = 'ui-ag-command-menu__heading';
                headingLi.textContent = resolveRowContextLabel(currentRow) || (t.selected_row_actions || 'Selected record');
                frag.appendChild(headingLi);

                for (const action of visibleMenuActions) {
                    frag.appendChild(buildDynamicMenuItem(action, currentRow, actionsMenu, actionsTrigger));
                }

                if (firstStatic) {
                    if (firstStatic.getAttribute('role') !== 'separator') {
                        frag.appendChild(createMenuSeparator());
                    }
                    actionsMenu.insertBefore(frag, firstStatic);
                } else {
                    actionsMenu.appendChild(frag);
                }
            }

            if (referencesMenu) {
                const getRefs = visibleMenuActions.filter((a) => String(a.method || 'GET').toUpperCase() === 'GET' && !PRINT_KEY_RE.test(String(a.key || '')));
                const refFrag = doc.createDocumentFragment();
                if (currentClassified.smartPanelUrl) {
                    const spLi = doc.createElement('li');
                    spLi.setAttribute('role', 'none');
                    spLi.setAttribute('data-adasi-dynamic-row-action', 'true');
                    const spBtn = doc.createElement('button');
                    spBtn.type = 'button';
                    spBtn.className = 'dropdown-item ui-ag-command-item ui-focus-ring';
                    spBtn.setAttribute('role', 'menuitem');
                    spBtn.setAttribute('data-ui-dropdown-item', 'true');
                    const ic = cloneGridIcon(container, 'network', doc);
                    if (ic) { ic.classList?.add?.('tw:shrink-0'); spBtn.appendChild(ic); }
                    const lbl = doc.createElement('span');
                    lbl.textContent = t.document_chain || 'Document Chain';
                    spBtn.appendChild(lbl);
                    spBtn.addEventListener('click', (event) => {
                        event.preventDefault();
                        hidePopoverMenu(referencesMenu, doc, win);
                        runDocChain();
                    });
                    spLi.appendChild(spBtn);
                    refFrag.appendChild(spLi);
                }
                for (const action of getRefs) {
                    refFrag.appendChild(buildDynamicMenuItem(action, currentRow, referencesMenu, referencesTrigger));
                }
                if (refFrag.childNodes.length > 0) {
                    const firstStaticRef = referencesMenu.firstElementChild;
                    if (firstStaticRef) {
                        if (firstStaticRef.getAttribute('role') !== 'separator') {
                            refFrag.appendChild(createMenuSeparator());
                        }
                        referencesMenu.insertBefore(refFrag, firstStaticRef);
                    } else {
                        referencesMenu.appendChild(refFrag);
                    }
                }
            }

            if (exportMenuEl && currentClassified.printActions.length > 0) {
                const firstStatic = exportMenuEl.firstElementChild;
                const frag = doc.createDocumentFragment();
                for (const action of currentClassified.printActions) {
                    frag.appendChild(buildDynamicMenuItem(action, currentRow, exportMenuEl, exportMenuWrap?.querySelector?.('[data-ui-dropdown-trigger]')));
                }
                if (firstStatic) {
                    if (firstStatic.getAttribute('role') !== 'separator') {
                        frag.appendChild(createMenuSeparator());
                    }
                    exportMenuEl.insertBefore(frag, firstStatic);
                } else {
                    exportMenuEl.appendChild(frag);
                }
            }
        }

        if (actionsTrigger) {
            const hasItems = Boolean(actionsMenu?.querySelector?.('[role="menuitem"]'));
            setDisabled(actionsTrigger, !hasItems);
        }
        if (referencesTrigger) {
            const hasRefItems = Boolean(referencesMenu?.querySelector?.('[role="menuitem"]'));
            setDisabled(referencesTrigger, !hasRefItems);
        }
    };

    const syncSelection = (rows = []) => {
        selectedRows = Array.isArray(rows) ? rows : [];
        currentRow = selectedRows.length === 1 ? selectedRows[0] : null;
        currentClassified = classifyRowCommands(currentRow, { drillKey });

        setDisabled(duplicateBtn, !currentClassified.duplicateAction);
        setDisabled(deleteBtn, !currentClassified.deleteAction);
        updatePrintDisabled();
        setDisabled(docChainBtn, !currentClassified.smartPanelUrl);
        mmtDialog?.syncSelection(selectedRows);
        recordZoom?.syncSelection(selectedRows);
        setDisabled(textNotesBtn, !(currentClassified.previewUrl || currentClassified.notesText));
        rebuildDynamicMenus();
    };

    const syncCapabilities = (rows = []) => {
        const list = Array.isArray(rows) ? rows : [];
        for (const row of list) {
            const c = classifyRowCommands(row, { drillKey });
            if (c.deleteAction) capabilities.delete = true;
            if (c.duplicateAction) capabilities.duplicate = true;
            if (c.printActions.length > 0) capabilities.print = true;
            if (c.smartPanelUrl) capabilities.smartPanel = true;
            if (c.previewUrl || c.notesText) capabilities.textNotes = true;
            if (c.menuActions.length > 0) capabilities.rowActions = true;
        }
        syncGroupVisibility();
    };

    const runDelete = () => {
        if (!currentRow || !currentClassified.deleteAction) return false;
        return executeRowGridAction({
            action: currentClassified.deleteAction,
            rowData: currentRow,
            triggerEl: deleteBtn,
            hostEl: container,
            gridId,
            i18n,
            onActionComplete,
            doc,
            win,
            fetchImpl,
        });
    };

    const runDuplicate = () => {
        if (!currentRow || !currentClassified.duplicateAction) return false;
        return executeRowGridAction({
            action: currentClassified.duplicateAction,
            rowData: currentRow,
            triggerEl: duplicateBtn,
            hostEl: container,
            gridId,
            i18n,
            onActionComplete,
            doc,
            win,
            fetchImpl,
        });
    };

    const runPrintSelected = () => {
        if (selectedRows.length === 0) return false;
        if (printDialog) return printDialog.open(selectedRows);
        if (currentRow && currentClassified.printActions.length > 0) {
            return executeRowGridAction({
                action: currentClassified.printActions[0],
                rowData: currentRow,
                triggerEl: printRowBtn,
                hostEl: container,
                gridId,
                i18n,
                onActionComplete,
                doc,
                win,
                fetchImpl,
            });
        }
        return false;
    };

    const runDocChain = () => {
        if (!currentRow || !currentClassified.smartPanelUrl) return false;
        onOpenSmartPanel?.(currentClassified.smartPanelUrl, docChainBtn, currentRow);
        return true;
    };

    const runTextNotes = () => {
        if (!currentRow) return false;
        if (currentClassified.previewUrl) {
            const CustomEventCtor = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
            if (CustomEventCtor) {
                container.dispatchEvent(new CustomEventCtor('adasi:ag-grid:preview', {
                    bubbles: true,
                    detail: { url: currentClassified.previewUrl, rowData: currentRow, triggerEl: textNotesBtn, gridId },
                }));
            }
            return true;
        }
        if (currentClassified.notesText) {
            showNotesPopover(currentRow, currentClassified.notesText);
            return true;
        }
        return false;
    };

    const openPrimaryForRow = (rowData, triggerEl = null) => {
        const c = classifyRowCommands(rowData, { drillKey });
        if (!c.primaryAction) return false;
        const isDrill = Boolean(drillKey && c.primaryAction.key === drillKey);
        return executeRowGridAction({
            action: isDrill ? { ...c.primaryAction, drill: true } : c.primaryAction,
            rowData,
            triggerEl,
            hostEl: container,
            gridId,
            i18n,
            onActionComplete,
            doc,
            win,
            fetchImpl,
        });
    };

    listen(deleteBtn, 'click', () => {
        if (deleteBtn.getAttribute('aria-disabled') === 'true') return;
        runDelete();
    });
    listen(duplicateBtn, 'click', () => {
        if (duplicateBtn.getAttribute('aria-disabled') === 'true') return;
        runDuplicate();
    });
    listen(printRowBtn, 'click', () => {
        if (printRowBtn.getAttribute('aria-disabled') === 'true') return;
        runPrintSelected();
    });
    listen(docChainBtn, 'click', () => {
        if (docChainBtn.getAttribute('aria-disabled') === 'true') return;
        runDocChain();
    });
    listen(textNotesBtn, 'click', () => {
        if (textNotesBtn.getAttribute('aria-disabled') === 'true') return;
        runTextNotes();
    });

    listen(container, 'adasi:ag-grid:selection-change', (event) => {
        syncSelection(event?.detail?.selectedRows || []);
    });

    listen(container, 'adasi:ag-grid:loaded', (event) => {
        syncCapabilities(event?.detail?.rows || []);
        updatePrintDisabled();
        recordZoom?.refresh();
    });

    // Double-click or Enter on a row opens the drill URL or runs its primary server action; a row without
    // one opens the record zoom when the grid has it.
    listen(viewportEl, 'dblclick', (event) => {
        if (event.target?.closest?.(INTERACTIVE_ROW_TARGET)) return;
        if (shouldYieldToInlineEdit?.(event)) return;
        const rowEl = event.target?.closest?.('.ag-row[row-index]:not(.ag-row-pinned)');
        const idx = rowEl ? Number(rowEl.getAttribute('row-index')) : NaN;
        if (!Number.isInteger(idx) || idx < 0) return;
        const node = getGridApi?.()?.getDisplayedRowAtIndex?.(idx);
        if (node?.data && !openPrimaryForRow(node.data, rowEl)) recordZoom?.openNode(node);
    });

    listen(viewportEl, 'keydown', (event) => {
        if (event.key !== 'Enter' || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey || event.defaultPrevented) return;
        if (shouldYieldToInlineEdit?.(event)) return;
        const cell = event.target;
        if (!cell?.classList?.contains?.('ag-cell')) return;
        const rowEl = cell.closest?.('.ag-row[row-index]:not(.ag-row-pinned)');
        const idx = rowEl ? Number(rowEl.getAttribute('row-index')) : NaN;
        if (!Number.isInteger(idx) || idx < 0) return;
        const node = getGridApi?.()?.getDisplayedRowAtIndex?.(idx);
        if (node?.data && (openPrimaryForRow(node.data, cell) || recordZoom?.openNode(node))) {
            event.preventDefault();
        }
    });

    syncGroupVisibility();
    syncSelection([]);

    return Object.freeze({
        actions: Object.freeze({
            duplicate: runDuplicate,
            deleteSelected: runDelete,
            printSelected: runPrintSelected,
            openDocumentChain: runDocChain,
            openTextNotes: runTextNotes,
        }),
        openRecordZoom: (node) => Boolean(recordZoom?.openNode?.(node)),
        syncCapabilities,
        syncSelection,
        destroy() {
            recordZoom?.close();
            notesPopover?.remove?.();
            notesPopover = null;
        },
    });
}
