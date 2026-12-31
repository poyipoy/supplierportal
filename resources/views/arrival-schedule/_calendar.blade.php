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
    $todayIso = $today->toDateString();
    $initialDayLabel = $dayLabels[$initialSelectedDay]['long'] ?? $initialSelectedDay;
    $initialDayHolidays = $holidays->get($initialSelectedDay) ?? collect();
    $undatedTotal = (int) ($withoutEstimate['total'] ?? 0);
    $undatedRecords = $withoutEstimate['records'] ?? collect();
    $maxVisibleChips = 2;
@endphp

<div
    class="ui-arrival-calendar ui-arrival-cal"
    data-arrival-calendar-workspace
    data-portal="{{ $portal }}"
    data-month="{{ $month->format('Y-m') }}"
    data-weeks="{{ $weekCount }}"
>
    <a href="#arrivalDayInspector" class="ui-arrival-cal__skip tw:sr-only tw:focus:not-sr-only ui-focus-ring">
        {{ __('arrival_schedule.calendar.skip_to_inspector') }}
    </a>

    <div class="ui-arrival-calendar__toolbar">
        <div class="ui-arrival-cal__heading-group">
            <h2 class="ui-arrival-calendar__title">{{ $monthName }}</h2>
            <p class="ui-arrival-cal__month-summary ui-tabular-nums" data-arrival-month-summary>
                @if(($monthCounts['total'] ?? 0) > 0)
                    {{ __('arrival_schedule.calendar.month_summary', ['shipments' => $monthCounts['shipments'], 'pos' => $monthCounts['pos']]) }}
                @else
                    {{ __('arrival_schedule.calendar.month_summary_empty') }}
                @endif
            </p>
        </div>

        <nav class="ui-arrival-calendar__steps" aria-label="{{ __('arrival_schedule.calendar.navigation') }}">
            @if($previous->gte($firstMonth))
                <x-ui.button :href="$monthUrl($previous)" variant="outline" size="sm" data-arrival-month-link>
                    <x-ui.icon name="chevron-left" size="sm" />
                    <span>{{ __('arrival_schedule.calendar.previous') }}</span>
                </x-ui.button>
            @endif
            <x-ui.button :href="$monthUrl($today->startOfMonth())" variant="outline" size="sm" data-arrival-month-link>
                {{ __('arrival_schedule.calendar.current') }}
            </x-ui.button>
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

        <x-ui.button
            type="button"
            variant="outline"
            size="sm"
            :class="$undatedTotal > 0 ? 'ui-arrival-cal__undated-btn ui-arrival-cal__undated-btn--warn' : 'ui-arrival-cal__undated-btn'"
            aria-haspopup="dialog"
            data-ui-modal-open="#arrivalUndatedDialog"
            data-arrival-undated-trigger
        >
            <x-ui.icon name="calendar-clock" size="sm" aria-hidden="true" />
            <span>{{ __('arrival_schedule.calendar.without_estimate_button') }}</span>
            <span class="ui-arrival-cal__count-pill ui-tabular-nums">{{ $undatedTotal }}</span>
        </x-ui.button>
    </div>

    <div class="ui-arrival-cal__filterbar">
        <div class="ui-arrival-cal__filter-controls">
            <div class="ui-arrival-cal__segmented" role="group" aria-label="{{ __('arrival_schedule.calendar.filter_group_label') }}">
                <button
                    type="button"
                    class="ui-arrival-cal__seg-btn ui-focus-ring"
                    data-cal-filter="all"
                    aria-pressed="true"
                >
                    <span>{{ __('arrival_schedule.calendar.filter_all') }}</span>
                    <span class="ui-arrival-cal__seg-count ui-tabular-nums" data-cal-filter-count="all">{{ $monthCounts['total'] ?? 0 }}</span>
                </button>
                <button
                    type="button"
                    class="ui-arrival-cal__seg-btn ui-focus-ring"
                    data-cal-filter="shipment"
                    aria-pressed="false"
                >
                    <x-ui.icon name="ship" size="xs" aria-hidden="true" />
                    <span>{{ __('arrival_schedule.calendar.filter_shipments') }}</span>
                    <span class="ui-arrival-cal__seg-count ui-tabular-nums" data-cal-filter-count="shipment">{{ $monthCounts['shipments'] ?? 0 }}</span>
                </button>
                <button
                    type="button"
                    class="ui-arrival-cal__seg-btn ui-focus-ring"
                    data-cal-filter="po"
                    aria-pressed="false"
                >
                    <x-ui.icon name="receipt" size="xs" aria-hidden="true" />
                    <span>{{ __('arrival_schedule.calendar.filter_pos') }}</span>
                    <span class="ui-arrival-cal__seg-count ui-tabular-nums" data-cal-filter-count="po">{{ $monthCounts['pos'] ?? 0 }}</span>
                </button>
            </div>

            <label class="ui-arrival-cal__toggle" for="arrivalHideSuperseded">
                <input
                    id="arrivalHideSuperseded"
                    type="checkbox"
                    class="ui-check"
                    data-cal-hide-superseded
                >
                <span data-cal-superseded-label>{{ __('arrival_schedule.calendar.hide_superseded', ['count' => $monthCounts['superseded'] ?? 0]) }}</span>
            </label>
        </div>

        <ul class="ui-arrival-cal__legend" aria-label="{{ __('arrival_schedule.calendar.legend_label') }}">
            <li class="ui-arrival-cal__legend-item ui-arrival-cal__legend-item--arrived">
                <x-ui.icon name="package-check" size="xs" aria-hidden="true" />
                <span>{{ __('arrival_schedule.calendar.legend_arrived') }}</span>
            </li>
            <li class="ui-arrival-cal__legend-item ui-arrival-cal__legend-item--shipment">
                <x-ui.icon name="ship" size="xs" aria-hidden="true" />
                <span>{{ __('arrival_schedule.calendar.legend_shipment') }}</span>
            </li>
            <li class="ui-arrival-cal__legend-item ui-arrival-cal__legend-item--po">
                <x-ui.icon name="receipt" size="xs" aria-hidden="true" />
                <span>{{ __('arrival_schedule.calendar.legend_po') }}</span>
            </li>
            <li class="ui-arrival-cal__legend-item ui-arrival-cal__legend-item--holiday">
                <x-ui.icon name="calendar-off" size="xs" aria-hidden="true" />
                <span>{{ __('arrival_schedule.calendar.legend_holiday') }}</span>
            </li>
        </ul>
    </div>

    @if($days === [])
        <p class="ui-arrival__note ui-arrival-calendar__empty">{{ __($hasFilters ? 'arrival_schedule.empty.month_filtered' : 'arrival_schedule.empty.month', ['month' => $monthName]) }}</p>
    @endif

    <div class="ui-arrival-cal__workspace" data-arrival-cal-workspace>
        <div class="ui-arrival-cal__grid-pane">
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
                                        $entryCount = count($entries);
                                        $dayHolidays = $holidays->get($key) ?? collect();
                                        $isToday = $key === $todayIso;
                                        $isSelected = $key === $initialSelectedDay;
                                        $fullDateText = $dayLabels[$key]['long'] ?? $date->locale($locale)->isoFormat('dddd, D MMMM YYYY');
                                        $triggerAria = $entryCount > 0
                                            ? __('arrival_schedule.calendar.select_day_aria', ['date' => $fullDateText, 'count' => $entryCount])
                                            : __('arrival_schedule.calendar.select_day_empty_aria', ['date' => $fullDateText]);
                                    @endphp
                                    <td
                                        data-day="{{ $key }}"
                                        @class([
                                            'ui-arrival-day',
                                            'ui-arrival-day--blank' => $entryCount === 0 && $dayHolidays->isEmpty(),
                                            'ui-arrival-day--has-entries' => $entryCount > 0,
                                            'ui-arrival-day--has-holiday' => $dayHolidays->isNotEmpty(),
                                            'is-selected' => $isSelected,
                                        ])
                                        @if($isToday) aria-current="date" @endif
                                    >
                                        <div class="ui-arrival-day__head">
                                            <button
                                                type="button"
                                                class="ui-arrival-day__trigger ui-focus-ring"
                                                data-arrival-day-trigger="{{ $key }}"
                                                aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
                                                aria-label="{{ $triggerAria }}"
                                                tabindex="{{ $isSelected ? '0' : '-1' }}"
                                            >
                                                <time datetime="{{ $key }}" class="ui-arrival-day__time">
                                                    <span class="ui-arrival-day__number ui-tabular-nums">{{ $date->day }}</span>
                                                </time>
                                                @if($isToday)
                                                    <span class="ui-arrival-day__today">{{ __('arrival_schedule.calendar.today') }}</span>
                                                @endif
                                                <span
                                                    class="ui-arrival-day__count ui-tabular-nums"
                                                    data-arrival-day-count
                                                    @if($entryCount === 0) hidden @endif
                                                >{{ $entryCount }}</span>
                                            </button>

                                            @if($dayHolidays->isNotEmpty())
                                                @php
                                                    $firstHoliday = $dayHolidays->first();
                                                    $holidayTooltip = $dayHolidays->map(fn ($h) => __($h->is_closed ? 'arrival_schedule.calendar.closed' : 'arrival_schedule.calendar.holiday', ['name' => $h->name]))->implode('; ');
                                                @endphp
                                                <span
                                                    class="ui-arrival-day__holiday-tag"
                                                    data-arrival-day-holiday
                                                    data-ui-tooltip="{{ $holidayTooltip }}"
                                                >
                                                    <x-ui.icon name="calendar-off" size="xs" aria-hidden="true" />
                                                    <span class="ui-arrival-day__holiday-short" aria-hidden="true">{{ $firstHoliday->name }}</span>
                                                    <span class="tw:sr-only">{{ $holidayTooltip }}</span>
                                                </span>
                                            @endif
                                        </div>

                                        <ul class="ui-arrival-day__chips" data-arrival-day-chips @if($entryCount === 0) hidden @endif>
                                            @foreach(array_slice($entries, 0, $maxVisibleChips) as $entry)
                                                @include('arrival-schedule._entry')
                                            @endforeach
                                        </ul>

                                        @if($entryCount > $maxVisibleChips)
                                            @php $extraCount = $entryCount - $maxVisibleChips; @endphp
                                            <button
                                                type="button"
                                                class="ui-arrival-day__more ui-focus-ring ui-tabular-nums"
                                                data-arrival-day-more="{{ $key }}"
                                                aria-label="{{ __('arrival_schedule.calendar.more_aria', ['count' => $extraCount, 'date' => $fullDateText]) }}"
                                            >{{ __('arrival_schedule.calendar.more_chip', ['count' => $extraCount]) }}</button>
                                        @endif
                                    </td>
                                @endif
                            @endfor
                        </tr>
                    @endfor
                </tbody>
            </table>
        </div>

        <x-ui.splitter
            orientation="vertical"
            controls="arrivalDayInspector"
            :min="280"
            :max="560"
            :value="376"
            :label="__('arrival_schedule.calendar.resize_inspector')"
            class="ui-arrival-cal__splitter"
            data-arrival-cal-splitter
        />

        <aside
            id="arrivalDayInspector"
            class="ui-arrival-inspector"
            data-arrival-inspector
            aria-labelledby="arrivalInspectorTitle"
        >
            <header class="ui-arrival-inspector__head">
                <div class="ui-arrival-inspector__title-row">
                    <div class="ui-arrival-inspector__title-block">
                        <div class="ui-arrival-inspector__date-line">
                            <h3 id="arrivalInspectorTitle" class="ui-arrival-inspector__title" data-inspector-title>{{ $initialDayLabel }}</h3>
                            <span
                                class="ui-arrival-day__today"
                                data-inspector-today-badge
                                @if($initialSelectedDay !== $todayIso) hidden @endif
                            >{{ __('arrival_schedule.calendar.today') }}</span>
                        </div>
                        <p class="ui-arrival-inspector__summary ui-tabular-nums" data-inspector-summary>
                            @if(($initialDayCounts['total'] ?? 0) > 0)
                                {{ __('arrival_schedule.calendar.day_breakdown', ['shipments' => $initialDayCounts['shipments'], 'pos' => $initialDayCounts['pos']]) }}
                            @else
                                {{ __('arrival_schedule.calendar.day_total_zero') }}
                            @endif
                        </p>
                    </div>

                    <div class="ui-arrival-inspector__nav">
                        <x-ui.icon-button
                            icon="chevron-left"
                            variant="outline"
                            size="sm"
                            :label="__('arrival_schedule.calendar.prev_active_day')"
                            data-inspector-step="prev"
                            :aria-disabled="$prevActiveDay === null ? 'true' : 'false'"
                        />
                        <x-ui.icon-button
                            icon="chevron-right"
                            variant="outline"
                            size="sm"
                            :label="__('arrival_schedule.calendar.next_active_day')"
                            data-inspector-step="next"
                            :aria-disabled="$nextActiveDay === null ? 'true' : 'false'"
                        />
                    </div>
                </div>

                <div class="ui-arrival-inspector__filter-notice" data-inspector-filter-notice hidden>
                    <span data-inspector-filter-notice-text></span>
                    <button type="button" class="ui-arrival-inspector__reset-link ui-focus-ring" data-inspector-show-all>
                        {{ __('arrival_schedule.calendar.show_all_day') }}
                    </button>
                </div>

                <div class="ui-arrival-inspector__holidays" data-inspector-holidays @if($initialDayHolidays->isEmpty()) hidden @endif>
                    @foreach($initialDayHolidays as $holiday)
                        <p class="ui-arrival-inspector__holiday">
                            <x-ui.icon name="calendar-off" size="xs" aria-hidden="true" />
                            <span>{{ __($holiday->is_closed ? 'arrival_schedule.calendar.closed' : 'arrival_schedule.calendar.holiday', ['name' => $holiday->name]) }}</span>
                        </p>
                    @endforeach
                </div>

                <div
                    class="ui-arrival-inspector__search-wrap"
                    data-inspector-search-wrap
                    @if(($initialDayCounts['total'] ?? 0) < 5) hidden @endif
                >
                    <label for="arrivalInspectorSearch" class="tw:sr-only">{{ __('arrival_schedule.calendar.search_day_label') }}</label>
                    <x-ui.icon name="search" size="xs" class="ui-arrival-inspector__search-icon" aria-hidden="true" />
                    <input
                        id="arrivalInspectorSearch"
                        type="search"
                        class="ui-input ui-input--sm ui-arrival-inspector__search"
                        placeholder="{{ __($portal === 'purchasing' ? 'arrival_schedule.calendar.search_day_placeholder' : 'arrival_schedule.calendar.search_day_placeholder_supplier') }}"
                        autocomplete="off"
                        data-inspector-search
                    >
                    <button
                        type="button"
                        class="ui-arrival-inspector__search-clear ui-focus-ring"
                        data-inspector-search-clear
                        aria-label="{{ __('arrival_schedule.calendar.clear_search') }}"
                        hidden
                    >
                        <x-ui.icon name="x" size="xs" aria-hidden="true" />
                    </button>
                </div>
            </header>

            <div class="ui-arrival-inspector__body" data-inspector-body>
                @include('arrival-schedule._inspector_items')
            </div>
        </aside>
    </div>

    {{-- Medium-viewport slide-over Day Inspector drawer (opened via AdasiModal when inline-size is 48rem..67.99rem) --}}
    <dialog
        id="arrivalDayDrawer"
        class="ui-native-dialog ui-arrival-drawer"
        data-ui-drawer
        data-arrival-inspector-drawer
        closedby="any"
        aria-labelledby="arrivalDrawerTitle"
    >
        <div class="ui-arrival-drawer__panel">
            <header class="ui-arrival-inspector__head ui-arrival-drawer__head">
                <div class="ui-arrival-inspector__title-row">
                    <div class="ui-arrival-inspector__title-block">
                        <div class="ui-arrival-inspector__date-line">
                            <h2 id="arrivalDrawerTitle" class="ui-arrival-inspector__title" data-inspector-title>{{ $initialDayLabel }}</h2>
                            <span class="ui-arrival-day__today" data-inspector-today-badge hidden>{{ __('arrival_schedule.calendar.today') }}</span>
                        </div>
                        <p class="ui-arrival-inspector__summary ui-tabular-nums" data-inspector-summary></p>
                    </div>
                    <div class="ui-arrival-inspector__nav">
                        <x-ui.icon-button
                            icon="chevron-left"
                            variant="outline"
                            size="sm"
                            :label="__('arrival_schedule.calendar.prev_active_day')"
                            data-inspector-step="prev"
                            aria-disabled="true"
                        />
                        <x-ui.icon-button
                            icon="chevron-right"
                            variant="outline"
                            size="sm"
                            :label="__('arrival_schedule.calendar.next_active_day')"
                            data-inspector-step="next"
                            aria-disabled="true"
                        />
                        <x-ui.icon-button
                            icon="x"
                            variant="ghost"
                            size="sm"
                            :label="__('arrival_schedule.calendar.close_inspector')"
                            data-ui-modal-close="#arrivalDayDrawer"
                        />
                    </div>
                </div>

                <div class="ui-arrival-inspector__filter-notice" data-inspector-filter-notice hidden>
                    <span data-inspector-filter-notice-text></span>
                    <button type="button" class="ui-arrival-inspector__reset-link ui-focus-ring" data-inspector-show-all>
                        {{ __('arrival_schedule.calendar.show_all_day') }}
                    </button>
                </div>

                <div class="ui-arrival-inspector__holidays" data-inspector-holidays hidden></div>

                <div class="ui-arrival-inspector__search-wrap" data-inspector-search-wrap hidden>
                    <label for="arrivalDrawerSearch" class="tw:sr-only">{{ __('arrival_schedule.calendar.search_day_label') }}</label>
                    <x-ui.icon name="search" size="xs" class="ui-arrival-inspector__search-icon" aria-hidden="true" />
                    <input
                        id="arrivalDrawerSearch"
                        type="search"
                        class="ui-input ui-input--sm ui-arrival-inspector__search"
                        placeholder="{{ __($portal === 'purchasing' ? 'arrival_schedule.calendar.search_day_placeholder' : 'arrival_schedule.calendar.search_day_placeholder_supplier') }}"
                        autocomplete="off"
                        data-inspector-search
                    >
                    <button
                        type="button"
                        class="ui-arrival-inspector__search-clear ui-focus-ring"
                        data-inspector-search-clear
                        aria-label="{{ __('arrival_schedule.calendar.clear_search') }}"
                        hidden
                    >
                        <x-ui.icon name="x" size="xs" aria-hidden="true" />
                    </button>
                </div>
            </header>

            <div class="ui-arrival-inspector__body" data-inspector-body></div>
        </div>
    </dialog>

    {{-- Undated Open POs Dialog (triggered from toolbar button) --}}
    <dialog
        id="arrivalUndatedDialog"
        class="ui-native-dialog ui-infor-dialog ui-arrival-undated-dialog"
        closedby="any"
        aria-labelledby="arrivalUndatedTitle"
        data-without-estimate
    >
        <div class="modal-dialog modal-dialog-scrollable modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 id="arrivalUndatedTitle" class="modal-title tw:m-0 tw:text-ui-base tw:font-bold">
                        {{ __('arrival_schedule.calendar.without_estimate', ['count' => $undatedTotal]) }}
                    </h2>
                    <x-ui.icon-button
                        icon="x"
                        variant="ghost"
                        size="sm"
                        :label="__('common.dialog.close')"
                        data-ui-modal-close="#arrivalUndatedDialog"
                    />
                </div>

                <div class="modal-body ui-arrival-undated-dialog__body">
                    @if($undatedTotal === 0)
                        <p class="ui-arrival__note">{{ __('arrival_schedule.calendar.without_estimate_none') }}</p>
                    @else
                        @if($undatedRecords->count() > 5)
                            <div class="ui-arrival-undated-dialog__search-wrap">
                                <label for="arrivalUndatedSearch" class="tw:sr-only">{{ __('arrival_schedule.calendar.without_estimate_search') }}</label>
                                <x-ui.icon name="search" size="xs" class="ui-arrival-inspector__search-icon" aria-hidden="true" />
                                <input
                                    id="arrivalUndatedSearch"
                                    type="search"
                                    class="ui-input ui-input--sm ui-arrival-inspector__search"
                                    placeholder="{{ __($portal === 'purchasing' ? 'arrival_schedule.calendar.without_estimate_search_placeholder' : 'arrival_schedule.calendar.without_estimate_search_placeholder_supplier') }}"
                                    autocomplete="off"
                                    data-undated-search
                                >
                            </div>
                        @endif

                        <ul class="ui-arrival-undated__list" data-undated-list>
                            @foreach($undatedRecords as $order)
                                @php
                                    $undatedSupplier = $portal === 'purchasing'
                                        ? ($order->supplier?->supplier?->company_name ?: ($order->supplier?->name ?: '-'))
                                        : '';
                                @endphp
                                <li
                                    class="ui-arrival-undated__item"
                                    data-undated-item
                                    data-undated-haystack="{{ mb_strtolower($order->po_number.' '.$undatedSupplier) }}"
                                >
                                    <a
                                        href="{{ route($portal.'.purchase-orders.show', $order) }}"
                                        class="ui-arrival-card__number ui-focus-ring ui-tabular-nums"
                                        data-number="{{ $order->po_number }}"
                                    >{{ $order->po_number }}</a>
                                    @if($portal === 'purchasing')
                                        <span class="ui-arrival-card__supplier">{{ $undatedSupplier }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>

                        <p class="ui-arrival__note" data-undated-empty-search hidden>
                            {{ __('arrival_schedule.calendar.without_estimate_empty_search') }}
                        </p>

                        @if($undatedTotal > $undatedRecords->count())
                            <p class="ui-arrival__note">{{ __('arrival_schedule.board.showing', ['shown' => $undatedRecords->count(), 'total' => $undatedTotal]) }}</p>
                        @endif
                    @endif
                </div>

                <footer class="ui-infor-dialog__statusbar ui-arrival-undated-dialog__footer">
                    <span class="ui-tabular-nums" data-undated-status data-undated-total="{{ $undatedTotal }}">
                        {{ __('arrival_schedule.calendar.without_estimate_status', ['shown' => $undatedRecords->count(), 'total' => $undatedTotal]) }}
                    </span>
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close="#arrivalUndatedDialog">
                        {{ __('common.dialog.close') }}
                    </x-ui.button>
                </footer>
            </div>
        </div>
    </dialog>

    {{-- Hidden SSR Lucide icon bank cloned via cloneNode(true) in JS (zero innerHTML, survives ServerTabs sanitize) --}}
    <div hidden aria-hidden="true" data-arrival-icon-bank>
        <span data-icon-key="po_estimate"><x-ui.icon name="receipt" size="xs" aria-hidden="true" /></span>
        <span data-icon-key="po_arrival"><x-ui.icon name="circle-check" size="xs" aria-hidden="true" /></span>
        <span data-icon-key="shipment_estimate"><x-ui.icon name="ship" size="xs" aria-hidden="true" /></span>
        <span data-icon-key="shipment_arrival"><x-ui.icon name="package-check" size="xs" aria-hidden="true" /></span>
        <span data-icon-key="holiday"><x-ui.icon name="calendar-off" size="xs" aria-hidden="true" /></span>
        <span data-icon-key="info"><x-ui.icon name="info" size="xs" aria-hidden="true" /></span>
        <span data-icon-key="arrow_right"><x-ui.icon name="arrow-right" size="xs" aria-hidden="true" /></span>
    </div>

    <script type="application/json" data-arrival-calendar-data>{!! json_encode($calendarPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}' !!}</script>

    <div class="tw:sr-only" aria-live="polite" aria-atomic="true" data-arrival-live></div>
</div>
