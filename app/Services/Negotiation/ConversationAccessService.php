<?php

namespace App\Services\Negotiation;

use App\Jobs\RelayNegotiationEvent;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\NegotiationThread;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Support\Procurement\SealedOffers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ConversationAccessService
{
    public function start(Quotation $quotation, Request $request): Conversation
    {
        $actor = $request->user();
        abort_unless($actor->isAuthenticationEligible() && ($actor->role === 'purchasing' || ($actor->isImportEligible() && (int) $quotation->supplier_id === (int) $actor->id)), 403);

        return DB::transaction(function () use ($quotation, $actor, $request): Conversation {
            $pr = PurchaseRequisition::whereKey($quotation->pr_id)->lockForUpdate()->firstOrFail();
            abort_if($pr->isCancelled(), 422);
            if ($actor->role === 'purchasing') {
                SealedOffers::assertOpened($pr);
            }
            PrItem::where('pr_id', $pr->id)->orderBy('id')->lockForUpdate()->get(['id']);
            $quotation = Quotation::whereKey($quotation->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($quotation->status, Quotation::CHAT_STATUSES, true), 422);
            $thread = app(OfferVersionRecorder::class)->baselineForLockedQuotation($quotation);
            $chat = $thread->conversation()->lockForUpdate()->first();
            if (! $chat) {
                $owner = $actor->role === 'purchasing' ? $actor : User::query()
                    ->whereIn('id', array_filter([$pr->created_by, $quotation->reviewed_by]))
                    ->where('role', 'purchasing')->where('is_active', true)->where('account_status', User::ACCOUNT_STATUS_ACTIVE)
                    ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$pr->created_by])->first();
                if (! $owner) {
                    throw ValidationException::withMessages(['quotation' => __('negotiation.errors.no_active_buyer')]);
                }
                $chat = Conversation::create([
                    'conversable_type' => PurchaseRequisition::class,
                    'conversable_id' => $pr->id,
                    'purchasing_user_id' => $owner->id,
                    'supplier_user_id' => $quotation->supplier_id,
                ]);
                $thread->update(['conversation_id' => $chat->id]);
            }
            if ($actor->role === 'purchasing' && ! $chat->activeParticipant($actor)) {
                Gate::forUser($actor)->authorize('join', $chat);
                $this->addLocked($chat, $thread, $actor, $actor, 'COLLABORATOR', false, $request);
            }
            Gate::forUser($actor)->authorize('view', $chat);

            return $chat;
        }, 3);
    }

    public function add(Conversation $chat, Request $request, User $member, string $role, bool $canDecide): ConversationParticipant
    {
        return DB::transaction(function () use ($chat, $request, $member, $role, $canDecide) {
            $thread = NegotiationThread::where('conversation_id', $chat->id)->lockForUpdate()->first();
            $chat = Conversation::whereKey($chat->id)->lockForUpdate()->firstOrFail();
            $actor = $request->user();
            if ($actor->id === $member->id) {
                Gate::forUser($actor)->authorize('join', $chat);
                $role = 'COLLABORATOR';
                $canDecide = false;
            } else {
                Gate::forUser($actor)->authorize('manageParticipants', $chat);
            }
            abort_unless($member->role === 'purchasing' && $member->isAuthenticationEligible(), 422);

            return $this->addLocked($chat, $thread, $member, $actor, $role, $canDecide, $request);
        }, 3);
    }

    private function addLocked(Conversation $chat, ?NegotiationThread $thread, User $member, User $actor, string $role, bool $canDecide, Request $request): ConversationParticipant
    {
        $participant = $chat->participants()->where('user_id', $member->id)->lockForUpdate()->first();
        if ($participant && $participant->removed_at === null) {
            if ($actor->id !== $member->id && in_array($participant->role, ['COLLABORATOR', 'AUDITOR'], true)) {
                $participant->update(['role' => $role, 'can_decide' => $canDecide && $role !== 'AUDITOR']);
                $chat->unsetRelation('participants');
                if ($thread && $participant->wasChanged()) {
                    $audit = app(NegotiationAuditRecorder::class)->record($thread, 'participant_updated', $actor, AuditContext::fromRequest($request), [
                        'user_id' => $member->id, 'role' => $participant->role, 'can_decide' => $participant->can_decide,
                    ]);
                    RelayNegotiationEvent::enqueueForAudit($audit, conversation: $chat, actor: $actor);
                }
            }

            return $participant;
        }
        $participant ??= new ConversationParticipant(['conversation_id' => $chat->id, 'user_id' => $member->id]);
        $participant->fill(['side' => 'BUYER', 'role' => $role, 'can_decide' => $canDecide && $role !== 'AUDITOR', 'added_by' => $actor->id, 'joined_at' => now(), 'removed_at' => null])->save();
        $chat->unsetRelation('participants');
        $message = $chat->messages()->create(['sender_id' => $actor->id, 'type' => 'system', 'body' => __('negotiation.participant_joined', ['name' => $member->name])]);
        if ($thread) {
            app(NegotiationAuditRecorder::class)->record($thread, 'participant_joined', $actor, AuditContext::fromRequest($request), ['user_id' => $member->id, 'role' => $role]);
        }
        RelayNegotiationEvent::enqueueForMessage($message, actor: $actor);

        return $participant;
    }

    public function remove(Conversation $chat, ConversationParticipant $participant, Request $request): void
    {
        DB::transaction(function () use ($chat, $participant, $request): void {
            $thread = NegotiationThread::where('conversation_id', $chat->id)->lockForUpdate()->first();
            $chat = Conversation::whereKey($chat->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($request->user())->authorize('manageParticipants', $chat);
            $participant = $chat->participants()->whereKey($participant->id)->lockForUpdate()->firstOrFail();
            abort_unless($participant->side === 'BUYER' && $participant->role !== 'OWNER', 422);
            if ($participant->removed_at !== null) {
                return;
            }
            $participant->update(['removed_at' => now()]);
            $chat->unsetRelation('participants');
            if ($thread) {
                $audit = app(NegotiationAuditRecorder::class)->record($thread, 'participant_removed', $request->user(), AuditContext::fromRequest($request), ['user_id' => $participant->user_id]);
                RelayNegotiationEvent::enqueueForAudit($audit, conversation: $chat, actor: $request->user());
            }
        }, 3);
    }
}
