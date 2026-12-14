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
    $editHeadLabel = $editHeadVal !== ''
        ? (string) ($headCandidates->firstWhere('hash', $editHeadVal)?->name ?? ($department->hasValidHead() ? ($department->head?->name ?? '') : ''))
        : '';
    $editModeVal = $isEditOld ? (string) old('dept_head_approval_mode', $department->dept_head_approval_mode ?? \App\Models\Department::DEPT_HEAD_MODE_DEFAULT) : (string) ($department->dept_head_approval_mode ?? \App\Models\Department::DEPT_HEAD_MODE_DEFAULT);
    $reopenEdit = $errors->any() && $isEditOld;
@endphp

@php
    $topTabs = [
        ['id' => 'department-record', 'label' => __('departments.sections.summary')],
        ['id' => 'department-add-member', 'label' => __('departments.actions.add_member')],
    ];
    $topActive = $errors->has('employee_id') && ! $isEditOld ? 'department-add-member' : 'department-record';
    $bottomTabs = [
        ['id' => 'department-members', 'label' => __('departments.sections.members'), 'count' => $totalCount],
    ];
@endphp

<x-ui.record-workspace
    id="department-ws"
    storage-key="department"
    :top-tabs="$topTabs"
    :top-active="$topActive"
    :bottom-tabs="$bottomTabs"
    bottom-active="department-members"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="$department->name"
            :eyebrow="__('departments.title')"
            :record-nav="$recordNav ?? null"
            menu-id="department-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="$department->is_active ? 'success' : 'neutral'" size="md">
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
    </x-slot:header>

    {{-- Header tab: the department record (General | Control). --}}
    <x-ui.record-pane id="department-record" :active="$topActive === 'department-record'">
        @if($reopenEdit)
            <div hidden data-reopen-edit-modal="1"></div>
        @endif

        @if(session('success'))
            <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
        @endif

        @if(session('error'))
            <x-ui.alert tone="error">{{ session('error') }}</x-ui.alert>
        @endif

        @if($errors->any() && $topActive === 'department-record')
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

        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('departments.fields.name')" :value="$department->name" />
                <x-ui.record-field :label="__('departments.fields.head')">
                    @if($department->head)
                        <span class="tw:inline-flex tw:flex-wrap tw:items-center tw:gap-1.5">
                            <span>{{ $department->head->name }}</span>
                            @if($isInvalidHead)
                                <x-ui.status-chip tone="warning">{{ __('departments.status.invalid_head') }}</x-ui.status-chip>
                            @endif
                        </span>
                    @else
                        <span class="tw:text-on-surface-variant">{{ __('departments.status.no_head') }}</span>
                    @endif
                </x-ui.record-field>
                <x-ui.record-field :label="__('departments.fields.dept_head_approval_mode')">
                    <span class="tw:inline-flex tw:flex-wrap tw:items-center tw:gap-2">
                        <x-ui.status-chip :tone="$department->dept_head_approval_mode === \App\Models\Department::DEPT_HEAD_MODE_REQUIRED ? 'warning' : ($department->dept_head_approval_mode === \App\Models\Department::DEPT_HEAD_MODE_EXEMPT ? 'info' : 'neutral')">
                            {{ \App\Models\Department::deptHeadModeLabel($department->dept_head_approval_mode ?? \App\Models\Department::DEPT_HEAD_MODE_DEFAULT) }}
                        </x-ui.status-chip>
                        @if(auth()->user()?->isFinance() || auth()->user()?->isAdmin())
                            <a href="{{ route('finance.approval-settings.index') }}" class="tw:text-ui-xs tw:font-semibold tw:text-primary tw:underline">
                                {{ __('navigation.approval_settings') }}
                            </a>
                        @endif
                    </span>
                </x-ui.record-field>
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('departments.fields.status')">
                    <x-ui.status-chip :tone="$department->is_active ? 'success' : 'neutral'">
                        {{ __($department->is_active ? 'departments.status.active' : 'departments.status.inactive') }}
                    </x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('departments.fields.active_members')" :value="$regionalFormatter->number($activeCount)" :numeric="true" />
                <x-ui.record-field :label="__('departments.fields.inactive_members')" :value="$regionalFormatter->number($inactiveCount)" :numeric="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    {{-- Header tab: add an employee to this department. --}}
    <x-ui.record-pane id="department-add-member" :active="$topActive === 'department-add-member'">
        <div class="tw:grid tw:gap-3 tw:max-w-2xl">
            <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('departments.actions.add_member') }}</h2>
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('departments.sections.members_subtitle') }}</p>

            @if(! $department->is_active)
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('departments.sections.add_member_inactive_note') }}</p>
            @elseif(empty($assignableEmployeeOptions))
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('departments.sections.no_other_employees') }}</p>
            @else
                <form method="POST" action="{{ route($resolvedPrefix.'.members.store', $department) }}" class="tw:flex tw:flex-col tw:sm:flex-row tw:sm:items-end tw:gap-3">
                    @csrf
                    <div class="tw:flex-1 tw:min-w-0">
                        <label for="add-member-employee-select" class="ui-label tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('departments.fields.employee') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                        </label>
                        <x-ui.browse-field
                            entity="employees"
                            name="employee_id"
                            id="add-member-employee-select"
                            mode="select"
                            context="all"
                            value-key="hash"
                            :exclude="$department->hash"
                            :placeholder="__('departments.fields.employee_placeholder')"
                            :required="true"
                            :input-class="$errors->has('employee_id') ? 'is-invalid' : ''"
                        />
                        @error('employee_id')
                            <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                    <div class="tw:shrink-0">
                        <x-ui.button type="submit" variant="primary" size="sm">
                            <x-ui.icon name="user-plus" size="sm" />
                            <span>{{ __('departments.actions.add_member') }}</span>
                        </x-ui.button>
                    </div>
                </form>
            @endif
        </div>
    </x-ui.record-pane>

    <x-slot:bottom>
        {{-- Members Tier 1 records grid --}}
        <x-ui.record-pane id="department-members" :active="true" :fill="true">
            <x-ui.ag-grid
                id="departmentMembersGrid"
                variant="detail"
                mode="records"
                table-key="departments.members"
                height="var(--ui-record-grid-height, 24rem)"
                :drill-action="($canDrillToEmployee ?? false) ? 'detail' : null"
                :title="__('departments.sections.members')"
                :data-url="route($resolvedPrefix.'.members.grid-data', $department)"
                :views-endpoint="$membersTableViewPayload['views_endpoint']"
                :initial-view="$membersTableViewPayload['initial_view']"
                :saved-views="$membersTableViewPayload['saved_views']"
                :can-share-team-views="$membersTableViewPayload['can_share_team_views']"
                :columns="$membersGridColumns"
                :page-size="$membersPageSize"
                :initial-search="$memberSearch ?? ''"
                :empty-title="__('departments.empty.no_members_title')"
                :empty-description="__('departments.empty.no_members_body')"
                command-bar
                searchable
                :search-placeholder="__('table.search.department_members_placeholder')"
                :search-label="__('table.search.department_members_label')"
            >
                <x-slot:help>{{ __('departments.sections.members_subtitle') }}</x-slot:help>
            </x-ui.ag-grid>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>

