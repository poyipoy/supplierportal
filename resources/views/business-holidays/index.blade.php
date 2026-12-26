@extends('layouts.app')
@section('title', __('business_holidays.title'))
@section('page-title', __('business_holidays.title'))

@section('content')
@php
    // One dialog serves add and edit, so old input and errors can only belong to one form.
    // A tampered request can send any of these as a list, so only text is read back.
    $oldText = static fn (string $key, string $default = ''): string => is_string($value = old($key)) ? $value : $default;
    $oldModal = $oldText('_holiday_modal');
    // The URL is rebuilt from the row key: a posted URL must never become the form's target.
    $editHash = $oldText('_edit_hash');
    $isEdit = $oldModal === 'edit' && \App\Support\HashidCodec::decode($editHash) !== null;
    $reopen = $errors->any() && $oldModal !== '';
    $storeUrl = route($routePrefix.'.store');
    $formAction = $isEdit ? route($routePrefix.'.update', $editHash) : $storeUrl;
    $oldType = $oldText('type', \App\Models\BusinessHoliday::TYPE_NATIONAL);
    $oldClosed = $oldText('is_closed', '1');
    $notifiesSuppliers = (bool) config('business_calendar.delivery_enabled');
@endphp

<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('business_holidays.title')" />

    <x-ui.ag-grid
        id="businessHolidaysGrid"
        variant="index"
        table-key="business_holidays.index"
        drill-action="edit_holiday"
        :title="__('business_holidays.title')"
        :data-url="route($routePrefix.'.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :empty-title="__('business_holidays.empty.title')"
        :empty-description="__('business_holidays.empty.body')"
        command-bar
        searchable
        :search-placeholder="__('business_holidays.search.placeholder')"
        :search-label="__('business_holidays.search.label')"
    >
        <x-slot:create>
            <x-ui.grid-command
                create
                modal="#holidayModal"
                data-holiday-create
                :aria-label="__('table.toolbar.new').': '.__('business_holidays.actions.add')"
            />
        </x-slot:create>
        <x-slot:help>{{ __('business_holidays.subtitle') }}</x-slot:help>
    </x-ui.ag-grid>
</div>

<dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="holidayModal" aria-labelledby="holidayModalTitle" closedby="any" @if($reopen) data-holiday-reopen @endif>
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form id="holidayForm" method="POST" action="{{ $formAction }}" data-store-url="{{ $storeUrl }}" class="modal-content">
            @csrf
            <input type="hidden" name="_method" id="holidayMethod" value="{{ $isEdit ? 'PUT' : 'POST' }}">
            <input type="hidden" name="_holiday_modal" id="holidayMode" value="{{ $isEdit ? 'edit' : 'add' }}">
            <input type="hidden" name="_edit_hash" id="holidayEditHash" value="{{ $isEdit ? $editHash : '' }}">

            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 id="holidayModalTitle" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface"
                    data-add-title="{{ __('business_holidays.actions.add') }}"
                    data-edit-title="{{ __('business_holidays.actions.edit') }}">{{ __($isEdit ? 'business_holidays.actions.edit' : 'business_holidays.actions.add') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring" @if($notifiesSuppliers) aria-describedby="holidaySupplierNotice" @endif>
                        <span class="ui-ag-command__label tw:font-bold" id="holidaySubmitLabel"
                              data-add-label="{{ __('business_holidays.actions.create') }}"
                              data-edit-label="{{ __('business_holidays.actions.save') }}">{{ __($isEdit ? 'business_holidays.actions.save' : 'business_holidays.actions.create') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('business_holidays.actions.cancel') }}</span>
                    </button>
                </div>
            </div>

            <div class="modal-body tw:space-y-4">
                <div class="ui-infor-dialog__fields">
                    <label for="holiday-date" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __('business_holidays.fields.date') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.date-picker
                            id="holiday-date"
                            name="date"
                            :label="__('business_holidays.fields.date')"
                            label-class="tw:sr-only"
                            required="true"
                            size="sm"
                        />
                    </div>

                    <label for="holiday-name" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __('business_holidays.fields.name') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <input
                            id="holiday-name"
                            type="text"
                            name="name"
                            maxlength="150"
                            value="{{ $oldText('name') }}"
                            class="ui-input ui-input--sm"
                            placeholder="{{ __('business_holidays.fields.name_placeholder') }}"
                            @error('name') aria-invalid="true" aria-describedby="holiday-name-error" @enderror
                            required
                        >
                        @error('name')
                            <p id="holiday-name-error" data-holiday-error class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <label for="holiday-type" class="ui-infor-dialog__label">{{ __('business_holidays.fields.type') }}</label>
                    <div class="ui-infor-dialog__control">
                        <select id="holiday-type" name="type" class="ui-select ui-select--sm" @error('type') aria-invalid="true" aria-describedby="holiday-type-error" @enderror>
                            @foreach(\App\Models\BusinessHoliday::TYPES as $type)
                                <option value="{{ $type }}" @selected($oldType === $type)>{{ __('business_holidays.types.'.$type) }}</option>
                            @endforeach
                        </select>
                        @error('type')
                            <p id="holiday-type-error" data-holiday-error class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <label for="holiday-office" class="ui-infor-dialog__label">{{ __('business_holidays.fields.office') }}</label>
                    <div class="ui-infor-dialog__control">
                        <select id="holiday-office" name="is_closed" class="ui-select ui-select--sm" @error('is_closed') aria-invalid="true" aria-describedby="holiday-office-error" @enderror>
                            <option value="1" @selected($oldClosed === '1')>{{ __('business_holidays.office.closed') }}</option>
                            <option value="0" @selected($oldClosed === '0')>{{ __('business_holidays.office.open') }}</option>
                        </select>
                        @error('is_closed')
                            <p id="holiday-office-error" data-holiday-error class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                @if($notifiesSuppliers)
                    <p id="holidaySupplierNotice" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('business_holidays.dialog.supplier_notice') }}</p>
                @endif
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span
                    id="holidayStatusMode"
                    data-add-label="{{ __('business_holidays.actions.add') }}"
                    data-edit-label="{{ __('business_holidays.actions.edit') }}"
                >{{ __($isEdit ? 'business_holidays.actions.edit' : 'business_holidays.actions.add') }}</span>
                <span class="ui-tabular-nums">{{ \App\Support\BusinessTime::label() }}</span>
            </div>
        </form>
    </div>
