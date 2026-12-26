<?php

namespace App\Services\Scorecard\Evaluators;

use App\Data\Scorecard\KpiScoreResult;
use App\Models\SupplierImportLegalDocument;
use App\Services\Scorecard\ScorecardDatasetLoader;
use App\Services\Scorecard\ScorecardSupplierDataset;

/**
 * KPI 6 — Legalitas (Weight: 5%).
 * Evaluated live on the evaluation date (WIB) from verified, readable, non-expired legal documents:
 * Business License = 70, Export License = 20, ISO Certificate = 10 (max 100 -> 5.00).
 * Always active (0 valid docs => 0.00 with 5% weight retained, never N/A).
 */
class LegalityKpiEvaluator
{
    public const KEY = 'legality';

    public const WEIGHT = 5;

    public function evaluate(ScorecardSupplierDataset $dataset): KpiScoreResult
    {
        $evaluationDate = $dataset->period->evaluationDateString();
        $docsByType = $dataset->legalDocuments->groupBy('doc_type');

        $totalPoints = 0;
        $activeCount = 0;
        $breakdown = [];

        foreach (SupplierImportLegalDocument::DOC_TYPES as $docType) {
            $docs = $docsByType->get($docType, collect());
            /** @var SupplierImportLegalDocument|null $latestVerified */
            $latestVerified = $docs->first(static fn (SupplierImportLegalDocument $d): bool => $d->isVerified());
            /** @var SupplierImportLegalDocument|null $pending */
            $pending = $docs->first(static fn (SupplierImportLegalDocument $d): bool => $d->isPending());
            /** @var SupplierImportLegalDocument|null $latest */
            $latest = $docs->first();

            $maxPoints = SupplierImportLegalDocument::pointsFor($docType);
            $isReadable = $latestVerified !== null && ScorecardDatasetLoader::isAttachmentReadable($latestVerified->attachment);
            $isExpired = $latestVerified !== null && $latestVerified->isExpiredOn($evaluationDate);
            $isActive = $latestVerified !== null && ! $isExpired && $isReadable;

            $earnedPoints = $isActive ? $maxPoints : 0;
            $totalPoints += $earnedPoints;
            if ($isActive) {
                $activeCount++;
            }

            $status = match (true) {
                $isActive => 'active',
                $pending !== null => 'pending',
                $latestVerified !== null && $isExpired => 'expired',
                $latestVerified !== null && ! $isReadable => 'unreadable',
                $latest !== null && $latest->isRejected() => 'rejected',
                default => 'missing',
            };

            $breakdown[] = [
                'doc_type' => $docType,
                'max_points' => $maxPoints,
                'earned_points' => $earnedPoints,
                'status' => $status,
                'document_id' => $latestVerified?->id ?? $latest?->id,
                'document_number' => $latestVerified?->document_number ?? $latest?->document_number,
                'expires_at' => ($latestVerified?->expires_at ?? $latest?->expires_at)?->toDateString(),
                'attachment_id' => $latestVerified?->attachment?->id,
                'attachment_hash' => $latestVerified?->attachment?->hash,
                'attachment_name' => $latestVerified?->attachment?->file_name,
                'has_pending_renewal' => $pending !== null,
            ];
        }

        return KpiScoreResult::available(
            key: self::KEY,
            weight: self::WEIGHT,
            rawAverageExact: (string) $totalPoints,
            sampleCount: $activeCount,
            excludedCount: 0,
            breakdown: $breakdown,
        );
    }
}
