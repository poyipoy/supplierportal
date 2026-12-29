<?php

namespace App\Data\Scorecard;

use App\Services\Scorecard\ScorecardMath;

final readonly class KpiScoreResult
{
    /**
     * @param  list<array<string, mixed>>  $breakdown
     */
    public function __construct(
        public string $key,
        public int $weight,
        public ?string $rawAverageExact,
        public ?string $rawAverageDisplay,
        public ?string $weightedScoreExact,
        public ?string $weightedScoreDisplay,
        public int $sampleCount,
        public int $excludedCount,
        public bool $isAvailable,
        public array $breakdown = [],
    ) {}

    public function withoutBreakdown(): self
    {
        return new self(...[...get_object_vars($this), 'breakdown' => []]);
    }

    /**
     * @param  list<array<string, mixed>>  $breakdown
     */
    public static function available(
        string $key,
        int $weight,
        string $rawAverageExact,
        int $sampleCount,
        int $excludedCount = 0,
        array $breakdown = [],
    ): self {
        $weightedExact = ScorecardMath::div(
            ScorecardMath::mul($rawAverageExact, (string) $weight),
            '100',
        );

        return new self(
            key: $key,
            weight: $weight,
            rawAverageExact: $rawAverageExact,
            rawAverageDisplay: ScorecardMath::roundDisplay($rawAverageExact),
            weightedScoreExact: $weightedExact,
            weightedScoreDisplay: ScorecardMath::roundDisplay($weightedExact),
            sampleCount: $sampleCount,
            excludedCount: $excludedCount,
            isAvailable: true,
            breakdown: $breakdown,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $breakdown
     */
    public static function unavailable(
        string $key,
        int $weight,
        int $excludedCount = 0,
        array $breakdown = [],
    ): self {
        return new self(
            key: $key,
            weight: $weight,
            rawAverageExact: null,
            rawAverageDisplay: null,
            weightedScoreExact: null,
            weightedScoreDisplay: null,
            sampleCount: 0,
            excludedCount: $excludedCount,
            isAvailable: false,
            breakdown: $breakdown,
        );
    }
}
