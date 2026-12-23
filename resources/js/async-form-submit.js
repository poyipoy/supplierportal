import { t } from './i18n.js';
import { isSameOriginHttpUrl } from './origin-validator.js';
import { announceFormError, clearFormAnnouncement } from './form-a11y.js';
import {
    getSameOriginParentShell,
    isWorkspaceEmbedContext,
    resolveEmbedSafeNavigation,
} from './workspace-navigation.js';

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

/** The other way round: `attachments[1][]` -> `attachments.1`, `invoice[]` -> `invoice`. */
export function fieldNameToErrorKey(name) {
    return String(name || '').replace(/\[\]$/, '').replace(/\[([^\]]+)\]/g, '.$1');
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

function resolveFileUploadFocusTarget(element) {
    if (element?.type !== 'file') return null;
    const container = element.closest?.('[x-data^="adasiFileUploadComponent"]');
    if (!container) return null;
    const trigger = container.querySelector?.('[data-file-upload-trigger]');
    if (trigger && trigger.offsetParent !== null) return trigger;

    return container.querySelector?.('button:not([disabled])') || null;
}

const SVG_NS = 'http://www.w3.org/2000/svg';

function resolveDatePicker(element) {
    const picker = element?.closest?.('[data-adasi-date-picker]');
    if (!picker) return null;
    const enhanced = picker.querySelector?.('[data-calendar-enhanced]');
    if (!enhanced || enhanced.hidden) return null;

    return picker;
}

function resolveDatePickerTrigger(element) {
    return resolveDatePicker(element)?.querySelector?.('[data-calendar-trigger]') || null;
}

function resolveBrowseFieldTarget(element) {
    const container = element?.closest?.('[data-ui-browse-field]');
    if (!container) return null;

    return container.querySelector?.('[data-ui-browse-display], [data-ui-browse-trigger]') || null;
}

function resolveFocusTarget(element) {
    if (!element) return null;
    const comboboxTrigger = element.closest?.('[x-data^="searchableSelect"], [data-adasi-select]')?.querySelector?.('[role="combobox"]');
    const dateTrigger = resolveDatePickerTrigger(element);
    const fileTrigger = resolveFileUploadFocusTarget(element);
    const browseTarget = resolveBrowseFieldTarget(element);

    return comboboxTrigger || dateTrigger || fileTrigger || browseTarget || element;
}

function focusResolvedTarget(element) {
    const focusTarget = resolveFocusTarget(element);
    if (!focusTarget) return;

    const scrollTarget = element.type === 'file' || focusTarget.type === 'hidden'
        ? (element.closest?.('[x-data]') || focusTarget.parentElement || focusTarget)
        : focusTarget;
    scrollTarget.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
    if (focusTarget.type !== 'hidden' && typeof focusTarget.focus === 'function') {
        focusTarget.focus({ preventScroll: true });
    }
}

