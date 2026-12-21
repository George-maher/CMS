<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds stage scope to users and enforces church-scoped uniqueness on stages.
 *
 * Each user belongs to a class, and each class belongs to a stage. This migration
 * adds a `scope` column to users to explicitly track the organizational scope
 * (church, class, or self), and a `stage_id` column to directly associate users
 * with their stage. It also enforces a unique constraint on `(church_id, name)`
 * for the stages table so that no two stages within the same church share a name.
 *
 * Driver behaviour:
 *  - PostgreSQL uses Schema::table for the unique index and standard column operations.
 *  - SQLite is the test connection only; production is PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Add scope column to users
        Schema::table('users', function (Blueprint $table) {
            $table->string('scope', 20)->default('self')->after('role')->index();
        });

        // Add stage_id column to users
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('stage_id')->nullable()->after('class_id')
                ->constrained('stages')
                ->cascadeOnUpdate()
                ->nullOnDelete();
        });

        // Backfill organizational scope from the current role
        DB::table('users')->whereIn('role', ['admin', 'assistant_admin'])->update(['scope' => 'church']);
        DB::table('users')->where('role', 'servant')->update(['scope' => 'class']);
        DB::table('users')->where('role', 'member')->update(['scope' => 'self']);

        // Enforce unique constraint on (church_id, name) for stages
        // PostgreSQL: use Schema::table to add the unique constraint
        Schema::table('stages', function (Blueprint $table) {
            $table->unique(['church_id', 'name'], 'stages_church_id_name_unique');
        });
    }

    public function down(): void
    {
        // Remove the unique index from stages
        Schema::table('stages', function (Blueprint $table) {
            $table->dropUnique('stages_church_id_name_unique');
        });

        // Remove stage_id and scope from users
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['stage_id']);
            $table->dropColumn('stage_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_scope_index');
            $table->dropColumn('scope');
        });
    }
};
