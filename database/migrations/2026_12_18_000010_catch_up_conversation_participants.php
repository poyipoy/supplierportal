<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $backfill = require __DIR__.'/2026_12_17_000006_backfill_conversation_participants.php';
        $backfill->up();
    }

    public function down(): void {}
};
