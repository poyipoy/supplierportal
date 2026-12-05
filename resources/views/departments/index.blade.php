@extends('layouts.app')
@section('title', __('departments.title'))
@section('page-title', __('departments.title'))

@section('content')
@php
    $resolvedPrefix = $routePrefix ?? 'admin.departments';
    $indexUrl = route($resolvedPrefix.'.index');

    $removeFilterUrl = static function (array $dropKeys) use ($indexUrl): string {
        $query = request()->query();
        foreach ($dropKeys as $key) {
            unset($query[$key]);
        }

        return $query === [] ? $indexUrl : $indexUrl.'?'.http_build_query($query);
    };

    $activeChips = [];
    if (($search ?? '') !== '') {
        $activeChips[] = [
            'key' => 'search',
            'label' => __('departments.filters.search_label'),
            'value' => (string) $search,
            'removeUrl' => $removeFilterUrl(['search']),
        ];
    }
    if (in_array($status ?? '', ['active', 'inactive'], true)) {
        $activeChips[] = [
            'key' => 'status',
            'label' => __('departments.filters.status_label'),
            'value' => $status === 'active' ? __('departments.status.active') : __('departments.status.inactive'),
            'removeUrl' => $removeFilterUrl(['status']),
        ];
    }

    $hasFilters = count($activeChips) > 0;
    $headSelectOptions = $headCandidates->map(static function ($candidate): array {
        $originDept = $candidate->departmentRef?->name ?? $candidate->department;

        return [
            'value' => $candidate->hash,
            'label' => $candidate->name,
            'sublabel' => $originDept ?: null,
            'searchKeywords' => trim($candidate->name.' '.($originDept ?? '')),
        ];
    })->values()->all();

    $reopenModalId = null;
    if ($errors->any()) {
        $oldModal = (string) old('_department_modal', '');
        if ($oldModal === 'add') {
            $reopenModalId = '#addDepartmentModal';
        } elseif (str_starts_with($oldModal, 'edit_')) {
            $reopenModalId = '#editDepartmentModal-'.substr($oldModal, 5);
        }
    }
    $isAddOld = old('_department_modal') === 'add';
@endphp

