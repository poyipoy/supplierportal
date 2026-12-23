/**
 * Pure-DOM 3-choice Infor LN unsaved-changes guard dialog for ADASI AG Grid.
 *
 * Choices returned via Promise: `'save' | 'discard' | 'cancel'`.
 * Coalesces concurrent triggers so rapid wheel ticks never stack duplicate dialogs.
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { cloneGridIcon, formatTemplate } from './adasi-ag-dom.js';

export function createInlineGuardDialog({ hostEl = null, doc = typeof document !== 'undefined' ? document : null, i18n = {} } = {}) {
    let activePromise = null;
    let dialogEl = null;

    const buildDialog = () => {
        if (!doc || typeof doc.createElement !== 'function') return null;

        const d = doc.createElement('dialog');
        d.className = 'ui-ag-inline-guard-dialog ui-dialog';
        d.setAttribute('aria-modal', 'true');
        d.setAttribute('data-adasi-ag-inline-guard', 'true');

        const titleId = `ui-ag-inline-guard-title-${Math.random().toString(36).slice(2, 8)}`;
        const descId = `${titleId}-desc`;
        d.setAttribute('aria-labelledby', titleId);
        d.setAttribute('aria-describedby', descId);

        const header = doc.createElement('header');
        header.className = 'ui-ag-inline-guard-dialog__header';

        const titleGroup = doc.createElement('div');
        titleGroup.className = 'ui-ag-inline-guard-dialog__title-group';

        const warnBadge = doc.createElement('span');
        warnBadge.className = 'ui-ag-inline-guard-dialog__icon';
        warnBadge.setAttribute('aria-hidden', 'true');
        const warnSvg = cloneGridIcon(hostEl, 'triangle-alert', doc);
        if (warnSvg) warnBadge.appendChild(warnSvg);

        const title = doc.createElement('h2');
        title.id = titleId;
        title.className = 'ui-ag-inline-guard-dialog__title';
        titleGroup.append(warnBadge, title);

        const closeBtn = doc.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'ui-ag-inline-guard-dialog__close ui-focus-ring';
        closeBtn.setAttribute('data-inline-guard-choice', 'cancel');
        const closeSvg = cloneGridIcon(hostEl, 'x', doc);
        if (closeSvg) closeBtn.appendChild(closeSvg);
        else closeBtn.textContent = '\u00d7';

        header.append(titleGroup, closeBtn);

        const body = doc.createElement('div');
        body.className = 'ui-ag-inline-guard-dialog__body';

        const desc = doc.createElement('p');
        desc.id = descId;
        desc.className = 'ui-ag-inline-guard-dialog__text';
        body.appendChild(desc);

        const actions = doc.createElement('footer');
        actions.className = 'ui-ag-inline-guard-dialog__actions';

        const saveBtn = doc.createElement('button');
        saveBtn.type = 'button';
        saveBtn.className = 'ui-ag-inline-guard-dialog__btn ui-ag-inline-guard-dialog__btn--primary ui-focus-ring';
        saveBtn.setAttribute('data-inline-guard-choice', 'save');

        const discardBtn = doc.createElement('button');
        discardBtn.type = 'button';
        discardBtn.className = 'ui-ag-inline-guard-dialog__btn ui-ag-inline-guard-dialog__btn--danger ui-focus-ring';
        discardBtn.setAttribute('data-inline-guard-choice', 'discard');

        const cancelBtn = doc.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'ui-ag-inline-guard-dialog__btn ui-ag-inline-guard-dialog__btn--ghost ui-focus-ring';
        cancelBtn.setAttribute('data-inline-guard-choice', 'cancel');

        actions.append(cancelBtn, discardBtn, saveBtn);
        d.append(header, body, actions);

        return { dialog: d, title, desc, closeBtn, saveBtn, discardBtn, cancelBtn };
    };

    const promptChoice = ({ statusText = '' } = {}) => {
        if (activePromise) return activePromise;

        const t = i18n?.inline || {};
        const titleText = t.guard_title || 'Unsaved table changes';
        const messageText = formatTemplate(
            t.guard_text || 'You have unsaved inline edits (:status). Save or discard them before continuing.',
            { status: statusText || t.mode_modify || 'Modify' },
        );

        if (!doc?.body || typeof doc.createElement !== 'function') {
            return Promise.resolve('cancel');
        }

        if (!dialogEl) {
            dialogEl = buildDialog();
        }

        if (!dialogEl || typeof dialogEl.dialog.showModal !== 'function') {
            const win = doc.defaultView;
            const confirmed = typeof win?.confirm === 'function' ? win.confirm(`${titleText}\n\n${messageText}`) : false;
            return Promise.resolve(confirmed ? 'discard' : 'cancel');
        }

        const { dialog, title, desc, closeBtn, saveBtn, discardBtn, cancelBtn } = dialogEl;
        const returnFocusEl = doc.activeElement || null;
        title.textContent = titleText;
        desc.textContent = messageText;
        closeBtn.setAttribute('aria-label', i18n?.toolbar?.close || t.guard_cancel || 'Cancel');
        saveBtn.textContent = t.guard_save_continue || 'Save & Continue';
        discardBtn.textContent = t.guard_discard_continue || 'Discard & Continue';
        cancelBtn.textContent = t.guard_cancel || 'Cancel';

        if (!dialog.isConnected) {
            doc.body.appendChild(dialog);
        }

        activePromise = new Promise((resolve) => {
            let settled = false;
            const focusables = [closeBtn, cancelBtn, discardBtn, saveBtn];
            const finish = (choice) => {
                if (settled) return;
                settled = true;
                dialog.removeEventListener('cancel', onNativeCancel);
                dialog.removeEventListener('click', onClick);
                dialog.removeEventListener('keydown', onKeyDown);
                try {
                    if (dialog.open) dialog.close();
                } catch { /* ignore */ }
                if (choice === 'cancel' && returnFocusEl?.isConnected !== false) {
                    returnFocusEl?.focus?.({ preventScroll: true });
                }
                activePromise = null;
                resolve(choice);
            };
            const onNativeCancel = (event) => {
                event.preventDefault();
                finish('cancel');
            };
            const onKeyDown = (event) => {
                if (event.key !== 'Tab') return;
                const first = focusables[0];
                const last = focusables[focusables.length - 1];
                if (event.shiftKey && doc.activeElement === first) {
                    event.preventDefault();
                    last?.focus?.();
                } else if (!event.shiftKey && doc.activeElement === last) {
                    event.preventDefault();
                    first?.focus?.();
                }
            };
            const onClick = (event) => {
                const btn = event.target?.closest?.('[data-inline-guard-choice]');
                if (btn) {
                    finish(btn.getAttribute('data-inline-guard-choice') || 'cancel');
                    return;
                }
                if (event.target === dialog) {
                    finish('cancel');
                }
            };

            dialog.addEventListener('cancel', onNativeCancel);
            dialog.addEventListener('click', onClick);
            dialog.addEventListener('keydown', onKeyDown);
            dialog.showModal();
            saveBtn.focus?.();
        });

        return activePromise;
    };

    const destroy = () => {
        if (dialogEl?.dialog) {
            try {
                if (dialogEl.dialog.open) dialogEl.dialog.close();
            } catch { /* ignore */ }
            dialogEl.dialog.remove?.();
            dialogEl = null;
        }
        activePromise = null;
    };

    return {
        promptChoice,
        isOpen: () => Boolean(dialogEl?.dialog?.open),
        destroy,
    };
}

