<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('local_invoice_payment_transfers', function (Blueprint $table) {
            $table->string('transfer_reference', 100)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('local_invoice_payment_transfers')
            ->whereNull('transfer_reference')
            ->update(['transfer_reference' => '']);

        Schema::table('local_invoice_payment_transfers', function (Blueprint $table) {
            $table->string('transfer_reference', 100)->nullable(false)->change();
        });
    }
};