{{-- Edit Department Modal --}}
<dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="editDepartmentModal" aria-labelledby="editDepartmentModalTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route($resolvedPrefix.'.update', $department) }}" class="modal-content">
            @csrf
            @method('PUT')
            <input type="hidden" name="_department_modal" value="edit_show">
            <input type="hidden" name="_redirect_to" value="show">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 id="editDepartmentModalTitle" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('departments.actions.edit') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <span class="ui-ag-command__label tw:font-bold">{{ __('departments.actions.save') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('departments.actions.cancel') }}</span>
                    </button>
                </div>
                @if(auth()->user()?->isFinance() || auth()->user()?->isAdmin())
                    <div class="ui-infor-dialog__commands-group">
                        <button
                            type="button"
                            class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                            aria-label="{{ __('table.toolbar.help') }}"
                            aria-expanded="false"
                            aria-controls="showEditDepartmentModalHelp"
                            data-ui-tooltip="{{ __('table.toolbar.help') }}"
                            data-infor-help-toggle
                        >
                            <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                        </button>
                    </div>
                @endif
            </div>

            @if(auth()->user()?->isFinance() || auth()->user()?->isAdmin())
                <p id="showEditDepartmentModalHelp" class="ui-infor-dialog__help" hidden>{{ __('departments.fields.dept_head_approval_mode_help') }}</p>
            @endif

            <div class="modal-body tw:space-y-4">
                @if($isInvalidHead)
                    <x-ui.alert tone="warning">{{ __('departments.status.head_inactive_notice') }}</x-ui.alert>
                @endif

                <div class="ui-infor-dialog__fields">
                    <label for="show-edit-department-name" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __('departments.fields.name') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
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

                    <label for="show-edit-department-head" class="ui-infor-dialog__label">
                        {{ __('departments.fields.head') }}:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.browse-field
                            entity="employees"
                            name="head_employee_id"
                            id="show-edit-department-head"
                            mode="select"
                            context="local"
                            value-key="hash"
                            :value="$editHeadVal"
                            :display-value="$editHeadLabel"
                            :placeholder="__('departments.fields.head_placeholder')"
                            :clearable="true"
                            :input-class="$isEditOld && $errors->has('head_employee_id') ? 'is-invalid' : ''"
                        />
                        @if($isEditOld && $errors->has('head_employee_id'))
                            <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">
                                {{ $errors->first('head_employee_id') }}
                            </p>
                        @endif
                    </div>

                    @if(auth()->user()?->isFinance() || auth()->user()?->isAdmin())
                        <label for="show-edit-department-approval-mode" class="ui-infor-dialog__label">
                            {{ __('departments.fields.dept_head_approval_mode') }}:
                        </label>
                        <div class="ui-infor-dialog__control">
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
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __('departments.actions.edit') }}</span>
                <span>{{ $department->name }}</span>
            </div>
        </form>
    </div>
