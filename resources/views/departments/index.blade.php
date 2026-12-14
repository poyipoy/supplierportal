@extends('layouts.app')
@section('title', __('departments.title'))
@section('page-title', __('departments.title'))

@section('content')
@php
    $resolvedPrefix = $routePrefix ?? 'admin.departments';

    $headSelectOptions = $headCandidates->map(static function ($candidate): array {
        $originDept = $candidate->departmentRef?->name ?? $candidate->department;

        return [
            'value' => $candidate->hash,
            'label' => $candidate->name,
            'sublabel' => $originDept ?: null,
            'searchKeywords' => trim($candidate->name.' '.($originDept ?? '')),
        ];
    })->values()->all();

    $oldModal = (string) old('_department_modal', '');
    $reopenModalId = null;
    if ($errors->any()) {
        if ($oldModal === 'add') {
            $reopenModalId = '#addDepartmentModal';
        } elseif ($oldModal === 'edit') {
            $reopenModalId = '#editDepartmentModal';
        }
    }
    $isAddOld = $oldModal === 'add';
    $isEditOld = $oldModal === 'edit';
    $addOldHeadHash = $isAddOld ? (string) old('head_employee_id', '') : '';
    $addOldHeadLabel = $addOldHeadHash !== ''
        ? (string) ($headCandidates->firstWhere('hash', $addOldHeadHash)?->name ?? '')
        : '';
    $editOldHeadHash = $isEditOld ? (string) old('head_employee_id', '') : '';
    $editOldHeadLabel = $editOldHeadHash !== ''
        ? (string) ($headCandidates->firstWhere('hash', $editOldHeadHash)?->name ?? '')
        : '';
@endphp

<div class="tw:grid tw:gap-3"@if($reopenModalId) data-reopen-department-modal="{{ $reopenModalId }}"@endif>
    <x-ui.grid-page-title :title="__('departments.title')">
        @if($errors->any())
            <x-slot:status>
                <x-ui.alert tone="error" band :title="__('js.async_form.errors_title')">
                    <ul class="tw:m-0 tw:ps-4 tw:grid tw:gap-1 tw:text-ui-xs">
                        @foreach($errors->all() as $err)
                            <li>{{ $err }}</li>
                        @endforeach
                    </ul>
                </x-ui.alert>
            </x-slot:status>
        @endif
    </x-ui.grid-page-title>

    <x-ui.ag-grid
        id="departmentsGrid"
        variant="index"
        table-key="departments.index"
        drill-action="detail"
        :title="__('departments.title')"
        :data-url="route($resolvedPrefix.'.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :empty-title="__('departments.empty.no_departments_title')"
        :empty-description="__('departments.empty.no_departments_body')"
        command-bar
        searchable
        :search-placeholder="__('table.search.departments_placeholder')"
        :search-label="__('table.search.departments_label')"
    >
        <x-slot:create>
            <x-ui.grid-command
                create
                modal="#addDepartmentModal"
                :aria-label="__('table.toolbar.new').': '.__('departments.actions.add')"
            />
        </x-slot:create>
        @if(auth()->user()?->isFinance() || auth()->user()?->isAdmin())
            <x-slot:commands>
                <x-ui.grid-command-item :href="route('finance.approval-settings.index')" icon="sliders-horizontal">
                    {{ __('navigation.approval_settings') }}
                </x-ui.grid-command-item>
            </x-slot:commands>
        @endif
        <x-slot:help>{{ __('departments.subtitle') }}</x-slot:help>
    </x-ui.ag-grid>
</div>

{{-- Create Department Modal (outside grid section so shortcuts never fire from inside the dialog) --}}
<dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="addDepartmentModal" aria-labelledby="addDepartmentModalTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route($resolvedPrefix.'.store') }}" class="modal-content">
            @csrf
            <input type="hidden" name="_department_modal" value="add">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 id="addDepartmentModalTitle" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('departments.actions.add') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="plus" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold">{{ __('departments.actions.create') }}</span>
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
                            aria-controls="addDepartmentModalHelp"
                            data-ui-tooltip="{{ __('table.toolbar.help') }}"
                            data-infor-help-toggle
                        >
                            <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                        </button>
                    </div>
                @endif
            </div>

            @if(auth()->user()?->isFinance() || auth()->user()?->isAdmin())
                <p id="addDepartmentModalHelp" class="ui-infor-dialog__help" hidden>{{ __('departments.fields.dept_head_approval_mode_help') }}</p>
            @endif

            <div class="modal-body tw:space-y-4">
                <div class="ui-infor-dialog__fields">
                    <label for="add-department-name" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __('departments.fields.name') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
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

                    <label for="add-department-head" class="ui-infor-dialog__label">
                        {{ __('departments.fields.head') }}:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.browse-field
                            entity="employees"
                            name="head_employee_id"
                            id="add-department-head"
                            mode="select"
                            context="local"
                            value-key="hash"
                            :value="$addOldHeadHash"
                            :display-value="$addOldHeadLabel"
                            :placeholder="__('departments.fields.head_placeholder')"
                            :clearable="true"
                            :input-class="$isAddOld && $errors->has('head_employee_id') ? 'is-invalid' : ''"
                        />
                        @if($isAddOld && $errors->has('head_employee_id'))
                            <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">
                                {{ $errors->first('head_employee_id') }}
                            </p>
                        @endif
                    </div>

                    @if(auth()->user()?->isFinance() || auth()->user()?->isAdmin())
                        <label for="add-department-approval-mode" class="ui-infor-dialog__label">
                            {{ __('departments.fields.dept_head_approval_mode') }}:
                        </label>
                        <div class="ui-infor-dialog__control">
                            <select id="add-department-approval-mode" name="dept_head_approval_mode" class="ui-select ui-select--sm" aria-describedby="add-department-approval-mode-help">
                                @foreach(\App\Models\Department::DEPT_HEAD_MODES as $modeOption)
                                    <option value="{{ $modeOption }}" @selected(($isAddOld ? old('dept_head_approval_mode', \App\Models\Department::DEPT_HEAD_MODE_DEFAULT) : \App\Models\Department::DEPT_HEAD_MODE_DEFAULT) === $modeOption)>
                                        {{ __('departments.dept_head_modes.'.$modeOption) }}
                                    </option>
                                @endforeach
                            </select>
                            <p id="add-department-approval-mode-help" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('departments.fields.dept_head_approval_mode_help') }}</p>
                        </div>
                    @endif
                </div>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __('departments.actions.add') }}</span>
                <span>{{ __('departments.fields.name') }}</span>
            </div>
        </form>
    </div>
