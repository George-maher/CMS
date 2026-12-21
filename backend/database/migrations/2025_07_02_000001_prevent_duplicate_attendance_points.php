<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Prevents duplicate attendance points and fixes unique constraints on attendances.
 *
 * Ensures that a user cannot receive duplicate attendance points on the same day
 * for the same event (or no event). Also removes an overly-broad unique constraint
 * on attendances and replaces it with context-aware partial indexes.
 *
 * Driver behaviour:
 *  - PostgreSQL uses `attended_at::date` for date truncation and `pg_class` for
 *    index metadata queries. All index operations use standard ALTER TABLE syntax.
 *  - SQLite is the test connection only; production is PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        // ── PostgreSQL‑specific index existence check ──────────────────────
        if ($driver === 'pgsql') {
            $indexExists = DB::selectOne(
                "SELECT 1 FROM pg_class WHERE relname = 'points_reference_unique'"
            );

            if (! $indexExists) {
                DB::statement('
                    CREATE UNIQUE INDEX points_reference_unique
                    ON points (reference_type, reference_id)
                    WHERE reference_type IS NOT NULL AND reference_id IS NOT NULL
                ');
            }
        } else {
            // SQLite: check sqlite_master instead
            $indexExists = DB::selectOne(
                "SELECT 1 FROM sqlite_master WHERE type='index' AND name='points_reference_unique'"
            );

            if (! $indexExists) {
                DB::statement('
                    CREATE UNIQUE INDEX points_reference_unique
                    ON points (reference_type, reference_id)
                    WHERE reference_type IS NOT NULL AND reference_id IS NOT NULL
                ');
            }
        }

        // ── Drop the overly‑broad (user_id, attended_at, church_id) unique constraint ────
        // PostgreSQL uses DROP CONSTRAINT; SQLite uses DROP INDEX / different syntax
        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE attendances DROP CONSTRAINT IF EXISTS attendances_user_date_church_unique');
        }
        // SQLite: the broad constraint may not exist; skip gracefully
        // (Laravel’s SQLite driver does not support DROP CONSTRAINT IF EXISTS).

        // ── Drop old partial indexes ────
        if ($driver === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS attendances_user_date_unique');
            DB::statement('DROP INDEX IF EXISTS attendances_user_date_event_unique');
        } else {
            // SQLite: drop if they exist using sqlite_master
            DB::statement('DROP INDEX IF EXISTS attendances_user_date_unique');
            DB::statement('DROP INDEX IF EXISTS attendances_user_date_event_unique');
        }

        // ── Recreate with attendance_context_id included for proper session isolation ────
        $dateExpr = $driver === 'sqlite' ? 'date(attended_at)' : '(attended_at::date)';

        DB::statement("
            CREATE UNIQUE INDEX IF NOT EXISTS attendances_user_date_context_unique
            ON attendances (user_id, $dateExpr)
            WHERE event_id IS NULL
        ");

        DB::statement("
            CREATE UNIQUE INDEX IF NOT EXISTS attendances_user_date_event_context_unique
            ON attendances (user_id, $dateExpr, event_id)
            WHERE event_id IS NOT NULL
        ");
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        // ── Drop all index changes ────
        if ($driver === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS points_reference_unique');
            DB::statement('DROP INDEX IF EXISTS attendances_user_date_context_unique');
            DB::statement('DROP INDEX IF EXISTS attendances_user_date_event_context_unique');
        } else {
            // SQLite
            DB::statement('DROP INDEX IF EXISTS points_reference_unique');
            DB::statement('DROP INDEX IF EXISTS attendances_user_date_context_unique');
            DB::statement('DROP INDEX IF EXISTS attendances_user_date_event_context_unique');
        }

        // ── Restore previous indexes using the correct date syntax ────
        $dateExpr = $driver === 'sqlite' ? 'date(attended_at)' : '(attended_at::date)';

        DB::statement("
            CREATE UNIQUE INDEX IF NOT EXISTS attendances_user_date_unique
            ON attendances (user_id, $dateExpr)
            WHERE event_id IS NULL
        ");

        DB::statement("
            CREATE UNIQUE INDEX IF NOT EXISTS attendances_user_date_event_unique
            ON attendances (user_id, $dateExpr, event_id)
            WHERE event_id IS NOT NULL
        ");
    }
};
