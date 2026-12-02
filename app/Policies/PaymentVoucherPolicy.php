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
            return $this->canOperate($user)
                || $this->canAccessGaClaimVoucher($user, $voucher);
        }

        return $this->canOperate($user);
    }

    public function create(User $user): bool
    {
        return $this->canOperate($user);
    }

    public function print(User $user, PaymentVoucher $voucher): bool
    {
        if ($voucher->isGaClaimVoucher()) {
            return $this->canOperate($user)
                || $this->canAccessGaClaimVoucher($user, $voucher);
        }

        return $this->canOperate($user);
    }

    public function viewDocument(User $user, PaymentVoucher $voucher): bool
    {
        if ($voucher->isGaClaimVoucher()) {
            return $this->canOperate($user)
                || $this->canAccessGaClaimVoucher($user, $voucher);
        }

        return $this->canOperate($user);
    }

    public function void(User $user, PaymentVoucher $voucher): bool
    {
        return $this->canOperate($user)
            && $voucher->isFinal()
            && ! $voucher->isGaClaimVoucher();
    }

    private function canOperate(User $user): bool
    {
        return (bool) $user->is_active
            && ($user->isFinance() || $user->isPurchasing() || $user->isGa() || $user->isAdmin());
    }

    private function canAccessGaClaimVoucher(User $user, PaymentVoucher $voucher): bool
    {
        if (! $user->is_active || ! $voucher->isGaClaimVoucher()) {
            return false;
        }

        if ($user->isGa()) {
            return true;
        }

        $claim = $voucher->relationLoaded('gaClaim') ? $voucher->gaClaim : $voucher->gaClaim()->first();

        return $claim !== null && ($claim->isOwnedByUser($user) || $claim->isScopedToDepartmentHead($user));
    }
}
