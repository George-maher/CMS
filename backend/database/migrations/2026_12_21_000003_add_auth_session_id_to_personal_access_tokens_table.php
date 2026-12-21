<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('auth_session_id')->nullable();
            $table->index('auth_session_id');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(
                'ALTER TABLE personal_access_tokens '
                .'ADD CONSTRAINT personal_access_tokens_auth_session_id_foreign '
                .'FOREIGN KEY (auth_session_id) REFERENCES auth_sessions(id) ON DELETE SET NULL'
            );
        }

        // Existing Sanctum tokens were long-lived and have no expires_at.
        // Give them a bounded grace window instead of invalidating every
        // production session at deploy time or leaving them valid forever.
        $graceMinutes = max(1, (int) config('auth_tokens.legacy_token_grace_minutes', 1440));
        $expiresAt = now()->addMinutes($graceMinutes);

        DB::table('personal_access_tokens')
            ->whereNull('expires_at')
            ->update(['expires_at' => $expiresAt]);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(
                'ALTER TABLE personal_access_tokens '
                .'DROP CONSTRAINT IF EXISTS personal_access_tokens_auth_session_id_foreign'
            );
        }

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropIndex(['auth_session_id']);
            $table->dropColumn('auth_session_id');
        });
    }
};
