<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\PaymentBatch;
use App\Models\PaymentItem;
use App\Services\Payment\PaymentVoucherService;
use App\Support\HashidCodec;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\Request;

trait ShowsDrpLine
{
    /**
     * Render the Infor LN-style Payment Line Detail child view for a DRP batch item.
     */
    protected function renderDrpLine(
        PaymentBatch $batch,
        PaymentItem $paymentItem,
        PaymentVoucherService $voucherService,
        Request $request,
        bool $readOnly,
    ): View {
        $paymentItem->load([
            'group',
            'remover',
            'payable' => static function (MorphTo $morphTo): void {
                $morphTo->morphWith([
                    GaClaim::class => ['employee', 'department', 'paymentVoucher', 'bankAccount'],
                    LocalInvoice::class => ['supplier.supplier', 'localPurchaseOrder'],
                ]);
            },
            'localInvoiceVoucher.payment.transfers',
            'localInvoicePayment.overpayment',
        ]);

        abort_unless($paymentItem->group && (int) $paymentItem->group->payment_batch_id === (int) $batch->id, 404);

        $orderedIds = PaymentItem::query()
            ->whereHas('group', static fn ($q) => $q->where('payment_batch_id', $batch->id))
            ->orderBy('payment_group_id')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $prefix = $readOnly ? 'purchasing.drp' : 'finance.drp';
        $recordNav = PurchasingNavigation::siblingLineNavigation(
            $orderedIds,
            $paymentItem->id,
            static fn (string|int $id): string => PortalPath::routePath($prefix.'.items.show', ['batch' => $batch, 'paymentItem' => HashidCodec::encode((int) $id)], $request),
        );

        $payable = $paymentItem->payable;
        $payableDetailUrl = null;
        if ($payable !== null && $request->user()?->can('view', $payable)) {
            $targetRoute = match (true) {
                $payable instanceof GaClaim => $readOnly ? 'purchasing.payment-vouchers.claims.show' : 'finance.ga-claims.show',
                $payable instanceof LocalInvoice => $readOnly ? 'purchasing.local-invoices.show' : 'finance.invoices.show',
                default => null,
            };
            if ($targetRoute !== null) {
                $payableDetailUrl = PortalPath::routePath($targetRoute, $payable, $request);
            }
        }

        return view('finance.drp.line-show', [
            'batch' => $batch,
            'group' => $paymentItem->group,
            'item' => $paymentItem,
            'payable' => $payable,
            'recordNav' => $recordNav,
            'voucherService' => $voucherService,
            'payableDetailUrl' => $payableDetailUrl,
            'batchUrl' => PortalPath::routePath($prefix.'.show', $batch, $request),
            'readOnly' => $readOnly,
        ]);
    }
}
