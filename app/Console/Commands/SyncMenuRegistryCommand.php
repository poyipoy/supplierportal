<?php

namespace App\Console\Commands;

use App\Services\MenuAccess\MenuRegistrySyncService;
use Illuminate\Console\Command;

class SyncMenuRegistryCommand extends Command
{
    protected $signature = 'menu:sync';

    protected $description = 'Idempotently synchronize the centralized menu registry and baseline role permissions.';

    public function handle(MenuRegistrySyncService $syncService): int
    {
        $stats = $syncService->sync();

        $this->info(sprintf(
            'Menu registry synchronized: %d created, %d updated, %d deactivated, %d baseline permissions seeded.',
            $stats['created'],
            $stats['updated'],
            $stats['deactivated'],
            $stats['permissions_seeded'],
        ));

        return self::SUCCESS;
    }
}
