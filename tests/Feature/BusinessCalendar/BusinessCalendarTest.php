<?php

namespace Tests\Feature\BusinessCalendar;

use App\Models\BusinessHoliday;
use App\Support\BusinessCalendar;
use Carbon\CarbonImmutable;
use Database\Seeders\BusinessHolidaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class BusinessCalendarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Truncating suites can empty the rows the migration loaded.
        BusinessHoliday::query()->delete();
        $this->seed(BusinessHolidaySeeder::class);
    }

    public function test_weekends_and_closed_holidays_are_not_working_days(): void
    {
        $calendar = $this->calendar();

        $this->assertTrue($calendar->isWorkingDay('2027-03-05'), 'Ordinary Friday');
        $this->assertFalse($calendar->isWorkingDay('2027-03-06'), 'Saturday');
        $this->assertFalse($calendar->isWorkingDay('2027-03-07'), 'Sunday');
        $this->assertFalse($calendar->isWorkingDay('2027-03-10'), 'National holiday');
        $this->assertFalse($calendar->isWorkingDay('2027-05-19'), 'Joint leave');
        $this->assertSame('Hari Raya Idulfitri', $calendar->closureName('2027-03-10'));
        $this->assertNull($calendar->closureName('2027-03-05'));
        $this->assertNull($calendar->closureName('2027-03-06'), 'A weekend is not a named holiday');
    }

    public function test_a_holiday_marked_open_counts_as_a_working_day(): void
    {
        BusinessHoliday::query()->where('date', '2027-05-19')->update(['is_closed' => false]);

        $calendar = $this->calendar();

        $this->assertNull($calendar->closureName('2027-05-19'));
        $this->assertTrue($calendar->isWorkingDay('2027-05-19'));
        $this->assertArrayNotHasKey('2027-05-19', $calendar->closedDatesBetween('2027-05-01', '2027-05-31'));
        $this->assertSame('2027-05-19', $calendar->nextDeliveryDate('2027-05-12')?->toDateString());
    }

    public function test_a_date_cast_value_keeps_its_own_calendar_day(): void
    {
        $holiday = BusinessHoliday::query()->where('date', '2027-03-10')->firstOrFail();

        $this->assertSame('Hari Raya Idulfitri', $this->calendar()->closureName($holiday->date));
        // 20:00 UTC on Friday 5 March is already Saturday in Jakarta. The value's own day counts.
        $this->assertTrue($this->calendar()->isWorkingDay(CarbonImmutable::parse('2027-03-05 20:00', 'UTC')));
    }

    public function test_forty_eight_working_hours_skip_the_weekend(): void
    {
        // Monday 22 March 10:00 minus 48 working hours is Thursday 18 March 10:00.
        $result = $this->calendar()->subtractWorkingHours($this->wib('2027-03-22 10:00'), 48);

        $this->assertSame('2027-03-18 10:00', $result->format('Y-m-d H:i'));
        $this->assertSame('Asia/Jakarta', $result->getTimezone()->getName());
    }

    public function test_working_hours_skip_the_eid_block_of_march_2027(): void
    {
        // 6 to 15 March are closed (weekends, Nyepi, Idulfitri, joint leave).
        $this->assertSame('2027-03-04 10:00', $this->calendar()
            ->subtractWorkingHours($this->wib('2027-03-16 10:00'), 48)->format('Y-m-d H:i'));
        $this->assertSame('2027-03-05 10:00', $this->calendar()
            ->subtractWorkingHours($this->wib('2027-03-17 10:00'), 48)->format('Y-m-d H:i'));
    }

    public function test_counting_from_a_non_working_day_starts_at_the_end_of_the_previous_working_day(): void
    {
        $calendar = $this->calendar();

        // Saturday afternoon: the whole of Saturday is ignored, so 24 hours is all of Friday 19.
        $this->assertSame('2027-03-19 00:00', $calendar
            ->subtractWorkingHours($this->wib('2027-03-20 15:00'), 24)->format('Y-m-d H:i'));
        // A holiday Wednesday: one hour back lands late on the last working day before the block.
        $this->assertSame('2027-03-05 23:00', $calendar
            ->subtractWorkingHours($this->wib('2027-03-10 12:00'), 1)->format('Y-m-d H:i'));
    }

    public function test_working_hours_at_day_boundaries_and_zero(): void
    {
        $calendar = $this->calendar();

        $this->assertSame('2027-03-19 00:00', $calendar
            ->subtractWorkingHours($this->wib('2027-03-22 00:00'), 24)->format('Y-m-d H:i'));
        $this->assertSame('2027-03-22 00:00', $calendar
            ->subtractWorkingHours($this->wib('2027-03-22 10:00'), 10)->format('Y-m-d H:i'));
        $this->assertSame('2027-03-22 10:00', $calendar
            ->subtractWorkingHours($this->wib('2027-03-22 10:00'), 0)->format('Y-m-d H:i'));
    }

    public function test_negative_working_hours_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->calendar()->subtractWorkingHours($this->wib('2027-03-22 10:00'), -1);
    }

    public function test_utc_input_is_counted_on_the_business_calendar(): void
    {
        // Sunday 18:00 UTC is Monday 01:00 WIB: one working hour on Monday, one on Friday.
        $result = $this->calendar()->subtractWorkingHours(CarbonImmutable::parse('2027-03-21 18:00', 'UTC'), 2);

        $this->assertSame('2027-03-19 23:00', $result->format('Y-m-d H:i'));
    }

    public function test_next_delivery_date_skips_closed_wednesdays(): void
    {
        $calendar = $this->calendar();

        $this->assertSame('2027-03-17', $calendar->nextDeliveryDate('2027-03-03')?->toDateString());
        $this->assertSame('2027-03-17', $calendar->nextDeliveryDate('2027-03-10')?->toDateString());
        $this->assertSame('2027-05-26', $calendar->nextDeliveryDate('2027-05-12')?->toDateString());
        $this->assertSame('2027-03-03', $calendar->nextDeliveryDate('2027-03-02')?->toDateString());
    }

    public function test_next_delivery_date_is_strictly_after_the_given_date(): void
    {
        $this->assertSame('2027-03-31', $this->calendar()->nextDeliveryDate('2027-03-24')?->toDateString());
    }

    public function test_next_delivery_date_gives_up_after_twenty_six_weeks(): void
    {
        $wednesday = CarbonImmutable::parse('2029-01-03');
        for ($week = 0; $week < 26; $week++) {
            BusinessHoliday::create([
                'date' => $wednesday->addWeeks($week)->toDateString(),
                'name' => 'Closed week '.$week,
                'type' => BusinessHoliday::TYPE_COMPANY,
            ]);
        }

        $this->assertNull($this->calendar()->nextDeliveryDate('2029-01-02'));
    }

    public function test_closed_dates_between_are_named_ordered_and_inclusive(): void
    {
        $this->assertSame([
            '2027-03-08' => 'Hari Suci Nyepi',
            '2027-03-09' => 'Cuti Bersama Idulfitri',
            '2027-03-10' => 'Hari Raya Idulfitri',
            '2027-03-11' => 'Hari Raya Idulfitri',
            '2027-03-12' => 'Cuti Bersama Idulfitri',
            '2027-03-15' => 'Cuti Bersama Idulfitri',
        ], $this->calendar()->closedDatesBetween('2027-03-08', '2027-03-15'));
        $this->assertSame([], $this->calendar()->closedDatesBetween('2027-03-15', '2027-03-08'));
    }

    public function test_closed_dates_between_cross_a_year_boundary(): void
    {
        $this->assertSame(['2027-12-25', '2027-12-26', '2028-01-01'], (function () {
            BusinessHoliday::create(['date' => '2028-01-01', 'name' => 'Tahun Baru', 'type' => BusinessHoliday::TYPE_NATIONAL]);

            return array_keys($this->calendar()->closedDatesBetween('2027-12-25', '2028-01-02'));
        })());
    }

    public function test_office_hours_boundaries_on_a_working_day(): void
    {
        $calendar = $this->calendar();

        $this->assertFalse($calendar->isWithinOfficeHours($this->wib('2027-03-22 07:59')));
        $this->assertTrue($calendar->isWithinOfficeHours($this->wib('2027-03-22 08:00')));
        $this->assertTrue($calendar->isWithinOfficeHours($this->wib('2027-03-22 16:59')));
        $this->assertFalse($calendar->isWithinOfficeHours($this->wib('2027-03-22 17:00')));
        $this->assertFalse($calendar->isWithinOfficeHours($this->wib('2027-03-20 10:00')), 'Saturday');
        $this->assertFalse($calendar->isWithinOfficeHours($this->wib('2027-03-10 10:00')), 'Holiday');
    }

    public function test_office_hours_are_judged_in_the_business_timezone(): void
    {
        $calendar = $this->calendar();

        $this->assertTrue($calendar->isWithinOfficeHours(CarbonImmutable::parse('2027-03-22 01:00', 'UTC')), '08:00 WIB');
        $this->assertFalse($calendar->isWithinOfficeHours(CarbonImmutable::parse('2027-03-22 00:59', 'UTC')), '07:59 WIB');
        $this->assertFalse($calendar->isWithinOfficeHours(CarbonImmutable::parse('2027-03-19 17:30', 'UTC')), 'Saturday 00:30 WIB');

        $this->travelTo(CarbonImmutable::parse('2027-03-22 02:00', 'UTC'));
        $this->assertTrue($calendar->isWithinOfficeHours());
    }

    public function test_a_year_without_data_only_closes_weekends(): void
    {
        $calendar = $this->calendar();

        $this->assertNull($calendar->closureName('2029-03-07'));
        $this->assertTrue($calendar->isWorkingDay('2029-03-07'));
        $this->assertSame([], $calendar->closedDatesBetween('2029-01-01', '2029-12-31'));
        $this->assertSame('2029-03-14', $calendar->nextDeliveryDate('2029-03-07')?->toDateString());
    }

    public function test_a_year_is_read_once_and_the_instance_is_shared_within_a_request(): void
    {
        $this->assertSame(app(BusinessCalendar::class), app(BusinessCalendar::class));

        DB::enableQueryLog();
        $this->calendar()->closureName('2027-03-10');
        $this->calendar()->isWorkingDay('2027-05-19');
        $this->calendar()->closedDatesBetween('2027-01-01', '2027-12-31');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
    }

    public function test_a_queue_worker_reads_holidays_again_for_the_next_job(): void
    {
        $this->assertNull($this->calendar()->closureName('2027-07-07'));
        BusinessHoliday::create(['date' => '2027-07-07', 'name' => 'Renovasi', 'type' => BusinessHoliday::TYPE_COMPANY]);

        // The queue worker does this between jobs.
        app()->forgetScopedInstances();

        $this->assertSame('Renovasi', $this->calendar()->closureName('2027-07-07'));
    }

    private function calendar(): BusinessCalendar
    {
        return app(BusinessCalendar::class);
    }

    private function wib(string $moment): CarbonImmutable
    {
        return CarbonImmutable::parse($moment, 'Asia/Jakarta');
    }
}
