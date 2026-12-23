{{-- D13: alasan blokir invoice. Tidak tampil sebagai card; teksnya muncul di tombol buat invoice
     (tooltip) dan elemen ini menjadi aria-describedby-nya. --}}
@if($supplierAuditInvoiceBlock ?? null)
    <div class="tw:sr-only" data-supplier-audit-invoice-block>
        <p id="supplierAuditInvoiceBlockMessage">{{ $supplierAuditInvoiceBlockReason }}</p>
    </div>
@endif
