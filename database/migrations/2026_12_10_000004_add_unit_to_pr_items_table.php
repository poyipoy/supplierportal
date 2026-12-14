<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pr_items', 'unit')) {
            Schema::table('pr_items', function (Blueprint $table) {
                $table->string('unit', 10)->default('pcs')->after('quantity');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pr_items', 'unit')) {
            Schema::table('pr_items', function (Blueprint $table) {
                $table->dropColumn('unit');
            });
        }
    }
};
