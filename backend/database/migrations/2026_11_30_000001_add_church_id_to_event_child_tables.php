<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Give the event child tables their own tenant column.
 *
 * Until now these tables could only be tenant-scoped by joining `events`, so
 * `EventRegistration::find($id)` / `EventPayment::find($id)` were cross-tenant
 * by construction and isolation depended on every caller remembering to start
 * from a scoped `Event`. A `church_id` column lets the models carry
 * `BelongsToChurch` and makes the scope apply to every query, including eager
 * loads and direct key lookups.
 *
 * Order matters: parents are backfilled before the children that derive from
 * them, and children that reference a registration resolve through
 * `event_registrations.church_id` rather than re-joining `events`.
 *
 * The nullable -> backfill -> NOT NULL sequence is the same pattern already
 * used by 2025_07_08_000001_add_church_id_to_event_views.php and works on both
 * PostgreSQL and SQLite.
 */
return new class extends Migration
{
    /**
     * Child table => the parent table and column its church_id derives from.
     *
     * Parents are backfilled before the children that derive from them, so
     * `event_registrations` and `event_rooms` are complete before
     * `event_payments`, `event_room_cells`, `event_accommodations` and
     * `event_bus_sheets` read from them.
     *
     * @return array<string, array{parent: string, foreign: string}>
     */
    private function sources(): array
    {
        return [
            'event_sessions' => ['parent' => 'events', 'foreign' => 'event_id'],
            'event_speakers' => ['parent' => 'events', 'foreign' => 'event_id'],
            'event_buses' => ['parent' => 'events', 'foreign' => 'event_id'],
            'event_registrations' => ['parent' => 'events', 'foreign' => 'event_id'],
            'event_rooms' => ['parent' => 'events', 'foreign' => 'event_id'],
            'event_payments' => ['parent' => 'event_registrations', 'foreign' => 'registration_id'],
            'event_room_cells' => ['parent' => 'event_rooms', 'foreign' => 'room_id'],
            'event_accommodations' => ['parent' => 'event_registrations', 'foreign' => 'registration_id'],
            'event_bus_sheets' => ['parent' => 'event_registrations', 'foreign' => 'registration_id'],
        ];
    }

    public function up(): void
    {
        foreach (array_keys($this->sources()) as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->foreignId('church_id')->after('id')->nullable()
                    ->constrained()->cascadeOnDelete();
            });
        }

        foreach ($this->sources() as $table => $source) {
            DB::statement(sprintf(
                'UPDATE %1$s SET church_id = (SELECT church_id FROM %2$s WHERE %2$s.id = %1$s.%3$s)',
                $table,
                $source['parent'],
                $source['foreign']
            ));
        }

        foreach (array_keys($this->sources()) as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->foreignId('church_id')->nullable(false)->change();
            });

            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->index('church_id', $table.'_church_id_index');
            });
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->sources()) as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->dropIndex($table.'_church_id_index');
                $blueprint->dropForeign(['church_id']);
                $blueprint->dropColumn('church_id');
            });
        }
    }
};
