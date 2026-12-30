import { AdasiModal } from '../adasi-modal.js';
import { generateUuidV4 } from './send-queue.js';
import {
    canonicalPayloadString,
    createLucideIcon,
    el,
    extractErrorMessage,
    formatDecimalString,
    notifySessionExpired,
    parseRetryAfterSeconds,
    readCsrfToken,
} from './format.js';

const SUBMIT_PRIMARY_TW = Object.freeze([
    'tw:bg-button-primary',
    'tw:text-button-primary-foreground',
    'tw:not-disabled:not-aria-disabled:hover:bg-button-primary-hover',
]);
const SUBMIT_DANGER_TW = Object.freeze([
    'tw:bg-button-danger',
    'tw:text-button-danger-foreground',
    'tw:not-disabled:not-aria-disabled:hover:bg-button-danger-hover',
]);

function syncDialogSubmitVariant(submitBtn, variant) {
    if (!submitBtn?.classList) return;
    const isDanger = variant === 'danger';
    const hasTwClasses = SUBMIT_PRIMARY_TW.some((c) => submitBtn.classList.contains(c))
        || SUBMIT_DANGER_TW.some((c) => submitBtn.classList.contains(c))
        || submitBtn.classList.contains('tw:hover:bg-button-primary-hover')
        || submitBtn.classList.contains('tw:hover:bg-button-danger-hover');
    const hasBemClasses = submitBtn.classList.contains('ui-button--primary')
        || submitBtn.classList.contains('ui-button--danger');

    if (hasTwClasses) {
        submitBtn.classList.remove(
            ...SUBMIT_PRIMARY_TW,
            ...SUBMIT_DANGER_TW,
            'tw:hover:bg-button-primary-hover',
            'tw:hover:bg-button-danger-hover',
        );
        submitBtn.classList.add(...(isDanger ? SUBMIT_DANGER_TW : SUBMIT_PRIMARY_TW));
    }
    if (hasBemClasses || !hasTwClasses) {
        submitBtn.classList.remove('ui-button--primary', 'ui-button--danger');
        submitBtn.classList.add(isDanger ? 'ui-button--danger' : 'ui-button--primary');
    }
}

const DEFAULT_DIALOG_LABELS = Object.freeze({
    locale: 'en',
    cancel: 'Cancel',
    close: 'Close dialog',
    offerContext: 'Based on Offer v:version',
    retry: 'Retry',
    submitting: 'Submitting...',
    actionRejected: 'Could not complete the action. Try again.',
    summaryVersion: 'Version',
    summaryTotal: 'Total',
    summaryIdrTotal: 'Total (IDR)',
    summaryPaymentTerms: 'Payment Terms',
    summaryEstimatedDelivery: 'Estimated Delivery',
    summaryValidUntil: 'Valid Until',
    counterColMaterial: 'Material',
    counterColSupplierQty: 'Supplier Qty',
    counterColCounterQty: 'Counter Qty',
    counterColSupplierPrice: 'Supplier Price/kg',
    counterColCounterPrice: 'Counter Price/kg',
    counterColEstimatedAmount: 'Estimated Amount',
    counterQtyAria: 'Counter quantity for :material',
    counterPriceAria: 'Counter price for :material',
    estimatedTotal: 'Estimated total (the system calculates the final amount)',
    legacyQtyLocked: 'You cannot counter quantity for older items without unit weight.',
    notAvailable: 'Not available',
    notSet: 'Not set',
    viewChanges: 'View changes v:from to v:to',
    conflictMessage: 'This offer changed from v:from to v:to while the dialog was open. Review the new version before deciding.',
    networkUncertain: 'Could not confirm delivery. Checking latest status before trying again...',
    networkSafeToRetry: 'Could not confirm delivery. Your last offer did not change. You can safely try again.',
    networkAlreadyApplied: 'This offer already changed. Review the latest version before you continue.',
    rateLimited: 'Too many requests. Wait :seconds seconds, then try again.',
    reasonRequired: 'Enter a reason.',
    actions: {
        counter: 'Counter-offer',
        request_revision: 'Request Revision',
        accept: 'Accept Offer',
        reject: 'Reject Offer',
        approve: 'Approve',
        return: 'Return to Buyer',
        withdraw: 'Withdraw Approval',
        accept_counter: 'Accept Counter',
        hold_offer: 'Hold Offer',
        new_offer_form: 'Submit New Offer',
    },
    confirmAccept: 'Accept v:version, :total',
    confirmReject: 'Reject v:version',
    confirmCounter: 'Send Counter-offer',
    confirmRevision: 'Send Revision Request',
    confirmAcceptCounter: 'Accept Counter v:version',
    confirmHoldOffer: 'Keep Current Offer',
    confirmApprove: 'Approve v:version',
    confirmReturn: 'Return for Revision',
    confirmWithdraw: 'Withdraw Approval',
    titles: {
        counter: 'Send Counter-offer',
        revision: 'Request Quotation Revision',
        accept: 'Confirm Offer Acceptance',
        reject: 'Reject Quotation Offer',
        respond_accept_counter: 'Accept Buyer Counter-offer',
        respond_hold_offer: 'Hold Current Offer',
        approval_approve: 'Approve Negotiation Offer',
        approval_return: 'Return Approval Request',
        approval_withdraw: 'Withdraw Approval Request',
    },
});

