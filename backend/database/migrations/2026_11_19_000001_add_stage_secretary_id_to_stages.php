<?php

namespace Database\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stages', function (Blueprint $table) {
            $table->foreignId('stage_secretary_id')->nullable()
                ->after('display_order')
                ->references('id')->on('users')->onDelete('SET NULL');
            $table->index('stage_secretary_id', 'stages_stage_secretary_id_idx');
        });
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            Schema::table('stages', function (Blueprint $table) {
                $table->dropForeign(['stage_secretary_id']);
                $table->dropIndex('stages_stage_secretary_id_idx');
                $table->dropColumn('stage_secretary_id');
            });
        } else {
            Schema::table('stages', function (Blueprint $table) {
                $table->dropForeign(['stage_secretary_id']);
                $table->dropIndex('stages_stage_secretary_id_idx');
                $table->dropColumn('stage_secretary_id');
            });
        }
    }
};
