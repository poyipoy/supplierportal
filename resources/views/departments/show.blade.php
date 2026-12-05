@extends('layouts.app')
@section('title', $department->name.' | '.__('departments.title'))
@section('page-title', $department->name)

@section('content')
@php
    $resolvedPrefix = $routePrefix ?? 'admin.departments';
    $showUrl = route($resolvedPrefix.'.show', $department);
    $activeCount = (int) ($department->active_employees_count ?? 0);
    $totalCount = (int) ($department->employees_count ?? 0);
    $inactiveCount = max(0, $totalCount - $activeCount);
    $isInvalidHead = $department->hasInvalidHead();

    $headSelectOptions = $headCandidates->map(static function ($candidate): array {
        $originDept = $candidate->departmentRef?->name ?? $candidate->department;

        return [
            'value' => $candidate->hash,
            'label' => $candidate->name,
            'sublabel' => $originDept ?: null,
            'searchKeywords' => trim($candidate->name.' '.($originDept ?? '')),
        ];
    })->values()->all();

    $assignableEmployeeOptions = $assignableEmployees->map(static function ($emp): array {
        $originDept = $emp->departmentRef?->name ?? $emp->department;

        return [
            'value' => $emp->hash,
            'label' => $emp->name,
            'sublabel' => $originDept ?: null,
            'badge' => $emp->is_active ? null : __('departments.status.inactive'),
            'badgeTone' => 'neutral',
            'searchKeywords' => trim($emp->name.' '.($originDept ?? '')),
        ];
    })->values()->all();

    $moveTargetOptions = $otherActiveDepartments->map(static fn ($target): array => [
        'value' => $target->hash,
        'label' => $target->name,
    ])->values()->all();

    $moveActionUrls = $otherActiveDepartments->mapWithKeys(static fn ($target): array => [
        $target->hash => route($resolvedPrefix.'.members.store', $target),
    ])->all();

    $isEditOld = old('_department_modal') === 'edit_show';
    $defaultHeadHash = $department->hasValidHead() ? ($department->head?->hash ?? '') : '';
    $editNameVal = $isEditOld ? old('name', $department->name) : $department->name;
    $editHeadVal = $isEditOld ? (string) old('head_employee_id', $defaultHeadHash) : $defaultHeadHash;
    $editModeVal = $isEditOld ? (string) old('dept_head_approval_mode', $department->dept_head_approval_mode ?? \App\Models\Department::DEPT_HEAD_MODE_DEFAULT) : (string) ($department->dept_head_approval_mode ?? \App\Models\Department::DEPT_HEAD_MODE_DEFAULT);
    $reopenEdit = $errors->any() && $isEditOld;
@endphp

