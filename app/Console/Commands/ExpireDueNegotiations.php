<?php

namespace App\Console\Commands;

use App\Services\Negotiation\NegotiationExpiryService;
use Illuminate\Console\Command;

class ExpireDueNegotiations extends Command
{
    protected $signature = 'negotiations:expire-due';

    protected $description = 'Persist EXPIRED for negotiation threads whose deadline passed (enforcement does not depend on this)';

    public function handle(NegotiationExpiryService $expiry): int
    {
        $this->info(sprintf('%d negotiation thread(s) expired.', $expiry->expireDue()));

        return self::SUCCESS;
    }
}
