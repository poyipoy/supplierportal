<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('messages', 'messages_read_receipts_idx')) {
            Schema::table('messages', function (Blueprint $table): void {
                $table->index(['conversation_id', 'sender_id', 'read_at', 'id'], 'messages_read_receipts_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('messages', 'messages_read_receipts_idx')) {
            Schema::table('messages', function (Blueprint $table): void {
                $table->dropIndex('messages_read_receipts_idx');
            });
        }
    }
};