function mergeLabels(custom) {
    return {
        ...DEFAULT_DIALOG_LABELS,
        ...(custom || {}),
        actions: { ...DEFAULT_DIALOG_LABELS.actions, ...(custom?.actions || {}) },
        titles: { ...DEFAULT_DIALOG_LABELS.titles, ...(custom?.titles || {}) },
    };
}

function interpolate(tpl, params = {}) {
    let out = String(tpl ?? '');
    for (const [k, v] of Object.entries(params)) {
        out = out.replaceAll(`:${k}`, String(v ?? ''));
    }
    return out;
}

/**
 * Manages stable UUID v4 Idempotency-Key across identical retries, regenerates on payload change or reopen,
 * and prevents concurrent double submission.
 */
export function createDialogRequestSession(uuidFactory = generateUuidV4) {
    let currentKey = null;
    let lastSignature = null;
    let inFlight = false;

    return {
        open() {
            currentKey = uuidFactory();
            lastSignature = null;
            inFlight = false;
            return currentKey;
        },
        keyForPayload(payload) {
            const sig = canonicalPayloadString(payload);
            if (!currentKey) {
                currentKey = uuidFactory();
            } else if (lastSignature !== null && lastSignature !== sig) {
                currentKey = uuidFactory();
            }
            lastSignature = sig;
            return currentKey;
        },
        getCurrentKey() {
            return currentKey;
        },
        beginSubmit() {
            if (inFlight) return false;
            inFlight = true;
            return true;
        },
        endSubmit() {
            inFlight = false;
        },
        isInFlight() {
            return inFlight;
        },
        reset() {
            currentKey = null;
            lastSignature = null;
            inFlight = false;
        },
    };
}

export function computeEstimatedLineAmount(line, qtyValue, priceValue) {
    if (!line?.is_available) return 0;
    const price = Number(priceValue);
    if (!Number.isFinite(price) || price <= 0) return 0;
    const wpu = line.weight_per_unit !== null && line.weight_per_unit !== undefined ? Number(line.weight_per_unit) : null;
    if (wpu !== null && Number.isFinite(wpu)) {
        const qty = Number(qtyValue);
        if (!Number.isFinite(qty) || qty <= 0) return 0;
        return qty * wpu * price;
    }
    const fallbackWeight = Number(line.total_weight_kg ?? 0);
    return Number.isFinite(fallbackWeight) && fallbackWeight > 0 ? fallbackWeight * price : Number(line.amount ?? 0);
}

function createFallbackDialog(doc, key, title, { autofocusCancel = true, closeLabel = 'Close dialog', cancelLabel = 'Cancel' } = {}) {
    const dialog = el(doc, 'dialog', 'ui-native-dialog ui-density-modal');
    dialog.setAttribute('data-neg-dialog', key);
    dialog.setAttribute('aria-labelledby', `neg-dialog-${key}-title`);

    const wrapper = el(doc, 'div', 'modal-dialog modal-dialog-centered modal-dialog-scrollable');
    const content = el(doc, 'div', 'modal-content');

    const header = el(doc, 'div', 'modal-header tw:flex tw:items-center tw:justify-between tw:gap-3');
    const h2 = el(doc, 'h2', 'modal-title tw:m-0 tw:text-ui-lg tw:font-semibold tw:text-on-surface', title);
    h2.setAttribute('id', `neg-dialog-${key}-title`);
    h2.setAttribute('data-neg-dialog-title', '');
    const closeX = el(doc, 'button', 'ui-icon-button neg-dialog__close ui-motion ui-focus-ring');
    closeX.setAttribute('type', 'button');
    closeX.setAttribute('data-ui-modal-close', '');
    closeX.setAttribute('aria-label', closeLabel);
    const closeIcon = createLucideIcon(doc, 'x', 16);
    if (closeIcon) {
        closeX.append(closeIcon);
    } else {
        closeX.textContent = '×';
    }
    header.append(h2, closeX);

    const body = el(doc, 'div', 'modal-body tw:flex tw:flex-col tw:gap-3');
    const feedback = el(doc, 'div', 'neg-dialog__feedback');
    feedback.setAttribute('data-neg-dialog-feedback', '');
    feedback.setAttribute('role', 'alert');
    feedback.hidden = true;

    const summary = el(doc, 'div', 'neg-dialog__summary');
    summary.setAttribute('data-neg-dialog-summary', '');

    const fields = el(doc, 'div', 'neg-dialog__fields');
    fields.setAttribute('data-neg-dialog-fields', '');

    const expectedInput = el(doc, 'input');
    expectedInput.setAttribute('type', 'hidden');
    expectedInput.setAttribute('name', 'expected_offer_version');
    expectedInput.setAttribute('data-neg-expected-version', '');

    body.append(expectedInput, feedback, summary, fields);

    const footer = el(doc, 'div', 'modal-footer tw:flex tw:flex-wrap tw:justify-end tw:gap-2');
    const cancelBtn = el(doc, 'button', 'ui-button ui-button--ghost tw:min-h-10 ui-focus-ring', cancelLabel);
    cancelBtn.setAttribute('type', 'button');
    cancelBtn.setAttribute('data-neg-cancel', '');
    cancelBtn.setAttribute('data-ui-modal-close', '');
    if (autofocusCancel) cancelBtn.setAttribute('autofocus', '');

    const conflictBtn = el(doc, 'button', 'ui-button ui-button--primary tw:min-h-10 ui-focus-ring', '');
    conflictBtn.setAttribute('type', 'button');
    conflictBtn.setAttribute('data-neg-conflict-compare', '');
    conflictBtn.hidden = true;

    const submitBtn = el(doc, 'button', 'ui-button ui-button--primary tw:min-h-10 ui-focus-ring', 'Confirm');
    submitBtn.setAttribute('type', 'button');
    submitBtn.setAttribute('data-neg-submit', '');

    footer.append(cancelBtn, conflictBtn, submitBtn);
    content.append(header, body, footer);
    wrapper.append(content);
    dialog.append(wrapper);

    return dialog;
}

