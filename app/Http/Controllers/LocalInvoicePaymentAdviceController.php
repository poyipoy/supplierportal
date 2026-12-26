<?php

namespace App\Http\Controllers;

use App\Models\LocalInvoice;
use App\Models\LocalInvoiceVoucher;
use App\Models\PaymentItem;
use App\Support\Security\InlinePreviewResponse;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Proof of payment for one local invoice, read from the voucher and settlement records. */
class LocalInvoicePaymentAdviceController extends Controller
{
    public function pdf(Request $request, LocalInvoice $invoice)
    {
        Gate::authorize('view', $invoice);
        abort_unless($invoice->hasPaymentAdvice(), 404);

        $payment = $invoice->payment->load([
            'voucher.group.activeItems.payable' => fn (MorphTo $payable) => $payable->morphWith([LocalInvoice::class => ['payment.transfers']]),
            'overpayment',
        ]);
        $voucher = $payment->voucher;

        $data = [
            'payment' => $payment,
            'voucher' => $voucher,
            'transfers' => $payment->transfers->sortBy('sequence_no')->values(),
            'otherItems' => $this->otherItemsInTransfer($invoice, $voucher),
            'feeShare' => LocalInvoiceVoucher::bankFeeShare($voucher->group, $voucher->payment_item_id),
        ];

        $pdf = Pdf::loadView('pdf.payment-advice', $data)->setPaper('a4', 'portrait');
        $pdf->render();

        // The shared form header prints "Page 1 of N", and N is only known after a first layout pass.
        $pages = $pdf->getDomPDF()->getCanvas()->get_page_count();
        if ($pages > 1) {
            $pdf = Pdf::loadView('pdf.payment-advice', $data + ['totalPages' => $pages])->setPaper('a4', 'portrait');
        }

        $filename = 'Payment_Advice_'.preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $voucher->voucher_number).'.pdf';

        if ($request->boolean('download')) {
            return $pdf->download($filename)->header('Cache-Control', 'private, no-store');
        }

        return InlinePreviewResponse::applySameOriginFramingHeaders($pdf->stream($filename));
    }

    /**
     * Grouping never mixes suppliers, but the advice goes to a supplier, so ownership is checked again here.
     * An invoice whose transfer is not recorded yet is left out: the reader would take it as paid.
     */
    private function otherItemsInTransfer(LocalInvoice $invoice, LocalInvoiceVoucher $voucher)
    {
        return collect($voucher->group?->activeItems)
            ->filter(fn (PaymentItem $item) => $item->id !== $voucher->payment_item_id
                && $item->payable instanceof LocalInvoice
                && (int) $item->payable->supplier_id === (int) $invoice->supplier_id
                && $item->payable->hasPaymentAdvice())
            ->sortBy('id')
            ->values();
    }
}
