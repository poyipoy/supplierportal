<?php

namespace Tests\Unit\Architecture;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every file in app/ that reads quotations or negotiation offers records how it
 * treats a sealed requisition (HRG-02). A new reader fails here until someone
 * has decided what a sealed offer looks like through it.
 */
class SealedOfferReadPathGuardTest extends TestCase
{
    private const READS_QUOTATIONS = '/\bQuotation(?:Item)?::|\bQuotationItem\b|quotation_items?\b|\'quotations\.|\bfrom\(\'quotations|join\(\'quotations|table\(\'quotations|->quotations\b|\bquotations\(\)|quotationItems?\b|\$quotation->|price_per_kg|resolved_amount|offered_weight|commercialQuotation|QuotationExportFilters|negotiation_offer|negotiation_threads|NegotiationOfferVersion|NegotiationThread\b/';

    private const APPLIES_THE_SEAL = '/SealedOffers|->unsealed\(|isSealedFor\(|hasSealedOffers\(/';

    /** Treatments that must be visible in the file itself. */
    private const TREATMENTS_WITH_CODE = [
        // Sealed rows are left out of the query.
        'unsealed-query',
        // Sealed rows are listed, without their values.
        'masked',
        // A decision or a file is refused.
        'refused',
        // A background job leaves sealed offers alone, or only counts them.
        'skipped',
    ];

