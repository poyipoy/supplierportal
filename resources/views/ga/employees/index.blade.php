@extends('layouts.app')
@section('title', __('ga.labels.master_page'))
@section('page-title', __('navigation.employee_master'))

@section('content')
@php
    use App\Services\Ga\EmployeeAccountService;

    $resolvedPrefix = $routePrefix ?? 'ga.employees';
    $isFinanceContext = $resolvedPrefix === 'finance.employees';
    $backHref = $isFinanceContext
        ? route('finance.payment-vouchers.index', ['tab' => 'claims'])
        : route('ga.dashboard');
    $backLabel = $isFinanceContext
        ? __('navigation.payment_vouchers')
        : __('common.labels_review.dashboard');
    $linkablePool = $allLinkableUsers ?? $availableUsers ?? collect();
    $canChangeDepartment = (bool) ($canEditDepartment ?? false);
    $activeDepartmentOptions = ($activeDepartments ?? collect())->map(static fn ($dept): array => [
        'value' => $dept->hash,
        'label' => $dept->name,
    ])->values()->all();
    $reopenEmployeeModalId = null;
    if ($errors->any()) {
        $oldEmpModal = (string) old('_employee_modal', '');
        if ($oldEmpModal === 'add') {
            $reopenEmployeeModalId = '#addEmployeeModal';
        } elseif (str_starts_with($oldEmpModal, 'edit_')) {
            $reopenEmployeeModalId = '#editEmployeeModal-'.substr($oldEmpModal, 5);
        }
    }

    $firstEmployeeForToggle = $employees->first();
@endphp

