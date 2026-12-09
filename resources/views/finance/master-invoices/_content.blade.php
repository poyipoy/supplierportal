{{-- Filter bar kept: `overdue`/`history` have no QBE column or chip yet (Wave E allowlist candidate). --}}
@include('local-invoices.filters', ['serverTabs' => true, 'gridMode' => true, 'paymentStatus' => $paymentStatus ?? 'ALL'])

@include('local-invoices.table', [
    'invoices' => $invoices,
    'portal' => 'finance',
    'payments' => true,
    'gridTitle' => __('finance.labels.master_invoice'),
    'gridInitialExtraParams' => ($paymentStatus ?? 'ALL') !== 'ALL' ? ['payment_status' => $paymentStatus] : [],
    'gridCommandBar' => true,
    'gridExportKey' => 'finance.local-invoices',
    'gridReferences' => [
        ['icon' => 'layout-dashboard', 'href' => route('finance.dashboard'), 'label' => __('common.labels_review.dashboard')],
    ],
    'gridHelp' => __('finance.copy_review.master_help'),
])

{{-- Inside the swapped region so it re-binds with the grid; outside the grid section so grid shortcuts never fire from inside the dialog. --}}
<x-export.advanced-modal
    export-key="finance.local-invoices"
    :action="route('finance.master-invoices.export')"
    triggers="external"
    :suppliers="$suppliers ?? []"
    :filter-selectors="['q' => '#invoice-search', 'status' => '#invoice-status', 'payment_status' => '#invoice-payment-status', 'supplier' => '#invoice-supplier', 'overpayment_status' => '#invoice-overpayment-status', 'overdue' => '#overdue', 'from' => '#from', 'to' => '#to', 'due_from' => '#due_from', 'due_to' => '#due_to']"
/>
