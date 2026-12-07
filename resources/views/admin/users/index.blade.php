@extends('layouts.app')
@section('title', __('admin.copy.users_adasi_portal'))
@section('page-title', __('admin.copy.users'))

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header
        :title="__('admin.copy.users')"
        :description="__('admin.copy.manage_identity_role_access_account_status_mfa_and_supplier_organization_records')"
        :eyebrow="__('admin.copy.admin')">
        
        <x-slot:actions>
            <x-ui.button :href="route('admin.users.create')" size="sm">
                <x-ui.icon name="plus" size="sm" />
                {{ __('admin.copy.add_user') }}
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.filter-bar
        id="usersFilterBar"
        mode="live"
        :aria-label="__('admin.copy.user_table_controls')"
        advanced-id="userMoreFilters"
        :advanced-label="__('admin.copy.more_filters')"
        reset-id="resetUserFilters"
        :reset-label="__('admin.copy.reset')"
    >
        <x-slot:search>
            <label for="userSearch" class="tw:sr-only">{{ __('admin.copy.search_users') }}</label>
            <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
            <input
                name="search"
                id="userSearch"
                type="search"
                placeholder="{{ __('admin.copy.search_name_or_email') }}"
                aria-label="{{ __('admin.copy.search_users') }}"
                autocomplete="off"
                class="ui-input ui-input--sm ui-filter-bar__search-input"
            />
        </x-slot:search>
        <x-slot:filters>
            <label for="userRoleFilter" class="tw:sr-only">{{ __('admin.copy.role') }}</label>
            <select id="userRoleFilter" name="role" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-44" aria-label="{{ __('admin.copy.role') }}">
                <option value="">{{ __('admin.copy.all_roles') }}</option>
                <option value="admin">{{ __('admin.copy.admin') }}</option>
                <option value="purchasing">{{ __('admin.copy.purchasing') }}</option>
                <option value="supplier">{{ __('admin.copy.supplier') }}</option>
                <option value="qc">QC</option>
                <option value="accounting">{{ __('navigation.roles.accounting') }}</option>
                <option value="finance">{{ __('admin.copy.finance') }}</option>
                <option value="ga">{{ __('admin.copy.general_affairs') }}</option>
                <option value="employee">{{ __('admin.copy.employee') }}</option>
            </select>
        </x-slot:filters>
        <x-slot:advanced>
            <div>
                <label for="userStatusFilter" class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('admin.copy.account_status') }}</label>
                <select id="userStatusFilter" name="status" class="ui-select ui-select--sm tw:w-full">
                    <option value="">{{ __('admin.copy.all_statuses') }}</option>
                    <option value="1">{{ __('admin.copy.active') }}</option>
                    <option value="0">{{ __('admin.copy.inactive') }}</option>
                </select>
            </div>
        </x-slot:advanced>
        <x-slot:chips>
            <x-ui.filter-chips id="usersFilterChips" />
        </x-slot:chips>
    </x-ui.filter-bar>

    <x-ui.ag-grid
        id="usersTable"
        variant="index"
        mode="paginated"
        table-key="admin.users"
        :title="__('admin.copy.user_directory')"
        :description="__('admin.copy.edit_is_the_primary_row_action_destructive_actions_remain_in_the_overflow_menu')"
        :data-url="route('admin.users.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        filter-bar-selector="#usersFilterBar"
        filter-chips-selector="#usersFilterChips"
    />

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
        window.AdasiFilterBar?.bindLive?.('#usersFilterBar', {
            debounceMs: 250,
            fields: [
                { key: 'search', label: @json(__('local_invoice.actions.search')), selector: '#userSearch', type: 'search' },
                { key: 'role', label: @json(__('admin.copy.role')), selector: '#userRoleFilter', type: 'select' },
                { key: 'status', label: @json(__('admin.copy.account_status')), selector: '#userStatusFilter', type: 'select', advanced: true },
            ],
        });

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
