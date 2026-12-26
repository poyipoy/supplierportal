<?php

namespace App\Console\Commands;

use App\Models\BusinessHoliday;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\BusinessTime;
use App\Support\NotificationCategory;
use App\Support\NotificationDomain;
use Illuminate\Console\Command;

class RemindMissingBusinessHolidays extends Command
{
    protected $signature = 'business-holidays:remind-missing-year';

    protected $description = 'Ask Admin and Finance to list next year\'s office holidays while none are entered';

    public function handle(NotificationService $notifications): int
    {
        $year = BusinessTime::now()->year + 1;

        // A single company day entered early does not mean the year's list is done.
        $listed = BusinessHoliday::query()
            ->where('type', BusinessHoliday::TYPE_NATIONAL)
            ->whereBetween('date', ["{$year}-01-01", "{$year}-12-31"])
            ->exists();

        if ($listed) {
            $this->info("National holidays for {$year} are already listed.");

            return self::SUCCESS;
        }

        $users = User::query()->whereIn('role', ['admin', 'finance'])->where('is_active', true)->get();

        foreach ($users as $user) {
            $notifications->send(
                $user,
                'business_holidays.missing_year',
                "business_holidays.missing_year:{$year}",
                'notifications.business_holidays.missing_year.title',
                'notifications.business_holidays.missing_year.message',
                route(($user->role === 'admin' ? 'admin' : 'finance').'.business-holidays.index', absolute: false),
                'calendar-x',
                ['category' => NotificationCategory::OTHER, 'domain' => NotificationDomain::GLOBAL],
                ['year' => $year],
            );
        }

        $this->info("Reminded {$users->count()} users to list the office holidays for {$year}.");

        return self::SUCCESS;
    }
}
