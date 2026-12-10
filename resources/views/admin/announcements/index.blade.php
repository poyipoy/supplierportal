@extends('layouts.app')
@section('title', __('admin.copy.announcements_adasi_portal'))
@section('page-title', __('admin.copy.announcements'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('admin.copy.announcements')" />

    <x-ui.ag-grid
        id="adminAnnouncementsGrid"
        variant="index"
        table-key="admin.announcements"
        drill-action="edit"
        :title="__('admin.copy.announcement_register')"
        :data-url="route('admin.announcements.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :empty-title="__('admin.copy.no_announcements_yet')"
        :empty-description="__('admin.copy.create_an_announcement_when_portal_wide_information_needs_to_be_shared')"
        command-bar
        searchable
        :search-placeholder="__('table.search.announcements_placeholder')"
        :search-label="__('table.search.announcements_label')"
    >
        <x-slot:create>
            <x-ui.grid-command
                create
                :href="route('admin.announcements.create')"
                :aria-label="__('table.toolbar.new').': '.__('admin.copy.create_announcement')"
            />
        </x-slot:create>
        <x-slot:help>{{ __('admin.copy.maintain_concise_portal_wide_notices_and_their_publication_state') }}</x-slot:help>
    </x-ui.ag-grid>
</div>
@endsection
