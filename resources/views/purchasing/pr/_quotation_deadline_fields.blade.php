{{-- Quotation deadline: business-time date and time, optional on a draft. A copy never inherits one. --}}
@php
    $storedDeadline = request()->routeIs('purchasing.requisitions.edit') ? $pr?->quotation_deadline_at : null;
    $storedDeadline = $storedDeadline ? \App\Support\BusinessTime::toBusiness($storedDeadline) : null;
    // A stored day in the past stays in range, or the browser would refuse even a draft save.
    $earliest = min(\App\Support\BusinessTime::today()->toDateString(), $storedDeadline?->toDateString() ?? '9999-12-31');
    $zone = \App\Support\BusinessTime::label();
    $timeHelp = __('procurement.deadline.help', ['default' => \App\Support\Procurement\QuotationDeadline::DEFAULT_TIME, 'zone' => $zone]);
@endphp
@if($inforLayout ?? false)
    <div class="ui-infor-form__field-row ui-infor-form__field-row--top">
        <label for="quotation_deadline_date" class="ui-infor-form__field-label">{{ __('procurement.deadline.date') }}</label>
        <div class="tw:grid tw:gap-1">
            <div class="tw:flex tw:flex-wrap tw:items-start tw:gap-2">
                <div class="tw:min-w-[10.5rem] tw:flex-1 tw:max-w-[13rem]">
                    <x-ui.date-picker
                        name="quotation_deadline_date"
                        id="quotation_deadline_date"
                        :label="__('procurement.deadline.date')"
                        label-class="tw:sr-only"
                        :value="$storedDeadline?->format('Y-m-d')"
                        :min="$earliest"
                        size="sm"
                    />
                </div>
                <div class="tw:w-[7.5rem] tw:shrink-0">
                    <label for="quotation_deadline_time" class="tw:sr-only">{{ __('procurement.deadline.time', ['zone' => $zone]) }}</label>
                    <x-ui.time-picker
                        name="quotation_deadline_time"
                        id="quotation_deadline_time"
                        :value="$storedDeadline?->format('H:i')"
                        size="sm"
                        :compact-hint="true"
                        described-by="quotation_deadline_time_help"
                    />
                </div>
            </div>
            <p id="quotation_deadline_time_help" class="tw:m-0 tw:text-ui-xs tw:leading-snug tw:text-on-surface-variant">{{ $timeHelp }}</p>
        </div>
    </div>
@else
    <x-ui.date-picker
        name="quotation_deadline_date"
        id="quotation_deadline_date"
        :label="__('procurement.deadline.date')"
        :value="$storedDeadline?->format('Y-m-d')"
        :min="$earliest"
        :helper="__('procurement.deadline.draft_hint')"
    />
    <x-ui.time-picker
        name="quotation_deadline_time"
        id="quotation_deadline_time"
        :label="__('procurement.deadline.time', ['zone' => $zone])"
        :value="$storedDeadline?->format('H:i')"
        :helper="$timeHelp"
    />
@endif