function focusField(element) {
    if (!element) return;

    // Wait for wizards / dialogs to finish opening before scrolling/focusing.
    window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
        focusResolvedTarget(element);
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

    form.querySelectorAll('[data-server-error-summary]').forEach((node) => {
        node.hidden = true;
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

function markFieldInvalid(target, errorId) {
    if (!target) return;
    target.setAttribute('aria-invalid', 'true');
    target.setAttribute('data-async-invalid', '');
    const descriptions = (target.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
    target.setAttribute('aria-describedby', [...new Set([...descriptions, errorId])].join(' '));
    target.setAttribute('data-async-error-id', errorId);
}

function createErrorSummaryIcon(doc) {
    if (typeof doc?.createElementNS !== 'function') return null;

    const svg = doc.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', '16');
    svg.setAttribute('height', '16');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.75');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    svg.setAttribute('class', 'ui-icon tw:shrink-0 tw:text-error');

    const circle = doc.createElementNS(SVG_NS, 'circle');
    circle.setAttribute('cx', '12');
    circle.setAttribute('cy', '12');
    circle.setAttribute('r', '10');

    const lineOne = doc.createElementNS(SVG_NS, 'path');
    lineOne.setAttribute('d', 'm15 9-6 6');

    const lineTwo = doc.createElementNS(SVG_NS, 'path');
    lineTwo.setAttribute('d', 'm9 9 6 6');

    svg.append(circle, lineOne, lineTwo);
    return svg;
}

function renderInlineError(field, message) {
    const browseContainer = field?.closest?.('[data-ui-browse-field]');
    if (!field || (field.type === 'hidden' && !browseContainer)) return;
    // <x-ui.file-upload> dropzones render their own error from `adasi:form-errors`.
    if (field.type === 'file' && field.closest('[x-data^="adasiFileUploadComponent"]')) return;

    const targetField = browseContainer ? (resolveBrowseFieldTarget(field) || field) : field;
    const doc = field.ownerDocument || globalThis.document;
    const note = doc.createElement('p');
    const errorId = targetField.id
        ? `${targetField.id}-async-error`
        : `adasi-field-async-error-${++generatedErrorSeq}`;
    note.id = errorId;
    note.className = 'tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error';
    note.setAttribute('data-async-error', '');
    note.textContent = message;

    markFieldInvalid(targetField, errorId);
    const dateTrigger = resolveDatePickerTrigger(field);
    if (dateTrigger && dateTrigger !== targetField) {
        markFieldInvalid(dateTrigger, errorId);
    }

    const datePicker = resolveDatePicker(field);
    const anchor = field.closest?.('[data-async-error-anchor]')
        || browseContainer
        || datePicker
        || field.closest?.('[x-data^="searchableSelect"]')
        || field.closest?.('fieldset')
        || (field.parentElement?.classList?.contains?.('tw:relative') ? field.parentElement : field);

    anchor.insertAdjacentElement('afterend', note);
}

function renderSummary(form, items, fallbackMessage = '') {
    const doc = form.ownerDocument || globalThis.document;
    form.querySelectorAll?.('[data-server-error-summary]')?.forEach((node) => {
        node.hidden = true;
    });
    const summary = errorSummary(form);
    const parent = summary.parentElement;
    const parentClasses = typeof parent?.className === 'string' ? parent.className : '';
    const computed = parent && typeof window.getComputedStyle === 'function' ? window.getComputedStyle(parent) : null;
    const parentDisplay = computed?.display || '';
    const parentFlexDirection = computed?.flexDirection || '';
    const hasClass = (pattern, exactClass) => Boolean(parent?.classList?.contains?.(exactClass)) || pattern.test(parentClasses);

    const isGridParent = hasClass(/(?:^|\s)tw:(?:[a-z0-9-]+:)*grid(?=$|\s)/, 'tw:grid')
        || parentDisplay === 'grid'
        || parentDisplay === 'inline-grid';
    const isFlexRowParent = (hasClass(/(?:^|\s)tw:(?:[a-z0-9-]+:)*flex(?=$|\s)/, 'tw:flex') || parentDisplay === 'flex' || parentDisplay === 'inline-flex')
        && !hasClass(/(?:^|\s)tw:(?:[a-z0-9-]+:)*flex-col(?:-reverse)?(?=$|\s)/, 'tw:flex-col')
        && parentFlexDirection !== 'column'
        && parentFlexDirection !== 'column-reverse';
    const inGridOrModalBody = isGridParent || isFlexRowParent || Boolean(parent?.classList?.contains?.('modal-body'));
    const spacingClass = inGridOrModalBody ? 'tw:mb-0' : 'tw:mb-5';
    const flexBasisClass = isFlexRowParent ? ' tw:basis-full' : '';
    summary.className = `${spacingClass} tw:col-span-full tw:w-full tw:min-w-0 tw:scroll-mt-20${flexBasisClass} tw:rounded-ui-md tw:border tw:border-error/40 tw:bg-error-container tw:p-4 tw:text-on-error-container`;

    const title = doc.createElement('p');
    title.id = summary.id ? `${summary.id}-title` : `adasi-error-summary-title-${++generatedErrorSeq}`;
    title.setAttribute?.('id', title.id);
    title.className = 'tw:m-0 tw:flex tw:items-center tw:gap-2 tw:text-ui-sm tw:font-semibold';
    const titleText = t('js.async_form.errors_title');
    const titleIcon = createErrorSummaryIcon(doc);
    if (titleIcon) {
        const titleLabel = doc.createElement('span');
        titleLabel.textContent = titleText;
        title.append(titleIcon, titleLabel);
    } else {
        title.textContent = titleText;
    }

    summary.setAttribute('role', 'alert');
    summary.setAttribute('tabindex', '-1');
    summary.setAttribute('aria-labelledby', title.id);
    summary.setAttribute('data-error-summary', '');

    const kept = doc.createElement('p');
    kept.className = 'tw:m-0 tw:mt-1 tw:text-ui-xs';
    kept.textContent = t('js.async_form.files_kept');

    const list = doc.createElement('ul');
    list.className = 'tw:m-0 tw:mt-2 tw:list-disc tw:ps-5 tw:text-ui-sm tw:leading-normal tw:space-y-1.5';
    items.forEach(({ key, message }) => {
        const li = doc.createElement('li');
        const link = doc.createElement('button');
        link.type = 'button';
        link.className = 'ui-focus-ring tw:inline tw:border-0 tw:bg-transparent tw:p-0 tw:text-start tw:font-semibold tw:text-on-error-container tw:underline tw:underline-offset-2 tw:wrap-anywhere';
        link.setAttribute('data-error-field', key);
        link.textContent = message;
        li.append(link);
        list.append(li);
    });

    if (items.length === 0 && fallbackMessage) {
        const li = doc.createElement('li');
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
            focusResolvedTarget(firstField);
        } else if (summary) {
            summary.scrollIntoView?.({ behavior: 'smooth', block: 'start' });
            summary.focus({ preventScroll: true });
        } else if (firstField) {
            focusField(firstField);
        }
    }));
}

function navigateFormRedirect(target) {
    if (!isWorkspaceEmbedContext(window)) {
        window.location.assign(target);
        return;
    }

    const plan = resolveEmbedSafeNavigation(target, window);
    if (!plan) return;

    if (plan.mode === 'breakout') {
        const parentShell = getSameOriginParentShell(window);
        if (typeof parentShell?.breakoutToTop === 'function') {
            parentShell.breakoutToTop(plan.url);
            return;
        }
        try {
            window.top.location.assign(plan.url);
            return;
        } catch {
            // Fall through to current window navigation.
        }
    }

    window.location.assign(plan.url);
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
                navigateFormRedirect(target);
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
                navigateFormRedirect(data.redirect);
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

function clearSummaryKeys(form, errorKey) {
    if (!form || !errorKey) return;
    const summary = form.querySelector('[data-async-error-summary]');
    if (!summary || summary.hidden) return;

    summary.querySelectorAll('[data-error-field]').forEach((btn) => {
        const key = btn.getAttribute('data-error-field') || '';
        if (key === errorKey || key.startsWith(`${errorKey}.`)) {
            btn.closest('li')?.remove();
        }
    });

    if (!summary.querySelector('li')) {
        summary.hidden = true;
        summary.replaceChildren();
        clearFormAnnouncement(form.ownerDocument || globalThis.document);
    }
}

function onFilesChanged(event) {
    const target = event.target;
    const form = target?.closest?.('form[data-async-submit]');
    if (!(form instanceof HTMLFormElement) || Number(event.detail?.count ?? 0) <= 0) return;

    const inputId = event.detail?.id;
    const input = inputId ? form.querySelector(`#${CSS.escape(inputId)}`) : null;
    clearSummaryKeys(form, fieldNameToErrorKey(input?.name));
}

function onLookupPicked(event) {
    const fieldEl = event.target?.closest?.('[data-ui-browse-field]');
    const form = fieldEl?.closest?.('form[data-async-submit]');
    if (!(form instanceof HTMLFormElement)) return;

    const valInput = fieldEl.querySelector('[data-ui-browse-value]');
    const displayTarget = resolveBrowseFieldTarget(valInput || fieldEl);
    const errorKey = fieldNameToErrorKey(valInput?.name);
    const pickedValue = String(event.detail?.value ?? valInput?.value ?? '').trim();
    const hasValues = pickedValue !== '' || (Array.isArray(event.detail?.values) && event.detail.values.length > 0);
    if (!hasValues) return;

    if (displayTarget) {
        const errorId = displayTarget.getAttribute('data-async-error-id');
        if (errorId) {
            const described = (displayTarget.getAttribute('aria-describedby') || '').split(/\s+/).filter((id) => id && id !== errorId);
            if (described.length) displayTarget.setAttribute('aria-describedby', described.join(' '));
            else displayTarget.removeAttribute('aria-describedby');
            displayTarget.removeAttribute('data-async-error-id');
            form.querySelector(`#${CSS.escape(errorId)}[data-async-error]`)?.remove();
        }
        displayTarget.removeAttribute('aria-invalid');
        displayTarget.removeAttribute('data-async-invalid');
    }

    clearSummaryKeys(form, errorKey);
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
    document.addEventListener('adasi:lookup-picked', onLookupPicked);
    document.addEventListener('close', onDialogClose, true);

    window.AdasiAsyncForm = Object.freeze({
        submit: submitAsync,
        clearErrors: clearValidationErrors,
        findFieldForErrorKey,
        errorKeyToFieldNames,
    });
}
