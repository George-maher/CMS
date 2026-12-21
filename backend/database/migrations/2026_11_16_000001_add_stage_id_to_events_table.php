<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage ownership for events.
 *
 * Events were historically scoped only by their class targets, which made it
 * impossible to state "this event belongs to this stage" without inferring it
 * from a class relationship. Stage Admins and Servants now manage events for
 * their assigned stage, so the owning stage is stored explicitly.
 *
 * The column is intentionally nullable and NOT backfilled:
 *  - existing events must remain byte-for-byte intact, and
 *  - deriving a stage from class targets would silently move ownership.
 *
 * A NULL `stage_id` therefore means "legacy event with no stage": stage-scoped
 * actors never see or manage it, while the existing member-facing rules keep
 * working exactly as before.
 *
 * Driver behaviour:
 *  - PostgreSQL adds the column, index and foreign key with plain ALTER TABLE,
 *    so the existing named composite constraints are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        // PostgreSQL is the only supported database - use Schema::table
        Schema::table('events', function (Blueprint $table) {
            $table->foreignId('stage_id')->nullable()->after('church_id')
                ->constrained('stages')
                ->nullOnDelete();
            $table->index('stage_id', 'events_stage_id_idx');
        });
    }

    public function down(): void
    {
        // Drop the foreign key constraint first, then the column
        // The foreign key was created as `events_stage_id_foreign` by foreignId()
        try {
            Schema::table('events', function (Blueprint $table) {
                $table->dropForeign('events_stage_id_foreign');
            });
        } catch (Exception $e) {
            // Foreign key may not exist; continue to drop column
        }

        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('stage_id');
        });
    }
};
