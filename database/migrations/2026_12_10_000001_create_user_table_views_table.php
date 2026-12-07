<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_table_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('table_key', 80);
            $table->string('scope', 16)->default('personal');
            $table->string('audience', 40)->nullable();
            $table->string('name', 80);
            $table->boolean('is_default')->default(false);
            $table->json('state');
            $table->timestamps();

            $table->unique(['user_id', 'table_key', 'name'], 'user_table_views_owner_table_name_unique');
            $table->index(['table_key', 'scope', 'audience'], 'user_table_views_table_scope_audience_idx');
            $table->index(['user_id', 'table_key', 'is_default'], 'user_table_views_owner_table_default_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_table_views');
    }
};
