/**
 * Reusable Bulk Action Bridges for ADASI AG Grid Community:
 * - Single-flight DRP Transfer Export (`POST finance.drp.export-transfer`)
 * - Single-flight Bulk Form Submission (`invoice_ids[]`, `claim_ids[]`, `award_ids[]`)
 * - Pure-DOM Dynamic Mark Paid Modal loader (using DOMParser, zero `innerHTML`)
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 * Zero raw hex colors.
 */

import { formatTemplate, isSafeGridUrl } from './adasi-ag-dom.js';

const PENDING_EXPORTS_STORAGE_KEY = 'adasi:pending-export-jobs:v1';
const EXPORT_POLL_INTERVAL_MS = 1500;
const EXPORT_POLL_MAX_ATTEMPTS = 120;

function readCsrfToken(doc) {
    return doc?.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.('content')?.trim() || '';
}

function recordPendingExportJob(data, win) {
    try {
        const storage = win?.localStorage;
        if (!storage) return;
        const existing = JSON.parse(storage.getItem(PENDING_EXPORTS_STORAGE_KEY) || '[]');
        const list = Array.isArray(existing) ? existing : [];
        list.push({
            exportJobId: String(data.export_job_id || ''),
            statusUrl: data.status_url || null,
            startedAt: Date.now(),
            exportsUrl: data.exports_url || null,
            cancelUrl: data.cancel_url || null,
            status: 'queued',
            stage: 'queued',
            progress: 0,
            processedRows: 0,
            totalRows: 0,
        });
        storage.setItem(PENDING_EXPORTS_STORAGE_KEY, JSON.stringify(list.slice(-25)));
    } catch {
        // Ignore storage errors in private browsing mode.
    }
}

function pollTransferExportStatus({ statusUrl, i18n, doc, win, fetchImpl }) {
    if (!isSafeGridUrl(statusUrl) || typeof fetchImpl !== 'function') return;
    let attempts = 0;

    const check = async () => {
        attempts += 1;
        if (attempts > EXPORT_POLL_MAX_ATTEMPTS) return;
        try {
            const response = await fetchImpl(statusUrl, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (response.status === 401 || response.status === 419) {
                win?.AdasiSessionSync?.handleActionResponse?.(response);
                return;
            }
            if (!response.ok) return;
            const job = await response.json();
            if (job?.status === 'completed' && isSafeGridUrl(job.download_url)) {
                win?.AdasiToast?.success?.(i18n?.bulk_export?.completed || 'Transfer export completed.');
                const link = doc?.createElement?.('a');
                if (link && doc.body) {
                    link.setAttribute('href', job.download_url);
                    link.setAttribute('download', String(job.file_name || 'DRP_TRANSFER.xlsx'));
                    doc.body.appendChild(link);
                    link.click();
                    link.remove();
                }
            } else if (job?.status === 'failed') {
                win?.AdasiToast?.error?.(job.message || i18n?.bulk_export?.failed || 'Transfer export failed.');
            } else if (job?.status === 'queued' || job?.status === 'processing') {
                setTimeout(check, EXPORT_POLL_INTERVAL_MS);
            }
        } catch {
            // Stop polling on network failure.
        }
    };

    setTimeout(check, EXPORT_POLL_INTERVAL_MS);
}

/**
 * Reusable single-flight DRP Transfer Export bridge (`POST finance.drp.export-transfer` with Hashid `batch_ids[]`).
 */
export function bindDrpTransferExport({
    gridEl,
    controller,
    buttonEl,
    endpointUrl,
    i18n = {},
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    fetchImpl = null,
} = {}) {
    if (!gridEl || !buttonEl || !isSafeGridUrl(endpointUrl)) return () => {};
    const doFetch = fetchImpl || win?.fetch?.bind(win) || (typeof fetch === 'function' ? fetch : null);
    const unregisterBusy = controller?.registerBulkBusyControl?.(buttonEl);

    const onSelectionChange = (event) => {
        if (controller?.isBulkBusy?.()) return;
        buttonEl.disabled = (Number(event?.detail?.count) || 0) === 0;
    };

    const onClick = async () => {
        if (buttonEl.disabled || controller?.isBulkBusy?.()) return;
        const selectedRows = controller?.getSelectedRows?.() || [];
        const batchIds = selectedRows.map((row) => String(row?.id || '').trim()).filter(Boolean);
        if (batchIds.length === 0) return;

        const copy = i18n?.bulk_export || {};
        const confirmTitle = buttonEl.dataset?.confirmTitle || copy.confirm_title || 'Export Transfer';
        const defaultConfirmMsg = batchIds.length === 1
            ? 'Export transfer data for 1 selected batch?'
            : 'Export transfer data for :count selected batches?';
        const confirmMsg = formatTemplate(
            buttonEl.dataset?.confirmMessage || copy.confirm_message || defaultConfirmMsg,
            { count: batchIds.length },
        );

        let confirmed = false;
        if (typeof win?.AdasiAlert?.confirm === 'function') {
            const result = await win.AdasiAlert.confirm({
                title: confirmTitle,
                text: confirmMsg,
                message: confirmMsg,
                confirmText: buttonEl.dataset?.confirmYes || copy.confirm_button || 'Yes, Export',
                cancelText: buttonEl.dataset?.confirmCancel || copy.cancel_button || 'Cancel',
                confirmTone: 'primary',
            });
            confirmed = result === true || Boolean(result?.isConfirmed);
        } else if (typeof win?.confirm === 'function') {
            confirmed = win.confirm(`${confirmTitle}\n\n${confirmMsg}`) === true;
        }
        if (!confirmed || typeof doFetch !== 'function') return;
        if (!controller?.setBulkBusy?.(true, [buttonEl])) return;

        try {
            const csrfToken = readCsrfToken(doc);
            const headers = {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            };
            if (csrfToken) headers['X-CSRF-TOKEN'] = csrfToken;

            const response = await doFetch(endpointUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: JSON.stringify({ batch_ids: batchIds }),
            });

            if (response.status === 401 || response.status === 419) {
                win?.AdasiSessionSync?.handleActionResponse?.(response);
                return;
            }

            let payload = null;
            try { payload = await response.json(); } catch { payload = null; }

            if (!response.ok) {
                win?.AdasiToast?.error?.(payload?.message || payload?.error || copy.error || 'Transfer export failed.');
                return;
            }

            win?.AdasiToast?.success?.(payload?.message || copy.dispatched || 'Transfer export queued.');
            if (payload) recordPendingExportJob(payload, win);
            if (payload?.status_url) {
                pollTransferExportStatus({ statusUrl: payload.status_url, i18n, doc, win, fetchImpl: doFetch });
            }
            controller?.clearSelection?.();
            void controller?.reload?.({ resetPage: false });
        } catch {
            win?.AdasiToast?.error?.(copy.error || 'Transfer export failed.');
        } finally {
            controller?.setBulkBusy?.(false, [buttonEl]);
            buttonEl.disabled = (controller?.getSelectedRows?.()?.length || 0) === 0;
        }
    };

    gridEl.addEventListener('adasi:ag-grid:selection-change', onSelectionChange);
    buttonEl.addEventListener('click', onClick);

    return () => {
        unregisterBusy?.();
        gridEl.removeEventListener('adasi:ag-grid:selection-change', onSelectionChange);
        buttonEl.removeEventListener('click', onClick);
    };
}

