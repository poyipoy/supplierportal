<?php

namespace App\Policies;

use App\Models\NegotiationThread;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class NegotiationThreadPolicy
{
    public function evidence(User $user, NegotiationThread $thread): bool
    {
        // Evidence carries every offer value, so it waits for the opening; Admin included.
        return $user->isAuthenticationEligible() && ($user->isAdmin() || $this->view($user, $thread))
            && ! $thread->quotation?->isSealedFor($user);
    }

    public function view(User $user, NegotiationThread $thread): bool
    {
        if ($user->isImportEligible()) {
            return (int) $user->id === (int) $thread->supplier_id
                && ($thread->conversation === null || Gate::forUser($user)->allows('view', $thread->conversation));
        }

        return $thread->conversation !== null && Gate::forUser($user)->allows('view', $thread->conversation);
    }

    public function decide(User $user, NegotiationThread $thread): bool
    {
        return $thread->conversation !== null && Gate::forUser($user)->allows('decide', $thread->conversation);
    }

    public function respond(User $user, NegotiationThread $thread): bool
    {
        return $user->isImportEligible() && $this->view($user, $thread);
    }

    public function approve(User $user, NegotiationThread $thread): bool
    {
        if ($user->role !== 'purchasing' || ! $this->view($user, $thread)
            || ! in_array($thread->conversation?->activeParticipant($user)?->role, ['APPROVER', 'OWNER'], true)
            || (int) $thread->approval_requested_by === (int) $user->id) {
            return false;
        }

        $snapshot = $thread->auditEvents()->where('event', 'approval_requested')->orderByDesc('seq')->first();

        return in_array((int) $user->id, array_map('intval', $snapshot?->payload['approver_user_ids'] ?? []), true);
    }
}