<div class="tw:grid tw:gap-6 tw:pb-12"@if($reopenEdit) data-reopen-edit-modal="1"@endif>
    <x-ui.page-header
        :title="$department->name"
        :eyebrow="__('departments.title')"
    >
        <x-slot:status>
            <x-ui.status-chip :tone="$department->is_active ? 'success' : 'neutral'">
                {{ __($department->is_active ? 'departments.status.active' : 'departments.status.inactive') }}
            </x-ui.status-chip>
        </x-slot:status>

        <x-slot:actions>
            <x-ui.button :href="route($resolvedPrefix.'.index')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('departments.actions.back_to_list') }}</span>
            </x-ui.button>

            <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-open="#editDepartmentModal">
                <x-ui.icon name="pencil" size="sm" />
                <span>{{ __('departments.actions.edit') }}</span>
            </x-ui.button>

            <form
                method="POST"
                action="{{ route($resolvedPrefix.'.status', $department) }}"
                class="tw:inline"
                data-track-unsaved="false"
            >
                @csrf
                @method('PATCH')
                <input type="hidden" name="is_active" value="{{ $department->is_active ? '0' : '1' }}">
                <x-ui.button
                    type="submit"
                    :variant="$department->is_active ? 'danger' : 'primary'"
                    size="sm"
                    data-department-confirm
                    data-confirm-danger="{{ $department->is_active ? '1' : '0' }}"
                    data-confirm-title="{{ __($department->is_active ? 'departments.confirm.deactivate_title' : 'departments.confirm.activate_title') }}"
                    data-confirm-text="{{ __($department->is_active ? 'departments.confirm.deactivate_text' : 'departments.confirm.activate_text') }}"
                    data-confirm-label="{{ __($department->is_active ? 'departments.actions.deactivate' : 'departments.actions.activate') }}"
                    data-confirm-cancel="{{ __('departments.actions.cancel') }}"
                >
                    <span>{{ __($department->is_active ? 'departments.actions.deactivate' : 'departments.actions.activate') }}</span>
                </x-ui.button>
            </form>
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

    @if($isInvalidHead)
        <x-ui.alert tone="warning">{{ __('departments.status.head_inactive_notice') }}</x-ui.alert>
    @endif

    {{-- Summary Card --}}
    <x-ui.card :title="__('departments.sections.summary')">
        <dl class="tw:m-0 tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:lg:grid-cols-4 tw:gap-4 tw:text-ui-xs">
            <div>
                <dt class="tw:text-on-surface-variant">{{ __('departments.fields.name') }}</dt>
                <dd class="tw:m-0 tw:mt-1 tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ $department->name }}</dd>
            </div>
            <div>
                <dt class="tw:text-on-surface-variant">{{ __('departments.fields.head') }}</dt>
                <dd class="tw:m-0 tw:mt-1 tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                    @if($department->head)
                        <span class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $department->head->name }}</span>
                        @if($isInvalidHead)
                            <x-ui.status-chip tone="warning">{{ __('departments.status.invalid_head') }}</x-ui.status-chip>
                        @endif
                    @else
                        <span class="tw:text-on-surface-variant">{{ __('departments.status.no_head') }}</span>
                    @endif
                </dd>
            </div>
            <div>
                <dt class="tw:text-on-surface-variant">{{ __('departments.fields.active_members') }}</dt>
                <dd class="tw:m-0 tw:mt-1 tw:text-ui-sm tw:font-bold tw:text-primary ui-tabular-nums">{{ number_format($activeCount) }}</dd>
            </div>
            <div>
                <dt class="tw:text-on-surface-variant">{{ __('departments.fields.inactive_members') }}</dt>
                <dd class="tw:m-0 tw:mt-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface-variant ui-tabular-nums">{{ number_format($inactiveCount) }}</dd>
            </div>
            <div class="tw:sm:col-span-2 tw:lg:col-span-4 tw:border-t tw:border-outline-variant tw:pt-3">
                <dt class="tw:text-on-surface-variant">{{ __('departments.fields.dept_head_approval_mode') }}</dt>
                <dd class="tw:m-0 tw:mt-1 tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <x-ui.status-chip :tone="$department->dept_head_approval_mode === \App\Models\Department::DEPT_HEAD_MODE_REQUIRED ? 'warning' : ($department->dept_head_approval_mode === \App\Models\Department::DEPT_HEAD_MODE_EXEMPT ? 'info' : 'neutral')">
                        {{ \App\Models\Department::deptHeadModeLabel($department->dept_head_approval_mode ?? \App\Models\Department::DEPT_HEAD_MODE_DEFAULT) }}
                    </x-ui.status-chip>
                    @if(auth()->user()?->isFinance() || auth()->user()?->isAdmin())
                        <a href="{{ route('finance.approval-settings.index') }}" class="tw:text-ui-xs tw:font-semibold tw:text-primary tw:underline">
                            {{ __('navigation.approval_settings') }}
                        </a>
                    @endif
                </dd>
            </div>
        </dl>
    </x-ui.card>

    {{-- Add Member Card --}}
    <x-ui.card :title="__('departments.actions.add_member')" :description="__('departments.sections.members_subtitle')">
        @if(! $department->is_active)
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('departments.sections.add_member_inactive_note') }}</p>
        @elseif(empty($assignableEmployeeOptions))
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('departments.sections.no_other_employees') }}</p>
        @else
            <form method="POST" action="{{ route($resolvedPrefix.'.members.store', $department) }}" class="tw:flex tw:flex-col tw:sm:flex-row tw:sm:items-end tw:gap-3">
                @csrf
                <div class="tw:flex-1 tw:min-w-0">
                    <x-ui.searchable-select
                        name="employee_id"
                        id="add-member-employee-select"
                        :label="__('departments.fields.employee')"
                        :placeholder="__('departments.fields.employee_placeholder')"
                        :options="$assignableEmployeeOptions"
                        :error="$errors->first('employee_id')"
                        :required="true"
                        size="sm"
                    />
                </div>
                <div class="tw:shrink-0">
                    <x-ui.button type="submit" variant="primary" size="sm">
                        <x-ui.icon name="user-plus" size="sm" />
                        <span>{{ __('departments.actions.add_member') }}</span>
                    </x-ui.button>
                </div>
            </form>
        @endif
    </x-ui.card>

    {{-- Members Filter --}}
    @php
        $memberChips = [];
        if (($memberSearch ?? '') !== '') {
            $memberChips[] = [
                'key' => 'search',
                'label' => __('departments.filters.search_label'),
                'value' => (string) $memberSearch,
                'removeUrl' => $showUrl,
            ];
        }
    @endphp
    <x-ui.filter-bar
        id="departmentMembersFilterForm"
        :action="$showUrl"
        :aria-label="__('departments.sections.members')"
        :has-active-filters="count($memberChips) > 0"
        :reset-url="$showUrl"
        :reset-label="__('common.actions.reset')"
        :submit-label="__('common.filters.apply')"
    >
        <x-slot:search>
            <label for="department-member-search" class="tw:sr-only">{{ __('departments.filters.search_label') }}</label>
            <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
            <input
                type="search"
                id="department-member-search"
                name="search"
                class="ui-input ui-input--sm ui-filter-bar__search-input"
                placeholder="{{ __('departments.filters.member_search_placeholder') }}"
                value="{{ $memberSearch ?? '' }}"
                maxlength="100"
                autocomplete="off"
                autocorrect="off"
                autocapitalize="none"
                spellcheck="false"
                enterkeyhint="search"
            >
        </x-slot:search>

        <x-slot:chips>
            <x-ui.filter-chips :items="$memberChips" :clear-url="$showUrl" />
        </x-slot:chips>
    </x-ui.filter-bar>

    {{-- Members Table --}}
    <x-ui.data-table
        :title="__('departments.sections.members')"
        :empty="$members->isEmpty()"
        :scrollLabel="__('departments.sections.members')"
    >
        <x-slot:emptyState>
            @if($totalCount === 0 && ($memberSearch ?? '') === '')
                <x-ui.empty-state
                    icon="users"
                    :title="__('departments.empty.no_members_title')"
                    :description="__('departments.empty.no_members_body')"
                />
            @else
                <x-ui.empty-state
                    icon="search"
                    :title="__('departments.empty.no_members_match_title')"
                    :description="__('departments.empty.no_members_match_body')"
                    :actionUrl="$showUrl"
                    :actionText="__('common.actions.reset')"
                />
            @endif
        </x-slot:emptyState>

        <x-slot:cards>
            @foreach($members as $member)
                <article class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-3.5 tw:grid tw:gap-2">
                    <div class="tw:flex tw:items-start tw:justify-between tw:gap-2">
                        <div class="tw:min-w-0">
                            <div class="tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ $member->name }}</div>
                            <div class="tw:text-ui-xs tw:text-on-surface-variant">
                                @if($member->user)
                                    {{ $member->user->email }}
                                @else
                                    {{ __('ga.account.not_linked') }}
                                @endif
                            </div>
                        </div>
                        <x-ui.status-chip :tone="$member->is_active ? 'success' : 'neutral'">
                            {{ __($member->is_active ? 'departments.status.active' : 'departments.status.inactive') }}
                        </x-ui.status-chip>
                    </div>
                    <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:border-t tw:border-outline-variant tw:pt-2">
                        <span class="tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">
                            {{ $member->bank_name }} · {{ $member->account_number }}
                        </span>
                        @if(! empty($moveTargetOptions))
                            <button
                                type="button"
                                class="ui-data-action ui-data-action--primary ui-focus-ring"
                                data-open-move-member
                                data-employee-hash="{{ $member->hash }}"
                                data-employee-name="{{ $member->name }}"
                            >
                                <span>{{ __('departments.actions.move_member') }}</span><span class="tw:sr-only"> {{ $member->name }}</span>
                            </button>
                        @endif
                    </div>
                </article>
            @endforeach
        </x-slot:cards>

        <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full">
            <thead>
                <tr>
                    <th scope="col">{{ __('departments.fields.employee') }}</th>
                    <th scope="col">{{ __('departments.fields.portal_account') }}</th>
                    <th scope="col">{{ __('departments.fields.bank_account') }}</th>
                    <th scope="col">{{ __('departments.fields.status') }}</th>
                    <th scope="col" class="tw:text-end tw:whitespace-nowrap">{{ __('common.table.action') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($members as $member)
                    <tr>
                        <td class="tw:font-bold tw:text-ui-sm tw:text-on-surface">{{ $member->name }}</td>
                        <td>
                            @if($member->user)
                                <div class="tw:grid tw:gap-0.5">
                                    <span class="tw:font-semibold tw:text-on-surface">{{ $member->user->email }}</span>
                                    <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ strtoupper($member->user->role) }}</span>
                                </div>
                            @else
                                <span class="tw:text-on-surface-variant">{{ __('ga.account.not_linked') }}</span>
                            @endif
                        </td>
                        <td>
                            <span class="tw:font-semibold tw:text-on-surface">{{ $member->bank_name }}</span>
                            <span class="tw:text-on-surface-variant ui-tabular-nums"> · {{ $member->account_number }}</span>
                        </td>
                        <td>
                            <x-ui.status-chip :tone="$member->is_active ? 'success' : 'neutral'">
                                {{ __($member->is_active ? 'departments.status.active' : 'departments.status.inactive') }}
                            </x-ui.status-chip>
                        </td>
                        <td class="tw:text-end tw:whitespace-nowrap">
                            @if(! empty($moveTargetOptions))
                                <button
                                    type="button"
                                    class="ui-data-action ui-data-action--primary ui-motion ui-focus-ring tw:gap-1.5"
                                    data-open-move-member
                                    data-employee-hash="{{ $member->hash }}"
                                    data-employee-name="{{ $member->name }}"
                                >
                                    <x-ui.icon name="arrow-right-left" size="sm" class="tw:shrink-0" />
                                    <span>{{ __('departments.actions.move_member') }}</span><span class="tw:sr-only"> {{ $member->name }}</span>
                                </button>
                            @else
                                <span class="tw:text-on-surface-variant">{{ __('departments.sections.no_other_active_departments') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        @if($members->hasPages())
            <x-slot:pagination>
                {{ $members->onEachSide(1)->links() }}
            </x-slot:pagination>
        @endif
    </x-ui.data-table>
</div>

{{-- Edit Department Modal --}}
<dialog class="ui-native-dialog ui-density-modal" id="editDepartmentModal" aria-labelledby="editDepartmentModalTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route($resolvedPrefix.'.update', $department) }}">
            @csrf
            @method('PUT')
            <input type="hidden" name="_department_modal" value="edit_show">
            <input type="hidden" name="_redirect_to" value="show">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 id="editDepartmentModalTitle" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('departments.actions.edit') }}</h2>
                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                </div>
                <div class="modal-body tw:space-y-4 tw:text-ui-xs">
                    @if($isInvalidHead)
                        <x-ui.alert tone="warning">{{ __('departments.status.head_inactive_notice') }}</x-ui.alert>
                    @endif

                    <div>
                        <label for="show-edit-department-name" class="ui-label tw:mb-1 tw:font-semibold">
                            {{ __('departments.fields.name') }}
                            <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                        </label>
                        <input
                            id="show-edit-department-name"
                            type="text"
                            name="name"
                            maxlength="100"
                            value="{{ $editNameVal }}"
                            class="ui-input ui-input--sm"
                            @if($isEditOld && $errors->has('name')) aria-invalid="true" aria-describedby="show-edit-department-name-error" @endif
                            autofocus
                            required
                        >
                        @if($isEditOld && $errors->has('name'))
                            <p id="show-edit-department-name-error" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">
                                {{ $errors->first('name') }}
                            </p>
                        @endif
                    </div>

                    <div>
                        <x-ui.searchable-select
                            name="head_employee_id"
                            id="show-edit-department-head"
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
                        <div>
                            <label for="show-edit-department-approval-mode" class="ui-label tw:mb-1 tw:font-semibold">
                                {{ __('departments.fields.dept_head_approval_mode') }}
                            </label>
                            <select
                                id="show-edit-department-approval-mode"
                                name="dept_head_approval_mode"
                                class="ui-select ui-select--sm"
                                aria-describedby="show-edit-department-approval-mode-help"
                            >
                                @foreach(\App\Models\Department::DEPT_HEAD_MODES as $modeKey)
                                    <option value="{{ $modeKey }}" @selected($editModeVal === $modeKey)>
                                        {{ \App\Models\Department::deptHeadModeLabel($modeKey) }}
                                    </option>
                                @endforeach
                            </select>
                            <p id="show-edit-department-approval-mode-help" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">
                                {{ __('departments.fields.dept_head_approval_mode_help') }}
                            </p>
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

