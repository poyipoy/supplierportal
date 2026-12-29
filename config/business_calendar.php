<?php

/*
|--------------------------------------------------------------------------
| Business calendar
|--------------------------------------------------------------------------
|
| Read through App\Support\BusinessCalendar. Days are judged in the business
| timezone (app.business_timezone). Holidays live in business_holidays.
|
*/

return [
    // Refuse a physical document delivery date on a closed holiday.
    'delivery_enabled' => (bool) env('BUSINESS_CALENDAR_DELIVERY_ENABLED', true),

    // Record missed physical document deliveries; the second one expires the invoice.
    'missed_delivery_enabled' => (bool) env('BUSINESS_CALENDAR_MISSED_DELIVERY_ENABLED', true),

    // Count SLA hours in working days (24 hours each) and send SLA notices only in office hours.
    'sla_enabled' => (bool) env('BUSINESS_CALENDAR_SLA_ENABLED', true),

    // ISO-8601 weekday numbers: 6 = Saturday, 7 = Sunday.
    'weekend' => [6, 7],

    // A moment is within office hours when start <= time < end.
    'office_hours' => [
        'start' => '08:00',
        'end' => '17:00',
    ],
];