<div class="tw:grid tw:gap-4"@if($reopenEmployeeModalId) data-reopen-employee-modal="{{ $reopenEmployeeModalId }}"@endif>
    <x-ui.grid-page-title :title="__('ga.labels.master')" />

    @if(session('success'))
        <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
    @endif

    @if(session('error'))
        <x-ui.alert tone="error">{{ session('error') }}</x-ui.alert>
    @endif

    @if($errors->any())
        <x-ui.alert tone="error">
            <ul class="tw:m-0 tw:ps-4 tw:grid tw:gap-1 tw:text-ui-xs">
                @foreach($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </x-ui.alert>
    @endif

    <x-ui.ag-grid
        id="gaEmployeesGrid"
        :title="__('ga.labels.employee_register')"
        variant="index"
        table-key="ga.employees"
        drill-action="detail"
        :data-url="route($resolvedPrefix.'.grid-data')"
        :columns="$gridColumns"
        :initial-rows="$gridInitialRows"
        :initial-pagination="$gridInitialPagination"
        :initial-search="$initialSearch ?? ''"
        :initial-filters="$initialFilters ?? []"
        :scope-chips="$scopeChips ?? []"
        :page-size="$gridPageSize"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :empty-description="__('ga.empty.employees')"
        command-bar
        searchable
        search-name="search"
        :search-placeholder="__('ga.filters.employee_search')"
        :search-label="__('table.search.employees_label')"
    >
        <x-slot:create>
            <x-ui.grid-command
                create
                modal="#addEmployeeModal"
                :aria-label="__('table.toolbar.new').': '.__('ga.actions.add_employee')"
            />
        </x-slot:create>
        <x-slot:references>
            <x-ui.grid-command-item :href="$backHref" icon="arrow-left">{{ $backLabel }}</x-ui.grid-command-item>
        </x-slot:references>
        <x-slot:help>{{ __('ga.review.employee_help') }}</x-slot:help>
    </x-ui.ag-grid>

    {{-- Reusable accessible toggle-status form hydrated by AG Grid row actions across all pages --}}
    <form
        id="employeeToggleStatusForm"
        method="POST"
        action="{{ $firstEmployeeForToggle ? route($resolvedPrefix.'.toggle-status', $firstEmployeeForToggle) : '' }}"
        class="tw:hidden"
        data-track-unsaved="false"
    >
        @csrf
        <input type="hidden" id="employeeToggleTargetActive" name="target_active" value="{{ ($firstEmployeeForToggle?->is_active ?? true) ? '0' : '1' }}">
        <button
            type="submit"
            id="employeeToggleSubmitBtn"
            data-employee-toggle-confirm
            data-confirm-danger="{{ ($firstEmployeeForToggle?->is_active ?? true) ? '1' : '0' }}"
            data-confirm-title="{{ __(($firstEmployeeForToggle?->is_active ?? true) ? 'ga.closure.deactivate_title' : 'ga.closure.activate_title') }}"
            data-confirm-text="{{ __(($firstEmployeeForToggle?->is_active ?? true) ? 'ga.closure.deactivate_help' : 'ga.closure.activate_help', ['name' => $firstEmployeeForToggle?->name ?? '']) }}"
            data-confirm-label="{{ __(($firstEmployeeForToggle?->is_active ?? true) ? 'ga.closure.deactivate_confirm' : 'ga.closure.activate_confirm') }}"
            data-confirm-cancel="{{ __('common.actions.cancel') }}"
        >{{ __('ga.employee_action.deactivate') }}</button>
    </form>
</div>

{{-- Edit Employee Modals (SSR Page 1 rows + accessible validation reopen) --}}
@foreach($employees as $emp)
    @php
        $isEditModalOld = old('_employee_modal') === 'edit_'.$emp->id;
        $editNameVal = $isEditModalOld ? old('name', $emp->name) : $emp->name;
        $editNpkVal = $isEditModalOld ? old('npk', $emp->npk) : $emp->npk;
        $currentDeptHash = $emp->departmentRef?->hash ?? '';
        $editDeptVal = $isEditModalOld ? (string) old('department_id', $currentDeptHash) : $currentDeptHash;
        $editDeptOptions = $activeDepartmentOptions;
        if ($emp->departmentRef && ! $emp->departmentRef->is_active) {
            array_unshift($editDeptOptions, [
                'value' => $emp->departmentRef->hash,
                'label' => $emp->departmentRef->name,
                'badge' => __('departments.status.inactive'),
                'badgeTone' => 'neutral',
            ]);
        }
        $editActiveVal = $isEditModalOld ? (bool) old('is_active', $emp->is_active) : (bool) $emp->is_active;
        $editAccountMode = $isEditModalOld ? (string) old('account_mode', EmployeeAccountService::MODE_KEEP) : EmployeeAccountService::MODE_KEEP;
        $editEmailVal = $isEditModalOld ? (string) old('account_email', '') : '';
        $editLinkedUserVal = $isEditModalOld ? (int) old('linked_user_id', (int) $emp->user_id) : (int) $emp->user_id;
        $editActiveBankCount = (int) ($emp->active_bank_accounts_count ?? $emp->bankAccounts->where('is_active', true)->count());
    @endphp
    <dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="editEmployeeModal-{{ $emp->id }}" data-employee-hash="{{ $emp->hash }}" aria-labelledby="editEmployeeModalTitle-{{ $emp->id }}" closedby="any" style="--ui-dialog-max-width: 42rem;">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="POST" action="{{ route($resolvedPrefix.'.update', $emp) }}" x-data="{ accountMode: @js($editAccountMode) }" class="modal-content">
                @csrf
                @method('PUT')
                <input type="hidden" name="_employee_modal" value="edit_{{ $emp->id }}">
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 id="editEmployeeModalTitle-{{ $emp->id }}" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('ga.actions.edit_employee') }}</h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
                </div>

                <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                    <div class="ui-infor-dialog__commands-group">
                        <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                            <span class="ui-ag-command__label tw:font-bold">{{ __('local_invoice.actions.save_changes') }}</span>
                        </button>
                        <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                            <span class="ui-ag-command__label">{{ __('local_invoice.actions.cancel') }}</span>
                        </button>
                    </div>
                </div>

                <div class="modal-body tw:space-y-4">
                    <div class="ui-infor-dialog__fields">
                        <label for="emp-name-{{ $emp->id }}" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('common.fields.full_name') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                        <div class="ui-infor-dialog__control">
                            <input id="emp-name-{{ $emp->id }}" type="text" name="name" maxlength="150" class="ui-input ui-input--sm" value="{{ $editNameVal }}" required>
                        </div>

                        <label for="emp-npk-{{ $emp->id }}" class="ui-infor-dialog__label">{{ __('ga.employees.npk') }}:</label>
                        <div class="ui-infor-dialog__control">
                            <input id="emp-npk-{{ $emp->id }}" type="text" name="npk" maxlength="40" class="ui-input ui-input--sm ui-tabular-nums" value="{{ $editNpkVal }}" placeholder="{{ __('ga.employees.npk_placeholder') }}">
                        </div>

                        @php
                            $editDeptOption = collect($editDeptOptions)->firstWhere('value', $editDeptVal);
                            $editDeptLabel = (string) ($editDeptOption['label'] ?? ($emp->departmentRef?->name ?? ''));
                            $editLinkedUserObj = $editLinkedUserVal > 0 ? $linkablePool->firstWhere('id', $editLinkedUserVal) : null;
                            $editLinkedUserLabel = $editLinkedUserObj
                                ? $editLinkedUserObj->name.' ('.$editLinkedUserObj->email.')'
                                : '';
                        @endphp
                        <label for="emp-dept-{{ $emp->id }}" class="ui-infor-dialog__label @if($canChangeDepartment) ui-infor-dialog__label--required @endif">
                            {{ __('local_invoice.labels.department') }}@if($canChangeDepartment) <span class="tw:text-error" aria-hidden="true">*</span>@endif:
                        </label>
                        <div class="ui-infor-dialog__control">
                            <x-ui.browse-field
                                entity="departments"
                                name="department_id"
                                id="emp-dept-{{ $emp->id }}"
                                mode="select"
                                value-key="hash"
                                :value="$editDeptVal"
                                :display-value="$editDeptLabel"
                                :placeholder="__('departments.fields.target_department_placeholder')"
                                :disabled="! $canChangeDepartment"
                                :required="$canChangeDepartment"
                                :clearable="false"
                            />
                            @if(! $canChangeDepartment)
                                <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('departments.employee_form.department_locked_ga_hint') }}</p>
                            @endif
                            @if($isEditModalOld && $errors->has('department_id'))
                                <div class="ui-field-error tw:text-ui-xs">{{ $errors->first('department_id') }}</div>
                            @endif
                        </div>

                        <label for="emp-active-{{ $emp->id }}" class="ui-infor-dialog__label">{{ __('ga.labels.employee_status') }}:</label>
                        <div class="ui-infor-dialog__control">
                            <select id="emp-active-{{ $emp->id }}" name="is_active" class="ui-select ui-select--sm">
                                <option value="1" @selected($editActiveVal)>{{ __('ga.labels.active_claims') }}</option>
                                <option value="0" @selected(! $editActiveVal)>{{ __('common.labels_review.inactive') }}</option>
                            </select>
                        </div>
                    </div>

                    <div class="ui-infor-dialog__section">
                        <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3 tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:text-ui-xs">
                            <div class="tw:min-w-0">
                                <span class="tw:block tw:font-semibold tw:text-on-surface">{{ __('ga.bank_accounts.primary_summary_title') }}</span>
                                <span class="tw:block tw:text-on-surface-variant">
                                    {{ $emp->bank_name }} · <span class="ui-tabular-nums">{{ $emp->account_number }}</span>
                                    @if($editActiveBankCount > 1)
                                        ({{ __('ga.bank_accounts.more_active_inline', ['count' => $editActiveBankCount - 1]) }})
                                    @endif
                                </span>
                            </div>
                            <x-ui.button :href="route($resolvedPrefix.'.show', $emp)" variant="outline" size="sm">
                                <x-ui.icon name="credit-card" size="sm" />
                                <span>{{ __('ga.bank_accounts.manage_button') }}</span>
                            </x-ui.button>
                        </div>
                    </div>

                    {{-- Portal Account Provisioning / Linking --}}
                    <div class="ui-infor-dialog__section tw:space-y-3">
                        <h3 class="ui-infor-dialog__section-title">{{ __('ga.account.section_title') }}</h3>
                        @if($emp->user)
                            <div class="tw:rounded-ui-sm tw:bg-surface-container tw:p-2.5 tw:text-ui-xs">
                                {{ __('ga.account.currently_linked', ['email' => $emp->user->email, 'role' => strtoupper($emp->user->role)]) }}
                            </div>
                        @endif

                        <div class="ui-infor-dialog__fields">
                            <label for="emp-acc-mode-{{ $emp->id }}" class="ui-infor-dialog__label">{{ __('ga.account.section_title') }}:</label>
                            <div class="ui-infor-dialog__control">
                                <select id="emp-acc-mode-{{ $emp->id }}" name="account_mode" x-model="accountMode" class="ui-select ui-select--sm">
                                    <option value="keep">{{ __('ga.account.mode_keep') }}</option>
                                    <option value="create_new">{{ __('ga.account.mode_create_new') }}</option>
                                    <option value="link_existing">{{ __('ga.account.mode_link_existing') }}</option>
                                    @if($emp->user)
                                        <option value="unlink">{{ __('ga.account.mode_unlink') }}</option>
                                    @endif
                                </select>
                            </div>
                        </div>

                        <div x-show="accountMode === 'create_new'" x-cloak class="ui-infor-dialog__fields">
                            <label for="emp-email-{{ $emp->id }}" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('admin.copy.email_address') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                            <div class="ui-infor-dialog__control">
                                <input id="emp-email-{{ $emp->id }}" type="email" name="account_email" maxlength="255" value="{{ $editEmailVal }}" x-bind:disabled="accountMode !== 'create_new'" x-bind:required="accountMode === 'create_new'" autocomplete="off" autocorrect="off" autocapitalize="none" spellcheck="false" class="ui-input ui-input--sm" placeholder="staff@astradaido.co.id">
                            </div>

                            <label for="emp-pass-{{ $emp->id }}" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('admin.copy.initial_password') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                            <div class="ui-infor-dialog__control">
                                <input id="emp-pass-{{ $emp->id }}" type="password" name="account_password" x-bind:disabled="accountMode !== 'create_new'" x-bind:required="accountMode === 'create_new'" minlength="12" autocomplete="new-password" class="ui-input ui-input--sm" placeholder="{{ __('admin.copy.minimum_12_characters') }}">
                            </div>

                            <label for="emp-pass-confirm-{{ $emp->id }}" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('admin.copy.confirm_initial_password') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                            <div class="ui-infor-dialog__control">
                                <input id="emp-pass-confirm-{{ $emp->id }}" type="password" name="account_password_confirmation" x-bind:disabled="accountMode !== 'create_new'" x-bind:required="accountMode === 'create_new'" minlength="12" autocomplete="new-password" class="ui-input ui-input--sm">
                            </div>
                        </div>

                        <fieldset x-show="accountMode === 'link_existing'" x-cloak x-bind:disabled="accountMode !== 'link_existing'" class="tw:m-0 tw:border-0 tw:p-0">
                            <div class="ui-infor-dialog__fields">
                                <label for="emp-link-{{ $emp->id }}" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('ga.account.select_existing_user') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                                <div class="ui-infor-dialog__control">
                                    <x-ui.browse-field
                                        entity="users"
                                        name="linked_user_id"
                                        id="emp-link-{{ $emp->id }}"
                                        mode="select"
                                        context="unlinked"
                                        value-key="id"
                                        :value="$editLinkedUserVal > 0 ? (string) $editLinkedUserVal : ''"
                                        :display-value="$editLinkedUserLabel"
                                        :placeholder="__('ga.account.select_existing_placeholder')"
                                        :required="true"
                                    />
                                </div>
                            </div>
                        </fieldset>
                    </div>
                </div>

                <div class="ui-infor-dialog__statusbar">
                    <span>{{ __('ga.actions.edit_employee') }}</span>
                    <span>{{ $emp->name }}</span>
                </div>
            </form>
        </div>
    </dialog>
