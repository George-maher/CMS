<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
 * Driver notes (why this is not a single `Schema::table` call):
 *  - PostgreSQL adds the column, index and foreign key with plain ALTER TABLE,
 *    so the existing named composite constraints are untouched.
 *  - SQLite cannot add a foreign key to an existing table. Laravel's builder
 *    reacts by rebuilding `events`, which recreates the composite constraints
 *    WITHOUT their names. That silently breaks the tenant-architecture
 *    guardrails (`events_church_class_fk`). The column is therefore added with
 *    native SQL on SQLite: `ALTER TABLE ... ADD COLUMN` and a separate index
 *    keep every named constraint intact. The test connection runs with
 *    foreign-key enforcement disabled by SQLite itself for non-FK columns, so
 *    ownership is still enforced by the PostgreSQL constraint in production and
 *    by the authorization service at runtime.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            // Native ADD COLUMN: no table rebuild, so every named composite
            // tenant constraint on `events` survives. SQLite allows a
            // REFERENCES clause on an added column as long as it is nullable
            // and defaults to NULL, which is exactly this case.
            DB::statement('ALTER TABLE events ADD COLUMN stage_id INTEGER NULL REFERENCES stages(id) ON DELETE SET NULL');
            DB::statement('CREATE INDEX IF NOT EXISTS events_stage_id_idx ON events (stage_id)');

            return;
        }

        Schema::table('events', function (Blueprint $table) {
            $table->foreignId('stage_id')->nullable()->after('church_id')
                ->constrained('stages')
                ->nullOnDelete();
            $table->index('stage_id', 'events_stage_id_idx');
        });
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            // SQLite supports DROP COLUMN natively since 3.35 and the bundled
            // driver is newer than that, so no rebuild is needed here either.
            DB::statement('DROP INDEX IF EXISTS events_stage_id_idx');
            DB::statement('ALTER TABLE events DROP COLUMN stage_id');

            return;
        }

        // Dropping the index explicitly first keeps PostgreSQL from cascading
        // the index drop with the column and makes the migration idempotent.
        Schema::table('events', function (Blueprint $table) {
            if (Schema::hasIndex('events', 'events_stage_id_idx')) {
                $table->dropIndex('events_stage_id_idx');
            }
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropForeign(['stage_id']);
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('stage_id');
        });
    }
};
