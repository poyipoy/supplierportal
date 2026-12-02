<?php

namespace App\Policies;

use App\Models\GaClaim;
use App\Models\User;
use App\Services\Ga\GaDeptHeadApprovalService;

class GaClaimPolicy
{
    public function view(User $user, GaClaim $claim): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($user->isFinance() || $user->isAdmin() || $user->isPurchasing() || $user->isGa()) {
            return true;
        }

        if ($claim->isScopedToDepartmentHead($user)) {
            return true;
        }

        if ($user->isEmployee() || $user->isQc()) {
            return $claim->isOwnedByUser($user);
        }

        return false;
    }

    public function viewDeptHeadQueue(User $user): bool
    {
        return $user->canAccessDeptHeadApprovals();
    }

    public function viewAsDeptHead(User $user, GaClaim $claim): bool
    {
        if (! $user->isAuthenticationEligible() || $user->isSupplier() || ! $claim->isAdvanceRequest()) {
            return false;
        }

        if ($claim->isScopedToDepartmentHead($user)) {
            return true;
        }

        return ($user->isFinance() || $user->isAdmin()) && $claim->requiresDeptHeadEscalation();
    }

    public function decideAsDeptHead(User $user, GaClaim $claim): bool
    {
        return app(GaDeptHeadApprovalService::class)->canDecide($user, $claim);
    }

    public function create(User $user): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($user->isAdmin() || $user->isFinance() || $user->isPurchasing() || $user->isGa()) {
            return true;
        }

        if ($user->isEmployee() || $user->isQc()) {
            $employee = $user->relationLoaded('employee') ? $user->employee : $user->employee()->first();

            return $employee !== null && $employee->is_active;
        }

        return false;
    }

    public function resubmit(User $user, GaClaim $claim): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isEmployee() || $user->isQc() || $user->isPurchasing() || $user->isFinance() || $user->isGa()) {
            return $claim->isOwnedByUser($user);
        }

        return false;
    }

    public function reverifyBank(User $user, GaClaim $claim): bool
    {
        return $user->is_active && ($user->isFinance() || $user->isAdmin()) && $claim->isReadyToPay();
    }

    /**
     * Submit or revise the settlement of a disbursed Advance Payment request: admin any,
     * others only advances they own (same rule as resubmit). The service rechecks state under lock.
     */
    public function settle(User $user, GaClaim $claim): bool
    {
        if (! $user->is_active || ! $claim->isAdvanceRequest()) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }

        return ($user->isEmployee() || $user->isQc() || $user->isPurchasing() || $user->isFinance() || $user->isGa()) && $claim->isOwnedByUser($user);
    }

    public function verifySettlement(User $user, GaClaim $claim): bool
    {
        return $user->is_active && ($user->isFinance() || $user->isAdmin()) && $claim->isAdvanceRequest();
    }

    /** Finance control for vouchers issued at submission time; the service rechecks DRP reservation under lock. */
    public function cancelReadyToPay(User $user, GaClaim $claim): bool
    {
        return $user->is_active
            && ($user->isFinance() || $user->isAdmin())
            && ($claim->isReadyToPay() || $claim->isPendingDeptHead());
    }
}
