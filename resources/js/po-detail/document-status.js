/** Rules, requests and markup shared by the customs document dialogs of the PO detail page. */

export function parseStatuses(button) {
    try {
        const parsed = JSON.parse(button.getAttribute('data-doc-statuses') || '{}');
        return parsed !== null && typeof parsed === 'object' ? parsed : {};
    } catch {
        return {};
    }
}

export function option(value, label, { disabled = false, selected = false } = {}) {
    const element = document.createElement('option');
    element.value = value;
    element.textContent = label;
    element.disabled = disabled;
    element.selected = selected;
    return element;
}

export function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

/** @returns {Promise<{ok: boolean, payload: object}>} payload is empty when the answer is not JSON or never arrived */
export async function putJson(url, body) {
    try {
        const response = await fetch(url, {
            method: 'PUT',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
                Accept: 'application/json',
            },
            body: JSON.stringify(body),
        });
        const payload = (await response.json().catch(() => null)) ?? {};
        return { ok: response.ok && Boolean(payload.success), payload };
    } catch {
        return { ok: false, payload: {} };
    }
}

export function progressRows(progress, docType) {
    const rows = progress.documents?.[docType]?.rows;
    return Array.isArray(rows) ? rows.map((row) => ({ ...row })) : [];
}

const isSelected = (row, selected) => row.eligible && selected.has(row.shipment);

/** Moving a document sideways or back needs a reason; the server applies the same rule. */
export function needsReason(rows, selected, target, ranks) {
    return Boolean(target) && rows.some((row) => isSelected(row, selected)
        && row.status !== target
        && (ranks[target] ?? 0) <= (ranks[row.status] ?? 0));
}

/** The status and file the user saw go along, so the server can refuse a stale choice. */
export function rowsPayload(rows, selected) {
    return rows.filter((row) => isSelected(row, selected)).map((row) => ({
        shipment: row.shipment,
        expected_status: row.status,
        expected_attachment: row.attachment_hash || null,
    }));
}

export function selectEligible(rows, selected) {
    rows.filter((row) => row.eligible).forEach((row) => selected.add(row.shipment));
}

export function dropIneligible(rows, selected) {
    const eligible = new Set(rows.filter((row) => row.eligible).map((row) => row.shipment));
    [...selected].filter((shipment) => !eligible.has(shipment)).forEach((shipment) => selected.delete(shipment));
}

export function toggleReasonHint(hint, required) {
    hint?.classList.toggle('tw:hidden', !required);
    hint?.classList.toggle('tw:text-warning', required);
    hint?.classList.toggle('tw:font-semibold', required);
}

export function clearFeedback(feedback) {
    feedback?.classList.add('tw:hidden');
    feedback?.replaceChildren();
}

export function showFeedback(feedback, message) {
    if (!feedback) return;
    feedback.className = 'tw:rounded-ui-sm tw:border tw:border-error tw:bg-error-container tw:p-3 tw:text-ui-xs tw:text-on-error-container';
    feedback.textContent = message;
}

export function toastSuccess(copy, message) {
    window.AdasiToast.show({ type: 'success', title: copy.success, message, autoClose: 1500 });
}

export function documentTone(status) {
    if (status === 'verified' || status === 'done') return 'success';
    return ['received', 'issued', 'processing'].includes(status) ? 'info' : 'neutral';
}

const SHIPMENT_TONES = { arrived: 'success', submitted: 'info', cancelled: 'error' };
const OUTCOME_TONES = { updated: 'success', skipped: 'neutral' };

function el(tagName, className, text) {
    const element = document.createElement(tagName);
    element.className = className;
    if (text !== undefined) element.textContent = text;
    return element;
}

function link(href, className, text) {
    const element = el('a', className, text);
    element.href = href;
    return element;
}

const chip = (tone, text) => el('span', `ui-status-chip ui-status-chip--${tone}`, text);

function fileLine(row, copy) {
    const line = el('div', 'tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:mt-1 tw:text-ui-xs');
    if (!row.has_file || !row.attachment_url) {
        line.append(el('span', 'tw:text-on-surface-variant', copy.no_file));
        return line;
    }

    const view = link(row.attachment_url, 'tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline', copy.view_file);
    view.setAttribute('data-pdf-preview', 'true');
    line.append(el('span', 'tw:text-on-surface-variant tw:truncate', row.attachment_name || ''), view);
    if (row.is_legacy_evidence) line.append(chip('warning', copy.legacy_file));
    return line;
}

/** One shipment line of a dialog: checkbox, shipment, file, warnings and the last server outcome. */
export function documentRowCard({ row, checkboxId, selected, outcome, statusLabel, config, onToggle }) {
    const { copy } = config;
    const shipmentLabel = config.shipmentStatusLabels[row.shipment_status] || row.shipment_status;

    const checkbox = el('input', 'ui-check tw:mt-1');
    checkbox.type = 'checkbox';
    checkbox.id = checkboxId;
    checkbox.style.minWidth = '1.25rem';
    checkbox.style.minHeight = '1.25rem';
    checkbox.value = row.shipment;
    checkbox.disabled = !row.eligible;
    checkbox.checked = isSelected(row, selected);
    checkbox.setAttribute('aria-label', copy.checkbox_label
        .replace(':shipment_status', shipmentLabel)
        .replace(':doc_status', statusLabel)
        .replace(':shipment', row.shipment_number));
    checkbox.addEventListener('change', () => {
        if (checkbox.checked) selected.add(row.shipment);
        else selected.delete(row.shipment);
        onToggle();
    });

    const label = el('label', 'tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:cursor-pointer tw:mb-0', row.shipment_number);
    label.htmlFor = checkboxId;
    const title = el('div', 'tw:flex tw:flex-wrap tw:items-center tw:gap-2');
    title.append(
        label,
        chip(SHIPMENT_TONES[row.shipment_status] ?? 'neutral', shipmentLabel),
        link(row.shipment_url, 'tw:text-ui-xs tw:text-primary tw:no-underline tw:hover:underline', `(${shipmentLabel})`),
    );

    const info = el('div', 'tw:min-w-0');
    info.append(title, fileLine(row, copy));
    if (!row.eligible) {
        info.append(el('p', 'tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant', copy.ineligible));
    }
    if (row.is_multi_po && Array.isArray(row.shared_po_numbers) && row.shared_po_numbers.length > 0) {
        info.append(el('p', 'tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-warning tw:font-semibold', copy.multi_po.replace(':pos', row.shared_po_numbers.join(', '))));
    }

    const left = el('div', 'tw:flex tw:items-start tw:gap-2.5 tw:min-w-0');
    left.append(checkbox, info);
    const right = el('div', 'tw:flex tw:flex-col tw:items-end tw:gap-1 tw:shrink-0');
    right.append(chip(documentTone(row.status), statusLabel));
    if (outcome) {
        right.append(chip(OUTCOME_TONES[outcome.result] ?? 'error', copy[`result_${outcome.result}`] || outcome.result));
    }

    const top = el('div', 'tw:flex tw:items-start tw:justify-between tw:gap-3');
    top.append(left, right);
    const card = el('div', 'tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-3 tw:space-y-2');
    card.append(top);
    if (outcome?.message) {
        card.append(el('p', 'tw:m-0 tw:pt-1 tw:border-t tw:border-outline-variant tw:text-ui-xs tw:text-error', outcome.message));
    }
    return card;
}
