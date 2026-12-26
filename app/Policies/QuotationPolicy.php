<?php

namespace App\Policies;

use App\Models\Quotation;
use App\Models\User;

class QuotationPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->isAuthenticationEligible()
            && $user->role === 'supplier'
            && $user->hasSupplierScope('import');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Quotation $quotation): bool
    {
        return $user->isAuthenticationEligible()
            && $user->role === 'supplier'
            && $user->hasSupplierScope('import')
            && (int) $user->id === (int) $quotation->supplier_id;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->isAuthenticationEligible()
            && $user->role === 'supplier'
            && $user->hasSupplierScope('import');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Quotation $quotation): bool
    {
        return $user->isAuthenticationEligible()
            && $user->hasSupplierScope('import')
            && $quotation->canEditBy($user);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Quotation $quotation): bool
    {
        return false; // Suppliers cannot delete quotations, only update draft or submit.
    }
}
