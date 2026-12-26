<?php

namespace App\Http\Middleware;

use App\Models\Attachment;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalPurchaseOrder;
use App\Models\SupplierAudit;
use App\Models\SupplierOverpaymentRefund;
use Closure;
use Illuminate\Http\Request;

class EnforceSupplierDomain
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->routeIs('attachments.show')) {
            $attachment = $request->route('attachment');
            if ($attachment instanceof Attachment && in_array($attachment->attachable_type, [
                SupplierOverpaymentRefund::class,
                LocalPurchaseOrder::class,
                LocalGoodsReceipt::class,
                SupplierAudit::class,
            ], true)) {
                return $next($request);
            }
        }

        if (($request->user()?->isLocalOperator() || $request->user()?->isGa() || $request->user()?->isEmployee()) && $request->routeIs('attachments.*', 'conversations.*', 'negotiations.*', 'shared.pdf.*')) {
            abort(403);
        }
        if ($request->user()?->isSupplier() && ! $request->user()->hasSupplierScope('import') && $request->routeIs('exports.*')) {
            abort(403);
        }
        // Shared Import endpoints are outside the supplier route group.
        if ($request->user()?->isSupplier() && $request->routeIs('supplier.*', 'attachments.*', 'conversations.*', 'negotiations.*', 'shared.pdf.*')) {
            abort_unless($request->user()->hasSupplierScope('import'), 403);
        }

        return $next($request);
    }
}
