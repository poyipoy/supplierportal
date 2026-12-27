<?php

namespace App\Policies;

use App\Models\Conversation;
use App\Models\User;

class ConversationPolicy
{
    /**
     * Hanya member conversation yang boleh melihat.
     */
    public function view(User $user, Conversation $conversation): bool
    {
        return $user->isAuthenticationEligible() && $conversation->activeParticipant($user) !== null;
    }

    /**
     * Hanya purchasing yang boleh memulai conversation baru.
     */
    public function create(User $user): bool
    {
        return $user->isAuthenticationEligible() && $user->role === 'purchasing';
    }

    /**
     * Hanya member conversation yang boleh mengirim pesan.
     */
    public function message(User $user, Conversation $conversation): bool
    {
        $participant = $conversation->activeParticipant($user);

        return $participant !== null && $participant->role !== 'AUDITOR';
    }

    public function viewInternal(User $user, Conversation $conversation): bool
    {
        return $user->role === 'purchasing' && $this->view($user, $conversation);
    }

    public function noteInternal(User $user, Conversation $conversation): bool
    {
        if ($user->role !== 'purchasing' || ! $user->isAuthenticationEligible()) {
            return false;
        }

        $participant = $conversation->activeParticipant($user);

        return $participant !== null && $participant->role !== 'AUDITOR';
    }

    public function decide(User $user, Conversation $conversation): bool
    {
        if ($user->role !== 'purchasing' || ! $user->isAuthenticationEligible()) {
            return false;
        }

        $participant = $conversation->activeParticipant($user);

        return $participant !== null && $participant->role !== 'AUDITOR' && (bool) $participant->can_decide;
    }

    public function join(User $user, Conversation $conversation): bool
    {
        return $this->create($user) && ! $conversation->participants()->where('user_id', $user->id)->whereNotNull('removed_at')->exists();
    }

    public function manageParticipants(User $user, Conversation $conversation): bool
    {
        if ($user->role !== 'purchasing' || ! $user->isAuthenticationEligible()) {
            return false;
        }

        $participant = $conversation->activeParticipant($user);

        return $participant !== null && $participant->role === 'OWNER';
    }
}