@endforeach

{{-- Reusable Dynamic Edit Employee Modal (hydrates Page 2+ / sorted / QBE rows via pure DOM textContent) --}}
<dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="editEmployeeModalDynamic" aria-labelledby="editEmployeeModalDynamicTitle" closedby="any" style="--ui-dialog-max-width: 42rem;">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form id="editEmployeeDynamicForm" method="POST" action="" class="modal-content">
            @csrf
            @method('PUT')
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 id="editEmployeeModalDynamicTitle" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('ga.actions.edit_employee') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <span class="ui-ag-command__label tw:font-bold">{{ __('local_invoice.actions.save_changes') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('local_invoice.actions.cancel') }}</span>
                    </button>
                </div>
            </div>

            <div class="modal-body tw:space-y-4">
                <div class="ui-infor-dialog__fields">
                    <label for="dyn-emp-name" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('common.fields.full_name') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                    <div class="ui-infor-dialog__control">
                        <input id="dyn-emp-name" type="text" name="name" maxlength="150" class="ui-input ui-input--sm" required>
                    </div>

                    <label for="dyn-emp-npk" class="ui-infor-dialog__label">{{ __('ga.employees.npk') }}:</label>
                    <div class="ui-infor-dialog__control">
                        <input id="dyn-emp-npk" type="text" name="npk" maxlength="40" class="ui-input ui-input--sm ui-tabular-nums" placeholder="{{ __('ga.employees.npk_placeholder') }}">
                    </div>

                    <label for="dyn-emp-dept" class="ui-infor-dialog__label">{{ __('local_invoice.labels.department') }}:</label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.browse-field
                            entity="departments"
                            name="department_id"
                            id="dyn-emp-dept"
                            mode="select"
                            value-key="hash"
                            :placeholder="__('departments.fields.target_department_placeholder')"
                            :disabled="! $canChangeDepartment"
                            :required="$canChangeDepartment"
                            :clearable="false"
                        />
                        @if(! $canChangeDepartment)
                            <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('departments.employee_form.department_locked_ga_hint') }}</p>
                        @endif
                    </div>

                    <label for="dyn-emp-active" class="ui-infor-dialog__label">{{ __('ga.labels.employee_status') }}:</label>
                    <div class="ui-infor-dialog__control">
                        <select id="dyn-emp-active" name="is_active" class="ui-select ui-select--sm" data-native-select="true">
                            <option value="1">{{ __('ga.labels.active_claims') }}</option>
                            <option value="0">{{ __('common.labels_review.inactive') }}</option>
                        </select>
                    </div>
                </div>

                <div class="ui-infor-dialog__section">
                    <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3 tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:text-ui-xs">
                        <div class="tw:min-w-0">
                            <span class="tw:block tw:font-semibold tw:text-on-surface">{{ __('ga.bank_accounts.primary_summary_title') }}</span>
                            <span id="dyn-emp-bank-summary" class="tw:block tw:text-on-surface-variant ui-tabular-nums"></span>
                        </div>
                        <a id="dyn-emp-manage-banks" href="#" class="ui-button ui-button--outline ui-button--sm ui-motion ui-focus-ring">
                            <x-ui.icon name="credit-card" size="sm" />
                            <span>{{ __('ga.bank_accounts.manage_button') }}</span>
                        </a>
                    </div>
                </div>

                <div class="ui-infor-dialog__section tw:space-y-3">
                    <h3 class="ui-infor-dialog__section-title">{{ __('ga.account.section_title') }}</h3>
                    <div id="dyn-emp-linked-info" class="tw:hidden tw:rounded-ui-sm tw:bg-surface-container tw:p-2.5 tw:text-ui-xs" hidden></div>

                    <div class="ui-infor-dialog__fields">
                        <label for="dyn-emp-acc-mode" class="ui-infor-dialog__label">{{ __('ga.account.section_title') }}:</label>
                        <div class="ui-infor-dialog__control">
                            <select id="dyn-emp-acc-mode" name="account_mode" class="ui-select ui-select--sm" data-native-select="true">
                                <option value="keep">{{ __('ga.account.mode_keep') }}</option>
                                <option value="create_new">{{ __('ga.account.mode_create_new') }}</option>
                                <option value="link_existing">{{ __('ga.account.mode_link_existing') }}</option>
                                <option id="dyn-emp-unlink-opt" value="unlink" hidden disabled>{{ __('ga.account.mode_unlink') }}</option>
                            </select>
                        </div>
                    </div>

                    <div id="dyn-emp-create-fields" class="tw:hidden ui-infor-dialog__fields" hidden>
                        <label for="dyn-emp-email" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('admin.copy.email_address') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                        <div class="ui-infor-dialog__control">
                            <input id="dyn-emp-email" type="email" name="account_email" maxlength="255" disabled autocomplete="off" class="ui-input ui-input--sm" placeholder="staff@astradaido.co.id">
                        </div>

                        <label for="dyn-emp-pass" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('admin.copy.initial_password') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                        <div class="ui-infor-dialog__control">
                            <input id="dyn-emp-pass" type="password" name="account_password" disabled minlength="12" autocomplete="new-password" class="ui-input ui-input--sm" placeholder="{{ __('admin.copy.minimum_12_characters') }}">
                        </div>

                        <label for="dyn-emp-pass-confirm" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('admin.copy.confirm_initial_password') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                        <div class="ui-infor-dialog__control">
                            <input id="dyn-emp-pass-confirm" type="password" name="account_password_confirmation" disabled minlength="12" autocomplete="new-password" class="ui-input ui-input--sm">
                        </div>
                    </div>

                    <fieldset id="dyn-emp-link-fields" class="tw:hidden tw:m-0 tw:border-0 tw:p-0" hidden disabled>
                        <div class="ui-infor-dialog__fields">
                            <label for="dyn-emp-link" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('ga.account.select_existing_user') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                            <div class="ui-infor-dialog__control">
                                <x-ui.browse-field
                                    entity="users"
                                    name="linked_user_id"
                                    id="dyn-emp-link"
                                    mode="select"
                                    context="unlinked"
                                    value-key="id"
                                    :placeholder="__('ga.account.select_existing_placeholder')"
                                    :required="true"
                                />
                            </div>
                        </div>
                    </fieldset>
                </div>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __('ga.actions.edit_employee') }}</span>
                <span>{{ __('ga.account.section_title') }}</span>
            </div>
        </form>
    </div>
