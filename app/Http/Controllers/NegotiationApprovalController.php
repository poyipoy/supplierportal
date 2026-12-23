<?php

namespace App\Http\Controllers;

use App\Models\NegotiationThread;
use App\Services\Negotiation\NegotiationApprovalService;
use App\Support\Negotiation\NegotiationFeatures;
use App\Support\Negotiation\NegotiationPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * NEG-15 endpoint for approve, return and withdraw. Written by Claude because
 * the service contract lives here; Codex owns route registration.
 */
class NegotiationApprovalController extends Controller
{
    public function store(Request $request, NegotiationThread $negotiation, NegotiationApprovalService $approvals): JsonResponse
    {
        abort_unless(NegotiationFeatures::workspaceEnabled(), 404);
        $data = $request->validate([
            'decision' => 'required|in:approve,return,withdraw',
            'reason' => 'required_unless:decision,approve|nullable|string|max:1000',
        ]);
        $result = $approvals->decide($negotiation, $request, $data);

        $response = response()->json([
            'success' => true,
            'message_id' => $result['message_id'],
            'negotiation' => NegotiationPresenter::state($result['thread']->fresh(), $request->user()),
        ])->header('Cache-Control', 'private, no-store');

        return $result['replayed'] ? $response->header('Idempotency-Replayed', 'true') : $response;
    }
}
