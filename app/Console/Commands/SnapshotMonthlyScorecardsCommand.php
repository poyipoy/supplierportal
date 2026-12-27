<?php

namespace App\Console\Commands;

use App\Data\Scorecard\ScorecardPeriod;
use App\Models\SupplierScorecardSnapshot;
use App\Models\User;
use App\Services\Scorecard\ImportSupplierScorecardService;
use App\Support\Analytics\AnalyticsCacheVersion;
use App\Support\Analytics\AnalyticsMath;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;

class SnapshotMonthlyScorecardsCommand extends Command
{
    protected $signature = 'scorecards:snapshot-monthly
        {--date= : Evaluation date in Y-m-d (Asia/Jakarta), defaults to today}
        {--months=3,6,12 : Comma-separated rolling windows to snapshot}';

    protected $description = 'Capture immutable point-in-time Import Supplier Scorecard snapshots (idempotent, never overwrites existing snapshots).';

    public function handle(ImportSupplierScorecardService $scorecardService): int
    {
        $rawDate = trim((string) ($this->option('date') ?? ''));
        $evalDate = $rawDate !== ''
            ? CarbonImmutable::createFromFormat('!Y-m-d', $rawDate, BusinessTime::tz())
            : BusinessTime::today();

        if ($evalDate === false) {
            $this->error('Invalid --date format. Expected Y-m-d.');

            return self::FAILURE;
        }

        $rawMonths = array_filter(array_map('trim', explode(',', (string) $this->option('months'))));
        $windows = [];
        foreach ($rawMonths as $m) {
            $intVal = (int) $m;
            if (in_array($intVal, ScorecardPeriod::ALLOWED_MONTHS, true)) {
                $windows[] = $intVal;
            }
        }
        $windows = array_values(array_unique($windows ?: ScorecardPeriod::ALLOWED_MONTHS));

        $suppliers = User::importEligible()->with('supplier')->orderBy('id')->get();
        $formulaVersion = (string) config('analytics.scorecard.formula_version', 'scorecard-v2.0');
        $dateString = $evalDate->toDateString();
        $createdCount = 0;
        $skippedCount = 0;

        foreach ($windows as $months) {
            $period = ScorecardPeriod::rolling($months, $evalDate);
            $scorecards = $scorecardService->evaluateMany($suppliers, $period);

            foreach ($scorecards as $sc) {
                $existing = SupplierScorecardSnapshot::query()
                    ->where('supplier_id', $sc->supplierId)
                    ->whereDate('period_end_date', $dateString)
                    ->where('window_months', $months)
                    ->where('formula_version', $formulaVersion)
                    ->exists();

                if ($existing) {
                    $skippedCount++;

                    continue;
                }

                $deliveryDays = [];
                foreach (($sc->kpi('delivery')?->breakdown ?? []) as $poRow) {
                    foreach (($poRow['shipments'] ?? []) as $ship) {
                        if (is_numeric($ship['days'] ?? null)) {
                            $deliveryDays[] = (float) $ship['days'];
                        }
                    }
                }
                $deliveryPct = AnalyticsMath::percentiles($deliveryDays);

                $kpiVal = static fn (string $k): ?float => ($sc->kpi($k)?->isAvailable && $sc->kpi($k)?->rawAverageDisplay !== null)
                    ? (float) $sc->kpi($k)->rawAverageDisplay
                    : null;

                $breakdownSummary = [];
                foreach ($sc->orderedKpis() as $kpi) {
                    $breakdownSummary[$kpi->key] = [
                        'weight' => $kpi->weight,
                        'raw' => ($kpi->isAvailable && $kpi->rawAverageDisplay !== null) ? (float) $kpi->rawAverageDisplay : null,
                        'weighted' => ($kpi->isAvailable && $kpi->weightedScoreDisplay !== null) ? (float) $kpi->weightedScoreDisplay : 0.0,
                        'is_available' => $kpi->isAvailable,
                    ];
                }

                try {
                    SupplierScorecardSnapshot::create([
                        'supplier_id' => $sc->supplierId,
                        'period_end_date' => $dateString,
                        'window_months' => $months,
                        'formula_version' => $formulaVersion,
                        'grade' => $sc->grade,
                        'total_score' => $sc->totalScoreDisplay !== null ? (float) $sc->totalScoreDisplay : null,
                        'price_score' => $kpiVal('price'),
                        'quality_score' => $kpiVal('quality'),
                        'delivery_score' => $kpiVal('delivery'),
                        'quantity_score' => $kpiVal('quantity'),
                        'after_sales_score' => $kpiVal('after_sales'),
                        'legality_score' => $kpiVal('legality'),
                        'median_delivery_days' => $deliveryPct['p50'] ?? null,
                        'evaluated_po_count' => $sc->evaluatedPoCount,
                        'is_normalized' => $sc->isNormalized,
                        'kpi_breakdown_json' => $breakdownSummary,
                        'captured_at' => now(),
                    ]);
                    $createdCount++;
                } catch (UniqueConstraintViolationException) {
                    $skippedCount++;
                }
            }
        }

        if ($createdCount > 0) {
            AnalyticsCacheVersion::bump('scorecard');
        }

        $this->info("Scorecard snapshots for {$dateString}: {$createdCount} created, {$skippedCount} already frozen.");

        return self::SUCCESS;
    }
}