{{-- Move Member Modal --}}
@if(! empty($moveTargetOptions))
<dialog class="ui-native-dialog ui-density-modal" id="moveMemberModal" aria-labelledby="moveMemberModalTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form id="moveMemberForm" method="POST" action="" data-move-action-urls="{{ json_encode($moveActionUrls, JSON_THROW_ON_ERROR) }}">
            @csrf
            <input type="hidden" id="moveMemberEmployeeHash" name="employee_id" value="">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 id="moveMemberModalTitle" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('departments.actions.move_member_title') }}</h2>
                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                </div>
                <div class="modal-body tw:space-y-4 tw:text-ui-xs">
                    <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3">
                        <span class="tw:block tw:text-on-surface-variant">{{ __('departments.fields.employee') }}</span>
                        <strong id="moveMemberEmployeeName" class="tw:block tw:mt-0.5 tw:text-ui-sm tw:text-on-surface"></strong>
                    </div>

                    <div>
                        <x-ui.searchable-select
                            name="target_department_hash"
                            id="move-member-target-dept"
                            :label="__('departments.fields.target_department')"
                            :placeholder="__('departments.fields.target_department_placeholder')"
                            :options="$moveTargetOptions"
                            :required="true"
                            size="sm"
                        />
                    </div>
                </div>
                <div class="modal-footer tw:gap-2">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>
                        <span>{{ __('departments.actions.cancel') }}</span>
                    </x-ui.button>
                    <x-ui.button type="submit" variant="primary" size="sm">
                        <span>{{ __('departments.actions.confirm_move') }}</span>
                    </x-ui.button>
                </div>
            </div>
        </form>
    </div>
