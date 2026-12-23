<?php

namespace App\Exceptions\Negotiation;

use App\Models\NegotiationThread;
use App\Support\Negotiation\NegotiationDecisionState;
use App\Support\Negotiation\NegotiationOpsLog;
use App\Support\Negotiation\NegotiationPresenter;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class OfferVersionConflictException extends RuntimeException
{
    public function __construct(private readonly ?NegotiationThread $thread = null)
    {
        parent::__construct(__('negotiation.errors.offer_version_conflict'));
    }

    public function report(): false
    {
        return false;
    }

    public function render(Request $request): Response
    {
        $response = $this->response($request);
        $expected = $request->input('expected_offer_version');
        NegotiationOpsLog::info('negotiation.offer_version_conflict', [
            'route' => $request->route()?->getName(),
            'thread_id' => $this->thread?->id,
            'expected_offer_version' => is_numeric($expected) ? (int) $expected : null,
            'current_offer_version' => $this->thread?->current_offer_version === null ? null : (int) $this->thread->current_offer_version,
            'actor_id' => $request->user()?->id,
            'actor_role' => $request->user()?->role,
            'status' => $response->getStatusCode(),
        ]);

        return $response;
    }

    private function response(Request $request): Response
    {
        if ($request->expectsJson() || $request->routeIs('negotiations.*')) {
            $state = null;
            $actor = $request->user();
            if ($this->thread && $actor) {
                if ($actor->can('view', $this->thread)) {
                    $state = NegotiationPresenter::state($this->thread, $actor);
                } elseif ($this->thread->conversation_id === null && $actor->role === 'purchasing') {
                    $state = NegotiationDecisionState::make($this->thread);
                }
            }

            return response()->json([
                'success' => false,
                'code' => 'offer_version_conflict',
                'message' => $this->getMessage(),
                'negotiation' => $state,
            ], 409)->header('Cache-Control', 'private, no-store');
        }

        return back()->with('error', $this->getMessage());
    }
}
