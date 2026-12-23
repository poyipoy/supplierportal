<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Support\PurchaseOrderPdf;
use App\Support\Security\InlinePreviewResponse;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

class PdfController extends Controller
{
    /**
     * Generate PDF document Purchase Order.
     */
    public function purchaseOrder(Request $request, $id)
    {
        $query = PurchaseOrder::with([
            'supplier.supplier',
            'quotations.items.prItem',
            'awards',
            'quotations.purchaseRequisition',
        ]);

        if (auth()->user()->role === 'supplier') {
            $query->where('supplier_id', auth()->id());
        }

        $po = $query->findOrFail($id);

        $document = PurchaseOrderPdf::data($po);

        $pdf = Pdf::loadView('pdf.po-pdf', compact('po', 'document'))
            ->setPaper('a4', 'portrait');

        $filename = 'PO_'.str_replace('/', '-', $po->po_number).'.pdf';

        if ($request->boolean('inline')) {
            return InlinePreviewResponse::applySameOriginFramingHeaders($pdf->stream($filename));
        }

        return $pdf->download($filename);
    }

    /**
     * Generate PDF QC Inspection Report.
     */
    public function qcInspection(Request $request, $id)
    {
        $inspection = QcInspection::with([
            'purchaseOrder.supplier',
            'purchaseOrder.quotations.purchaseRequisition.period',
            'inspector',
            'items.prItem',
        ])->findOrFail($id);

        $pdf = Pdf::loadView('pdf.qc-inspection-pdf', compact('inspection'))
            ->setPaper('a4', 'portrait');

        $filename = 'QC_Inspection_PO_'.str_replace('/', '-', $inspection->purchaseOrder->po_number).'.pdf';

        if ($request->boolean('inline')) {
            return InlinePreviewResponse::applySameOriginFramingHeaders($pdf->stream($filename));
        }

        return $pdf->download($filename);
    }
}
