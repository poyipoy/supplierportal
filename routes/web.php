<?php

use App\Http\Controllers\Accounting\InvoiceController as AccountingInvoiceController;
use App\Http\Controllers\Accounting\ReportController as AccountingReportController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\AnnouncementController;
use App\Http\Controllers\Admin\AuthAuditLogController;
use App\Http\Controllers\Admin\ExchangeRateController;
use App\Http\Controllers\Admin\HsCodeRuleController;
use App\Http\Controllers\Admin\LocalImportHealthController;
use App\Http\Controllers\Admin\MaintenanceController;
use App\Http\Controllers\Admin\MaterialHsCodeController;
use App\Http\Controllers\Admin\MaterialMasterController;
use App\Http\Controllers\Admin\MenuAccessController;
use App\Http\Controllers\Admin\NegotiationSettingController;
use App\Http\Controllers\Admin\PurchaseRequisitionController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\UserTwoFactorController;
use App\Http\Controllers\Analytics\FinanceAnalyticsController;
use App\Http\Controllers\Analytics\ImportScorecardAnalyticsController;
use App\Http\Controllers\Analytics\PriceComparisonAnalyticsController;
use App\Http\Controllers\Analytics\PurchasingAnalyticsController;
use App\Http\Controllers\Analytics\QcAnalyticsController;
use App\Http\Controllers\Analytics\SupplierAuditAnalyticsController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\LogoutOtherDevicesController;
use App\Http\Controllers\Auth\PasswordAssistanceController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\ProfileTwoFactorController;
use App\Http\Controllers\Auth\RevokeKnownDeviceController;
use App\Http\Controllers\Auth\RevokeSessionController;
use App\Http\Controllers\Auth\SessionHeartbeatController;
use App\Http\Controllers\Auth\SessionReauthController;
use App\Http\Controllers\Auth\SessionReconnectController;
use App\Http\Controllers\Auth\SessionStatusController;
use App\Http\Controllers\Auth\SsoAuthorizeController;
use App\Http\Controllers\Auth\SsoCallbackController;
use App\Http\Controllers\Auth\SsoEntryController;
use App\Http\Controllers\Auth\SupplierRegistrationController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\BusinessHolidayController;
use App\Http\Controllers\ContextSmartPanelController;
use App\Http\Controllers\ConversationMessageController;
use App\Http\Controllers\ConversationParticipantController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\ExportDefinitionController;
use App\Http\Controllers\ExportDocumentLookupController;
use App\Http\Controllers\ExportDownloadController;
use App\Http\Controllers\ExportPresetController;
use App\Http\Controllers\ExportPreviewController;
use App\Http\Controllers\ExportSearchSuggestionController;
use App\Http\Controllers\Finance\AdvanceMonitoringController;
use App\Http\Controllers\Finance\ApprovalSettingController;
use App\Http\Controllers\Finance\FinanceDashboardController;
use App\Http\Controllers\Finance\FinanceDrpController;
use App\Http\Controllers\Finance\FinanceDrpPaidController;
use App\Http\Controllers\Finance\FinanceGaClaimController;
use App\Http\Controllers\Finance\FinanceInvoiceController;
use App\Http\Controllers\Finance\FinanceVendorController;
use App\Http\Controllers\Finance\LocalInvoiceSettlementController;
use App\Http\Controllers\Finance\LocalPoDocumentBatchController;
use App\Http\Controllers\Finance\LocalProcurementController;
use App\Http\Controllers\Finance\LocalProcurementImportController;
use App\Http\Controllers\Finance\PaymentVoucherController as FinancePaymentVoucherController;
use App\Http\Controllers\Ga\AdvanceSettlementController;
use App\Http\Controllers\Ga\DeptHeadApprovalController;
use App\Http\Controllers\Ga\EmployeeBankAccountController;
use App\Http\Controllers\Ga\EmployeeController;
use App\Http\Controllers\Ga\GaApprovalController;
use App\Http\Controllers\Ga\GaController;
use App\Http\Controllers\Ga\PaymentVoucherController as GaPaymentVoucherController;
use App\Http\Controllers\Ga\SelfServiceClaimController;
use App\Http\Controllers\GaClaimDocumentController;
use App\Http\Controllers\GlobalSearchController;
use App\Http\Controllers\GridRecordDetailController;
use App\Http\Controllers\ImportSupplierLegalDocumentController;
use App\Http\Controllers\ImportSupplierScorecardController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\LocalGoodsReceiptTableController;
use App\Http\Controllers\LocalInvoiceDocumentController;
use App\Http\Controllers\LocalInvoiceLineDetailController;
use App\Http\Controllers\LocalInvoicePaymentAdviceController;
use App\Http\Controllers\LocalInvoiceReceiptController;
use App\Http\Controllers\LocalSupplier\InformationController;
use App\Http\Controllers\LocalSupplier\InvoiceController as LocalSupplierInvoiceController;
use App\Http\Controllers\LocalSupplier\OwnAuditAnalyticsController;
use App\Http\Controllers\LocalSupplier\OwnInvoiceAnalyticsController;
use App\Http\Controllers\LocalSupplier\PurchaseOrderController as LocalSupplierPurchaseOrderController;
use App\Http\Controllers\LocalSupplier\SupplierAuditController as LocalSupplierAuditController;
use App\Http\Controllers\LocalSupplier\VendorProfileController;
use App\Http\Controllers\NegotiationApprovalController;
use App\Http\Controllers\NegotiationController;
use App\Http\Controllers\NegotiationDecisionController;
use App\Http\Controllers\NegotiationEvidenceController;
use App\Http\Controllers\NegotiationOfferController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PortalLegacyPathController;
use App\Http\Controllers\PortalPageController;
use App\Http\Controllers\PrintPreviewController;
use App\Http\Controllers\ProfileAvatarController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Purchasing\ArrivalScheduleController as PurchasingArrivalScheduleController;
use App\Http\Controllers\Purchasing\AwardConsolidationController;
use App\Http\Controllers\Purchasing\ConversationController;
use App\Http\Controllers\Purchasing\ExportController;
use App\Http\Controllers\Purchasing\HistoricalPriceComparisonController;
use App\Http\Controllers\Purchasing\ImportSupplierController;
use App\Http\Controllers\Purchasing\InterSupplierComparisonController;
use App\Http\Controllers\Purchasing\MaterialCalculationController;
use App\Http\Controllers\Purchasing\MaterialClaimController;
use App\Http\Controllers\Purchasing\MaterialMasterSearchController;
use App\Http\Controllers\Purchasing\MaterialReferencePriceController;
use App\Http\Controllers\Purchasing\OutstandingMaterialController as PurchasingOutstandingMaterialController;
use App\Http\Controllers\Purchasing\PaymentVoucherController as PurchasingPaymentVoucherController;
use App\Http\Controllers\Purchasing\PdfController;
use App\Http\Controllers\Purchasing\PeriodController;
use App\Http\Controllers\Purchasing\PoDocumentController;
use App\Http\Controllers\Purchasing\PoItemProgressController;
use App\Http\Controllers\Purchasing\PoShipmentDocumentStatusController;
use App\Http\Controllers\Purchasing\PriceComparisonAwardController;
use App\Http\Controllers\Purchasing\PrItemController;
use App\Http\Controllers\Purchasing\PurchaseOrderController;
use App\Http\Controllers\Purchasing\PurchaseRequisitionDeadlineController;
use App\Http\Controllers\Purchasing\PurchaseRequisitionOfferOpeningController;
use App\Http\Controllers\Purchasing\PurchaseRequisitionSupplierController;
use App\Http\Controllers\Purchasing\PurchasingController;
use App\Http\Controllers\Purchasing\PurchasingDrpController;
use App\Http\Controllers\Purchasing\PurchasingLocalVendorController;
use App\Http\Controllers\Purchasing\QuotationListController;
use App\Http\Controllers\Purchasing\ReportController;
use App\Http\Controllers\Purchasing\ShipmentController;
use App\Http\Controllers\Purchasing\SupplierAuditController as PurchasingSupplierAuditController;
use App\Http\Controllers\Purchasing\VsBestPriceComparisonController;
use App\Http\Controllers\Qc\DashboardController;
use App\Http\Controllers\Qc\QcExportController;
use App\Http\Controllers\Qc\QcInspectionController;
use App\Http\Controllers\ReceiptVerificationController;
use App\Http\Controllers\Supplier\ArrivalScheduleController as SupplierArrivalScheduleController;
use App\Http\Controllers\Supplier\ClaimController;
use App\Http\Controllers\Supplier\ExportController as SupplierExportController;
use App\Http\Controllers\Supplier\GoodsLocationController;
use App\Http\Controllers\Supplier\OutstandingMaterialController as SupplierOutstandingMaterialController;
use App\Http\Controllers\Supplier\OwnPriceFrontierController;
use App\Http\Controllers\Supplier\OwnScorecardAnalyticsController;
use App\Http\Controllers\Supplier\PurchasingRequestController;
use App\Http\Controllers\Supplier\QuotationController;
use App\Http\Controllers\Supplier\SupplierCompanyProfileController;
use App\Http\Controllers\Supplier\SupplierController;
use App\Http\Controllers\Supplier\SupplierPriceHistoryController;
use App\Http\Controllers\Supplier\SupplierPurchaseOrderController;
use App\Http\Controllers\Supplier\SupplierShipmentController;
use App\Http\Controllers\SupplierContextController;
use App\Http\Controllers\SupplierMasterDocumentController;
use App\Http\Controllers\SupplierRegistrationReviewController;
use App\Http\Controllers\Telemetry\FrontendTelemetryController;
use App\Http\Controllers\Ui\LookupController;
use App\Http\Controllers\UserNotificationPreferenceController;
use App\Http\Controllers\UserPreferenceController;
use App\Http\Controllers\UserTableViewController;
use App\Http\Controllers\VendorLineDetailController;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Models\PurchaseRequisition;
use App\Models\ShipmentDocument;
use App\Services\MenuAccess\MenuAccessService;
use App\Support\PortalPath;
use App\Support\WorkspaceShell;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Local Supplier, Context and Shared Local Documents
|--------------------------------------------------------------------------
*/
Route::prefix(PortalPath::prefix())->group(function () {
    Route::middleware(['auth', 'role:supplier'])->group(function () {
        Route::get('/supplier-context', [SupplierContextController::class, 'index'])->name('supplier-context.index');
        Route::post('/supplier-context', [SupplierContextController::class, 'store'])->name('supplier-context.store');
    });
    Route::middleware(['auth', 'role:supplier', 'supplier.scope:local'])->prefix('local-supplier')->name('local-supplier.')->group(function () {
        Route::get('/dashboard', [LocalSupplierInvoiceController::class, 'dashboard'])->name('dashboard');
        Route::get('/analytics/own-invoices', [OwnInvoiceAnalyticsController::class, 'show'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.own-invoices');
        Route::get('/purchase-orders', [LocalSupplierPurchaseOrderController::class, 'index'])->name('purchase-orders.index');
        Route::get('/purchase-orders/grid-data', [LocalSupplierPurchaseOrderController::class, 'gridData'])
            ->middleware('no-store')
            ->name('purchase-orders.grid-data');
        Route::get('/purchase-orders/search', [LocalSupplierInvoiceController::class, 'searchPurchaseOrders'])->name('purchase-orders.search');
        Route::get('/purchase-orders/{purchaseOrder}/goods-receipts/grid-data', [LocalGoodsReceiptTableController::class, 'gridData'])
            ->middleware('no-store')
            ->name('purchase-orders.goods-receipts.grid-data');
        Route::get('/purchase-orders/{purchaseOrder}/goods-receipts/{goodsReceipt}', [LocalGoodsReceiptTableController::class, 'show'])
            ->name('purchase-orders.gr.show');
        Route::get('/purchase-orders/{purchaseOrder}/satellite', [LocalSupplierPurchaseOrderController::class, 'satellite'])->name('purchase-orders.satellite');
        Route::get('/purchase-orders/{purchase_order}', [LocalSupplierPurchaseOrderController::class, 'show'])->name('purchase-orders.show');
        Route::get('/invoices', [LocalSupplierInvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/invoices/grid-data', [LocalSupplierInvoiceController::class, 'gridData'])
            ->middleware('no-store')
            ->name('invoices.grid-data');
        Route::get('/invoices/create', [LocalSupplierInvoiceController::class, 'create'])->name('invoices.create');
        Route::post('/invoices', [LocalSupplierInvoiceController::class, 'store'])->middleware('throttle:30,1')->name('invoices.store');
        Route::get('/invoices/{invoice}/gr-history/{grHistory}', [LocalInvoiceLineDetailController::class, 'showGrHistory'])
            ->name('invoices.gr-history.show');
        Route::get('/invoices/{invoice}/transfers/{transfer}', [LocalInvoiceLineDetailController::class, 'showTransfer'])
            ->name('invoices.transfers.show');
        Route::get('/invoices/{invoice}', [LocalSupplierInvoiceController::class, 'show'])->name('invoices.show');
        Route::get('/invoices/{invoice}/revision', [LocalSupplierInvoiceController::class, 'revision'])->name('invoices.revision');
        Route::post('/invoices/{invoice}/resubmit', [LocalSupplierInvoiceController::class, 'resubmit'])->middleware('throttle:30,1')->name('invoices.resubmit');
        Route::post('/invoices/{invoice}/cancel', [LocalSupplierInvoiceController::class, 'cancel'])->middleware('throttle:30,1')->name('invoices.cancel');
        Route::get('/invoices/{invoice}/receipt', [LocalInvoiceReceiptController::class, 'show'])->name('invoices.receipt');
        // Name ends in ".print" so LimitOperationalRequests applies the pdf budget.
        Route::get('/invoices/{invoice}/receipt/print', [LocalInvoiceReceiptController::class, 'pdf'])->name('invoices.receipt.print');
        Route::get('/invoices/{invoice}/payment-advice/print', [LocalInvoicePaymentAdviceController::class, 'pdf'])
            ->middleware('no-store')
            ->name('invoices.payment-advice.print');
        Route::get('/vendor-profile', [VendorProfileController::class, 'show'])->name('vendor-profile.show');
        Route::get('/vendor-profile/bank-accounts/{vendorBankAccount}', [VendorLineDetailController::class, 'showOwnBankAccount'])
            ->name('vendor-profile.bank-accounts.show');
        Route::post('/vendor-profile/change-requests', [VendorProfileController::class, 'storeChangeRequest'])->name('vendor-profile.change-requests.store');
        Route::post('/vendor-profile/documents', [VendorProfileController::class, 'uploadDocument'])->name('vendor-profile.documents.upload');
        Route::get('/information', [InformationController::class, 'index'])->name('information');
        Route::get('/information/grid-data', [InformationController::class, 'gridData'])
            ->middleware('no-store')
            ->name('information.grid-data');
        Route::get('/information/{announcement}', [InformationController::class, 'show'])->name('information.show');
        // Supplier Audit
        Route::get('/supplier-audits', [LocalSupplierAuditController::class, 'index'])->name('supplier-audits.index');
        Route::get('/supplier-audits/grid-data', [LocalSupplierAuditController::class, 'gridData'])
            ->middleware('no-store')
            ->name('supplier-audits.grid-data');
        Route::get('/supplier-audits/{supplierAudit}', [LocalSupplierAuditController::class, 'show'])->name('supplier-audits.show');
        Route::get('/analytics/supplier-audits/{supplierAudit}', [OwnAuditAnalyticsController::class, 'show'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.supplier-audits.show');
        Route::get('/supplier-audits/{supplierAudit}/edit', [LocalSupplierAuditController::class, 'edit'])->name('supplier-audits.edit');
        Route::put('/supplier-audits/{supplierAudit}', [LocalSupplierAuditController::class, 'update'])->middleware('throttle:30,1')->name('supplier-audits.update');
        Route::patch('/supplier-audits/{supplierAudit}/answers', [LocalSupplierAuditController::class, 'autosave'])->middleware('throttle:120,1')->name('supplier-audits.autosave');
    });
    Route::get('/local-invoice-documents/{document}', [LocalInvoiceDocumentController::class, 'show'])->middleware(['auth', 'role:supplier,accounting,finance,admin,purchasing'])->name('local-invoice-documents.show');
    Route::get('/supplier-master-documents/{document}', [SupplierMasterDocumentController::class, 'show'])->middleware(['auth', 'role:supplier,finance,purchasing,admin'])->name('supplier-master-documents.show');
    Route::get('/ga-claim-documents/{document}', [GaClaimDocumentController::class, 'show'])->middleware(['auth', 'role:ga,finance,admin,purchasing,qc,employee,accounting'])->name('ga-claim-documents.show');

    // Department Head Approvals (Advance Payment requests — accessible to active Dept Heads of any internal role + Finance/Admin escalations)
    Route::middleware(['auth', 'role:admin,finance,purchasing,ga,qc,employee,accounting'])
        ->prefix('dept-head')
        ->name('dept-head.')
        ->group(function () {
            Route::prefix('approvals')
                ->name('approvals.')
                ->controller(DeptHeadApprovalController::class)
                ->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::get('/grid-data', 'gridData')->middleware('no-store')->name('grid-data');
                    Route::get('/{claim}', 'show')->name('show');
                    Route::post('/{claim}/approve', 'approve')->name('approve');
                    Route::post('/{claim}/reject', 'reject')->name('reject');
                    Route::get('/{claim}/voucher/print', 'printVoucher')->name('voucher.print');
                });
        });
    Route::get('/context-panel/{entityType}/{hash}', [ContextSmartPanelController::class, 'show'])
        ->middleware(['auth', 'throttle:120,1'])
        ->whereIn('entityType', ['import-pr', 'import-po', 'local-po', 'local-invoice', 'payment-batch'])
        ->name('context-panel.show');
    Route::get('/context-panel/{entityType}/{hash}/timeline', [ContextSmartPanelController::class, 'timeline'])
        ->middleware(['auth', 'throttle:120,1', 'no-store'])
        ->whereIn('entityType', ['import-pr', 'import-po', 'local-po', 'local-invoice', 'payment-batch'])
        ->name('context-panel.timeline');

    /*
    |--------------------------------------------------------------------------
    | Accounting Compatibility Routes
    |--------------------------------------------------------------------------
    */
    Route::middleware(['auth', 'role:accounting,finance,admin'])->prefix('accounting')->name('accounting.')->group(function () {
        Route::get('/dashboard', [AccountingInvoiceController::class, 'dashboard'])->name('dashboard');
        Route::get('/invoices', [AccountingInvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/invoices/grid-data', [AccountingInvoiceController::class, 'gridData'])
            ->middleware('no-store')
            ->name('invoices.grid-data');
        Route::get('/physical-verification', [AccountingInvoiceController::class, 'index'])->name('physical-verification');
        Route::get('/physical-verification/grid-data', [AccountingInvoiceController::class, 'physicalVerificationGridData'])
            ->middleware('no-store')
            ->name('physical-verification.grid-data');
        Route::get('/payment-schedule', [AccountingInvoiceController::class, 'index'])->name('payment-schedule');
        Route::get('/payment-schedule/grid-data', [AccountingInvoiceController::class, 'paymentScheduleGridData'])
            ->middleware('no-store')
            ->name('payment-schedule.grid-data');
        Route::get('/invoices/{invoice}/gr-history/{grHistory}', [LocalInvoiceLineDetailController::class, 'showGrHistory'])
            ->name('invoices.gr-history.show');
        Route::get('/invoices/{invoice}/transfers/{transfer}', [LocalInvoiceLineDetailController::class, 'showTransfer'])
            ->name('invoices.transfers.show');
        Route::get('/invoices/{invoice}', [AccountingInvoiceController::class, 'show'])->name('invoices.show');
        Route::get('/invoices/{invoice}/receipt', [LocalInvoiceReceiptController::class, 'show'])->name('invoices.receipt');
        Route::get('/invoices/{invoice}/receipt/print', [LocalInvoiceReceiptController::class, 'pdf'])->name('invoices.receipt.print');
        Route::get('/reports', [AccountingReportController::class, 'index'])->name('reports');
        Route::post('/reports/export', [AccountingReportController::class, 'export'])->name('reports.export');
    });

    /*
    |--------------------------------------------------------------------------
    | Finance Routes
    |--------------------------------------------------------------------------
    */
    Route::middleware(['auth', 'role:finance,admin,purchasing'])->prefix('finance')->name('finance.')->group(function () {
        Route::get('/invoices/{invoice}/receipt', [LocalInvoiceReceiptController::class, 'show'])->name('invoices.receipt');
        Route::get('/invoices/{invoice}/receipt/print', [LocalInvoiceReceiptController::class, 'pdf'])->name('invoices.receipt.print');
        Route::get('/invoices/{invoice}/payment-advice/print', [LocalInvoicePaymentAdviceController::class, 'pdf'])
            ->middleware('no-store')
            ->name('invoices.payment-advice.print');
    });

    Route::middleware(['auth', 'role:finance,admin'])->prefix('finance')->name('finance.')->group(function () {
        // Dashboard & Forecast
        Route::get('/dashboard', [FinanceDashboardController::class, 'dashboard'])->name('dashboard');
        Route::get('/forecast', [FinanceDashboardController::class, 'forecast'])->name('forecast');
        Route::get('/analytics/dashboard-ops', [FinanceAnalyticsController::class, 'dashboardOps'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.dashboard-ops');

        // Invoice Register & Verification
        Route::get('/invoices', [FinanceInvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/invoices/grid-data', [FinanceInvoiceController::class, 'gridData'])
            ->middleware('no-store')
            ->name('invoices.grid-data');
        Route::get('/invoices/summary', [FinanceInvoiceController::class, 'summary'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('invoices.summary');
        Route::get('/invoices/{invoice}/gr-history/{grHistory}', [LocalInvoiceLineDetailController::class, 'showGrHistory'])
            ->name('invoices.gr-history.show');
        Route::get('/invoices/{invoice}/transfers/{transfer}', [LocalInvoiceLineDetailController::class, 'showTransfer'])
            ->name('invoices.transfers.show');
        Route::get('/invoices/{invoice}', [FinanceInvoiceController::class, 'show'])->name('invoices.show');

        // Cashier Physical Receipt
        Route::post('/invoices/{invoice}/receive-physical', [FinanceInvoiceController::class, 'receivePhysical'])->name('invoices.receive-physical');

        // Section A & Section B Verification
        Route::post('/invoices/{invoice}/verify-section-a', [FinanceInvoiceController::class, 'verifySectionA'])->name('invoices.verify-section-a');
        Route::post('/invoices/{invoice}/verify-section-b', [FinanceInvoiceController::class, 'verifySectionB'])->name('invoices.verify-section-b');
        Route::post('/invoices/{invoice}/approve-ready-to-pay', [FinanceInvoiceController::class, 'approveReadyToPay'])->name('invoices.approve-ready-to-pay');
        Route::post('/invoices/{invoice}/request-revision', [FinanceInvoiceController::class, 'requestRevision'])->name('invoices.request-revision');
        Route::post('/invoices/{invoice}/reject', [FinanceInvoiceController::class, 'reject'])->name('invoices.reject');

        // DRP Supplier
        Route::get('/drp-supplier', [FinanceDrpController::class, 'indexSupplier'])->name('drp.supplier');
        Route::get('/drp-supplier/candidates/grid-data', [FinanceDrpController::class, 'supplierCandidatesGridData'])->middleware('no-store')->name('drp.supplier.candidates.grid-data');
        Route::get('/drp-supplier/batches/grid-data', [FinanceDrpController::class, 'supplierBatchesGridData'])->middleware('no-store')->name('drp.supplier.batches.grid-data');
        Route::post('/drp-supplier', [FinanceDrpController::class, 'createSupplierBatch'])->name('drp.supplier.create');

        // DRP Claim
        Route::get('/drp-ga', [FinanceDrpController::class, 'indexGa'])->name('drp.ga');
        Route::get('/drp-ga/candidates/grid-data', [FinanceDrpController::class, 'gaCandidatesGridData'])->middleware('no-store')->name('drp.ga.candidates.grid-data');
        Route::get('/drp-ga/batches/grid-data', [FinanceDrpController::class, 'gaBatchesGridData'])->middleware('no-store')->name('drp.ga.batches.grid-data');
        Route::post('/drp-ga', [FinanceDrpController::class, 'createGaBatch'])->name('drp.ga.create');

        // DRP Paid
        Route::get('/drp-paid', [FinanceDrpPaidController::class, 'index'])->name('drp.paid.index');
        Route::get('/drp-paid/grid-data', [FinanceDrpPaidController::class, 'gridData'])->middleware('no-store')->name('drp.paid.grid-data');
        Route::get('/drp-paid/{batch}/mark-paid-modal', [FinanceDrpPaidController::class, 'markPaidModal'])->middleware('no-store')->name('drp.paid.mark-paid-modal');
        Route::post('/drp-paid/{batch}/mark-paid', [FinanceDrpPaidController::class, 'markBatchPaid'])->name('drp.paid.mark-paid');

        // GA Claims Register & Verification
        Route::get('/ga-claims', [FinanceGaClaimController::class, 'index'])->name('ga-claims.index');
        Route::get('/ga-claims/grid-data', [FinanceGaClaimController::class, 'gridData'])->middleware('no-store')->name('ga-claims.grid-data');
        Route::post('/ga-claims/nominative-export', [FinanceGaClaimController::class, 'nominativeExport'])->name('ga-claims.nominative-export');
        // Advance Payment monitoring; static segments stay above {claim}.
        Route::get('/ga-claims/advances', [AdvanceMonitoringController::class, 'index'])->name('ga-claims.advances.index');
        Route::get('/ga-claims/advances/grid-data', [AdvanceMonitoringController::class, 'gridData'])->middleware('no-store')->name('ga-claims.advances.grid-data');
        Route::match(['get', 'post'], '/ga-claims/advances/export', [AdvanceMonitoringController::class, 'export'])->name('ga-claims.advances.export');
        Route::get('/ga-claims/{claim}', [FinanceGaClaimController::class, 'show'])->name('ga-claims.show');
        Route::post('/ga-claims/{claim}/verify', [FinanceGaClaimController::class, 'verify'])->name('ga-claims.verify');
        Route::post('/ga-claims/{claim}/resubmit', [FinanceGaClaimController::class, 'resubmit'])->name('ga-claims.resubmit');
        Route::post('/ga-claims/{claim}/reverify-bank', [FinanceGaClaimController::class, 'reverifyBank'])->name('ga-claims.reverify-bank');
        Route::post('/ga-claims/{claim}/cancel', [FinanceGaClaimController::class, 'cancel'])->name('ga-claims.cancel');
        Route::get('/ga-claims/{claim}/settlement', [AdvanceSettlementController::class, 'create'])->name('ga-claims.settlement.create');
        Route::post('/ga-claims/{claim}/settlement', [AdvanceSettlementController::class, 'store'])->name('ga-claims.settlement.store');
        Route::delete('/ga-claims/{claim}/settlement/draft', [AdvanceSettlementController::class, 'destroyDraft'])->name('ga-claims.settlement.draft.destroy');
        Route::post('/ga-claims/{claim}/settlement/verify', [AdvanceSettlementController::class, 'verify'])->name('ga-claims.settlement.verify');
        Route::get('/ga-claims/{claim}/voucher/print', [FinanceGaClaimController::class, 'printVoucher'])->name('ga-claims.voucher.print');

        // Employee Master & Account Provisioning (shared with GA)
        Route::get('/employees/grid-data', [EmployeeController::class, 'gridData'])->middleware('no-store')->name('employees.grid-data');
        Route::patch('/employees/inline', [EmployeeController::class, 'inlineUpdate'])->middleware(['throttle:30,1', 'no-store'])->name('employees.inline-update');
        Route::resource('employees', EmployeeController::class)->only(['index', 'show', 'store', 'update']);
        Route::post('/employees/{employee}/toggle-status', [EmployeeController::class, 'toggleStatus'])->name('employees.toggle-status');
        Route::post('/employees/{employee}/bank-accounts', [EmployeeBankAccountController::class, 'store'])
            ->middleware('throttle:30,1')
            ->name('employees.bank-accounts.store');
        Route::put('/employees/{employee}/bank-accounts/{bankAccount}', [EmployeeBankAccountController::class, 'update'])
            ->scopeBindings()
            ->middleware('throttle:30,1')
            ->name('employees.bank-accounts.update');
        Route::post('/employees/{employee}/bank-accounts/{bankAccount}/set-primary', [EmployeeBankAccountController::class, 'setPrimary'])
            ->scopeBindings()
            ->middleware('throttle:30,1')
            ->name('employees.bank-accounts.set-primary');
        Route::post('/employees/{employee}/bank-accounts/{bankAccount}/toggle-status', [EmployeeBankAccountController::class, 'toggleStatus'])
            ->scopeBindings()
            ->middleware('throttle:30,1')
            ->name('employees.bank-accounts.toggle-status');

        // Office holidays (shared with Admin)
        Route::prefix('business-holidays')->name('business-holidays.')->controller(BusinessHolidayController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/grid-data', 'gridData')->middleware('no-store')->name('grid-data');
            Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
            Route::put('/{businessHoliday}', 'update')->middleware('throttle:30,1')->name('update');
            Route::delete('/{businessHoliday}', 'destroy')->middleware('throttle:30,1')->name('destroy');
        });

        // Master Department (shared with Admin and Purchasing)
        Route::prefix('departments')->name('departments.')->controller(DepartmentController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/grid-data', 'gridData')->middleware('no-store')->name('grid-data');
            Route::patch('/inline', 'inlineUpdate')->middleware(['throttle:30,1', 'no-store'])->name('inline-update');
            Route::get('/{department}', 'show')->name('show');
            Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
            Route::put('/{department}', 'update')->middleware('throttle:30,1')->name('update');
            Route::patch('/{department}/status', 'status')->middleware('throttle:30,1')->name('status');
            Route::delete('/{department}', 'destroy')->middleware('throttle:30,1')->name('destroy');
            Route::get('/{department}/members/grid-data', 'membersGridData')->middleware('no-store')->name('members.grid-data');
            Route::post('/{department}/members', 'addMember')->middleware('throttle:30,1')->name('members.store');
        });

        // Finance-configurable Department Head approval policy & audited bypass
        Route::prefix('approval-settings')->name('approval-settings.')->controller(ApprovalSettingController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/pending-claims/grid-data', 'pendingClaimsGridData')->middleware('no-store')->name('pending-claims.grid-data');
            Route::put('/', 'update')->middleware('throttle:30,1')->name('update');
            Route::patch('/departments/{department}', 'updateDepartment')->middleware('throttle:30,1')->name('departments.update');
            Route::post('/bypass-dept-head', 'bypassDeptHead')->middleware('throttle:30,1')->name('bypass-dept-head');
        });

        // DRP Bulk Transfer Export (multi-batch → single TARIKAN TRANSFER workbook)
        Route::post('/drp/export-transfer', [FinanceDrpController::class, 'exportTransferBulk'])->name('drp.export-transfer');

        // DRP Batch Detail, Finalize, Item Removal, Fee Override, Voucher, Pay
        Route::match(['get', 'post'], '/drp/{batch}/export', [FinanceDrpController::class, 'export'])->name('drp.export');
        Route::get('/drp/{batch}/lines/{paymentItem}', [FinanceDrpController::class, 'showLine'])->name('drp.items.show');
        Route::get('/drp/{batch}', [FinanceDrpController::class, 'show'])->name('drp.show');
        Route::post('/drp/{batch}/finalize', [FinanceDrpController::class, 'finalize'])->name('drp.finalize');
        Route::post('/drp/{batch}/cancel', [FinanceDrpController::class, 'cancelBatch'])->name('drp.cancel');
        Route::post('/drp-items/{item}/remove', [FinanceDrpController::class, 'removeItem'])->name('drp.remove-item');
        Route::post('/drp-groups/{group}/fee-override', [FinanceDrpController::class, 'overrideFee'])->name('drp.override-fee');
        Route::post('/drp-groups/{group}/voucher', [FinanceDrpController::class, 'assignVoucher'])->name('drp.assign-voucher');

        // Authoritative Local PO / whole-GR master (no delete routes)
        Route::prefix('local-procurement')->name('local-procurement.')->group(function () {
            Route::get('/', [LocalProcurementController::class, 'index'])->name('index');
            Route::get('/grid-data', [LocalProcurementController::class, 'gridData'])
                ->middleware('no-store')
                ->name('grid-data');
            Route::get('/create', [LocalProcurementController::class, 'create'])->name('create');
            Route::get('/pr-suggestions', [LocalProcurementController::class, 'prSuggestions'])->middleware('throttle:120,1')->name('pr-suggestions');
            Route::get('/po-suggestions', [LocalProcurementController::class, 'poSuggestions'])->middleware('throttle:120,1')->name('po-suggestions');
            Route::get('/imports', [LocalProcurementImportController::class, 'index'])->name('imports.index');
            Route::get('/imports/{procurementImport}', [LocalProcurementImportController::class, 'status'])->name('imports.status');
            Route::get('/imports/{procurementImport}/records', [LocalProcurementImportController::class, 'records'])->name('imports.records');
            Route::get('/imports/{procurementImport}/errors', [LocalProcurementImportController::class, 'errors'])->name('imports.errors');
            Route::get('/imports/{procurementImport}/errors/download', [LocalProcurementImportController::class, 'downloadErrors'])->middleware('throttle:10,1')->name('imports.errors.download');
            Route::post('/imports/{procurementImport}/cancel', [LocalProcurementImportController::class, 'cancel'])->middleware('throttle:15,1')->name('imports.cancel');
            Route::post('/imports/{procurementImport}/revalidate', [LocalProcurementImportController::class, 'revalidate'])->middleware('throttle:15,1')->name('imports.revalidate');
            Route::post('/', [LocalProcurementController::class, 'store'])->name('store');
            Route::get('/import/po/template', [LocalProcurementController::class, 'poTemplate'])->name('import.po.template');
            Route::post('/import/po/preview', [LocalProcurementController::class, 'poPreview'])->middleware('throttle:15,1')->name('import.po.preview');
            Route::post('/import/po/confirm', [LocalProcurementController::class, 'poConfirm'])->middleware('throttle:15,1')->name('import.po.confirm');
            Route::get('/import/gr/template', [LocalProcurementController::class, 'grTemplate'])->name('import.gr.template');
            Route::post('/import/gr/preview', [LocalProcurementController::class, 'grPreview'])->middleware('throttle:15,1')->name('import.gr.preview');
            Route::post('/import/gr/confirm', [LocalProcurementController::class, 'grConfirm'])->middleware('throttle:15,1')->name('import.gr.confirm');
            Route::post('/upload-po', [LocalProcurementController::class, 'uploadPo'])->name('upload-po');
            Route::post('/upload-gr', [LocalProcurementController::class, 'uploadGr'])->middleware('throttle:15,1')->name('upload-gr');
            Route::get('/po-documents/{poDocumentBatch}', [LocalPoDocumentBatchController::class, 'status'])->name('po-documents.status');
            Route::post('/po-documents/{poDocumentBatch}/retry', [LocalPoDocumentBatchController::class, 'retry'])->middleware('throttle:15,1')->name('po-documents.retry');
            Route::get('/{purchaseOrder}/goods-receipts/grid-data', [LocalGoodsReceiptTableController::class, 'gridData'])
                ->middleware('no-store')
                ->name('goods-receipts.grid-data');
            Route::patch('/{purchaseOrder}/goods-receipts/inline', [LocalGoodsReceiptTableController::class, 'inlineUpdate'])
                ->middleware(['throttle:30,1', 'no-store'])
                ->name('goods-receipts.inline-update');
            Route::get('/{purchaseOrder}/goods-receipts/{goodsReceipt}', [LocalGoodsReceiptTableController::class, 'show'])
                ->name('gr.show');
            Route::get('/{purchaseOrder}/satellite', [LocalProcurementController::class, 'satellite'])->name('satellite');
            Route::get('/{purchaseOrder}', [LocalProcurementController::class, 'show'])->name('show');
            Route::get('/{purchaseOrder}/edit', [LocalProcurementController::class, 'edit'])->name('edit');
            Route::put('/{purchaseOrder}', [LocalProcurementController::class, 'update'])->name('update');
            Route::post('/{purchaseOrder}/close', [LocalProcurementController::class, 'close'])->name('close');
            Route::post('/{purchaseOrder}/cancel', [LocalProcurementController::class, 'cancel'])->name('cancel');
            Route::post('/{purchaseOrder}/restore', [LocalProcurementController::class, 'restore'])->middleware('throttle:30,1')->name('restore');
            Route::post('/{purchaseOrder}/goods-receipts', [LocalProcurementController::class, 'storeGoodsReceipt'])->middleware('throttle:30,1')->name('goods-receipts.store');
            Route::put('/goods-receipts/{goodsReceipt}', [LocalProcurementController::class, 'updateGoodsReceipt'])->name('goods-receipts.update');
            Route::post('/goods-receipts/{goodsReceipt}/cancel', [LocalProcurementController::class, 'cancelGoodsReceipt'])->name('goods-receipts.cancel');
            Route::post('/goods-receipts/{goodsReceipt}/document', [LocalProcurementController::class, 'uploadGrDocument'])->middleware('throttle:30,1')->name('goods-receipts.document');
            Route::post('/goods-receipts/{goodsReceipt}/restore', [LocalProcurementController::class, 'restoreGoodsReceipt'])->middleware('throttle:30,1')->name('goods-receipts.restore');
        });

        // One invoice -> one Voucher Bayar -> one settlement; corrections are separate transfers.
        Route::post('/drp-items/{item}/voucher', [LocalInvoiceSettlementController::class, 'finalizeVoucher'])->name('vouchers.finalize');
        Route::post('/drp-items/{item}/voucher/generate', [LocalInvoiceSettlementController::class, 'generateVoucher'])->name('vouchers.generate');
        Route::get('/vouchers/{voucher}', [LocalInvoiceSettlementController::class, 'showVoucher'])->name('vouchers.show');
        Route::get('/vouchers/{voucher}/print', [LocalInvoiceSettlementController::class, 'printVoucher'])->name('vouchers.print');
        Route::post('/vouchers/{voucher}/payments', [LocalInvoiceSettlementController::class, 'primaryPayment'])->name('settlements.primary');
        Route::post('/settlements/{payment}/corrections', [LocalInvoiceSettlementController::class, 'correction'])->name('settlements.correction');
        Route::get('/supplier-overpayments', [LocalInvoiceSettlementController::class, 'overpayments'])->name('overpayments.index');
        Route::get('/supplier-overpayments/grid-data', [LocalInvoiceSettlementController::class, 'overpaymentsGridData'])->middleware('no-store')->name('overpayments.grid-data');
        Route::post('/supplier-overpayments/{refund}/settle', [LocalInvoiceSettlementController::class, 'refund'])->name('overpayments.refund');

        // Standalone Payment Vouchers (Voucher Bayar shared with Purchasing)
        Route::prefix('payment-vouchers')->name('payment-vouchers.')->controller(FinancePaymentVoucherController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/grid-data', 'gridData')->middleware('no-store')->name('grid-data');
            Route::match(['get', 'post'], '/export', 'export')->name('export');
            Route::get('/create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('/relations/search', 'relationSuggestions')->name('relations.search');
            Route::get('/drafts/{draft}/edit', 'editDraft')->name('drafts.edit');
            Route::delete('/drafts/{draft}', 'destroyDraft')->name('drafts.destroy');
            Route::get('/drafts/{draft}/documents/{draftDocument}', 'showDraftDocument')->name('drafts.documents.show');
            Route::get('/{paymentVoucher}', 'show')->name('show');
            Route::get('/{paymentVoucher}/print', 'print')->name('print');
            Route::post('/{paymentVoucher}/void', 'void')->name('void');
            Route::get('/{paymentVoucher}/documents/{document}', 'showDocument')->name('documents.show');
        });

        // Master Invoice (Reporting / Query Repository)
        Route::get('/master-invoices', [FinanceInvoiceController::class, 'masterInvoice'])->name('master-invoices');
        Route::get('/master-invoices/grid-data', [FinanceInvoiceController::class, 'masterGridData'])
            ->middleware('no-store')
            ->name('master-invoices.grid-data');
        Route::match(['get', 'post'], '/master-invoices/export', [FinanceInvoiceController::class, 'exportMasterInvoice'])->name('master-invoices.export');

        // Vendor Master & Change Approvals
        Route::get('/vendor-master', [FinanceVendorController::class, 'index'])->name('vendor-master.index');
        Route::get('/vendor-master/grid-data', [FinanceVendorController::class, 'gridData'])->middleware('no-store')->name('vendor-master.grid-data');
        Route::get('/vendor-master/{vendor}', [FinanceVendorController::class, 'show'])->name('vendor-master.show');
        Route::get('/vendor-master/{vendor}/bank-accounts/{vendorBankAccount}', [VendorLineDetailController::class, 'showVendorBankAccount'])
            ->name('vendor-master.bank-accounts.show');
        // Payment term memengaruhi jatuh tempo: konfirmasi password sebelum form dibuka dan saat disimpan.
        Route::get('/vendor-master/{vendor}/payment-term', [FinanceVendorController::class, 'editPaymentTerm'])
            ->middleware('password.confirm')->name('vendor-master.payment-term.edit');
        Route::put('/vendor-master/{vendor}/payment-term', [FinanceVendorController::class, 'updatePaymentTerm'])
            ->middleware(['password.confirm', 'throttle:30,1'])->name('vendor-master.payment-term.update');
        Route::get('/vendor-change-requests/grid-data', [FinanceVendorController::class, 'changeRequestsGridData'])
            ->middleware('no-store')
            ->name('vendor-change-requests.grid-data');
        Route::post('/vendor-change-requests/{request}/approve', [FinanceVendorController::class, 'approveChange'])->name('vendor-change-requests.approve');
        Route::post('/vendor-change-requests/{request}/reject', [FinanceVendorController::class, 'rejectChange'])->name('vendor-change-requests.reject');
    });

    /*
    |--------------------------------------------------------------------------
    | General Affairs Routes
    |--------------------------------------------------------------------------
    */
    Route::middleware(['auth', 'role:admin,finance'])->prefix('ga')->name('ga.')->group(function () {
        Route::get('/claims/{claim}/receipt', [GaController::class, 'receipt'])->name('claims.receipt');
        Route::get('/claims/{claim}/receipt/print', [GaController::class, 'receiptPdf'])->name('claims.receipt.print');
    });

    Route::middleware(['auth', 'role:ga,admin'])->prefix('ga')->name('ga.')->group(function () {
        Route::get('/dashboard', [GaController::class, 'dashboard'])->name('dashboard');

        // GA approval stage (4 Dec 2026): Entertainment Sales, Business Travel, UPD claims and Entertainment advance settlements
        Route::prefix('approvals')->name('approvals.')->controller(GaApprovalController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/grid-data', 'gridData')->middleware('no-store')->name('grid-data');
            Route::get('/{claim}', 'show')->name('show');
            Route::put('/{claim}', 'update')->middleware('throttle:30,1')->name('update');
            Route::post('/{claim}/approve', 'approve')->name('approve');
            Route::post('/{claim}/reject', 'reject')->name('reject');
            Route::get('/{claim}/voucher/print', 'printVoucher')->name('voucher.print');
        });

        // Employee Master
        Route::get('/employees/grid-data', [EmployeeController::class, 'gridData'])->middleware('no-store')->name('employees.grid-data');
        Route::patch('/employees/inline', [EmployeeController::class, 'inlineUpdate'])->middleware(['throttle:30,1', 'no-store'])->name('employees.inline-update');
        Route::resource('employees', EmployeeController::class)->only(['index', 'show', 'store', 'update']);
        Route::post('/employees/{employee}/toggle-status', [EmployeeController::class, 'toggleStatus'])->name('employees.toggle-status');
        Route::post('/employees/{employee}/bank-accounts', [EmployeeBankAccountController::class, 'store'])
            ->middleware('throttle:30,1')
            ->name('employees.bank-accounts.store');
        Route::put('/employees/{employee}/bank-accounts/{bankAccount}', [EmployeeBankAccountController::class, 'update'])
            ->scopeBindings()
            ->middleware('throttle:30,1')
            ->name('employees.bank-accounts.update');
        Route::post('/employees/{employee}/bank-accounts/{bankAccount}/set-primary', [EmployeeBankAccountController::class, 'setPrimary'])
            ->scopeBindings()
            ->middleware('throttle:30,1')
            ->name('employees.bank-accounts.set-primary');
        Route::post('/employees/{employee}/bank-accounts/{bankAccount}/toggle-status', [EmployeeBankAccountController::class, 'toggleStatus'])
            ->scopeBindings()
            ->middleware('throttle:30,1')
            ->name('employees.bank-accounts.toggle-status');

        // Standalone Payment Vouchers & Unified Employee Claims (shared with Finance & Purchasing)
        Route::prefix('payment-vouchers')->name('payment-vouchers.')->controller(GaPaymentVoucherController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/grid-data', 'gridData')->middleware('no-store')->name('grid-data');
            Route::match(['get', 'post'], '/export', 'export')->name('export');
            Route::get('/create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::post('/nominative-export', 'nominativeExport')->name('nominative-export');
            Route::get('/claims/{claim}', 'showClaim')->name('claims.show');
            Route::post('/claims/{claim}/resubmit', 'resubmitClaim')->name('claims.resubmit');
            Route::get('/claims/{claim}/voucher/print', 'printClaimVoucher')->name('claims.voucher.print');
            Route::get('/relations/search', 'relationSuggestions')->name('relations.search');
            Route::get('/drafts/{draft}/edit', 'editDraft')->name('drafts.edit');
            Route::delete('/drafts/{draft}', 'destroyDraft')->name('drafts.destroy');
            Route::get('/drafts/{draft}/documents/{draftDocument}', 'showDraftDocument')->name('drafts.documents.show');
            Route::get('/claims/{claim}/settlement', [AdvanceSettlementController::class, 'create'])->name('claims.settlement.create');
            Route::post('/claims/{claim}/settlement', [AdvanceSettlementController::class, 'store'])->name('claims.settlement.store');
            Route::delete('/claims/{claim}/settlement/draft', [AdvanceSettlementController::class, 'destroyDraft'])->name('claims.settlement.draft.destroy');
            Route::get('/{paymentVoucher}', 'show')->name('show');
            Route::get('/{paymentVoucher}/print', 'print')->name('print');
            Route::post('/{paymentVoucher}/void', 'void')->name('void');
            Route::get('/{paymentVoucher}/documents/{document}', 'showDocument')->name('documents.show');
        });
    });

});

/*
|--------------------------------------------------------------------------
| Guest / Public Routes
|--------------------------------------------------------------------------
*/
Route::get('/', function () {
    return redirect()->route('login');
});
Route::get('/verify-receipt/supplier/{receipt}', [ReceiptVerificationController::class, 'verifySupplier'])
    ->middleware('throttle:60,1')
    ->name('receipts.verify-supplier');
Route::get('/verify-receipt/ga/{receipt}', [ReceiptVerificationController::class, 'verifyGa'])
    ->middleware('throttle:60,1')
    ->name('receipts.verify-ga');

// Application Locale Switcher (Guest & Authenticated)
Route::match(['get', 'post'], '/locale/{locale?}', [LocaleController::class, 'switch'])
    ->middleware('throttle:60,1')
    ->name('locale.switch');

// Supplier Public Registration & Status Tracking
Route::prefix(PortalPath::prefix())->middleware(['no-store', 'registration.geo'])->group(function () {
    Route::get('/supplier/register', [SupplierRegistrationController::class, 'create'])->name('supplier.register');
    Route::post('/supplier/register', [SupplierRegistrationController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('supplier.register.store');

    Route::prefix('supplier/registration')->name('supplier.registration.')->group(function () {
        Route::get('/access', [SupplierRegistrationController::class, 'showAccessForm'])->name('access-form');
        Route::post('/access', [SupplierRegistrationController::class, 'authenticateAccess'])
            ->middleware('throttle:10,1')
            ->name('access');
        Route::post('/access/credentials', [SupplierRegistrationController::class, 'authenticateCredentials'])
            ->middleware('throttle:10,1')
            ->name('access.credentials');
        Route::post('/logout', [SupplierRegistrationController::class, 'logoutAccess'])->name('logout');
        Route::get('/success', [SupplierRegistrationController::class, 'success'])->name('success');

        // Registration session protected routes
        Route::middleware('registration.session')->group(function () {
            Route::get('/status', [SupplierRegistrationController::class, 'status'])->name('status');
            Route::get('/edit', [SupplierRegistrationController::class, 'edit'])->name('edit');
            Route::post('/resubmit', [SupplierRegistrationController::class, 'resubmit'])
                ->middleware('throttle:10,1')
                ->name('resubmit');
            Route::get('/documents/{document}', [SupplierRegistrationController::class, 'downloadDocument'])->name('document.download');
        });
    });
});

Route::prefix(PortalPath::prefix())->group(function () {
    // Supplier Registrations Reviewer (Admin, Finance, Purchasing)
    Route::middleware(['auth', 'role:admin,finance,purchasing'])
        ->prefix('supplier-registrations')
        ->name('supplier-registrations.')
        ->group(function () {
            Route::get('/', [SupplierRegistrationReviewController::class, 'index'])->name('index');
            Route::get('/grid-data', [SupplierRegistrationReviewController::class, 'gridData'])->middleware('no-store')->name('grid-data');
            Route::get('/{attempt}', [SupplierRegistrationReviewController::class, 'show'])->name('show');
            Route::post('/{attempt}/revision', [SupplierRegistrationReviewController::class, 'requestRevision'])->name('revision');
            Route::post('/{attempt}/reject', [SupplierRegistrationReviewController::class, 'reject'])->name('reject');
            Route::post('/{attempt}/approve', [SupplierRegistrationReviewController::class, 'approve'])->name('approve');
            Route::get('/{attempt}/documents/{document}', [SupplierRegistrationReviewController::class, 'downloadDocument'])->name('document');
        });

    /*
    |--------------------------------------------------------------------------
    | Authenticated (Shared) Routes
    |--------------------------------------------------------------------------
    */
    Route::middleware('auth')->group(function () {
        Route::get('/dashboard', function () {
            $user = auth()->user();
            if ($shortcutsHome = WorkspaceShell::shortcutsHomeUrl($user)) {
                return redirect()->to($shortcutsHome);
            }

            $landingUrl = app(MenuAccessService::class)->resolveLandingUrl($user);
            if ($landingUrl !== null) {
                return redirect()->to($landingUrl);
            }

            return response()
                ->view('errors.no-menu-access', [], 403)
                ->header('Cache-Control', 'no-store, private');
        })->name('dashboard');

        Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
        Route::get('/profile/avatar', [ProfileAvatarController::class, 'showSelf'])
            ->middleware('throttle:180,1')
            ->name('profile.avatar.show');
        Route::post('/profile/avatar', [ProfileAvatarController::class, 'store'])
            ->middleware('throttle:20,1')
            ->name('profile.avatar.store');
        Route::delete('/profile/avatar', [ProfileAvatarController::class, 'destroy'])
            ->middleware('throttle:20,1')
            ->name('profile.avatar.destroy');
        Route::get('/users/{user}/avatar', [ProfileAvatarController::class, 'showPeer'])
            ->middleware('throttle:180,1')
            ->name('users.avatar.show');
        Route::get('/profile/security', [ProfileController::class, 'security'])
            ->middleware('no-store')->name('profile.security');
        Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::get('/profile/customization', [UserPreferenceController::class, 'edit'])->name('profile.customization');
        Route::patch('/profile/customization', [UserPreferenceController::class, 'update'])->name('profile.customization.update');
        Route::patch('/profile/theme', [UserPreferenceController::class, 'updateTheme'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('profile.theme.update');
        Route::delete('/profile/customization', [UserPreferenceController::class, 'reset'])->name('profile.customization.reset');
        Route::patch('/profile/dashboard-layout', [UserPreferenceController::class, 'updateDashboardLayout'])->name('profile.dashboard-layout.update');
        Route::post('/telemetry/frontend', [FrontendTelemetryController::class, 'store'])
            ->middleware(['no-store', 'throttle:30,1'])
            ->name('telemetry.frontend.store');
        Route::patch('/profile/workspace-shortcuts', [UserPreferenceController::class, 'updateWorkspaceShortcuts'])
            ->middleware('throttle:60,1')
            ->name('profile.workspace-shortcuts.update');
        Route::middleware(['no-store', 'throttle:60,1'])->prefix('profile/print-defaults')->name('profile.print-defaults.')->group(function () {
            Route::get('/{printKey}', [PrintPreviewController::class, 'showDefaults'])->where('printKey', '[A-Za-z0-9._-]{1,80}')->name('show');
            Route::put('/{printKey}', [PrintPreviewController::class, 'updateDefaults'])->where('printKey', '[A-Za-z0-9._-]{1,80}')->name('update');
            Route::delete('/{printKey}', [PrintPreviewController::class, 'destroyDefaults'])->where('printKey', '[A-Za-z0-9._-]{1,80}')->name('destroy');
        });
        Route::middleware('no-store')->prefix('print')->name('print-preview.')->group(function () {
            Route::post('/list-report', [PrintPreviewController::class, 'listReport'])
                ->middleware('throttle:print-list-report')
                ->name('list-report');
            Route::get('/preview/{printJob}', [PrintPreviewController::class, 'show'])->where('printJob', '[a-z0-9]{16,64}')->name('show');
        });
        Route::middleware('no-store')->prefix('grid')->name('grid-record-detail.')->group(function () {
            Route::get('/record-detail/{recordJob}', [GridRecordDetailController::class, 'show'])
                ->where('recordJob', '[a-z0-9]{16,64}')
                ->name('show');
        });
        Route::middleware('role:admin,purchasing,supplier,qc,accounting,finance,ga,employee')->group(function () {
            Route::get('/profile/notifications', [UserNotificationPreferenceController::class, 'index'])->name('profile.notifications');
            Route::patch('/profile/notifications', [UserNotificationPreferenceController::class, 'update'])->name('profile.notifications.update');
            Route::delete('/profile/notifications', [UserNotificationPreferenceController::class, 'reset'])->name('profile.notifications.reset');
            Route::patch('/profile/notifications/silence', [UserNotificationPreferenceController::class, 'silence'])
                ->middleware(['no-store', 'throttle:30,1'])
                ->name('profile.notifications.silence');
        });
        Route::middleware(['no-store', 'throttle:60,1'])->prefix('table-views')->name('table-views.')->group(function () {
            Route::get('/{tableKey}', [UserTableViewController::class, 'index'])
                ->where('tableKey', '[a-z0-9._-]+')
                ->name('index');
            Route::post('/{tableKey}', [UserTableViewController::class, 'store'])
                ->where('tableKey', '[a-z0-9._-]+')
                ->name('store');
            Route::patch('/{tableView}', [UserTableViewController::class, 'update'])
                ->name('update');
            Route::delete('/{tableView}', [UserTableViewController::class, 'destroy'])
                ->name('destroy');
        });
        Route::get('/ui/lookups/{entity}', [LookupController::class, 'index'])
            ->where('entity', '[a-z_]+')
            ->middleware(['no-store', 'throttle:120,1'])
            ->name('ui.lookups.index');
        Route::get('/search/documents', [GlobalSearchController::class, 'index'])
            ->middleware(['no-store', 'throttle:60,1,global-search'])
            ->name('global-search.index');
        Route::get('/attachments/{attachment}', [AttachmentController::class, 'show'])->name('attachments.show');

        Route::middleware('role:admin,purchasing,supplier,qc,accounting,finance,ga')->group(function () {
            Route::get('/exports', [ExportDownloadController::class, 'index'])->name('exports.index');
            Route::get('/exports/grid-data', [ExportDownloadController::class, 'gridData'])
                ->middleware('no-store')
                ->name('exports.grid-data');
            Route::post('/exports/preview-count', [ExportPreviewController::class, 'count'])
                ->middleware(['throttle:30,1,exports.preview-count', 'no-store'])
                ->name('exports.preview-count');
            Route::get('/exports/search-suggestions', [ExportSearchSuggestionController::class, 'index'])
                ->middleware(['throttle:60,1,exports.search-suggestions', 'no-store'])
                ->name('exports.search-suggestions');
            Route::get('/exports/document-lookup', [ExportDocumentLookupController::class, 'index'])
                ->middleware(['throttle:120,1,exports.document-lookup', 'no-store'])
                ->name('exports.document-lookup');
            Route::get('/exports/definitions/{exportKey}', [ExportDefinitionController::class, 'show'])->middleware('no-store')->name('exports.definitions.show');
            Route::middleware('no-store')->group(function () {
                Route::get('/export-presets', [ExportPresetController::class, 'index'])->name('export-presets.index');
                Route::post('/export-presets', [ExportPresetController::class, 'store'])->name('export-presets.store');
                Route::put('/export-presets/{preset}', [ExportPresetController::class, 'update'])->name('export-presets.update');
                Route::delete('/export-presets/{preset}', [ExportPresetController::class, 'destroy'])->name('export-presets.destroy');
                Route::post('/export-presets/{preset}/default', [ExportPresetController::class, 'makeDefault'])->name('export-presets.default');
                Route::post('/export-presets/{preset}/duplicate', [ExportPresetController::class, 'duplicate'])->name('export-presets.duplicate');
            });
            Route::get('/exports/{exportJob}/status', [ExportDownloadController::class, 'status'])->name('exports.status');
            Route::post('/exports/{exportJob}/cancel', [ExportDownloadController::class, 'cancel'])->name('exports.cancel');
            Route::post('/exports/{exportJob}/rerun', [ExportDownloadController::class, 'rerun'])->name('exports.rerun');
            Route::get('/exports/{exportJob}/download', [ExportDownloadController::class, 'download'])->name('exports.download');
        });

        // Notifications
        Route::middleware('role:admin,purchasing,supplier,qc,accounting,finance,ga,employee')->group(function () {
            Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
            Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('notifications.unread-count');
            Route::get('/notifications/summary', [NotificationController::class, 'summary'])->name('notifications.summary');
            Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllRead'])->name('notifications.mark-all-read');
            Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
        });

        // Conversations (Shared)
        Route::middleware(['role:purchasing', 'throttle:20,1', RequireIdempotencyKey::class])
            ->prefix('negotiations')->name('negotiations.')->group(function () {
                Route::post('/{negotiation}/decisions', [NegotiationDecisionController::class, 'store'])->name('decisions.store');
                Route::post('/{negotiation}/revision-requests', [NegotiationDecisionController::class, 'requestRevision'])->name('revision-requests.store');
                Route::post('/{negotiation}/counter-offers', [NegotiationOfferController::class, 'counter'])->name('counter-offers.store');
                Route::post('/{negotiation}/approvals', [NegotiationApprovalController::class, 'store'])->name('approvals.store');
            });
        Route::post('/negotiations/{negotiation}/counter-responses', [NegotiationOfferController::class, 'respond'])
            ->middleware(['role:supplier', 'supplier.scope:import', 'throttle:20,1', RequireIdempotencyKey::class])->name('negotiations.counter-responses.store');
        Route::post('/negotiations/{negotiation}/evidence', [NegotiationEvidenceController::class, 'store'])
            ->middleware(['role:admin,purchasing,supplier', 'no-store'])->name('negotiations.evidence.store');
        Route::middleware('role:purchasing,supplier')->group(function () {
            Route::get('/conversations/drawer', [ConversationMessageController::class, 'drawerIndex'])->name('conversations.drawer.index');
            Route::get('/conversations/{id}/drawer', [ConversationMessageController::class, 'drawerShow'])->name('conversations.drawer.show');
            Route::post('/conversations/{id}/messages', [ConversationMessageController::class, 'store'])
                ->middleware('throttle:60,1')
                ->name('conversations.messages.store');
            Route::post('/conversations/{id}/quick-action', [ConversationMessageController::class, 'quickAction'])
                ->middleware('throttle:60,1')
                ->name('conversations.quick-action');
            Route::post('/conversations/{id}/read', [ConversationMessageController::class, 'markRead'])->name('conversations.read');
            Route::post('/conversations/{id}/mute', [ConversationMessageController::class, 'mute'])
                ->middleware('throttle:60,1')
                ->name('conversations.mute');
            Route::delete('/conversations/{id}/mute', [ConversationMessageController::class, 'unmute'])
                ->middleware('throttle:60,1')
                ->name('conversations.unmute');
            Route::post('/conversations/{id}/unmute', [ConversationMessageController::class, 'unmute'])
                ->middleware('throttle:60,1')
                ->name('conversations.unmute.post');
            Route::get('/conversations/{id}/messages/latest', [ConversationMessageController::class, 'latest'])
                ->middleware('throttle:conversations.poll')
                ->name('conversations.messages.latest');
            Route::get('/conversations/{id}/messages/older', [ConversationMessageController::class, 'older'])->name('conversations.messages.older');
            Route::get('/conversations/{id}/messages/search', [ConversationMessageController::class, 'search'])->middleware('no-store')->name('conversations.messages.search');
            Route::get('/conversations/{id}/attachments', [ConversationMessageController::class, 'attachmentIndex'])->middleware('no-store')->name('conversations.attachments.index');
            Route::middleware(['role:purchasing,supplier', 'no-store', 'throttle:120,1'])->prefix('negotiations')->name('negotiations.')->group(function () {
                Route::get('/{negotiation}/state', [NegotiationController::class, 'state'])->name('state');
                Route::get('/{negotiation}/versions', [NegotiationController::class, 'versions'])->name('versions.index');
                Route::get('/{negotiation}/versions/compare', [NegotiationController::class, 'compare'])->name('versions.compare');
            });
            Route::post('/conversations/{id}/participants', [ConversationParticipantController::class, 'store'])->middleware(['role:purchasing', 'no-store', 'throttle:20,1'])->name('conversations.participants.store');
            Route::delete('/conversations/{id}/participants/{participant}', [ConversationParticipantController::class, 'destroy'])->middleware(['role:purchasing', 'no-store', 'throttle:20,1'])->name('conversations.participants.destroy');
            Route::get('/conversations/unread-count', [ConversationMessageController::class, 'unreadCount'])->name('conversations.unread-count');
        });
    });

    /*
    |--------------------------------------------------------------------------
    | Admin Routes
    |--------------------------------------------------------------------------
    */
    Route::middleware(['auth', 'role:admin'])->prefix('admin')->name('admin.')->group(function () {
        Route::get('/negotiations', [App\Http\Controllers\Admin\NegotiationEvidenceController::class, 'index'])->name('negotiations.index');
        Route::get('/negotiations/grid-data', [App\Http\Controllers\Admin\NegotiationEvidenceController::class, 'gridData'])->middleware('no-store')->name('negotiations.grid-data');
        Route::get('/negotiation-settings', [NegotiationSettingController::class, 'edit'])->middleware('password.confirm')->name('negotiation-settings.edit');
        Route::put('/negotiation-settings', [NegotiationSettingController::class, 'update'])->middleware(['password.confirm', 'throttle:30,1'])->name('negotiation-settings.update');
        Route::get('/dashboard', [AdminController::class, 'dashboard'])->name('dashboard');
        Route::get('/supplier-scorecards', [ImportSupplierScorecardController::class, 'index'])->name('supplier-scorecards.index');
        Route::match(['get', 'post'], '/supplier-scorecards/export', [ImportSupplierScorecardController::class, 'export'])
            ->middleware('throttle:20,1')
            ->name('supplier-scorecards.export');
        Route::get('/supplier-scorecards/{vendor}', [ImportSupplierScorecardController::class, 'show'])->name('supplier-scorecards.show');
        Route::get('/analytics/scorecards/overview', [ImportScorecardAnalyticsController::class, 'overview'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.scorecards.overview');
        Route::get('/analytics/scorecards/head-to-head', [ImportScorecardAnalyticsController::class, 'headToHead'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.scorecards.head-to-head');
        Route::get('/analytics/scorecards/{vendor}', [ImportScorecardAnalyticsController::class, 'supplier'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.scorecards.supplier');
        Route::post('/import-suppliers/{vendor}/legal-documents', [ImportSupplierLegalDocumentController::class, 'storeByInternal'])
            ->middleware('throttle:20,1')
            ->name('import-suppliers.legal-documents.store');
        Route::post('/import-suppliers/legal-documents/{legalDocument}/review', [ImportSupplierLegalDocumentController::class, 'review'])
            ->middleware('throttle:30,1')
            ->name('import-suppliers.legal-documents.review');
        Route::get('/material-hs-code', [MaterialHsCodeController::class, 'index'])->name('material-hs-code.index');
        Route::get('/master-data-quality', [MaterialHsCodeController::class, 'quality'])->name('master-data-quality.index');
        Route::get('/material-masters/grid-data', [MaterialMasterController::class, 'gridData'])
            ->middleware('no-store')
            ->name('material-masters.grid-data');
        Route::patch('/material-masters/inline', [MaterialMasterController::class, 'inlineUpdate'])
            ->middleware(['throttle:30,1', 'no-store'])
            ->name('material-masters.inline-update');
        Route::post('/material-masters', [MaterialMasterController::class, 'store'])->name('material-masters.store');
        Route::put('/material-masters/{materialMaster}', [MaterialMasterController::class, 'update'])->name('material-masters.update');
        Route::patch('/material-masters/{materialMaster}/status', [MaterialMasterController::class, 'status'])->name('material-masters.status');
        Route::get('/hs-code-rules/grid-data', [HsCodeRuleController::class, 'gridData'])
            ->middleware('no-store')
            ->name('hs-code-rules.grid-data');
        Route::patch('/hs-code-rules/inline', [HsCodeRuleController::class, 'inlineUpdate'])
            ->middleware(['throttle:30,1', 'no-store'])
            ->name('hs-code-rules.inline-update');
        Route::post('/hs-code-rules', [HsCodeRuleController::class, 'store'])->name('hs-code-rules.store');
        Route::put('/hs-code-rules/{hsCodeRule}', [HsCodeRuleController::class, 'update'])->name('hs-code-rules.update');
        Route::patch('/hs-code-rules/{hsCodeRule}/status', [HsCodeRuleController::class, 'status'])->name('hs-code-rules.status');
        // Q3: guarded hard delete (refused while referenced).
        Route::delete('/material-masters/{materialMaster}', [MaterialMasterController::class, 'destroy'])->name('material-masters.destroy');
        Route::delete('/hs-code-rules/{hsCodeRule}', [HsCodeRuleController::class, 'destroy'])->name('hs-code-rules.destroy');
        // Reference Prices (Admin)
        Route::get('/reference-prices', [MaterialReferencePriceController::class, 'index'])->name('reference-prices.index');
        Route::get('/reference-prices/grid-data', [MaterialReferencePriceController::class, 'gridData'])
            ->middleware('no-store')
            ->name('reference-prices.grid-data');
        Route::post('/reference-prices/rules/import-preview', [MaterialReferencePriceController::class, 'importPreview'])->name('reference-prices.rules.import-preview');
        Route::post('/reference-prices/rules/import-confirm', [MaterialReferencePriceController::class, 'importConfirm'])->name('reference-prices.rules.import-confirm');
        Route::post('/reference-prices/rules/category', [MaterialReferencePriceController::class, 'saveCategory'])->name('reference-prices.rules.category.save');
        Route::patch('/reference-prices/rules/category/{rule}/toggle', [MaterialReferencePriceController::class, 'toggleCategoryStatus'])->name('reference-prices.rules.category.toggle');
        Route::delete('/reference-prices/rules/category/{rule}', [MaterialReferencePriceController::class, 'destroyCategory'])->middleware('throttle:30,1')->name('reference-prices.rules.category.destroy');
        Route::get('/reference-prices/benchmark/template', [MaterialReferencePriceController::class, 'downloadBenchmarkTemplate'])->middleware('throttle:30,1')->name('reference-prices.benchmark.template');
        Route::post('/reference-prices/benchmark/import-preview', [MaterialReferencePriceController::class, 'benchmarkImportPreview'])->middleware('throttle:20,1')->name('reference-prices.benchmark.import-preview');
        Route::post('/reference-prices/benchmark/import-confirm', [MaterialReferencePriceController::class, 'benchmarkImportConfirm'])->middleware('throttle:20,1')->name('reference-prices.benchmark.import-confirm');
        Route::post('/reference-prices/benchmark/import-cancel', [MaterialReferencePriceController::class, 'benchmarkImportCancel'])->middleware('throttle:30,1')->name('reference-prices.benchmark.import-cancel');
        Route::delete('/reference-prices/benchmark/lines/{benchmarkLine}', [MaterialReferencePriceController::class, 'destroyBenchmarkLine'])->middleware('throttle:30,1')->name('reference-prices.benchmark.lines.destroy');
        Route::post('/reference-prices', [MaterialReferencePriceController::class, 'store'])->name('reference-prices.store');
        Route::post('/reference-prices/{referencePrice}/supersede', [MaterialReferencePriceController::class, 'supersede'])->name('reference-prices.supersede');
        Route::post('/reference-prices/{referencePrice}/void', [MaterialReferencePriceController::class, 'void'])->name('reference-prices.void');
        Route::patch('/reference-prices/{referencePrice}/notes', [MaterialReferencePriceController::class, 'notes'])->name('reference-prices.notes');
        Route::get('/requisitions/{requisition}', [PurchaseRequisitionController::class, 'show'])->name('requisitions.show');
        Route::post('/kurs/update', [AdminController::class, 'updateKurs'])->name('kurs.update');
        Route::get('/auth-audit-logs', [AuthAuditLogController::class, 'index'])->name('auth-audit-logs.index');
        Route::get('/auth-audit-logs/grid-data', [AuthAuditLogController::class, 'gridData'])
            ->middleware('no-store')
            ->name('auth-audit-logs.grid-data');

        // Manajemen User & Kurs
        Route::get('/users/grid-data', [UserController::class, 'gridData'])
            ->middleware('no-store')
            ->name('users.grid-data');
        Route::delete('/users/{user}/two-factor', [UserTwoFactorController::class, 'destroy'])
            ->middleware(['auth.session', 'password.confirm:password.confirm,900', 'throttle:auth.security-action'])->name('users.two-factor.destroy');
        Route::resource('users', UserController::class)
            ->middlewareFor(['create', 'edit', 'store', 'update'], ['auth.session', 'password.confirm:password.confirm,900'])
            ->middlewareFor(['destroy'], ['auth.session', 'password.confirm:password.confirm,900', 'throttle:auth.security-action']);
        Route::get('exchange-rates/grid-data', [ExchangeRateController::class, 'gridData'])->middleware('no-store')->name('exchange-rates.grid-data');
        Route::post('exchange-rates/annual', [ExchangeRateController::class, 'storeAnnual'])->name('exchange-rates.annual.store');
        Route::resource('exchange-rates', ExchangeRateController::class)->only(['index', 'store']);

        // Office holidays (shared with Finance)
        Route::prefix('business-holidays')->name('business-holidays.')->controller(BusinessHolidayController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/grid-data', 'gridData')->middleware('no-store')->name('grid-data');
            Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
            Route::put('/{businessHoliday}', 'update')->middleware('throttle:30,1')->name('update');
            Route::delete('/{businessHoliday}', 'destroy')->middleware('throttle:30,1')->name('destroy');
        });

        // Master Department (shared with Purchasing and Finance)
        Route::prefix('departments')->name('departments.')->controller(DepartmentController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/grid-data', 'gridData')->middleware('no-store')->name('grid-data');
            Route::patch('/inline', 'inlineUpdate')->middleware(['throttle:30,1', 'no-store'])->name('inline-update');
            Route::get('/{department}', 'show')->name('show');
            Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
            Route::put('/{department}', 'update')->middleware('throttle:30,1')->name('update');
            Route::patch('/{department}/status', 'status')->middleware('throttle:30,1')->name('status');
            Route::delete('/{department}', 'destroy')->middleware('throttle:30,1')->name('destroy');
            Route::get('/{department}/members/grid-data', 'membersGridData')->middleware('no-store')->name('members.grid-data');
            Route::post('/{department}/members', 'addMember')->middleware('throttle:30,1')->name('members.store');
        });

        // Pengumuman
        Route::get('/announcements/grid-data', [AnnouncementController::class, 'gridData'])
            ->middleware('no-store')
            ->name('announcements.grid-data');
        Route::resource('announcements', AnnouncementController::class);
        Route::post('/announcements/{announcement}/toggle-publish', [AnnouncementController::class, 'togglePublish'])->name('announcements.toggle-publish');

        // PO/GR import queue and recent worker measurements (read-only).
        Route::get('/import-health', [LocalImportHealthController::class, 'index'])->middleware('no-store')->name('import-health.index');

        // Supplier Portal maintenance (Global / Module). The detail page also opens soft-deleted records.
        Route::get('/maintenance', [MaintenanceController::class, 'index'])->name('maintenance.index');
        Route::get('/maintenance/grid-data', [MaintenanceController::class, 'gridData'])
            ->middleware('no-store')
            ->name('maintenance.grid-data');
        Route::get('/maintenance/create', [MaintenanceController::class, 'create'])->name('maintenance.create');
        Route::post('/maintenance', [MaintenanceController::class, 'store'])->name('maintenance.store');
        Route::get('/maintenance/{maintenance}', [MaintenanceController::class, 'show'])->withTrashed()->name('maintenance.show');
        Route::get('/maintenance/{maintenance}/edit', [MaintenanceController::class, 'edit'])->name('maintenance.edit');
        Route::put('/maintenance/{maintenance}', [MaintenanceController::class, 'update'])->name('maintenance.update');
        Route::delete('/maintenance/{maintenance}', [MaintenanceController::class, 'destroy'])->name('maintenance.destroy');
        Route::post('/maintenance/{maintenance}/activate', [MaintenanceController::class, 'activate'])->name('maintenance.activate');
        Route::post('/maintenance/{maintenance}/deactivate', [MaintenanceController::class, 'deactivate'])->name('maintenance.deactivate');
        Route::post('/maintenance/{maintenance}/modules/{module}/deactivate', [MaintenanceController::class, 'deactivateModule'])->name('maintenance.modules.deactivate');

        // Manajemen Akses Menu (Infor LN-Style Role & Per-User Access Management)
        Route::prefix('menu-access')->name('menu-access.')->controller(MenuAccessController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/roles', 'roles')->middleware(['throttle:60,1', 'no-store'])->name('roles.index');
            Route::get('/roles/{profileKey}', 'showRole')
                ->where('profileKey', '[a-z:_-]+')
                ->middleware(['throttle:60,1', 'no-store'])
                ->name('roles.show');
            Route::put('/roles/{profileKey}', 'updateRole')
                ->where('profileKey', '[a-z:_-]+')
                ->middleware(['throttle:30,1', 'no-store'])
                ->name('roles.update');
            Route::get('/users', 'users')->middleware(['throttle:60,1', 'no-store'])->name('users.index');
            Route::get('/users/{user}', 'showUser')->middleware(['throttle:60,1', 'no-store'])->name('users.show');
            Route::put('/users/{user}', 'updateUser')
                ->middleware(['throttle:30,1', 'no-store'])
                ->name('users.update');
            Route::delete('/users/{user}/overrides', 'resetUser')
                ->middleware(['throttle:30,1', 'no-store'])
                ->name('users.reset');
            Route::get('/audit-logs', 'auditLogs')->middleware(['throttle:60,1', 'no-store'])->name('audit-logs.index');
        });
    });

    /*
    |--------------------------------------------------------------------------
    | Purchasing Routes
    |--------------------------------------------------------------------------
    */
    /*
    | Purchasing → Master Data (decision 28 / Q3): the Material and HS Code
    | masters only, served by the Admin controllers under policy checks. No other
    | Admin area is exposed to Purchasing.
    */
    Route::middleware(['auth', 'role:purchasing', 'purchasing.navigation'])->prefix('purchasing/master-data')->name('purchasing.master-data.')->group(function () {
        Route::get('/material-hs-code', [MaterialHsCodeController::class, 'index'])->name('material-hs-code.index');
        Route::get('/master-data-quality', [MaterialHsCodeController::class, 'quality'])->name('master-data-quality.index');
        Route::get('/material-masters/grid-data', [MaterialMasterController::class, 'gridData'])
            ->middleware('no-store')
            ->name('material-masters.grid-data');
        Route::patch('/material-masters/inline', [MaterialMasterController::class, 'inlineUpdate'])
            ->middleware(['throttle:30,1', 'no-store'])
            ->name('material-masters.inline-update');
        Route::post('/material-masters', [MaterialMasterController::class, 'store'])->name('material-masters.store');
        Route::put('/material-masters/{materialMaster}', [MaterialMasterController::class, 'update'])->name('material-masters.update');
        Route::patch('/material-masters/{materialMaster}/status', [MaterialMasterController::class, 'status'])->name('material-masters.status');
        Route::delete('/material-masters/{materialMaster}', [MaterialMasterController::class, 'destroy'])->name('material-masters.destroy');
        Route::get('/hs-code-rules/grid-data', [HsCodeRuleController::class, 'gridData'])
            ->middleware('no-store')
            ->name('hs-code-rules.grid-data');
        Route::patch('/hs-code-rules/inline', [HsCodeRuleController::class, 'inlineUpdate'])
            ->middleware(['throttle:30,1', 'no-store'])
            ->name('hs-code-rules.inline-update');
        Route::post('/hs-code-rules', [HsCodeRuleController::class, 'store'])->name('hs-code-rules.store');
        Route::put('/hs-code-rules/{hsCodeRule}', [HsCodeRuleController::class, 'update'])->name('hs-code-rules.update');
        Route::patch('/hs-code-rules/{hsCodeRule}/status', [HsCodeRuleController::class, 'status'])->name('hs-code-rules.status');
        Route::delete('/hs-code-rules/{hsCodeRule}', [HsCodeRuleController::class, 'destroy'])->name('hs-code-rules.destroy');
        // Reference Prices: Rules, Historical, Legacy
        Route::get('/reference-prices', [MaterialReferencePriceController::class, 'index'])->name('reference-prices.index');
        Route::get('/reference-prices/grid-data', [MaterialReferencePriceController::class, 'gridData'])
            ->middleware('no-store')
            ->name('reference-prices.grid-data');
        Route::post('/reference-prices/rules/import-preview', [MaterialReferencePriceController::class, 'importPreview'])->name('reference-prices.rules.import-preview');
        Route::post('/reference-prices/rules/import-confirm', [MaterialReferencePriceController::class, 'importConfirm'])->name('reference-prices.rules.import-confirm');
        Route::post('/reference-prices/rules/category', [MaterialReferencePriceController::class, 'saveCategory'])->name('reference-prices.rules.category.save');
        Route::patch('/reference-prices/rules/category/{rule}/toggle', [MaterialReferencePriceController::class, 'toggleCategoryStatus'])->name('reference-prices.rules.category.toggle');
        Route::delete('/reference-prices/rules/category/{rule}', [MaterialReferencePriceController::class, 'destroyCategory'])->middleware('throttle:30,1')->name('reference-prices.rules.category.destroy');
        Route::get('/reference-prices/benchmark/template', [MaterialReferencePriceController::class, 'downloadBenchmarkTemplate'])->middleware('throttle:30,1')->name('reference-prices.benchmark.template');
        Route::post('/reference-prices/benchmark/import-preview', [MaterialReferencePriceController::class, 'benchmarkImportPreview'])->middleware('throttle:20,1')->name('reference-prices.benchmark.import-preview');
        Route::post('/reference-prices/benchmark/import-confirm', [MaterialReferencePriceController::class, 'benchmarkImportConfirm'])->middleware('throttle:20,1')->name('reference-prices.benchmark.import-confirm');
        Route::post('/reference-prices/benchmark/import-cancel', [MaterialReferencePriceController::class, 'benchmarkImportCancel'])->middleware('throttle:30,1')->name('reference-prices.benchmark.import-cancel');
        Route::delete('/reference-prices/benchmark/lines/{benchmarkLine}', [MaterialReferencePriceController::class, 'destroyBenchmarkLine'])->middleware('throttle:30,1')->name('reference-prices.benchmark.lines.destroy');
        Route::post('/reference-prices', [MaterialReferencePriceController::class, 'store'])->name('reference-prices.store');
        Route::post('/reference-prices/{referencePrice}/supersede', [MaterialReferencePriceController::class, 'supersede'])->name('reference-prices.supersede');
        Route::post('/reference-prices/{referencePrice}/void', [MaterialReferencePriceController::class, 'void'])->name('reference-prices.void');
        Route::patch('/reference-prices/{referencePrice}/notes', [MaterialReferencePriceController::class, 'notes'])->name('reference-prices.notes');
        Route::get('exchange-rates/grid-data', [ExchangeRateController::class, 'gridData'])->middleware('no-store')->name('exchange-rates.grid-data');
        Route::post('exchange-rates/annual', [ExchangeRateController::class, 'storeAnnual'])->name('exchange-rates.annual.store');
        Route::resource('exchange-rates', ExchangeRateController::class)->only(['index', 'store']);

        // Master Department (shared with Admin and Finance)
        Route::prefix('departments')->name('departments.')->controller(DepartmentController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/grid-data', 'gridData')->middleware('no-store')->name('grid-data');
            Route::patch('/inline', 'inlineUpdate')->middleware(['throttle:30,1', 'no-store'])->name('inline-update');
            Route::get('/{department}', 'show')->name('show');
            Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
            Route::put('/{department}', 'update')->middleware('throttle:30,1')->name('update');
            Route::patch('/{department}/status', 'status')->middleware('throttle:30,1')->name('status');
            Route::delete('/{department}', 'destroy')->middleware('throttle:30,1')->name('destroy');
            Route::get('/{department}/members/grid-data', 'membersGridData')->middleware('no-store')->name('members.grid-data');
            Route::post('/{department}/members', 'addMember')->middleware('throttle:30,1')->name('members.store');
        });
    });

    Route::middleware(['auth', 'role:purchasing', 'purchasing.navigation'])->prefix('purchasing')->name('purchasing.')->group(function () {
        Route::get('/dashboard', [PurchasingController::class, 'dashboard'])->name('dashboard');
        Route::get('/analytics/dashboard-ops', [PurchasingAnalyticsController::class, 'dashboardOps'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.dashboard-ops');
        Route::get('/outstanding-materials', [PurchasingOutstandingMaterialController::class, 'index'])->name('outstanding-materials.index');
        Route::get('/outstanding-materials/grid-data', [PurchasingOutstandingMaterialController::class, 'gridData'])
            ->middleware('no-store')
            ->name('outstanding-materials.grid-data');
        Route::post('/kurs/update', [PurchasingController::class, 'updateKurs'])->name('kurs.update');
        // Manajemen Periode
        Route::get('/periods/grid-data', [PeriodController::class, 'gridData'])
            ->middleware('no-store')
            ->name('periods.grid-data');
        Route::patch('/periods/inline', [PeriodController::class, 'inlineUpdate'])
            ->middleware(['throttle:30,1', 'no-store'])
            ->name('periods.inline-update');
        Route::resource('periods', PeriodController::class)->only(['index', 'store', 'update']);

        Route::get('/material-masters/search', MaterialMasterSearchController::class)
            ->middleware('throttle:120,1,purchasing.material-masters.search')
            ->name('material-masters.search');
        Route::post('/material-calculations/preview', [MaterialCalculationController::class, 'preview'])
            ->middleware('throttle:120,1,purchasing.material-calculations.preview')
            ->name('material-calculations.preview');
        Route::post('/material-calculations/totals', [MaterialCalculationController::class, 'totals'])
            ->middleware('throttle:120,1,purchasing.material-calculations.totals')
            ->name('material-calculations.totals');

        Route::get('/requisitions/import-template', [App\Http\Controllers\Purchasing\PurchaseRequisitionController::class, 'importTemplate'])->name('requisitions.import-template');
        Route::post('/requisitions/export-form', [App\Http\Controllers\Purchasing\PurchaseRequisitionController::class, 'exportForm'])
            ->middleware('throttle:15,1,purchasing.requisitions.export-form')
            ->name('requisitions.export-form');
        Route::post('/requisitions/import-preview', [App\Http\Controllers\Purchasing\PurchaseRequisitionController::class, 'importPreview'])
            ->middleware('throttle:15,1,purchasing.requisitions.import-preview')
            ->name('requisitions.import-preview');
        Route::put('/requisitions/{id}/submit', [App\Http\Controllers\Purchasing\PurchaseRequisitionController::class, 'submitDraft'])->name('requisitions.submit');
        Route::post('/requisitions/{id}/cancel', [App\Http\Controllers\Purchasing\PurchaseRequisitionController::class, 'cancel'])
            ->middleware('throttle:30,1,purchasing.requisitions.cancel')
            ->name('requisitions.cancel');
        Route::post('/requisitions/{requisition}/suppliers', [PurchaseRequisitionSupplierController::class, 'store'])
            ->middleware('throttle:30,1,purchasing.requisitions.suppliers')
            ->name('requisitions.suppliers.store');
        Route::delete('/requisitions/{requisition}/suppliers/{supplier}', [PurchaseRequisitionSupplierController::class, 'destroy'])
            ->middleware('throttle:30,1,purchasing.requisitions.suppliers')
            ->name('requisitions.suppliers.destroy');
        Route::post('/requisitions/{requisition}/deadline', [PurchaseRequisitionDeadlineController::class, 'store'])
            ->middleware('throttle:30,1,purchasing.requisitions.deadline')
            ->name('requisitions.deadline.extend');
        Route::post('/requisitions/{requisition}/open-offers', [PurchaseRequisitionOfferOpeningController::class, 'store'])
            ->middleware('throttle:30,1,purchasing.requisitions.open-offers')
            ->name('requisitions.open-offers');
        Route::get('/requisitions/grid-data', [App\Http\Controllers\Purchasing\PurchaseRequisitionController::class, 'gridData'])
            ->middleware('no-store')
            ->name('requisitions.grid-data');
        Route::get('/requisitions/{requisition}/items-preview', [App\Http\Controllers\Purchasing\PurchaseRequisitionController::class, 'itemsPreview'])
            ->middleware('no-store')
            ->name('requisitions.items-preview');
        Route::get('/requisitions/{requisition}/lines/{prItem}', [App\Http\Controllers\Purchasing\PurchaseRequisitionController::class, 'showLine'])
            ->name('requisitions.lines.show');
        Route::resource('requisitions', App\Http\Controllers\Purchasing\PurchaseRequisitionController::class);
        Route::resource('pr-items', PrItemController::class)->only(['store', 'update', 'destroy']);
        Route::get('/purchase-orders/create/{quotation_id}', [PurchaseOrderController::class, 'create'])->name('purchase-orders.create');
        Route::post('/purchase-orders', [PurchaseOrderController::class, 'store'])->name('purchase-orders.store');
        Route::get('/purchase-orders', [PurchaseOrderController::class, 'index'])->name('purchase-orders.index');
        Route::get('/purchase-orders/grid-data', [PurchaseOrderController::class, 'gridData'])
            ->middleware('no-store')
            ->name('purchase-orders.grid-data');
        Route::get('/purchase-orders/consolidate-awards', [AwardConsolidationController::class, 'create'])->name('purchase-orders.consolidate-awards');
        Route::get('/purchase-orders/consolidate-awards/grid-data', [AwardConsolidationController::class, 'gridData'])->middleware('no-store')->name('purchase-orders.consolidate-awards.grid-data');
        Route::post('/purchase-orders/consolidate-awards', [AwardConsolidationController::class, 'store'])->name('purchase-orders.consolidate-awards.store');
        Route::get('/purchase-orders/{id}/satellite', [PurchaseOrderController::class, 'satellite'])->name('purchase-orders.satellite');
        Route::get('/purchase-orders/{id}', [PurchaseOrderController::class, 'show'])->name('purchase-orders.show');
        Route::post('/purchase-orders/{id}/short-close', [PurchaseOrderController::class, 'shortClose'])->middleware('throttle:30,1')->name('purchase-orders.short-close');
        Route::post('/purchase-orders/{id}/respond-promise-change', [PurchaseOrderController::class, 'respondPromiseChange'])->middleware('throttle:30,1')->name('purchase-orders.respond-promise-change');
        Route::post('/purchase-orders/{id}/sales-contract/signed', [PurchaseOrderController::class, 'uploadSignedSalesContract'])->middleware('throttle:30,1')->name('purchase-orders.sales-contract.sign');
        Route::post('/purchase-orders/{id}/sales-contract/revision', [PurchaseOrderController::class, 'requestSalesContractRevision'])->middleware('throttle:30,1')->name('purchase-orders.sales-contract.revision');
        Route::get('/purchase-orders/{po_id}/lines/{award_id}', [PurchaseOrderController::class, 'showLine'])->name('purchase-orders.lines.show');
        Route::get('/purchase-orders/{po_id}/items/{award_id}/progress/history', [PoItemProgressController::class, 'history'])->name('purchase-orders.item-progress.history');
        Route::post('/purchase-orders/{id}/confirm-arrival', [PurchaseOrderController::class, 'confirmArrival'])->name('purchase-orders.confirm-arrival');
        Route::put('/purchase-orders/{id}/documents/shipments/batch-update', [PoShipmentDocumentStatusController::class, 'batchUpdateMultiType'])
            ->middleware('throttle:30,1')
            ->name('purchase-orders.documents.shipments.batch-update');
        Route::put('/purchase-orders/{id}/documents/{doc_type}/shipments', PoShipmentDocumentStatusController::class)
            ->middleware('throttle:30,1')
            ->whereIn('doc_type', ShipmentDocument::DOC_TYPES)
            ->name('purchase-orders.documents.shipments.update');
        Route::get('/shipments/grid-data', [ShipmentController::class, 'gridData'])
            ->middleware('no-store')
            ->name('shipments.grid-data');
        Route::get('/shipments/{shipment}/lines/{shipmentItem}', [ShipmentController::class, 'showLine'])
            ->name('shipments.lines.show');
        Route::resource('shipments', ShipmentController::class)->only(['index', 'show']);
        Route::get('/arrival-schedule', [PurchasingArrivalScheduleController::class, 'index'])->name('arrival-schedule.index');
        Route::get('/arrival-schedule/po/grid-data', [PurchasingArrivalScheduleController::class, 'poGridData'])
            ->middleware('no-store')
            ->name('arrival-schedule.po.grid-data');
        Route::get('/arrival-schedule/shipment/grid-data', [PurchasingArrivalScheduleController::class, 'shipmentGridData'])
            ->middleware('no-store')
            ->name('arrival-schedule.shipment.grid-data');
        Route::post('/shipments/{id}/confirm-arrival', [ShipmentController::class, 'confirmArrival'])->name('shipments.confirm-arrival');
        Route::put('/shipments/{id}/documents/batch-status', [ShipmentController::class, 'updateDocumentStatusesBatch'])->name('shipments.documents.batch-status');
        Route::post('/shipments/{id}/documents/verify-all', [ShipmentController::class, 'verifyAllDocuments'])->name('shipments.documents.verify-all');
        Route::put('/shipments/{id}/documents/{document_id}/status', [ShipmentController::class, 'updateDocumentStatus'])->name('shipments.documents.status');
        Route::put('/po-documents/{id}', [PoDocumentController::class, 'update'])->name('po-documents.update');
        Route::get('/claims/action-needed/grid-data', [MaterialClaimController::class, 'gridDataAction'])
            ->middleware('no-store')
            ->name('claims.action-needed.grid-data');
        Route::get('/claims/history/grid-data', [MaterialClaimController::class, 'gridDataHistory'])
            ->middleware('no-store')
            ->name('claims.history.grid-data');
        Route::get('/claims/create/{inspection_id}', [MaterialClaimController::class, 'create'])->name('claims.create');
        Route::resource('claims', MaterialClaimController::class)->except(['create', 'edit', 'update', 'destroy']);
        Route::post('/claims/{id}/resolve', [MaterialClaimController::class, 'resolve'])->name('claims.resolve');
        // Conversations
        Route::get('/conversations', [ConversationController::class, 'index'])->name('conversations.index');
        Route::get('/conversations/grid-data', [ConversationController::class, 'gridData'])
            ->middleware('no-store')
            ->name('conversations.grid-data');
        Route::get('/conversations/{id}', [ConversationController::class, 'show'])->name('conversations.show');
        Route::post('/conversations/start-pr/{pr_id}/{supplier_id}', [ConversationController::class, 'startFromPr'])->name('conversations.start.pr');
        Route::post('/conversations/start-po/{po_id}', [ConversationController::class, 'startFromPo'])->name('conversations.start.po');
        // Penawaran (view-only dari sisi Purchasing)
        Route::get('/quotations', [QuotationListController::class, 'index'])->name('quotations.index');
        Route::get('/quotations/grid-data', [QuotationListController::class, 'gridData'])
            ->middleware('no-store')
            ->name('quotations.grid-data');
        Route::post('/quotations/{id}/accept', [QuotationListController::class, 'accept'])->name('quotations.accept');
        Route::post('/quotations/{id}/reject', [QuotationListController::class, 'reject'])->name('quotations.reject');
        Route::post('/quotations/{id}/request-revision', [QuotationListController::class, 'requestRevision'])->name('quotations.request-revision');
        Route::post('/quotations/{id}/generate-po', [QuotationListController::class, 'generatePo'])->name('quotations.generate-po');
        Route::get('/quotations/{id}', [QuotationListController::class, 'show'])->name('quotations.show');
        // Perbandingan Harga
        Route::get('/comparison/inter-supplier', [InterSupplierComparisonController::class, 'interSupplier'])->name('comparison.inter-supplier');
        Route::get('/comparison/inter-supplier/eligible-prs', [InterSupplierComparisonController::class, 'eligiblePrSearch'])->name('comparison.inter-supplier.eligible-prs');
        Route::get('/comparison/historical', [HistoricalPriceComparisonController::class, 'historical'])->name('comparison.historical');
        Route::get('/comparison/historical/grid-data', [HistoricalPriceComparisonController::class, 'historicalSupportingGridData'])
            ->middleware('no-store')
            ->name('comparison.historical.grid-data');
        Route::get('/comparison/historical/materials', [HistoricalPriceComparisonController::class, 'historicalMaterials'])->name('comparison.historical.materials');
        Route::get('/comparison/vs-best', [VsBestPriceComparisonController::class, 'vsBestPrice'])->name('comparison.vs-best');
        Route::get('/comparison/vs-best/grid-data', [VsBestPriceComparisonController::class, 'vsBestGridData'])
            ->middleware('no-store')
            ->name('comparison.vs-best.grid-data');
        Route::get('/analytics/comparison/inter-supplier-scatter', [PriceComparisonAnalyticsController::class, 'interSupplierScatter'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.comparison.inter-supplier-scatter');
        Route::get('/analytics/comparison/historical-frontier', [PriceComparisonAnalyticsController::class, 'historicalFrontier'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.comparison.historical-frontier');
        Route::post('/comparison/awards', [PriceComparisonAwardController::class, 'saveItemAwards'])->name('comparison.save-awards');
        Route::get('/comparison/{pr_id}', function ($pr_id) {
            $requisition = PurchaseRequisition::findOrFail($pr_id);

            return redirect()->route('purchasing.comparison.inter-supplier', ['pr_id' => $requisition]);
        })->name('comparison.show');
        // Laporan
        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
        // Export
        Route::match(['get', 'post'], '/export/requisitions', [ExportController::class, 'requisitions'])->name('export.requisitions');
        Route::match(['get', 'post'], '/export/requisitions/{purchaseRequisition}', [ExportController::class, 'requisitionDetail'])->name('export.requisitions.detail');
        Route::match(['get', 'post'], '/export/purchase-orders', [ExportController::class, 'purchaseOrders'])->name('export.purchase-orders');
        Route::match(['get', 'post'], '/export/purchase-orders/{purchaseOrder}', [ExportController::class, 'purchaseOrderDetail'])->name('export.purchase-orders.detail');
        Route::match(['get', 'post'], '/export/quotations', [ExportController::class, 'quotations'])->name('export.quotations');
        Route::match(['get', 'post'], '/export/quotations/{quotation}', [ExportController::class, 'quotationDetail'])->name('export.quotations.detail');
        Route::match(['get', 'post'], '/export/price-history', [ExportController::class, 'priceHistory'])->name('export.price-history');
        Route::match(['get', 'post'], '/export/shipments', [ExportController::class, 'shipments'])->name('export.shipments');
        Route::match(['get', 'post'], '/export/supplier-audits/{supplierAudit}', [ExportController::class, 'supplierAuditDetail'])->name('export.supplier-audits.detail');
        // Supplier Audit (Supplier Local)
        Route::get('/supplier-audits', [PurchasingSupplierAuditController::class, 'index'])->name('supplier-audits.index');
        Route::get('/supplier-audits/grid-data', [PurchasingSupplierAuditController::class, 'gridData'])
            ->middleware('no-store')
            ->name('supplier-audits.grid-data');
        Route::get('/supplier-audits/create', [PurchasingSupplierAuditController::class, 'create'])->name('supplier-audits.create');
        Route::post('/supplier-audits', [PurchasingSupplierAuditController::class, 'store'])->middleware('throttle:30,1')->name('supplier-audits.store');
        Route::get('/supplier-audits/{supplierAudit}', [PurchasingSupplierAuditController::class, 'show'])->name('supplier-audits.show');
        Route::get('/analytics/supplier-audits/{supplierAudit}', [SupplierAuditAnalyticsController::class, 'show'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.supplier-audits.show');
        Route::post('/supplier-audits/{supplierAudit}/deadline', [PurchasingSupplierAuditController::class, 'changeDeadline'])->middleware('throttle:30,1')->name('supplier-audits.deadline');
        Route::post('/supplier-audits/{supplierAudit}/revision', [PurchasingSupplierAuditController::class, 'requestRevision'])->middleware('throttle:30,1')->name('supplier-audits.request-revision');
        Route::post('/supplier-audits/{supplierAudit}/cancel', [PurchasingSupplierAuditController::class, 'cancel'])->middleware('throttle:30,1')->name('supplier-audits.cancel');
        Route::post('/supplier-audits/{supplierAudit}/result', [PurchasingSupplierAuditController::class, 'uploadResult'])->middleware('throttle:30,1')->name('supplier-audits.result');
        // Local Vendors & Read-Only Invoices
        Route::get('/local-vendors', [PurchasingLocalVendorController::class, 'index'])->name('local-vendors.index');
        Route::get('/local-vendors/grid-data', [PurchasingLocalVendorController::class, 'gridData'])
            ->middleware('no-store')
            ->name('local-vendors.grid-data');
        Route::get('/local-vendors/change-requests/grid-data', [PurchasingLocalVendorController::class, 'changeRequestsGridData'])
            ->middleware('no-store')
            ->name('local-vendors.change-requests.grid-data');
        Route::get('/local-vendors/{vendor}', [PurchasingLocalVendorController::class, 'show'])->name('local-vendors.show');
        Route::get('/local-vendors/{vendor}/bank-accounts/{vendorBankAccount}', [VendorLineDetailController::class, 'showVendorBankAccount'])
            ->name('local-vendors.bank-accounts.show');
        Route::post('/local-vendors/change-requests/{request}/approve', [PurchasingLocalVendorController::class, 'approveChange'])->name('local-vendors.change-requests.approve');
        Route::post('/local-vendors/change-requests/{request}/reject', [PurchasingLocalVendorController::class, 'rejectChange'])->name('local-vendors.change-requests.reject');
        Route::get('/local-invoices/{invoice}', [PurchasingLocalVendorController::class, 'showInvoice'])->name('local-invoices.show');
        // Import supplier performance scorecard dashboard & detail
        Route::get('/supplier-scorecards', [ImportSupplierScorecardController::class, 'index'])->name('supplier-scorecards.index');
        Route::match(['get', 'post'], '/supplier-scorecards/export', [ImportSupplierScorecardController::class, 'export'])
            ->middleware('throttle:20,1')
            ->name('supplier-scorecards.export');
        Route::get('/supplier-scorecards/{vendor}', [ImportSupplierScorecardController::class, 'show'])->name('supplier-scorecards.show');
        Route::get('/analytics/scorecards/overview', [ImportScorecardAnalyticsController::class, 'overview'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.scorecards.overview');
        Route::get('/analytics/scorecards/head-to-head', [ImportScorecardAnalyticsController::class, 'headToHead'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.scorecards.head-to-head');
        Route::get('/analytics/scorecards/{vendor}', [ImportScorecardAnalyticsController::class, 'supplier'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.scorecards.supplier');
        // Import supplier directory & contact person review
        Route::get('/import-suppliers', [ImportSupplierController::class, 'index'])->name('import-suppliers.index');
        Route::get('/import-suppliers/grid-data', [ImportSupplierController::class, 'gridData'])
            ->middleware('no-store')
            ->name('import-suppliers.grid-data');
        Route::get('/import-suppliers/create', [ImportSupplierController::class, 'create'])->name('import-suppliers.create');
        Route::post('/import-suppliers', [ImportSupplierController::class, 'store'])->middleware('throttle:20,1')->name('import-suppliers.store');
        Route::post('/import-suppliers/contact-requests/{changeRequest}/approve', [ImportSupplierController::class, 'approve'])->middleware('throttle:30,1')->name('import-suppliers.contact-requests.approve');
        Route::post('/import-suppliers/contact-requests/{changeRequest}/reject', [ImportSupplierController::class, 'reject'])->middleware('throttle:30,1')->name('import-suppliers.contact-requests.reject');
        Route::get('/import-suppliers/{vendor}', [ImportSupplierController::class, 'show'])->name('import-suppliers.show');
        Route::get('/import-suppliers/{vendor}/history/{changeRequest}', [VendorLineDetailController::class, 'showContactHistory'])
            ->name('import-suppliers.history.show');
        Route::patch('/import-suppliers/{vendor}/contact', [ImportSupplierController::class, 'updateContact'])->middleware('throttle:30,1')->name('import-suppliers.contact.update');
        Route::post('/import-suppliers/{vendor}/legal-documents', [ImportSupplierLegalDocumentController::class, 'storeByInternal'])
            ->middleware('throttle:20,1')
            ->name('import-suppliers.legal-documents.store');
        Route::post('/import-suppliers/legal-documents/{legalDocument}/review', [ImportSupplierLegalDocumentController::class, 'review'])
            ->middleware('throttle:30,1')
            ->name('import-suppliers.legal-documents.review');

        Route::prefix('local-procurement')->name('local-procurement.')->controller(LocalProcurementController::class)->group(function () {
            Route::get('/imports', [LocalProcurementImportController::class, 'index'])->name('imports.index');
            Route::get('/imports/{procurementImport}', [LocalProcurementImportController::class, 'status'])->name('imports.status');
            Route::get('/imports/{procurementImport}/records', [LocalProcurementImportController::class, 'records'])->name('imports.records');
            Route::get('/imports/{procurementImport}/errors', [LocalProcurementImportController::class, 'errors'])->name('imports.errors');
            Route::get('/imports/{procurementImport}/errors/download', [LocalProcurementImportController::class, 'downloadErrors'])->middleware('throttle:10,1')->name('imports.errors.download');
            Route::post('/imports/{procurementImport}/cancel', [LocalProcurementImportController::class, 'cancel'])->middleware('throttle:15,1')->name('imports.cancel');
            Route::post('/imports/{procurementImport}/revalidate', [LocalProcurementImportController::class, 'revalidate'])->middleware('throttle:15,1')->name('imports.revalidate');
            Route::get('/', 'index')->name('index');
            Route::get('/grid-data', 'gridData')
                ->middleware('no-store')
                ->name('grid-data');
            Route::get('/create', 'create')->name('create');
            Route::get('/pr-suggestions', 'prSuggestions')->middleware('throttle:120,1')->name('pr-suggestions');
            Route::get('/po-suggestions', 'poSuggestions')->middleware('throttle:120,1')->name('po-suggestions');
            Route::post('/', 'store')->name('store');
            Route::get('/import/po/template', 'poTemplate')->name('import.po.template');
            Route::post('/import/po/preview', 'poPreview')->middleware('throttle:15,1')->name('import.po.preview');
            Route::post('/import/po/confirm', 'poConfirm')->middleware('throttle:15,1')->name('import.po.confirm');
            Route::get('/import/gr/template', 'grTemplate')->name('import.gr.template');
            Route::post('/import/gr/preview', 'grPreview')->middleware('throttle:15,1')->name('import.gr.preview');
            Route::post('/import/gr/confirm', 'grConfirm')->middleware('throttle:15,1')->name('import.gr.confirm');
            Route::post('/upload-po', 'uploadPo')->name('upload-po');
            Route::post('/upload-gr', 'uploadGr')->middleware('throttle:15,1')->name('upload-gr');
            Route::get('/po-documents/{poDocumentBatch}', [LocalPoDocumentBatchController::class, 'status'])->name('po-documents.status');
            Route::post('/po-documents/{poDocumentBatch}/retry', [LocalPoDocumentBatchController::class, 'retry'])->middleware('throttle:15,1')->name('po-documents.retry');
            Route::get('/{purchaseOrder}/goods-receipts/grid-data', [LocalGoodsReceiptTableController::class, 'gridData'])
                ->middleware('no-store')
                ->name('goods-receipts.grid-data');
            Route::patch('/{purchaseOrder}/goods-receipts/inline', [LocalGoodsReceiptTableController::class, 'inlineUpdate'])
                ->middleware(['throttle:30,1', 'no-store'])
                ->name('goods-receipts.inline-update');
            Route::get('/{purchaseOrder}/goods-receipts/{goodsReceipt}', [LocalGoodsReceiptTableController::class, 'show'])
                ->name('gr.show');
            Route::get('/{purchaseOrder}/satellite', 'satellite')->name('satellite');
            Route::get('/{purchaseOrder}', 'show')->name('show');
            Route::get('/{purchaseOrder}/edit', 'edit')->name('edit');
            Route::put('/{purchaseOrder}', 'update')->name('update');
            Route::post('/{purchaseOrder}/close', 'close')->name('close');
            Route::post('/{purchaseOrder}/cancel', 'cancel')->name('cancel');
            Route::post('/{purchaseOrder}/restore', 'restore')->middleware('throttle:30,1')->name('restore');
            Route::post('/{purchaseOrder}/goods-receipts', 'storeGoodsReceipt')->middleware('throttle:30,1')->name('goods-receipts.store');
            Route::put('/goods-receipts/{goodsReceipt}', 'updateGoodsReceipt')->name('goods-receipts.update');
            Route::post('/goods-receipts/{goodsReceipt}/cancel', 'cancelGoodsReceipt')->name('goods-receipts.cancel');
            Route::post('/goods-receipts/{goodsReceipt}/document', 'uploadGrDocument')->middleware('throttle:30,1')->name('goods-receipts.document');
            Route::post('/goods-receipts/{goodsReceipt}/restore', 'restoreGoodsReceipt')->middleware('throttle:30,1')->name('goods-receipts.restore');
        });

        // Read-Only DRP (Supplier, GA, Paid) & Vouchers
        Route::prefix('drp')->name('drp.')->controller(PurchasingDrpController::class)->group(function () {
            Route::get('/supplier', 'indexSupplier')->name('supplier');
            Route::get('/supplier/grid-data', 'supplierGridData')->middleware('no-store')->name('supplier.grid-data');
            Route::get('/ga', 'indexGa')->name('ga');
            Route::get('/ga/grid-data', 'gaGridData')->middleware('no-store')->name('ga.grid-data');
            Route::get('/paid', 'indexPaid')->name('paid.index');
            Route::get('/paid/grid-data', 'paidGridData')->middleware('no-store')->name('paid.grid-data');
            Route::get('/{batch}/lines/{paymentItem}', 'showLine')->name('items.show');
            Route::get('/{batch}', 'show')->name('show');
        });
        Route::get('/vouchers/{voucher}/print', [PurchasingDrpController::class, 'printVoucher'])->name('vouchers.print');

        // Standalone Payment Vouchers & Unified Employee Claims (shared with Finance & GA)
        Route::prefix('payment-vouchers')->name('payment-vouchers.')->controller(PurchasingPaymentVoucherController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/grid-data', 'gridData')->middleware('no-store')->name('grid-data');
            Route::match(['get', 'post'], '/export', 'export')->name('export');
            Route::get('/create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::post('/nominative-export', 'nominativeExport')->name('nominative-export');
            Route::get('/claims/{claim}', 'showClaim')->name('claims.show');
            Route::post('/claims/{claim}/resubmit', 'resubmitClaim')->name('claims.resubmit');
            Route::get('/claims/{claim}/voucher/print', 'printClaimVoucher')->name('claims.voucher.print');
            Route::get('/relations/search', 'relationSuggestions')->name('relations.search');
            Route::get('/drafts/{draft}/edit', 'editDraft')->name('drafts.edit');
            Route::delete('/drafts/{draft}', 'destroyDraft')->name('drafts.destroy');
            Route::get('/drafts/{draft}/documents/{draftDocument}', 'showDraftDocument')->name('drafts.documents.show');
            Route::get('/claims/{claim}/settlement', [AdvanceSettlementController::class, 'create'])->name('claims.settlement.create');
            Route::post('/claims/{claim}/settlement', [AdvanceSettlementController::class, 'store'])->name('claims.settlement.store');
            Route::delete('/claims/{claim}/settlement/draft', [AdvanceSettlementController::class, 'destroyDraft'])->name('claims.settlement.draft.destroy');
            Route::get('/{paymentVoucher}', 'show')->name('show');
            Route::get('/{paymentVoucher}/print', 'print')->name('print');
            Route::post('/{paymentVoucher}/void', 'void')->name('void');
            Route::get('/{paymentVoucher}/documents/{document}', 'showDocument')->name('documents.show');
        });
    });

    /*
    |--------------------------------------------------------------------------
    | Shared PDF Routes
    |--------------------------------------------------------------------------
    */
    Route::middleware(['auth'])->prefix('shared')->name('shared.')->group(function () {
        Route::get('/pdf/purchase-order/{id}', [PdfController::class, 'purchaseOrder'])
            ->middleware('role:purchasing,supplier,admin')
            ->name('pdf.purchase-order');

        Route::get('/pdf/qc-inspection/{id}', [PdfController::class, 'qcInspection'])
            ->middleware('role:purchasing,qc,admin')
            ->name('pdf.qc-inspection');
    });

    /*
    |--------------------------------------------------------------------------
    | Supplier Routes
    |--------------------------------------------------------------------------
    */
    Route::middleware(['auth', 'role:supplier', 'supplier.scope:import'])->prefix('supplier')->name('supplier.')->group(function () {
        Route::get('/dashboard', [SupplierController::class, 'dashboard'])->name('dashboard');
        Route::get('/outstanding-materials', [SupplierOutstandingMaterialController::class, 'index'])->name('outstanding-materials.index');
        Route::get('/outstanding-materials/grid-data', [SupplierOutstandingMaterialController::class, 'gridData'])
            ->middleware('no-store')
            ->name('outstanding-materials.grid-data');
        Route::match(['get', 'post'], '/export/quotations', [SupplierExportController::class, 'quotations'])->name('export.quotations');
        Route::match(['get', 'post'], '/export/quotations/{quotation}', [SupplierExportController::class, 'quotationDetail'])->name('export.quotations.detail');
        Route::match(['get', 'post'], '/export/purchase-orders', [SupplierExportController::class, 'purchaseOrders'])->name('export.purchase-orders');
        Route::match(['get', 'post'], '/export/purchase-orders/{purchaseOrder}', [SupplierExportController::class, 'purchaseOrderDetail'])->name('export.purchase-orders.detail');
        Route::match(['get', 'post'], '/export/shipments', [SupplierExportController::class, 'shipments'])->name('export.shipments');
        Route::get('/quotations/period/{period}/grid-data', [QuotationController::class, 'periodGridData'])
            ->whereNumber('period')
            ->middleware('no-store')
            ->name('quotations.period.grid-data');
        Route::get('/quotations/period/{period_id}', [QuotationController::class, 'period'])->name('quotations.period');
        Route::get('/quotations/grid-data', [QuotationController::class, 'indexGridData'])
            ->middleware('no-store')
            ->name('quotations.grid-data');
        Route::get('/quotations/{pr_id}/import-template', [QuotationController::class, 'importTemplate'])->name('quotations.import-template');
        Route::post('/quotations/{pr_id}/import-preview', [QuotationController::class, 'importPreview'])
            ->middleware('throttle:15,1,supplier.quotations.import-preview')
            ->name('quotations.import-preview');
        Route::post('/quotations/{pr_id}/export-form', [QuotationController::class, 'exportForm'])
            ->middleware('throttle:15,1,supplier.quotations.export-form')
            ->name('quotations.export-form');
        Route::get('/quotations/{pr_id}/availability', [QuotationController::class, 'availability'])
            ->middleware('throttle:60,1,supplier.quotations.availability')
            ->name('quotations.availability');
        Route::get('/quotations/{pr_id}/create', [QuotationController::class, 'create'])->name('quotations.create');
        Route::post('/quotations/{pr_id}', [QuotationController::class, 'store'])->name('quotations.store');
        Route::post('/quotations/{quotation}/conversation', [ConversationParticipantController::class, 'start'])->middleware(['no-store', 'throttle:20,1'])->name('conversations.start');
        Route::resource('quotations', QuotationController::class)->only(['index', 'show']);
        Route::get('/requests', [PurchasingRequestController::class, 'index'])->name('requests.index');
        Route::get('/requests/grid-data', [PurchasingRequestController::class, 'gridData'])
            ->middleware('no-store')
            ->name('requests.grid-data');
        Route::get('/requests/{pr_id}', [PurchasingRequestController::class, 'show'])->name('requests.show');
        Route::get('/purchase-orders', [SupplierPurchaseOrderController::class, 'index'])->name('purchase-orders.index');
        Route::get('/purchase-orders/grid-data', [SupplierPurchaseOrderController::class, 'gridData'])
            ->middleware('no-store')
            ->name('purchase-orders.grid-data');
        Route::get('/purchase-orders/{id}', [SupplierPurchaseOrderController::class, 'show'])->name('purchase-orders.show');
        Route::post('/purchase-orders/{id}/acknowledge', [SupplierPurchaseOrderController::class, 'acknowledge'])->middleware('throttle:30,1')->name('purchase-orders.acknowledge');
        Route::post('/purchase-orders/{id}/sales-contract', [SupplierPurchaseOrderController::class, 'uploadSalesContract'])->middleware('throttle:30,1')->name('purchase-orders.sales-contract.store');
        Route::post('/purchase-orders/{po_id}/items/progress/bulk', [App\Http\Controllers\Supplier\PoItemProgressController::class, 'bulkUpdate'])->name('purchase-orders.item-progress.bulk-update');
        Route::post('/purchase-orders/{po_id}/items/{award_id}/progress', [App\Http\Controllers\Supplier\PoItemProgressController::class, 'update'])->name('purchase-orders.item-progress.update');
        Route::get('/purchase-orders/{po_id}/items/{award_id}/progress/history', [App\Http\Controllers\Supplier\PoItemProgressController::class, 'history'])->name('purchase-orders.item-progress.history');
        Route::get('/arrival-schedule', [SupplierArrivalScheduleController::class, 'index'])->name('arrival-schedule.index');
        Route::get('/arrival-schedule/po/grid-data', [SupplierArrivalScheduleController::class, 'poGridData'])
            ->middleware('no-store')
            ->name('arrival-schedule.po.grid-data');
        Route::get('/arrival-schedule/shipment/grid-data', [SupplierArrivalScheduleController::class, 'shipmentGridData'])
            ->middleware('no-store')
            ->name('arrival-schedule.shipment.grid-data');
        // Shipments
        Route::get('/shipments/grid-data', [SupplierShipmentController::class, 'gridData'])
            ->middleware('no-store')
            ->name('shipments.grid-data');
        Route::get('/shipments/{shipment}/lines/{shipmentItem}', [SupplierShipmentController::class, 'showLine'])
            ->name('shipments.lines.show');
        Route::resource('shipments', SupplierShipmentController::class)
            ->only(['index', 'create', 'store', 'show', 'edit', 'update']);
        Route::put('/shipments/{id}/preshipment', [SupplierShipmentController::class, 'updatePreshipment'])
            ->middleware('throttle:30,1')
            ->name('shipments.preshipment.update');
        Route::post('/shipments/{id}/submit', [SupplierShipmentController::class, 'submit'])->name('shipments.submit');
        Route::post('/shipments/{id}/cancel', [SupplierShipmentController::class, 'cancel'])->name('shipments.cancel');
        Route::post('/shipments/{id}/documents/batch', [SupplierShipmentController::class, 'uploadDocumentsBatch'])->name('shipments.documents.batch-upload');
        Route::post('/shipments/{id}/documents/{document_id}', [SupplierShipmentController::class, 'uploadDocument'])->name('shipments.documents.upload');
        // Mission 05 (Q6B): shipment MTC (optional). Status allow-lists live in ShipmentService.
        Route::post('/shipments/{id}/mtc', [SupplierShipmentController::class, 'storeMtc'])->name('shipments.mtc.store');
        Route::delete('/shipments/{id}/mtc/{attachment}', [SupplierShipmentController::class, 'destroyMtc'])->name('shipments.mtc.destroy');
        // Pre-Shipment Inspection: supplier-owned Goods Locations master
        Route::get('/goods-locations/grid-data', [GoodsLocationController::class, 'gridData'])
            ->middleware('no-store')
            ->name('goods-locations.grid-data');
        Route::patch('/goods-locations/inline', [GoodsLocationController::class, 'inlineUpdate'])
            ->middleware(['throttle:30,1', 'no-store'])
            ->name('goods-locations.inline-update');
        Route::get('/goods-locations/options', [GoodsLocationController::class, 'options'])
            ->middleware('throttle:60,1')
            ->name('goods-locations.options');
        Route::resource('goods-locations', GoodsLocationController::class)
            ->only(['index', 'store', 'update', 'destroy'])
            ->parameters(['goods-locations' => 'goodsLocation'])
            ->middlewareFor(['store', 'update', 'destroy'], 'throttle:30,1');
        Route::post('/goods-locations/{goodsLocation}/default', [GoodsLocationController::class, 'setDefault'])
            ->middleware('throttle:30,1')
            ->name('goods-locations.default');
        Route::get('/claims', [ClaimController::class, 'index'])->name('claims.index');
        Route::get('/claims/grid-data', [ClaimController::class, 'gridData'])
            ->middleware('no-store')
            ->name('claims.grid-data');
        Route::get('/claims/{id}', [ClaimController::class, 'show'])->name('claims.show');
        Route::post('/claims/{id}/respond', [ClaimController::class, 'respond'])->name('claims.respond');
        // Conversations
        Route::get('/conversations', [App\Http\Controllers\Supplier\ConversationController::class, 'index'])->name('conversations.index');
        Route::get('/conversations/grid-data', [App\Http\Controllers\Supplier\ConversationController::class, 'gridData'])
            ->middleware('no-store')
            ->name('conversations.grid-data');
        Route::get('/conversations/{id}', [App\Http\Controllers\Supplier\ConversationController::class, 'show'])->name('conversations.show');
        // Riwayat Harga
        Route::get('/price-history', [SupplierPriceHistoryController::class, 'index'])->name('price-history.index');
        Route::get('/price-history/grid-data', [SupplierPriceHistoryController::class, 'gridData'])
            ->middleware('no-store')
            ->name('price-history.grid-data');
        Route::get('/price-history/historical', [SupplierPriceHistoryController::class, 'historical'])->name('price-history.historical');
        Route::get('/price-history/materials', [SupplierPriceHistoryController::class, 'materials'])->name('price-history.materials');
        Route::get('/analytics/price-history/frontier', [OwnPriceFrontierController::class, 'show'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.price-history.frontier');
        Route::match(['get', 'post'], '/price-history/export', [SupplierPriceHistoryController::class, 'export'])->name('price-history.export');
        // Announcements
        Route::get('/announcements', [App\Http\Controllers\Supplier\AnnouncementController::class, 'index'])->name('announcements.index');
        Route::get('/announcements/grid-data', [App\Http\Controllers\Supplier\AnnouncementController::class, 'gridData'])
            ->middleware('no-store')
            ->name('announcements.grid-data');
        Route::get('/announcements/{announcement}', [App\Http\Controllers\Supplier\AnnouncementController::class, 'show'])->name('announcements.show');
        // Company profile & contact person
        Route::get('/scorecard', [ImportSupplierScorecardController::class, 'supplierShow'])->name('scorecard.show');
        Route::get('/analytics/scorecard', [OwnScorecardAnalyticsController::class, 'show'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.scorecard.own');
        Route::get('/company-profile', [SupplierCompanyProfileController::class, 'show'])->name('company-profile.show');
        Route::post('/company-profile/contact-requests', [SupplierCompanyProfileController::class, 'storeContactRequest'])->middleware('throttle:10,1')->name('company-profile.contact-requests.store');
        Route::post('/company-profile/legal-documents', [ImportSupplierLegalDocumentController::class, 'storeBySupplier'])
            ->middleware('throttle:10,1')
            ->name('company-profile.legal-documents.store');
    });

    /*
    |--------------------------------------------------------------------------
    | QC Routes
    |--------------------------------------------------------------------------
    */
    Route::middleware(['auth', 'role:qc'])->prefix('qc')->name('qc.')->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'dashboard'])->name('dashboard');
        Route::get('/analytics/defect-overview', [QcAnalyticsController::class, 'defectOverview'])
            ->middleware(['no-store', 'throttle:60,1'])
            ->name('analytics.defect-overview');
        Route::get('/inspections/waiting/grid-data', [QcInspectionController::class, 'gridDataWaiting'])
            ->middleware('no-store')
            ->name('inspections.waiting.grid-data');
        Route::get('/inspections/history/grid-data', [QcInspectionController::class, 'gridDataHistory'])
            ->middleware('no-store')
            ->name('inspections.history.grid-data');
        Route::get('/inspections/{po_id}/create', [QcInspectionController::class, 'create'])->name('inspections.create');
        Route::post('/inspections/{po_id}', [QcInspectionController::class, 'store'])->name('inspections.store');
        Route::post('/inspections/{id}/attachments', [QcInspectionController::class, 'storeAttachments'])->name('inspections.attachments.store');
        Route::get('/inspections', [QcInspectionController::class, 'index'])->name('inspections.index');
        Route::match(['get', 'post'], '/export/inspections', [QcExportController::class, 'inspections'])->name('export.inspections');
    });

    /*
    |--------------------------------------------------------------------------
    | Employee Self-Service Claim Voucher Routes
    |--------------------------------------------------------------------------
    */
    Route::middleware(['auth', 'role:employee'])->prefix('employee')->name('employee.')->group(function () {
        Route::prefix('claims')->name('claims.')->controller(SelfServiceClaimController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/grid-data', 'gridData')->middleware('no-store')->name('grid-data');
            Route::get('/create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('/relations/search', 'relationSuggestions')->name('relations.search');
            Route::get('/drafts/{draft}/edit', 'editDraft')->name('drafts.edit');
            Route::delete('/drafts/{draft}', 'destroyDraft')->name('drafts.destroy');
            Route::get('/drafts/{draft}/documents/{draftDocument}', 'showDraftDocument')->name('drafts.documents.show');
            Route::get('/{claim}', 'show')->name('show');
            Route::post('/{claim}/resubmit', 'resubmit')->name('resubmit');
            Route::get('/{claim}/voucher/print', 'printVoucher')->name('voucher.print');
            Route::get('/{claim}/settlement', [AdvanceSettlementController::class, 'create'])->name('settlement.create');
            Route::post('/{claim}/settlement', [AdvanceSettlementController::class, 'store'])->name('settlement.store');
            Route::delete('/{claim}/settlement/draft', [AdvanceSettlementController::class, 'destroyDraft'])->name('settlement.draft.destroy');
        });
    });

    // Shared QC Inspection Detail (QC + Purchasing can access)
    Route::middleware(['auth', 'role:qc,purchasing'])->prefix('qc')->name('qc.')->group(function () {
        Route::get('/inspections/{id}', [QcInspectionController::class, 'show'])->name('inspections.show');
    });

    // Keep published UUID bookmarks valid when the menu-generation flag is rolled back.
    Route::get('/{pageUuid}', PortalPageController::class)->whereUuid('pageUuid')
        ->middleware('auth')->name('portal.page');

});

/*
|--------------------------------------------------------------------------
| Authentication and Account Security Routes
|--------------------------------------------------------------------------
*/
Route::middleware('guest')->group(function () {
    Route::get('login', [SsoEntryController::class, 'start'])
        ->middleware('no-store')->name('login');

    Route::post('login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('no-store')->name('login.store');

});

// OAuth authorization uses the web session. Token exchange is registered
// separately in bootstrap/app.php without web/session/CSRF middleware.
Route::get('oauth/authorize', [SsoAuthorizeController::class, 'show'])
    ->middleware(['no-store', 'throttle:60,1'])->block()->name('passport.authorizations.authorize');
Route::get('sso/callback', SsoCallbackController::class)
    ->middleware(['auth', 'no-store', 'throttle:60,1'])->block()->name('sso.callback');
Route::post('oauth/authorize', [SsoAuthorizeController::class, 'approve'])
    ->middleware(['auth', 'no-store', 'throttle:60,1'])->block()->name('passport.authorizations.approve');
Route::delete('oauth/authorize', [SsoAuthorizeController::class, 'deny'])
    ->middleware(['auth', 'no-store', 'throttle:60,1'])->block()->name('passport.authorizations.deny');

// This is an informational assistance page only. Allow an authenticated account
// to use its saved locale for the copied email template; no reset flow is added.
Route::prefix(PortalPath::prefix())->group(function () {
    Route::get('forgot-password', [PasswordAssistanceController::class, 'show'])
        ->middleware('no-store')->name('password.request');

    // The session-ended dialog asks here before sending anyone to the login page. Outside
    // `auth` so a guest gets JSON 401 (plus a pending code challenge) instead of a redirect.
    Route::get('session/status', SessionStatusController::class)
        ->middleware(['no-store', 'throttle:30,1'])->name('session.status');

    // Interactive user activity (top shell + Workspace Shell iframes) pings here on a
    // throttled interval to slide the idle session window without bypassing absolute timeout.
    Route::post('session/heartbeat', SessionHeartbeatController::class)
        ->middleware(['auth', 'no-store', 'throttle:30,1'])->name('session.heartbeat');

    // 1-click server-side in-place session reconnection after idle timeout (within the 8h
    // absolute cap). Uses Same-Origin Custom-Header CSRF validation so it still works when
    // the page's previous CSRF token expired with the idle session.
    Route::post('session/reconnect', SessionReconnectController::class)
        ->middleware(['no-store', 'throttle:30,1'])
        ->withoutMiddleware([ValidateCsrfToken::class])
        ->name('session.reconnect');

    Route::post('session/reauth', SessionReauthController::class)
        ->middleware(['no-store', 'throttle:30,1'])
        ->name('session.reauth');
});

Route::middleware(['mfa.pending', 'no-store'])->group(function () {
    Route::get('two-factor-challenge', [TwoFactorChallengeController::class, 'show'])
        ->name('two-factor.challenge');
    Route::post('two-factor-challenge', [TwoFactorChallengeController::class, 'store'])
        ->middleware('throttle:auth.mfa-code')->name('two-factor.challenge.store');
});

Route::middleware('auth')->group(function () {

    Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])
        ->middleware('no-store')->name('password.confirm');

    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store'])
        ->middleware(['throttle:auth.credentials', 'no-store'])
        ->name('password.confirm.store');

    Route::put('password', [PasswordController::class, 'update'])
        ->middleware(['throttle:auth.credentials', 'no-store'])->name('password.update');

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');

    Route::prefix(PortalPath::prefix())->group(function () {
        Route::post('profile/logout-other-devices', LogoutOtherDevicesController::class)
            ->middleware(['auth.session', 'throttle:auth.credentials'])
            ->name('profile.logout-other-devices');

        // Revoke one specific session (as opposed to logout-other-devices above,
        // which nukes all of them at once and requires a password). This is a
        // narrower, lower-friction action: it can only ever target a row that
        // already belongs to the current user, scoped inside RevokeSessionController.
        Route::delete('profile/sessions', RevokeSessionController::class)
            ->middleware(['auth.session', 'throttle:auth.security-action'])
            ->name('profile.sessions.revoke');

        Route::delete('profile/known-devices', RevokeKnownDeviceController::class)
            ->middleware(['auth.session', 'throttle:auth.security-action'])
            ->name('profile.known-devices.revoke');

        Route::post('profile/two-factor/setup', [ProfileTwoFactorController::class, 'start'])
            ->middleware(['auth.session', 'password.confirm:password.confirm,900', 'throttle:auth.security-action', 'no-store'])->name('profile.two-factor.start');
        Route::get('profile/two-factor/setup', [ProfileTwoFactorController::class, 'show'])
            ->middleware(['auth.session', 'password.confirm:password.confirm,900', 'no-store'])->name('profile.two-factor.setup');
        Route::post('profile/two-factor/confirm', [ProfileTwoFactorController::class, 'confirm'])
            ->middleware(['auth.session', 'password.confirm:password.confirm,900', 'throttle:auth.mfa-code', 'no-store'])->name('profile.two-factor.confirm');
        Route::post('profile/two-factor/recovery-codes', [ProfileTwoFactorController::class, 'recoveryCodes'])
            ->middleware(['auth.session', 'password.confirm:password.confirm,900', 'throttle:auth.security-action', 'no-store'])->name('profile.two-factor.recovery-codes');
        Route::delete('profile/two-factor', [ProfileTwoFactorController::class, 'destroy'])
            ->middleware(['auth.session', 'password.confirm:password.confirm,900', 'throttle:auth.mfa-code', 'no-store'])->name('profile.two-factor.destroy');
    });
});

// Compatibility only matches paths. Global AddSecurityHeaders runs automatically;
// throttle guards fallback 404/OPTIONS/405 against route-scan floods.
Route::fallback(PortalLegacyPathController::class)
    ->withoutMiddleware('web')
    ->middleware('throttle:120,1');
// Laravel otherwise treats the GET fallback as an available verb for every OPTIONS path.
Route::options('/{portalOptionsPath}', [PortalLegacyPathController::class, 'options'])
    ->where('portalOptionsPath', '.*')
    ->fallback()
    ->withoutMiddleware('web')
    ->middleware('throttle:120,1');
