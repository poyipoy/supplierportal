@php
    $readOnly = $readOnly ?? false;
    $grTableKey = $readOnly ? 'local_supplier.goods_receipts' : 'local_procurement.goods_receipts';
    $grGridColumns = $grGridColumns ?? \App\Http\Controllers\LocalGoodsReceiptTableController::gridColumnDefinitions($readOnly);
    $grTableViewPayload = $grTableViewPayload ?? \App\Support\Grid\TableViewRegistry::ssrPayload(auth()->user(), $grTableKey, request());
    $grPageSize = $grPageSize ?? \App\Support\Grid\GridRequest::DEFAULT_PAGE_SIZE;
    // Record workspace pages pass a fill height so the grid takes the satellite pane instead of the default page height.
    $grHeight = $grHeight ?? null;
@endphp
<div class="tw:grid tw:gap-3">
    {{-- Detail variant enforces Hybrid Striping (.ui-col-data-name on Goods Description) --}}
    <x-ui.ag-grid
        id="poGoodsReceiptsTable"
        data-gr-table
        :data-read-only="$readOnly ? '1' : '0'"
        variant="detail"
        mode="records"
        drill-action="detail"
        :table-key="$grTableKey"
        :title="__('local_procurement.labels.gr_list')"
        :data-url="route($routePrefix.'.goods-receipts.grid-data', $purchaseOrder)"
        :inline-edit-url="$readOnly ? null : \App\Support\PortalPath::routePath($routePrefix.'.goods-receipts.inline-update', $purchaseOrder, request())"
        :views-endpoint="$grTableViewPayload['views_endpoint']"
        :initial-view="$grTableViewPayload['initial_view']"
        :saved-views="$grTableViewPayload['saved_views']"
        :can-share-team-views="$grTableViewPayload['can_share_team_views']"
        :columns="$grGridColumns"
        :initial-rows="$grInitialRows ?? null"
        :initial-pagination="$grInitialPagination ?? null"
        :page-size="$grPageSize"
        :height="$grHeight"
        command-bar
        searchable
        search-name="search"
        :search-placeholder="__('table.columns.gr_search_placeholder')"
        :search-label="__('table.columns.gr_search_label')"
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
                            <span>· {{ $grFallback->description }}</span>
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
