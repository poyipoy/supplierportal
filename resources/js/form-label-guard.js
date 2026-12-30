/**
 * ADASI Portal Supplier — Form Label Click Guard
 *
 * Ensures only the active field control itself responds to pointer clicks. Clicking a static
 * `<label>` outside a text/number/textarea/select/date/time/lookup/button field is ignored
 * (no focus jump, no popup/calendar/modal open) while preserving full programmatic `<label for>`
 * semantics for screen readers, no-JS fallback, and form-a11y announcements.
 *
 * Exceptions:
 * - Direct clicks on interactive controls nested inside a wrapping `<label>` pass through.
 * - Checkboxes and radios keep label toggling for small-target usability (WCAG 2.5.8).
 * - Explicit file-upload button labels (`.neg-composer__file-trigger`, `.mtc-file-label`,
 *   `.mtc-file-action-btn`, or `[data-file-trigger]`) keep triggering their hidden file input.
 */

const guardedDocs = new WeakSet();

const INTERACTIVE_DESCENDANT_SELECTOR = [
    'input',
    'textarea',
    'select',
    'button',
    'a[href]',
    'summary',
    '[contenteditable]:not([contenteditable="false"])',
    '[role="button"]',
    '[role="combobox"]',
    '[data-adasi-select]',
    '[data-adasi-select-popover]',
    '[data-adasi-searchable-select-popover]',
    '[data-ui-browse-field]',
    '[data-calendar-trigger]',
    '[data-calendar-boundary]',
    '[data-time-input]',
    '[data-file-upload-trigger]',
].join(', ');

const FILE_TRIGGER_LABEL_SELECTOR = [
    '[data-file-trigger]',
    '.neg-composer__file-trigger',
    '.mtc-file-label',
    '.mtc-file-action-btn',
].join(', ');

function escapeCssId(id, doc) {
    const raw = String(id ?? '');
    const css = doc?.defaultView?.CSS || globalThis.CSS;
    if (typeof css?.escape === 'function') {
        return css.escape(raw);
    }
    return raw.replace(/([!"#$%&'()*+,./:;<=>?@[\\\]^`{|}~\s])/g, '\\$1');
}

function isClickInsideInteractiveControl(target, label) {
    let cur = target;
    while (cur && cur !== label && cur.nodeType === 1) {
        if (typeof cur.matches === 'function' && cur.matches(INTERACTIVE_DESCENDANT_SELECTOR)) {
            return true;
        }
        cur = cur.parentNode;
    }
    return false;
}

function resolveLabelControl(label, doc) {
    if (!label) return null;
    if (label.control) return label.control;

    const forId = label.getAttribute?.('for');
    if (forId) {
        if (typeof doc?.getElementById === 'function') {
            const byId = doc.getElementById(forId);
            if (byId) return byId;
        }
        if (typeof doc?.querySelector === 'function') {
            try {
                const bySelector = doc.querySelector(`#${escapeCssId(forId, doc)}`);
                if (bySelector) return bySelector;
            } catch {
                // Ignore invalid selectors in minimal DOM mocks.
            }
        }
    }

    return label.querySelector?.('input, select, textarea, button') || null;
}

function isAllowedLabelActivation(label, control) {
    if (!control) return false;
    const tag = String(control.tagName || '').toUpperCase();
    if (tag === 'INPUT') {
        const type = String(control.type || control.getAttribute?.('type') || 'text').toLowerCase();
        if (type === 'checkbox' || type === 'radio') {
            return true;
        }
        if (type === 'file') {
            return typeof label.matches === 'function' && label.matches(FILE_TRIGGER_LABEL_SELECTOR);
        }
    }
    return false;
}

export function shouldIgnoreLabelClick(event, doc = globalThis.document) {
    const target = event?.target;
    if (!target || typeof target.closest !== 'function') return false;

    const label = target.closest('label');
    if (!label) return false;

    if (isClickInsideInteractiveControl(target, label)) {
        return false;
    }

    const control = resolveLabelControl(label, doc);
    if (!control) return false;

    return !isAllowedLabelActivation(label, control);
}

export function bootFormLabelGuard(doc = globalThis.document) {
    if (!doc || typeof doc.addEventListener !== 'function' || guardedDocs.has(doc)) return;
    guardedDocs.add(doc);

    doc.addEventListener('click', (event) => {
        if (!shouldIgnoreLabelClick(event, doc)) return;
        if (event.cancelable) {
            event.preventDefault();
        }
    }, true);
}
