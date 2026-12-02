import { t } from './i18n.js';
import { isSameOriginHttpUrl } from './origin-validator.js';
import { announceFormError, clearFormAnnouncement } from './form-a11y.js';

/**
 * ADASI Portal Supplier - File-preserving async form submit.
 *
 * Forms marked `data-async-submit` are posted with fetch instead of a full page reload so a
 * server-side validation failure (422) never wipes the files the user already selected:
 * browsers cannot refill `<input type="file">` after a reload.
 *
 * Contract with the server: a JSON request receives `{ redirect }` on success (with any flash
 * data kept in the session, never in the body) and Laravel's standard `{ message, errors }` on 422.
 * Without fetch/FormData the form falls back to the classic POST.
 *
 * Events dispatched on the form:
 * - `adasi:form-submitting`  before the request
 * - `adasi:form-errors`      detail: { errors, message } on 422
 * - `adasi:reveal-field`     detail: { element, key } before focusing an errored field (wizards switch step)
 * - `adasi:form-success`     detail: { redirect } just before navigation
 * - `adasi:form-settled`     after any non-navigating outcome (buttons/spinners should be restored)
 */

/**
 * Candidate input names for a Laravel error key, e.g.
 * `invoice.0` -> `invoice[]`, `questionnaire.msds` -> `questionnaire[msds]`.
 */
export function errorKeyToFieldNames(key) {
    const parts = String(key || '').split('.').filter((part) => part !== '');
    if (!parts.length) return [];

    const [base, ...rest] = parts;
    const bracket = (numericAsEmpty) => base + rest
        .map((part) => (/^\d+$/.test(part) && numericAsEmpty ? '[]' : `[${part}]`))
        .join('');

    return [...new Set([bracket(true), bracket(false), base, `${base}[]`])];
}

export function isSameOriginUrl(url, origin) {
    return isSameOriginHttpUrl(url, origin);
}

/** Flatten Laravel `{ field: [messages] }` into ordered `[{ key, message }]`. */
export function flattenErrors(errors) {
    if (!errors || typeof errors !== 'object') return [];

    return Object.entries(errors)
        .map(([key, messages]) => ({ key, message: String([].concat(messages)[0] ?? '') }))
        .filter((item) => item.message !== '');
}

export function findFieldForErrorKey(form, key) {
    if (!form) return null;

    for (const name of errorKeyToFieldNames(key)) {
        const escaped = globalThis.CSS?.escape ? CSS.escape(name) : name.replace(/["\\]/g, '\\$&');
        const selector = `[name="${escaped}"]`;
        if (typeof form.querySelectorAll === 'function') {
            const matches = [...form.querySelectorAll(selector)];
            const visibleMatch = matches.find((el) => el.type !== 'hidden');
            if (visibleMatch) return visibleMatch;
            if (matches[0]) return matches[0];
        } else {
            const field = form.querySelector(selector);
            if (field) return field;
        }
    }

    return null;
}

function revealField(form, key, element) {
    form.dispatchEvent(new CustomEvent('adasi:reveal-field', { detail: { key, element } }));
}

function focusField(element) {
    if (!element) return;

    // Wait for wizards / dialogs to finish opening before scrolling/focusing.
    window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
        const comboboxTrigger = element.closest?.('[x-data^="searchableSelect"], [data-adasi-select]')?.querySelector?.('[role="combobox"]');
        const focusTarget = comboboxTrigger || element;
        const scrollTarget = focusTarget.type === 'file' || focusTarget.type === 'hidden'
            ? (focusTarget.closest?.('[x-data]') || focusTarget.parentElement || focusTarget)
            : focusTarget;
        scrollTarget.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
        if (focusTarget.type !== 'hidden' && typeof focusTarget.focus === 'function') {
            focusTarget.focus({ preventScroll: true });
        }
    }));
}

function errorSummary(form) {
    let summary = form.querySelector('[data-async-error-summary]');
    if (!summary) {
        summary = document.createElement('div');
        summary.setAttribute('data-async-error-summary', '');
        const modalBody = typeof form.querySelector === 'function' ? form.querySelector('.modal-body') : null;
        (modalBody || form).prepend?.(summary);
    }

    return summary;
}

