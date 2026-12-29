<?php

namespace App\Console\Commands;

use App\Models\LocalInvoice;
use App\Services\LocalInvoice\InvoiceExpiryService;
use App\Support\BusinessTime;
use Illuminate\Console\Command;
use Throwable;

class ProcessMissedLocalInvoiceDeliveries extends Command
{
    protected $signature = 'local-invoices:process-missed-deliveries';

    protected $description = 'Record missed physical document deliveries and expire invoices after the second one';

    public function handle(InvoiceExpiryService $expiry): int
    {
        $counts = array_fill_keys([
            InvoiceExpiryService::OUTCOME_MISSED,
            InvoiceExpiryService::OUTCOME_EXPIRED,
            InvoiceExpiryService::OUTCOME_MOVED,
            InvoiceExpiryService::OUTCOME_SKIPPED,
            'failed',
        ], 0);

        LocalInvoice::query()
            ->where('status', LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT)
            ->where('scheduled_physical_delivery_date', '<', BusinessTime::today()->toDateString())
            ->chunkById(100, function ($invoices) use ($expiry, &$counts): void {
                foreach ($invoices as $invoice) {
                    // One invoice that cannot be processed must not hold back the others.
                    try {
                        $counts[$expiry->processPastSchedule($invoice)]++;
                    } catch (Throwable $exception) {
                        report($exception);
                        $counts['failed']++;
                    }
                }
            });

        $this->info(collect($counts)->map(fn (int $count, string $outcome) => "{$outcome}: {$count}")->implode(', '));

        return $counts['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