</dialog>

{{-- Add Employee Modal --}}
@php
    $isAddModalOld = old('_employee_modal') === 'add';
@endphp
<dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="addEmployeeModal" aria-labelledby="addEmployeeModalTitle" closedby="any" style="--ui-dialog-max-width: 42rem;">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route($resolvedPrefix.'.store') }}" x-data="{ accountMode: @js($isAddModalOld ? old('account_mode', EmployeeAccountService::MODE_NONE) : EmployeeAccountService::MODE_NONE) }" class="modal-content">
            @csrf
            <input type="hidden" name="_employee_modal" value="add">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 id="addEmployeeModalTitle" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('ga.actions.add_employee_full') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="plus" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold">{{ __('ga.actions.save_employee') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('local_invoice.actions.cancel') }}</span>
                    </button>
                </div>
            </div>

            <div class="modal-body tw:space-y-4">
                <div class="ui-infor-dialog__fields">
                    <label for="add-emp-name" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('common.fields.full_name') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                    <div class="ui-infor-dialog__control">
                        <input id="add-emp-name" type="text" name="name" maxlength="150" value="{{ $isAddModalOld ? old('name') : '' }}" class="ui-input ui-input--sm" required placeholder="{{ __('ga.review.name_example') }}">
                    </div>

                    <label for="add-emp-npk" class="ui-infor-dialog__label">{{ __('ga.employees.npk') }}:</label>
                    <div class="ui-infor-dialog__control">
                        <input id="add-emp-npk" type="text" name="npk" maxlength="40" value="{{ $isAddModalOld ? old('npk') : '' }}" class="ui-input ui-input--sm ui-tabular-nums" placeholder="{{ __('ga.employees.npk_placeholder') }}">
                    </div>

                    @php
                        $addDeptVal = $isAddModalOld ? (string) old('department_id', '') : '';
                        $addDeptObj = $addDeptVal !== '' ? collect($activeDepartmentOptions)->firstWhere('value', $addDeptVal) : null;
                        $addDeptLabel = (string) ($addDeptObj['label'] ?? '');
                        $addLinkedVal = $isAddModalOld ? (int) old('linked_user_id', 0) : 0;
                        $addLinkedObj = $addLinkedVal > 0 ? ($availableUsers ?? collect())->firstWhere('id', $addLinkedVal) : null;
                        $addLinkedLabel = $addLinkedObj ? $addLinkedObj->name.' ('.$addLinkedObj->email.')' : '';
                    @endphp
                    <label for="add-emp-dept" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('local_invoice.labels.department') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.browse-field
                            entity="departments"
                            name="department_id"
                            id="add-emp-dept"
                            mode="select"
                            value-key="hash"
                            :value="$addDeptVal"
                            :display-value="$addDeptLabel"
                            :placeholder="__('departments.fields.target_department_placeholder')"
                            :required="true"
                            :clearable="false"
                        />
                        @if($isAddModalOld && $errors->has('department_id'))
                            <div class="ui-field-error tw:text-ui-xs">{{ $errors->first('department_id') }}</div>
                        @endif
                    </div>

                    <label for="bank_name_add" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('ga.review.bank') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.browse-field
                            entity="banks"
                            name="bank_name"
                            id="bank_name_add"
                            mode="text"
                            :value="$isAddModalOld ? old('bank_name', '') : ''"
                            :placeholder="__('ga.review.choose_bank')"
                            :required="true"
                            :input-class="$isAddModalOld && $errors->has('bank_name') ? 'is-invalid' : ''"
                        />
                    </div>

                    <label for="add-emp-acc" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('ga.detail.bank_number') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                    <div class="ui-infor-dialog__control">
                        <input id="add-emp-acc" type="text" inputmode="numeric" autocomplete="off" maxlength="50" name="account_number" value="{{ $isAddModalOld ? old('account_number') : '' }}" class="ui-input ui-input--sm ui-tabular-nums" required placeholder="{{ __('ga.detail.bank_number') }}">
                    </div>

                    <label for="add-emp-holder" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('ga.review.account_holder') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                    <div class="ui-infor-dialog__control">
                        <input id="add-emp-holder" type="text" maxlength="150" name="account_holder_name" value="{{ $isAddModalOld ? old('account_holder_name') : '' }}" class="ui-input ui-input--sm" required placeholder="{{ __('local_invoice.labels.account_book') }}">
                    </div>

                    <label for="add-emp-bank-label" class="ui-infor-dialog__label">{{ __('ga.bank_accounts.label_field') }}:</label>
                    <div class="ui-infor-dialog__control">
                        <input id="add-emp-bank-label" type="text" maxlength="60" name="bank_label" value="{{ $isAddModalOld ? old('bank_label') : '' }}" class="ui-input ui-input--sm" placeholder="{{ __('ga.bank_accounts.label_placeholder') }}">
                    </div>
                </div>

                {{-- Portal Account Provisioning / Linking --}}
                <div class="ui-infor-dialog__section tw:space-y-3">
                    <h3 class="ui-infor-dialog__section-title">{{ __('ga.account.section_title') }}</h3>

                    <div class="ui-infor-dialog__fields">
                        <label for="add-emp-acc-mode" class="ui-infor-dialog__label">{{ __('ga.account.section_title') }}:</label>
                        <div class="ui-infor-dialog__control">
                            <select id="add-emp-acc-mode" name="account_mode" x-model="accountMode" class="ui-select ui-select--sm">
                                <option value="none">{{ __('ga.account.mode_none') }}</option>
                                <option value="create_new">{{ __('ga.account.mode_create_new') }}</option>
                                <option value="link_existing">{{ __('ga.account.mode_link_existing') }}</option>
                            </select>
                        </div>
                    </div>

                    <div x-show="accountMode === 'create_new'" x-cloak class="ui-infor-dialog__fields">
                        <label for="add-emp-email" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('admin.copy.email_address') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                        <div class="ui-infor-dialog__control">
                            <input id="add-emp-email" type="email" name="account_email" maxlength="255" value="{{ $isAddModalOld ? old('account_email') : '' }}" x-bind:disabled="accountMode !== 'create_new'" x-bind:required="accountMode === 'create_new'" autocomplete="off" autocorrect="off" autocapitalize="none" spellcheck="false" class="ui-input ui-input--sm" placeholder="staff@astradaido.co.id">
                        </div>

                        <label for="add-emp-pass" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('admin.copy.initial_password') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                        <div class="ui-infor-dialog__control">
                            <input id="add-emp-pass" type="password" name="account_password" x-bind:disabled="accountMode !== 'create_new'" x-bind:required="accountMode === 'create_new'" minlength="12" autocomplete="new-password" class="ui-input ui-input--sm" placeholder="{{ __('admin.copy.minimum_12_characters') }}">
                        </div>

                        <label for="add-emp-pass-confirm" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('admin.copy.confirm_initial_password') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                        <div class="ui-infor-dialog__control">
                            <input id="add-emp-pass-confirm" type="password" name="account_password_confirmation" x-bind:disabled="accountMode !== 'create_new'" x-bind:required="accountMode === 'create_new'" minlength="12" autocomplete="new-password" class="ui-input ui-input--sm">
                        </div>
                    </div>

                    <fieldset x-show="accountMode === 'link_existing'" x-cloak x-bind:disabled="accountMode !== 'link_existing'" class="tw:m-0 tw:border-0 tw:p-0">
                        <div class="ui-infor-dialog__fields">
                            <label for="add-emp-link" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('ga.account.select_existing_user') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:</label>
                            <div class="ui-infor-dialog__control">
                                <x-ui.browse-field
                                    entity="users"
                                    name="linked_user_id"
                                    id="add-emp-link"
                                    mode="select"
                                    context="unlinked"
                                    value-key="id"
                                    :value="$addLinkedVal > 0 ? (string) $addLinkedVal : ''"
                                    :display-value="$addLinkedLabel"
                                    :placeholder="__('ga.account.select_existing_placeholder')"
                                    :required="true"
                                />
                            </div>
                        </div>
                    </fieldset>
                </div>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __('ga.actions.add_employee_full') }}</span>
                <span>{{ __('ga.actions.save_employee') }}</span>
            </div>
        </form>
    </div>
