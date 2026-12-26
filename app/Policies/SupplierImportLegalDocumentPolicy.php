<?php

namespace App\Policies;

use App\Models\SupplierImportLegalDocument;
use App\Models\User;

class SupplierImportLegalDocumentPolicy
{
    public function view(User $user, SupplierImportLegalDocument $document): bool
    {
        if (! $user->isAuthenticationEligible()) {
            return false;
        }

        if ($user->isPurchasing() || $user->isAdmin()) {
            return true;
        }

        return $user->isImportEligible() && (int) $document->supplier_id === (int) $user->id;
    }

    public function uploadForSupplier(User $user, User $supplier): bool
    {
        if (! $user->isAuthenticationEligible() || ! $supplier->isImportEligible()) {
            return false;
        }

        if ($user->isPurchasing() || $user->isAdmin()) {
            return true;
        }

        return $user->isImportEligible() && (int) $user->id === (int) $supplier->id;
    }

    public function review(User $user, SupplierImportLegalDocument $document): bool
    {
        return $user->isAuthenticationEligible() && ($user->isPurchasing() || $user->isAdmin());
    }
}
