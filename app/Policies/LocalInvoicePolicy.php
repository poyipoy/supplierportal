<?php

namespace App\Policies;

use App\Models\LocalInvoice;
use App\Models\User;

class LocalInvoicePolicy
{
    public function view(User $user, LocalInvoice $invoice): bool
    {
        return $user->is_active && ($user->isLocalOperator() || $user->isAdmin() || $user->isPurchasing()
            || ($user->hasSupplierScope('local') && (int) $invoice->supplier_id === (int) $user->id));
    }

    public function create(User $user): bool
    {
        return $user->is_active && $user->hasSupplierScope('local');
    }

    public function resubmit(User $user, LocalInvoice $invoice): bool
    {
        return $user->isLocalEligible() && (int) $invoice->supplier_id === (int) $user->id;
    }

    /** Finance may change the date at any time; the supplier only after the first missed delivery. */
    public function reschedule(User $user, LocalInvoice $invoice): bool
    {
        if ($invoice->status !== LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT) {
            return false;
        }

        return ($user->is_active && ($user->isFinance() || $user->isAdmin()))
            || ($user->isLocalEligible() && (int) $invoice->supplier_id === (int) $user->id && $invoice->missed_delivery_count > 0);
    }

    public function cancel(User $user, LocalInvoice $invoice): bool
    {
        return $this->create($user) && (int) $invoice->supplier_id === (int) $user->id
            && in_array($invoice->status, [LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, LocalInvoice::STATUS_NEED_REVISION], true);
    }
}