</dialog>

@once
@push('scripts')
<script>
(() => {
    const boot = () => {
        const dialog = document.getElementById('holidayModal');
        const form = document.getElementById('holidayForm');
        if (!dialog || !form) return;

        const field = (id) => document.getElementById(id);

        const fill = (mode, holiday) => {
            const editing = mode === 'edit';
            form.setAttribute('action', editing ? holiday.update_url : form.dataset.storeUrl);
            field('holidayMethod').value = editing ? 'PUT' : 'POST';
            field('holidayMode').value = mode;
            field('holidayEditHash').value = editing ? holiday.hash : '';

            const title = field('holidayModalTitle');
            title.textContent = editing ? title.dataset.editTitle : title.dataset.addTitle;
            const submit = field('holidaySubmitLabel');
            submit.textContent = editing ? submit.dataset.editLabel : submit.dataset.addLabel;
            const statusMode = field('holidayStatusMode');
            if (statusMode) {
                statusMode.textContent = editing ? statusMode.dataset.editLabel : statusMode.dataset.addLabel;
            }

            const removedErrorIds = new Set();
            form.querySelectorAll('[data-holiday-error]').forEach((node) => {
                if (node.id) removedErrorIds.add(node.id);
                node.remove();
            });
            form.querySelectorAll('[data-calendar-error]').forEach((node) => {
                if (node.id) removedErrorIds.add(node.id);
                node.classList.add('tw:hidden');
                const msg = node.querySelector('[data-calendar-error-message]');
                if (msg) msg.textContent = '';
            });
            form.querySelectorAll('[aria-invalid]').forEach((node) => node.removeAttribute('aria-invalid'));
            if (removedErrorIds.size > 0) {
                form.querySelectorAll('[aria-describedby]').forEach((node) => {
                    const remaining = (node.getAttribute('aria-describedby') || '')
                        .trim()
                        .split(/\s+/)
                        .filter((token) => token && !removedErrorIds.has(token));
                    if (remaining.length > 0) node.setAttribute('aria-describedby', remaining.join(' '));
                    else node.removeAttribute('aria-describedby');
                });
            }

            field('holiday-name').value = editing ? holiday.name : '';
            field('holiday-type').value = editing ? holiday.type : 'national';
            field('holiday-office').value = editing && !holiday.is_closed ? '0' : '1';

            const date = field('holiday-date');
            date.value = editing ? holiday.date : '';
            date.dispatchEvent(new Event('change', { bubbles: true }));
        };

        // Capture phase: the form is reset before the command's own handler opens the dialog.
        document.addEventListener('click', (event) => {
            if (event.target.closest?.('[data-holiday-create]')) fill('add', null);
        }, true);

        document.getElementById('businessHolidaysGrid')?.addEventListener('adasi:ag-grid:action', (event) => {
            const holiday = event.detail?.rowData?.meta?.holiday;
            if (event.detail?.action?.key !== 'edit_holiday' || !holiday) return;

            event.preventDefault();
            fill('edit', holiday);
            window.AdasiModal?.getOrCreateInstance?.(dialog)?.show(event.detail?.buttonEl || null);
        });

        if (dialog.hasAttribute('data-holiday-reopen')) {
            window.AdasiModal?.getOrCreateInstance?.(dialog)?.show();
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot, { once: true });
    } else {
        boot();
    }
})();
</script>
@endpush
@endonce
@endsection
