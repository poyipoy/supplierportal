<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('avatar_path', 255)->nullable()->after('email');
            $table->foreignId('avatar_file_inspection_id')
                ->nullable()
                ->after('avatar_path')
                ->constrained('file_inspections')
                ->nullOnDelete();
            $table->timestamp('avatar_updated_at')->nullable()->after('avatar_file_inspection_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('avatar_file_inspection_id');
            $table->dropColumn(['avatar_path', 'avatar_updated_at']);
        });
    }
};
