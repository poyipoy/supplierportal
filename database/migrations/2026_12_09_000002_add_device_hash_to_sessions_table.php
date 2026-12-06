<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sessions', function (Blueprint $table): void {
            $table->string('device_hash', 64)->nullable()->after('user_id')->index();
            $table->index(['user_id', 'device_hash'], 'sessions_user_device_hash_index');
        });
    }

    public function down(): void
    {
        Schema::table('sessions', function (Blueprint $table): void {
            $table->dropIndex('sessions_user_device_hash_index');
            $table->dropIndex(['device_hash']);
            $table->dropColumn('device_hash');
        });
    }
};
