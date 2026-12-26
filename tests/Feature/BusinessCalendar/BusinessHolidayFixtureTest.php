<?php

namespace Tests\Feature\BusinessCalendar;

use App\Models\BusinessHoliday;
use Database\Seeders\BusinessHolidaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessHolidayFixtureTest extends TestCase
{
    use RefreshDatabase;

    /** Appendix A of docs/plans/IMPLEMENTATION-PLAN-NINE-IDEAS-20261223.md. */
    private const NATIONAL = [
        '2027-01-01', '2027-01-05', '2027-02-06', '2027-03-08', '2027-03-10', '2027-03-11',
        '2027-03-26', '2027-03-28', '2027-05-01', '2027-05-06', '2027-05-17', '2027-05-20',
        '2027-06-01', '2027-06-06', '2027-08-15', '2027-08-17', '2027-12-25', '2027-12-26',
    ];

    private const JOINT_LEAVE = [
        '2027-02-05', '2027-03-09', '2027-03-12', '2027-03-15',
        '2027-03-25', '2027-05-18', '2027-05-19', '2027-12-24',
    ];

    public function test_fixture_lists_exactly_the_2027_national_and_joint_leave_days(): void
    {
        $fixture = json_decode((string) file_get_contents(database_path('seeders/data/business_holidays_2027.json')), true, 512, JSON_THROW_ON_ERROR);
        $rows = collect($fixture['holidays']);

        $this->assertCount(26, $rows);
        $this->assertCount(26, $rows->pluck('date')->unique());
        $this->assertSame(self::NATIONAL, $rows->where('type', 'national')->pluck('date')->sort()->values()->all());
        $this->assertSame(self::JOINT_LEAVE, $rows->where('type', 'joint_leave')->pluck('date')->sort()->values()->all());
        $this->assertTrue($rows->every(fn (array $row) => $row['is_closed'] === true && trim($row['name']) !== ''));
        $this->assertStringContainsString('15 September 2026', $fixture['source']);
        $this->assertStringContainsString('1205', $fixture['source']);
        $this->assertSame([
            'https://setneg.go.id/baca/index/inilah_skb_3_menteri_libur_nasional_dan_cuti_bersama_2027',
            'https://kemenkopmk.go.id/node/6444',
        ], $fixture['urls']);
    }

    public function test_loading_twice_adds_nothing_and_never_overwrites_a_row(): void
    {
        BusinessHoliday::query()->delete();
        $this->seed(BusinessHolidaySeeder::class);
        $this->assertSame(26, BusinessHoliday::count());

        BusinessHoliday::query()->where('date', '2027-05-19')->update(['name' => 'Edited by hand', 'is_closed' => false]);
        BusinessHoliday::query()->where('date', '2027-12-24')->delete();
        $this->seed(BusinessHolidaySeeder::class);

        $this->assertSame(26, BusinessHoliday::count());
        $edited = BusinessHoliday::query()->where('date', '2027-05-19')->firstOrFail();
        $this->assertSame('Edited by hand', $edited->name);
        $this->assertFalse($edited->is_closed);
    }
}
