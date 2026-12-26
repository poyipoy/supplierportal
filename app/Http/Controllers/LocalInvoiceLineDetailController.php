<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\LocalInvoice;
use App\Models\LocalInvoiceGoodsReceipt;
use App\Models\LocalInvoicePaymentTransfer;
use App\Support\HashidCodec;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class LocalInvoiceLineDetailController extends Controller
{
    public function showGrHistory(
        Request $request,
        LocalInvoice $invoice,
        LocalInvoiceGoodsReceipt $grHistory,
    ): View {
        Gate::authorize('view', $invoice);
        abort_unless((int) $grHistory->local_invoice_id === (int) $invoice->id, 404);

        $prefix = $this->resolvePrefix($request);
        $invoice->loadMissing(['supplier.supplier', 'localPurchaseOrder']);
        $grHistory->load(['goodsReceipt', 'purchaseOrder']);

        $orderedIds = $invoice->goodsReceiptHistories()->orderBy('id')->pluck('id')->all();
        $recordNav = PurchasingNavigation::siblingLineNavigation(
            $orderedIds,
            $grHistory->id,
            static fn (string|int $id): string => PortalPath::routePath(
                $prefix.'.gr-history.show',
                ['invoice' => $invoice, 'grHistory' => HashidCodec::encode((int) $id)],
                $request,
            ),
        );

        return view('local-invoices.gr-history-show', [
            'invoice' => $invoice,
            'history' => $grHistory,
            'includeAmount' => $prefix === 'finance.invoices',
            'invoiceUrl' => PortalPath::routePath($prefix.'.show', $invoice, $request),
            'recordNav' => $recordNav,
        ]);
    }

    public function showTransfer(
        Request $request,
        LocalInvoice $invoice,
        LocalInvoicePaymentTransfer $transfer,
    ): View {
        Gate::authorize('view', $invoice);

        $transfer->loadMissing(['payment', 'enteredBy']);
        abort_unless(
            $transfer->payment !== null && (int) $transfer->payment->local_invoice_id === (int) $invoice->id,
            404,
        );

        $prefix = $this->resolvePrefix($request);
        $invoice->loadMissing(['supplier.supplier']);

        $orderedIds = $transfer->payment
            ->transfers()
            ->orderBy('sequence_no')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $recordNav = PurchasingNavigation::siblingLineNavigation(
            $orderedIds,
            $transfer->id,
            static fn (string|int $id): string => PortalPath::routePath(
                $prefix.'.transfers.show',
                ['invoice' => $invoice, 'transfer' => HashidCodec::encode((int) $id)],
                $request,
            ),
        );

        return view('local-invoices.transfer-show', [
            'invoice' => $invoice,
            'payment' => $transfer->payment,
            'transfer' => $transfer,
            'invoiceUrl' => PortalPath::routePath($prefix.'.show', $invoice, $request),
            // A transfer exists here, so the advice does too; only Finance gets it from this page.
            'adviceUrl' => $prefix === 'finance.invoices'
                ? PortalPath::routePath('finance.invoices.payment-advice.print', $invoice, $request)
                : null,
            'recordNav' => $recordNav,
        ]);
    }

    private function resolvePrefix(Request $request): string
    {
        $name = (string) $request->route()?->getName();

        return match (true) {
            str_starts_with($name, 'local-supplier.invoices.') => 'local-supplier.invoices',
            str_starts_with($name, 'accounting.invoices.') => 'accounting.invoices',
            str_starts_with($name, 'purchasing.local-invoices.') => 'purchasing.local-invoices',
            default => 'finance.invoices',
        };
    }
}