<div class="tw:grid tw:gap-6 tw:pb-12"@if($reopenModalId) data-reopen-department-modal="{{ $reopenModalId }}"@endif>
    <x-ui.page-header
        :title="__('departments.title')"
        :description="__('departments.subtitle')"
        :eyebrow="__('navigation.master_data')"
    >
        <x-slot:actions>
            @if(auth()->user()?->isFinance() || auth()->user()?->isAdmin())
                <x-ui.button :href="route('finance.approval-settings.index')" variant="outline" size="sm">
                    <x-ui.icon name="sliders-horizontal" size="sm" />
                    <span>{{ __('navigation.approval_settings') }}</span>
                </x-ui.button>
            @endif
            <x-ui.button type="button" variant="primary" size="sm" data-ui-modal-open="#addDepartmentModal">
                <x-ui.icon name="plus" size="sm" />
                <span>{{ __('departments.actions.add') }}</span>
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
        <x-ui.alert tone="error" :title="__('js.async_form.errors_title')">
            <ul class="tw:m-0 tw:ps-4 tw:grid tw:gap-1 tw:text-ui-xs">
                @foreach($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </x-ui.alert>
    @endif

    <x-ui.filter-bar
        id="departmentsFilterForm"
        :action="$indexUrl"
        :aria-label="__('departments.title')"
        :has-active-filters="$hasFilters"
        :reset-url="$indexUrl"
        :reset-label="__('common.actions.reset')"
        :submit-label="__('common.filters.apply')"
    >
        <x-slot:search>
            <label for="department-search" class="tw:sr-only">{{ __('departments.filters.search_label') }}</label>
            <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
            <input
                type="search"
                id="department-search"
                name="search"
                class="ui-input ui-input--sm ui-filter-bar__search-input"
                placeholder="{{ __('departments.filters.search_placeholder') }}"
                value="{{ $search ?? '' }}"
                maxlength="100"
                autocomplete="off"
                autocorrect="off"
                autocapitalize="none"
                spellcheck="false"
                enterkeyhint="search"
            >
        </x-slot:search>

        <x-slot:filters>
            <label for="department-status-filter" class="tw:sr-only">{{ __('departments.filters.status_label') }}</label>
            <select id="department-status-filter" name="status" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-44">
                <option value="">{{ __('departments.status.all') }}</option>
                <option value="active" @selected(($status ?? '') === 'active')>{{ __('departments.status.active') }}</option>
                <option value="inactive" @selected(($status ?? '') === 'inactive')>{{ __('departments.status.inactive') }}</option>
            </select>
        </x-slot:filters>

        <x-slot:chips>
            <x-ui.filter-chips :items="$activeChips" :clear-url="$indexUrl" />
        </x-slot:chips>
    </x-ui.filter-bar>

    <x-ui.data-table
        :title="__('departments.title')"
        :empty="$departments->isEmpty()"
        :scrollLabel="__('departments.title')"
    >
        <x-slot:emptyState>
            @if(($totalDepartmentCount ?? 0) === 0 && ! $hasFilters)
                <x-ui.empty-state
                    icon="network"
                    :title="__('departments.empty.no_departments_title')"
                    :description="__('departments.empty.no_departments_body')"
                >
                    <x-slot:action>
                        <x-ui.button type="button" variant="primary" size="sm" data-ui-modal-open="#addDepartmentModal">
                            <x-ui.icon name="plus" size="sm" />
                            <span>{{ __('departments.actions.add') }}</span>
                        </x-ui.button>
                    </x-slot:action>
                </x-ui.empty-state>
            @else
                <x-ui.empty-state
                    icon="search"
                    :title="__('departments.empty.no_match_title')"
                    :description="__('departments.empty.no_match_body')"
                    :actionUrl="$indexUrl"
                    :actionText="__('common.actions.reset')"
                />
            @endif
        </x-slot:emptyState>

        <x-slot:cards>
            @foreach($departments as $dept)
                @php
                    $isInvalidHead = $dept->hasInvalidHead();
                @endphp
                <article class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-3.5 tw:grid tw:gap-2.5">
                    <div class="tw:flex tw:items-start tw:justify-between tw:gap-2">
                        <div class="tw:min-w-0">
                            <a href="{{ route($resolvedPrefix.'.show', $dept) }}" class="tw:text-ui-sm tw:font-bold tw:text-on-surface tw:no-underline tw:hover:text-primary tw:hover:underline ui-focus-ring tw:rounded-xs">
                                {{ $dept->name }}
                            </a>
                            @if($dept->dept_head_approval_mode && $dept->dept_head_approval_mode !== \App\Models\Department::DEPT_HEAD_MODE_DEFAULT)
                                <div class="tw:mt-1">
                                    <x-ui.status-chip :tone="$dept->dept_head_approval_mode === \App\Models\Department::DEPT_HEAD_MODE_REQUIRED ? 'warning' : 'info'">
                                        {{ \App\Models\Department::deptHeadModeLabel($dept->dept_head_approval_mode) }}
                                    </x-ui.status-chip>
                                </div>
                            @endif
                            <div class="tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">
                                @if($dept->head)
                                    <span class="tw:font-semibold tw:text-on-surface">{{ $dept->head->name }}</span>
                                    @if($isInvalidHead)
                                        <span class="tw:ms-1">
                                            <x-ui.status-chip tone="warning">{{ __('departments.status.invalid_head') }}</x-ui.status-chip>
                                        </span>
                                    @endif
                                @else
                                    <span>{{ __('departments.status.no_head') }}</span>
                                @endif
                            </div>
                        </div>
                        <x-ui.status-chip :tone="$dept->is_active ? 'success' : 'neutral'">
                            {{ __($dept->is_active ? 'departments.status.active' : 'departments.status.inactive') }}
                        </x-ui.status-chip>
                    </div>

                    @php
                        $cardDropdownId = 'dd-dept-card-'.$dept->hash;
                        $cardTriggerId = 'dd-dept-card-trigger-'.$dept->hash;
                    @endphp
                    <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:border-t tw:border-outline-variant tw:pt-2.5">
                        <span class="tw:text-ui-xs tw:text-on-surface-variant">
                            {{ __('departments.fields.active_members') }}:
                            <strong class="ui-tabular-nums tw:text-on-surface">{{ number_format((int) ($dept->active_employees_count ?? 0)) }}</strong>
                        </span>
                        <div class="tw:inline-flex tw:items-center tw:gap-1.5">
                            <a href="{{ route($resolvedPrefix.'.show', $dept) }}" class="ui-data-action ui-data-action--primary ui-focus-ring">
                                <span>{{ __('departments.actions.detail') }}</span><span class="tw:sr-only"> {{ $dept->name }}</span>
                            </a>
                            <div class="dropdown">
                                <button
                                    id="{{ $cardTriggerId }}"
                                    type="button"
                                    class="ui-data-action ui-data-action--neutral ui-focus-ring dropdown-toggle"
                                    data-ui-dropdown-trigger
                                    popovertarget="{{ $cardDropdownId }}"
                                    aria-controls="{{ $cardDropdownId }}"
                                    aria-haspopup="menu"
                                    aria-expanded="false"
                                >
                                    <span>{{ __('departments.actions.more') }}</span><span class="tw:sr-only"> {{ $dept->name }}</span>
                                </button>
                                <ul id="{{ $cardDropdownId }}" popover="auto" data-ui-dropdown-menu role="menu" aria-labelledby="{{ $cardTriggerId }}" class="dropdown-menu dropdown-menu-end">
                                    <li role="none">
                                        <button
                                            type="button"
                                            role="menuitem"
                                            class="dropdown-item"
                                            data-ui-modal-open="#editDepartmentModal-{{ $dept->hash }}"
                                        >
                                            {{ __('departments.actions.edit') }}
                                        </button>
                                    </li>
                                    <li role="none">
                                        <form
                                            method="POST"
                                            action="{{ route($resolvedPrefix.'.status', $dept) }}"
                                            class="tw:m-0"
                                            data-track-unsaved="false"
                                        >
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="is_active" value="{{ $dept->is_active ? '0' : '1' }}">
                                            <button
                                                type="submit"
                                                role="menuitem"
                                                class="dropdown-item"
                                                data-department-confirm
                                                data-confirm-danger="{{ $dept->is_active ? '1' : '0' }}"
                                                data-confirm-title="{{ __($dept->is_active ? 'departments.confirm.deactivate_title' : 'departments.confirm.activate_title') }}"
                                                data-confirm-text="{{ __($dept->is_active ? 'departments.confirm.deactivate_text' : 'departments.confirm.activate_text') }}"
                                                data-confirm-label="{{ __($dept->is_active ? 'departments.actions.deactivate' : 'departments.actions.activate') }}"
                                                data-confirm-cancel="{{ __('departments.actions.cancel') }}"
                                            >
                                                {{ __($dept->is_active ? 'departments.actions.deactivate' : 'departments.actions.activate') }}
                                            </button>
                                        </form>
                                    </li>
                                    <li role="none">
                                        <form
                                            method="POST"
                                            action="{{ route($resolvedPrefix.'.destroy', $dept) }}"
                                            class="tw:m-0"
                                            data-track-unsaved="false"
                                        >
                                            @csrf
                                            @method('DELETE')
                                            <button
                                                type="submit"
                                                role="menuitem"
                                                class="dropdown-item tw:text-error"
                                                data-department-confirm
                                                data-confirm-danger="1"
                                                data-confirm-title="{{ __('departments.confirm.delete_title') }}"
                                                data-confirm-text="{{ __('departments.confirm.delete_text', ['name' => $dept->name]) }}"
                                                data-confirm-label="{{ __('departments.actions.delete') }}"
                                                data-confirm-cancel="{{ __('departments.actions.cancel') }}"
                                            >
                                                {{ __('departments.actions.delete') }}
                                            </button>
                                        </form>
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </article>
            @endforeach
        </x-slot:cards>

        <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full">
            <thead>
                <tr>
                    <th scope="col">{{ __('departments.fields.name') }}</th>
                    <th scope="col">{{ __('departments.fields.head') }}</th>
                    <th scope="col" class="tw:text-end tw:whitespace-nowrap">{{ __('departments.fields.active_members') }}</th>
                    <th scope="col">{{ __('departments.fields.status') }}</th>
                    <th scope="col" class="tw:text-end tw:whitespace-nowrap">{{ __('common.table.action') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($departments as $dept)
                    @php
                        $isInvalidHead = $dept->hasInvalidHead();
                        $dropdownId = 'dd-dept-'.$dept->hash;
                        $dropdownTriggerId = 'dd-dept-trigger-'.$dept->hash;
                    @endphp
                    <tr>
                        <td>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                                <a href="{{ route($resolvedPrefix.'.show', $dept) }}" class="tw:font-bold tw:text-ui-sm tw:text-on-surface tw:no-underline tw:hover:text-primary tw:hover:underline ui-focus-ring tw:rounded-xs">
                                    {{ $dept->name }}
                                </a>
                                @if($dept->dept_head_approval_mode && $dept->dept_head_approval_mode !== \App\Models\Department::DEPT_HEAD_MODE_DEFAULT)
                                    <x-ui.status-chip :tone="$dept->dept_head_approval_mode === \App\Models\Department::DEPT_HEAD_MODE_REQUIRED ? 'warning' : 'info'">
                                        {{ \App\Models\Department::deptHeadModeLabel($dept->dept_head_approval_mode) }}
                                    </x-ui.status-chip>
                                @endif
                            </div>
                        </td>
                        <td>
                            @if($dept->head)
                                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                                    <span class="tw:font-semibold tw:text-on-surface">{{ $dept->head->name }}</span>
                                    @if($isInvalidHead)
                                        <x-ui.status-chip tone="warning">{{ __('departments.status.invalid_head') }}</x-ui.status-chip>
                                    @endif
                                </div>
                            @else
                                <span class="tw:text-on-surface-variant">{{ __('departments.status.no_head') }}</span>
                            @endif
                        </td>
                        <td class="tw:text-end ui-tabular-nums tw:font-semibold tw:text-on-surface">
                            {{ number_format((int) ($dept->active_employees_count ?? 0)) }}
                        </td>
                        <td>
                            <x-ui.status-chip :tone="$dept->is_active ? 'success' : 'neutral'">
                                {{ __($dept->is_active ? 'departments.status.active' : 'departments.status.inactive') }}
                            </x-ui.status-chip>
                        </td>
                        <td class="tw:text-end tw:whitespace-nowrap">
                            <div class="tw:inline-flex tw:items-center tw:justify-end tw:gap-1.5">
                                <a
                                    href="{{ route($resolvedPrefix.'.show', $dept) }}"
                                    class="ui-data-action ui-data-action--primary ui-motion ui-focus-ring tw:gap-1.5"
                                >
                                    <x-ui.icon name="eye" size="sm" class="tw:shrink-0" />
                                    <span>{{ __('departments.actions.detail') }}</span><span class="tw:sr-only"> {{ $dept->name }}</span>
                                </a>

                                <div class="dropdown">
                                    <button
                                        id="{{ $dropdownTriggerId }}"
                                        type="button"
                                        class="ui-data-action ui-data-action--neutral ui-focus-ring dropdown-toggle"
                                        data-ui-dropdown-trigger
                                        popovertarget="{{ $dropdownId }}"
                                        aria-controls="{{ $dropdownId }}"
                                        aria-haspopup="menu"
                                        aria-expanded="false"
                                    >
                                        <span>{{ __('departments.actions.more') }}</span><span class="tw:sr-only"> {{ $dept->name }}</span>
                                    </button>
                                    <ul id="{{ $dropdownId }}" popover="auto" data-ui-dropdown-menu role="menu" aria-labelledby="{{ $dropdownTriggerId }}" class="dropdown-menu dropdown-menu-end">
                                        <li role="none">
                                            <button
                                                type="button"
                                                role="menuitem"
                                                class="dropdown-item"
                                                data-ui-modal-open="#editDepartmentModal-{{ $dept->hash }}"
                                            >
                                                {{ __('departments.actions.edit') }}
                                            </button>
                                        </li>
                                        <li role="none">
                                            <form
                                                method="POST"
                                                action="{{ route($resolvedPrefix.'.status', $dept) }}"
                                                class="tw:m-0"
                                                data-track-unsaved="false"
                                            >
                                                @csrf
                                                @method('PATCH')
                                                <input type="hidden" name="is_active" value="{{ $dept->is_active ? '0' : '1' }}">
                                                <button
                                                    type="submit"
                                                    role="menuitem"
                                                    class="dropdown-item"
                                                    data-department-confirm
                                                    data-confirm-danger="{{ $dept->is_active ? '1' : '0' }}"
                                                    data-confirm-title="{{ __($dept->is_active ? 'departments.confirm.deactivate_title' : 'departments.confirm.activate_title') }}"
                                                    data-confirm-text="{{ __($dept->is_active ? 'departments.confirm.deactivate_text' : 'departments.confirm.activate_text') }}"
                                                    data-confirm-label="{{ __($dept->is_active ? 'departments.actions.deactivate' : 'departments.actions.activate') }}"
                                                    data-confirm-cancel="{{ __('departments.actions.cancel') }}"
                                                >
                                                    {{ __($dept->is_active ? 'departments.actions.deactivate' : 'departments.actions.activate') }}
                                                </button>
                                            </form>
                                        </li>
                                        <li role="none">
                                            <form
                                                method="POST"
                                                action="{{ route($resolvedPrefix.'.destroy', $dept) }}"
                                                class="tw:m-0"
                                                data-track-unsaved="false"
                                            >
                                                @csrf
                                                @method('DELETE')
                                                <button
                                                    type="submit"
                                                    role="menuitem"
                                                    class="dropdown-item tw:text-error"
                                                    data-department-confirm
                                                    data-confirm-danger="1"
                                                    data-confirm-title="{{ __('departments.confirm.delete_title') }}"
                                                    data-confirm-text="{{ __('departments.confirm.delete_text', ['name' => $dept->name]) }}"
                                                    data-confirm-label="{{ __('departments.actions.delete') }}"
                                                    data-confirm-cancel="{{ __('departments.actions.cancel') }}"
                                                >
                                                    {{ __('departments.actions.delete') }}
                                                </button>
                                            </form>
                                        </li>
                                    </ul>
                                </div>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        @if($departments->hasPages())
            <x-slot:pagination>
                {{ $departments->onEachSide(1)->links() }}
            </x-slot:pagination>
        @endif
    </x-ui.data-table>
</div>

{{-- Create Department Modal --}}
<dialog class="ui-native-dialog ui-density-modal" id="addDepartmentModal" aria-labelledby="addDepartmentModalTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route($resolvedPrefix.'.store') }}">
            @csrf
            <input type="hidden" name="_department_modal" value="add">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 id="addDepartmentModalTitle" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('departments.actions.add') }}</h2>
                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                </div>
                <div class="modal-body tw:space-y-4 tw:text-ui-xs">
                    <div>
                        <label for="add-department-name" class="ui-label tw:mb-1 tw:font-semibold">
                            {{ __('departments.fields.name') }}
                            <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                        </label>
                        <input
                            id="add-department-name"
                            type="text"
                            name="name"
                            maxlength="100"
                            value="{{ $isAddOld ? old('name') : '' }}"
                            class="ui-input ui-input--sm"
                            placeholder="{{ __('departments.fields.name_placeholder') }}"
                            @if($isAddOld && $errors->has('name')) aria-invalid="true" aria-describedby="add-department-name-error" @endif
                            autofocus
                            required
                        >
                        @if($isAddOld && $errors->has('name'))
                            <p id="add-department-name-error" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">
                                {{ $errors->first('name') }}
                            </p>
                        @endif
                    </div>

                    <div>
                        <x-ui.searchable-select
                            name="head_employee_id"
                            id="add-department-head"
                            :label="__('departments.fields.head')"
                            :placeholder="__('departments.fields.head_placeholder')"
                            :options="$headSelectOptions"
                            :value="$isAddOld ? old('head_employee_id') : ''"
                            :error="$isAddOld ? $errors->first('head_employee_id') : null"
                            :clearable="true"
                            size="sm"
                        />
                    </div>
                    @if(auth()->user()?->isFinance() || auth()->user()?->isAdmin())
                        <div>
                            <label for="add-department-approval-mode" class="ui-label tw:mb-1 tw:font-semibold">
                                {{ __('departments.fields.dept_head_approval_mode') }}
                            </label>
                            <select id="add-department-approval-mode" name="dept_head_approval_mode" class="ui-select ui-select--sm">
                                @foreach(\App\Models\Department::DEPT_HEAD_MODES as $modeOption)
                                    <option value="{{ $modeOption }}" @selected(($isAddOld ? old('dept_head_approval_mode', \App\Models\Department::DEPT_HEAD_MODE_DEFAULT) : \App\Models\Department::DEPT_HEAD_MODE_DEFAULT) === $modeOption)>
                                        {{ __('departments.dept_head_modes.'.$modeOption) }}
                                    </option>
                                @endforeach
                            </select>
                            <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('departments.fields.dept_head_approval_mode_help') }}</p>
                        </div>
                    @endif
                </div>
                <div class="modal-footer tw:gap-2">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>
                        <span>{{ __('departments.actions.cancel') }}</span>
                    </x-ui.button>
                    <x-ui.button type="submit" variant="primary" size="sm">
                        <x-ui.icon name="plus" size="sm" />
                        <span>{{ __('departments.actions.create') }}</span>
                    </x-ui.button>
                </div>
            </div>
        </form>
    </div>
