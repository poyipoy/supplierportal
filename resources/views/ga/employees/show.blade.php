@extends('layouts.app')
@section('title', __('ga.bank_accounts.page_title', ['name' => $employee->name]))
@section('page-title', __('navigation.employee_bank_accounts'))

@php
    $resolvedPrefix = $routePrefix ?? 'ga.employees';
    $bankAccounts = $employee->bankAccounts;
    $isAddBankOld = old('_bank_modal') === 'add';
    $departmentLabel = $employee->departmentRef?->name ?? $employee->department;
    $topTabs = [['id' => 'emp-record', 'label' => __('ga.labels.employee')]];
    $bottomTabs = [['id' => 'emp-bank-accounts', 'label' => __('ga.bank_accounts.list_title'), 'count' => $bankAccounts->count()]];
@endphp

@section('content')
<x-ui.record-workspace
    id="employee-ws"
    storage-key="ga.employee"
    :top-tabs="$topTabs"
    top-active="emp-record"
    :bottom-tabs="$bottomTabs"
    bottom-active="emp-bank-accounts"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="$employee->name"
            :description="__('ga.bank_accounts.page_description', ['department' => $departmentLabel])"
            :eyebrow="__('navigation.employee_master')"
            :record-nav="$recordNav ?? null"
            menu-id="employee-detail-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="$employee->is_active ? 'success' : 'neutral'" size="md">
                    {{ __($employee->is_active ? 'ga.employee_status.active' : 'ga.employee_status.inactive') }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="route($resolvedPrefix.'.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('ga.bank_accounts.back_master') }}</span>
                </x-ui.button>
                <x-ui.button type="button" variant="primary" size="sm" data-ui-modal-open="#addBankAccountModal">
                    <x-ui.icon name="plus" size="sm" />
                    <span>{{ __('ga.bank_accounts.add_button') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    <x-ui.record-pane id="emp-record" :active="true">
        @if(session('success'))
            <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
        @endif

        @if(session('error'))
            <x-ui.alert tone="error">{{ session('error') }}</x-ui.alert>
        @endif

        @if($errors->any())
            <x-ui.alert tone="error" :title="__('js.async_form.errors_title')">
                <ul class="tw:m-0 tw:ps-4 tw:grid tw:gap-1 tw:text-ui-xs">
                    @foreach($errors->all() as $err)
                        <li>{{ $err }}</li>
                    @endforeach
                </ul>
            </x-ui.alert>
        @endif

        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('ga.labels.employee_name')" :value="$employee->name" />
                <x-ui.record-field :label="__('ga.upd.npk')" :value="$employee->npk" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.labels.department')" :value="$departmentLabel" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('local_invoice.labels.status')">
                    <x-ui.status-chip :tone="$employee->is_active ? 'success' : 'neutral'">{{ __($employee->is_active ? 'ga.employee_status.active' : 'ga.employee_status.inactive') }}</x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('ga.account.column_header')">
                    @if($employee->user)
                        <span class="tw:font-semibold tw:block">{{ $employee->user->email }}</span>
                        <span class="tw:text-on-surface-variant">{{ strtoupper($employee->user->role) }}</span>
                    @else
                        <span class="tw:text-on-surface-variant">{{ __('ga.account.not_linked') }}</span>
                    @endif
                </x-ui.record-field>
                <x-ui.record-field :label="__('ga.bank_accounts.active_count_label')" :value="__('ga.bank_accounts.active_count_value', ['active' => $activeBankCount, 'total' => $bankAccounts->count()])" :numeric="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-slot:bottom>
        <x-ui.record-pane id="emp-bank-accounts" :active="true">
    <x-ui.data-table
        :title="__('ga.bank_accounts.list_title')"
        :description="__('ga.bank_accounts.list_description')"
    >
        <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full">
            <thead>
                <tr>
                    <th scope="col">{{ __('common.labels_review.bank') }}</th>
                    <th scope="col">{{ __('ga.detail.bank_number') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.account_name') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.status') }}</th>
                    <th scope="col" class="tw:text-end tw:whitespace-nowrap">{{ __('local_invoice.labels.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($bankAccounts as $account)
                    @php
                        $isFrozen = ! empty($frozenAccountIds[(int) $account->id]);
                        $duplicateNames = $duplicateWarnings[$account->id] ?? [];
                        $canDeactivate = $account->is_active && ! $account->is_primary && ! $isFrozen && (! $employee->is_active || $activeBankCount > 1);
                        $deactivateReason = null;
                        if ($account->is_active && ! $canDeactivate) {
                            if ($account->is_primary) {
                                $deactivateReason = __('ga.bank_accounts.cannot_deactivate_primary');
                            } elseif ($isFrozen) {
                                $deactivateReason = __('finance_controls.bank_frozen');
                            } else {
                                $deactivateReason = __('ga.bank_accounts.cannot_deactivate_last');
                            }
                        }
                    @endphp
                    <tr>
                        <td>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                                <span class="tw:inline-flex tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-bold {{ $account->isBca() ? 'tw:bg-primary/10 tw:text-primary' : 'tw:bg-surface-container tw:text-on-surface' }}">
                                    {{ $account->bank_name }}
                                </span>
                                @if($account->is_primary)
                                    <x-ui.status-chip tone="info">{{ __('ga.bank_accounts.primary_badge') }}</x-ui.status-chip>
                                @endif
                            </div>
                            @if($account->label)
                                <span class="tw:block tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ $account->label }}</span>
                            @endif
                        </td>
                        <td>
                            <span class="ui-tabular-nums tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $account->account_number }}</span>
                            @if(! empty($duplicateNames))
                                <div class="tw:mt-1 tw:flex tw:items-start tw:gap-1.5 tw:text-warning tw:text-ui-xs" role="note">
                                    <x-ui.icon name="alert-triangle" size="xs" class="tw:shrink-0 tw:mt-0.5" />
                                    <span>{{ __('ga.bank_accounts.shared_warning', ['names' => implode(', ', $duplicateNames)]) }}</span>
                                </div>
                            @endif
                        </td>
                        <td class="tw:text-on-surface">{{ $account->account_holder_name }}</td>
                        <td>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                                <x-ui.status-chip :tone="$account->is_active ? 'success' : 'neutral'">
                                    {{ __($account->is_active ? 'ga.employee_status.active' : 'ga.employee_status.inactive') }}
                                </x-ui.status-chip>
                                @if($isFrozen)
                                    <x-ui.status-chip tone="warning">{{ __('ga.bank_accounts.frozen_badge') }}</x-ui.status-chip>
                                @endif
                            </div>
                            @if($isFrozen)
                                <p id="bank-frozen-note-{{ $account->id }}" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">
                                    {{ __('ga.bank_accounts.frozen_hint') }}
                                </p>
                            @endif
                        </td>
                        <td class="tw:text-end tw:whitespace-nowrap">
                            <div class="tw:inline-flex tw:flex-wrap tw:items-center tw:justify-end tw:gap-1.5">
                                @if(! $isFrozen)
                                    <button
                                        type="button"
                                        class="ui-data-action ui-data-action--primary ui-motion ui-focus-ring tw:gap-1.5 tw:active:scale-[0.98]"
                                        data-ui-modal-open="#editBankAccountModal-{{ $account->id }}"
                                        aria-label="{{ __('ga.bank_accounts.edit_aria', ['bank' => $account->bank_name, 'account' => $account->account_number]) }}"
                                    >
                                        <x-ui.icon name="pencil" size="sm" class="tw:shrink-0" />
                                        <span>{{ __('common.final_copy.edit') }}</span>
                                    </button>
                                @else
                                    <button
                                        type="button"
                                        class="ui-data-action ui-data-action--neutral tw:opacity-60 tw:cursor-not-allowed tw:gap-1.5"
                                        disabled
                                        aria-describedby="bank-frozen-note-{{ $account->id }}"
                                    >
                                        <x-ui.icon name="lock" size="sm" class="tw:shrink-0" />
                                        <span>{{ __('ga.bank_accounts.locked_label') }}</span>
                                    </button>
                                @endif

                                @if($account->is_active && ! $account->is_primary)
                                    <form
                                        method="POST"
                                        action="{{ route($resolvedPrefix.'.bank-accounts.set-primary', [$employee, $account]) }}"
                                        class="tw:inline"
                                        data-track-unsaved="false"
                                    >
                                        @csrf
                                        <button
                                            type="submit"
                                            class="ui-data-action ui-data-action--neutral ui-motion ui-focus-ring tw:gap-1.5 tw:active:scale-[0.98]"
                                            aria-label="{{ __('ga.bank_accounts.set_primary_aria', ['bank' => $account->bank_name, 'account' => $account->account_number]) }}"
                                        >
                                            <x-ui.icon name="star" size="sm" class="tw:shrink-0" />
                                            <span>{{ __('ga.bank_accounts.set_primary') }}</span>
                                        </button>
                                    </form>
                                @endif

                                @if($account->is_active)
                                    @if($canDeactivate)
                                        <form
                                            method="POST"
                                            action="{{ route($resolvedPrefix.'.bank-accounts.toggle-status', [$employee, $account]) }}"
                                            class="tw:inline"
                                            data-track-unsaved="false"
                                        >
                                            @csrf
                                            <input type="hidden" name="target_active" value="0">
                                            <button
                                                type="submit"
                                                class="ui-data-action ui-data-action--danger ui-motion ui-focus-ring tw:gap-1.5 tw:active:scale-[0.98]"
                                                aria-label="{{ __('ga.bank_accounts.deactivate_aria', ['bank' => $account->bank_name, 'account' => $account->account_number]) }}"
                                                data-bank-toggle-confirm
                                                data-confirm-danger="1"
                                                data-confirm-title="{{ __('ga.bank_accounts.deactivate_title') }}"
                                                data-confirm-text="{{ __('ga.bank_accounts.deactivate_help', ['bank' => $account->bank_name, 'account' => $account->account_number]) }}"
                                                data-confirm-label="{{ __('ga.employee_action.deactivate') }}"
                                                data-confirm-cancel="{{ __('common.actions.cancel') }}"
                                            >
                                                <x-ui.icon name="ban" size="sm" class="tw:shrink-0" />
                                                <span>{{ __('ga.employee_action.deactivate') }}</span>
                                            </button>
                                        </form>
                                    @else
                                        <span class="tw:sr-only" id="bank-deactivate-reason-{{ $account->id }}">{{ $deactivateReason }}</span>
                                        <button
                                            type="button"
                                            class="ui-data-action ui-data-action--neutral tw:opacity-60 tw:cursor-not-allowed tw:gap-1.5"
                                            disabled
                                            title="{{ $deactivateReason }}"
                                            aria-describedby="bank-deactivate-reason-{{ $account->id }}"
                                        >
                                            <x-ui.icon name="ban" size="sm" class="tw:shrink-0" />
                                            <span>{{ __('ga.employee_action.deactivate') }}</span>
                                        </button>
                                    @endif
                                @else
                                    <form
                                        method="POST"
                                        action="{{ route($resolvedPrefix.'.bank-accounts.toggle-status', [$employee, $account]) }}"
                                        class="tw:inline"
                                        data-track-unsaved="false"
                                    >
                                        @csrf
                                        <input type="hidden" name="target_active" value="1">
                                        <button
                                            type="submit"
                                            class="ui-data-action ui-data-action--success ui-motion ui-focus-ring tw:gap-1.5 tw:active:scale-[0.98]"
                                            aria-label="{{ __('ga.bank_accounts.activate_aria', ['bank' => $account->bank_name, 'account' => $account->account_number]) }}"
                                        >
                                            <x-ui.icon name="check-circle" size="sm" class="tw:shrink-0" />
                                            <span>{{ __('ga.employee_action.activate') }}</span>
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="tw:text-center tw:py-8 tw:text-on-surface-variant">
                            {{ __('ga.bank_accounts.empty') }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </x-ui.data-table>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>

{{-- Edit Bank Account Modals (non-frozen accounts only) --}}
@foreach($bankAccounts as $account)
    @continue(! empty($frozenAccountIds[(int) $account->id]))
    @php
        $isEditOld = old('_bank_modal') === 'edit_'.$account->id;
        $editBankVal = $isEditOld ? old('bank_name', $account->bank_name) : $account->bank_name;
        $editAccVal = $isEditOld ? old('account_number', $account->account_number) : $account->account_number;
        $editHolderVal = $isEditOld ? old('account_holder_name', $account->account_holder_name) : $account->account_holder_name;
        $editLabelVal = $isEditOld ? old('label', $account->label) : $account->label;
    @endphp
    <dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="editBankAccountModal-{{ $account->id }}" aria-labelledby="editBankAccountModalTitle-{{ $account->id }}" closedby="any">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="POST" action="{{ route($resolvedPrefix.'.bank-accounts.update', [$employee, $account]) }}" class="modal-content">
                @csrf
                @method('PUT')
                <input type="hidden" name="_bank_modal" value="edit_{{ $account->id }}">
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 id="editBankAccountModalTitle-{{ $account->id }}" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('ga.bank_accounts.edit_modal_title') }}</h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
                </div>

                <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                    <div class="ui-infor-dialog__commands-group">
                        <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                            <span class="ui-ag-command__label tw:font-bold">{{ __('ga.bank_accounts.save_changes') }}</span>
                        </button>
                        <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                            <span class="ui-ag-command__label">{{ __('local_invoice.actions.cancel') }}</span>
                        </button>
                    </div>
                </div>

                <div class="modal-body tw:space-y-4">
                    <div class="ui-infor-dialog__fields">
                        <label for="bank_name_edit_acc_{{ $account->id }}" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('ga.review.bank') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                        <div class="ui-infor-dialog__control">
                            <x-ui.browse-field
                                entity="banks"
                                name="bank_name"
                                id="bank_name_edit_acc_{{ $account->id }}"
                                mode="text"
                                :value="$editBankVal"
                                :placeholder="__('ga.review.choose_bank')"
                                :required="true"
                            />
                        </div>

                        <label for="edit-bank-acc-{{ $account->id }}" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('ga.detail.bank_number') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                        <div class="ui-infor-dialog__control">
                            <input id="edit-bank-acc-{{ $account->id }}" type="text" inputmode="numeric" autocomplete="off" maxlength="50" name="account_number" class="ui-input ui-input--sm ui-tabular-nums" value="{{ $editAccVal }}" required>
                        </div>

                        <label for="edit-bank-holder-{{ $account->id }}" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('ga.review.account_holder') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                        <div class="ui-infor-dialog__control">
                            <input id="edit-bank-holder-{{ $account->id }}" type="text" maxlength="150" name="account_holder_name" class="ui-input ui-input--sm" value="{{ $editHolderVal }}" required>
                        </div>

                        <label for="edit-bank-label-{{ $account->id }}" class="ui-infor-dialog__label">{{ __('ga.bank_accounts.label_field') }}:</label>
                        <div class="ui-infor-dialog__control">
                            <input id="edit-bank-label-{{ $account->id }}" type="text" maxlength="60" name="label" class="ui-input ui-input--sm" value="{{ $editLabelVal }}" placeholder="{{ __('ga.bank_accounts.label_placeholder') }}">
                        </div>
                    </div>
                </div>

                <div class="ui-infor-dialog__statusbar">
                    <span>{{ __('ga.bank_accounts.edit_modal_title') }}</span>
                    <span>{{ $employee->name }}</span>
                </div>
            </form>
        </div>
    </dialog>
@endforeach

{{-- Add Bank Account Modal --}}
<dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="addBankAccountModal" aria-labelledby="addBankAccountModalTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route($resolvedPrefix.'.bank-accounts.store', $employee) }}" class="modal-content">
            @csrf
            <input type="hidden" name="_bank_modal" value="add">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 id="addBankAccountModalTitle" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('ga.bank_accounts.add_modal_title') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="plus" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold">{{ __('ga.bank_accounts.save_button') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('local_invoice.actions.cancel') }}</span>
                    </button>
                </div>
            </div>

            <div class="modal-body tw:space-y-4">
                <div class="ui-infor-dialog__fields">
                    <label for="bank_name_add_acc" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('ga.review.bank') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.browse-field
                            entity="banks"
                            name="bank_name"
                            id="bank_name_add_acc"
                            mode="text"
                            :value="$isAddBankOld ? old('bank_name', '') : ''"
                            :placeholder="__('ga.review.choose_bank')"
                            :required="true"
                        />
                    </div>

                    <label for="add-bank-acc" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('ga.detail.bank_number') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                    <div class="ui-infor-dialog__control">
                        <input id="add-bank-acc" type="text" inputmode="numeric" autocomplete="off" maxlength="50" name="account_number" value="{{ $isAddBankOld ? old('account_number') : '' }}" class="ui-input ui-input--sm ui-tabular-nums" required placeholder="{{ __('ga.detail.bank_number') }}">
                    </div>

                    <label for="add-bank-holder" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('ga.review.account_holder') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                    <div class="ui-infor-dialog__control">
                        <input id="add-bank-holder" type="text" maxlength="150" name="account_holder_name" value="{{ $isAddBankOld ? old('account_holder_name', $employee->name) : $employee->name }}" class="ui-input ui-input--sm" required placeholder="{{ __('local_invoice.labels.account_book') }}">
                    </div>

                    <label for="add-bank-label" class="ui-infor-dialog__label">{{ __('ga.bank_accounts.label_field') }}:</label>
                    <div class="ui-infor-dialog__control">
                        <input id="add-bank-label" type="text" maxlength="60" name="label" value="{{ $isAddBankOld ? old('label') : '' }}" class="ui-input ui-input--sm" placeholder="{{ __('ga.bank_accounts.label_placeholder') }}">
                    </div>

                    <span class="ui-infor-dialog__label"></span>
                    <div class="ui-infor-dialog__control">
                        <label class="tw:inline-flex tw:items-center tw:gap-2 tw:cursor-pointer tw:text-ui-xs">
                            <input type="checkbox" name="is_primary" value="1" class="ui-check" @checked($isAddBankOld ? old('is_primary') : $bankAccounts->isEmpty())>
                            <span class="tw:font-semibold tw:text-on-surface">{{ __('ga.bank_accounts.make_primary_option') }}</span>
                        </label>
                    </div>
                </div>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __('ga.bank_accounts.add_modal_title') }}</span>
                <span>{{ $employee->name }}</span>
            </div>
        </form>
    </div>
</dialog>

@once
@push('scripts')
<script>
    (function () {
        if (window.__adasiBankToggleBound) return;
        window.__adasiBankToggleBound = true;

        document.addEventListener('submit', async function (event) {
            const form = event.target;
            if (!(form instanceof HTMLFormElement)) return;
            const trigger = form.querySelector('[data-bank-toggle-confirm]');
            if (!(trigger instanceof HTMLElement)) return;
            if (form.dataset.confirmBypass === 'true') {
                delete form.dataset.confirmBypass;
                return;
            }
            event.preventDefault();
            event.stopImmediatePropagation();
            if (form.dataset.confirmPending === 'true') return;
            form.dataset.confirmPending = 'true';

            const title = trigger.dataset.confirmTitle || '';
            const text = trigger.dataset.confirmText || '';
            const confirmText = trigger.dataset.confirmLabel || undefined;
            const cancelText = trigger.dataset.confirmCancel || undefined;

            let confirmed = false;
            try {
                if (window.AdasiAlert && typeof window.AdasiAlert.confirmDanger === 'function') {
                    const result = await window.AdasiAlert.confirmDanger({ title, text, confirmText, cancelText });
                    confirmed = Boolean(result && result.isConfirmed);
                } else {
                    confirmed = window.confirm(text || title || 'Confirm?');
                }
            } finally {
                delete form.dataset.confirmPending;
            }

            if (confirmed) {
                form.dataset.confirmBypass = 'true';
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit(trigger);
                } else {
                    form.submit();
                }
            }
        }, true);
    })();
</script>
@endpush
@endonce
@endsection