</dialog>
@endif

@once
@push('scripts')
<script>
    (function () {
        if (!window.__adasiDepartmentShowConfirmBound) {
            window.__adasiDepartmentShowConfirmBound = true;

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

        const moveDialog = document.getElementById('moveMemberModal');
        const moveForm = document.getElementById('moveMemberForm');
        const moveHashInput = document.getElementById('moveMemberEmployeeHash');
        const moveNameLabel = document.getElementById('moveMemberEmployeeName');
        const moveTargetSelect = document.getElementById('move-member-target-dept');
        let moveActionUrls = {};
        if (moveForm && moveForm.dataset.moveActionUrls) {
            try {
                moveActionUrls = JSON.parse(moveForm.dataset.moveActionUrls) || {};
            } catch (_err) {
                moveActionUrls = {};
            }
        }

        document.addEventListener('click', function (event) {
            const btn = event.target instanceof Element ? event.target.closest('[data-open-move-member]') : null;
            if (!btn || !moveDialog || !moveForm || !moveHashInput || !moveNameLabel) return;

            moveHashInput.value = btn.getAttribute('data-employee-hash') || '';
            moveNameLabel.textContent = btn.getAttribute('data-employee-name') || '';

            window.dispatchEvent(new CustomEvent('set-select-value', {
                detail: { id: 'move-member-target-dept', value: '', silent: true }
            }));

            if (window.AdasiModal && typeof window.AdasiModal.open === 'function') {
                window.AdasiModal.open(moveDialog);
            } else if (typeof moveDialog.showModal === 'function' && !moveDialog.open) {
                moveDialog.showModal();
            }
        });

        if (moveForm && moveTargetSelect) {
            moveForm.addEventListener('submit', function (event) {
                const targetHash = moveTargetSelect.value;
                const actionUrl = moveActionUrls[targetHash];
                if (!actionUrl) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    const triggerBtn = document.getElementById('move-member-target-dept-trigger');
                    if (triggerBtn && typeof triggerBtn.focus === 'function') {
                        triggerBtn.focus();
                    }
                    return;
                }
                moveForm.action = actionUrl;
            }, true);
        }

        if (document.querySelector('[data-reopen-edit-modal="1"]')) {
            const openEdit = function () {
                const dialog = document.getElementById('editDepartmentModal');
                if (dialog && window.AdasiModal && typeof window.AdasiModal.open === 'function') {
                    window.AdasiModal.open(dialog);
                } else if (dialog && typeof dialog.showModal === 'function' && !dialog.open) {
                    dialog.showModal();
                }
            };
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', openEdit, { once: true });
            } else {
                openEdit();
            }
        }
    })();
</script>
@endpush
@endonce
@endsection
