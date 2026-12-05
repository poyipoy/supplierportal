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
@endphp

<div class="tw:grid tw:gap-6"@if($reopenEmployeeModalId) data-reopen-employee-modal="{{ $reopenEmployeeModalId }}"@endif>
    <x-ui.page-header
        :title="__('ga.labels.master')"
        :description="__('ga.review.employee_help')"
        :eyebrow="__('ga.dashboard.operational')"
    >
        <x-slot:actions>
            <x-ui.button :href="$backHref" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ $backLabel }}</span>
            </x-ui.button>
            <x-ui.button type="button" variant="primary" size="sm" data-ui-modal-open="#addEmployeeModal">
                <x-ui.icon name="plus" size="sm" />
                <span>{{ __('ga.actions.add_employee') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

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

    {{-- Filter Bar --}}
    @php
        $employeesResetUrl = route($resolvedPrefix.'.index');
        $employeesRemoveUrl = static function (array $dropKeys) use ($employeesResetUrl): string {
            $query = request()->query();
            foreach ($dropKeys as $key) {
                unset($query[$key]);
            }

            return $query === [] ? $employeesResetUrl : $employeesResetUrl.'?'.http_build_query($query);
        };

        $searchFilter = is_string(request('search')) ? trim(request('search')) : '';
        $rawStatusFilter = request('status');
        $statusFilter = is_string($rawStatusFilter) && in_array($rawStatusFilter, ['active', 'inactive'], true)
            ? $rawStatusFilter
            : '';

        $employeesChips = [];
        if ($searchFilter !== '') {
            $employeesChips[] = [
                'key' => 'search',
                'label' => __('local_invoice.actions.search'),
                'value' => $searchFilter,
                'removeUrl' => $employeesRemoveUrl(['search']),
            ];
        }
        if ($statusFilter !== '') {
            $employeesChips[] = [
                'key' => 'status',
                'label' => __('ga.labels.employee_status'),
                'value' => $statusFilter === 'active' ? __('local_invoice.labels.active') : __('common.labels_review.inactive'),
                'removeUrl' => $employeesRemoveUrl(['status']),
            ];
        }
        if (isset($selectedDepartment) && $selectedDepartment) {
            $employeesChips[] = [
                'key' => 'department',
                'label' => __('departments.filters.department_label'),
                'value' => $selectedDepartment->name,
                'removeUrl' => $employeesRemoveUrl(['department']),
            ];
        }
    @endphp

    <x-ui.filter-bar
        id="gaEmployeesFilterForm"
        :action="$employeesResetUrl"
        :has-active-filters="count($employeesChips) > 0"
        :reset-url="$employeesResetUrl"
        :reset-label="__('common.actions.reset')"
        :submit-label="__('local_invoice.actions.search')"
    >
        <x-slot:search>
            <label for="ga-employee-search" class="tw:sr-only">{{ __('local_invoice.actions.search') }}</label>
            <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
            <input
                type="search"
                id="ga-employee-search"
                name="search"
                class="ui-input ui-input--sm ui-filter-bar__search-input"
                placeholder="{{ __('ga.filters.employee_search') }}"
                value="{{ $searchFilter }}"
                autocomplete="off"
                autocorrect="off"
                autocapitalize="none"
                spellcheck="false"
                enterkeyhint="search"
            >
        </x-slot:search>

        <x-slot:filters>
            <label for="employee-department-filter" class="tw:sr-only">{{ __('departments.filters.department_label') }}</label>
            <select id="employee-department-filter" name="department" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-52">
                <option value="">{{ __('departments.filters.all_departments') }}</option>
                @foreach(($filterDepartments ?? collect()) as $deptOption)
                    <option value="{{ $deptOption->hash }}" @selected(isset($selectedDepartment) && $selectedDepartment && (int) $selectedDepartment->id === (int) $deptOption->id)>
                        {{ $deptOption->name }}@if(! $deptOption->is_active) ({{ __('departments.status.inactive') }})@endif
                    </option>
                @endforeach
            </select>

            <label for="employee-status-filter" class="tw:sr-only">{{ __('ga.labels.employee_status') }}</label>
            <select id="employee-status-filter" name="status" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-44">
                <option value="">{{ __('local_invoice.labels.all_statuses') }}</option>
                <option value="active" @selected($statusFilter === 'active')>{{ __('local_invoice.labels.active') }}</option>
                <option value="inactive" @selected($statusFilter === 'inactive')>{{ __('common.labels_review.inactive') }}</option>
            </select>
        </x-slot:filters>

        <x-slot:chips>
            <x-ui.filter-chips :items="$employeesChips" :clear-url="$employeesResetUrl" />
        </x-slot:chips>
    </x-ui.filter-bar>

    {{-- Data Table --}}
    <x-ui.data-table
        :title="__('ga.labels.employee_register')"
        :description="__('ga.labels.bank_help')"
    >
        <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full">
            <thead>
                <tr>
                    <th scope="col">{{ __('ga.labels.employee_name') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.department') }}</th>
                    <th scope="col">{{ __('ga.account.column_header') }}</th>
                    <th scope="col">{{ __('common.labels_review.bank') }}</th>
                    <th scope="col">{{ __('ga.detail.bank_number') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.account_name') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.status') }}</th>
                    <th scope="col" class="tw:text-end tw:whitespace-nowrap">{{ __('local_invoice.labels.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($employees as $emp)
                    @php
                        $activeBanksCount = (int) ($emp->active_bank_accounts_count ?? $emp->bankAccounts->where('is_active', true)->count());
                    @endphp
                    <tr>
                        <td>
                            <a href="{{ route($resolvedPrefix.'.show', $emp) }}" class="tw:font-bold tw:text-ui-sm tw:text-on-surface tw:hover:text-primary tw:hover:underline ui-focus-ring tw:rounded-xs">
                                {{ $emp->name }}
                            </a>
                            @if(filled($emp->npk))
                                <div class="tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">
                                    {{ __('ga.employees.npk') }}: {{ $emp->npk }}
                                </div>
                            @endif
                        </td>
                        <td><span class="tw:font-semibold">{{ $emp->departmentRef?->name ?? $emp->department }}</span></td>
                        <td>
                            @if($emp->user)
                                <div class="tw:grid tw:gap-0.5">
                                    <span class="tw:font-semibold tw:text-on-surface">{{ $emp->user->email }}</span>
                                    <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ strtoupper($emp->user->role) }}</span>
                                </div>
                            @else
                                <span class="tw:text-on-surface-variant">{{ __('ga.account.not_linked') }}</span>
                            @endif
                        </td>
                        <td>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1">
                                <span class="tw:inline-flex tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-bold {{ $emp->isBca() ? 'tw:bg-primary/10 tw:text-primary' : 'tw:bg-surface-container tw:text-on-surface' }}">
                                    {{ $emp->bank_name }}
                                </span>
                                @if($activeBanksCount > 1)
                                    <a href="{{ route($resolvedPrefix.'.show', $emp) }}" class="tw:inline-flex tw:px-1.5 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-info/10 tw:text-info tw:hover:underline ui-focus-ring">
                                        +{{ $activeBanksCount - 1 }}
                                    </a>
                                @endif
                            </div>
                        </td>
                        <td><span class="ui-tabular-nums tw:text-ui-sm">{{ $emp->account_number }}</span></td>
                        <td>{{ $emp->account_holder_name }}</td>
                        <td>
                            <x-ui.status-chip :tone="$emp->is_active ? 'success' : 'neutral'">
                                {{ __($emp->is_active ? 'ga.employee_status.active' : 'ga.employee_status.inactive') }}
                            </x-ui.status-chip>
                        </td>
                        <td class="tw:text-end tw:whitespace-nowrap">
                            <div class="tw:inline-flex tw:items-center tw:justify-end tw:gap-1.5">
                                <a
                                    href="{{ route($resolvedPrefix.'.show', $emp) }}"
                                    class="ui-data-action ui-data-action--neutral ui-motion ui-focus-ring tw:gap-1.5 tw:active:scale-[0.98]"
                                    aria-label="{{ __('ga.bank_accounts.manage_aria', ['name' => $emp->name]) }}"
                                >
                                    <x-ui.icon name="credit-card" size="sm" class="tw:shrink-0" />
                                    <span>{{ __('ga.bank_accounts.manage_short') }}</span>
                                </a>
                                <button
                                    type="button"
                                    class="ui-data-action ui-data-action--primary ui-motion ui-focus-ring tw:gap-1.5 tw:active:scale-[0.98]"
                                    data-ui-modal-open="#editEmployeeModal-{{ $emp->id }}"
                                    aria-label="{{ __('ga.review.edit_employee', ['name' => $emp->name]) }}"
                                >
                                    <x-ui.icon name="pencil" size="sm" class="tw:shrink-0" />
                                    <span>{{ __('common.final_copy.edit') }}</span>
                                </button>
                                <form
                                    method="POST"
                                    action="{{ route($resolvedPrefix.'.toggle-status', $emp) }}"
                                    class="tw:inline"
                                    data-track-unsaved="false"
                                >
                                    @csrf
                                    <input type="hidden" name="target_active" value="{{ $emp->is_active ? '0' : '1' }}">
                                    <button
                                        type="submit"
                                        class="ui-data-action {{ $emp->is_active ? 'ui-data-action--danger' : 'ui-data-action--success' }} ui-motion ui-focus-ring tw:gap-1.5 tw:active:scale-[0.98]"
                                        aria-label="{{ __($emp->is_active ? 'ga.review.deactivate_employee' : 'ga.review.activate_employee', ['name' => $emp->name]) }}"
                                        data-employee-toggle-confirm
                                        data-confirm-danger="{{ $emp->is_active ? '1' : '0' }}"
                                        data-confirm-title="{{ __($emp->is_active ? 'ga.closure.deactivate_title' : 'ga.closure.activate_title') }}"
                                        data-confirm-text="{{ __($emp->is_active ? 'ga.closure.deactivate_help' : 'ga.closure.activate_help', ['name' => $emp->name]) }}"
                                        data-confirm-label="{{ __($emp->is_active ? 'ga.closure.deactivate_confirm' : 'ga.closure.activate_confirm') }}"
                                        data-confirm-cancel="{{ __('common.actions.cancel') }}"
                                    >
                                        <x-ui.icon name="{{ $emp->is_active ? 'user-x' : 'user-check' }}" size="sm" class="tw:shrink-0" />
                                        <span>{{ __($emp->is_active ? 'ga.employee_action.deactivate' : 'ga.employee_action.activate') }}</span>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="tw:text-center tw:py-8 tw:text-on-surface-variant">
                            {{ __('ga.empty.employees') }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        @if($employees->hasPages())
            <x-slot:pagination>
                {{ $employees->onEachSide(1)->links() }}
            </x-slot:pagination>
        @endif
    </x-ui.data-table>
</div>

{{-- Edit Employee Modals --}}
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
    <dialog class="ui-native-dialog ui-density-modal" id="editEmployeeModal-{{ $emp->id }}" aria-labelledby="editEmployeeModalTitle-{{ $emp->id }}" closedby="any">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="POST" action="{{ route($resolvedPrefix.'.update', $emp) }}" x-data="{ accountMode: @js($editAccountMode) }">
                @csrf
                @method('PUT')
                <input type="hidden" name="_employee_modal" value="edit_{{ $emp->id }}">
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 id="editEmployeeModalTitle-{{ $emp->id }}" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('ga.actions.edit_employee') }}</h2>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                    </div>
                    <div class="modal-body tw:space-y-3 tw:text-ui-xs">
                        <div>
                            <label for="emp-name-{{ $emp->id }}" class="ui-label tw:mb-1 tw:font-semibold">{{ __('common.fields.full_name') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span></label>
                            <input id="emp-name-{{ $emp->id }}" type="text" name="name" maxlength="150" class="ui-input ui-input--sm" value="{{ $editNameVal }}" required>
                        </div>
                        <div>
                            <label for="emp-npk-{{ $emp->id }}" class="ui-label tw:mb-1 tw:font-semibold">{{ __('ga.employees.npk') }}</label>
                            <input id="emp-npk-{{ $emp->id }}" type="text" name="npk" maxlength="40" class="ui-input ui-input--sm ui-tabular-nums" value="{{ $editNpkVal }}" placeholder="{{ __('ga.employees.npk_placeholder') }}">
                        </div>
                        <div>
                            <x-ui.searchable-select
                                name="department_id"
                                id="emp-dept-{{ $emp->id }}"
                                :label="__('local_invoice.labels.department')"
                                :placeholder="__('departments.fields.target_department_placeholder')"
                                :options="$editDeptOptions"
                                :value="$editDeptVal"
                                :disabled="! $canChangeDepartment"
                                :helper="! $canChangeDepartment ? __('departments.employee_form.department_locked_ga_hint') : null"
                                :error="$isEditModalOld ? $errors->first('department_id') : null"
                                :required="$canChangeDepartment"
                                :clearable="false"
                                size="sm"
                            />
                        </div>
                        <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3 tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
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
                        <div>
                            <label for="emp-active-{{ $emp->id }}" class="ui-label tw:mb-1 tw:font-semibold">{{ __('ga.labels.employee_status') }}</label>
                            <select id="emp-active-{{ $emp->id }}" name="is_active" class="ui-select ui-select--sm">
                                <option value="1" @selected($editActiveVal)>{{ __('ga.labels.active_claims') }}</option>
                                <option value="0" @selected(! $editActiveVal)>{{ __('common.labels_review.inactive') }}</option>
                            </select>
                        </div>

                        {{-- Portal Account Provisioning / Linking --}}
                        <div class="tw:border-t tw:border-outline-variant tw:pt-3 tw:grid tw:gap-2.5">
                            <label for="emp-acc-mode-{{ $emp->id }}" class="ui-label tw:mb-0.5 tw:font-semibold">
                                {{ __('ga.account.section_title') }}
                            </label>
                            @if($emp->user)
                                <div class="tw:rounded-ui-sm tw:bg-surface-container tw:p-2.5 tw:text-ui-xs">
                                    {{ __('ga.account.currently_linked', ['email' => $emp->user->email, 'role' => strtoupper($emp->user->role)]) }}
                                </div>
                            @endif

                            <select id="emp-acc-mode-{{ $emp->id }}" name="account_mode" x-model="accountMode" class="ui-select ui-select--sm">
                                <option value="keep">{{ __('ga.account.mode_keep') }}</option>
                                <option value="create_new">{{ __('ga.account.mode_create_new') }}</option>
                                <option value="link_existing">{{ __('ga.account.mode_link_existing') }}</option>
                                @if($emp->user)
                                    <option value="unlink">{{ __('ga.account.mode_unlink') }}</option>
                                @endif
                            </select>

                            <div x-show="accountMode === 'create_new'" x-cloak class="tw:grid tw:gap-2">
                                <div>
                                    <label for="emp-email-{{ $emp->id }}" class="ui-label tw:mb-1 tw:font-semibold">{{ __('admin.copy.email_address') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span></label>
                                    <input id="emp-email-{{ $emp->id }}" type="email" name="account_email" maxlength="255" value="{{ $editEmailVal }}" x-bind:disabled="accountMode !== 'create_new'" x-bind:required="accountMode === 'create_new'" autocomplete="off" autocorrect="off" autocapitalize="none" spellcheck="false" class="ui-input ui-input--sm" placeholder="staff@astradaido.co.id">
                                </div>
                                <div>
                                    <label for="emp-pass-{{ $emp->id }}" class="ui-label tw:mb-1 tw:font-semibold">{{ __('admin.copy.initial_password') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span></label>
                                    <input id="emp-pass-{{ $emp->id }}" type="password" name="account_password" x-bind:disabled="accountMode !== 'create_new'" x-bind:required="accountMode === 'create_new'" minlength="12" autocomplete="new-password" class="ui-input ui-input--sm" placeholder="{{ __('admin.copy.minimum_12_characters') }}">
                                </div>
                                <div>
                                    <label for="emp-pass-confirm-{{ $emp->id }}" class="ui-label tw:mb-1 tw:font-semibold">{{ __('admin.copy.confirm_initial_password') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span></label>
                                    <input id="emp-pass-confirm-{{ $emp->id }}" type="password" name="account_password_confirmation" x-bind:disabled="accountMode !== 'create_new'" x-bind:required="accountMode === 'create_new'" minlength="12" autocomplete="new-password" class="ui-input ui-input--sm">
                                </div>
                            </div>

                            <div x-show="accountMode === 'link_existing'" x-cloak>
                                <label for="emp-link-{{ $emp->id }}" class="ui-label tw:mb-1 tw:font-semibold">{{ __('ga.account.select_existing_user') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span></label>
                                <select id="emp-link-{{ $emp->id }}" name="linked_user_id" x-bind:disabled="accountMode !== 'link_existing'" x-bind:required="accountMode === 'link_existing'" class="ui-select ui-select--sm">
                                    <option value="">{{ __('ga.account.select_existing_placeholder') }}</option>
                                    @foreach($linkablePool as $staffUser)
                                        @if(! $staffUser->employee || (int) $staffUser->employee->id === (int) $emp->id)
                                            <option value="{{ $staffUser->id }}" @selected($editLinkedUserVal === (int) $staffUser->id)>
                                                {{ $staffUser->name }} ({{ $staffUser->email }} · {{ strtoupper($staffUser->role) }})
                                            </option>
                                        @endif
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer tw:gap-2">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>
                            <span>{{ __('local_invoice.actions.cancel') }}</span>
                        </x-ui.button>
                        <x-ui.button type="submit" variant="primary" size="sm">
                            <span>{{ __('local_invoice.actions.save_changes') }}</span>
                        </x-ui.button>
                    </div>
                </div>
            </form>
        </div>
    </dialog>
@endforeach

{{-- Add Employee Modal --}}
@php
    $isAddModalOld = old('_employee_modal') === 'add';
@endphp
<dialog class="ui-native-dialog ui-density-modal" id="addEmployeeModal" aria-labelledby="addEmployeeModalTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route($resolvedPrefix.'.store') }}" x-data="{ accountMode: @js($isAddModalOld ? old('account_mode', EmployeeAccountService::MODE_NONE) : EmployeeAccountService::MODE_NONE) }">
            @csrf
            <input type="hidden" name="_employee_modal" value="add">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 id="addEmployeeModalTitle" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('ga.actions.add_employee_full') }}</h2>
                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                </div>
                <div class="modal-body tw:space-y-3 tw:text-ui-xs">
                    <div>
                        <label for="add-emp-name" class="ui-label tw:mb-1 tw:font-semibold">{{ __('common.fields.full_name') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span></label>
                        <input id="add-emp-name" type="text" name="name" maxlength="150" value="{{ $isAddModalOld ? old('name') : '' }}" class="ui-input ui-input--sm" required placeholder="{{ __('ga.review.name_example') }}">
                    </div>
                    <div>
                        <label for="add-emp-npk" class="ui-label tw:mb-1 tw:font-semibold">{{ __('ga.employees.npk') }}</label>
                        <input id="add-emp-npk" type="text" name="npk" maxlength="40" value="{{ $isAddModalOld ? old('npk') : '' }}" class="ui-input ui-input--sm ui-tabular-nums" placeholder="{{ __('ga.employees.npk_placeholder') }}">
                    </div>
                    <div>
                        <x-ui.searchable-select
                            name="department_id"
                            id="add-emp-dept"
                            :label="__('local_invoice.labels.department')"
                            :placeholder="__('departments.fields.target_department_placeholder')"
                            :options="$activeDepartmentOptions"
                            :value="$isAddModalOld ? old('department_id') : ''"
                            :error="$isAddModalOld ? $errors->first('department_id') : null"
                            :required="true"
                            :clearable="false"
                            size="sm"
                        />
                    </div>
                    <div>
                        <x-ui.searchable-select
                            name="bank_name"
                            id="bank_name_add"
                            :label="__('ga.review.bank')"
                            :placeholder="__('ga.review.choose_bank')"
                            :search-placeholder="__('ga.review.bank_search')"
                            :options="\App\Support\BankList::options($isAddModalOld ? old('bank_name') : null)"
                            :value="$isAddModalOld ? old('bank_name') : null"
                            required
                        />
                    </div>
                    <div>
                        <label for="add-emp-acc" class="ui-label tw:mb-1 tw:font-semibold">{{ __('ga.detail.bank_number') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span></label>
                        <input id="add-emp-acc" type="text" inputmode="numeric" autocomplete="off" maxlength="50" name="account_number" value="{{ $isAddModalOld ? old('account_number') : '' }}" class="ui-input ui-input--sm ui-tabular-nums" required placeholder="{{ __('ga.detail.bank_number') }}">
                    </div>
                    <div>
                        <label for="add-emp-holder" class="ui-label tw:mb-1 tw:font-semibold">{{ __('ga.review.account_holder') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span></label>
                        <input id="add-emp-holder" type="text" maxlength="150" name="account_holder_name" value="{{ $isAddModalOld ? old('account_holder_name') : '' }}" class="ui-input ui-input--sm" required placeholder="{{ __('local_invoice.labels.account_book') }}">
                    </div>
                    <div>
                        <label for="add-emp-bank-label" class="ui-label tw:mb-1 tw:font-semibold">{{ __('ga.bank_accounts.label_field') }}</label>
                        <input id="add-emp-bank-label" type="text" maxlength="60" name="bank_label" value="{{ $isAddModalOld ? old('bank_label') : '' }}" class="ui-input ui-input--sm" placeholder="{{ __('ga.bank_accounts.label_placeholder') }}">
                    </div>

                    {{-- Portal Account Provisioning / Linking --}}
                    <div class="tw:border-t tw:border-outline-variant tw:pt-3 tw:grid tw:gap-2.5">
                        <label for="add-emp-acc-mode" class="ui-label tw:mb-0.5 tw:font-semibold">
                            {{ __('ga.account.section_title') }}
                        </label>
                        <select id="add-emp-acc-mode" name="account_mode" x-model="accountMode" class="ui-select ui-select--sm">
                            <option value="none">{{ __('ga.account.mode_none') }}</option>
                            <option value="create_new">{{ __('ga.account.mode_create_new') }}</option>
                            <option value="link_existing">{{ __('ga.account.mode_link_existing') }}</option>
                        </select>

                        <div x-show="accountMode === 'create_new'" x-cloak class="tw:grid tw:gap-2">
                            <div>
                                <label for="add-emp-email" class="ui-label tw:mb-1 tw:font-semibold">{{ __('admin.copy.email_address') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span></label>
                                <input id="add-emp-email" type="email" name="account_email" maxlength="255" value="{{ $isAddModalOld ? old('account_email') : '' }}" x-bind:disabled="accountMode !== 'create_new'" x-bind:required="accountMode === 'create_new'" autocomplete="off" autocorrect="off" autocapitalize="none" spellcheck="false" class="ui-input ui-input--sm" placeholder="staff@astradaido.co.id">
                            </div>
                            <div>
                                <label for="add-emp-pass" class="ui-label tw:mb-1 tw:font-semibold">{{ __('admin.copy.initial_password') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span></label>
                                <input id="add-emp-pass" type="password" name="account_password" x-bind:disabled="accountMode !== 'create_new'" x-bind:required="accountMode === 'create_new'" minlength="12" autocomplete="new-password" class="ui-input ui-input--sm" placeholder="{{ __('admin.copy.minimum_12_characters') }}">
                            </div>
                            <div>
                                <label for="add-emp-pass-confirm" class="ui-label tw:mb-1 tw:font-semibold">{{ __('admin.copy.confirm_initial_password') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span></label>
                                <input id="add-emp-pass-confirm" type="password" name="account_password_confirmation" x-bind:disabled="accountMode !== 'create_new'" x-bind:required="accountMode === 'create_new'" minlength="12" autocomplete="new-password" class="ui-input ui-input--sm">
                            </div>
                        </div>

                        <div x-show="accountMode === 'link_existing'" x-cloak>
                            <label for="add-emp-link" class="ui-label tw:mb-1 tw:font-semibold">{{ __('ga.account.select_existing_user') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span></label>
                            <select id="add-emp-link" name="linked_user_id" x-bind:disabled="accountMode !== 'link_existing'" x-bind:required="accountMode === 'link_existing'" class="ui-select ui-select--sm">
                                <option value="">{{ __('ga.account.select_existing_placeholder') }}</option>
                                @foreach(($availableUsers ?? collect()) as $staffUser)
                                    <option value="{{ $staffUser->id }}" @selected($isAddModalOld && (int) old('linked_user_id') === (int) $staffUser->id)>
                                        {{ $staffUser->name }} ({{ $staffUser->email }} · {{ strtoupper($staffUser->role) }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer tw:gap-2">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>
                        <span>{{ __('local_invoice.actions.cancel') }}</span>
                    </x-ui.button>
                    <x-ui.button type="submit" variant="primary" size="sm">
                        <x-ui.icon name="plus" size="sm" />
                        <span>{{ __('ga.actions.save_employee') }}</span>
                    </x-ui.button>
                </div>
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
            if (dialog && window.AdasiModal && typeof window.AdasiModal.open === 'function') {
                window.AdasiModal.open(dialog);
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
