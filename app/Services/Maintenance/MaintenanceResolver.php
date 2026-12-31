<?php

namespace App\Services\Maintenance;

use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Maintenance\MaintenanceModuleRegistry;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Read side: which records block users right now. Coverage is the union of
 * every effective record, so releasing one record never opens a module another
 * record still holds. Production reads share a short cache invalidated on writes.
 */
final class MaintenanceResolver
{
    public const CACHE_KEY = 'maintenance:effective_records';

    public const UPCOMING_CACHE_KEY = 'maintenance:upcoming_records';

    public const CACHE_TTL_SECONDS = 30;

    public const UPCOMING_WINDOW_DAYS = 7;

    /** @var Collection<int, MaintenanceRecord>|null */
    private ?Collection $effective = null;

    /** @var Collection<int, MaintenanceRecord>|null */
    private ?Collection $upcoming = null;

    public function __construct(private readonly ?DateTimeInterface $now = null) {}

    public static function forgetCache(): void
    {
        Cache::forget(self::CACHE_KEY);
        Cache::forget(self::UPCOMING_CACHE_KEY);
        app()->forgetInstance(self::class);
        DB::afterCommit(static function (): void {
            Cache::forget(self::CACHE_KEY);
            Cache::forget(self::UPCOMING_CACHE_KEY);
            app()->forgetInstance(self::class);
        });
    }

    /** @return Collection<int, MaintenanceRecord> */
    public function effectiveRecords(): Collection
    {
        if ($this->effective !== null) {
            return $this->effective;
        }

        if ($this->now !== null) {
            return $this->effective = $this->queryEffectiveRecords($this->now);
        }

        return $this->effective = Cache::remember(
            self::CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            fn (): Collection => $this->queryEffectiveRecords(BusinessTime::now()),
        );
    }

    /** @return Collection<int, MaintenanceRecord> */
    private function queryEffectiveRecords(DateTimeInterface $now): Collection
    {
        return MaintenanceRecord::query()
            ->effective($now)
            ->with(['modules' => fn ($query) => $query->whereNull('deactivated_at')])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, MaintenanceRecord> */
    public function globalRecords(): Collection
    {
        return $this->effectiveRecords()->filter(fn (MaintenanceRecord $record): bool => $record->isGlobal())->values();
    }

    /**
     * Module records holding any of the given keys.
     *
     * @param  list<string>  $moduleKeys
     * @return Collection<int, MaintenanceRecord>
     */
    public function moduleRecordsFor(array $moduleKeys): Collection
    {
        return $this->effectiveRecords()
            ->filter(fn (MaintenanceRecord $record): bool => ! $record->isGlobal()
                && array_intersect($record->activeModuleKeys(), $moduleKeys) !== [])
            ->values();
    }

    /** @return array<string, int> module key => number of module records holding it */
    public function blockedModuleCounts(): array
    {
        $counts = [];
        foreach ($this->effectiveRecords() as $record) {
            if ($record->isGlobal()) {
                continue;
            }
            foreach ($record->activeModuleKeys() as $key) {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Other effective records that would still block a module of $record.
     *
     * @return Collection<int, MaintenanceRecord>
     */
    public function otherBlockersFor(MaintenanceRecord $record, string $moduleKey): Collection
    {
        return $this->effectiveRecords()
            ->filter(fn (MaintenanceRecord $other): bool => $other->id !== $record->id
                && ($other->isGlobal() || in_array($moduleKey, $other->activeModuleKeys(), true)))
            ->values();
    }

    /**
     * Scheduled maintenance records starting within the upcoming window (read-only status bar banner).
     *
     * @return Collection<int, MaintenanceRecord>
     */
    public function upcomingRecords(): Collection
    {
        if ($this->upcoming !== null) {
            return $this->upcoming;
        }

        if ($this->now !== null) {
            return $this->upcoming = $this->queryUpcomingRecords($this->now);
        }

        return $this->upcoming = Cache::remember(
            self::UPCOMING_CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            fn (): Collection => $this->queryUpcomingRecords(BusinessTime::now()),
        );
    }

    /**
     * Return the nearest upcoming scheduled maintenance notice relevant to the actor, or null.
     * Strictly scoped so suppliers never learn about staff-only or cross-core schedules.
     *
     * @return array{
     *     title: string,
     *     description: ?string,
     *     starts_at_iso: string,
     *     estimated_end_at_iso: ?string,
     *     scope_label: string,
     *     is_global: bool,
     *     count: int
     * }|null
     */
    public function upcomingNoticeFor(User $user): ?array
    {
        $registry = app(MaintenanceModuleRegistry::class);

        $relevant = $this->upcomingRecords()
            ->filter(static function (MaintenanceRecord $record) use ($user, $registry): bool {
                if ($record->isGlobal()) {
                    return true;
                }

                if ($user->isAdmin()) {
                    return true;
                }

                foreach ($record->activeModuleKeys() as $moduleKey) {
                    if ($registry->appliesTo($moduleKey, $user)) {
                        return true;
                    }
                }

                return false;
            })
            ->values();

        if ($relevant->isEmpty()) {
            return null;
        }

        /** @var MaintenanceRecord $first */
        $first = $relevant->first();

        if ($first->isGlobal()) {
            $scopeLabel = __('shell_chrome.statusbar.maintenance_scope_global');
        } else {
            $moduleLabels = [];
            foreach ($first->activeModuleKeys() as $moduleKey) {
                if ($user->isAdmin() || $registry->appliesTo($moduleKey, $user)) {
                    $moduleLabels[] = $registry->label($moduleKey);
                }
            }
            $scopeLabel = $moduleLabels !== []
                ? implode(', ', array_slice($moduleLabels, 0, 3)).(count($moduleLabels) > 3 ? ' (+'.(count($moduleLabels) - 3).')' : '')
                : __('shell_chrome.statusbar.maintenance_scheduled');
        }

        return [
            'title' => (string) $first->title,
            'description' => $first->description !== null && trim((string) $first->description) !== ''
                ? trim((string) $first->description)
                : null,
            'starts_at_iso' => BusinessTime::toBusiness($first->starts_at)->toIso8601String(),
            'estimated_end_at_iso' => $first->estimated_end_at !== null
                ? BusinessTime::toBusiness($first->estimated_end_at)->toIso8601String()
                : null,
            'scope_label' => $scopeLabel,
            'is_global' => $first->isGlobal(),
            'count' => $relevant->count(),
        ];
    }

    /** @return Collection<int, MaintenanceRecord> */
    private function queryUpcomingRecords(DateTimeInterface $now): Collection
    {
        $cutoff = BusinessTime::toStorage(BusinessTime::toBusiness($now)->copy()->addDays(self::UPCOMING_WINDOW_DAYS));

        return MaintenanceRecord::query()
            ->upcoming($now)
            ->where('starts_at', '<=', $cutoff)
            ->with(['modules' => fn ($query) => $query->whereNull('deactivated_at')])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();
    }
}
