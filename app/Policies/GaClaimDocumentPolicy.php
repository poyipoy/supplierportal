<?php

namespace App\Policies;

use App\Models\GaClaimDocument;
use App\Models\User;

class GaClaimDocumentPolicy
{
    public function view(User $user, GaClaimDocument $document): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($user->isFinance() || $user->isAdmin() || $user->isPurchasing() || $user->isGa()) {
            return true;
        }

        $claim = $document->claim;
        if ($claim === null) {
            return false;
        }

        if ($claim->isScopedToDepartmentHead($user)) {
            return true;
        }

        return ($user->isEmployee() || $user->isQc())
            && $claim->isOwnedByUser($user);
    }
}
