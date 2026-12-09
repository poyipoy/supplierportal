@extends('layouts.app')

@section('title', __('admin.copy.authentication_audit_adasi_portal'))
@section('page-title', __('admin.copy.authentication_audit'))

@section('content')
<div class="tw:grid tw:gap-4">
    <x-ui.grid-page-title :title="__('admin.copy.authentication_audit')" />

    <x-ui.ag-grid
        id="authAuditTable"
        variant="index"
        mode="records"
        height="clamp(24rem, 62dvh, 46rem)"
        table-key="admin.auth_audit_logs"
        :title="__('admin.copy.security_event_log')"
        :data-url="route('admin.auth-audit-logs.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch ?? ''"
        :initial-filters="$initialFilters ?? []"
        :scope-chips="$scopeChips ?? []"
        command-bar
        searchable
        search-name="search"
        :search-placeholder="__('table.search.audit_logs_placeholder')"
        :search-label="__('table.search.audit_logs_label')"
    >
        <x-slot:help>{{ __('admin.page.retention', ['days' => config('auth_security.audit.retention_days', 180)]) }}</x-slot:help>
    </x-ui.ag-grid>
</div>
@endsection
