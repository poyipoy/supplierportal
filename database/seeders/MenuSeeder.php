<?php

namespace Database\Seeders;

use App\Services\MenuAccess\MenuRegistrySyncService;
use Illuminate\Database\Seeder;

class MenuSeeder extends Seeder
{
    public function run(): void
    {
        app(MenuRegistrySyncService::class)->sync();
    }
}
