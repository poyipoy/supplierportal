<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Negotiation\ConversationAccessService;
use App\Support\Negotiation\NegotiationPresenter;
use Illuminate\Http\Request;

class ConversationParticipantController extends Controller
{
    public function store(Request $request, $id, ConversationAccessService $access)
    {
        $chat = Conversation::findOrFail($id);
        $data = $request->validate(['user_id' => 'nullable|integer', 'role' => 'nullable|in:COLLABORATOR,AUDITOR', 'can_decide' => 'sometimes|boolean']);
        if (isset($data['user_id']) && (int) $data['user_id'] !== (int) $request->user()->id) {
            $this->authorize('manageParticipants', $chat);
        }
        $member = isset($data['user_id']) ? User::findOrFail($data['user_id']) : $request->user();
        $participant = $access->add($chat, $request, $member, $data['role'] ?? 'COLLABORATOR', (bool) ($data['can_decide'] ?? false));

        return response()->json([
            'success' => true,
            'participant_id' => $participant->getRouteKey(),
            'participants' => NegotiationPresenter::participants($chat),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request, $id, ConversationParticipant $participant, ConversationAccessService $access)
    {
        $chat = Conversation::findOrFail($id);
        $access->remove($chat, $participant, $request);

        return response()->json([
            'success' => true,
            'participants' => NegotiationPresenter::participants($chat),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function start(Request $request, Quotation $quotation, ConversationAccessService $access)
    {
        $chat = $access->start($quotation, $request);

        return $request->expectsJson()
            ? response()->json(['success' => true, 'conversation_id' => $chat->getRouteKey()])
            : redirect()->route('supplier.conversations.show', $chat);
    }
}
