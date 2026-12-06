@php
    $voucher = $claim->paymentVoucher;
    $voucherNumber = $voucher?->voucher_number ?? '-';
    $claimBank = $claim->resolvedBankDetails();
    $departmentName = $claim->resolvedDepartmentName() ?? '-';
    $reopenRejectModal = $errors->deptHeadReject->any();
    $reopenApproveModal = $errors->deptHeadApprove->any();
@endphp

{{-- Native Dialog: Approve Confirmation --}}
<dialog class="ui-native-dialog ui-density-modal" id="deptHeadApproveModal" aria-labelledby="deptHeadApproveTitle" closedby="any"@if($reopenApproveModal) data-reopen-on-load="true"@endif>
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route('dept-head.approvals.approve', $claim) }}" data-async-submit>
            @csrf
            <input type="hidden" name="return_to" value="{{ $returnTo ?? 'dept_head' }}">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 id="deptHeadApproveTitle" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('ga.dept_head.modals.approve_title') }}</h2>
                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                </div>
                <div class="modal-body tw:space-y-4 tw:text-ui-xs">
                    <p class="tw:m-0 tw:text-on-surface">
                        {{ __('ga.dept_head.modals.approve_consequence', ['voucher' => $voucherNumber, 'claim' => $claim->claim_number]) }}
                    </p>

                    <dl class="tw:m-0 tw:grid tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3">
                        <div class="tw:flex tw:justify-between tw:gap-2">
                            <dt class="tw:text-on-surface-variant">{{ __('ga.labels.employee_payee') }}</dt>
                            <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ $claim->employee?->name }} ({{ $departmentName }})</dd>
                        </div>
                        <div class="tw:flex tw:justify-between tw:gap-2">
                            <dt class="tw:text-on-surface-variant">{{ __('ga.advance.amount') }}</dt>
                            <dd class="tw:m-0 ui-tabular-nums tw:font-bold tw:text-primary">Rp {{ $regionalFormatter->money($claim->amount, 2) }}</dd>
                        </div>
                        <div class="tw:flex tw:justify-between tw:gap-2">
                            <dt class="tw:text-on-surface-variant">{{ __('ga.verification.bank_destination') }}</dt>
                            <dd class="tw:m-0 ui-tabular-nums tw:text-on-surface">{{ $claimBank['bank_name'] }} · {{ $claimBank['account_number'] }}</dd>
                        </div>
                    </dl>

                    <div>
                        <label for="dh-approve-notes" class="ui-label tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.dept_head.modals.approve_notes_label') }}</label>
                        <textarea
                            id="dh-approve-notes"
                            name="notes"
                            rows="2"
                            maxlength="1000"
                            class="ui-textarea @error('notes', 'deptHeadApprove') is-invalid @enderror"
                            placeholder="{{ __('ga.dept_head.modals.approve_notes_placeholder') }}"
                            @error('notes', 'deptHeadApprove') aria-describedby="dh-approve-notes-error" aria-invalid="true" @enderror
                        >{{ $reopenApproveModal ? old('notes') : '' }}</textarea>
                        @error('notes', 'deptHeadApprove')
                            <p id="dh-approve-notes-error" class="ui-field-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    @error('maker_checker', 'deptHeadApprove')
                        <p class="ui-field-error" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <div class="modal-footer tw:gap-2">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>
                        {{ __('ga.dept_head.actions.cancel') }}
                    </x-ui.button>
                    <x-ui.button type="submit" variant="primary" size="sm">
                        <x-slot:leading><x-ui.icon name="check-circle" size="sm" /></x-slot:leading>
                        {{ __('ga.dept_head.actions.confirm_approve') }}
                    </x-ui.button>
                </div>
            </div>
        </form>
    </div>
</dialog>

{{-- Native Dialog: Reject & Void Confirmation --}}
<dialog class="ui-native-dialog ui-density-modal" id="deptHeadRejectModal" aria-labelledby="deptHeadRejectTitle" closedby="any"@if($reopenRejectModal) data-reopen-on-load="true"@endif>
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route('dept-head.approvals.reject', $claim) }}" data-async-submit>
            @csrf
            <input type="hidden" name="return_to" value="{{ $returnTo ?? 'dept_head' }}">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 id="deptHeadRejectTitle" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('ga.dept_head.modals.reject_title') }}</h2>
                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                </div>
                <div class="modal-body tw:space-y-4 tw:text-ui-xs">
                    <x-ui.alert tone="error">
                        {{ __('ga.dept_head.modals.reject_consequence', ['claim' => $claim->claim_number, 'voucher' => $voucherNumber]) }}
                    </x-ui.alert>

                    <div>
                        <label for="dh-reject-reason" class="ui-label tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('ga.dept_head.modals.reject_reason_label') }}
                            <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                        </label>
                        <textarea
                            id="dh-reject-reason"
                            name="reason"
                            rows="3"
                            maxlength="1000"
                            required
                            class="ui-textarea @error('reason', 'deptHeadReject') is-invalid @enderror"
                            placeholder="{{ __('ga.dept_head.modals.reject_reason_placeholder') }}"
                            aria-describedby="dh-reject-reason-help @error('reason', 'deptHeadReject') dh-reject-reason-error @enderror"
                            @error('reason', 'deptHeadReject') aria-invalid="true" @enderror
                        >{{ $reopenRejectModal ? old('reason') : '' }}</textarea>
                        <p id="dh-reject-reason-help" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.dept_head.modals.reject_reason_help') }}</p>
                        @error('reason', 'deptHeadReject')
                            <p id="dh-reject-reason-error" class="ui-field-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    @error('maker_checker', 'deptHeadReject')
                        <p class="ui-field-error" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <div class="modal-footer tw:gap-2">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>
                        {{ __('ga.dept_head.actions.cancel') }}
                    </x-ui.button>
                    <x-ui.button type="submit" variant="danger" size="sm">
                        <x-slot:leading><x-ui.icon name="x-circle" size="sm" /></x-slot:leading>
                        {{ __('ga.dept_head.actions.confirm_reject') }}
                    </x-ui.button>
                </div>
            </div>
        </form>
    </div>
</dialog>

@if($reopenApproveModal || $reopenRejectModal)
    @push('scripts')
        <script>
            (function () {
                const selector = @json($reopenRejectModal ? '#deptHeadRejectModal' : '#deptHeadApproveModal');
                const openModal = function () {
                    const dialog = document.querySelector(selector);
                    if (!dialog) return;
                    if (window.AdasiModal && typeof window.AdasiModal.getOrCreateInstance === 'function') {
                        window.AdasiModal.getOrCreateInstance(dialog)?.show();
                    } else if (typeof dialog.showModal === 'function' && !dialog.open) {
                        dialog.showModal();
                    }
                };
                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', openModal, { once: true });
                } else {
                    openModal();
                }
            })();
        </script>
    @endpush
@endif
