<?php

namespace App\Http\Controllers;

use App\Models\NegotiationThread;
use App\Services\Negotiation\NegotiationDecisionService;
use App\Support\BusinessTime;
use App\Support\Negotiation\NegotiationFeatures;
use App\Support\Negotiation\NegotiationPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NegotiationDecisionController extends Controller
{
    public function store(Request $request, NegotiationThread $negotiation, NegotiationDecisionService $decisions): JsonResponse
    {
        abort_unless(NegotiationFeatures::workspaceEnabled(), 404);
        $this->authorize('decide', $negotiation);
        $data = $request->validate([
            'decision' => 'required|in:accept,reject',
            'note' => 'required_if:decision,reject|nullable|string|max:1000',
        ]);
        $quotation = $negotiation->quotation()->whereNull('deleted_at')->firstOrFail();
        $result = $data['decision'] === 'accept'
            ? $decisions->accept($quotation, $request, $data['note'] ?? null)
            : $decisions->reject($quotation, $request, $data['note']);

        return $this->response($result);
    }

    public function requestRevision(Request $request, NegotiationThread $negotiation, NegotiationDecisionService $decisions): JsonResponse
    {
        abort_unless(NegotiationFeatures::workspaceEnabled(), 404);
        $this->authorize('decide', $negotiation);
        $data = $request->validate([
            'note' => 'required|string|max:1000',
            'response_due_date' => 'nullable|date_format:Y-m-d|after_or_equal:'.BusinessTime::today()->toDateString(),
        ]);
        $quotation = $negotiation->quotation()->whereNull('deleted_at')->firstOrFail();

        return $this->response($decisions->requestRevision($quotation, $request, $data['note'], due: $data['response_due_date'] ?? null));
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
