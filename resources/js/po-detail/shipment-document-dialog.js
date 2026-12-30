import {
    clearFeedback, documentRowCard, dropIneligible, needsReason, option, parseStatuses, progressRows,
    putJson, rowsPayload, showFeedback, toastSuccess, toggleReasonHint,
} from './document-status.js';

/** Changes one document type for the shipments the user picks. */
export function bootShipmentDocumentDialog(config) {
    const { copy, progress, ranks } = config;
    const byId = (id) => document.getElementById(id);
    const state = { docType: null, updateUrl: '', statuses: {}, rows: [], selected: new Set(), outcomes: {} };

    const target = () => byId('shipmentDocTargetStatus')?.value || '';
    const reason = () => (byId('shipmentDocReason')?.value || '').trim();

    function sync() {
        const required = needsReason(state.rows, state.selected, target(), ranks);
        const summary = byId('shipmentDocSelectionSummary');
        if (summary) summary.textContent = copy.selection_summary.replace(':count', String(state.selected.size));

        toggleReasonHint(byId('shipmentDocReasonHint'), required);
        byId('shipmentDocReason')?.toggleAttribute('required', required);

        const submit = byId('btnSubmitShipmentDocStatus');
        if (submit) submit.disabled = state.selected.size === 0 || !target() || (required && reason() === '');
    }

    function render() {
        byId('shipmentDocRowsContainer')?.replaceChildren(...state.rows.map((row, index) => documentRowCard({
            row,
            checkboxId: `shipment-doc-row-${index}`,
            selected: state.selected,
            outcome: state.outcomes[row.shipment],
            statusLabel: state.statuses[row.status] || config.documentStatusLabels[row.status] || row.status,
            config,
            onToggle: sync,
        })));
    }

    function open(button) {
        const docLabel = button.dataset.docLabel || '';
        state.docType = button.dataset.docType;
        state.updateUrl = button.dataset.updateUrl || '';
        state.statuses = parseStatuses(button);
        state.rows = progressRows(progress, state.docType);
        state.selected = new Set();
        state.outcomes = {};

        const title = byId('update-shipment-docs-title');
        if (title) title.textContent = copy.dialog_title.replace(':document', docLabel);
        const description = byId('update-shipment-docs-description');
        if (description) description.textContent = copy.dialog_subtitle.replace(':document', docLabel);
        clearFeedback(byId('shipmentDocDialogFeedback'));
        byId('shipmentDocTargetStatus')?.replaceChildren(
            option('', copy.select_target, { disabled: true, selected: true }),
            ...Object.entries(state.statuses).map(([value, label]) => option(value, label)),
        );
        if (byId('shipmentDocReason')) byId('shipmentDocReason').value = '';

        render();
        sync();
        window.dispatchEvent(new CustomEvent('open-ui-dialog', { detail: 'update-shipment-docs' }));
    }

    function showRefusal(payload) {
        state.outcomes = Object.fromEntries((Array.isArray(payload.rows) ? payload.rows : [])
            .filter((row) => row?.shipment)
            .map((row) => [row.shipment, row]));

        if (Array.isArray(payload.rows_state)) {
            const current = progress.documents?.[state.docType];
            if (current) current.rows = payload.rows_state;
            state.rows = payload.rows_state.map((row) => ({ ...row }));
            dropIneligible(state.rows, state.selected);
        }

        showFeedback(byId('shipmentDocDialogFeedback'), payload.message || copy.update_failed);
        render();
    }

    async function submit(button) {
        const rows = rowsPayload(state.rows, state.selected);
        if (!target() || rows.length === 0) return;

        const spinner = byId('shipmentDocSpinner');
        spinner?.classList.remove('tw:hidden');
        button.disabled = true;

        const { ok, payload } = await putJson(state.updateUrl, { target_status: target(), reason: reason() || null, rows });
        if (ok) {
            toastSuccess(copy, payload.message);
            window.location.reload();
        } else {
            showRefusal(payload);
        }

        spinner?.classList.add('tw:hidden');
        sync();
    }

    document.addEventListener('click', (event) => {
        const button = event.target instanceof Element ? event.target.closest('.btn-open-shipment-doc-dialog') : null;
        if (button) open(button);
    });
    byId('shipmentDocTargetStatus')?.addEventListener('change', sync);
    byId('shipmentDocReason')?.addEventListener('input', sync);
    byId('btnSubmitShipmentDocStatus')?.addEventListener('click', (event) => submit(event.currentTarget));
}
