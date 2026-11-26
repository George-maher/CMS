<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('qr_invites', function (Blueprint $table) {
            // Additive and nullable on purpose: NULL means "legacy invite" and
            // keeps the historical behaviour. No existing row is backfilled to
            // a Stage Admin invitation, so a legacy stage-assigned row can
            // never silently promote an invitee.
            $table->string('purpose', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('qr_invites', function (Blueprint $table) {
            $table->dropColumn('purpose');
        });
    }
};