</dialog>

{{-- Reusable Edit Department Modal --}}
<dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="editDepartmentModal" aria-labelledby="editDepartmentModalTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form id="editDepartmentForm" method="POST" action="{{ $isEditOld ? (string) old('_edit_action', '') : '' }}" class="modal-content">
            @csrf
            @method('PUT')
            <input type="hidden" name="_department_modal" value="edit">
            <input type="hidden" name="_edit_action" id="editDepartmentActionInput" value="{{ $isEditOld ? (string) old('_edit_action', '') : '' }}">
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
                            aria-controls="editDepartmentModalHelp"
                            data-ui-tooltip="{{ __('table.toolbar.help') }}"
                            data-infor-help-toggle
                        >
                            <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                        </button>
                    </div>
                @endif
            </div>

            @if(auth()->user()?->isFinance() || auth()->user()?->isAdmin())
                <p id="editDepartmentModalHelp" class="ui-infor-dialog__help" hidden>{{ __('departments.fields.dept_head_approval_mode_help') }}</p>
            @endif

            <div class="modal-body tw:space-y-4">
                <div id="editDepartmentInvalidHeadNotice" hidden>
                    <x-ui.alert tone="warning">{{ __('departments.status.head_inactive_notice') }}</x-ui.alert>
                </div>

                <div class="ui-infor-dialog__fields">
                    <label for="edit-department-name" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __('departments.fields.name') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <input
                            id="edit-department-name"
                            type="text"
                            name="name"
                            maxlength="100"
                            value="{{ $isEditOld ? old('name', '') : '' }}"
                            class="ui-input ui-input--sm"
                            @if($isEditOld && $errors->has('name')) aria-invalid="true" aria-describedby="edit-department-name-error" @endif
                            autofocus
                            required
                        >
                        @if($isEditOld && $errors->has('name'))
                            <p id="edit-department-name-error" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">
                                {{ $errors->first('name') }}
                            </p>
                        @endif
                    </div>

                    <label for="edit-department-head" class="ui-infor-dialog__label">
                        {{ __('departments.fields.head') }}:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.browse-field
                            entity="employees"
                            name="head_employee_id"
                            id="edit-department-head"
                            mode="select"
                            context="local"
                            value-key="hash"
                            :value="$editOldHeadHash"
                            :display-value="$editOldHeadLabel"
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
                        <label for="edit-department-approval-mode" class="ui-infor-dialog__label">
                            {{ __('departments.fields.dept_head_approval_mode') }}:
                        </label>
                        <div class="ui-infor-dialog__control">
                            <select id="edit-department-approval-mode" name="dept_head_approval_mode" class="ui-select ui-select--sm" aria-describedby="edit-department-approval-mode-help">
                                @foreach(\App\Models\Department::DEPT_HEAD_MODES as $modeOption)
                                    <option value="{{ $modeOption }}" @selected(($isEditOld ? (string) old('dept_head_approval_mode', \App\Models\Department::DEPT_HEAD_MODE_DEFAULT) : \App\Models\Department::DEPT_HEAD_MODE_DEFAULT) === $modeOption)>
                                        {{ __('departments.dept_head_modes.'.$modeOption) }}
                                    </option>
                                @endforeach
                            </select>
                            <p id="edit-department-approval-mode-help" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('departments.fields.dept_head_approval_mode_help') }}</p>
                        </div>
                    @endif
                </div>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __('departments.actions.edit') }}</span>
                <span>{{ __('departments.fields.name') }}</span>
            </div>
        </form>
    </div>
</dialog>

