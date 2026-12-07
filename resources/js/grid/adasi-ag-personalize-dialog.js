/**
 * Native `<dialog>` Personalize Columns modal for ADASI AG Grid.
 *
 * Strictly follows `modern-web-guidance` `dialog`:
 * - Opened via `showModal()`; NO redundant `role="dialog"` or `aria-modal="true"`.
 * - Resets `dialog.returnValue = ''` on every `close` event.
 * - Uses `<input type="text">` (never `type="search"`) to preserve the single-search contract.
 * - ZERO `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `eval`, or raw hex colors.
 */

import { cloneGridIcon, formatTemplate, setElHidden } from './adasi-ag-dom.js';
import {
    MAX_PINNED_LEFT,
    createPersonalizeDraft,
    draftToAgColumnState,
    movePersonalizeColumn,
    reorderPersonalizeColumn,
    resetPersonalizeDraft,
    togglePersonalizePinLeft,
    togglePersonalizeVisibility,
} from './adasi-ag-personalize-state.js';

/**
 * Build and attach the native `<dialog>` for Personalize Columns.
 */
export function createPersonalizeDialog({
    container,
    gridId,
    columns,
    i18n,
    doc,
    getCurrentColumnState,
    onApply,
    announce,
}) {
    const t = i18n?.personalize || {};
    const toolbarT = i18n?.toolbar || {};
    const dialogId = `${gridId}-personalize-dialog`;
    const titleId = `${gridId}-personalize-title`;
    const searchId = `${gridId}-personalize-search`;

    const dialog = doc.createElement('dialog');
    dialog.id = dialogId;
    dialog.className = 'ui-native-dialog ui-ag-personalize-dialog';
    dialog.setAttribute('aria-labelledby', titleId);
    dialog.setAttribute('data-adasi-grid-personalize-dialog', '');

    const shell = doc.createElement('div');
    shell.className = 'ui-ag-personalize-dialog__shell';

    const header = doc.createElement('header');
    header.className = 'ui-ag-personalize-dialog__header';

    const headerText = doc.createElement('div');
    headerText.className = 'tw:min-w-0';
    const titleEl = doc.createElement('h3');
    titleEl.id = titleId;
    titleEl.className = 'tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface';
    titleEl.textContent = t.title || 'Personalize Columns';
    const descEl = doc.createElement('p');
    descEl.className = 'tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant';
    descEl.textContent = t.description || 'Show, hide, reorder, or pin columns on the left.';
    headerText.append(titleEl, descEl);

    const closeBtn = doc.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'ui-icon-button ui-icon-button--ghost ui-icon-button--sm ui-focus-ring';
    closeBtn.setAttribute('aria-label', toolbarT.close || 'Close');
    const closeIcon = cloneGridIcon(container, 'x', doc);
    if (closeIcon) closeBtn.appendChild(closeIcon);
    else closeBtn.textContent = '×';

    header.append(headerText, closeBtn);

    const body = doc.createElement('div');
    body.className = 'ui-ag-personalize-dialog__body';

    const searchWrap = doc.createElement('div');
    searchWrap.className = 'ui-ag-personalize-dialog__search';
    const searchLabel = doc.createElement('label');
    searchLabel.setAttribute('for', searchId);
    searchLabel.className = 'tw:sr-only';
    searchLabel.textContent = t.search_label || 'Search columns';

    const searchInput = doc.createElement('input');
    searchInput.id = searchId;
    searchInput.type = 'text';
    searchInput.className = 'ui-input ui-input--sm tw:w-full';
    searchInput.setAttribute('autocomplete', 'off');
    searchInput.setAttribute('autofocus', '');
    searchInput.placeholder = t.search_placeholder || 'Filter columns by name...';
    searchInput.setAttribute('data-personalize-search', '');
    searchWrap.append(searchLabel, searchInput);

    const summaryBar = doc.createElement('div');
    summaryBar.className = 'ui-ag-personalize-dialog__summary';
    const visibleSummaryEl = doc.createElement('span');
    visibleSummaryEl.setAttribute('data-personalize-visible-count', '');
    const pinSummaryEl = doc.createElement('span');
    pinSummaryEl.setAttribute('data-personalize-pin-count', '');
    summaryBar.append(visibleSummaryEl, pinSummaryEl);

    const feedbackEl = doc.createElement('p');
    feedbackEl.className = 'ui-ag-personalize-dialog__feedback tw:hidden';
    feedbackEl.setAttribute('role', 'status');
    feedbackEl.setAttribute('aria-live', 'polite');
    feedbackEl.hidden = true;

    const listEl = doc.createElement('ul');
    listEl.className = 'ui-ag-personalize-list';
    listEl.setAttribute('data-personalize-list', '');

    const emptyMatchEl = doc.createElement('p');
    emptyMatchEl.className = 'ui-ag-personalize-dialog__empty tw:hidden';
    emptyMatchEl.textContent = t.no_matches || 'No columns match your search.';
    emptyMatchEl.hidden = true;

    body.append(searchWrap, summaryBar, feedbackEl, listEl, emptyMatchEl);

    const footer = doc.createElement('footer');
    footer.className = 'ui-ag-personalize-dialog__footer';

    const resetBtn = doc.createElement('button');
    resetBtn.type = 'button';
    resetBtn.className = 'ui-button ui-motion ui-focus-ring ui-ag-personalize-btn--ghost';
    resetBtn.setAttribute('data-personalize-reset', '');
    const resetIcon = cloneGridIcon(container, 'rotate-ccw', doc);
    if (resetIcon) resetBtn.appendChild(resetIcon);
    const resetText = doc.createElement('span');
    resetText.textContent = t.reset || 'Reset to Default';
    resetBtn.appendChild(resetText);

    const footerRight = doc.createElement('div');
    footerRight.className = 'tw:flex tw:items-center tw:gap-2';

    const cancelBtn = doc.createElement('button');
    cancelBtn.type = 'button';
    cancelBtn.className = 'ui-button ui-motion ui-focus-ring ui-ag-personalize-btn--outline';
    cancelBtn.textContent = t.cancel || 'Cancel';
    cancelBtn.setAttribute('data-personalize-cancel', '');

    const applyBtn = doc.createElement('button');
    applyBtn.type = 'button';
    applyBtn.className = 'ui-button ui-motion ui-focus-ring ui-ag-personalize-btn--primary';
    applyBtn.textContent = t.apply || 'Apply';
    applyBtn.setAttribute('data-personalize-apply', '');

    footerRight.append(cancelBtn, applyBtn);
    footer.append(resetBtn, footerRight);
    shell.append(header, body, footer);
    dialog.appendChild(shell);
    container.appendChild(dialog);

    let draft = null;
    let searchQuery = '';
    let dragSourceKey = null;
    let pointerDownOnBackdrop = false;

    const restoreRowFocus = (preferredSelectors = []) => {
        for (const selector of preferredSelectors) {
            const candidate = listEl.querySelector(selector);
            if (candidate && !candidate.disabled && typeof candidate.focus === 'function') {
                candidate.focus();
                return;
            }
        }
    };

    const showFeedback = (msg) => {
        if (!msg) {
            feedbackEl.textContent = '';
            setElHidden(feedbackEl, true);
            return;
        }
        feedbackEl.textContent = msg;
        setElHidden(feedbackEl, false);
    };

    const renderList = () => {
        if (!draft) return;
        listEl.replaceChildren();

        const q = searchQuery.trim().toLocaleLowerCase();
        const order = draft.columnState.order;
        const visibleSet = new Set(draft.columnState.visible);
        const pinnedSet = new Set(draft.pinnedLeft);
        let matchCount = 0;

        visibleSummaryEl.textContent = formatTemplate(t.visible_count || ':visible of :total columns visible', {
            visible: draft.columnState.visible.length,
            total: order.length,
        });
        pinSummaryEl.textContent = formatTemplate(t.pinned_count || ':count of :max pinned left', {
            count: draft.pinnedLeft.length,
            max: MAX_PINNED_LEFT,
        });

        order.forEach((key, index) => {
            const meta = draft.metaMap.get(key);
            if (!meta) return;

            if (q && !meta.label.toLocaleLowerCase().includes(q) && !key.toLocaleLowerCase().includes(q)) {
                return;
            }
            matchCount += 1;

            const isVisible = visibleSet.has(key);
            const isPinned = pinnedSet.has(key);
            const isLockedEdge = meta.lockedLeft || meta.lockedRight;

            const li = doc.createElement('li');
            li.className = 'ui-ag-personalize-row';
            li.dataset.colKey = key;
            if (!isLockedEdge) {
                li.draggable = true;
            }

            const dragHandle = doc.createElement('span');
            dragHandle.className = 'ui-ag-personalize-row__grip';
            dragHandle.setAttribute('aria-hidden', 'true');
            if (!isLockedEdge) {
                const gripIcon = cloneGridIcon(container, 'grip-vertical', doc);
                if (gripIcon) dragHandle.appendChild(gripIcon);
            }

            const checkId = `${gridId}-pcol-${key}`;
            const checkbox = doc.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.id = checkId;
            checkbox.className = 'ui-ag-personalize-row__check';
            checkbox.checked = isVisible;
            checkbox.disabled = meta.required;
            checkbox.setAttribute('data-personalize-toggle', key);
            checkbox.setAttribute(
                'aria-label',
                formatTemplate(isVisible ? (t.hide_column || 'Hide :column') : (t.show_column || 'Show :column'), { column: meta.label }),
            );

            const labelEl = doc.createElement('label');
            labelEl.setAttribute('for', checkId);
            labelEl.className = 'ui-ag-personalize-row__label';
            labelEl.textContent = meta.label;

            const badgesWrap = doc.createElement('span');
            badgesWrap.className = 'ui-ag-personalize-row__badges';
            if (meta.required) {
                const reqBadge = doc.createElement('span');
                reqBadge.className = 'ui-ag-personalize-badge';
                reqBadge.textContent = t.required_badge || 'Required';
                badgesWrap.appendChild(reqBadge);
            }
            if (meta.lockedLeft) {
                const leftBadge = doc.createElement('span');
                leftBadge.className = 'ui-ag-personalize-badge';
                leftBadge.textContent = t.locked_left_badge || 'Pinned left';
                badgesWrap.appendChild(leftBadge);
            }
            if (meta.lockedRight) {
                const rightBadge = doc.createElement('span');
                rightBadge.className = 'ui-ag-personalize-badge';
                rightBadge.textContent = t.locked_right_badge || 'Pinned right';
                badgesWrap.appendChild(rightBadge);
            }

            const actionsWrap = doc.createElement('div');
            actionsWrap.className = 'ui-ag-personalize-row__actions';

            const pinBtn = doc.createElement('button');
            pinBtn.type = 'button';
            pinBtn.className = 'ui-ag-personalize-icon-btn ui-focus-ring';
            pinBtn.setAttribute('aria-pressed', isPinned ? 'true' : 'false');
            pinBtn.setAttribute('data-personalize-pin', key);
            const pinAtMax = !isPinned && draft.pinnedLeft.length >= MAX_PINNED_LEFT;
            pinBtn.disabled = meta.lockedLeft || meta.lockedRight || pinAtMax;
            const pinLabel = formatTemplate(
                isPinned ? (t.unpin_left || 'Unpin :column from left') : (t.pin_left || 'Pin :column to left'),
                { column: meta.label },
            );
            pinBtn.setAttribute('aria-label', pinLabel);
            pinBtn.title = pinAtMax
                ? formatTemplate(t.pin_limit_reached || 'Maximum :max columns can be pinned to the left.', { max: MAX_PINNED_LEFT })
                : pinLabel;
            const pinIcon = cloneGridIcon(container, isPinned ? 'pin-off' : 'pin', doc);
            if (pinIcon) pinBtn.appendChild(pinIcon);
            else pinBtn.textContent = isPinned ? 'Unpin' : 'Pin';

            const prevMeta = index > 0 ? draft.metaMap.get(order[index - 1]) : null;
            const nextMeta = index < order.length - 1 ? draft.metaMap.get(order[index + 1]) : null;

            const upBtn = doc.createElement('button');
            upBtn.type = 'button';
            upBtn.className = 'ui-ag-personalize-icon-btn ui-focus-ring';
            upBtn.setAttribute('data-personalize-up', key);
            upBtn.disabled = isLockedEdge || !prevMeta || prevMeta.lockedLeft || prevMeta.lockedRight;
            const upLabel = formatTemplate(t.move_up || 'Move :column up', { column: meta.label });
            upBtn.setAttribute('aria-label', upLabel);
            upBtn.title = upLabel;
            const upIcon = cloneGridIcon(container, 'arrow-up', doc);
            if (upIcon) upBtn.appendChild(upIcon);
            else upBtn.textContent = '↑';

            const downBtn = doc.createElement('button');
            downBtn.type = 'button';
            downBtn.className = 'ui-ag-personalize-icon-btn ui-focus-ring';
            downBtn.setAttribute('data-personalize-down', key);
            downBtn.disabled = isLockedEdge || !nextMeta || nextMeta.lockedLeft || nextMeta.lockedRight;
            const downLabel = formatTemplate(t.move_down || 'Move :column down', { column: meta.label });
            downBtn.setAttribute('aria-label', downLabel);
            downBtn.title = downLabel;
            const downIcon = cloneGridIcon(container, 'arrow-down', doc);
            if (downIcon) downBtn.appendChild(downIcon);
            else downBtn.textContent = '↓';

            actionsWrap.append(pinBtn, upBtn, downBtn);
            li.append(dragHandle, checkbox, labelEl, badgesWrap, actionsWrap);

            checkbox.addEventListener('change', () => {
                showFeedback('');
                draft = togglePersonalizeVisibility(draft, key);
                renderList();
                restoreRowFocus([`[data-personalize-toggle="${key}"]`]);
            });
            pinBtn.addEventListener('click', () => {
                const res = togglePersonalizePinLeft(draft, key);
                draft = res.draft;
                if (res.limitReached) {
                    showFeedback(formatTemplate(t.pin_limit_reached || 'Maximum :max columns can be pinned to the left.', { max: MAX_PINNED_LEFT }));
                } else {
                    showFeedback('');
                }
                renderList();
                restoreRowFocus([`[data-personalize-pin="${key}"]`, `[data-personalize-toggle="${key}"]`]);
            });
            upBtn.addEventListener('click', () => {
                showFeedback('');
                draft = movePersonalizeColumn(draft, key, 'up');
                renderList();
                restoreRowFocus([
                    `[data-personalize-up="${key}"]`,
                    `[data-personalize-down="${key}"]`,
                    `[data-personalize-toggle="${key}"]`,
                ]);
            });
            downBtn.addEventListener('click', () => {
                showFeedback('');
                draft = movePersonalizeColumn(draft, key, 'down');
                renderList();
                restoreRowFocus([
                    `[data-personalize-down="${key}"]`,
                    `[data-personalize-up="${key}"]`,
                    `[data-personalize-toggle="${key}"]`,
                ]);
            });

            if (!isLockedEdge) {
                li.addEventListener('dragstart', (event) => {
                    dragSourceKey = key;
                    li.classList.add('is-dragging');
                    event.dataTransfer?.setData?.('text/plain', key);
                });
                li.addEventListener('dragover', (event) => {
                    if (!dragSourceKey || dragSourceKey === key) return;
                    event.preventDefault();
                    li.classList.add('is-drop-target');
                });
                li.addEventListener('dragleave', () => {
                    li.classList.remove('is-drop-target');
                });
                li.addEventListener('drop', (event) => {
                    event.preventDefault();
                    li.classList.remove('is-drop-target');
                    if (!dragSourceKey || dragSourceKey === key) return;
                    const rect = li.getBoundingClientRect?.();
                    const side = rect && event.clientY > rect.top + (rect.height / 2) ? 'after' : 'before';
                    draft = reorderPersonalizeColumn(draft, dragSourceKey, key, side);
                    dragSourceKey = null;
                    renderList();
                });
                li.addEventListener('dragend', () => {
                    dragSourceKey = null;
                    li.classList.remove('is-dragging', 'is-drop-target');
                });
            }

            listEl.appendChild(li);
        });

        setElHidden(emptyMatchEl, matchCount > 0);
    };

    const close = () => {
        if (dialog.open && typeof dialog.close === 'function') {
            dialog.close();
        } else {
            dialog.removeAttribute('open');
        }
    };

    const open = () => {
        draft = createPersonalizeDraft(columns, getCurrentColumnState());
        searchQuery = '';
        searchInput.value = '';
        showFeedback('');
        renderList();

        if (typeof dialog.showModal === 'function') {
            if (!dialog.open) dialog.showModal();
        } else {
            dialog.setAttribute('open', '');
        }
        searchInput.focus?.();
    };

    dialog.addEventListener('close', () => {
        dialog.returnValue = '';
        dragSourceKey = null;
        pointerDownOnBackdrop = false;
    });

    dialog.addEventListener('pointerdown', (event) => {
        pointerDownOnBackdrop = event.target === dialog;
    });

    dialog.addEventListener('click', (event) => {
        const shouldClose = pointerDownOnBackdrop && event.target === dialog;
        pointerDownOnBackdrop = false;
        if (shouldClose) {
            close();
        }
    });

    closeBtn.addEventListener('click', close);
    cancelBtn.addEventListener('click', close);
    searchInput.addEventListener('input', () => {
        searchQuery = searchInput.value;
        renderList();
    });

    resetBtn.addEventListener('click', () => {
        // Reset draft inside the modal only; commit on Apply so Cancel remains non-destructive
        // and QBE filters, sorting, and MMT split state are never wiped unexpectedly.
        draft = resetPersonalizeDraft(columns);
        searchQuery = '';
        searchInput.value = '';
        showFeedback('');
        renderList();
        announce?.(t.reset_announcement || 'Columns reset to default layout.');
    });

    applyBtn.addEventListener('click', () => {
        if (!draft) return;
        const nextAgState = draftToAgColumnState(draft, getCurrentColumnState());
        onApply?.(nextAgState);
        announce?.(t.applied_announcement || 'Column layout updated.');
        close();
    });

    return {
        dialog,
        open,
        close,
        destroy: () => {
            close();
            dialog.remove();
        },
    };
}
