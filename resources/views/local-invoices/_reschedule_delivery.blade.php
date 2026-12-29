@php
    $closedDeliveryDates = config('business_calendar.delivery_enabled')
        ? app(\App\Support\BusinessCalendar::class)->closedDatesBetween(
            \App\Support\BusinessTime::today(),
            \App\Support\BusinessTime::today()->addMonthsNoOverflow(12),
        )
        : null;
    $currentDeliveryDate = $invoice->scheduled_physical_delivery_date;
@endphp
<dialog class="ui-native-dialog" id="rescheduleDeliveryModal" aria-labelledby="rescheduleDeliveryModalLabel" closedby="any">
    <div class="modal-dialog">
        <form method="POST" action="{{ route($routeName, $invoice) }}">
            @csrf
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="rescheduleDeliveryModalLabel">{{ __('local_invoice.reschedule.title') }}</h2>
                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                </div>
                <div class="modal-body">
                    <p class="tw:text-ui-sm tw:text-on-surface-variant tw:mb-3">
                        @if($currentDeliveryDate)
                            {{ __('local_invoice.reschedule.current', ['date' => $regionalFormatter->date($currentDeliveryDate, 'human')]) }}
                        @endif
                        {{ __($invoice->missed_delivery_count > 0 ? 'local_invoice.reschedule.last_chance' : 'local_invoice.reschedule.rule') }}
                    </p>
                    <x-ui.date-picker
                        id="reschedule_delivery_date"
                        name="scheduled_physical_delivery_date"
                        :label="__('local_invoice.reschedule.new_date')"
                        :value="old('scheduled_physical_delivery_date')"
                        :min="\App\Support\BusinessTime::today()->toDateString()"
                        :allowed-days-of-week="[3]"
                        :disabled-dates="$closedDeliveryDates"
                        allowed-days-message="{{ __('local_invoice.form.delivery_rule') }}"
                        required
                    />
                </div>
                <div class="modal-footer">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                    <x-ui.button type="submit" variant="primary" size="sm">{{ __('local_invoice.reschedule.save') }}</x-ui.button>
                </div>
            </div>
        </form>
    </div>
</dialog>
