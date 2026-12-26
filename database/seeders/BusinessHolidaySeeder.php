<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Loads the fixture of national holidays and joint leave. Only missing dates are inserted, so a
 * row that someone has since edited is never overwritten. created_by and updated_by stay null,
 * which is how the migration's rollback guard tells loaded rows from rows a person touched.
 */
class BusinessHolidaySeeder extends Seeder
{
    public const FIXTURE = 'seeders/data/business_holidays_2027.json';

    public function run(): void
    {
        $fixture = json_decode((string) file_get_contents(database_path(self::FIXTURE)), true, 512, JSON_THROW_ON_ERROR);
        $existing = DB::table('business_holidays')->pluck('date')
            ->mapWithKeys(fn (string $date) => [substr($date, 0, 10) => true]);
        $now = now();

        $missing = collect($fixture['holidays'])
            ->reject(fn (array $holiday) => $existing->has($holiday['date']))
            ->map(fn (array $holiday) => [...$holiday, 'created_at' => $now, 'updated_at' => $now])
            ->values()
            ->all();

        if ($missing !== []) {
            DB::table('business_holidays')->insert($missing);
        }
    }
}