</dialog>

@once
@push('scripts')
<script>
    (function () {
        if (window.__adasiEmployeeToggleBound) return;
        window.__adasiEmployeeToggleBound = true;

        const linkedTemplate = @json(__('ga.account.currently_linked', ['email' => ':email', 'role' => ':role']));
        const inactiveLabel = @json(__('departments.status.inactive'));

        function openNativeDialog(dialog, triggerEl = null) {
            if (!dialog) return;
            const instance = window.AdasiModal?.getOrCreateInstance?.(dialog);
            if (instance && typeof instance.show === 'function') {
                instance.show(triggerEl);
            } else if (typeof dialog.showModal === 'function' && !dialog.open) {
                dialog.showModal();
            }
        }

        function syncDynamicAccountMode() {
            const modeSelect = document.getElementById('dyn-emp-acc-mode');
            const createBox = document.getElementById('dyn-emp-create-fields');
            const linkBox = document.getElementById('dyn-emp-link-fields');
            if (!modeSelect || !createBox || !linkBox) return;

            const mode = modeSelect.value;
            const isCreate = mode === 'create_new';
            const isLink = mode === 'link_existing';

            createBox.hidden = !isCreate;
            createBox.classList.toggle('tw:hidden', !isCreate);
            ['dyn-emp-email', 'dyn-emp-pass', 'dyn-emp-pass-confirm'].forEach(function (id) {
                const input = document.getElementById(id);
                if (input) {
                    input.disabled = !isCreate;
                    input.required = isCreate;
                }
            });

            linkBox.hidden = !isLink;
            linkBox.classList.toggle('tw:hidden', !isLink);
            linkBox.disabled = !isLink;
            const linkDisplay = document.getElementById('dyn-emp-link');
            if (linkDisplay) {
                linkDisplay.required = isLink;
            }
        }

        function hydrateAndOpenDynamicEdit(payload, triggerEl = null) {
            const dialog = document.getElementById('editEmployeeModalDynamic');
            const form = document.getElementById('editEmployeeDynamicForm');
            if (!dialog || !form || !payload) return;

            form.setAttribute('action', String(payload.update_url || ''));
            const nameInput = document.getElementById('dyn-emp-name');
            const npkInput = document.getElementById('dyn-emp-npk');
            const deptValInput = document.getElementById('dyn-emp-dept_value');
            const deptDisplayInput = document.getElementById('dyn-emp-dept');
            const bankSummary = document.getElementById('dyn-emp-bank-summary');
            const manageLink = document.getElementById('dyn-emp-manage-banks');
            const activeSelect = document.getElementById('dyn-emp-active');
            const linkedInfo = document.getElementById('dyn-emp-linked-info');
            const modeSelect = document.getElementById('dyn-emp-acc-mode');
            const unlinkOpt = document.getElementById('dyn-emp-unlink-opt');
            const linkValInput = document.getElementById('dyn-emp-link_value');
            const linkDisplayInput = document.getElementById('dyn-emp-link');

            if (nameInput) nameInput.value = String(payload.name || '');
            if (npkInput) npkInput.value = String(payload.npk || '');
            if (deptValInput) deptValInput.value = String(payload.department_hash || '');
            if (deptDisplayInput) {
                deptDisplayInput.value = String(payload.department_name || '') + (payload.department_inactive ? ' (' + inactiveLabel + ')' : '');
            }
            if (bankSummary) {
                const count = Number(payload.active_bank_count || 0);
                const suffix = count > 1 ? ' (+' + (count - 1) + ')' : '';
                bankSummary.textContent = String(payload.bank_name || '') + ' · ' + String(payload.account_number || '') + suffix;
            }
            if (manageLink) manageLink.setAttribute('href', String(payload.show_url || '#'));
            if (activeSelect) activeSelect.value = payload.is_active ? '1' : '0';

            const hasLinked = Boolean(payload.linked_email);
            if (linkedInfo) {
                linkedInfo.hidden = !hasLinked;
                linkedInfo.classList.toggle('tw:hidden', !hasLinked);
                linkedInfo.textContent = hasLinked
                    ? linkedTemplate.replace(':email', String(payload.linked_email)).replace(':role', String(payload.linked_role || ''))
                    : '';
            }
            if (unlinkOpt) {
                unlinkOpt.hidden = !hasLinked;
                unlinkOpt.disabled = !hasLinked;
            }
            if (linkValInput) linkValInput.value = '';
            if (linkDisplayInput) linkDisplayInput.value = '';
            const linkClear = linkDisplayInput?.closest('[data-ui-browse-field]')?.querySelector('[data-ui-browse-clear]');
            if (linkClear) linkClear.hidden = true;
            if (modeSelect) modeSelect.value = 'keep';
            ['dyn-emp-email', 'dyn-emp-pass', 'dyn-emp-pass-confirm'].forEach(function (id) {
                const input = document.getElementById(id);
                if (input) input.value = '';
            });
            syncDynamicAccountMode();
            openNativeDialog(dialog, triggerEl);
        }

        document.addEventListener('change', function (event) {
            if (event.target && event.target.id === 'dyn-emp-acc-mode') {
                syncDynamicAccountMode();
            }
        });

        document.addEventListener('adasi:ag-grid:action', function (event) {
            const detail = event.detail || {};
            if (detail.gridId !== 'gaEmployeesGrid') return;
            const actionKey = detail.action?.key;
            const rowData = detail.rowData || {};

            if (actionKey === 'edit') {
                event.preventDefault();
                const rowId = String(rowData.id || '');
                let ssrDialog = null;
                document.querySelectorAll('dialog[data-employee-hash]').forEach(function (el) {
                    if (el.getAttribute('data-employee-hash') === rowId) {
                        ssrDialog = el;
                    }
                });
                if (ssrDialog) {
                    openNativeDialog(ssrDialog, detail.buttonEl || null);
                    return;
                }
                hydrateAndOpenDynamicEdit(rowData.meta?.edit_payload || null, detail.buttonEl || null);
                return;
            }

            if (actionKey === 'toggle_status') {
                event.preventDefault();
                const payload = rowData.meta?.toggle_payload;
                const form = document.getElementById('employeeToggleStatusForm');
                const targetInput = document.getElementById('employeeToggleTargetActive');
                const submitBtn = document.getElementById('employeeToggleSubmitBtn');
                if (!payload || !form || !targetInput || !submitBtn) return;

                form.setAttribute('action', String(payload.toggle_url || detail.action?.url || ''));
                targetInput.value = String(payload.target_active || '0');
                submitBtn.dataset.confirmDanger = String(payload.confirm_danger || '0');
                submitBtn.dataset.confirmTitle = String(payload.confirm_title || '');
                submitBtn.dataset.confirmText = String(payload.confirm_text || '');
                submitBtn.dataset.confirmLabel = String(payload.confirm_label || '');
                submitBtn.dataset.confirmCancel = String(payload.confirm_cancel || '');
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit(submitBtn);
                } else {
                    form.submit();
                }
            }
        });

        function resolveTrigger(event, form) {
            if (event.submitter instanceof HTMLElement && event.submitter.hasAttribute('data-employee-toggle-confirm')) {
                return event.submitter;
            }
            const firstMatch = form.querySelector('[data-employee-toggle-confirm]');
            return firstMatch instanceof HTMLElement ? firstMatch : null;
        }

        function submitConfirmed(form, trigger) {
            form.dataset.confirmBypass = 'true';

            if (typeof form.requestSubmit === 'function') {
                try {
                    if (trigger instanceof HTMLElement && trigger.form === form && !trigger.disabled) {
                        form.requestSubmit(trigger);
                    } else {
                        form.requestSubmit();
                    }
                    return;
                } catch (_err) {
                    // Fall back below if requestSubmit rejects the submitter.
                }
            }

            delete form.dataset.confirmBypass;
            if (window.AdasiButton?.submitForm) {
                window.AdasiButton.submitForm(form, trigger);
            } else {
                form.submit();
            }
        }

        document.addEventListener('submit', async function (event) {
            const form = event.target;
            if (!(form instanceof HTMLFormElement)) return;

            const trigger = resolveTrigger(event, form);
            if (!trigger) return;

            if (form.dataset.confirmBypass === 'true') {
                delete form.dataset.confirmBypass;
                return;
            }

            event.preventDefault();
            event.stopImmediatePropagation();

            if (form.dataset.submitting === 'true' || form.dataset.confirmPending === 'true') {
                return;
            }

            form.dataset.confirmPending = 'true';

            const title = trigger.dataset.confirmTitle || '';
            const text = trigger.dataset.confirmText || '';
            const confirmText = trigger.dataset.confirmLabel || undefined;
            const cancelText = trigger.dataset.confirmCancel || undefined;
            const isDanger = trigger.dataset.confirmDanger === '1';

            let confirmed = false;

            try {
                if (window.AdasiAlert && typeof window.AdasiAlert.confirm === 'function') {
                    const result = isDanger && typeof window.AdasiAlert.confirmDanger === 'function'
                        ? await window.AdasiAlert.confirmDanger({ title, text, confirmText, cancelText })
                        : await window.AdasiAlert.confirm({ title, text, confirmText, cancelText });
                    confirmed = Boolean(result && result.isConfirmed);
                } else {
                    confirmed = window.confirm(text || title || 'Confirm?');
                }
            } catch (_err) {
                confirmed = false;
            } finally {
                delete form.dataset.confirmPending;
            }

            if (confirmed) {
                submitConfirmed(form, trigger);
            }
        }, true);
    })();

    (function () {
        const marker = document.querySelector('[data-reopen-employee-modal]');
        const reopenSelector = marker ? marker.getAttribute('data-reopen-employee-modal') : '';
        if (!reopenSelector) return;
        const openModal = function () {
            const dialog = document.querySelector(reopenSelector);
            const instance = dialog ? window.AdasiModal?.getOrCreateInstance?.(dialog) : null;
            if (instance && typeof instance.show === 'function') {
                instance.show();
            } else if (dialog && typeof dialog.showModal === 'function' && !dialog.open) {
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
@endonce
@endsection
