<?php

namespace Tests\Unit;

use App\Services\RegionalDisplayFormatter;
use App\Support\NumberFormat;
use Carbon\Carbon;
use DateTimeImmutable;
use Tests\TestCase;

class RegionalDisplayFormatterTest extends TestCase
{
    public function test_php_and_javascript_share_calendar_date_golden_cases(): void
    {
        $cases = json_decode(file_get_contents(base_path('tests/Fixtures/regional-date-cases.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($cases as $case) {
            $formatter = new RegionalDisplayFormatter(['date_format' => $case['target'], 'timezone' => 'Asia/Jakarta']);
            $this->assertSame($case['expected'], $formatter->date($case['value'], $case['profile']));
        }
    }

    public function test_php_and_javascript_share_numeric_golden_cases(): void
    {
        $cases = json_decode(file_get_contents(base_path('tests/Fixtures/regional-display-cases.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($cases as $case) {
            $formatter = new RegionalDisplayFormatter(['number_format' => $case['target']]);
            $this->assertSame($case['expected'], $formatter->number($case['text'], $case['profile']));
        }
    }

    public function test_exact_money_groups_large_decimals_without_a_float_round_trip(): void
    {
        $system = new RegionalDisplayFormatter(['number_format' => 'system']);
        $international = new RegionalDisplayFormatter(['number_format' => 'international']);
        $this->assertSame('9.007.199.254.740.993,99', $system->money('9007199254740993.99'));
        $this->assertSame('9,007,199,254,740,993.99', $international->money('9007199254740993.99'));
        $this->assertSame('1.001', $system->money('1000.50', 0));
        $this->assertSame('0,00', $system->money(null));
    }

    public function test_grouped_decimal_adds_missing_thousands_grouping_and_keeps_display_precision(): void
    {
        $system = new RegionalDisplayFormatter(['number_format' => 'system']);
        $indonesian = new RegionalDisplayFormatter(['number_format' => 'indonesian']);
        $international = new RegionalDisplayFormatter(['number_format' => 'international']);

        // The reported gap: number(maxDecimals(...), 'decimal') leaves system output ungrouped.
        $this->assertSame('648193716.98', $system->number(NumberFormat::maxDecimals('648193716.98'), 'decimal'));

        $this->assertSame('648,193,716.98', $system->groupedDecimal('648193716.98'));
        $this->assertSame('648.193.716,98', $indonesian->groupedDecimal('648193716.98'));
        $this->assertSame('648,193,716.98', $international->groupedDecimal('648193716.98'));

        // Same trimmed precision as NumberFormat::maxDecimals: no forced or dropped decimals.
        foreach ([
            ['70000.00', 2, '70,000', '70.000'],
            ['648193716.9876', 4, '648,193,716.9876', '648.193.716,9876'],
            ['648193716', 2, '648,193,716', '648.193.716'],
            ['1234.5600', 4, '1,234.56', '1.234,56'],
            ['999.995', 2, '1,000', '1.000'],
            ['-1234567.5', 2, '-1,234,567.5', '-1.234.567,5'],
            ['-0.001', 2, '0', '0'],
            ['0', 2, '0', '0'],
            [12500, 2, '12,500', '12.500'],
            [1234.5, 2, '1,234.5', '1.234,5'],
        ] as [$value, $decimals, $expectedSystem, $expectedIndonesian]) {
            $this->assertSame(NumberFormat::maxDecimals($value, $decimals), str_replace(',', '', $system->groupedDecimal($value, $decimals)), 'precision of '.var_export($value, true));
            $this->assertSame($expectedSystem, $system->groupedDecimal($value, $decimals));
            $this->assertSame($expectedIndonesian, $indonesian->groupedDecimal($value, $decimals));
        }

        // Exact for values beyond float precision.
        $this->assertSame('9,007,199,254,740,993.99', $system->groupedDecimal('9007199254740993.99'));
        $this->assertSame('12.345.678.901.234.567.890,1234', $indonesian->groupedDecimal('12345678901234567890.1234', 4));

        foreach ([null, '', 'abc', INF] as $invalid) {
            $this->assertSame('-', $system->groupedDecimal($invalid));
        }

        // Surfaces whose native presentation is Indonesian (Price Comparison) keep it under 'system'.
        $this->assertSame('648.193.716,98', $system->groupedDecimal('648193716.98', 2, 'indonesian'));
        $this->assertSame('648,193,716.9876', $international->groupedDecimal('648193716.9876', 4, 'indonesian'));
        $this->assertSame('648.193.716,9876', $indonesian->groupedDecimal('648193716.9876', 4, 'indonesian'));
        $this->assertSame('70.000', $system->groupedDecimal('70000.00', 2, 'indonesian'));

        $this->expectException(\InvalidArgumentException::class);
        $system->groupedDecimal('1', 2, 'plain');
    }

    public function test_system_preserves_original_numeric_text_byte_for_byte(): void
    {
        $formatter = new RegionalDisplayFormatter([]);
        foreach (['1,250,000.50', '1.250.000,50', '1250000.5', '-0.00', '0', ' 12.500 ', '-', ''] as $text) {
            $this->assertSame($text, $formatter->number($text));
        }
    }

    public function test_number_presets_change_only_separators_and_preserve_precision(): void
    {
        $indonesian = new RegionalDisplayFormatter(['number_format' => 'indonesian']);
        $international = new RegionalDisplayFormatter(['number_format' => 'international']);
        foreach ([
            ['1,250,000.50', 'international', '1.250.000,50'],
            ['1250000.5', 'decimal', '1.250.000,5'],
            ['-0.00', 'decimal', '-0,00'],
            ['0', 'plain', '0'],
            ['1250000', 'plain', '1.250.000'],
            ['1250', 'integer', '1.250'],
            ['-1,250.5000', 'international', '-1.250,5000'],
            ['  1234.50  ', 'decimal', '  1.234,50  '],
            ['999999999999999999999999.1234567890', 'decimal', '999.999.999.999.999.999.999.999,1234567890'],
        ] as [$source, $profile, $expected]) {
            $this->assertSame($expected, $indonesian->number($source, $profile));
            $this->assertSame($source === '  1234.50  ' ? '  1,234.50  ' : strtr($expected, ['.' => ',', ',' => '.']), $international->number($expected, 'indonesian'));
        }
        $this->assertSame('1,250,000.50', $international->number('1.250.000,50', 'indonesian'));
    }

    public function test_trusted_max_decimal_output_retains_its_existing_scale(): void
    {
        $formatter = new RegionalDisplayFormatter(['number_format' => 'indonesian']);
        foreach ([0, -1250.5, 1234, 1.23456789] as $value) {
            $text = NumberFormat::maxDecimals($value);
            $this->assertSame(str_replace('.', ',', $text), str_replace('.', '', $formatter->number($text, 'decimal')));
        }
    }

    public function test_placeholders_currency_units_and_unrecognized_text_are_not_parsed(): void
    {
        $formatter = new RegionalDisplayFormatter(['number_format' => 'indonesian']);
        foreach (['-', '', 'Rp 1,234.00', '12 kg', '1e6', '1,2,3', 'NaN'] as $text) {
            $this->assertSame($text, $formatter->number($text));
        }
    }

    public function test_system_date_and_timestamp_profiles_preserve_legacy_behavior(): void
    {
        $formatter = new RegionalDisplayFormatter([]);
        $instant = new DateTimeImmutable('2026-09-28T23:35:00Z');
        $this->assertSame('28 Sep 2026', $formatter->date('2026-09-28'));
        $this->assertSame('2026-09-28', $formatter->date('2026-09-28', 'iso'));
        $this->assertSame('28 Sep 2026', $formatter->timestamp($instant, 'date'));
        $this->assertSame('28 Sep 2026 23:35', $formatter->timestamp($instant));
        $this->assertSame('28 Sep 2026, 23:35', $formatter->timestamp($instant, 'datetime_comma'));
        $this->assertSame('23:35', $formatter->time($instant));
    }

    public function test_textual_months_follow_application_language_without_changing_regional_patterns(): void
    {
        $previousLocale = app()->getLocale();
        $formatter = new RegionalDisplayFormatter(['date_format' => 'human', 'timezone' => 'Asia/Jakarta']);

        try {
            app()->setLocale('en');
            $this->assertSame('05 Oct 2026', $formatter->date('2026-10-05'));
            $this->assertSame('05 Oct 2026', (new RegionalDisplayFormatter(['date_format' => 'iso']))->fixedDate('2026-10-05'));
            $this->assertSame('Oct 2026', $formatter->monthYear(new DateTimeImmutable('2026-10-01')));
            $this->assertSame('05 Oct 2026 19:00', $formatter->businessTime(new DateTimeImmutable('2026-10-05T12:00:00Z')));
            $this->assertSame('05/10/2026', (new RegionalDisplayFormatter(['date_format' => 'dmy']))->date('2026-10-05'));
            $this->assertSame('2026-10-05', (new RegionalDisplayFormatter(['date_format' => 'iso']))->date('2026-10-05'));

            app()->setLocale('id');
            $this->assertSame('05 Okt 2026', $formatter->date('2026-10-05'));
            $this->assertSame('05 Okt 2026', (new RegionalDisplayFormatter(['date_format' => 'iso']))->fixedDate('2026-10-05'));
            $this->assertSame('Okt 2026', $formatter->monthYear(new DateTimeImmutable('2026-10-01')));
            $this->assertSame('05 Okt 2026 19:00', $formatter->businessTime(new DateTimeImmutable('2026-10-05T12:00:00Z')));
            $this->assertSame('05 Oktober 2026', (new RegionalDisplayFormatter([]))->date('2026-10-05', 'full_human'));
            $this->assertSame('05/10/2026', (new RegionalDisplayFormatter(['date_format' => 'dmy']))->date('2026-10-05'));
            $this->assertSame('2026-10-05', (new RegionalDisplayFormatter(['date_format' => 'iso']))->date('2026-10-05'));
        } finally {
            app()->setLocale($previousLocale);
        }
    }

    public function test_jakarta_converts_an_instant_without_mutating_its_source(): void
    {
        $formatter = new RegionalDisplayFormatter(['timezone' => 'Asia/Jakarta', 'time_format' => '12h']);
        $source = Carbon::parse('2026-09-28T23:35:00Z');
        $before = [$source->format('c'), $source->getTimezone()->getName(), $source->getTimestamp()];
        $this->assertSame('29 Sep 2026 6:35 AM WIB', $formatter->timestamp($source));
        $this->assertSame('29 Sep 2026 WIB', $formatter->timestamp($source, 'date'));
        $this->assertSame('6:35 AM WIB', $formatter->time($source));
        $this->assertSame($before, [$source->format('c'), $source->getTimezone()->getName(), $source->getTimestamp()]);
    }

    public function test_calendar_date_never_timezone_shifts_or_gains_hours(): void
    {
        $formatter = new RegionalDisplayFormatter(['timezone' => 'Asia/Jakarta', 'date_format' => 'dmy', 'time_format' => '12h']);
        $source = Carbon::parse('2026-09-28T23:35:00Z');
        $this->assertSame('28/09/2026', $formatter->date($source));
        $this->assertSame('28/09/2026', $formatter->date('2026-09-28'));
        $this->assertSame('2026-09-28T23:35:00+00:00', $source->format('c'));
    }

    public function test_date_presets_and_time_presets_are_independent(): void
    {
        $instant = new DateTimeImmutable('2026-09-28T14:35:00Z');
        foreach (['human' => '28 Sep 2026', 'dmy' => '28/09/2026', 'iso' => '2026-09-28'] as $key => $expected) {
            $formatter = new RegionalDisplayFormatter(['date_format' => $key, 'time_format' => '12h']);
            $this->assertSame($expected, $formatter->date('2026-09-28', 'iso'));
            $this->assertSame($expected.' 2:35 PM', $formatter->timestamp($instant));
            $this->assertSame($expected, $formatter->timestamp($instant, 'date'));
        }
    }

    public function test_forged_preferences_fall_back_without_changing_global_state(): void
    {
        $zone = date_default_timezone_get();
        $locale = app()->getLocale();
        $formatter = new RegionalDisplayFormatter(['timezone' => 'Asia/Jayapura', 'date_format' => 'D M j', 'time_format' => '<script>', 'number_format' => 'arbitrary']);
        $this->assertSame('28 Sep 2026 23:35', $formatter->timestamp(new DateTimeImmutable('2026-09-28T23:35:00Z')));
        $this->assertSame('1250.5', $formatter->number('1250.5'));
        $this->assertSame($zone, date_default_timezone_get());
        $this->assertSame($locale, app()->getLocale());
    }

    public function test_detail_legacy_calendar_profiles_preserve_system_and_allow_explicit_choices(): void
    {
        $source = new DateTimeImmutable('2026-09-28T00:00:00Z');
        $system = new RegionalDisplayFormatter(['timezone' => 'Asia/Jakarta']);
        $this->assertSame('28 September 2026', $system->date($source, 'full_human'));
        $this->assertSame('28/09/2026', $system->date($source, 'dmy'));

        foreach (['human' => '28 Sep 2026', 'dmy' => '28/09/2026', 'iso' => '2026-09-28'] as $choice => $expected) {
            $formatter = new RegionalDisplayFormatter(['date_format' => $choice, 'timezone' => 'Asia/Jakarta']);
            $this->assertSame($expected, $formatter->date($source, 'full_human'));
            $this->assertSame($expected, $formatter->date($source, 'dmy'));
        }
        $this->assertSame('2026-09-28T00:00:00+00:00', $source->format('c'));
    }

    public function test_detail_views_receive_the_same_scoped_formatter_without_global_injection(): void
    {
        $factory = app('view');
        $formatter = app(RegionalDisplayFormatter::class);
        foreach ([
            'purchasing.po.show', 'supplier.po.show',
            'purchasing.quotations.show', 'supplier.quotations.show',
            'purchasing.shipments.show', 'supplier.shipments.show',
            'employee.claims.index', 'employee.claims.show',
            'finance.ga-claims.show',
            'exports.index',
        ] as $name) {
            $view = $factory->make($name);
            $factory->callComposer($view);
            $this->assertSame($formatter, $view->getData()['regionalFormatter'] ?? null, $name);
        }
        foreach (['auth.login', 'purchasing.claims.create', 'supplier.quotations.period'] as $name) {
            $view = $factory->make($name);
            $factory->callComposer($view);
            $this->assertArrayNotHasKey('regionalFormatter', $view->getData(), $name);
        }
    }

    public function test_claim_and_history_timestamp_profiles_preserve_system_and_explicit_preferences(): void
    {
        $instant = new DateTimeImmutable('2026-09-28T23:35:00Z');
        $system = new RegionalDisplayFormatter([]);
        $this->assertSame('28 September 2026', $system->timestamp($instant, 'date_full_human'));
        $this->assertSame('28 Sep 23:35', $system->timestamp($instant, 'short_datetime'));
        $jakarta = new RegionalDisplayFormatter(['timezone' => 'Asia/Jakarta']);
        $this->assertSame('29 September 2026 WIB', $jakarta->timestamp($instant, 'date_full_human'));
        $this->assertSame('29 Sep 06:35 WIB', $jakarta->timestamp($instant, 'short_datetime'));
        foreach (['human' => '29 Sep 2026', 'dmy' => '29/09/2026', 'iso' => '2026-09-29'] as $key => $date) {
            $formatter = new RegionalDisplayFormatter(['timezone' => 'Asia/Jakarta', 'date_format' => $key, 'time_format' => '12h']);
            $this->assertSame($date.' WIB', $formatter->timestamp($instant, 'date_full_human'));
            $this->assertSame($date.' 6:35 AM WIB', $formatter->timestamp($instant, 'short_datetime'));
        }
        $this->assertSame('2026-09-28T23:35:00+00:00', $instant->format('c'));
    }

    public function test_material_claim_show_views_receive_only_the_existing_scoped_formatter(): void
    {
        $factory = app('view');
        $formatter = app(RegionalDisplayFormatter::class);
        foreach (['purchasing.claims.show', 'supplier.claims.show'] as $name) {
            $view = $factory->make($name);
            $factory->callComposer($view);
            $this->assertSame($formatter, $view->getData()['regionalFormatter'] ?? null, $name);
        }
    }

    public function test_chat_timestamp_and_date_labels_follow_locale_regional_formats_and_display_timezone(): void
    {
        $previousLocale = app()->getLocale();
        $source = Carbon::parse('2026-12-25T16:30:00Z');
        $before = [$source->format('c'), $source->getTimezone()->getName(), $source->getTimestamp()];

        try {
            // Default system falls back to business timezone (Asia/Jakarta, WIB)
            $system = new RegionalDisplayFormatter([]);
            app()->setLocale('en');
            $this->assertSame('Fri, 25 Dec 2026, 23:30 WIB', $system->chatTimestamp($source));
            $this->assertSame('Fri, 25 Dec 2026, 23:30 WIB', $system->chatTimestamp('2026-12-25 16:30:00'));
            $this->assertSame('2026-12-25', $system->chatDateKey($source));
            $this->assertSame('Today, Friday, 25 Dec 2026', $system->chatDateLabel($source, Carbon::parse('2026-12-25T10:00:00Z')));
            $this->assertSame('Yesterday, Friday, 25 Dec 2026', $system->chatDateLabel($source, Carbon::parse('2026-12-26T10:00:00Z')));
            $this->assertSame('Friday, 25 Dec 2026', $system->chatDateLabel($source, Carbon::parse('2026-12-28T10:00:00Z')));
            $this->assertSame('', $system->chatTimestamp(null));
            $this->assertSame('', $system->chatTimestamp('   '));
            $this->assertSame('', $system->chatTimestamp('not-a-date'));
            $this->assertNull($system->chatDateKey(''));
            $this->assertNull($system->chatDateKey('   '));
            $this->assertNull($system->chatDateKey('not-a-date'));
            $this->assertSame('', $system->chatDateLabel(null));
            $this->assertSame('', $system->chatDateLabel('   '));
            $this->assertSame('', $system->chatDateLabel('not-a-date'));

            app()->setLocale('id');
            $this->assertSame('Jum, 25 Des 2026, 23:30 WIB', $system->chatTimestamp($source));
            $this->assertSame('Hari Ini, Jumat, 25 Des 2026', $system->chatDateLabel($source, Carbon::parse('2026-12-25T10:00:00Z')));
            $this->assertSame('Kemarin, Jumat, 25 Des 2026', $system->chatDateLabel($source, Carbon::parse('2026-12-26T10:00:00Z')));
            $this->assertSame('Jumat, 25 Des 2026', $system->chatDateLabel($source, Carbon::parse('2026-12-28T10:00:00Z')));

            // Midnight rollover in Import Supplier zone (Asia/Shanghai = UTC+08:00)
            $shanghai = new RegionalDisplayFormatter([
                'display_timezone' => 'Asia/Shanghai',
                'date_format' => 'human',
                'time_format' => '12h',
            ]);
            app()->setLocale('en');
            $this->assertSame('Sat, 26 Dec 2026, 12:30 AM UTC+08:00', $shanghai->chatTimestamp($source));
            $this->assertSame('2026-12-26', $shanghai->chatDateKey($source));
            $this->assertSame('Today, Saturday, 26 Dec 2026', $shanghai->chatDateLabel($source, Carbon::parse('2026-12-25T17:00:00Z')));

            // Regional date formats (dmy, iso) apply to both timestamp and divider
            $dmy = new RegionalDisplayFormatter(['date_format' => 'dmy', 'time_format' => '24h', 'timezone' => 'Asia/Jakarta']);
            $this->assertSame('Jum, 25/12/2026, 23:30 WIB', (function () use ($dmy, $source): string {
                app()->setLocale('id');

                return $dmy->chatTimestamp($source);
            })());
            $this->assertSame('Jumat, 25/12/2026', $dmy->chatDateLabel($source, Carbon::parse('2026-12-28T10:00:00Z')));

            $iso = new RegionalDisplayFormatter(['date_format' => 'iso', 'time_format' => '24h', 'timezone' => 'Asia/Jakarta']);
            app()->setLocale('en');
            $this->assertSame('Fri, 2026-12-25, 23:30 WIB', $iso->chatTimestamp($source));
            $this->assertSame('Friday, 2026-12-25', $iso->chatDateLabel($source, Carbon::parse('2026-12-28T10:00:00Z')));

            // DST boundary check: America/New_York spring-forward day (2026-03-08)
            $ny = new RegionalDisplayFormatter(['display_timezone' => 'America/New_York', 'date_format' => 'human', 'time_format' => '24h']);
            $this->assertSame('Yesterday, Sunday, 08 Mar 2026', $ny->chatDateLabel(
                Carbon::parse('2026-03-08T15:00:00Z'),
                Carbon::parse('2026-03-09T04:30:00Z'), // 00:30 EDT on 2026-03-09
            ));

            $this->assertSame($before, [$source->format('c'), $source->getTimezone()->getName(), $source->getTimestamp()]);
        } finally {
            app()->setLocale($previousLocale);
        }
    }
}
