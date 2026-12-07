@include('local-invoices.filters', ['serverTabs' => true, 'gridMode' => true, 'paymentStatus' => $paymentStatus ?? 'ALL'])

@include('local-invoices.table', [
    'invoices' => $invoices,
    'portal' => 'finance',
    'payments' => true,
    'gridTitle' => __('finance.labels.master_invoice'),
    'gridDescription' => trans_choice('finance.closure.invoice_matches', $invoices->total()),
    'gridInitialExtraParams' => ($paymentStatus ?? 'ALL') !== 'ALL' ? ['payment_status' => $paymentStatus] : [],
])

