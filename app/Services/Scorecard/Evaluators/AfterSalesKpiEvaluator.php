<?php

namespace App\Services\Scorecard\Evaluators;

use App\Data\Scorecard\KpiScoreResult;
use App\Enums\PoSalesContractStatus;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\ShipmentDocument;
use App\Services\Scorecard\ScorecardDatasetLoader;
use App\Services\Scorecard\ScorecardMath;
use App\Services\Scorecard\ScorecardSupplierDataset;
use App\Support\BusinessTime;

/**
 * KPI 5 — After Sales (Weight: 15%).
 * Unit: Per PO (sum of 3 sub-variables = max 100 per PO):
 * - 5.1 Ketersediaan (max 70): offered qty (capped <= requested) / requested qty across ALL PR items on linked quotation(s)
 * - 5.2 Respon Quotation (max 20): avg calendar days WIB from PR invitation to first quotation submit
 * - 5.3 Kelengkapan Dokumen (max 10): 5 mandatory docs (PO Sales Contract + shipment MTC, Invoice, Packing List, Form-E)
 *   averaged across arrived non-replacement shipments on PO.
 * Legacy NULL rule: if any of the 3 sub-variables is NULL, exclude that PO from After Sales.
 */
class AfterSalesKpiEvaluator
{
    public const KEY = 'after_sales';

    public const WEIGHT = 15;

    /** @var list<string> */
    private const VALID_SHIPMENT_DOC_STATUSES = [
        ShipmentDocument::STATUS_RECEIVED,
        ShipmentDocument::STATUS_VERIFIED,
        ShipmentDocument::STATUS_DONE,
    ];

    /** @var list<string> */
    private const MANDATORY_SHIPMENT_DOC_TYPES = [
        ShipmentDocument::DOC_TYPE_INVOICE,
        ShipmentDocument::DOC_TYPE_PACKING_LIST,
        ShipmentDocument::DOC_TYPE_FORM_E,
    ];

    public function evaluate(ScorecardSupplierDataset $dataset): KpiScoreResult
    {
        $poScores = [];
        $excludedCount = 0;
        $breakdown = [];

        foreach ($dataset->qcWindowPos as $po) {
            /** @var PurchaseOrder $po */
            $qcDate = isset($dataset->poMaxInspectedAt[$po->id])
                ? BusinessTime::toBusiness($dataset->poMaxInspectedAt[$po->id])->toDateString()
                : null;

            $availability = $this->evaluateAvailability($po);
            $response = $this->evaluateQuotationResponse($po, $dataset);
            $docs = $this->evaluateDocumentCompleteness($po);

            if ($availability === null || $response === null || $docs === null) {
                $missingParts = array_values(array_filter([
                    $availability === null ? 'availability' : null,
                    $response === null ? 'quotation_response' : null,
                    $docs === null ? 'document_completeness' : null,
                ]));
                $excludedCount++;
                $breakdown[] = [
                    'po_id' => $po->id,
                    'po_hash' => $po->hash,
                    'po_number' => $po->po_number,
                    'qc_date' => $qcDate,
                    'availability' => $availability,
                    'response' => $response,
                    'documents' => $docs,
                    'total_score_display' => null,
                    'excluded' => true,
                    'exclusion_reason' => 'missing_sub_variables:'.implode(',', $missingParts),
                ];

                continue;
            }

            $poTotalExact = ScorecardMath::add(
                ScorecardMath::add((string) $availability['score'], (string) $response['score']),
                $docs['score_exact'],
            );
            $poScores[] = $poTotalExact;

            $breakdown[] = [
                'po_id' => $po->id,
                'po_hash' => $po->hash,
                'po_number' => $po->po_number,
                'qc_date' => $qcDate,
                'availability' => $availability,
                'response' => $response,
                'documents' => $docs,
                'total_score_exact' => $poTotalExact,
                'total_score_display' => ScorecardMath::roundDisplay($poTotalExact),
                'excluded' => false,
                'exclusion_reason' => null,
            ];
        }

        $avg = ScorecardMath::avg($poScores);
        if ($avg === null) {
            return KpiScoreResult::unavailable(self::KEY, self::WEIGHT, $excludedCount, $breakdown);
        }

        return KpiScoreResult::available(self::KEY, self::WEIGHT, $avg, count($poScores), $excludedCount, $breakdown);
    }

    /**
     * @return array{requested_qty: int, offered_qty: int, ratio_exact: string, ratio_display: string, score: int}|null
     */
    private function evaluateAvailability(PurchaseOrder $po): ?array
    {
        if ($po->quotations->isEmpty()) {
            return null;
        }

        $prItemsById = [];
        $qItemsByPrItemId = [];

        foreach ($po->quotations as $quotation) {
            /** @var Quotation $quotation */
            $pr = $quotation->purchaseRequisition;
            if ($pr !== null) {
                foreach ($pr->items as $prItem) {
                    $prItemsById[(int) $prItem->id] = $prItem;
                }
            }
            foreach ($quotation->items as $qItem) {
                $prItemId = (int) $qItem->pr_item_id;
                if ($qItem->prItem !== null && ! isset($prItemsById[$prItemId])) {
                    $prItemsById[$prItemId] = $qItem->prItem;
                }
                $qItemsByPrItemId[$prItemId] = $qItem;
            }
        }

        if ($prItemsById === []) {
            return null;
        }

        $totalRequested = 0;
        $totalOffered = 0;

        foreach ($prItemsById as $prItemId => $prItem) {
            $requested = max(0, (int) $prItem->quantity_value);
            if ($requested <= 0) {
                continue;
            }

            $qItem = $qItemsByPrItemId[$prItemId] ?? null;
            $offered = 0;
            if ($qItem !== null && $qItem->isAvailable()) {
                $rawOffered = $qItem->available_qty !== null ? max(0, (int) $qItem->available_qty) : $requested;
                $offered = min($rawOffered, $requested);
            }

            $totalRequested += $requested;
            $totalOffered += $offered;
        }

        if ($totalRequested <= 0) {
            return null;
        }

        $ratioExact = ScorecardMath::div(
            ScorecardMath::mul((string) $totalOffered, '100'),
            (string) $totalRequested,
        );

        return [
            'requested_qty' => $totalRequested,
            'offered_qty' => $totalOffered,
            'ratio_exact' => $ratioExact,
            'ratio_display' => ScorecardMath::roundDisplay($ratioExact),
            'score' => ScorecardMath::afterSalesAvailabilityScore($ratioExact),
        ];
    }