export function clearValidationErrors(form) {
    form.querySelectorAll('[data-async-error]').forEach((node) => node.remove());
    form.querySelectorAll('[data-async-invalid]').forEach((field) => {
        const errorId = field.getAttribute('data-async-error-id');
        if (errorId) {
            const descriptions = (field.getAttribute('aria-describedby') || '').split(/\s+/).filter((id) => id && id !== errorId);
            if (descriptions.length) field.setAttribute('aria-describedby', descriptions.join(' '));
            else field.removeAttribute('aria-describedby');
            field.removeAttribute('data-async-error-id');
        }
        field.removeAttribute('aria-invalid');
        field.removeAttribute('data-async-invalid');
    });

    const summary = form.querySelector('[data-async-error-summary]');
    if (summary) {
        summary.hidden = true;
        summary.replaceChildren();
    }
    clearFormAnnouncement(form.ownerDocument || globalThis.document);
    if (typeof CustomEvent === 'function') {
        form.dispatchEvent?.(new CustomEvent('adasi:form-clear-errors'));
    }
}

let generatedErrorSeq = 0;

function isFileUploadComponentField(form, key) {
    const field = findFieldForErrorKey(form, key);
    return field?.type === 'file' && Boolean(field.closest('[x-data^="adasiFileUploadComponent"]'));
}

function renderInlineError(field, message) {
    if (!field || field.type === 'hidden') return;
    // <x-ui.file-upload> dropzones render their own error from `adasi:form-errors`.
    if (field.type === 'file' && field.closest('[x-data^="adasiFileUploadComponent"]')) return;

    field.setAttribute('aria-invalid', 'true');
    field.setAttribute('data-async-invalid', '');

    const anchor = field.closest?.('[data-async-error-anchor]')
        || field.closest?.('[x-data^="searchableSelect"]')
        || field.closest?.('fieldset')
        || (field.parentElement?.classList?.contains?.('tw:relative') ? field.parentElement : field);

    const note = document.createElement('p');
    const errorId = field.id
        ? `${field.id}-async-error`
        : `adasi-field-async-error-${++generatedErrorSeq}`;
    note.id = errorId;
    const descriptions = (field.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
    field.setAttribute('aria-describedby', [...new Set([...descriptions, note.id])].join(' '));
    field.setAttribute('data-async-error-id', note.id);
    note.className = 'tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error';
    note.setAttribute('data-async-error', '');
    note.textContent = message;
    anchor.insertAdjacentElement('afterend', note);
}

function renderSummary(form, items, fallbackMessage = '') {
    const summary = errorSummary(form);
    const inGridOrModalBody = Boolean(
        summary.parentElement?.classList?.contains?.('tw:grid')
        || summary.parentElement?.classList?.contains?.('modal-body')
    );
    const spacingClass = inGridOrModalBody ? 'tw:mb-0' : 'tw:mb-5';
    summary.className = `${spacingClass} tw:rounded-ui-sm tw:border tw:border-error/40 tw:bg-error-container tw:p-3.5 tw:text-on-error-container`;
    summary.setAttribute('role', 'alert');
    summary.setAttribute('tabindex', '-1');
    summary.setAttribute('data-error-summary', '');

    const title = document.createElement('p');
    title.className = 'tw:m-0 tw:text-ui-sm tw:font-semibold';
    title.textContent = t('js.async_form.errors_title');

    const kept = document.createElement('p');
    kept.className = 'tw:m-0 tw:mt-0.5 tw:text-ui-xs';
    kept.textContent = t('js.async_form.files_kept');

    const list = document.createElement('ul');
    list.className = 'tw:m-0 tw:mt-2 tw:list-disc tw:ps-5 tw:text-ui-xs tw:space-y-1';
    items.forEach(({ key, message }) => {
        const li = document.createElement('li');
        const link = document.createElement('button');
        link.type = 'button';
        link.className = 'ui-focus-ring tw:inline tw:border-0 tw:bg-transparent tw:p-0 tw:text-start tw:font-semibold tw:text-on-error-container tw:underline tw:underline-offset-2 tw:wrap-anywhere';
        link.setAttribute('data-error-field', key);
        link.textContent = message;
        li.append(link);
        list.append(li);
    });

    if (items.length === 0 && fallbackMessage) {
        const li = document.createElement('li');
        li.className = 'tw:font-semibold tw:wrap-anywhere';
        li.textContent = fallbackMessage;
        list.append(li);
    }

    summary.replaceChildren(title, ...(form.dataset.asyncFilesHint === 'false' ? [] : [kept]), list);
    summary.hidden = false;

    return summary;
}

function notify(type, message) {
    if (window.AdasiToast?.[type]) {
        window.AdasiToast[type](message);
    }
}

const loaderTokens = new WeakMap();

function settle(form) {
    if (loaderTokens.has(form)) {
        // Immediate: error summary focus (below) must not hit an inert page.
        window.AdasiLoader?.hide(loaderTokens.get(form), true);
        loaderTokens.delete(form);
    }
    delete form.dataset.asyncSubmitting;
    form.removeAttribute('aria-busy');
    window.AdasiButton?.resetForm?.(form);
    try {
        window.turnstile?.reset?.();
    } catch (error) {
        // Turnstile not rendered on this page.
    }
    form.dispatchEvent(new CustomEvent('adasi:form-settled'));
}

async function readJson(response) {
    try {
        return await response.json();
    } catch (error) {
        return {};
    }
}

export function handleValidationErrors(form, errors, message = '') {
    const items = flattenErrors(errors);
    form.dispatchEvent(new CustomEvent('adasi:form-errors', { detail: { errors: errors || {}, message } }));

    if (form.dataset.asyncInlineErrors !== 'off') {
        items.forEach(({ key, message: text }) => renderInlineError(findFieldForErrorKey(form, key), text));
    }

    const summaryItems = form.dataset.asyncSummarySkipFileErrors === 'true'
        ? items.filter(({ key }) => !isFileUploadComponentField(form, key))
        : items;
    let summary = null;
    if (summaryItems.length > 0 || items.length === 0) {
        summary = renderSummary(form, summaryItems, message);
    } else {
        const existingSummary = form.querySelector('[data-async-error-summary]');
        if (existingSummary) {
            existingSummary.hidden = true;
            existingSummary.replaceChildren();
        }
    }

    const announcementText = items.length > 0
        ? `${t('js.async_form.errors_title')} ${items[0].message}`
        : message;
    if (announcementText) {
        announceFormError(announcementText, { delayMs: 250, doc: form.ownerDocument || globalThis.document });
    }

    const first = items[0];
    const firstField = first ? findFieldForErrorKey(form, first.key) : null;
    if (first) {
        revealField(form, first.key, firstField);
    }

    const firstDialog = firstField?.closest?.('dialog[open], dialog.ui-native-dialog, [role="dialog"]') || null;
    window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
        const dialogVisible = Boolean(firstDialog && (firstDialog.open || firstDialog.offsetParent !== null));
        if (dialogVisible && firstField) {
            const comboboxTrigger = firstField.closest?.('[x-data^="searchableSelect"]')?.querySelector?.('[role="combobox"]');
            const target = comboboxTrigger || firstField;
            target.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
            if (target.type !== 'hidden' && typeof target.focus === 'function') {
                target.focus({ preventScroll: true });
            }
        } else if (summary) {
            summary.scrollIntoView?.({ behavior: 'smooth', block: 'start' });
            summary.focus({ preventScroll: true });
        } else if (firstField) {
            focusField(firstField);
        }
    }));
}

