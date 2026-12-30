import { csrfToken, documentTone, option, parseStatuses, toastSuccess } from './document-status.js';

const COMPLETED_STATUSES = ['received', 'verified', 'done'];

/** Manual status of a PO without shipments: updates one `po_documents` row and the badges on the page. */
export function bootLegacyDocumentDialog(config) {
    const { copy } = config;
    const byId = (id) => document.getElementById(id);

    function open(button) {
        const { docId = '', docLabel = '', docStatus = '', docStatusLabel = '' } = button.dataset;
        const statuses = parseStatuses(button);

        if (byId('modalDocId')) byId('modalDocId').value = docId;
        if (byId('modalDocTitle')) byId('modalDocTitle').textContent = copy.update_document.replace(':document', docLabel);

        const options = Object.entries(statuses).map(([value, label]) => option(value, label, { selected: value === docStatus }));
        // A historical status outside the current list is shown, and no other one is preselected.
        if (!Object.hasOwn(statuses, docStatus)) options.unshift(option('', docStatusLabel, { disabled: true, selected: true }));
        byId('modalDocStatus')?.replaceChildren(...options);

        const modal = byId('updateDocModal');
        if (modal) window.AdasiModal?.getOrCreateInstance?.(modal)?.show(button);
    }

    function refreshPage(docId, doc) {
        const statusLabel = config.documentStatusLabels[doc.status] || doc.status;
        const badge = byId(`doc-badge-${docId}`);
        if (badge) {
            badge.textContent = statusLabel;
            badge.className = `ui-status-chip doc-status-badge ui-status-chip--${documentTone(doc.status)}`;
            badge.setAttribute('data-status', doc.status);
        }
        const date = byId(`doc-date-${docId}`);
        if (date) date.textContent = doc.updated_at;
        document.querySelectorAll(`.btn-update-doc[data-doc-id="${CSS.escape(docId)}"]`).forEach((button) => {
            button.dataset.docStatus = doc.status;
            button.dataset.docStatusLabel = statusLabel;
        });

        const progressBadge = byId('docProgressBadge');
        if (progressBadge) {
            const completed = [...document.querySelectorAll('.doc-status-badge')]
                .filter((element) => COMPLETED_STATUSES.includes(element.getAttribute('data-status'))).length;
            const complete = completed >= config.totalDocuments;
            progressBadge.textContent = copy.document_progress
                .replace('__COMPLETED__', String(completed))
                .replace('__TOTAL__', String(config.totalDocuments));
            progressBadge.className = `ui-status-chip ui-status-chip--${complete ? 'success' : 'warning'}`;
            progressBadge.setAttribute('data-ui-tooltip', complete ? copy.documents_complete : copy.documents_incomplete);
        }
        window.initAdasiTooltips?.(document);
    }

    async function save(button) {
        const docId = byId('modalDocId')?.value || '';
        const spinner = byId('docSpinner');
        spinner?.classList.remove('tw:hidden');
        button.disabled = true;

        try {
            const response = await fetch(config.legacyDocumentUrl.replace('__DOCUMENT_ID__', encodeURIComponent(docId)), {
                method: 'PUT',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                    'X-CSRF-TOKEN': csrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json',
                },
                body: new URLSearchParams({ status: byId('modalDocStatus')?.value || '' }),
            });
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error('Update failed');

            refreshPage(docId, result.doc);
            const modal = byId('updateDocModal');
            if (modal) window.AdasiModal?.getInstance?.(modal)?.hide();
            toastSuccess(copy, result.message);
        } catch {
            window.AdasiToast.show({ type: 'error', title: copy.legacy_failed_title, message: copy.legacy_failed, autoClose: 4000 });
        } finally {
            spinner?.classList.add('tw:hidden');
            button.disabled = false;
        }
    }

    document.addEventListener('click', (event) => {
        const button = event.target instanceof Element ? event.target.closest('.btn-update-doc') : null;
        if (button) open(button);
    });
    byId('btnSaveDocStatus')?.addEventListener('click', (event) => save(event.currentTarget));
}
