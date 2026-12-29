<?php

namespace App\Data\Scorecard;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class ImportSupplierScorecardData
{
    /** @var list<string> */
    public const KPI_ORDER = [
        'quality',
        'quantity',
        'price',
        'delivery',
        'after_sales',
        'legality',
    ];

    /**
     * @param  array<string, KpiScoreResult>  $kpis
     */
    public function __construct(
        public int $supplierId,
        public string $supplierHash,
        public string $supplierName,
        public string $companyName,
        public string $email,
        public ScorecardPeriod $period,
        public int $evaluatedPoCount,
        public array $kpis,
        public int $activeWeightSum,
        public bool $isNormalized,
        public ?string $rawWeightedSumExact,
        public ?string $rawWeightedSumDisplay,
        public ?string $totalScoreExact,
        public ?string $totalScoreDisplay,
        public string $grade,
        public bool $hasSufficientData,
        public CarbonImmutable $evaluatedAt,
    ) {}

    /** Scores only, without the per-PO rows behind them. */
    public function summary(): self
    {
        return new self(...[...get_object_vars($this), 'kpis' => array_map(
            static fn (KpiScoreResult $kpi): KpiScoreResult => $kpi->withoutBreakdown(),
            $this->kpis,
        )]);
    }

    public function kpi(string $key): KpiScoreResult
    {
        if (! isset($this->kpis[$key])) {
            throw new InvalidArgumentException("Unknown scorecard KPI [{$key}].");
        }

        return $this->kpis[$key];
    }

    /**
     * @return list<KpiScoreResult>
     */
    public function orderedKpis(): array
    {
        $ordered = [];
        foreach (self::KPI_ORDER as $key) {
            if (isset($this->kpis[$key])) {
                $ordered[] = $this->kpis[$key];
            }
        }

        return $ordered;
    }

    public function gradeTone(): string
    {
        return match ($this->grade) {
            'A' => 'success',
            'B' => 'warning',
            'C' => 'error',
            default => 'neutral',
        };
    }
}
