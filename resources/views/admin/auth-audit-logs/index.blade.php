@extends('layouts.app')

@section('title', __('admin.copy.authentication_audit_adasi_portal'))
@section('page-title', __('admin.copy.authentication_audit'))

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header :title="__('admin.copy.authentication_audit')" :description="__('admin.page.retention', ['days' => config('auth_security.audit.retention_days', 180)])" :eyebrow="__('admin.copy.admin_security')" />

    <x-ui.filter-bar
        id="authAuditFilterBar"
        mode="live"
        :aria-label="__('admin.copy.authentication_audit_filters')"
        advanced-id="auditMoreFilters"
        :advanced-label="__('admin.copy.more_filters')"
        reset-id="resetAuditFilters"
        :reset-label="__('admin.copy.reset')"
    >
        <x-slot:search>
            <label for="auditEmail" class="tw:sr-only">{{ __('admin.copy.attempted_email') }}</label>
            <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
            <input
                name="search"
                id="auditEmail"
                type="search"
                placeholder="{{ __('admin.copy.search_attempted_email') }}"
                aria-label="{{ __('admin.copy.attempted_email') }}"
                maxlength="255"
                autocomplete="off"
                class="ui-input ui-input--sm ui-filter-bar__search-input"
            />
        </x-slot:search>
        <x-slot:filters>
            <label for="auditEvent" class="tw:sr-only">{{ __('admin.copy.event') }}</label>
            <select name="event" id="auditEvent" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-52" aria-label="{{ __('admin.copy.event') }}">
                <option value="">{{ __('admin.copy.all_events') }}</option>
                @foreach ($events as $event)
                    <option value="{{ $event }}">{{ __('security.audit_events.'.$event) }}</option>
                @endforeach
            </select>
        </x-slot:filters>
        <x-slot:advanced>
            <div>
                <label for="auditUser" class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('admin.copy.actor') }}</label>
                <select name="user_id" id="auditUser" class="ui-select ui-select--sm tw:w-full">
                    <option value="">{{ __('admin.copy.all_users') }}</option>
                    @foreach ($users as $user)
                        <option value="{{ $user->getRouteKey() }}">{{ $user->name }} - {{ $user->email }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('admin.copy.date_time') }}</label>
                <x-ui.date-range-picker
                    id="auditDateRange"
                    start-name="date_from"
                    start-id="auditDateFrom"
                    :start-label="__('admin.copy.from_date')"
                    end-name="date_to"
                    end-id="auditDateTo"
                    :end-label="__('admin.copy.to_date')"
                    compact
                />
            </div>
        </x-slot:advanced>
        <x-slot:chips>
            <x-ui.filter-chips id="auditFilterChips" />
        </x-slot:chips>
    </x-ui.filter-bar>

    <x-ui.ag-grid
        id="authAuditTable"
        variant="index"
        mode="infinite"
        height="clamp(24rem, 62dvh, 46rem)"
        table-key="admin.auth_audit_logs"
        :title="__('admin.copy.security_event_log')"
        :description="__('admin.copy.events_are_shown_with_actor_time_network_context_and_retained_metadata')"
        :data-url="route('admin.auth-audit-logs.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        filter-bar-selector="#authAuditFilterBar"
        filter-chips-selector="#auditFilterChips"
    />
</div>
@endsection

@push('scripts')
<script>
(() => {
    const bootAuthAuditLogs = () => {
        window.AdasiFilterBar?.bindLive?.('#authAuditFilterBar', {
            debounceMs: 350,
            fields: [
                { key: 'search', label: @json(__('admin.copy.attempted_email')), selector: '#auditEmail', type: 'search' },
                { key: 'event', label: @json(__('admin.copy.event')), selector: '#auditEvent', type: 'select' },
                { key: 'user_id', label: @json(__('admin.copy.actor')), selector: '#auditUser', type: 'select', advanced: true },
                { key: 'date_range', label: @json(__('admin.copy.date_time')), type: 'date-range', picker: '#auditDateRange', start: '#auditDateFrom', end: '#auditDateTo', advanced: true },
            ],
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootAuthAuditLogs, { once: true });
    } else {
        bootAuthAuditLogs();
    }
})();
</script>
@endpush
