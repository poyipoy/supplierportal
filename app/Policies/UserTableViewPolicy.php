<?php

namespace App\Policies;

use App\Models\User;
use App\Models\UserTableView;
use App\Support\Grid\TableViewRegistry;

class UserTableViewPolicy
{
    public function viewAny(User $user, string $tableKey): bool
    {
        return TableViewRegistry::canAccess($user, $tableKey);
    }

    public function view(User $user, UserTableView $tableView): bool
    {
        if (! TableViewRegistry::canAccess($user, $tableView->table_key)) {
            return false;
        }

        if ($tableView->isOwnedBy($user)) {
            return true;
        }

        if ($tableView->scope !== UserTableView::SCOPE_TEAM) {
            return false;
        }

        if ($user->isSupplier()) {
            return false;
        }

        $audience = TableViewRegistry::audienceFor($user, $tableView->table_key);

        return $audience !== null && $tableView->audience === $audience;
    }

    public function create(User $user, string $tableKey, string $scope = UserTableView::SCOPE_PERSONAL): bool
    {
        if (! TableViewRegistry::canAccess($user, $tableKey)) {
            return false;
        }

        if ($scope === UserTableView::SCOPE_TEAM) {
            return TableViewRegistry::canShareTeam($user, $tableKey);
        }

        return $scope === UserTableView::SCOPE_PERSONAL;
    }

    public function update(User $user, UserTableView $tableView): bool
    {
        return TableViewRegistry::canAccess($user, $tableView->table_key)
            && $tableView->isOwnedBy($user);
    }

    public function delete(User $user, UserTableView $tableView): bool
    {
        return TableViewRegistry::canAccess($user, $tableView->table_key)
            && $tableView->isOwnedBy($user);
    }
}
