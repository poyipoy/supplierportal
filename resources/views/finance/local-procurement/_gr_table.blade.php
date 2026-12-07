@php
    $readOnly = $readOnly ?? false;
    $grTotal = $readOnly ? $purchaseOrder->active_gr_count : $purchaseOrder->goods_receipts_count;
    $grTableKey = $readOnly ? 'local_supplier.goods_receipts' : 'local_procurement.goods_receipts';
    $grGridColumns = $grGridColumns ?? \App\Http\Controllers\LocalGoodsReceiptTableController::gridColumnDefinitions($readOnly);
    $grTableViewPayload = $grTableViewPayload ?? \App\Support\Grid\TableViewRegistry::ssrPayload(auth()->user(), $grTableKey, request());
    $grPageSize = $grPageSize ?? \App\Support\Grid\GridRequest::DEFAULT_PAGE_SIZE;
@endphp
<div class="tw:grid tw:gap-3">
    <x-ui.filter-bar
        id="poGrFilterBar"
        mode="live"
        variant="embedded"
        reset-id="resetPoGrFilters"
        :reset-label="__('admin.copy.reset')"
    >
        <x-slot:search>
            <label for="poGrSearch" class="tw:sr-only">{{ __('table.columns.gr_search_label') }}</label>
            <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
            <input
                type="search"
                id="poGrSearch"
                name="search"
                class="ui-input ui-input--sm ui-filter-bar__search-input"
                placeholder="{{ __('table.columns.gr_search_placeholder') }}"
                aria-label="{{ __('table.columns.gr_search_label') }}"
                autocomplete="off"
            />
        </x-slot:search>
        <x-slot:filters>
            <label for="poGrStatusFilter" class="tw:sr-only">{{ __('local_invoice.labels.status') }}</label>
            <select id="poGrStatusFilter" name="status" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-48" aria-label="{{ __('local_invoice.labels.status') }}">
                <option value="">{{ __('local_procurement.gr_table.all_statuses') }}</option>
                @foreach(['AVAILABLE', 'RESERVED', 'INVOICED', ...($readOnly ? [] : ['CANCELLED'])] as $status)
                    <option value="{{ $status }}">{{ \App\Support\StatusHelper::localFinanceLabel($status) }}</option>
                @endforeach
            </select>
        </x-slot:filters>
        <x-slot:chips>
            <x-ui.filter-chips id="poGrFilterChips" />
        </x-slot:chips>
    </x-ui.filter-bar>

    {{-- Detail variant enforces Hybrid Striping (.ui-col-data-name on Goods Description) --}}
    <x-ui.ag-grid
        id="poGoodsReceiptsTable"
        data-gr-table
        :data-read-only="$readOnly ? '1' : '0'"
        variant="detail"
        mode="paginated"
        :table-key="$grTableKey"
        :title="__('local_procurement.labels.gr_list')"
        :description="$readOnly ? trans_choice('local_procurement.closure.gr_record_count', $grTotal) : trans_choice('finance.closure.gr_count', $grTotal)"
        :data-url="route($routePrefix.'.goods-receipts.grid-data', $purchaseOrder)"
        :views-endpoint="$grTableViewPayload['views_endpoint']"
        :initial-view="$grTableViewPayload['initial_view']"
        :saved-views="$grTableViewPayload['saved_views']"
        :can-share-team-views="$grTableViewPayload['can_share_team_views']"
        :columns="$grGridColumns"
        :initial-rows="$grInitialRows ?? null"
        :initial-pagination="$grInitialPagination ?? null"
        :page-size="$grPageSize"
        filter-bar-selector="#poGrFilterBar"
        filter-chips-selector="#poGrFilterChips"
    />
    @if($purchaseOrder->relationLoaded('goodsReceipts') && $purchaseOrder->goodsReceipts->isNotEmpty())
        @php
            $grInvoiceRoute = $readOnly
                ? 'local-supplier.invoices.show'
                : ($routePrefix === 'purchasing.local-procurement' ? 'purchasing.local-invoices.show' : 'finance.invoices.show');
        @endphp
        <noscript>
            <ul class="tw:list-none tw:p-0 tw:m-0 tw:grid tw:gap-1 tw:text-ui-xs">
                @foreach($purchaseOrder->goodsReceipts as $grFallback)
                    <li>
                        <span>{{ $grFallback->gr_number }}</span>
                        @if($grFallback->description)
                            <span>— {{ $grFallback->description }}</span>
                        @endif
                        @if($grFallback->currentInvoice)
                            <a href="{{ route($grInvoiceRoute, $grFallback->currentInvoice) }}">{{ $grFallback->currentInvoice->invoice_number }}</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </noscript>
    @endif
</div>
@unless($readOnly)
    @include('finance.local-procurement._gr_modals')
    @can('restoreGoodsReceipt', $purchaseOrder)
        @php
            $recoveryGr = null;
            if ($errors->getBag('restoreGr')->any() && is_string(old('_recovery_target'))) {
                $boundRecoveryGr = (new \App\Models\LocalGoodsReceipt)->resolveRouteBinding(old('_recovery_target'));
                $recoveryGr = $boundRecoveryGr && (int) $boundRecoveryGr->local_purchase_order_id === (int) $purchaseOrder->id ? $boundRecoveryGr : null;
            }
        @endphp
        @include('finance.local-procurement._restore_modal', ['recoveryKind' => 'gr', 'recoveryTarget' => $recoveryGr])
    @endcan
@endunless