/**
 * Reusable single-flight bulk form submission helper.
 */
export function bindBulkFormSubmission({
    gridEl,
    controller,
    formEl,
    inputName,
    submitBtnEl = null,
    emptyMessage = null,
    extraHiddenBuilder = null,
    onBeforeSubmit = null,
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
} = {}) {
    if (!gridEl || !formEl || !inputName || !doc) return () => {};
    const unregisterBusy = submitBtnEl ? controller?.registerBulkBusyControl?.(submitBtnEl) : null;

    const onSelectionChange = (event) => {
        if (!submitBtnEl || controller?.isBulkBusy?.() || submitBtnEl.dataset?.alwaysDisabled === 'true') return;
        submitBtnEl.disabled = (Number(event?.detail?.count) || 0) === 0;
    };

    const appendHidden = (name, value) => {
        const hidden = doc.createElement('input');
        hidden.type = 'hidden';
        hidden.name = name;
        hidden.value = String(value);
        hidden.setAttribute('data-adasi-bulk-generated', '1');
        formEl.appendChild(hidden);
    };

    const onSubmit = (event) => {
        if (controller?.isBulkBusy?.()) {
            event.preventDefault();
            return;
        }
        const selectedRows = controller?.getSelectedRows?.() || [];
        if (selectedRows.length === 0) {
            event.preventDefault();
            if (emptyMessage) {
                win?.AdasiToast?.warning?.(emptyMessage) || win?.AdasiToast?.error?.(emptyMessage);
            }
            return;
        }

        formEl.querySelectorAll('input[data-adasi-bulk-generated="1"]').forEach((el) => el.remove());
        for (const row of selectedRows) {
            const id = String(row?.id || '').trim();
            if (id) appendHidden(inputName, id);
        }

        // Mirror visible fields inside bulkBarEl into hidden inputs before setBulkBusy disables them.
        const bulkBarEl = gridEl.querySelector?.('[data-adasi-grid-bulk-bar]');
        if (bulkBarEl && (formEl.contains?.(bulkBarEl) || bulkBarEl.contains?.(formEl))) {
            const scopeEl = bulkBarEl.contains?.(formEl) ? formEl : bulkBarEl;
            scopeEl.querySelectorAll('input:not([type="hidden"]):not([type="submit"]):not([type="button"]), select, textarea').forEach((field) => {
                const name = field.getAttribute?.('name');
                if (name && !field.disabled) appendHidden(name, field.value ?? '');
            });
        }

        if (typeof extraHiddenBuilder === 'function') extraHiddenBuilder(selectedRows, appendHidden);
        if (typeof onBeforeSubmit === 'function') {
            onBeforeSubmit(selectedRows, event);
            if (event.defaultPrevented) return;
        }

        controller?.setBulkBusy?.(true, submitBtnEl ? [submitBtnEl] : []);
    };

    gridEl.addEventListener('adasi:ag-grid:selection-change', onSelectionChange);
    formEl.addEventListener('submit', onSubmit);

    return () => {
        unregisterBusy?.();
        gridEl.removeEventListener('adasi:ag-grid:selection-change', onSelectionChange);
        formEl.removeEventListener('submit', onSubmit);
    };
}

