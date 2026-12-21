<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds attended_date column to attendances and reorganizes unique indexes.
 *
 * Adds a stored `attended_date` column derived from `attended_at`, then replaces
 * the old expression-based unique indexes with ones that use the materialized
 * column. This allows the database to enforce unique attendance per user/day
 * while still supporting the attendance_context scoping.
 *
 * Driver behaviour:
 *  - PostgreSQL uses `attended_at::date` for date truncation and stores the
 *    resulting date in the `attended_date` column.
 *  - SQLite is the test connection only; production is PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. Add attended_date column
        Schema::table('attendances', function (Blueprint $table) {
            $table->date('attended_date')->nullable()->after('attended_at');
        });

        $driver = DB::connection()->getDriverName();

        // 2. Backfill from attended_at
        if ($driver === 'pgsql') {
            DB::statement('UPDATE attendances SET attended_date = attended_at::date');
        } else {
            // SQLite: use date() function instead of ::date cast
            DB::statement('UPDATE attendances SET attended_date = date(attended_at)');
        }

        // 3. Drop old expression-based unique indexes
        DB::statement('DROP INDEX IF EXISTS attendances_user_context_date_unique');
        DB::statement('DROP INDEX IF EXISTS attendances_user_event_date_unique');
        DB::statement('DROP INDEX IF EXISTS attendances_user_date_plain_unique');
        DB::statement('DROP INDEX IF EXISTS attendances_user_date_context_unique');
        DB::statement('DROP INDEX IF EXISTS attendances_user_date_event_context_unique');
        DB::statement('DROP INDEX IF EXISTS attendances_user_date_unique');

        // 4. Create new unique indexes using the attended_date column
        DB::statement('
            CREATE UNIQUE INDEX attendances_user_context_date_unique
            ON attendances (church_id, user_id, attendance_context_id, attended_date)
            WHERE attendance_context_id IS NOT NULL
        ');

        DB::statement('
            CREATE UNIQUE INDEX attendances_user_event_date_unique
            ON attendances (church_id, user_id, event_id, attended_date)
            WHERE event_id IS NOT NULL
        ');

        DB::statement('
            CREATE UNIQUE INDEX attendances_user_date_plain_unique
            ON attendances (church_id, user_id, attended_date)
            WHERE event_id IS NULL AND attendance_context_id IS NULL
        ');
    }

    public function down(): void
    {
        // Drop all new unique indexes
        DB::statement('DROP INDEX IF EXISTS attendances_user_context_date_unique');
        DB::statement('DROP INDEX IF EXISTS attendances_user_event_date_unique');
        DB::statement('DROP INDEX IF EXISTS attendances_user_date_plain_unique');
        DB::statement('DROP INDEX IF EXISTS attendances_user_date_context_unique');
        DB::statement('DROP INDEX IF EXISTS attendances_user_date_event_context_unique');

        // Restore old expression-based indexes using the correct date syntax
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('
                CREATE UNIQUE INDEX attendances_user_context_date_unique
                ON attendances (church_id, user_id, attendance_context_id, attended_at::date)
                WHERE attendance_context_id IS NOT NULL
            ');
            DB::statement('
                CREATE UNIQUE INDEX attendances_user_event_date_unique
                ON attendances (church_id, user_id, event_id, attended_at::date)
                WHERE event_id IS NOT NULL
            ');
            DB::statement('
                CREATE UNIQUE INDEX attendances_user_date_plain_unique
                ON attendances (church_id, user_id, attended_at::date)
                WHERE event_id IS NULL AND attendance_context_id IS NULL
            ');
        } else {
            // SQLite: use date() function
            DB::statement('
                CREATE UNIQUE INDEX attendances_user_context_date_unique
                ON attendances (church_id, user_id, attendance_context_id, date(attended_at))
                WHERE attendance_context_id IS NOT NULL
            ');
            DB::statement('
                CREATE UNIQUE INDEX attendances_user_event_date_unique
                ON attendances (church_id, user_id, event_id, date(attended_at))
                WHERE event_id IS NOT NULL
            ');
            DB::statement('
                CREATE UNIQUE INDEX attendances_user_date_plain_unique
                ON attendances (church_id, user_id, date(attended_at))
                WHERE event_id IS NULL AND attendance_context_id IS NULL
            ');
        }

        // Remove the attended_date column
        Schema::table('attendances', function (Blueprint $table) {
            $table->dropColumn('attended_date');
        });
    }
};