export async function submitAsync(form, submitter = null) {
    form.dataset.asyncSubmitting = 'true';
    form.setAttribute('aria-busy', 'true');
    clearValidationErrors(form);
    form.dispatchEvent(new CustomEvent('adasi:form-submitting'));
    const loaderToken = window.AdasiLoader?.show();
    if (loaderToken !== undefined) loaderTokens.set(form, loaderToken);

    const body = new FormData(form);
    if (submitter?.name) body.append(submitter.name, submitter.value ?? '');

    const token = form.querySelector('input[name="_token"]')?.value
        || document.querySelector('meta[name="csrf-token"]')?.content;

    // Read the raw `action` content attribute, not the `form.action` IDL property: a
    // descendant form control named/id'd "action" (several forms use <input name="action">
    // to carry draft/submitted intent) shadows HTMLFormElement.action per the HTML Standard's
    // named-item lookup, so `form.action` can silently return that element instead of the URL.
    const actionUrl = form.getAttribute('action') || form.action;

    let response;
    try {
        response = await fetch(actionUrl, {
            method: (form.getAttribute('method') || 'POST').toUpperCase(),
            body,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(token ? { 'X-CSRF-TOKEN': token } : {}),
            },
        });
    } catch (error) {
        notify('error', t('js.async_form.failed'));
        settle(form);
        return;
    }

    if (response.ok) {
        const data = await readJson(response);
        if (data.status_url && isSameOriginUrl(data.status_url, window.location.origin)) {
            settle(form);
            form.dispatchEvent(new CustomEvent('adasi:form-processing', { detail: data }));
            return;
        }
        const target = data.redirect || (response.redirected ? response.url : null);
        if (target && isSameOriginUrl(target, window.location.origin)) {
            const successEvent = new CustomEvent('adasi:form-success', {
                bubbles: true,
                cancelable: true,
                detail: { redirect: target },
            });
            form.dispatchEvent(successEvent);
            if (!successEvent.defaultPrevented) {
                window.location.assign(target);
            }
            return;
        }
        notify('error', t('js.async_form.failed'));
        settle(form);
        return;
    }

    if (response.status === 413) {
        const message = t('js.async_form.too_large');
        const field = form.querySelector('input[type="file"]');
        const key = String(field?.name || 'file').replace(/\[\]$/, '');
        settle(form);
        handleValidationErrors(form, { [key]: [message] }, message);
        return;
    }

    if (response.status === 409) {
        const data = await readJson(response);
        settle(form);
        const conflictEvent = new CustomEvent('adasi:form-conflict', {
            bubbles: true,
            cancelable: true,
            detail: { status: 409, data, form },
        });
        form.dispatchEvent(conflictEvent);
        if (!conflictEvent.defaultPrevented) {
            notify('warning', data.message || t('js.async_form.failed'));
            if (data.redirect && isSameOriginUrl(data.redirect, window.location.origin)) {
                window.location.assign(data.redirect);
            }
        }
        return;
    }

    if (response.status === 422) {
        const data = await readJson(response);
        settle(form);
        handleValidationErrors(form, data.errors, data.message || '');
        return;
    }

    // 419 (expired session) and 429 (throttled) share one message; it already says to reload if the session ended.
    notify('error', t('js.async_form.failed'));
    settle(form);
}