    private const TREATMENTS = [
        'unsealed-query' => [
            'Http/Controllers/Purchasing/InterSupplierComparisonController.php',
            'Http/Requests/Export/Filters/QuotationExportFilters.php',
            'Exports/QuotationsExport.php',
            'Services/Pricing/QuotationHistoryService.php',
            'Services/Pricing/VsBestPriceQueryService.php',
            'Support/Procurement/ComparisonEligiblePrs.php',
            'Support/Ui/LookupRegistry.php',
        ],
        'masked' => [
            'Http/Controllers/Admin/NegotiationEvidenceController.php',
            'Http/Controllers/NegotiationController.php',
            'Http/Controllers/Purchasing/PurchaseRequisitionController.php',
            'Http/Controllers/Purchasing/QuotationListController.php',
            'Services/DocumentChain/DocumentChainResolverService.php',
            'Services/Timeline/DocumentTimelineService.php',
            'Support/ConversationPresenter.php',
            'Support/Grid/ConversationGridBuilder.php',
            'Support/Grid/ProcurementDetailLocalGrids.php',
            'Support/Grid/PurchasingQuotationGridBuilder.php',
            'Support/Negotiation/NegotiationPresenter.php',
        ],
        'refused' => [
            'Exports/QuotationDetailExport.php',
            'Http/Controllers/Purchasing/ExportController.php',
            'Http/Controllers/Purchasing/PriceComparisonAwardController.php',
            'Policies/AttachmentPolicy.php',
            'Policies/NegotiationThreadPolicy.php',
            'Services/ConversationMessageService.php',
            'Services/Negotiation/ConversationAccessService.php',
            'Services/Negotiation/NegotiationApprovalService.php',
            'Services/Negotiation/NegotiationDecisionService.php',
            'Services/Negotiation/NegotiationOfferService.php',
            'Services/PrItemAwardService.php',
            'Services/PurchaseOrderGenerationService.php',
        ],
        // Carries every offer value, behind NegotiationThreadPolicy::evidence().
        'policy-gated' => [
            'Exports/NegotiationEvidenceExport.php',
            'Http/Controllers/NegotiationEvidenceController.php',
        ],
        'skipped' => [
            'Services/Negotiation/NegotiationExpiryService.php',
            'Services/Procurement/SlaWatchdogService.php',
        ],
        // The seal itself.
        'seal' => [
            'Models/PurchaseRequisition.php',
            'Models/Quotation.php',
            'Services/Procurement/SealedBiddingService.php',
            'Support/Procurement/SealedOffers.php',
        ],
        // Only the quoting supplier's own rows, or files they fill in themselves.
        'owner-only' => [
            'Exports/QuotationFormExport.php',
            'Exports/QuotationImportTemplateExport.php',
            'Http/Controllers/Supplier/ConversationController.php',
            'Http/Controllers/Supplier/ExportController.php',
            'Http/Controllers/Supplier/PurchasingRequestController.php',
            'Http/Controllers/Supplier/QuotationController.php',
            'Http/Controllers/Supplier/SupplierController.php',
            'Http/Controllers/Supplier/SupplierPriceHistoryController.php',
            'Http/Controllers/Supplier/SupplierPurchaseOrderController.php',
            'Http/Controllers/Supplier/SupplierShipmentController.php',
            'Http/Requests/ExportQuotationFormRequest.php',
            'Http/Requests/Supplier/StoreQuotationRequest.php',
            'Imports/QuotationItemsImport.php',
            'Services/Procurement/QuotationSubmissionService.php',
            'Services/GlobalSearch/Providers/ImportRequisitionProvider.php',
            'Services/Negotiation/OfferVersionRecorder.php',
            'Support/Grid/SupplierQuotationGridBuilder.php',
            'Support/Grid/SupplierQuotationPeriodGridBuilder.php',
            'Support/SupplierPriceHistoryBuilder.php',
        ],
        // Reads purchase orders and awards, which cannot exist while sealed.
        'after-award' => [
            'Exports/Advanced/Definitions/PurchaseOrderDefinition.php',
            'Exports/PurchaseOrderDetailExport.php',
            'Exports/PurchaseOrdersExport.php',
            'Exports/ShipmentsExport.php',
            'Http/Controllers/Concerns/ShowsShipmentLine.php',
            'Http/Controllers/Purchasing/PdfController.php',
            'Http/Controllers/Purchasing/PurchaseOrderController.php',
            'Http/Controllers/Purchasing/ShipmentController.php',
            'Http/Controllers/Qc/QcInspectionController.php',
            'Http/Requests/Export/Filters/PurchaseOrderExportFilters.php',
            'Http/Requests/Export/Filters/ShipmentExportFilters.php',
            'Models/PrItemAward.php',
            'Models/PurchaseOrder.php',
            'Models/QcItem.php',
            'Models/ShipmentItem.php',
            'Services/MaterialProgressService.php',
            'Services/Negotiation/NegotiationAwardGuard.php',
            'Services/Pricing/HistoricalReferencePriceService.php',
            'Services/Pricing/PurchaseHistoryPriceService.php',
            'Services/Pricing/ReferencePriceSnapshotService.php',
            'Services/Procurement/OutstandingMaterialQueryService.php',
            'Services/Procurement/PurchaseOrderDeliveryMetricsService.php',
            'Services/Qc/QcInspectionSubmissionService.php',
            'Services/Scorecard/Evaluators/AfterSalesKpiEvaluator.php',
            'Services/Scorecard/Evaluators/PriceKpiEvaluator.php',
            'Services/Scorecard/ScorecardDatasetLoader.php',
            'Services/ShipmentService.php',
            'Support/Grid/AwardConsolidationGridBuilder.php',
            'Support/Grid/MmtSatelliteLocalGrids.php',
            'Support/Grid/OutstandingMaterialGridBuilder.php',
            'Support/Grid/PurchaseOrderGridBuilder.php',
            'Support/Grid/QcLocalGrids.php',
            'Support/Procurement/ClaimDraftBuilder.php',
            'Support/Procurement/OrderedLine.php',
            'Support/PurchaseOrderPdf.php',
        ],
        // Existence, counts, identifiers, labels or wiring; no offer value leaves.
        'no-values' => [
            'Casts/QuotationStatusCast.php',
            'Enums/NegotiationStatus.php',
            'Exceptions/Negotiation/OfferVersionConflictException.php',
            'Exports/Advanced/Definitions/QuotationDefinition.php',
            'Http/Controllers/Admin/UserController.php',
            'Http/Controllers/ConversationMessageController.php',
            'Http/Controllers/ExportPreviewController.php',
            'Http/Controllers/ExportSearchSuggestionController.php',
            'Http/Controllers/NegotiationApprovalController.php',
            'Http/Controllers/NegotiationDecisionController.php',
            'Http/Controllers/NegotiationOfferController.php',
            'Http/Controllers/Purchasing/ConversationController.php',
            'Http/Controllers/Purchasing/HistoricalPriceComparisonController.php',
            'Http/Controllers/Purchasing/PrItemController.php',
            'Http/Controllers/Purchasing/PurchaseRequisitionSupplierController.php',
            'Http/Controllers/Purchasing/PurchasingController.php',
            'Http/Controllers/Purchasing/VsBestPriceComparisonController.php',
            'Http/Requests/Supplier/StoreSupplierShipmentRequest.php',
            'Jobs/RelayNegotiationEvent.php',
            'Models/Conversation.php',
            'Models/Message.php',
            'Models/NegotiationAuditEvent.php',
            'Models/NegotiationOfferVersion.php',
            'Models/NegotiationOfferVersionLine.php',
            'Models/NegotiationThread.php',
            'Models/PrItem.php',
            'Models/PrItemAwardEvent.php',
            'Models/QuotationItem.php',
            'Models/User.php',
            'Policies/QuotationPolicy.php',
            'Services/Analytics/PurchasingAnalyticsService.php',
            'Services/Export/ExportPresetService.php',
            'Services/Materials/PurchaseRequisitionItemSynchronizer.php',
            'Services/Negotiation/ConversationMessageIdempotency.php',
            'Services/Negotiation/NegotiationApprovalPolicyService.php',
            'Services/Negotiation/NegotiationAuditRecorder.php',
            'Services/Negotiation/NegotiationAuditVerifier.php',
            'Services/Negotiation/NegotiationMetricsService.php',
            'Services/Negotiation/NegotiationStateEngine.php',
            'Services/NotificationUrlResolver.php',
            'Services/Procurement/PurchaseRequisitionCancellationService.php',
            'Services/Procurement/QuotationStateEngine.php',
            'Services/SupplierRegistrationService.php',
            'Support/Export/ExportDocumentLookup.php',
            'Support/ExportDispatcher.php',
            'Support/Grid/PurchaseRequisitionGridBuilder.php',
            'Support/Grid/TableViewRegistry.php',
            'Support/Maintenance/MaintenanceModuleRegistry.php',
            'Support/Negotiation/CanonicalOfferPayload.php',
            'Support/Negotiation/NegotiationDecisionState.php',
            'Support/Negotiation/OfferVersionComparator.php',
            'Support/Negotiation/OfferVersionSnapshot.php',
            'Support/StatusHelper.php',
        ],
        // Operator commands on the server; their output is not a portal response.
        'cli' => [
            'Console/Commands/BaselineNegotiations.php',
            'Console/Commands/ProfileCriticalPaths.php',
            'Console/Commands/ReconcileProcurement.php',
            'Console/Commands/RepairQuotationAmounts.php',
            'Console/Commands/VerifyNegotiationAuditCommand.php',
        ],
        // Prices that never come from a quotation: reference and benchmark data,
        // or items the caller has already filtered.
        'other-source' => [
            'Exports/Advanced/Definitions/PurchasingPriceHistoryDefinition.php',
            'Exports/HistoricalBenchmarkTemplateExport.php',
            'Exports/PurchasingHistoricalPriceExport.php',
            'Exports/SupplierPriceHistoryExport.php',
            'Http/Requests/ReferencePrice/SaveMaterialReferencePriceRequest.php',
            'Http/Requests/ReferencePrice/SupersedeMaterialReferencePriceRequest.php',
            'Models/AwardReferencePriceSnapshot.php',
            'Models/HistoricalBenchmarkLine.php',
            'Models/MaterialReferencePrice.php',
            'Models/ReferencePriceCalculationSnapshot.php',
            'Models/ReferencePriceCalculationSource.php',
            'Services/Analytics/PriceComparisonAnalyticsService.php',
            'Services/Pricing/HistoricalBenchmarkImportService.php',
            'Services/Pricing/HistoricalPriceQueryService.php',
            'Services/Pricing/MaterialReferencePriceService.php',
            'Services/Pricing/ReferencePriceBenchmarkResolver.php',
            'Services/Pricing/ReferencePriceResolver.php',
            'Services/Pricing/ReferencePriceRuleResolver.php',
            'Support/Grid/PriceComparisonLocalGrids.php',
            'Support/Grid/ReferencePriceGridBuilder.php',
        ],
    ];