@once
@push('scripts')
<script>
(() => {
    const copy = @js([
        'activate_title' => __('departments.confirm.activate_title'),
        'activate_text' => __('departments.confirm.activate_text'),
        'activate_label' => __('departments.actions.activate'),
        'deactivate_title' => __('departments.confirm.deactivate_title'),
        'deactivate_text' => __('departments.confirm.deactivate_text'),
        'deactivate_label' => __('departments.actions.deactivate'),
        'cancel_label' => __('departments.actions.cancel'),
        'error_fallback' => __('table.states.error_message'),
    ]);

    const bootDepartmentsIndex = () => {
        const gridEl = document.getElementById('departmentsGrid');
        if (gridEl) {
            gridEl.addEventListener('adasi:ag-grid:action', async (event) => {
                const actionKey = event.detail?.action?.key;
                const dept = event.detail?.rowData?.meta?.department;
                if (!dept) return;

                if (actionKey === 'edit_department') {
                    event.preventDefault();
                    const form = document.getElementById('editDepartmentForm');
                    const actionInput = document.getElementById('editDepartmentActionInput');
                    const nameInput = document.getElementById('edit-department-name');
                    const modeSelect = document.getElementById('edit-department-approval-mode');
                    const invalidNotice = document.getElementById('editDepartmentInvalidHeadNotice');

                    if (form) form.setAttribute('action', dept.update_url || '');
                    if (actionInput) actionInput.value = dept.update_url || '';
                    if (nameInput) nameInput.value = dept.name ?? '';
                    if (modeSelect) modeSelect.value = dept.dept_head_approval_mode || 'default';
                    if (invalidNotice) invalidNotice.hidden = !dept.has_invalid_head;

                    const headValInput = document.getElementById('edit-department-head_value');
                    const headDisplayInput = document.getElementById('edit-department-head');
                    const headHash = String(dept.head_hash || '');
                    if (headValInput) headValInput.value = headHash;
                    if (headDisplayInput) {
                        headDisplayInput.value = headHash ? String(dept.head_name || '') : '';
                        const clearBtn = headDisplayInput.closest('[data-ui-browse-field]')?.querySelector('[data-ui-browse-clear]');
                        if (clearBtn) clearBtn.hidden = headHash === '';
                    }

                    const dialog = document.getElementById('editDepartmentModal');
                    if (dialog) {
                        window.AdasiModal?.getOrCreateInstance?.(dialog)?.show(event.detail?.buttonEl || null);
                    }
                    return;
                }

                if (actionKey === 'toggle_department_status') {
                    event.preventDefault();
                    const deactivating = Boolean(dept.is_active);
                    const opts = {
                        title: deactivating ? copy.deactivate_title : copy.activate_title,
                        text: deactivating ? copy.deactivate_text : copy.activate_text,
                        confirmText: deactivating ? copy.deactivate_label : copy.activate_label,
                        cancelText: copy.cancel_label,
                    };

                    let confirmed = false;
                    if (deactivating && typeof window.AdasiAlert?.confirmDanger === 'function') {
                        confirmed = Boolean((await window.AdasiAlert.confirmDanger(opts))?.isConfirmed);
                    } else if (typeof window.AdasiAlert?.confirm === 'function') {
                        confirmed = Boolean((await window.AdasiAlert.confirm(opts))?.isConfirmed);
                    } else {
                        confirmed = window.confirm(opts.text || opts.title);
                    }
                    if (!confirmed || !dept.status_url) return;

                    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                    try {
                        const response = await fetch(dept.status_url, {
                            method: 'PATCH',
                            credentials: 'same-origin',
                            headers: {
                                Accept: 'application/json',
                                'Content-Type': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                                'X-CSRF-TOKEN': csrf,
                            },
                            body: JSON.stringify({ is_active: !deactivating }),
                        });
                        if (response.status === 401 || response.status === 419) {
                            window.AdasiSessionSync?.handleActionResponse?.(response);
                            return;
                        }
                        const payload = await response.json().catch(() => null);
                        if (!response.ok) {
                            window.AdasiToast?.error?.(payload?.message || copy.error_fallback);
                            return;
                        }
                        if (payload?.message) {
                            window.AdasiToast?.success?.(payload.message);
                        }
                        gridEl.dispatchEvent(new CustomEvent('adasi:ag-grid:refresh', { detail: { resetPage: false } }));
                    } catch {
                        window.AdasiToast?.error?.(copy.error_fallback);
                    }
                }
            });
        }

        const reopenMarker = document.querySelector('[data-reopen-department-modal]');
        const reopenSelector = reopenMarker ? reopenMarker.getAttribute('data-reopen-department-modal') : '';
        if (reopenSelector) {
            const dialog = document.querySelector(reopenSelector);
            if (dialog && window.AdasiModal && typeof window.AdasiModal.open === 'function') {
                window.AdasiModal.open(dialog);
            } else if (dialog && typeof dialog.showModal === 'function' && !dialog.open) {
                dialog.showModal();
            }
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootDepartmentsIndex, { once: true });
    } else {
        bootDepartmentsIndex();
    }
})();
</script>
@endpush
@endonce
@endsection
