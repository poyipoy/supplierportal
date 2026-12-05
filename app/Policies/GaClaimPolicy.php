<?php

namespace App\Policies;

use App\Models\GaClaim;
use App\Models\User;
use App\Services\Ga\GaApprovalService;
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
        if (! $user->isAuthenticationEligible() || $user->isSupplier() || $claim->isAdvanceShortfall()) {
            return false;
        }

        if (! $claim->isPendingDeptHead() && $claim->dept_head_approved_at === null && $claim->dept_head_rejected_at === null) {
            return false;
        }

        if ($claim->isScopedToDepartmentHead($user)) {
            return true;
        }

        return ($user->isFinance() || $user->isAdmin()) && $claim->requiresDeptHeadEscalation();
    }

    public function manageApprovalSettings(User $user): bool
    {
        return $user->isAuthenticationEligible() && ($user->isFinance() || $user->isAdmin());
    }

    public function bypassDeptHead(User $user, GaClaim $claim): bool
    {
        if (! $this->manageApprovalSettings($user) || $claim->isAdvanceShortfall() || ! $claim->isPendingDeptHead()) {
            return false;
        }

        $claimant = $claim->relationLoaded('employee') ? $claim->employee : $claim->employee()->first(['id', 'user_id']);

        return $claimant === null || $claimant->user_id === null || (int) $claimant->user_id !== (int) $user->id;
    }

    public function decideAsDeptHead(User $user, GaClaim $claim): bool
    {
        return app(GaDeptHeadApprovalService::class)->canDecide($user, $claim);
    }

    /** GA approval queue and detail page (4 Dec 2026): active GA users and Admin. */
    public function viewGaApprovalQueue(User $user): bool
    {
        return app(GaApprovalService::class)->isGaApprover($user);
    }

    public function viewGaApproval(User $user, GaClaim $claim): bool
    {
        return app(GaApprovalService::class)->isGaApprover($user);
    }

    /** Pending GA decision on the claim or its advance settlement; never the payee. */
    public function decideAsGa(User $user, GaClaim $claim): bool
    {
        return app(GaApprovalService::class)->canDecide($user, $claim);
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
        if (! $user->is_active || $claim->isAdvanceShortfall()) {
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

    /** Advance Payment monitoring page and export: Finance and Admin only (decision M1, 2 Dec 2026). */
    public function monitorAdvances(User $user): bool
    {
        return $user->is_active && ($user->isFinance() || $user->isAdmin());
    }

    /** Finance control for vouchers issued at submission time; the service rechecks DRP reservation under lock. */
    public function cancelReadyToPay(User $user, GaClaim $claim): bool
    {
        return $user->is_active
            && ($user->isFinance() || $user->isAdmin())
            && ($claim->isReadyToPay() || $claim->isPendingDeptHead() || $claim->isPendingGa());
    }
}
