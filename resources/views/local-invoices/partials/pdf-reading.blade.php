{{-- FIN-01: marker, messages and announcer for resources/js/invoice-pdf-suggestions.js. --}}
@php
    $pdfReadingMessages = __('local_invoice.pdf_reading') + [
        'fields' => [
            'invoiceNumber' => __('local_invoice.receipt.invoice_number'),
            'invoiceDate' => __('local_invoice.labels.invoice_date'),
            'dpp' => __('local_invoice.form.dpp_idr'),
            'vat' => __('finance.labels.ppn_estimate'),
            'taxInvoiceNumber' => __('local_invoice.form.tax_number'),
        ],
    ];
@endphp
<div data-invoice-pdf-reading>
    <script type="application/json" data-invoice-pdf-messages>{!! json_encode($pdfReadingMessages, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
    <p class="tw:sr-only" aria-live="polite" data-invoice-pdf-announcer></p>
</div>