</dialog>

{{-- Edit Department Modals --}}
@foreach($departments as $dept)
    @php
        $isEditOld = old('_department_modal') === 'edit_'.$dept->hash;
        $editNameVal = $isEditOld ? old('name', $dept->name) : $dept->name;
        $defaultHeadHash = $dept->hasValidHead() ? ($dept->head?->hash ?? '') : '';
        $editHeadVal = $isEditOld ? (string) old('head_employee_id', $defaultHeadHash) : $defaultHeadHash;
    @endphp
    <dialog class="ui-native-dialog ui-density-modal" id="editDepartmentModal-{{ $dept->hash }}" aria-labelledby="editDepartmentModalTitle-{{ $dept->hash }}" closedby="any">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="POST" action="{{ route($resolvedPrefix.'.update', $dept) }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="_department_modal" value="edit_{{ $dept->hash }}">
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 id="editDepartmentModalTitle-{{ $dept->hash }}" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('departments.actions.edit') }}</h2>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                    </div>
                    <div class="modal-body tw:space-y-4 tw:text-ui-xs">
                        @if($dept->hasInvalidHead())
                            <x-ui.alert tone="warning">{{ __('departments.status.head_inactive_notice') }}</x-ui.alert>
                        @endif

                        <div>
                            <label for="edit-department-name-{{ $dept->hash }}" class="ui-label tw:mb-1 tw:font-semibold">
                                {{ __('departments.fields.name') }}
                                <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                            </label>
                            <input
                                id="edit-department-name-{{ $dept->hash }}"
                                type="text"
                                name="name"
                                maxlength="100"
                                value="{{ $editNameVal }}"
                                class="ui-input ui-input--sm"
                                @if($isEditOld && $errors->has('name')) aria-invalid="true" aria-describedby="edit-department-name-error-{{ $dept->hash }}" @endif
                                autofocus
                                required
                            >
                            @if($isEditOld && $errors->has('name'))
                                <p id="edit-department-name-error-{{ $dept->hash }}" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">
                                    {{ $errors->first('name') }}
                                </p>
                            @endif
                        </div>

                        <div>
                            <x-ui.searchable-select
                                name="head_employee_id"
                                id="edit-department-head-{{ $dept->hash }}"
                                :label="__('departments.fields.head')"
                                :placeholder="__('departments.fields.head_placeholder')"
                                :options="$headSelectOptions"
                                :value="$editHeadVal"
                                :error="$isEditOld ? $errors->first('head_employee_id') : null"
                                :clearable="true"
                                size="sm"
                            />
                        </div>
                        @if(auth()->user()?->isFinance() || auth()->user()?->isAdmin())
                            @php $editModeVal = $isEditOld ? (string) old('dept_head_approval_mode', $dept->deptHeadApprovalMode()) : $dept->deptHeadApprovalMode(); @endphp
                            <div>
                                <label for="edit-department-approval-mode-{{ $dept->hash }}" class="ui-label tw:mb-1 tw:font-semibold">
                                    {{ __('departments.fields.dept_head_approval_mode') }}
                                </label>
                                <select id="edit-department-approval-mode-{{ $dept->hash }}" name="dept_head_approval_mode" class="ui-select ui-select--sm">
                                    @foreach(\App\Models\Department::DEPT_HEAD_MODES as $modeOption)
                                        <option value="{{ $modeOption }}" @selected($editModeVal === $modeOption)>
                                            {{ __('departments.dept_head_modes.'.$modeOption) }}
                                        </option>
                                    @endforeach
                                </select>
                                <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('departments.fields.dept_head_approval_mode_help') }}</p>
                            </div>
                        @endif
                    </div>
                    <div class="modal-footer tw:gap-2">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>
                            <span>{{ __('departments.actions.cancel') }}</span>
                        </x-ui.button>
                        <x-ui.button type="submit" variant="primary" size="sm">
                            <span>{{ __('departments.actions.save') }}</span>
                        </x-ui.button>
                    </div>
                </div>
            </form>
        </div>
    </dialog>
