<?php

namespace App\Services\Calendar;

use App\Models\BusinessHoliday;
use App\Models\MasterDataAuditLog;
use App\Models\User;
use App\Services\LocalInvoice\DeliveryClosureNotifier;
use App\Support\BusinessCalendar;
use App\Support\BusinessTime;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BusinessHolidayService
{
    public function __construct(
        private readonly BusinessCalendar $calendar,
        private readonly DeliveryClosureNotifier $notifier,
    ) {}

    /**
     * @param  array{date: string, name: string, type: string, is_closed: mixed}  $data
     * @return array{holiday: BusinessHoliday, impact: ?array{invoices: int, suppliers: int}}
     */
    public function create(array $data, User $actor): array
    {
        $holiday = $this->write(function () use ($data, $actor): BusinessHoliday {
            $holiday = BusinessHoliday::create($this->attributes($data) + [
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            MasterDataAuditLog::record($holiday, MasterDataAuditLog::CREATED, null, $this->snapshot($holiday), $actor);

            return $holiday;
        });

        return ['holiday' => $holiday, 'impact' => $this->announce($holiday, null)];
    }

    /**
     * @param  array{date: string, name: string, type: string, is_closed: mixed}  $data
     * @return array{holiday: BusinessHoliday, impact: ?array{invoices: int, suppliers: int}}
     */
    public function update(BusinessHoliday $holiday, array $data, User $actor): array
    {
        $closedBefore = null;

        $updated = $this->write(function () use ($holiday, $data, $actor, &$closedBefore): BusinessHoliday {
            $locked = BusinessHoliday::query()->lockForUpdate()->findOrFail($holiday->id);
            $before = $this->snapshot($locked);
            $closedBefore = $locked->is_closed ? $before['date'] : null;

            $locked->fill($this->attributes($data));
            if (! $locked->isDirty()) {
                return $locked;
            }

            $locked->updated_by = $actor->id;
            $locked->save();
            MasterDataAuditLog::record($locked, MasterDataAuditLog::UPDATED, $before, $this->snapshot($locked), $actor);

            return $locked;
        });

        return ['holiday' => $updated, 'impact' => $this->announce($updated, $closedBefore)];
    }

    public function delete(BusinessHoliday $holiday, User $actor): void
    {
        $this->write(function () use ($holiday, $actor): BusinessHoliday {
            $locked = BusinessHoliday::query()->lockForUpdate()->findOrFail($holiday->id);
            MasterDataAuditLog::record($locked, MasterDataAuditLog::DELETED, $this->snapshot($locked), null, $actor);
            $locked->delete();

            return $locked;
        });
    }

    /**
     * Run a write in a transaction. A date taken between validation and the write is reported on
     * the date field instead of as a database error.
     *
     * @param  Closure(): BusinessHoliday  $change
     */
    private function write(Closure $change): BusinessHoliday
    {
        try {
            $holiday = DB::transaction($change);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw ValidationException::withMessages(['date' => __('business_holidays.validation.date_taken')]);
            }

            throw $exception;
        }

        $this->calendar->forget();

        return $holiday;
    }

    /**
     * Notify suppliers when the write made a date from today on closed that was not closed before.
     *
     * @param  ?string  $closedBefore  the date this row closed before the write, if it closed one
     * @return ?array{invoices: int, suppliers: int} null when no date became closed
     */
    private function announce(BusinessHoliday $holiday, ?string $closedBefore): ?array
    {
        $date = $holiday->date->toDateString();

        if (! config('business_calendar.delivery_enabled')
            || ! $holiday->is_closed
            || $date === $closedBefore
            || $date < BusinessTime::today()->toDateString()) {
            return null;
        }

        return $this->notifier->notify($date);
    }

    /**
     * @param  array{date: string, name: string, type: string, is_closed: mixed}  $data
     * @return array{date: string, name: string, type: string, is_closed: bool}
     */
    private function attributes(array $data): array
    {
        return [
            'date' => $data['date'],
            'name' => trim($data['name']),
            'type' => $data['type'],
            'is_closed' => filter_var($data['is_closed'], FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /** @return array{date: string, name: string, type: string, is_closed: bool} */
    private function snapshot(BusinessHoliday $holiday): array
    {
        return [
            'date' => $holiday->date->toDateString(),
            'name' => $holiday->name,
            'type' => $holiday->type,
            'is_closed' => $holiday->is_closed,
        ];
    }
}
