<script>
(() => {
    const bootLocalInvoiceFilterBar = (root = document) => {
        if (typeof window.AdasiFilterBar?.bindLive !== 'function') return;
        const container = root?.querySelector?.('#invoiceFilterForm') || document.getElementById('invoiceFilterForm');
        if (!container) return;

        const fields = [
            { key: 'q', label: @json(__('local_invoice.actions.search')), selector: '#invoice-search', type: 'search' },
        ];

        const statusEl = container.querySelector('#invoice-status');
        if (statusEl && !statusEl.disabled) {
            fields.push({ key: 'status', label: @json(__('local_invoice.labels.status')), selector: '#invoice-status', type: 'select' });
        }

        if (container.querySelector('#from') || container.querySelector('#to')) {
            fields.push({
                key: 'submitted_range',
                label: @json(__('local_invoice.filters.submission_range')),
                type: 'date-range',
                picker: '#invoice-submitted-range',
                start: '#from',
                end: '#to',
            });
        }

        if (container.querySelector('#due_from') || container.querySelector('#due_to')) {
            fields.push({
                key: 'due_range',
                label: @json(__('local_invoice.filters.due_range')),
                type: 'date-range',
                picker: '#invoice-due-range',
                start: '#due_from',
                end: '#due_to',
            });
        }

        if (container.querySelector('#invoice-overpayment-status')) {
            fields.push({
                key: 'overpayment_status',
                label: @json(__('finance.refund.status')),
                selector: '#invoice-overpayment-status',
                type: 'select',
                defaultValue: 'all',
            });
        }

        if (container.querySelector('#invoice-supplier')) {
            fields.push({
                key: 'supplier',
                label: @json(__('local_invoice.filters.supplier_organization')),
                selector: '#invoice-supplier',
                type: 'select',
            });
        }

        if (container.querySelector('#overdue')) {
            fields.push({
                key: 'overdue',
                label: @json(__('local_invoice.labels.status')),
                selector: '#overdue',
                type: 'checkbox',
                activeText: @json(__('local_invoice.filters.overdue')),
            });
        }

        if (container.querySelector('#history')) {
            fields.push({
                key: 'history',
                label: @json(__('local_invoice.labels.status')),
                selector: '#history',
                type: 'checkbox',
                activeText: @json(__('local_invoice.filters.include_paid')),
            });
        }

        window.AdasiFilterBar.bindLive(container, { fields });
    };

    window.bootLocalInvoiceFilterBar = bootLocalInvoiceFilterBar;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => bootLocalInvoiceFilterBar(document), { once: true });
    } else {
        bootLocalInvoiceFilterBar(document);
    }
})();
</script>
