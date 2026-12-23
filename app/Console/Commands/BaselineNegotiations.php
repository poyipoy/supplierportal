<?php

namespace App\Console\Commands;

use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Services\Negotiation\OfferVersionRecorder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BaselineNegotiations extends Command
{
    protected $signature = 'negotiations:baseline {--execute : Create the initial negotiation snapshots}';

    protected $description = 'Capture the active commercial state of legacy quotations without negotiation threads';

    public function handle(OfferVersionRecorder $recorder): int
    {
        $candidates = Quotation::query()->where('status', '<>', Quotation::STATUS_DRAFT)
            ->whereDoesntHave('negotiationThread');

        if (! $this->option('execute')) {
            $this->info(sprintf('Dry run: %d quotation(s) need an initial snapshot.', $candidates->count()));

            return self::SUCCESS;
        }

        $created = 0;
        foreach ($candidates->select(['id', 'pr_id'])->lazyById() as $candidate) {
            $created += (int) DB::transaction(function () use ($candidate, $recorder): bool {
                $pr = PurchaseRequisition::withTrashed()->whereKey($candidate->pr_id)->lockForUpdate()->firstOrFail();
                PrItem::where('pr_id', $pr->id)->orderBy('id')->lockForUpdate()->get(['id']);
                $quotation = Quotation::whereKey($candidate->id)
                    ->where('pr_id', $pr->id)->lockForUpdate()->first();

                if ($quotation === null || $quotation->isDraft() || $quotation->negotiationThread()->lockForUpdate()->first() !== null) {
                    return false;
                }

                $recorder->baselineForLockedQuotation($quotation);

                return true;
            }, 3);
        }
        $this->info(sprintf('Created %d initial snapshot(s).', $created));

        return self::SUCCESS;
    }
}
