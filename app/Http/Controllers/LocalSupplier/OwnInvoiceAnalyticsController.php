<?php

namespace App\Http\Controllers\LocalSupplier;

use App\Http\Controllers\Controller;
use App\Services\Analytics\LocalSupplierInvoiceAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OwnInvoiceAnalyticsController extends Controller
{
    public function __construct(
        private readonly LocalSupplierInvoiceAnalyticsService $analytics,
    ) {}

    /**
     * Strictly scoped to the authenticated local supplier's own invoices.
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json(
            $this->analytics->ownMonthlyBilling((int) $request->user()->id),
        );
    }
}
