<?php

namespace App\Services\Negotiation;

use App\Support\BusinessTime;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * NEG-31 negotiation metrics per business month (read-only; SELECT statements only).
 *
 * - Cycle: first offer version → deal_agreed, for threads agreed in the month. Baseline threads
 *   (v1 kind `baseline`, backfilled from an existing quotation) have no real start and are counted
 *   in `baseline_threads_excluded` instead of the cycle, round and amount metrics.
 * - Rounds: SUPPLIER versions other than `baseline` of the same agreed threads.
 * - Turn hours per side from the audit chain: an event that hands the turn to a side starts it, the
 *   next turn-changing or terminal event ends it (as the state engine resets turn_started_at). Turns
 *   are attributed to the month in which they end; open turns are not counted. `baseline_created`
 *   starts no timed turn.
 * - Amount change: first version total vs agreed version total, only when both use one currency;
 *   totals are grouped per currency (never summed across currencies).
 * - Expired: offer_expired events. Awarded without AGREED: threads not AGREED whose quotation has an
 *   award or PO, counted once in the month of the earliest award/PO; never treated as unfinished.
 * Median and p90 use linear interpolation (PERCENTILE.INC), reported in hours with two decimals.
 */
class NegotiationMetricsService
{
    /** Event that hands the turn to a side (null = terminal: the thread waits on nobody). */
    private const TURN_AFTER = [
        'offer_submitted' => 'BUYER',
        'counter_accepted' => 'BUYER',
        'offer_held' => 'BUYER',
        'approval_returned' => 'BUYER',
        'approval_withdrawn' => 'BUYER',
        'counter_sent' => 'SUPPLIER',
        'counter_replaced' => 'SUPPLIER',
        'revision_requested' => 'SUPPLIER',
        'approval_requested' => 'APPROVER',
        'deal_agreed' => null,
        'deal_rejected' => null,
        'offer_expired' => null,
    ];

    private const SIDES = ['BUYER', 'SUPPLIER', 'APPROVER'];

    /** Scale of negotiation_offer_versions.total_amount (decimal 20,4). */
    private const AMOUNT_SCALE = 4;

    /**
     * @return array{from: string, to: string, timezone: string, months: array<string, array<string, mixed>>}
     */
    public function report(string $from, string $to): array
    {
        $start = $this->date($from);
        $end = $this->date($to)->endOfDay();
        if ($start->greaterThan($end)) {
            throw new InvalidArgumentException('--from must not be after --to.');
        }
        $range = [BusinessTime::toStorage($start)->format('Y-m-d H:i:s'), BusinessTime::toStorage($end)->format('Y-m-d H:i:s')];

        $months = [];
        for ($month = $start->startOfMonth(); $month->lessThanOrEqualTo($end); $month = $month->addMonth()) {
            $months[$month->format('Y-m')] = ['cycle' => [], 'rounds' => [], 'turns' => array_fill_keys(self::SIDES, []), 'amounts' => [], 'excluded_currency' => 0, 'baseline' => 0, 'agreed' => 0, 'expired' => 0, 'awarded' => 0];
        }

        $this->collectAgreements($range, $months);
        $this->collectTurns($range, $months);
        foreach (DB::table('negotiation_audit_events')->where('event', 'offer_expired')->whereBetween('occurred_at', $range)->pluck('occurred_at') as $at) {
            $months[$this->month($at)]['expired']++;
        }
        $this->collectAwardsWithoutAgreement($start, $end, $months);

        return [
            'from' => $from,
            'to' => $to,
            'timezone' => BusinessTime::tz(),
            'months' => array_map(fn (array $m): array => $this->summarize($m), $months),
        ];
    }

