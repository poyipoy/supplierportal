<?php

namespace App\Policies;

use App\Models\PaymentVoucher;
use App\Models\User;

class PaymentVoucherPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canOperate($user);
    }

    public function view(User $user, PaymentVoucher $voucher): bool
    {
        if ($voucher->isGaClaimVoucher()) {
            return $this->canManageGaClaimVoucher($user, $voucher);
        }

        return $this->canManageDepartmentVoucher($user, $voucher);
    }

    public function create(User $user): bool
    {
        return $this->canOperate($user);
    }

    public function print(User $user, PaymentVoucher $voucher): bool
    {
        if ($voucher->isGaClaimVoucher()) {
            return $this->canManageGaClaimVoucher($user, $voucher);
        }

        return $this->canManageDepartmentVoucher($user, $voucher);
    }

    public function viewDocument(User $user, PaymentVoucher $voucher): bool
    {
        if ($voucher->isGaClaimVoucher()) {
            return $this->canManageGaClaimVoucher($user, $voucher);
        }

        return $this->canManageDepartmentVoucher($user, $voucher);
    }

    public function void(User $user, PaymentVoucher $voucher): bool
    {
        return $voucher->isFinal()
            && ! $voucher->isGaClaimVoucher()
            && $this->canManageDepartmentVoucher($user, $voucher);
    }

    private function canOperate(User $user): bool
    {
        return $user->isAuthenticationEligible()
            && ($user->isFinance() || $user->isPurchasing() || $user->isGa() || $user->isAdmin());
    }

    private function canManageDepartmentVoucher(User $user, PaymentVoucher $voucher): bool
    {
        if (! $this->canOperate($user)) {
            return false;
        }

        if ($user->isFinance() || $user->isAdmin()) {
            return true;
        }

        if ($user->isPurchasing()) {
            return $voucher->source_department === PaymentVoucher::DEPT_PURCHASING
                || (int) $voucher->created_by === (int) $user->id;
        }

        if ($user->isGa()) {
            return $voucher->source_department === PaymentVoucher::DEPT_GA
                || (int) $voucher->created_by === (int) $user->id;
        }

        return false;
    }

    private function canManageGaClaimVoucher(User $user, PaymentVoucher $voucher): bool
    {
        if (! $user->isAuthenticationEligible() || ! $voucher->isGaClaimVoucher()) {
            return false;
        }

        if ($user->isFinance() || $user->isAdmin() || $user->isGa()) {
            return true;
        }

        if ($user->isPurchasing()
            && ($voucher->source_department === PaymentVoucher::DEPT_PURCHASING
                || (int) $voucher->created_by === (int) $user->id)) {
            return true;
        }

        return $this->canAccessGaClaimVoucher($user, $voucher);
    }

    private function canAccessGaClaimVoucher(User $user, PaymentVoucher $voucher): bool
    {
        if (! $user->isAuthenticationEligible() || ! $voucher->isGaClaimVoucher()) {
            return false;
        }

        if ($user->isGa()) {
            return true;
        }

        $claim = $voucher->relationLoaded('gaClaim') ? $voucher->gaClaim : $voucher->gaClaim()->first();

        return $claim !== null && ($claim->isOwnedByUser($user) || $claim->isScopedToDepartmentHead($user));
    }
}