    /**
     * @return array{avg_days_exact: string, avg_days_display: string, score: int, quotations: list<array<string, mixed>>}|null
     */
    private function evaluateQuotationResponse(PurchaseOrder $po, ScorecardSupplierDataset $dataset): ?array
    {
        $daysList = [];
        $rows = [];

        $quotations = $po->quotations->unique('id');
        if ($quotations->isEmpty()) {
            return null;
        }

        foreach ($quotations as $quotation) {
            /** @var Quotation $quotation */
            $endAt = $quotation->first_submitted_at ?? $quotation->submitted_at;
            $pr = $quotation->purchaseRequisition;
            $startAt = $dataset->prInvitedAt[(int) $quotation->pr_id]
                ?? $pr?->submitted_at
                ?? $pr?->created_at;

            if ($startAt === null || $endAt === null) {
                return null;
            }

            $startBiz = BusinessTime::toBusiness($startAt);
            $endBiz = BusinessTime::toBusiness($endAt);
            $days = (int) $startBiz->startOfDay()->diffInDays($endBiz->startOfDay(), false);
            if ($days < 0) {
                return null;
            }

            $daysList[] = (string) $days;
            $rows[] = [
                'quotation_id' => $quotation->id,
                'pr_number' => $pr?->pr_number,
                'invited_date' => $startBiz->toDateString(),
                'submitted_date' => $endBiz->toDateString(),
                'days' => $days,
            ];
        }

        $avgDaysExact = ScorecardMath::avg($daysList);
        if ($avgDaysExact === null) {
            return null;
        }

        return [
            'avg_days_exact' => $avgDaysExact,
            'avg_days_display' => ScorecardMath::roundDisplay($avgDaysExact),
            'score' => ScorecardMath::afterSalesQuotationResponseScore($avgDaysExact),
            'quotations' => $rows,
        ];
    }

    /**
     * @return array{sales_contract_valid: bool, score_exact: string, score_display: string, shipments: list<array<string, mixed>>}|null
     */
    private function evaluateDocumentCompleteness(PurchaseOrder $po): ?array
    {
        $arrivedById = [];
        foreach ($po->shipmentItems as $item) {
            $s = $item->shipment;
            if ($s instanceof Shipment && $s->status === Shipment::STATUS_ARRIVED && ! $s->is_replacement) {
                $arrivedById[(int) $s->id] = $s;
            }
        }

        if ($arrivedById === []) {
            return null;
        }
        ksort($arrivedById, SORT_NUMERIC);
        $arrivedNonReplacement = $arrivedById;

        $salesContractValid = in_array((string) $po->sales_contract_status, [
            PoSalesContractStatus::SUPPLIER_UPLOADED->value,
            PoSalesContractStatus::PURCHASING_SIGNED->value,
        ], true) && (
            ScorecardDatasetLoader::isAttachmentReadable($po->purchasingSalesContractAttachment)
            || ScorecardDatasetLoader::isAttachmentReadable($po->supplierSalesContractAttachment)
        );

        $shipmentScores = [];
        $shipmentRows = [];

        foreach ($arrivedNonReplacement as $shipment) {
            /** @var Shipment $shipment */
            $mtcValid = $shipment->mtcAttachments->contains(
                static fn ($att): bool => ScorecardDatasetLoader::isAttachmentReadable($att)
            );

            $docsByType = $shipment->documents->keyBy('doc_type');
            $docFlags = [
                'sales_contract' => $salesContractValid,
                'mtc' => $mtcValid,
            ];

            foreach (self::MANDATORY_SHIPMENT_DOC_TYPES as $docType) {
                /** @var ShipmentDocument|null $doc */
                $doc = $docsByType->get($docType);
                $docFlags[$docType] = $doc !== null
                    && in_array((string) $doc->status, self::VALID_SHIPMENT_DOC_STATUSES, true)
                    && ScorecardDatasetLoader::isAttachmentReadable($doc->latestAttachment);
            }

            $completeCount = count(array_filter($docFlags));
            $shipScore = ScorecardMath::afterSalesDocCompletenessScore($completeCount);
            $shipmentScores[] = (string) $shipScore;

            $shipmentRows[] = [
                'shipment_id' => $shipment->id,
                'shipment_hash' => $shipment->hash,
                'shipment_number' => $shipment->shipment_number,
                'flags' => $docFlags,
                'complete_count' => $completeCount,
                'score' => $shipScore,
            ];
        }

        $avgScoreExact = (string) ScorecardMath::avg($shipmentScores);

        return [
            'sales_contract_valid' => $salesContractValid,
            'score_exact' => $avgScoreExact,
            'score_display' => ScorecardMath::roundDisplay($avgScoreExact),
            'shipments' => $shipmentRows,
        ];
    }
}
