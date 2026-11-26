<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('qr_invites', function (Blueprint $table) {
            // Additive and nullable: NULL means "legacy/unknown", never
            // "stage assignment". Only unambiguous class-bound servant invites
            // are backfilled below.
            $table->string('servant_assignment', 16)->nullable();
        });

        // Existing servant invites that name a class are unambiguously
        // class-bound. The class membership is the source of truth, so this is
        // a lossless annotation rather than a destructive data change.
        DB::table('qr_invites')
            ->where('type', 'admin_to_servant_invite')
            ->whereNotNull('class_id')
            ->update(['servant_assignment' => 'class']);
    }

    public function down(): void
    {
        Schema::table('qr_invites', function (Blueprint $table) {
            $table->dropColumn('servant_assignment');
        });
    }
};