/**
 * Mounts server-permission-driven action triggers and native AdasiModal dialogs for NEG-24.
 * Binding actions are never queued offline; 409 conflicts keep dialogs open and route to version compare.
 */
export function mountNegotiationDialogs(rootEl, {
    role = 'purchasing',
    store,
    endpoints = {},
    versions = [],
    labels = {},
    syncNow = null,
    onCompareVersions = null,
    onAuthExpired = null,
    fetchImpl = (...args) => globalThis.fetch(...args),
    windowObj = typeof window !== 'undefined' ? window : null,
    documentObj = typeof document !== 'undefined' ? document : null,
    supplierQuotationUrl = null,
    defaultResponseDays = 3,
} = {}) {
    if (!rootEl || !store || !documentObj) return null;
    const doc = documentObj;
    const l = mergeLabels(labels);
    const actionsMount = rootEl.querySelector('[data-negotiation-actions-mount]');
    const isSupplier = role === 'supplier';
    const isBuyer = !isSupplier;

    let destroyed = false;
    let cachedVersions = Array.isArray(versions) ? [...versions] : [];
    const sessions = new Map();
    const dialogs = new Map();
    const modalInstances = new Map();
    const cleanups = [];
    const activeDialogModes = new Map();

    const getDialog = (key, defaultTitle, opts = {}) => {
        if (dialogs.has(key)) return dialogs.get(key);
        let dialog = rootEl.querySelector(`[data-neg-dialog="${key}"]`) || doc.querySelector?.(`[data-neg-dialog="${key}"]`);
        if (!dialog) {
            dialog = createFallbackDialog(doc, key, defaultTitle, { ...opts, closeLabel: l.close, cancelLabel: l.cancel });
            rootEl.append(dialog);
        }
        dialogs.set(key, dialog);
        sessions.set(key, createDialogRequestSession());
        const modal = AdasiModal.getOrCreateInstance(dialog);
        modalInstances.set(key, modal);

        const cancelBtn = dialog.querySelector('[data-neg-cancel]');
        const onCancelClick = () => modal.hide('dismiss');
        cancelBtn?.addEventListener('click', onCancelClick);
        cleanups.push(() => cancelBtn?.removeEventListener('click', onCancelClick));

        const onHidden = () => {
            sessions.get(key)?.reset();
        };
        dialog.addEventListener('adasi:modal-hidden', onHidden);
        cleanups.push(() => dialog.removeEventListener('adasi:modal-hidden', onHidden));

        const dialogForm = dialog.querySelector('form');
        if (dialogForm) {
            const onFormSubmit = (event) => {
                event.preventDefault();
            };
            dialogForm.addEventListener('submit', onFormSubmit);
            cleanups.push(() => dialogForm.removeEventListener('submit', onFormSubmit));
        }

        return dialog;
    };

    const loadLatestVersions = async () => {
        if (!endpoints.versionsUrl) return cachedVersions;
        try {
            const res = await fetchImpl(endpoints.versionsUrl, {
                method: 'GET',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (res.ok) {
                const data = await res.json();
                if (Array.isArray(data?.versions) && data.versions.length > 0) {
                    cachedVersions = data.versions;
                }
            }
        } catch {
            // Retain cached SSR versions.
        }
        return cachedVersions;
    };

    const setDialogFeedback = (dialog, text = '', tone = 'error') => {
        const box = dialog.querySelector('[data-neg-dialog-feedback]');
        if (!box) return;
        box.textContent = text;
        box.dataset.tone = tone;
        box.hidden = !text;
    };

    const resetConflictUi = (dialog) => {
        const submitBtn = dialog.querySelector('[data-neg-submit]');
        const conflictBtn = dialog.querySelector('[data-neg-conflict-compare]');
        if (submitBtn) {
            submitBtn.hidden = false;
            submitBtn.disabled = false;
            submitBtn.removeAttribute('aria-busy');
        }
        if (conflictBtn) conflictBtn.hidden = true;
        setDialogFeedback(dialog, '');
    };

    const showConflictUi = (dialog, expectedVersion, latestNegotiation) => {
        const latestVersion = Number(latestNegotiation?.offer_version ?? expectedVersion);
        const submitBtn = dialog.querySelector('[data-neg-submit]');
        const conflictBtn = dialog.querySelector('[data-neg-conflict-compare]');
        if (submitBtn) submitBtn.hidden = true;

        setDialogFeedback(
            dialog,
            interpolate(l.conflictMessage, { from: expectedVersion, to: latestVersion }),
            'warning',
        );

        if (conflictBtn) {
            conflictBtn.textContent = interpolate(l.viewChanges, { from: expectedVersion, to: latestVersion });
            conflictBtn.hidden = false;
            conflictBtn.dataset.compareFrom = String(expectedVersion);
            conflictBtn.dataset.compareTo = String(latestVersion);
            conflictBtn.focus?.();
        }
    };

    const submitBindingAction = async ({ key, url, buildPayload }) => {
        const dialog = dialogs.get(key);
        const session = sessions.get(key);
        const modal = modalInstances.get(key);
        if (!dialog || !session || !url) return;
        if (!session.beginSubmit()) return;

        const submitBtn = dialog.querySelector('[data-neg-submit]');
        const expectedVersion = Number(dialog.querySelector('[data-neg-expected-version]')?.value || store.getOfferVersion() || 0);
        const payload = buildPayload(expectedVersion);
        if (!payload) {
            session.endSubmit();
            return;
        }

        const idempotencyKey = session.keyForPayload(payload);
        const previousLabel = submitBtn?.textContent || '';
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.setAttribute('aria-busy', 'true');
        }
        setDialogFeedback(dialog, '');

        try {
            if (windowObj?.navigator && windowObj.navigator.onLine === false) {
                throw new TypeError('Offline');
            }

            const csrf = readCsrfToken(doc);
            const headers = {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'Idempotency-Key': idempotencyKey,
            };
            if (csrf) headers['X-CSRF-TOKEN'] = csrf;

            const response = await fetchImpl(url, {
                method: 'POST',
                headers,
                body: JSON.stringify(payload),
            });

            if (response.status === 401 || response.status === 419) {
                notifySessionExpired(response, windowObj);
                onAuthExpired?.(response);
                setDialogFeedback(dialog, extractErrorMessage(await response.json().catch(() => null), 'Session expired. Reconnect to continue.'), 'warning');
                return;
            }

            const body = await response.json().catch(() => null);

            if (response.status === 409) {
                if (body?.negotiation) {
                    store.applyNegotiationState(body.negotiation);
                }
                showConflictUi(dialog, expectedVersion, body?.negotiation);
                return;
            }

            if (response.status === 429) {
                const waitSec = parseRetryAfterSeconds(response);
                setDialogFeedback(dialog, interpolate(l.rateLimited, { seconds: waitSec }), 'warning');
                return;
            }

            if (!response.ok) {
                setDialogFeedback(dialog, extractErrorMessage(body, l.actionRejected), 'error');
                return;
            }

            if (body?.negotiation) {
                store.applyNegotiationState(body.negotiation);
            }
            await syncNow?.({ includeState: true });
            modal?.hide('submitted');
        } catch {
            // Network drop: NEVER queue binding actions offline. Check authoritative state first.
            setDialogFeedback(dialog, l.networkUncertain, 'warning');
            const beforeVersion = store.getOfferVersion();
            const beforeStatus = store.getState().status;
            await syncNow?.({ includeState: true });
            const afterState = store.getState();

            if (afterState.offerVersion !== beforeVersion || afterState.status !== beforeStatus) {
                setDialogFeedback(dialog, l.networkAlreadyApplied, 'warning');
                if (submitBtn) submitBtn.hidden = true;
            } else {
                setDialogFeedback(dialog, l.networkSafeToRetry, 'warning');
                if (submitBtn) submitBtn.textContent = l.retry;
            }
        } finally {
            session.endSubmit();
            if (submitBtn && !submitBtn.hidden) {
                submitBtn.disabled = false;
                submitBtn.removeAttribute('aria-busy');
                if (submitBtn.textContent === l.submitting) {
                    submitBtn.textContent = previousLabel;
                }
            }
        }
    };

    const bindDialogActions = (key, getUrl, buildPayload) => {
        const dialog = dialogs.get(key);
        if (!dialog || dialog.dataset.negBound === 'true') return;
        dialog.dataset.negBound = 'true';

        const submitBtn = dialog.querySelector('[data-neg-submit]');
        const conflictBtn = dialog.querySelector('[data-neg-conflict-compare]');

        const onSubmit = () => void submitBindingAction({ key, url: getUrl(), buildPayload });
        const onConflict = () => {
            const fromV = Number(conflictBtn.dataset.compareFrom || 0);
            const toV = Number(conflictBtn.dataset.compareTo || 0);
            modalInstances.get(key)?.hide('conflict-compare');
            if (fromV > 0 && toV > 0) onCompareVersions?.(fromV, toV);
        };

        submitBtn?.addEventListener('click', onSubmit);
        conflictBtn?.addEventListener('click', onConflict);
        cleanups.push(() => {
            submitBtn?.removeEventListener('click', onSubmit);
            conflictBtn?.removeEventListener('click', onConflict);
        });
    };

    const populateAcceptSummary = (dialog, state) => {
        const summary = dialog.querySelector('[data-neg-dialog-summary]');
        const submitBtn = dialog.querySelector('[data-neg-submit]');
        const cur = state.current || {};
        const currency = cur.currency || '';
        const totalStr = cur.total_amount_display || formatDecimalString(cur.total_amount, { decimals: 2, locale: l.locale }) || l.notSet;
        const idrStr = cur.total_amount_idr_display || formatDecimalString(cur.total_amount_idr, { decimals: 2, locale: l.locale }) || l.notSet;
        const formattedTotal = currency ? `${currency} ${totalStr}` : totalStr;

        if (summary) {
            summary.replaceChildren();
            const list = el(doc, 'dl', 'neg-dialog__kv');
            for (const [k, v] of [
                [l.summaryVersion, `v${state.offerVersion}`],
                [l.summaryTotal, formattedTotal],
                [l.summaryIdrTotal, idrStr === l.notSet ? l.notSet : `IDR ${idrStr}`],
                [l.summaryPaymentTerms, cur.payment_terms || l.notSet],
                [l.summaryEstimatedDelivery, cur.estimated_delivery_display || cur.estimated_delivery || l.notSet],
                [l.summaryValidUntil, cur.validity_period_display || cur.validity_period || l.notSet],
            ]) {
                const pair = el(doc, 'div', 'neg-dialog__kv-item');
                pair.append(
                    el(doc, 'dt', 'neg-dialog__kv-label', k),
                    el(doc, 'dd', 'neg-dialog__kv-value ui-tabular-nums', v),
                );
                list.append(pair);
            }
            summary.append(list);
        }

        if (submitBtn) {
            submitBtn.textContent = interpolate(l.confirmAccept, { version: state.offerVersion, total: formattedTotal });
        }
    };

    const populateCounterFields = async (dialog, state) => {
        const linesMount = dialog.querySelector('[data-neg-counter-lines]') || dialog.querySelector('[data-neg-dialog-fields]');
        const estimateNode = dialog.querySelector('[data-neg-counter-estimate]');
        if (!linesMount) return;

        const allVersions = await loadLatestVersions();
        const supplierBase = [...allVersions]
            .sort((a, b) => Number(b.offer_version) - Number(a.offer_version))
            .find((v) => v.party === 'SUPPLIER') || allVersions[allVersions.length - 1];

        const lines = Array.isArray(supplierBase?.lines) ? supplierBase.lines : [];
        const currency = supplierBase?.currency || state.current?.currency || '';

        const recalcEstimate = () => {
            let total = 0;
            for (const row of linesMount.querySelectorAll('[data-counter-line-row]')) {
                const prItemId = Number(row.dataset.counterLineRow);
                const baseLine = lines.find((item) => Number(item.pr_item_id) === prItemId);
                if (!baseLine) continue;
                const qtyVal = row.querySelector('[data-counter-qty]')?.value ?? baseLine.qty;
                const priceVal = row.querySelector('[data-counter-price]')?.value ?? baseLine.price_per_kg;
                const est = computeEstimatedLineAmount(baseLine, qtyVal, priceVal);
                total += est;
                const estCell = row.querySelector('[data-counter-line-est]');
                if (estCell) {
                    estCell.textContent = `${currency} ${formatDecimalString(est.toFixed(2), { decimals: 2, locale: l.locale })}`;
                }
            }
            if (estimateNode) {
                estimateNode.textContent = `${l.estimatedTotal}: ${currency} ${formatDecimalString(total.toFixed(2), { decimals: 2, locale: l.locale })}`;
            }
        };

        linesMount.replaceChildren();
        if (lines.length === 0) return;

        const scroll = el(doc, 'div', 'neg-table-scroll');
        scroll.setAttribute('role', 'region');
        scroll.setAttribute('tabindex', '0');
        const table = el(doc, 'table', 'ui-table neg-compare-table');
        const thead = el(doc, 'thead');
        const htr = el(doc, 'tr');
        for (const [text, numeric] of [
            [l.counterColMaterial, false],
            [l.counterColSupplierQty, true],
            [l.counterColCounterQty, true],
            [l.counterColSupplierPrice, true],
            [l.counterColCounterPrice, true],
            [l.counterColEstimatedAmount, true],
        ]) {
            htr.append(el(doc, 'th', numeric ? 'tw:text-right' : '', text));
        }
        thead.append(htr);

        const tbody = el(doc, 'tbody');
        for (const line of lines) {
            const tr = el(doc, 'tr');
            tr.setAttribute('data-counter-line-row', String(line.pr_item_id));
            tr.append(el(doc, 'th', 'ui-col-data-name', line.material_name || `#${line.pr_item_id}`));

            if (!line.is_available) {
                const td = el(doc, 'td', 'tw:text-on-surface-variant', l.notAvailable);
                td.setAttribute('colspan', '5');
                tr.append(td);
                tbody.append(tr);
                continue;
            }

            tr.append(el(doc, 'td', 'tw:text-right ui-tabular-nums', String(line.qty ?? '-')));

            const qtyTd = el(doc, 'td');
            const qtyInput = el(doc, 'input', 'ui-input ui-input--sm ui-tabular-nums');
            qtyInput.setAttribute('type', 'number');
            qtyInput.setAttribute('min', '1');
            if (line.requested_qty) qtyInput.setAttribute('max', String(line.requested_qty));
            qtyInput.setAttribute('step', '1');
            qtyInput.setAttribute('data-counter-qty', '');
            qtyInput.setAttribute('aria-label', interpolate(l.counterQtyAria, { material: line.material_name || `#${line.pr_item_id}` }));
            qtyInput.value = line.qty !== null && line.qty !== undefined ? String(line.qty) : '';
            if (line.weight_per_unit === null || line.weight_per_unit === undefined) {
                qtyInput.disabled = true;
                qtyInput.setAttribute('title', l.legacyQtyLocked);
            }
            qtyInput.addEventListener('input', recalcEstimate);
            qtyTd.append(qtyInput);
            tr.append(qtyTd);

            tr.append(el(doc, 'td', 'tw:text-right ui-tabular-nums', formatDecimalString(line.price_per_kg, { decimals: 4, locale: l.locale }) || l.notSet));

            const priceTd = el(doc, 'td');
            const priceInput = el(doc, 'input', 'ui-input ui-input--sm ui-tabular-nums');
            priceInput.setAttribute('type', 'number');
            priceInput.setAttribute('min', '0.0001');
            priceInput.setAttribute('step', '0.0001');
            priceInput.setAttribute('data-counter-price', '');
            priceInput.setAttribute('aria-label', interpolate(l.counterPriceAria, { material: line.material_name || `#${line.pr_item_id}` }));
            priceInput.value = line.price_per_kg !== null && line.price_per_kg !== undefined ? String(line.price_per_kg) : '';
            priceInput.addEventListener('input', recalcEstimate);
            priceTd.append(priceInput);
            tr.append(priceTd);

            const estTd = el(doc, 'td', 'tw:text-right ui-tabular-nums');
            estTd.setAttribute('data-counter-line-est', '');
            tr.append(estTd);
            tbody.append(tr);
        }

        table.append(thead, tbody);
        scroll.append(table);
        linesMount.append(scroll);
        recalcEstimate();
    };

    const openActionDialog = (action, triggerEl = null) => {
        const state = store.getState();
        const version = state.offerVersion;

        if (action === 'accept' && isBuyer) {
            const dialog = getDialog('accept', l.titles.accept, { autofocusCancel: true });
            sessions.get('accept').open();
            resetConflictUi(dialog);
            const expectedEl = dialog.querySelector('[data-neg-expected-version]');
            if (expectedEl) expectedEl.value = String(version ?? '');
            populateAcceptSummary(dialog, state);
            bindDialogActions('accept', () => endpoints.decisionsUrl, (exp) => ({
                expected_offer_version: exp,
                decision: 'accept',
                note: dialog.querySelector('[data-neg-note]')?.value?.trim() || null,
            }));
            modalInstances.get('accept').show(triggerEl);
            dialog.querySelector('[data-neg-cancel]')?.focus?.();
            return;
        }

        if (action === 'reject' && isBuyer) {
            const dialog = getDialog('reject', l.titles.reject, { autofocusCancel: true });
            sessions.get('reject').open();
            resetConflictUi(dialog);
            const expectedEl = dialog.querySelector('[data-neg-expected-version]');
            if (expectedEl) expectedEl.value = String(version ?? '');
            const submitBtn = dialog.querySelector('[data-neg-submit]');
            if (submitBtn) {
                submitBtn.textContent = interpolate(l.confirmReject, { version });
                syncDialogSubmitVariant(submitBtn, 'danger');
            }
            bindDialogActions('reject', () => endpoints.decisionsUrl, (exp) => {
                const note = dialog.querySelector('[data-neg-note]')?.value?.trim() || '';
                if (!note) {
                    setDialogFeedback(dialog, l.reasonRequired, 'error');
                    return null;
                }
                return { expected_offer_version: exp, decision: 'reject', note };
            });
            modalInstances.get('reject').show(triggerEl);
            dialog.querySelector('[data-neg-cancel]')?.focus?.();
            return;
        }

        if (action === 'request_revision' && isBuyer) {
            const dialog = getDialog('revision', l.titles.revision, { autofocusCancel: false });
            sessions.get('revision').open();
            resetConflictUi(dialog);
            const expectedEl = dialog.querySelector('[data-neg-expected-version]');
            if (expectedEl) expectedEl.value = String(version ?? '');
            const versionStatus = dialog.querySelector('[data-neg-dialog-version]');
            if (versionStatus && version !== null && version !== undefined) {
                versionStatus.textContent = interpolate(l.offerContext, { version });
            }
            const submitBtn = dialog.querySelector('[data-neg-submit]');
            if (submitBtn) submitBtn.textContent = l.confirmRevision;
            bindDialogActions('revision', () => endpoints.revisionRequestsUrl, (exp) => {
                const note = dialog.querySelector('[data-neg-note]')?.value?.trim() || '';
                if (!note) {
                    setDialogFeedback(dialog, l.reasonRequired, 'error');
                    return null;
                }
                const due = dialog.querySelector('input[name="response_due_date"]')?.value?.trim() || null;
                return { expected_offer_version: exp, note, response_due_date: due || null };
            });
            modalInstances.get('revision').show(triggerEl);
            (dialog.querySelector('[data-neg-note]') || dialog.querySelector('[data-neg-cancel]'))?.focus?.();
            return;
        }

        if (action === 'counter' && isBuyer) {
            const dialog = getDialog('counter', l.titles.counter, { autofocusCancel: false });
            sessions.get('counter').open();
            resetConflictUi(dialog);
            const expectedEl = dialog.querySelector('[data-neg-expected-version]');
            if (expectedEl) expectedEl.value = String(version ?? '');
            const versionStatus = dialog.querySelector('[data-neg-dialog-version]');
            if (versionStatus && version !== null && version !== undefined) {
                versionStatus.textContent = interpolate(l.offerContext, { version });
            }
            const submitBtn = dialog.querySelector('[data-neg-submit]');
            if (submitBtn) submitBtn.textContent = l.confirmCounter;
            void populateCounterFields(dialog, state);
            bindDialogActions('counter', () => endpoints.counterOffersUrl, (exp) => {
                const lineInputs = [];
                for (const row of dialog.querySelectorAll('[data-counter-line-row]')) {
                    const qtyEl = row.querySelector('[data-counter-qty]');
                    const priceEl = row.querySelector('[data-counter-price]');
                    if (!priceEl) continue;
                    const entry = { pr_item_id: Number(row.dataset.counterLineRow) };
                    if (qtyEl && !qtyEl.disabled && qtyEl.value !== '') entry.qty = Number(qtyEl.value);
                    if (priceEl.value !== '') entry.price_per_kg = String(priceEl.value).trim();
                    lineInputs.push(entry);
                }
                const terms = {};
                const pt = dialog.querySelector('[name="terms[payment_terms]"]')?.value?.trim();
                const ed = dialog.querySelector('[name="terms[estimated_delivery]"]')?.value?.trim();
                const vp = dialog.querySelector('[name="terms[validity_period]"]')?.value?.trim();
                if (pt) terms.payment_terms = pt;
                if (ed) terms.estimated_delivery = ed;
                if (vp) terms.validity_period = vp;
                const due = dialog.querySelector('[name="response_due_date"]')?.value?.trim() || null;
                const note = dialog.querySelector('[data-neg-note]')?.value?.trim() || null;
                return {
                    expected_offer_version: exp,
                    response_due_date: due,
                    note,
                    ...(Object.keys(terms).length ? { terms } : {}),
                    ...(lineInputs.length ? { lines: lineInputs } : {}),
                };
            });
            modalInstances.get('counter').show(triggerEl);
            (dialog.querySelector('[data-counter-price]') || dialog.querySelector('[data-neg-cancel]'))?.focus?.();
            return;
        }

        if ((action === 'approve' || action === 'return' || action === 'withdraw') && isBuyer) {
            const dialog = getDialog('approval', l.titles[`approval_${action}`] || l.actions[action], { autofocusCancel: true });
            activeDialogModes.set('approval', action);
            sessions.get('approval').open();
            resetConflictUi(dialog);
            const expectedEl = dialog.querySelector('[data-neg-expected-version]');
            if (expectedEl) expectedEl.value = String(version ?? '');
            const titleEl = dialog.querySelector('[data-neg-dialog-title]');
            if (titleEl) titleEl.textContent = l.titles[`approval_${action}`] || l.actions[action];
            const reasonWrap = dialog.querySelector('[data-neg-approval-reason-wrap]');
            if (reasonWrap) reasonWrap.hidden = action === 'approve';
            const submitBtn = dialog.querySelector('[data-neg-submit]');
            if (submitBtn) {
                submitBtn.textContent = action === 'approve'
                    ? interpolate(l.confirmApprove, { version })
                    : action === 'return' ? l.confirmReturn : l.confirmWithdraw;
                syncDialogSubmitVariant(submitBtn, action === 'withdraw' ? 'danger' : 'primary');
            }
            bindDialogActions('approval', () => endpoints.approvalsUrl, (exp) => {
                const mode = activeDialogModes.get('approval') || 'approve';
                const reason = dialog.querySelector('[data-neg-note]')?.value?.trim() || '';
                if (mode !== 'approve' && !reason) {
                    setDialogFeedback(dialog, l.reasonRequired, 'error');
                    return null;
                }
                return { expected_offer_version: exp, decision: mode, reason: reason || null };
            });
            modalInstances.get('approval').show(triggerEl);
            dialog.querySelector('[data-neg-cancel]')?.focus?.();
            return;
        }

        if ((action === 'accept_counter' || action === 'hold_offer') && isSupplier) {
            const dialog = getDialog('respond', l.titles[`respond_${action}`] || l.actions[action], { autofocusCancel: true });
            activeDialogModes.set('respond', action);
            sessions.get('respond').open();
            resetConflictUi(dialog);
            const expectedEl = dialog.querySelector('[data-neg-expected-version]');
            if (expectedEl) expectedEl.value = String(version ?? '');
            const titleEl = dialog.querySelector('[data-neg-dialog-title]');
            if (titleEl) titleEl.textContent = l.titles[`respond_${action}`] || l.actions[action];
            const submitBtn = dialog.querySelector('[data-neg-submit]');
            if (submitBtn) {
                submitBtn.textContent = action === 'accept_counter'
                    ? interpolate(l.confirmAcceptCounter, { version })
                    : l.confirmHoldOffer;
            }
            bindDialogActions('respond', () => endpoints.counterResponsesUrl, (exp) => ({
                expected_offer_version: exp,
                response: activeDialogModes.get('respond') || 'accept_counter',
                note: dialog.querySelector('[data-neg-note]')?.value?.trim() || null,
            }));
            modalInstances.get('respond').show(triggerEl);
            dialog.querySelector('[data-neg-cancel]')?.focus?.();
        }
    };

    const renderActionButtons = (snapshot) => {
        if (!actionsMount || destroyed) return;
        actionsMount.replaceChildren();
        const perms = snapshot?.permissions || {};
        const defs = [];

        if (isBuyer) {
            if (perms.counter && endpoints.counterOffersUrl) {
                defs.push({ action: 'counter', variant: 'outline-primary', label: l.actions.counter });
            }
            if (perms.request_revision && endpoints.revisionRequestsUrl) {
                defs.push({ action: 'request_revision', variant: 'outline', label: l.actions.request_revision });
            }
            if (perms.return && endpoints.approvalsUrl) {
                defs.push({ action: 'return', variant: 'outline', label: l.actions.return });
            }
            if (perms.withdraw && endpoints.approvalsUrl) {
                defs.push({ action: 'withdraw', variant: 'danger-outline', label: l.actions.withdraw });
            }
            if (perms.reject && endpoints.decisionsUrl) {
                defs.push({ action: 'reject', variant: 'danger-outline', label: l.actions.reject });
            }
            if (perms.approve && endpoints.approvalsUrl) {
                defs.push({ action: 'approve', variant: 'primary', label: l.actions.approve });
            } else if (perms.accept && endpoints.decisionsUrl) {
                defs.push({ action: 'accept', variant: 'primary', label: l.actions.accept });
            }
        } else {
            if (perms.hold_offer && endpoints.counterResponsesUrl) {
                defs.push({ action: 'hold_offer', variant: 'outline', label: l.actions.hold_offer });
            }
            if (perms.respond && supplierQuotationUrl) {
                const link = el(doc, 'a', 'ui-button ui-button--outline ui-button--sm ui-focus-ring', l.actions.new_offer_form);
                link.setAttribute('href', supplierQuotationUrl);
                link.setAttribute('data-neg-action', 'new_offer_form');
                actionsMount.append(link);
            }
            if (perms.accept_counter && endpoints.counterResponsesUrl) {
                defs.push({ action: 'accept_counter', variant: 'primary', label: l.actions.accept_counter });
            }
        }

        for (const def of defs) {
            const btn = el(doc, 'button', `ui-button ui-button--${def.variant} ui-button--sm ui-focus-ring`, def.label);
            btn.setAttribute('type', 'button');
            btn.setAttribute('data-neg-action', def.action);
            btn.addEventListener('click', () => openActionDialog(def.action, btn));
            actionsMount.append(btn);
        }
    };

    const unsub = store.subscribe(renderActionButtons);
    renderActionButtons(store.getState());

    return Object.freeze({
        openAction: openActionDialog,
        refreshActions: () => renderActionButtons(store.getState()),
        setVersions: (nextVersions) => { cachedVersions = Array.isArray(nextVersions) ? [...nextVersions] : []; },
        destroy() {
            destroyed = true;
            unsub();
            for (const fn of cleanups) {
                try { fn(); } catch {}
            }
            for (const modal of modalInstances.values()) {
                try { modal.dispose(); } catch {}
            }
            modalInstances.clear();
            dialogs.clear();
            sessions.clear();
        },
    });
}

