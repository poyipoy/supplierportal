{{-- Move the quotation deadline later (or give an older requisition its first one). --}}
@php
    $current = $pr->quotation_deadline_at;
    $title = __($current ? 'purchasing.deadline.extend' : 'purchasing.deadline.set');
    $zone = \App\Support\BusinessTime::label();
    $returnUrl = is_string(request('return_url')) ? request('return_url') : '';
    $oldReason = old('deadline_reason');
    $oldReason = is_string($oldReason) ? $oldReason : '';
    $hasDeadlineError = $errors->hasAny(['deadline_date', 'deadline_time', 'deadline_reason']);
@endphp
<dialog
    class="ui-native-dialog ui-infor-dialog ui-density-modal"
    id="extendDeadlineDialog"
    aria-labelledby="extendDeadlineTitle"
    aria-describedby="extendDeadlineHint"
    closedby="any"
    data-quotation-deadline-dialog
    data-reopen-on-load="{{ $hasDeadlineError ? 'true' : 'false' }}"
>
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form
            method="POST"
            action="{{ route('purchasing.requisitions.deadline.extend', $pr) }}"
            class="modal-content"
            data-async-submit
            data-async-files-hint="false"
        >
            @csrf
            {{-- The deadline this page showed; the server refuses the change if it moved meanwhile. --}}
            <input type="hidden" name="seen_deadline" value="{{ $current?->getTimestamp() }}">
            <input type="hidden" name="return_url" value="{{ $returnUrl }}">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 id="extendDeadlineTitle" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">{{ $title }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('purchasing.copy.close')" data-ui-modal-close />
            </div>
            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <span class="ui-ag-command__label tw:font-bold">{{ __('purchasing.deadline.save') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('purchasing.copy.cancel') }}</span>
                    </button>
                </div>
            </div>
            <p id="extendDeadlineHint" class="ui-infor-dialog__help">{{ __('purchasing.deadline.dialog_hint') }}</p>
            <div class="modal-body tw:space-y-4">
                <div class="ui-infor-dialog__fields">
                    <label for="extendDeadlineDate" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __('purchasing.deadline.new_date') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.date-picker
                            name="deadline_date"
                            id="extendDeadlineDate"
                            :label="__('purchasing.deadline.new_date')"
                            label-class="tw:sr-only"
                            :min="\App\Support\BusinessTime::today()->toDateString()"
                            size="sm"
                            required
                        />
                    </div>

                    <label for="extendDeadlineTime" class="ui-infor-dialog__label">{{ __('purchasing.deadline.new_time', ['zone' => $zone]) }}</label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.time-picker
                            name="deadline_time"
                            id="extendDeadlineTime"
                            size="sm"
                            :compact-hint="true"
                            :helper="__('procurement.deadline.help', ['default' => \App\Support\Procurement\QuotationDeadline::DEFAULT_TIME, 'zone' => $zone])"
                        />
                    </div>

                    <label for="extendDeadlineReason" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __('purchasing.deadline.reason') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <textarea
                            id="extendDeadlineReason"
                            name="deadline_reason"
                            rows="3"
                            maxlength="500"
                            required
                            class="ui-textarea"
                            @error('deadline_reason') aria-invalid="true" aria-describedby="extendDeadlineReasonError" @enderror
                        >{{ $oldReason }}</textarea>
                        @error('deadline_reason')
                            <p id="extendDeadlineReasonError" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </div>
            <div class="ui-infor-dialog__statusbar">
                <span class="ui-tabular-nums">{{ $pr->pr_number ?? __('purchasing.copy.draft') }}</span>
                <span class="ui-tabular-nums">{{ $zone }}</span>
            </div>
        </form>
    </div>
</dialog>
