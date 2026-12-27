<?php

namespace App\Services\Analytics;

use App\Models\SupplierAudit;
use App\Models\SupplierAuditAnswer;
use App\Support\Analytics\ChartPayload;

class SupplierAuditAnalyticsService
{
    /**
     * C9a: Per-section achievement horizontal bar data for a single SupplierAudit.
     * Supports both SCALE_0_4_NA (`usesScale()`) and YES_NO_1_5 templates, flagging
     * sections with > 30% N/A or empty answers for diagonal hatch encoding.
     *
     * @return array<string,mixed>
     */
    public function sectionAchievement(SupplierAudit $audit, bool $isExternal = false): array
    {
        $audit->loadMissing(['template', 'answers', 'supplier.supplier']);
        $usesScale = $audit->usesScale();
        $sections = [];
        $totalAchievedSum = 0.0;
        $scoredSections = 0;

        foreach ($audit->answerSections() as $sec) {
            $answers = $sec['answers'];
            $criteriaCount = $answers->count();
            if ($criteriaCount === 0) {
                continue;
            }

            if ($usesScale) {
                $scale = $sec['scale'];
                $achievement = $scale['achievement'];
                $naCount = (int) $scale['na'];
                $emptyCount = (int) $scale['empty'];
                $scoredCount = (int) $scale['scored'];
                $rawScore = (int) $scale['total'];
                $maxScore = (int) $scale['max'];
            } else {
                $naCount = 0;
                $emptyCount = (int) $sec['empty'];
                $scoredCount = 0;
                $rawScore = 0;
                $applicableCount = 0;

                foreach ($answers as $ans) {
                    if ($ans->answer === SupplierAuditAnswer::ANSWER_YES && $ans->score !== null) {
                        $applicableCount++;
                        $scoredCount++;
                        $rawScore += (int) $ans->score;
                    } elseif ($ans->answer === SupplierAuditAnswer::ANSWER_NO) {
                        $applicableCount++;
                    }
                }

                $maxScore = $applicableCount * SupplierAuditAnswer::SCORE_MAX;
                $achievement = $maxScore > 0 ? (int) round(($rawScore * 100) / $maxScore) : null;
            }

            $missingRatio = ($naCount + $emptyCount) / max(1, $criteriaCount);
            $isLowCoverage = $missingRatio > 0.30;

            if ($achievement !== null) {
                $totalAchievedSum += $achievement;
                $scoredSections++;
            }

            $sections[] = [
                'code' => (string) $sec['code'],
                'title' => (string) $sec['title'],
                'achievement_pct' => $achievement,
                'raw_score' => $rawScore,
                'max_score' => $maxScore,
                'criteria_count' => $criteriaCount,
                'scored_count' => $scoredCount,
                'na_count' => $naCount,
                'empty_count' => $emptyCount,
                'na_empty_ratio' => round($missingRatio, 3),
                'is_low_coverage' => $isLowCoverage,
            ];
        }

        $overallAvg = $scoredSections > 0 ? round($totalAchievedSum / $scoredSections, 1) : null;

        return ChartPayload::make(
            chartId: $isExternal ? 'local-supplier-audit-sections' : 'purchasing-audit-sections',
            title: __('charts.operations.audit_title'),
            meta: [
                'formula_version' => $usesScale ? 'audit-scale-v2' : 'audit-yesno-v1',
                'audience' => $isExternal ? 'supplier_own' : 'internal',
                'template_mode' => $usesScale ? 'SCALE_0_4_NA' : 'YES_NO_1_5',
                'period_label' => (string) $audit->period_label,
                'direction' => 'higher_is_better',
                'scope' => [
                    'section_count' => count($sections),
                    'scored_sections' => $scoredSections,
                    'overall_avg_pct' => $overallAvg,
                    'low_coverage_count' => count(array_filter($sections, static fn (array $s): bool => $s['is_low_coverage'])),
                ],
            ],
            data: [
                'sections' => $sections,
            ],
        );
    }
}
