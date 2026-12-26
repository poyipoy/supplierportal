<?php

namespace App\Services\GlobalSearch\Providers;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class LocalVendorProvider extends SupplierAccountProvider
{
    public function type(): string
    {
        return 'local_vendor';
    }

    protected function pages(User $user): ?array
    {
        return match ($user->role) {
            'purchasing' => ['list' => 'purchasing.local-vendors.index', 'show' => 'purchasing.local-vendors.show'],
            'finance' => ['list' => 'finance.vendor-master.index', 'show' => 'finance.vendor-master.show'],
            default => null,
        };
    }

    protected function eligible(): Builder
    {
        return User::query()->localEligible();
    }
}
