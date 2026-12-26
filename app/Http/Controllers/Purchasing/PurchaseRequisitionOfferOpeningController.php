<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\PurchaseRequisition;
use App\Services\Procurement\SealedBiddingService;
use App\Support\PurchasingNavigation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Purchasing opens the sealed offers of a requisition. */
class PurchaseRequisitionOfferOpeningController extends Controller
{
    public function store(Request $request, PurchaseRequisition $requisition, SealedBiddingService $sealed): RedirectResponse|JsonResponse
    {
        $sealed->open($requisition, $request->user());

        $parameters = [$requisition];
        $returnUrl = $request->input('return_url');
        if (is_string($returnUrl) && PurchasingNavigation::isSafeUrl($returnUrl)) {
            $parameters['return_url'] = $returnUrl;
        }
        $url = route('purchasing.requisitions.show', $parameters);
        $request->session()->flash('success', __('purchasing.sealed.opened'));

        return $request->expectsJson() ? response()->json(['redirect' => $url]) : redirect()->to($url);
    }
}
