@php
    $isPoRecovery = $recoveryKind === 'po';
    $recoveryId = $isPoRecovery ? 'restorePoModal' : 'restorePoGrModal';
    $recoveryBag = $errors->getBag($isPoRecovery ? 'restorePo' : 'restoreGr');
    $recoveryAction = $recoveryTarget ? route($routePrefix.($isPoRecovery ? '.restore' : '.goods-receipts.restore'), $recoveryTarget) : '';
    $hasRecoveryErrors = $recoveryBag->any() && $recoveryTarget;
@endphp
<dialog id="{{ $recoveryId }}" class="ui-native-dialog ui-infor-dialog local-po-gr-modal" aria-labelledby="{{ $recoveryId }}Title" closedby="any" data-recovery-modal data-recovery-reopen="{{ $hasRecoveryErrors ? '1' : '0' }}">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ $recoveryAction }}" class="modal-content">
            @csrf
            <input type="hidden" name="_recovery_kind" value="{{ $recoveryKind }}">
            <input type="hidden" name="_recovery_target" value="{{ $recoveryTarget?->hash }}">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="{{ $recoveryId }}Title">{{ __('local_procurement.recovery.'.$recoveryKind.'_title') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="rotate-ccw" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold">{{ __('local_procurement.recovery.submit') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('local_invoice.actions.cancel') }}</span>
                    </button>
                </div>
                <div class="ui-infor-dialog__commands-group">
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.help') }}"
                        aria-expanded="false"
                        aria-controls="{{ $recoveryId }}Help"
                        data-ui-tooltip="{{ __('table.toolbar.help') }}"
                        data-infor-help-toggle
                    >
                        <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                    </button>
                </div>
            </div>

            <p id="{{ $recoveryId }}Help" class="ui-infor-dialog__help" hidden>{{ __('local_procurement.recovery.'.$recoveryKind.'_help') }}</p>

            <div class="modal-body tw:space-y-4">
                <p class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface tw:break-all ui-tabular-nums" data-gr-modal-number>{{ $isPoRecovery ? $recoveryTarget?->po_number : $recoveryTarget?->gr_number }}</p>
                @if($recoveryBag->has('status') || $recoveryBag->has('supplier_id'))
                    <div role="alert" data-recovery-error class="tw:text-error tw:text-ui-xs tw:font-semibold">{{ $recoveryBag->first('status') ?: $recoveryBag->first('supplier_id') }}</div>
                @endif

                <div class="ui-infor-dialog__fields">
                    <label for="{{ $recoveryId }}Reason" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('local_procurement.recovery.reason') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control">
                        <textarea name="reason" id="{{ $recoveryId }}Reason" rows="3" maxlength="1000" required class="ui-textarea {{ $recoveryBag->has('reason') ? 'is-invalid' : '' }}" aria-describedby="{{ $recoveryId }}Hint{{ $recoveryBag->has('reason') ? ' '.$recoveryId.'ReasonError' : '' }}" @if($recoveryBag->has('reason')) aria-invalid="true" @endif>{{ $hasRecoveryErrors ? old('reason') : '' }}</textarea>
                        <p id="{{ $recoveryId }}Hint" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.recovery.reason_hint') }}</p>
                        @if($recoveryBag->has('reason'))<div id="{{ $recoveryId }}ReasonError" data-recovery-error class="ui-field-error">{{ $recoveryBag->first('reason') }}</div>@endif
                    </div>

                    <span class="ui-infor-dialog__label"></span>
                    <div class="ui-infor-dialog__control">
                        <div class="ui-check-group">
                            <input id="{{ $recoveryId }}Confirm" type="checkbox" name="business_document_valid" value="1" required class="ui-check {{ $recoveryBag->has('business_document_valid') ? 'is-invalid' : '' }}" @checked($hasRecoveryErrors && old('business_document_valid')) @if($recoveryBag->has('business_document_valid')) aria-invalid="true" aria-describedby="{{ $recoveryId }}ConfirmError" @endif>
                            <label class="ui-check-label tw:text-ui-xs" for="{{ $recoveryId }}Confirm">{{ __('local_procurement.recovery.confirm_business_document') }}</label>
                        </div>
                        @if($recoveryBag->has('business_document_valid'))<div id="{{ $recoveryId }}ConfirmError" data-recovery-error class="ui-field-error">{{ $recoveryBag->first('business_document_valid') }}</div>@endif
                    </div>
                </div>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __('local_procurement.recovery.'.$recoveryKind.'_title') }}</span>
                <span data-gr-modal-number class="ui-tabular-nums">{{ $isPoRecovery ? $recoveryTarget?->po_number : $recoveryTarget?->gr_number }}</span>
            </div>
        </form>
    </div>
</dialog>
