<?php

namespace App\Http\Controllers\LocalSupplier;

use App\Http\Controllers\Controller;
use App\Http\Controllers\LocalGoodsReceiptTableController;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalPurchaseOrder;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\LocalPurchaseOrderGridBuilder;
use App\Support\Grid\TableViewRegistry;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\ServerTabsResponse;
use Illuminate\Http\Request;

class PurchaseOrderController extends Controller
{
    public function index(Request $request, LocalPurchaseOrderGridBuilder $gridBuilder)
    {
        $gridData = $gridBuilder->ssrData(
            request: $request,
            profile: LocalPurchaseOrderGridBuilder::PROFILE_LOCAL_SUPPLIER,
            routePrefix: 'local-supplier.purchase-orders',
            dataUrl: PortalPath::routePath('local-supplier.purchase-orders.grid-data', [], $request),
            gridId: 'supplierLocalPoGrid',
            owner: (int) $request->user()->id,
            rememberWindow: true,
        );

        return view('local-supplier.purchase-orders.index', $gridData);
    }

    public function gridData(Request $request, LocalPurchaseOrderGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse(
            request: $request,
            profile: LocalPurchaseOrderGridBuilder::PROFILE_LOCAL_SUPPLIER,
            routePrefix: 'local-supplier.purchase-orders',
            owner: (int) $request->user()->id,
            rememberWindow: true,
        );
    }

    public function show(
        Request $request,
        LocalPurchaseOrder $purchaseOrder,
        UserPreferenceService $preferences,
        RegionalDisplayFormatter $formatter,
    ) {
        abort_unless((int) $purchaseOrder->supplier_id === (int) auth()->id(), 403);
        $this->authorize('view', $purchaseOrder);

        $purchaseOrder->load([
            'attachments' => fn ($q) => $q->latest('id'),
            'invoices' => fn ($q) => $q->latest('invoice_date'),
        ]);

        $purchaseOrder->loadCount(['goodsReceipts as active_gr_count' => fn ($q) => $q->where('status', '!=', LocalGoodsReceipt::STATUS_CANCELLED)]);
        $purchaseOrder->setRelation('goodsReceipts', $purchaseOrder->goodsReceipts()->where('status', '!=', LocalGoodsReceipt::STATUS_CANCELLED)->with(['currentInvoice', 'latestGrAttachment'])->orderByDesc('gr_date')->orderByDesc('id')->limit(25)->get());

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $grPageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $grTableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'local_supplier.goods_receipts', $request);
        $grGridColumns = LocalGoodsReceiptTableController::gridColumnDefinitions(readOnly: true);
        $grInitial = LocalGoodsReceiptTableController::ssrInitialGrid(
            request: $request,
            purchaseOrder: $purchaseOrder,
            readOnly: true,
            routePrefix: 'local-supplier.purchase-orders',
            perPage: $grPageSize,
            formatter: $formatter,
        );

        return view('local-supplier.purchase-orders.show', [
            'purchaseOrder' => $purchaseOrder,
            'grPageSize' => $grPageSize,
            'grTableViewPayload' => $grTableViewPayload,
            'grGridColumns' => $grGridColumns,
            'grInitialRows' => $grInitial['rows'],
            'grInitialPagination' => $grInitial['pagination'],
            'recordNav' => PurchasingNavigation::recordWindowNavigation(
                'local-supplier.purchase-orders.index',
                'local-supplier.purchase-orders.show',
                $purchaseOrder->getRouteKey(),
            ),
        ]);
    }

    public function satellite(Request $request, LocalPurchaseOrder $purchaseOrder, RegionalDisplayFormatter $regionalFormatter)
    {
        abort_unless((int) $purchaseOrder->supplier_id === (int) $request->user()->id, 403);
        $this->authorize('view', $purchaseOrder);

        if (! ServerTabsResponse::wants($request)) {
            return redirect()->route('local-supplier.purchase-orders.show', $purchaseOrder);
        }

        $purchaseOrder->load([
            'goodsReceipts' => fn ($query) => $query
                ->where('status', '!=', LocalGoodsReceipt::STATUS_CANCELLED)
                ->with(['currentInvoice', 'latestGrAttachment'])
                ->orderByDesc('gr_date')
                ->orderByDesc('id'),
            'invoices' => fn ($query) => $query
                ->where('supplier_id', $request->user()->id)
                ->latest('invoice_date')
                ->latest('id'),
            'attachments' => fn ($query) => $query->latest('id'),
        ]);

        $allowedTabs = ['goods-receipts', 'invoices', 'documents'];
        $activeTab = (string) $request->query('tab', 'goods-receipts');
        if (! in_array($activeTab, $allowedTabs, true)) {
            $activeTab = 'goods-receipts';
        }

        $goodsReceipts = $purchaseOrder->goodsReceipts;
        $invoices = $purchaseOrder->invoices;
        $documents = $purchaseOrder->attachments;

        $counts = [
            'goods-receipts' => $goodsReceipts->count(),
            'invoices' => $invoices->count(),
            'documents' => $documents->count(),
        ];

        $viewData = [
            'purchaseOrder' => $purchaseOrder,
            'routePrefix' => 'local-supplier.purchase-orders',
            'activeTab' => $activeTab,
            'counts' => $counts,
            'goodsReceipts' => $goodsReceipts,
            'invoices' => $invoices,
            'documents' => $documents,
            'regionalFormatter' => $regionalFormatter,
        ];

        return ServerTabsResponse::make(
            html: view('finance.local-procurement._mmt_satellite_content', $viewData)->render(),
            tab: $activeTab,
            request: $request,
            extra: [
                'nav' => view('finance.local-procurement._mmt_satellite_nav', $viewData)->render(),
            ],
        );
    }
}
