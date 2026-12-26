/**
 * Movable modals (Infor LN): drag a centered dialog by its title bar. Covers native `<dialog>`
 * modals (document, lookup/zoom, grid personalize and guard) and the Alpine `x-ui.dialog` panel.
 *
 * - Pointer Events + pointer capture; the offset is a CSS `translate` (custom properties), so the
 *   dialog's own centering and max-height rules stay untouched. Only applied while
 *   `data-dialog-moved` is set.
 * - The header always stays on screen; double-clicking it re-centers the dialog. Moving is optional
 *   (the content is fully usable centered), so it is the only non-drag path needed (WCAG 2.5.7).
 * - Off on viewports narrower than 48rem, on drawers, and on header controls (close, menus, inputs).
 * - Each open starts centered: native dialogs reset on `close`, `x-ui.dialog` on `open-ui-dialog`.
 */

export const DRAG_MIN_VIEWPORT_QUERY = '(min-width: 48rem)';
const HEADER_SELECTOR = [
    'dialog.ui-native-dialog[open] .modal-dialog .modal-header',
    'dialog[open] .ui-lookup-modal__header',
    'dialog[open] .ui-ag-personalize-dialog__header',
    'dialog[open] .ui-ag-inline-guard-dialog__header',
    '[data-ui-dialog] [role="dialog"] > header',
].join(', ');
const SURFACE_SELECTOR = 'dialog, [data-ui-dialog] [role="dialog"]';
const INTERACTIVE_SELECTOR = 'a, button, input, select, textarea, label, summary, [role="button"], [role="menuitem"], [contenteditable], [data-ui-dropdown-trigger], [data-ui-modal-close]';
const VISIBLE_HEADER_PX = 96;

export function clampDialogOffset({ rect, dx, dy, startX = 0, startY = 0, viewportWidth, viewportHeight, headerHeight }) {
    const minLeft = VISIBLE_HEADER_PX - rect.width;
    const maxLeft = viewportWidth - VISIBLE_HEADER_PX;
    const maxTop = viewportHeight - Math.max(headerHeight, 24);
    const left = Math.min(maxLeft, Math.max(minLeft, rect.left + dx));
    const top = Math.min(maxTop, Math.max(0, rect.top + dy));
    return { x: Math.round(startX + (left - rect.left)), y: Math.round(startY + (top - rect.top)) };
}

export function resetDialogPosition(dialog) {
    if (!dialog?.hasAttribute?.('data-dialog-moved')) return;
    dialog.removeAttribute('data-dialog-moved');
    dialog.style.removeProperty('--ui-dialog-drag-x');
    dialog.style.removeProperty('--ui-dialog-drag-y');
}

function dragTarget(event) {
    const header = event.target?.closest?.(HEADER_SELECTOR);
    const dialog = header?.closest?.(SURFACE_SELECTOR);
    if (!header || !dialog || dialog.hasAttribute('data-ui-drawer')) return null;
    const control = event.target.closest(INTERACTIVE_SELECTOR);
    if (control && header.contains(control)) return null;
    return { header, dialog };
}

export function bootDialogDrag(doc = typeof document !== 'undefined' ? document : null, win = typeof window !== 'undefined' ? window : null) {
    if (!doc || !win || doc.documentElement?.dataset?.dialogDragBooted === 'true') return;
    doc.documentElement.dataset.dialogDragBooted = 'true';
    const wideEnough = () => win.matchMedia?.(DRAG_MIN_VIEWPORT_QUERY)?.matches !== false;

    doc.addEventListener('pointerdown', (event) => {
        if (event.button !== 0 || !event.isPrimary || !wideEnough()) return;
        const target = dragTarget(event);
        if (!target) return;
        const { header, dialog } = target;
        const style = dialog.style;
        const startX = parseFloat(style.getPropertyValue('--ui-dialog-drag-x')) || 0;
        const startY = parseFloat(style.getPropertyValue('--ui-dialog-drag-y')) || 0;
        const rect = dialog.getBoundingClientRect();
        const headerHeight = header.getBoundingClientRect().height;
        const originX = event.clientX;
        const originY = event.clientY;
        let moved = false;

        event.preventDefault();
        header.setPointerCapture?.(event.pointerId);

        const onMove = (moveEvent) => {
            const dx = moveEvent.clientX - originX;
            const dy = moveEvent.clientY - originY;
            if (!moved && Math.abs(dx) + Math.abs(dy) < 3) return;
            if (!moved) {
                moved = true;
                dialog.setAttribute('data-dialog-moved', '');
                dialog.classList.add('is-dragging');
                const CustomEventCtor = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
                if (CustomEventCtor) dialog.dispatchEvent?.(new CustomEventCtor('adasi:dialog-drag-start', { bubbles: false }));
            }
            const { x, y } = clampDialogOffset({
                rect, dx, dy, startX, startY,
                viewportWidth: win.innerWidth, viewportHeight: win.innerHeight, headerHeight,
            });
            style.setProperty('--ui-dialog-drag-x', `${x}px`);
            style.setProperty('--ui-dialog-drag-y', `${y}px`);
        };
        const onEnd = () => {
            dialog.classList.remove('is-dragging');
            header.removeEventListener('pointermove', onMove);
            header.removeEventListener('pointerup', onEnd);
            header.removeEventListener('pointercancel', onEnd);
            header.releasePointerCapture?.(event.pointerId);
        };
        header.addEventListener('pointermove', onMove);
        header.addEventListener('pointerup', onEnd);
        header.addEventListener('pointercancel', onEnd);
    });

    doc.addEventListener('dblclick', (event) => {
        const target = dragTarget(event);
        if (target) resetDialogPosition(target.dialog);
    });

    // Each open starts centered; a narrow viewport never keeps an offset.
    doc.addEventListener('close', (event) => {
        if (event.target?.matches?.('dialog')) resetDialogPosition(event.target);
    }, true);
    // `x-ui.dialog` has no native close event, and resetting mid-leave would make the panel jump.
    win.addEventListener('open-ui-dialog', (event) => {
        const name = event.detail?.name ?? event.detail;
        doc.querySelectorAll('[data-ui-dialog] [role="dialog"][data-dialog-moved]').forEach((panel) => {
            if (panel.closest('[data-ui-dialog]')?.getAttribute('data-ui-dialog') === name) resetDialogPosition(panel);
        });
    });
    win.addEventListener('resize', () => {
        if (wideEnough()) return;
        doc.querySelectorAll('[data-dialog-moved]').forEach(resetDialogPosition);
    });
}
