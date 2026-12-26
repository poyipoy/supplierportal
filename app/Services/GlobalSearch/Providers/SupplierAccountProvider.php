<?php

namespace App\Services\GlobalSearch\Providers;

use App\Models\User;
use App\Services\GlobalSearch\SearchProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Supplier company pages, found by company or account name. No contact data is returned. */
abstract class SupplierAccountProvider extends SearchProvider
{
    /** Suppliers eligible for the core this page belongs to. */
    abstract protected function eligible(): Builder;

    protected function query(User $user): Builder
    {
        return User::query()
            ->leftJoin('suppliers', 'suppliers.user_id', '=', 'users.id')
            ->select('users.id', 'users.name', 'suppliers.company_name as company_name')
            ->whereIn('users.id', $this->eligible()->select('users.id'));
    }

    protected function matching(Builder $query, User $user, string $term): void
    {
        $this->matchNumber($query, $term, ['suppliers.company_name', 'users.name']);
    }

    protected function item(Model $document, User $user, array $pages): array
    {
        return [
            'number' => (string) ($document->getAttribute('company_name') ?: $document->getAttribute('name')),
            'name' => null,
            'status' => null,
            'url' => $this->url($pages['show'], $document),
        ];
    }
}
