/**
 * CSP-safe delegated confirmation handler for forms marked with `data-adasi-confirm-submit`.
 * Replaces inline `onsubmit="event.preventDefault(); window.AdasiAlert.confirm(...)"` attributes.
 */

const confirmedForms = new WeakSet();

function submitConfirmedForm(form, useButtonSubmit, win) {
    if (useButtonSubmit && typeof win?.AdasiButton?.submitForm === 'function') {
        win.AdasiButton.submitForm(form);
        return;
    }

    if (typeof form.submit === 'function') {
        form.submit();
    }
}

export function handleConfirmSubmitEvent(event, win = typeof window !== 'undefined' ? window : globalThis) {
    const form = event?.target;
    if (!form || typeof form.matches !== 'function' || !form.matches('form[data-adasi-confirm-submit]')) {
        return false;
    }

    if (event.defaultPrevented) {
        return false;
    }

    if (confirmedForms.has(form)) {
        confirmedForms.delete(form);
        return false;
    }

    event.preventDefault();

    if (form.dataset?.confirmValidate === 'true' && typeof form.reportValidity === 'function' && !form.reportValidity()) {
        return false;
    }

    const mode = form.dataset?.adasiConfirmSubmit || 'confirm';
    const options = {
        title: form.dataset?.confirmTitle || '',
        text: form.dataset?.confirmText || '',
        confirmText: form.dataset?.confirmOk || '',
        cancelText: form.dataset?.confirmCancel || '',
    };
    const useButtonSubmit = form.dataset?.confirmUseButtonSubmit === 'true';

    const alertApi = win?.AdasiAlert;
    const confirmFn = mode === 'danger' ? alertApi?.confirmDanger : alertApi?.confirm;

    if (typeof confirmFn === 'function') {
        Promise.resolve(confirmFn.call(alertApi, options)).then((result) => {
            if (result?.isConfirmed) {
                confirmedForms.add(form);
                try {
                    submitConfirmedForm(form, useButtonSubmit, win);
                } finally {
                    confirmedForms.delete(form);
                }
            }
        });
        return true;
    }

    const fallbackText = [options.title, options.text].filter(Boolean).join('\n');
    if (typeof win?.confirm === 'function' && win.confirm(fallbackText)) {
        confirmedForms.add(form);
        try {
            submitConfirmedForm(form, useButtonSubmit, win);
        } finally {
            confirmedForms.delete(form);
        }
    }

    return true;
}

export function installConfirmSubmitDelegator(
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : globalThis,
) {
    if (!doc || typeof doc.addEventListener !== 'function') {
        return () => {};
    }

    const listener = (event) => {
        handleConfirmSubmitEvent(event, win);
    };

    doc.addEventListener('submit', listener);

    return () => {
        doc.removeEventListener?.('submit', listener);
    };
}
