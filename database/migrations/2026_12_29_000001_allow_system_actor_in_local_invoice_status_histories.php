<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('local_invoice_status_histories', function (Blueprint $table): void {
            $table->unsignedBigInteger('actor_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('local_invoice_status_histories')->whereNull('actor_id')->exists()) {
            throw new RuntimeException('Cannot roll back: local_invoice_status_histories contains events recorded by the system.');
        }

        Schema::table('local_invoice_status_histories', function (Blueprint $table): void {
            $table->unsignedBigInteger('actor_id')->nullable(false)->change();
        });
    }
};
