<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_reconnect_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('session_id', 255)->index();
            $table->string('device_hash', 64)->nullable()->index();
            $table->unsignedInteger('auth_session_version');
            $table->boolean('sso_authenticated')->default(false);
            $table->timestamp('issued_at');
            $table->timestamp('expires_at')->index();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable()->index();
            $table->string('revoked_reason', 64)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'session_id']);
            $table->index(['user_id', 'device_hash']);
            $table->index(['user_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_reconnect_grants');
    }
};
