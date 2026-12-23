<?php

namespace App\Console\Commands;

use App\Services\Negotiation\NegotiationMetricsService;
use App\Support\BusinessTime;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * NEG-31 negotiation metrics per business month (read-only). Default period: the current business
 * month and the two before it.
 */
class NegotiationMetricsCommand extends Command
{
    protected $signature = 'negotiations:metrics
        {--from= : First business date (Y-m-d), default first day two months ago}
        {--to= : Last business date (Y-m-d), default today}
        {--json : Emit machine-readable JSON}';

    protected $description = 'Report negotiation cycle, rounds, turn time, amount change, expiry and award metrics per business month (read-only)';

    public function handle(NegotiationMetricsService $metrics): int
    {
        $today = BusinessTime::today();
        $from = (string) ($this->option('from') ?: $today->subMonthsNoOverflow(2)->startOfMonth()->toDateString());
        $to = (string) ($this->option('to') ?: $today->toDateString());

        try {
            $report = $metrics->report($from, $to);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info("Negotiation metrics {$report['from']} .. {$report['to']} ({$report['timezone']}), hours as median / p90.");
        $hours = fn (array $h): string => $h['count'] === 0 ? '-' : "{$h['median']} / {$h['p90']} (n={$h['count']})";
        $rows = [];
        foreach ($report['months'] as $month => $m) {
            $amounts = collect($m['amount_change'])
                ->map(fn (array $a, string $currency): string => "{$currency} {$a['change']} ({$a['change_percent']}%, n={$a['threads']})")
                ->implode('; ');
            $rows[] = [
                $month,
                $m['agreed_threads'],
                $m['baseline_threads_excluded'],
                $hours($m['cycle_hours']),
                $m['rounds']['count'] === 0 ? '-' : "{$m['rounds']['median']} / {$m['rounds']['p90']}",
                $hours($m['turn_hours']['BUYER']),
                $hours($m['turn_hours']['SUPPLIER']),
                $hours($m['turn_hours']['APPROVER']),
                $amounts === '' ? '-' : $amounts,
                $m['amount_change_excluded_currency'],
                $m['expired'],
                $m['awarded_without_agreed'],
            ];
        }
        $this->table(
            ['Month', 'Agreed', 'Baseline excl.', 'Cycle h', 'Rounds', 'Buyer turn h', 'Supplier turn h', 'Approver turn h', 'Amount change', 'Currency excl.', 'Expired', 'Award w/o AGREED'],
            $rows,
        );

        return self::SUCCESS;
    }
}