@endforeach

@once
@push('scripts')
<script>
    (function () {
        if (!window.__adasiDepartmentConfirmBound) {
            window.__adasiDepartmentConfirmBound = true;

            document.addEventListener('submit', async function (event) {
                const form = event.target;
                if (!(form instanceof HTMLFormElement)) return;
                const trigger = event.submitter instanceof HTMLElement && event.submitter.hasAttribute('data-department-confirm')
                    ? event.submitter
                    : form.querySelector('[data-department-confirm]');
                if (!(trigger instanceof HTMLElement)) return;

                if (form.dataset.confirmBypass === 'true') {
                    delete form.dataset.confirmBypass;
                    return;
                }

                event.preventDefault();
                event.stopImmediatePropagation();

                if (form.dataset.submitting === 'true' || form.dataset.confirmPending === 'true') return;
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
                        confirmed = window.confirm(text || title);
                    }
                } catch (_err) {
                    confirmed = false;
                } finally {
                    delete form.dataset.confirmPending;
                }

                if (confirmed) {
                    form.dataset.confirmBypass = 'true';
                    if (typeof form.requestSubmit === 'function') {
                        try {
                            form.requestSubmit(trigger.form === form && !trigger.disabled ? trigger : undefined);
                            return;
                        } catch (_err) {
                            // Fall through to standard submit below.
                        }
                    }
                    delete form.dataset.confirmBypass;
                    if (window.AdasiButton && typeof window.AdasiButton.submitForm === 'function') {
                        window.AdasiButton.submitForm(form, trigger);
                    } else {
                        form.submit();
                    }
                }
            }, true);
        }

        const reopenMarker = document.querySelector('[data-reopen-department-modal]');
        const reopenSelector = reopenMarker ? reopenMarker.getAttribute('data-reopen-department-modal') : '';
        if (reopenSelector) {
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
        }
    })();
</script>
@endpush
@endonce
@endsection