</dialog>

{{-- Move Member Modal --}}
@if(! empty($moveTargetOptions))
<dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="moveMemberModal" aria-labelledby="moveMemberModalTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form id="moveMemberForm" method="POST" action="" data-move-action-urls="{{ json_encode($moveActionUrls, JSON_THROW_ON_ERROR) }}" data-move-url-template="{{ route($resolvedPrefix.'.members.store', '__DEPT__') }}" class="modal-content">
            @csrf
            <input type="hidden" id="moveMemberEmployeeHash" name="employee_id" value="">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 id="moveMemberModalTitle" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('departments.actions.move_member_title') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="arrow-right-left" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold">{{ __('departments.actions.confirm_move') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('departments.actions.cancel') }}</span>
                    </button>
                </div>
            </div>

            <div class="modal-body tw:space-y-4">
                <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3">
                    <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant">{{ __('departments.fields.employee') }}</span>
                    <strong id="moveMemberEmployeeName" class="tw:block tw:mt-0.5 tw:text-ui-sm tw:text-on-surface"></strong>
                </div>

                <div class="ui-infor-dialog__fields">
                    <label for="move-member-target-dept" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __('departments.fields.target_department') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.browse-field
                            entity="departments"
                            name="target_department_hash"
                            id="move-member-target-dept"
                            mode="select"
                            value-key="hash"
                            :exclude="$department->hash"
                            :placeholder="__('departments.fields.target_department_placeholder')"
                            :required="true"
                        />
                    </div>
                </div>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __('departments.actions.move_member_title') }}</span>
                <span>{{ __('departments.fields.target_department') }}</span>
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
        const moveTargetValInput = document.getElementById('move-member-target-dept_value');
        const moveTargetDisplayInput = document.getElementById('move-member-target-dept');
        const moveUrlTemplate = moveForm ? (moveForm.dataset.moveUrlTemplate || '') : '';
        let moveActionUrls = {};
        if (moveForm && moveForm.dataset.moveActionUrls) {
            try {
                moveActionUrls = JSON.parse(moveForm.dataset.moveActionUrls) || {};
            } catch (_err) {
                moveActionUrls = {};
            }
        }

        const openMoveMemberDialog = function (employeeHash, employeeName) {
            if (!moveDialog || !moveForm || !moveHashInput || !moveNameLabel) return;
            moveHashInput.value = employeeHash || '';
            moveNameLabel.textContent = employeeName || '';

            if (moveTargetValInput) moveTargetValInput.value = '';
            if (moveTargetDisplayInput) moveTargetDisplayInput.value = '';
            const clearBtn = moveTargetDisplayInput?.closest('[data-ui-browse-field]')?.querySelector('[data-ui-browse-clear]');
            if (clearBtn) clearBtn.hidden = true;

            if (window.AdasiModal && typeof window.AdasiModal.open === 'function') {
                window.AdasiModal.open(moveDialog);
            } else if (typeof moveDialog.showModal === 'function' && !moveDialog.open) {
                moveDialog.showModal();
            }
        };

        const membersGridEl = document.getElementById('departmentMembersGrid');
        if (membersGridEl) {
            membersGridEl.addEventListener('adasi:ag-grid:action', function (event) {
                const detail = event.detail || {};
                if (detail.action?.key !== 'move_member') return;
                event.preventDefault();
                const row = detail.rowData || detail.row || {};
                const member = row.meta?.member || {};
                openMoveMemberDialog(member.hash || row.id || '', member.name || row.meta?.mmt_ref || '');
            });
        }

        document.addEventListener('click', function (event) {
            const btn = event.target instanceof Element ? event.target.closest('[data-open-move-member]') : null;
            if (!btn) return;
            openMoveMemberDialog(btn.getAttribute('data-employee-hash') || '', btn.getAttribute('data-employee-name') || '');
        });

        if (moveForm && moveTargetValInput) {
            moveForm.addEventListener('submit', function (event) {
                const targetHash = String(moveTargetValInput.value || '').trim();
                const actionUrl = targetHash
                    ? (moveActionUrls[targetHash] || (moveUrlTemplate ? moveUrlTemplate.replace('__DEPT__', encodeURIComponent(targetHash)) : ''))
                    : '';
                if (!actionUrl) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    moveTargetDisplayInput?.focus?.();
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
