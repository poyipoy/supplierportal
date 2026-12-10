@extends('layouts.app')
@section('title', __('admin.copy.users_adasi_portal'))
@section('page-title', __('admin.copy.users'))

@section('content')
<div class="tw:grid tw:gap-4">
    <x-ui.grid-page-title :title="__('admin.copy.users')" />

    <x-ui.ag-grid
        id="usersTable"
        variant="index"
        table-key="admin.users"
        drill-action="edit"
        :title="__('admin.copy.user_directory')"
        :data-url="route('admin.users.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch ?? ''"
        :initial-filters="$initialFilters ?? []"
        command-bar
        searchable
        search-name="search"
        :search-placeholder="__('admin.copy.search_name_or_email')"
        :search-label="__('admin.copy.search_users')"
    >
        <x-slot:create>
            <x-ui.grid-command
                create
                :href="route('admin.users.create')"
                :aria-label="__('table.toolbar.new').': '.__('admin.copy.add_user')"
            />
        </x-slot:create>
        <x-slot:help>{{ __('admin.copy.manage_identity_role_access_account_status_mfa_and_supplier_organization_records') }}</x-slot:help>
    </x-ui.ag-grid>

    <form id="adminDeleteUserForm" method="POST" class="tw:hidden" aria-hidden="true">
        @csrf
        @method('DELETE')
    </form>
</div>
@endsection

@push('scripts')
<script>
(() => {
    const bootAdminUsersIndex = () => {
        document.getElementById('usersTable')?.addEventListener('adasi:ag-grid:action', (event) => {
            if (event.detail?.action?.key !== 'delete_user') return;
            event.preventDefault();
            const destroyUrl = event.detail?.rowData?.meta?.destroy_url || event.detail?.action?.url;
            const form = document.getElementById('adminDeleteUserForm');
            if (!destroyUrl || !form) return;

            AdasiAlert.confirmDanger({
                title: @json(__('admin.copy.delete_this_user')),
                text: @json(__('admin.copy.the_account_and_its_directly_managed_supplier_profile_will_be_permanently_removed')),
                confirmText: @json(__('admin.copy.delete_user')),
                cancelText: @json(__('admin.copy.cancel'))
            }).then((result) => {
                if (result.isConfirmed) {
                    const liveCsrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
                    const tokenInput = form.querySelector('input[name="_token"]');
                    if (liveCsrf && tokenInput) tokenInput.value = liveCsrf;
                    form.setAttribute('action', destroyUrl);
                    form.submit();
                }
            });
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootAdminUsersIndex, { once: true });
    } else {
        bootAdminUsersIndex();
    }
})();
</script>
@endpush
