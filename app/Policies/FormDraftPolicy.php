<?php

namespace App\Policies;

use App\Models\FormDraft;
use App\Models\User;

/** Drafts are visible only to their creator; nobody else, including Finance, can open them. */
class FormDraftPolicy
{
    public function view(User $user, FormDraft $draft): bool
    {
        return $user->is_active && $draft->isOwnedBy($user);
    }

    public function update(User $user, FormDraft $draft): bool
    {
        return $this->view($user, $draft);
    }

    public function delete(User $user, FormDraft $draft): bool
    {
        return $this->view($user, $draft);
    }
}
