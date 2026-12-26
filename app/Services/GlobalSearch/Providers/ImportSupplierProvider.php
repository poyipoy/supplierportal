<?php

namespace App\Services\GlobalSearch\Providers;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class ImportSupplierProvider extends SupplierAccountProvider
{
    public function type(): string
    {
        return 'import_supplier';
    }

    protected function pages(User $user): ?array
    {
        return $user->role === 'purchasing'
            ? ['list' => 'purchasing.import-suppliers.index', 'show' => 'purchasing.import-suppliers.show']
            : null;
    }

    protected function eligible(): Builder
    {
        return User::query()->importEligible();
    }
}
