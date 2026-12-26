<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\PurchaseRequisition;
use App\Services\Procurement\QuotationDeadlineService;
use App\Support\Procurement\QuotationDeadline;
use App\Support\PurchasingNavigation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Purchasing moves the quotation deadline of an open requisition later, with a reason. */
class PurchaseRequisitionDeadlineController extends Controller
{
    public function store(Request $request, PurchaseRequisition $requisition, QuotationDeadlineService $deadlines): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'deadline_date' => ['required', 'date_format:Y-m-d'],
            'deadline_time' => ['nullable', 'date_format:H:i'],
            'deadline_reason' => ['required', 'string', 'max:500'],
            'seen_deadline' => ['nullable', 'integer'],
        ], [
            'deadline_date.date_format' => __('procurement.deadline.date_invalid'),
            'deadline_time.date_format' => __('procurement.deadline.time_invalid'),
        ], [
            'deadline_date' => __('purchasing.deadline.new_date'),
            'deadline_reason' => __('purchasing.deadline.reason'),
        ]);

        $deadlines->extend(
            $requisition,
            $request->user(),
            QuotationDeadline::fromInput($validated['deadline_date'], $validated['deadline_time'] ?? null),
            $validated['deadline_reason'],
            isset($validated['seen_deadline']) ? (int) $validated['seen_deadline'] : null,
        );

        $parameters = [$requisition];
        $returnUrl = $request->input('return_url');
        if (is_string($returnUrl) && PurchasingNavigation::isSafeUrl($returnUrl)) {
            $parameters['return_url'] = $returnUrl;
        }
        $url = route('purchasing.requisitions.show', $parameters);
        $request->session()->flash('success', __('purchasing.deadline.saved'));

        return $request->expectsJson() ? response()->json(['redirect' => $url]) : redirect()->to($url);
    }
}