    private function date(string $value): CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || BusinessTime::parseDate($value)->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException("Invalid date [{$value}]; use Y-m-d.");
        }

        return BusinessTime::parseDate($value);
    }

    private function collectAgreements(array $range, array &$months): void
    {
        $agreed = DB::table('negotiation_audit_events as e')
            ->join('negotiation_threads as t', 't.id', '=', 'e.negotiation_thread_id')
            ->where('e.event', 'deal_agreed')
            ->whereBetween('e.occurred_at', $range)
            ->orderBy('e.id')
            ->get(['t.id', 't.current_offer_version', 't.agreed_offer_version', 'e.occurred_at']);

        foreach ($agreed->chunk(500) as $chunk) {
            $versions = DB::table('negotiation_offer_versions')
                ->whereIn('negotiation_thread_id', $chunk->pluck('id'))
                ->orderBy('offer_version')
                ->get(['negotiation_thread_id', 'offer_version', 'party', 'kind', 'currency', 'total_amount', 'created_at'])
                ->groupBy('negotiation_thread_id');

            foreach ($chunk as $row) {
                $month = $this->month($row->occurred_at);
                $threadVersions = $versions->get($row->id, collect());
                $first = $threadVersions->firstWhere('offer_version', 1);
                if ($first === null || $first->kind === 'baseline') {
                    $months[$month]['baseline']++;

                    continue;
                }

                $months[$month]['agreed']++;
                $months[$month]['cycle'][] = $this->seconds($first->created_at, $row->occurred_at);
                $months[$month]['rounds'][] = $threadVersions->where('party', 'SUPPLIER')->where('kind', '!=', 'baseline')->count();

                $agreedVersion = $threadVersions->firstWhere('offer_version', $row->agreed_offer_version ?? $row->current_offer_version);
                if ($agreedVersion === null || $agreedVersion->currency !== $first->currency) {
                    $months[$month]['excluded_currency']++;

                    continue;
                }
                $bucket = $months[$month]['amounts'][$first->currency] ?? ['threads' => 0, 'first' => Money::zero(self::AMOUNT_SCALE), 'agreed' => Money::zero(self::AMOUNT_SCALE)];
                $bucket['threads']++;
                $bucket['first'] = Money::add($bucket['first'], $first->total_amount, self::AMOUNT_SCALE);
                $bucket['agreed'] = Money::add($bucket['agreed'], $agreedVersion->total_amount, self::AMOUNT_SCALE);
                $months[$month]['amounts'][$first->currency] = $bucket;
            }
        }
    }

    private function collectTurns(array $range, array &$months): void
    {
        DB::table('negotiation_audit_events')
            ->select('negotiation_thread_id')
            ->whereBetween('occurred_at', $range)
            ->distinct()
            ->orderBy('negotiation_thread_id')
            ->chunk(500, function ($threads) use ($range, &$months): void {
                $events = DB::table('negotiation_audit_events')
                    ->whereIn('negotiation_thread_id', $threads->pluck('negotiation_thread_id'))
                    ->where('occurred_at', '<=', $range[1])
                    ->orderBy('negotiation_thread_id')
                    ->orderBy('seq')
                    ->get(['negotiation_thread_id', 'event', 'occurred_at'])
                    ->groupBy('negotiation_thread_id');

                foreach ($events as $threadEvents) {
                    $turn = null;
                    foreach ($threadEvents as $event) {
                        if ($event->event === 'baseline_created') {
                            $turn = null;

                            continue;
                        }
                        if (! array_key_exists($event->event, self::TURN_AFTER)) {
                            continue;
                        }
                        if ($turn !== null && $event->occurred_at >= $range[0]) {
                            $months[$this->month($event->occurred_at)]['turns'][$turn['side']][] = $this->seconds($turn['at'], $event->occurred_at);
                        }
                        $side = self::TURN_AFTER[$event->event];
                        $turn = $side === null ? null : ['side' => $side, 'at' => $event->occurred_at];
                    }
                }
            });
    }

    private function collectAwardsWithoutAgreement(CarbonImmutable $start, CarbonImmutable $end, array &$months): void
    {
        $open = fn () => DB::table('negotiation_threads as t')->where('t.status', '!=', 'AGREED')->groupBy('t.id');
        $byQuotation = $open()->join('pr_item_awards as a', 'a.quotation_id', '=', 't.quotation_id')
            ->selectRaw('t.id as thread_id, MIN(a.awarded_at) as at');
        $byItem = $open()->join('quotation_items as qi', 'qi.quotation_id', '=', 't.quotation_id')
            ->join('pr_item_awards as a', 'a.quotation_item_id', '=', 'qi.id')
            ->selectRaw('t.id as thread_id, MIN(a.awarded_at) as at');
        $byOrder = $open()->join('po_quotations as pq', 'pq.quotation_id', '=', 't.quotation_id')
            ->join('purchase_orders as po', 'po.id', '=', 'pq.po_id')
            ->selectRaw('t.id as thread_id, MIN(po.created_at) as at');

        $earliest = [];
        foreach ($byQuotation->unionAll($byItem)->unionAll($byOrder)->get() as $row) {
            if ($row->at !== null && (! isset($earliest[$row->thread_id]) || $row->at < $earliest[$row->thread_id])) {
                $earliest[$row->thread_id] = $row->at;
            }
        }
        foreach ($earliest as $at) {
            $business = BusinessTime::toBusiness($at);
            if ($business->betweenIncluded($start, $end)) {
                $months[$business->format('Y-m')]['awarded']++;
            }
        }
    }

    /** @return array<string, mixed> */
    private function summarize(array $m): array
    {
        $turns = [];
        foreach (self::SIDES as $side) {
            $turns[$side] = $this->hours($m['turns'][$side]);
        }
        $amounts = [];
        ksort($m['amounts']);
        foreach ($m['amounts'] as $currency => $bucket) {
            $change = Money::subtract($bucket['agreed'], $bucket['first'], self::AMOUNT_SCALE);
            $amounts[$currency] = [
                'threads' => $bucket['threads'],
                'first_total' => $bucket['first'],
                'agreed_total' => $bucket['agreed'],
                'change' => $change,
                'change_percent' => Money::compare($bucket['first'], '0', self::AMOUNT_SCALE) === 0
                    ? null
                    : Money::normalize(bcdiv(bcmul($change, '100', 8), $bucket['first'], 8), 2),
            ];
        }
        $rounds = $this->percentiles($m['rounds']);

        return [
            'agreed_threads' => $m['agreed'],
            'baseline_threads_excluded' => $m['baseline'],
            'cycle_hours' => $this->hours($m['cycle']),
            'rounds' => [
                'count' => count($m['rounds']),
                'median' => $rounds['median'] === null ? null : round($rounds['median'], 2),
                'p90' => $rounds['p90'] === null ? null : round($rounds['p90'], 2),
                'total' => array_sum($m['rounds']),
            ],
            'turn_hours' => $turns,
            'amount_change' => $amounts,
            'amount_change_excluded_currency' => $m['excluded_currency'],
            'expired' => $m['expired'],
            'awarded_without_agreed' => $m['awarded'],
        ];
    }

    /** @param  list<int>  $seconds */
    private function hours(array $seconds): array
    {
        $p = $this->percentiles($seconds);

        return [
            'count' => count($seconds),
            'median' => $p['median'] === null ? null : round($p['median'] / 3600, 2),
            'p90' => $p['p90'] === null ? null : round($p['p90'] / 3600, 2),
        ];
    }

    /**
     * @param  list<int|float>  $values
     * @return array{median: ?float, p90: ?float}
     */
    private function percentiles(array $values): array
    {
        if ($values === []) {
            return ['median' => null, 'p90' => null];
        }
        sort($values);
        $at = function (float $p) use ($values): float {
            $rank = $p * (count($values) - 1);
            $low = (int) floor($rank);
            $high = min($low + 1, count($values) - 1);

            return (float) $values[$low] + ($rank - $low) * ((float) $values[$high] - (float) $values[$low]);
        };

        return ['median' => $at(0.5), 'p90' => $at(0.9)];
    }

    private function month(string $storedUtc): string
    {
        return BusinessTime::toBusiness($storedUtc)->format('Y-m');
    }

    private function seconds(string $fromUtc, string $toUtc): int
    {
        return max(0, CarbonImmutable::parse($toUtc, 'UTC')->getTimestamp() - CarbonImmutable::parse($fromUtc, 'UTC')->getTimestamp());
    }
}
