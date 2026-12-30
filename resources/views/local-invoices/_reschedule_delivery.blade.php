@php
    $closedDeliveryDates = config('business_calendar.delivery_enabled')
        ? app(\App\Support\BusinessCalendar::class)->closedDatesBetween(
            \App\Support\BusinessTime::today(),
            \App\Support\BusinessTime::today()->addMonthsNoOverflow(12),
        )
        : null;
    $currentDeliveryDate = $invoice->scheduled_physical_delivery_date;
@endphp
<dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="rescheduleDeliveryModal" aria-labelledby="rescheduleDeliveryModalLabel" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route($routeName, $invoice) }}" class="modal-content">
            @csrf
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="rescheduleDeliveryModalLabel">{{ __('local_invoice.reschedule.title') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
            </div>
            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="calendar" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold">{{ __('local_invoice.reschedule.save') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('local_invoice.actions.cancel') }}</span>
                    </button>
                </div>
            </div>
            <p class="ui-infor-dialog__help">
                @if($currentDeliveryDate)
                    {{ __('local_invoice.reschedule.current', ['date' => $regionalFormatter->date($currentDeliveryDate, 'human')]) }}
                @endif
                {{ __($invoice->missed_delivery_count > 0 ? 'local_invoice.reschedule.last_chance' : 'local_invoice.reschedule.rule') }}
            </p>
            <div class="modal-body">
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
            <div class="ui-infor-dialog__statusbar">
                <span class="ui-tabular-nums">{{ $invoice->invoice_number ?? '' }}</span>
                <span>{{ \App\Support\BusinessTime::label() }}</span>
            </div>
        </form>
    </div>
</dialog>
