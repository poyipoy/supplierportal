<?php

namespace App\Data\Scorecard;

use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

final readonly class ScorecardPeriod
{
    public const DEFAULT_MONTHS = 12;

    /** @var list<int> */
    public const ALLOWED_MONTHS = [3, 6, 12];

    public function __construct(
        public int $months,
        public CarbonImmutable $startDateWib,
        public CarbonImmutable $endDateWib,
        public CarbonImmutable $startStorage,
        public CarbonImmutable $endExclusiveStorage,
    ) {}

    public static function rolling(int $months = self::DEFAULT_MONTHS, ?CarbonInterface $evaluationDate = null): self
    {
        $resolvedMonths = in_array($months, self::ALLOWED_MONTHS, true) ? $months : self::DEFAULT_MONTHS;
        $endDateWib = $evaluationDate !== null
            ? BusinessTime::toBusiness($evaluationDate)->startOfDay()
            : BusinessTime::today();
        $startDateWib = $endDateWib->subMonthsNoOverflow($resolvedMonths)->startOfDay();
        $endExclusiveWib = $endDateWib->addDay()->startOfDay();

        return new self(
            months: $resolvedMonths,
            startDateWib: $startDateWib,
            endDateWib: $endDateWib,
            startStorage: BusinessTime::toStorage($startDateWib),
            endExclusiveStorage: BusinessTime::toStorage($endExclusiveWib),
        );
    }

    public static function fromInput(mixed $months, ?CarbonInterface $evaluationDate = null): self
    {
        $parsed = is_numeric($months) ? (int) $months : self::DEFAULT_MONTHS;

        return self::rolling($parsed, $evaluationDate);
    }

    public function evaluationDateString(): string
    {
        return $this->endDateWib->toDateString();
    }

    public function startStorageString(): string
    {
        return $this->startStorage->format('Y-m-d H:i:s');
    }

    public function endExclusiveStorageString(): string
    {
        return $this->endExclusiveStorage->format('Y-m-d H:i:s');
    }

    public function containsTimestamp(CarbonInterface|string|null $timestamp): bool
    {
        if ($timestamp === null || $timestamp === '') {
            return false;
        }

        $storage = $timestamp instanceof CarbonInterface
            ? $timestamp
            : CarbonImmutable::parse($timestamp, $this->startStorage->getTimezone());

        return $storage->greaterThanOrEqualTo($this->startStorage)
            && $storage->lessThan($this->endExclusiveStorage);
    }
}
