{{-- Finance DRP Paid: swapped by server tabs. Command bar (Find, QBE, References), AG Grid, and the transfer bulk action; mark-paid dialogs live outside this <section> in paid.blade.php. --}}
<x-ui.ag-grid
    id="drpPaidGrid"
    :title="__('finance.drp.paid_monitor')"
    variant="index"
    :selectable="true"
    table-key="finance.drp.paid"
    drill-action="detail"
    :data-url="route('finance.drp.paid.grid-data')"
    :columns="$paidGridColumns"
    :initial-rows="$paidGridInitialRows"
    :initial-pagination="$paidGridInitialPagination"
    :initial-totals="$paidGridInitialTotals"
    :initial-search="(string) ($q ?? '')"
    :initial-filters="$initialFilters ?? []"
    :scope-chips="$scopeChips ?? []"
    :page-size="$paidGridPageSize"
    :views-endpoint="$paidTableViewPayload['views_endpoint']"
    :initial-view="$paidTableViewPayload['initial_view']"
    :saved-views="$paidTableViewPayload['saved_views']"
    :can-share-team-views="$paidTableViewPayload['can_share_team_views']"
    :empty-description="__('finance.drp.empty_filtered')"
    command-bar
    searchable
    search-name="q"
    :search-placeholder="__('finance.drp.filter_placeholder')"
    :search-label="__('finance.drp_surface.paid_search_label')"
>
    <x-slot:references>
        <x-ui.grid-command-item icon="layout-dashboard" :href="route('finance.dashboard')">
            {{ __('common.labels_review.dashboard') }}
        </x-ui.grid-command-item>
        <x-ui.grid-command-item icon="wallet" :href="route('finance.drp.supplier')">
            {{ __('navigation.drp_supplier') }}
        </x-ui.grid-command-item>
        <x-ui.grid-command-item icon="credit-card" :href="route('finance.drp.ga')">
            {{ __('navigation.drp_ga') }}
        </x-ui.grid-command-item>
        <x-ui.grid-command-item icon="circle-alert" :href="route('finance.overpayments.index')">
            {{ __('finance.refund.title') }}
            @if(($openOverpaymentsCount ?? 0) > 0)
                <x-slot:trailing>
                    <span class="ui-tabular-nums" aria-hidden="true" data-overpayment-count>{{ $openOverpaymentsCount }}</span>
                    <span class="tw:sr-only">{{ trans_choice('finance.drp_surface.open_overpayments_alert', $openOverpaymentsCount, ['count' => $openOverpaymentsCount]) }}</span>
                </x-slot:trailing>
            @endif
        </x-ui.grid-command-item>
    </x-slot:references>
    <x-slot:scope>
        <input type="hidden" id="drp-paid-tab" name="tab" value="{{ $tab ?? 'unpaid' }}" data-filter-bar-preserve="true">
    </x-slot:scope>
    <x-slot:help>{{ __('common.final_review.paid_help') }}</x-slot:help>
    <x-slot:bulkActions>
        <x-ui.button
            type="button"
            variant="primary"
            size="sm"
            id="btnExportTransferPaid"
            disabled
            data-adasi-bulk-transfer-btn
            data-transfer-url="{{ route('finance.drp.export-transfer') }}"
            :title="__('finance.drp_surface.choose_supplier_batch')"
        >
            <x-ui.icon name="download" size="sm" />
            <span>{{ __('exports.actions.transfer') }}</span>
        </x-ui.button>
    </x-slot:bulkActions>
</x-ui.ag-grid>
