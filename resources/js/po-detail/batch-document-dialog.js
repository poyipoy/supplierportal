import {
    clearFeedback, documentRowCard, dropIneligible, needsReason, progressRows, putJson, rowsPayload,
    selectEligible, showFeedback, toastSuccess, toggleReasonHint,
} from './document-status.js';

const DOC_TYPES = ['invoice', 'packing_list', 'bl', 'form_e'];
const emptyTab = () => ({ rows: [], selected: new Set(), target: '', reason: '', outcomes: {} });

/** Changes all four customs documents in one all-or-nothing request, one tab per document. */
export function bootBatchDocumentDialog(config) {
    const { copy, progress, ranks } = config;
    const byId = (id) => document.getElementById(id);
    const tabs = Object.fromEntries(DOC_TYPES.map((docType) => [docType, emptyTab()]));

    const tabNeedsReason = (tab) => needsReason(tab.rows, tab.selected, tab.target, ranks);
    const summaryText = (count) => copy.selection_summary.replace(':count', String(count));

    function sync() {
        for (const [docType, tab] of Object.entries(tabs)) {
            const summary = byId(`batchPoDocSelectionSummary_${docType}`);
            if (summary) summary.textContent = summaryText(tab.selected.size);
            const badge = byId(`batchPoTabBadge_${docType}`);
            if (badge) badge.textContent = String(tab.selected.size);
            toggleReasonHint(byId(`batchPoTabReasonHint_${docType}`), tabNeedsReason(tab));
        }

        const used = Object.values(tabs).filter((tab) => tab.selected.size > 0);
        const counter = byId('batchPoGlobalCounterSummary');
        if (counter) counter.textContent = summaryText(used.reduce((total, tab) => total + tab.selected.size, 0));

        const ready = used.every((tab) => tab.target && (tab.reason.trim() !== '' || !tabNeedsReason(tab)));
        const submit = byId('btnSubmitBatchPoDocStatus');
        if (submit) submit.disabled = used.length === 0 || !ready;
    }

    function emptyMessage() {
        const message = document.createElement('div');
        message.className = 'tw:text-center tw:py-6 tw:text-on-surface-variant tw:text-ui-xs';
        message.textContent = copy.not_available;
        return message;
    }

    function render(docType) {
        const tab = tabs[docType];
        const cards = tab.rows.map((row, index) => documentRowCard({
            row,
            checkboxId: `batch-po-row-${docType}-${index}`,
            selected: tab.selected,
            outcome: tab.outcomes[row.shipment],
            statusLabel: config.documentStatusLabels[row.status] || row.status,
            config,
            onToggle: sync,
        }));
        byId(`batchPoDocRowsContainer_${docType}`)?.replaceChildren(...(cards.length ? cards : [emptyMessage()]));
    }

    function setTabInputs(docType) {
        const target = byId(`batchPoTabTarget_${docType}`);
        if (target) target.value = tabs[docType].target;
        const reason = byId(`batchPoTabReason_${docType}`);
        if (reason) reason.value = tabs[docType].reason;
    }

    function open() {
        clearFeedback(byId('batchPoDocDialogFeedback'));
        for (const id of ['batchPoGlobalTargetStatus', 'batchPoGlobalReason']) {
            if (byId(id)) byId(id).value = '';
        }
        for (const docType of DOC_TYPES) {
            Object.assign(tabs[docType], emptyTab(), { rows: progressRows(progress, docType) });
            setTabInputs(docType);
            render(docType);
        }
        sync();

        const firstTab = document.querySelector('#batchPoDocNavTabs button:first-child');
        if (firstTab) window.AdasiTabs?.show?.(firstTab);
        window.dispatchEvent(new CustomEvent('open-ui-dialog', { detail: 'batch-update-po-docs' }));
    }

    /** Tabs without a selection of their own take every eligible shipment. */
    function applyToAllTabs() {
        const target = byId('batchPoGlobalTargetStatus')?.value || '';
        if (!target) return;

        const reason = (byId('batchPoGlobalReason')?.value || '').trim();
        for (const [docType, tab] of Object.entries(tabs)) {
            Object.assign(tab, { target, reason });
            setTabInputs(docType);
            if (tab.selected.size === 0) {
                selectEligible(tab.rows, tab.selected);
                render(docType);
            }
        }
        sync();
    }

    function showRefusal(payload) {
        for (const tab of Object.values(tabs)) tab.outcomes = {};
        for (const row of Array.isArray(payload.rows) ? payload.rows : []) {
            if (row?.shipment && tabs[row.doc_type]) tabs[row.doc_type].outcomes[row.shipment] = row;
        }

        if (payload.projection?.documents) {
            Object.assign(progress.documents, payload.projection.documents);
            for (const [docType, tab] of Object.entries(tabs)) {
                tab.rows = progressRows(progress, docType);
                dropIneligible(tab.rows, tab.selected);
            }
        }

        showFeedback(byId('batchPoDocDialogFeedback'), payload.message || copy.update_failed);
        DOC_TYPES.forEach(render);
    }

    async function submit(button) {
        const documents = {};
        for (const [docType, tab] of Object.entries(tabs)) {
            const rows = rowsPayload(tab.rows, tab.selected);
            if (tab.target && rows.length > 0) {
                documents[docType] = { target_status: tab.target, reason: tab.reason.trim() || null, rows };
            }
        }
        if (Object.keys(documents).length === 0) return;

        const spinner = byId('batchPoDocSpinner');
        spinner?.classList.remove('tw:hidden');
        button.disabled = true;

        const { ok, payload } = await putJson(config.batchUpdateUrl, { documents });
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
        const button = event.target instanceof Element ? event.target.closest('.btn-select-all-tab, .btn-clear-tab') : null;
        const tab = tabs[button?.dataset.docType];
        if (!tab) return;

        if (button.matches('.btn-select-all-tab')) selectEligible(tab.rows, tab.selected);
        else tab.selected.clear();
        render(button.dataset.docType);
        sync();
    });

    const bindTabInput = (type, selector, key) => document.addEventListener(type, (event) => {
        const input = event.target instanceof Element ? event.target.closest(selector) : null;
        const tab = tabs[input?.dataset.docType];
        if (!tab) return;
        tab[key] = input.value;
        sync();
    });
    bindTabInput('change', '.batch-po-tab-target', 'target');
    bindTabInput('input', '.batch-po-tab-reason', 'reason');

    byId('btnOpenBatchPoDocDialog')?.addEventListener('click', open);
    byId('btnApplyGlobalToAllTabs')?.addEventListener('click', applyToAllTabs);
    byId('btnSubmitBatchPoDocStatus')?.addEventListener('click', (event) => submit(event.currentTarget));
}
