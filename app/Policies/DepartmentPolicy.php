<?php

namespace App\Policies;

use App\Models\Department;
use App\Models\User;

class DepartmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->manages($user);
    }

    public function view(User $user, Department $department): bool
    {
        return $this->manages($user);
    }

    public function create(User $user): bool
    {
        return $this->manages($user);
    }

    public function update(User $user, Department $department): bool
    {
        return $this->manages($user);
    }

    public function toggleStatus(User $user, Department $department): bool
    {
        return $this->manages($user);
    }

    public function delete(User $user, Department $department): bool
    {
        return $this->manages($user);
    }

    public function manageMembers(User $user, Department $department): bool
    {
        return $this->manages($user);
    }

    private function manages(User $user): bool
    {
        return $user->is_active && in_array($user->role, ['admin', 'purchasing', 'finance'], true);
    }
}
