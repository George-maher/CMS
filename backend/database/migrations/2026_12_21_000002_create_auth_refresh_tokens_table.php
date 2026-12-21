<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_refresh_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('auth_session_id')
                ->constrained('auth_sessions')
                ->cascadeOnDelete();
            // SHA-256 hex digest of the opaque refresh token. The plaintext
            // token is never stored server-side.
            $table->char('token_hash', 64)->unique();
            $table->timestamp('issued_at');
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 64)->nullable();
            $table->unsignedBigInteger('replaced_by_id')->nullable();
            $table->timestamps();

            $table->index(['auth_session_id', 'revoked_at']);
            $table->index(['expires_at']);
            $table->index(['replaced_by_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_refresh_tokens');
    }
};