function onSubmit(event) {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('[data-async-submit]')) return;
    // Client-side validation (Alpine/inline handlers) already blocked this submit.
    if (event.defaultPrevented) return;
    if (typeof window.fetch !== 'function' || typeof window.FormData !== 'function') return;

    event.preventDefault();
    if (form.dataset.asyncSubmitting === 'true') return;

    submitAsync(form, event.submitter || null);
}

/** Error-summary links (async and server-rendered `[data-error-summary]`) jump to their field. */
function onSummaryClick(event) {
    const link = event.target.closest?.('[data-error-summary] [data-error-field]');
    if (!link) return;

    const form = link.closest('form') || document.getElementById(link.closest('[data-error-summary]')?.dataset.errorSummary || '');
    if (!(form instanceof HTMLFormElement)) return;

    event.preventDefault();
    const key = link.getAttribute('data-error-field');
    const field = findFieldForErrorKey(form, key);
    revealField(form, key, field);
    focusField(field);
}

function onFilesChanged(event) {
    const target = event.target;
    const form = target?.closest?.('form[data-async-submit]');
    if (!(form instanceof HTMLFormElement) || Number(event.detail?.count ?? 0) <= 0) return;

    const inputId = event.detail?.id;
    const input = inputId ? form.querySelector(`#${CSS.escape(inputId)}`) : null;
    const baseName = String(input?.name || '').replace(/\[\]$/, '');
    if (!baseName) return;

    const summary = form.querySelector('[data-async-error-summary]');
    if (!summary || summary.hidden) return;

    summary.querySelectorAll('[data-error-field]').forEach((btn) => {
        const key = btn.getAttribute('data-error-field') || '';
        if (key === baseName || key.startsWith(`${baseName}.`)) {
            btn.closest('li')?.remove();
        }
    });

    if (!summary.querySelector('li')) {
        summary.hidden = true;
        summary.replaceChildren();
        clearFormAnnouncement(form.ownerDocument || globalThis.document);
    }
}

function onDialogClose(event) {
    const dialog = event.target;
    if (!(dialog instanceof HTMLElement) || dialog.tagName !== 'DIALOG') return;

    dialog.querySelectorAll('form[data-async-submit]').forEach((form) => {
        clearValidationErrors(form);
    });
}

if (typeof document !== 'undefined') {
    // Bubble phase on document: runs after form-level handlers (validation, ceiling checks).
    document.addEventListener('submit', onSubmit);
    document.addEventListener('click', onSummaryClick);
    document.addEventListener('adasi:files-changed', onFilesChanged);
    document.addEventListener('close', onDialogClose, true);

    window.AdasiAsyncForm = Object.freeze({
        submit: submitAsync,
        clearErrors: clearValidationErrors,
        findFieldForErrorKey,
        errorKeyToFieldNames,
    });
}
