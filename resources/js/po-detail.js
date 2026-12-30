/**
 * Purchasing PO detail (purchasing/po/show, `[data-po-detail-config]`): progress history,
 * customs document status dialogs and the legacy arrival confirmation. Copy, URLs and the
 * customs projection come from the JSON config rendered by the view.
 */
import { bootBatchDocumentDialog } from './po-detail/batch-document-dialog.js';
import { bootLegacyDocumentDialog } from './po-detail/legacy-document-dialog.js';
import { bootProgressHistory } from './po-detail/progress-history.js';
import { bootShipmentDocumentDialog } from './po-detail/shipment-document-dialog.js';

const BOOTED = new WeakSet();

function bootArrivalConfirmation(copy) {
    document.getElementById('btnConfirmArrival')?.addEventListener('click', async () => {
        const result = await window.AdasiAlert.confirm({
            title: copy.arrival_title,
            text: copy.arrival_text,
            confirmTone: 'success',
            confirmText: copy.arrival_confirm,
            cancelText: copy.cancel,
        });
        if (result.isConfirmed) document.getElementById('arrivalForm')?.submit();
    });
}

export function bootPoDetail(root = document) {
    const configElement = root.querySelector('[data-po-detail-config]');
    if (!configElement || BOOTED.has(configElement)) return;
    BOOTED.add(configElement);

    const config = JSON.parse(configElement.textContent);
    bootProgressHistory(config.copy);
    bootLegacyDocumentDialog(config);
    bootShipmentDocumentDialog(config);
    bootBatchDocumentDialog(config);
    bootArrivalConfirmation(config.copy);
}
