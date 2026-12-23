<?php

namespace App\Http\Controllers;

use App\Models\NegotiationThread;
use App\Services\Negotiation\NegotiationOfferService;
use App\Support\BusinessTime;
use App\Support\Negotiation\NegotiationFeatures;
use App\Support\Negotiation\NegotiationPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * NEG-12 endpoints. Written by Claude because the service contract lives here;
 * Codex owns route registration (§6.1 manifest in the Wave 1 handoff) and may
 * move or merge this controller without changing the service calls.
 */
class NegotiationOfferController extends Controller
{
    public function counter(Request $request, NegotiationThread $negotiation, NegotiationOfferService $offers): JsonResponse
    {
        abort_unless(NegotiationFeatures::workspaceEnabled() && NegotiationFeatures::counterOfferEnabled(), 404);
        $data = $request->validate([
            'response_due_date' => 'nullable|date_format:Y-m-d|after:'.BusinessTime::today()->toDateString(),
            'note' => 'nullable|string|max:1000',
            'currency' => 'nullable|string|size:3',
            'terms' => 'nullable|array',
            'terms.payment_terms' => 'nullable|string|max:255',
            'terms.estimated_delivery' => 'nullable|date_format:Y-m-d',
            'terms.validity_period' => 'nullable|date_format:Y-m-d|after_or_equal:'.BusinessTime::today()->toDateString(),
            'lines' => 'nullable|array|max:500',
            'lines.*.pr_item_id' => 'required|integer|min:1',
            'lines.*.price_per_kg' => 'nullable|numeric|gt:0|max:99999999999|decimal:0,4',
            'lines.*.qty' => 'nullable|integer|min:1|max:4294967295',
        ]);

        return $this->response($offers->counter($negotiation, $request, $data));
    }

    public function respond(Request $request, NegotiationThread $negotiation, NegotiationOfferService $offers): JsonResponse
    {
        abort_unless(NegotiationFeatures::workspaceEnabled() && NegotiationFeatures::counterOfferEnabled(), 404);
        $data = $request->validate([
            'response' => 'required|in:accept_counter,hold_offer',
            'note' => 'nullable|string|max:1000',
        ]);

        return $this->response($offers->respond($negotiation, $request, $data));
    }

    private function response(array $result): JsonResponse
    {
        $response = response()->json([
            'success' => true,
            'message_id' => $result['message_id'],
            'negotiation' => NegotiationPresenter::state($result['thread'], auth()->user()),
        ])->header('Cache-Control', 'private, no-store');

        return $result['replayed'] ? $response->header('Idempotency-Replayed', 'true') : $response;
    }
}
