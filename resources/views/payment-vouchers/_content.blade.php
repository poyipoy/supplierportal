{{-- Swapped by server tabs: one grid per tab, each with its own command bar (Grid-First Workspace). --}}
@php
    use App\Models\PaymentVoucher;

    $activeTab = ($tab ?? 'vouchers') === 'claims' ? 'claims' : 'vouchers';
@endphp

@if($activeTab === 'claims')
    @if($canExportNominative ?? $isFinanceOrAdmin)
        <x-ui.card :title="__('ga.nominative_export.title')" padding="sm">
            <form method="POST" action="{{ $nominativeExportUrl ?? route('finance.ga-claims.nominative-export') }}" class="tw:flex tw:flex-wrap tw:items-end tw:gap-3">
                @csrf
                <x-ui.date-range-picker start-name="date_from" end-name="date_to" :start-value="old('date_from')" :end-value="old('date_to')" />
                <x-ui.button type="submit" variant="outline" size="sm">
                    <x-slot:leading><x-ui.icon name="download" size="sm" /></x-slot:leading>
                    {{ __('ga.nominative_export.submit') }}
                </x-ui.button>
            </form>
            @if($errors->nominativeExport->any())
                <p class="ui-field-error tw:mt-2" role="alert">{{ $errors->nominativeExport->first() }}</p>
            @endif
            <p class="tw:m-0 tw:mt-2 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.nominative_export.help') }}</p>
        </x-ui.card>
    @endif
    {{-- Grid-First Workspace: the grid command bar carries New and Find; the Status and Claim Type
         filter cells and the scope chips replace the former filter bar. --}}
    <x-ui.ag-grid
        id="paymentVoucherClaimsGrid"
        :title="__('payment_voucher.tabs.employee_claims')"
        variant="index"
        :table-key="$gridTableKey"
        drill-action="detail"
        :data-url="route($routePrefix.'.grid-data')"
        :columns="$gridColumns"
        :initial-rows="$gridInitialRows"
        :initial-pagination="$gridInitialPagination"
        :initial-totals="$gridInitialTotals"
        :page-size="$gridPageSize"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :empty-title="__('ga.list.empty')"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :scope-chips="$scopeChips"
        command-bar
        searchable
        search-name="q"
        :search-placeholder="__('ga.filters.claim_search_placeholder')"
        :search-label="__('payment_voucher.filters.claim_search')"
    >
        <x-slot:create>
            <x-ui.grid-command create :href="route($routePrefix.'.create', ['payee_type' => PaymentVoucher::PAYEE_EMPLOYEE])" :aria-label="__('payment_voucher.actions.new_employee_claim_command')" />
        </x-slot:create>
        <x-slot:scope>
            {{-- Selects the claims dataset on grid-data; never cleared by Clear filters. --}}
            <input type="hidden" name="tab" value="claims" data-filter-bar-preserve="true">
        </x-slot:scope>
        <x-slot:help>{{ __('payment_voucher.list.description') }}</x-slot:help>
    </x-ui.ag-grid>
@else
    {{-- Grid-First Workspace: the grid command bar carries New, Find and Export; the Status,
         Department and Claim Type filter cells and the scope chips replace the former filter bar. --}}
    <x-ui.ag-grid
        id="paymentVouchersGrid"
        :title="__('payment_voucher.list.table_title')"
        variant="index"
        :table-key="$gridTableKey"
        drill-action="detail"
        :data-url="route($routePrefix.'.grid-data')"
        :columns="$gridColumns"
        :initial-rows="$gridInitialRows"
        :initial-pagination="$gridInitialPagination"
        :initial-totals="$gridInitialTotals"
        :page-size="$gridPageSize"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :empty-title="__('payment_voucher.list.empty')"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :scope-chips="$scopeChips"
        command-bar
        searchable
        search-name="q"
        :search-placeholder="__('payment_voucher.filters.search_placeholder')"
        :search-label="__('payment_voucher.filters.search')"
    >
        <x-slot:create>
            <x-ui.grid-command create :href="route($routePrefix.'.create')" :aria-label="__('payment_voucher.actions.new_command')" />
        </x-slot:create>
        <x-slot:export>
            <x-export.grid-menu :export-key="$routePrefix" />
        </x-slot:export>
        <x-slot:scope>
            <input type="hidden" name="tab" value="vouchers" data-filter-bar-preserve="true">
        </x-slot:scope>
        <x-slot:help>{{ __('payment_voucher.list.description') }}</x-slot:help>
    </x-ui.ag-grid>

    {{-- Inside the swapped region so it re-binds with the grid; outside the grid section so grid
         shortcuts never fire from inside the dialog. --}}
    <x-export.advanced-modal
        :export-key="$routePrefix"
        :action="route($routePrefix.'.export')"
        triggers="external"
        grid-source="#paymentVouchersGrid"
        :grid-map="['status' => 'status', 'source_department' => 'department', 'claim_type' => 'claim_type', '@search' => 'q', '@param:tab' => false]"
    />
@endif