/**
 * Open an existing Mark Paid `<dialog>` or fetch it lazily via `finance.drp.paid.mark-paid-modal`,
 * parsing safely via DOMParser (zero `innerHTML`) and booting Alpine + Calendar + AdasiModal.
 */
export async function openDynamicMarkPaidModal({
    modalId,
    modalUrl,
    hostEl,
    triggerEl = null,
    i18n = {},
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    fetchImpl = null,
} = {}) {
    if (!doc) return false;
    const existing = modalId ? doc.getElementById(modalId) : null;
    if (existing) {
        win?.AdasiModal?.getOrCreateInstance?.(existing)?.show?.(triggerEl);
        return true;
    }
    if (!modalUrl || !isSafeGridUrl(modalUrl) || !hostEl) return false;

    const doFetch = fetchImpl || win?.fetch?.bind(win) || (typeof fetch === 'function' ? fetch : null);
    if (typeof doFetch !== 'function') return false;

    if (triggerEl) {
        triggerEl.disabled = true;
        triggerEl.setAttribute?.('aria-busy', 'true');
    }

    try {
        const response = await doFetch(modalUrl, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (response.status === 401 || response.status === 419) {
            win?.AdasiSessionSync?.handleActionResponse?.(response);
            return false;
        }
        if (!response.ok) {
            win?.AdasiToast?.error?.(i18n?.states?.error_message || 'Could not load payment dialog.');
            return false;
        }

        const html = await response.text();
        const ParserCtor = win?.DOMParser || (typeof DOMParser === 'function' ? DOMParser : null);
        if (!ParserCtor) return false;
        const parsed = new ParserCtor().parseFromString(html, 'text/html');
        parsed.querySelectorAll('script, iframe, object, embed').forEach((node) => node.remove());
        const dialogNode = parsed.querySelector('dialog.ui-native-dialog, dialog');
        if (!dialogNode) return false;

        const imported = typeof doc.importNode === 'function' ? doc.importNode(dialogNode, true) : dialogNode;
        hostEl.appendChild(imported);
        win?.Alpine?.initTree?.(imported);
        win?.AdasiCalendar?.initialize?.(imported);
        win?.AdasiModal?.getOrCreateInstance?.(imported)?.show?.(triggerEl);
        return true;
    } catch {
        win?.AdasiToast?.error?.(i18n?.states?.error_message || 'Could not load payment dialog.');
        return false;
    } finally {
        if (triggerEl && triggerEl.isConnected !== false) {
            triggerEl.disabled = false;
            triggerEl.removeAttribute?.('aria-busy');
        }
    }
}

/**
 * Auto-wire declarative `[data-adasi-bulk-transfer-btn]` and `[data-bulk-form-selector]` controls
 * inside a grid container (survives AdasiServerTabs DOM swaps cleanly).
 */
export function autoBindDeclarativeBulkActions({ container, controller, i18n, doc, win, fetchImpl }) {
    const cleanups = [];
    if (!container || typeof container.querySelectorAll !== 'function') return cleanups;

    container.querySelectorAll('[data-adasi-bulk-transfer-btn]').forEach((btn) => {
        const endpointUrl = String(btn.dataset?.transferUrl || '').trim();
        if (endpointUrl) {
            cleanups.push(bindDrpTransferExport({
                gridEl: container,
                controller,
                buttonEl: btn,
                endpointUrl,
                i18n,
                doc,
                win,
                fetchImpl,
            }));
        }
    });

    const bulkFormSelector = container.dataset?.bulkFormSelector;
    const bulkInputName = container.dataset?.bulkInputName;
    if (bulkFormSelector && bulkInputName && doc) {
        const formEl = doc.querySelector(bulkFormSelector);
        const submitBtnEl = container.querySelector('[data-adasi-bulk-submit]')
            || formEl?.querySelector('[data-adasi-bulk-submit]');
        if (formEl) {
            cleanups.push(bindBulkFormSubmission({
                gridEl: container,
                controller,
                formEl,
                inputName: bulkInputName,
                submitBtnEl,
                emptyMessage: i18n?.selection?.select_at_least_one || 'Select at least one row to continue.',
                doc,
                win,
            }));
        }
    }

    return () => {
        for (const fn of cleanups) {
            try { fn(); } catch { /* ignore */ }
        }
    };
}
