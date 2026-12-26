@php
    use Carbon\CarbonInterface;

    $locale = app()->getLocale();
    $monthName = $month->locale($locale)->isoFormat('MMMM YYYY');
    $gridStart = $month->startOfMonth()->startOfWeek(CarbonInterface::MONDAY);
    $weekCount = (int) ceil(($gridStart->diffInDays($month->startOfMonth()) + $month->daysInMonth) / 7);
    $monthUrl = fn (\Carbon\CarbonImmutable $target): string => route($portal.'.arrival-schedule.index', array_filter([
        ...$keptQuery,
        'tab' => 'calendar',
        'month' => $target->format('Y-m') === $today->format('Y-m') ? null : $target->format('Y-m'),
    ]));
    $previous = $month->subMonthNoOverflow();
    $next = $month->addMonthNoOverflow();
@endphp

<div class="ui-arrival-calendar">
    <div class="ui-arrival-calendar__toolbar">
        <h2 class="ui-arrival-calendar__title">{{ $monthName }}</h2>
        <nav class="ui-arrival-calendar__steps" aria-label="{{ __('arrival_schedule.calendar.navigation') }}">
            @if($previous->gte($firstMonth))
                <x-ui.button :href="$monthUrl($previous)" variant="outline" size="sm" data-arrival-month-link>
                    <x-ui.icon name="chevron-left" size="sm" />
                    <span>{{ __('arrival_schedule.calendar.previous') }}</span>
                </x-ui.button>
            @endif
            <x-ui.button :href="$monthUrl($today->startOfMonth())" variant="outline" size="sm" data-arrival-month-link>{{ __('arrival_schedule.calendar.current') }}</x-ui.button>
            @if($next->lte($lastMonth))
                <x-ui.button :href="$monthUrl($next)" variant="outline" size="sm" data-arrival-month-link>
                    <span>{{ __('arrival_schedule.calendar.next') }}</span>
                    <x-ui.icon name="chevron-right" size="sm" />
                </x-ui.button>
            @endif
        </nav>
        <form method="GET" action="{{ route($portal.'.arrival-schedule.index') }}" class="ui-arrival-calendar__jump" data-server-tabs-form>
            <input type="hidden" name="tab" value="calendar">
            @foreach(\Illuminate\Support\Arr::except($keptQuery, 'month') as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <label for="arrivalMonth">{{ __('arrival_schedule.calendar.month') }}</label>
            <select id="arrivalMonth" name="month" class="ui-select ui-select--sm">
                @for($option = $firstMonth; $option->lte($lastMonth); $option = $option->addMonthNoOverflow())
                    <option value="{{ $option->format('Y-m') }}" @selected($option->format('Y-m') === $month->format('Y-m'))>{{ $option->locale($locale)->isoFormat('MMMM YYYY') }}</option>
                @endfor
            </select>
            <x-ui.button type="submit" variant="outline" size="sm">{{ __('arrival_schedule.calendar.show') }}</x-ui.button>
        </form>
    </div>

    @if($days === [])
        <p class="ui-arrival__note ui-arrival-calendar__empty">{{ __($hasFilters ? 'arrival_schedule.empty.month_filtered' : 'arrival_schedule.empty.month', ['month' => $monthName]) }}</p>
    @endif

    <table class="ui-arrival-grid" data-arrival-calendar="{{ $month->format('Y-m') }}">
        <caption class="tw:sr-only">{{ __('arrival_schedule.calendar.caption', ['month' => $monthName]) }}</caption>
        <thead>
            <tr>
                @for($weekday = 0; $weekday < 7; $weekday++)
                    <th scope="col"><abbr title="{{ $gridStart->addDays($weekday)->locale($locale)->isoFormat('dddd') }}">{{ $gridStart->addDays($weekday)->locale($locale)->isoFormat('ddd') }}</abbr></th>
                @endfor
            </tr>
        </thead>
        <tbody>
            @for($week = 0; $week < $weekCount; $week++)
                <tr>
                    @for($weekday = 0; $weekday < 7; $weekday++)
                        @php
                            $date = $gridStart->addDays($week * 7 + $weekday);
                        @endphp
                        @if($date->month !== $month->month)
                            <td class="ui-arrival-day ui-arrival-day--outside"></td>
                        @else
                            @php
                                $key = $date->toDateString();
                                $entries = $days[$key] ?? [];
                                $dayHolidays = $holidays->get($key) ?? collect();
                                $isToday = $key === $today->toDateString();
                            @endphp
                            <td
                                data-day="{{ $key }}"
                                @class(['ui-arrival-day', 'ui-arrival-day--blank' => $entries === [] && $dayHolidays->isEmpty()])
                                @if($isToday) aria-current="date" @endif
                            >
                                <p class="ui-arrival-day__date">
                                    <time datetime="{{ $key }}">
                                        <span class="ui-arrival-day__number ui-tabular-nums" aria-hidden="true">{{ $date->day }}</span>
                                        <span class="ui-arrival-day__full">{{ $date->locale($locale)->isoFormat('dddd, D MMMM') }}</span>
                                    </time>
                                    @if($isToday)
                                        <span class="ui-arrival-day__today">{{ __('arrival_schedule.calendar.today') }}</span>
                                    @endif
                                </p>
                                @foreach($dayHolidays as $holiday)
                                    <p class="ui-arrival-day__holiday">
                                        <x-ui.icon name="calendar-off" size="sm" />
                                        <span>{{ __($holiday->is_closed ? 'arrival_schedule.calendar.closed' : 'arrival_schedule.calendar.holiday', ['name' => $holiday->name]) }}</span>
                                    </p>
                                @endforeach
                                @if($entries !== [])
                                    <ul class="ui-arrival-entries">
                                        @foreach(array_slice($entries, 0, 4) as $entry)
                                            @include('arrival-schedule._entry')
                                        @endforeach
                                    </ul>
                                @endif
                                @if(count($entries) > 4)
                                    <details class="ui-arrival-day__more">
                                        <summary class="ui-focus-ring">{{ trans_choice('arrival_schedule.calendar.more', count($entries) - 4, ['count' => count($entries) - 4]) }}</summary>
                                        <ul class="ui-arrival-entries">
                                            @foreach(array_slice($entries, 4) as $entry)
                                                @include('arrival-schedule._entry')
                                            @endforeach
                                        </ul>
                                    </details>
                                @endif
                            </td>
                        @endif
                    @endfor
                </tr>
            @endfor
        </tbody>
    </table>

    <section class="ui-arrival-undated" data-without-estimate aria-labelledby="arrival-without-estimate">
        <h2 id="arrival-without-estimate" class="ui-arrival-column__title">{{ __('arrival_schedule.calendar.without_estimate', ['count' => $withoutEstimate['total']]) }}</h2>
        @if($withoutEstimate['total'] === 0)
            <p class="ui-arrival__note">{{ __('arrival_schedule.calendar.without_estimate_none') }}</p>
        @else
            <ul class="ui-arrival-undated__list">
                @foreach($withoutEstimate['records'] as $order)
                    <li>
                        <a href="{{ route($portal.'.purchase-orders.show', $order) }}" class="ui-arrival-card__number ui-focus-ring ui-tabular-nums" data-number="{{ $order->po_number }}">{{ $order->po_number }}</a>
                        @if($portal === 'purchasing')
                            <span class="ui-arrival-card__supplier">{{ $order->supplier?->supplier?->company_name ?: ($order->supplier?->name ?: '-') }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if($withoutEstimate['total'] > $withoutEstimate['records']->count())
                <p class="ui-arrival__note">{{ __('arrival_schedule.board.showing', ['shown' => $withoutEstimate['records']->count(), 'total' => $withoutEstimate['total']]) }}</p>
            @endif
        @endif
    </section>
</div>
