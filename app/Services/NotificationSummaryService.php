<?php

namespace App\Services;

use App\Models\User;
use App\Support\NotificationCategory;
use App\Support\NotificationDomain;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class NotificationSummaryService
{
    public static function forgetForUser(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        $versionKey = "user_notif_counts_version:{$userId}";
        Cache::put($versionKey, ((int) Cache::get($versionKey, 1)) + 1, 3600);
        Cache::forget("user_notif_counts:{$userId}");
    }

    public function forUser(User $user, int $limit = 30): array
    {
        $categories = NotificationCategory::optionsForUser($user);
        $allowedDomains = NotificationDomain::allowedDomainsForUser($user);

        $latest = $this->filterByDomains(
            $user->notifications()->latest()->take($limit)->get(['id', 'data', 'read_at', 'created_at']),
            $allowedDomains,
        );
        $unreadNotifications = $this->excludeSilent($this->filterByDomains(
            $user->unreadNotifications()->latest()->get(['id', 'data', 'read_at', 'created_at']),
            $allowedDomains,
        ));
        $notifications = $this->mergeVisibleNotifications($latest, $unreadNotifications, $limit);

        return $this->summary($categories, $notifications, $unreadNotifications);
    }

    public function countsForUser(User $user, int $limit = 30): array
    {
        $categories = NotificationCategory::optionsForUser($user);
        $allowedDomains = NotificationDomain::allowedDomainsForUser($user);
        $version = (int) Cache::get("user_notif_counts_version:{$user->id}", 1);
        $cacheKey = 'user_notif_counts:'.$user->id.':v'.$version.':'.md5(implode(',', array_keys($categories)).'|'.implode(',', $allowedDomains).'|'.$limit);

        return Cache::remember($cacheKey, 60, function () use ($user, $limit, $categories, $allowedDomains): array {
            $latest = $this->filterByDomains(
                $user->notifications()->latest()->take($limit)->get(['id', 'data', 'read_at', 'created_at']),
                $allowedDomains,
            );
            $unreadNotifications = $this->excludeSilent($this->filterByDomains(
                $user->unreadNotifications()->latest()->get(['id', 'data', 'read_at', 'created_at']),
                $allowedDomains,
            ));
            $notifications = $this->mergeVisibleNotifications($latest, $unreadNotifications, $limit);

            $summary = $this->summary($categories, $notifications, $unreadNotifications);

            return [
                'count' => $summary['count'],
                'category_counts' => $summary['category_counts'],
            ];
        });
    }

    /**
     * Keep the latest `$limit` notifications and also surface older non-silent unread items
     * so unread badges never point at an empty pane with no actionable rows.
     */
    private function mergeVisibleNotifications(Collection $latest, Collection $unreadNotifications, int $limit): Collection
    {
        $latestIds = array_flip($latest->pluck('id')->all());
        $olderUnread = $unreadNotifications
            ->reject(fn ($notification) => isset($latestIds[$notification->id]))
            ->take($limit);

        if ($olderUnread->isEmpty()) {
            return $latest;
        }

        return $latest
            ->concat($olderUnread)
            ->sortByDesc('created_at')
            ->values();
    }

    private function excludeSilent(Collection $notifications): Collection
    {
        return $notifications->reject(
            fn ($notification) => ($notification->data['silent'] ?? false) === true
        )->values();
    }

    private function filterByDomains(Collection $notifications, array $allowedDomains): Collection
    {
        return $notifications->filter(
            fn ($notification) => in_array(NotificationDomain::forNotification($notification), $allowedDomains, true),
        )->values();
    }

    private function summary(array $categories, Collection $notifications, Collection $unreadNotifications): array
    {
        // Classify each notification once; classification decodes its JSON data,
        // and repeating it per category made the unread count O(categories × unread).
        $loadedKeys = $notifications->map(fn ($notification) => NotificationCategory::key($notification))->all();
        $unreadTally = $unreadNotifications->map(fn ($notification) => NotificationCategory::key($notification))->countBy()->all();
        $loadedTally = array_count_values($loadedKeys);

        $groups = collect($categories)->mapWithKeys(function ($option, string $key) use ($notifications, $loadedKeys): array {
            return [$key => $key === NotificationCategory::ALL
                ? $notifications->values()
                : $notifications->filter(fn ($notification, $index) => $loadedKeys[$index] === $key)->values()];
        });

        $counts = collect($categories)->mapWithKeys(function ($option, string $key) use ($notifications, $unreadNotifications, $unreadTally, $loadedTally): array {
            $unreadCount = $key === NotificationCategory::ALL ? $unreadNotifications->count() : ($unreadTally[$key] ?? 0);
            $loadedTotal = $key === NotificationCategory::ALL ? $notifications->count() : ($loadedTally[$key] ?? 0);

            return [$key => [
                'total' => max($unreadCount, $loadedTotal),
                'unread' => $unreadCount,
            ]];
        })->all();

        return [
            'categories' => $categories,
            'notifications' => $notifications,
            'groups' => $groups,
            'count' => $unreadNotifications->count(),
            'category_counts' => $counts,
        ];
    }
}
