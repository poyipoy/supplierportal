<?php

namespace App\Policies;

use App\Models\BusinessHoliday;
use App\Models\User;

class BusinessHolidayPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->manages($user);
    }

    public function create(User $user): bool
    {
        return $this->manages($user);
    }

    public function update(User $user, BusinessHoliday $holiday): bool
    {
        return $this->manages($user);
    }

    public function delete(User $user, BusinessHoliday $holiday): bool
    {
        return $this->manages($user);
    }

    private function manages(User $user): bool
    {
        return $user->is_active && in_array($user->role, ['admin', 'finance'], true);
    }
}