    public function test_every_reader_of_quotations_has_a_recorded_treatment(): void
    {
        $recorded = array_merge(...array_values(self::TREATMENTS));
        $unknown = array_values(array_diff($this->readers(), $recorded));

        $this->assertSame([], $unknown, "These files read quotations or negotiation offers. Decide what a sealed offer looks like through each of them (App\\Support\\Procurement\\SealedOffers), then add it to TREATMENTS in this test:\n".implode("\n", $unknown));
    }

    public function test_the_list_names_each_existing_file_once(): void
    {
        $recorded = array_merge(...array_values(self::TREATMENTS));

        $this->assertSame([], array_values(array_diff_assoc($recorded, array_unique($recorded))), 'Listed twice.');
        $this->assertSame([], array_values(array_filter($recorded, fn (string $file) => ! is_file($this->appPath($file)))), 'Listed but gone.');
    }

    public function test_a_file_recorded_as_applying_the_seal_still_does(): void
    {
        $missing = [];
        foreach (self::TREATMENTS_WITH_CODE as $treatment) {
            foreach (self::TREATMENTS[$treatment] as $file) {
                if (preg_match(self::APPLIES_THE_SEAL, (string) file_get_contents($this->appPath($file))) !== 1) {
                    $missing[] = "$treatment: $file";
                }
            }
        }

        $this->assertSame([], $missing, implode("\n", $missing));
    }

    /** @return list<string> paths relative to app/ */
    private function readers(): array
    {
        $root = $this->appPath('');
        $readers = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && preg_match(self::READS_QUOTATIONS, (string) file_get_contents($file->getPathname())) === 1) {
                $readers[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));
            }
        }
        sort($readers);

        return $readers;
    }

    private function appPath(string $file): string
    {
        return dirname(__DIR__, 3).'/app/'.$file;
    }
}
