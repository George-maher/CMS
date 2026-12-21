<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the class-secretary assignment to `classes`.
 *
 * A single nullable foreign key is used deliberately instead of a pivot or a
 * `class_responsibilities` table:
 *
 *  - one column per class can physically hold only one secretary, so "at most
 *    one active class secretary" is a schema invariant rather than a rule that
 *    every future write path has to remember;
 *  - `NULL` means "no secretary", which is the safe default for every existing
 *    class, so this migration is purely additive and needs no backfill;
 *  - deleting the user clears the assignment instead of leaving a dangling id.
 *
 * The reverse direction (which class does this user lead?) is served by the
 * `Classe::secretary()` relation and `User::secretaryClasses()`.
 *
 * Driver behaviour:
 *  - PostgreSQL uses Laravel's foreign key + index definition.
 *  - SQLite is the test connection only; production is PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        // PostgreSQL is the only supported database - use Schema::table
        Schema::table('classes', function (Blueprint $table) {
            $table->foreignId('class_secretary_id')->nullable()->after('stage_id')
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->index('class_secretary_id', 'classes_class_secretary_id_idx');
        });
    }

    public function down(): void
    {
        // PostgreSQL is the only supported database
        Schema::table('classes', function (Blueprint $table) {
            $table->dropIndex('classes_class_secretary_id_idx');
            $table->dropForeign(['class_secretary_id']);
        });

        Schema::table('classes', function (Blueprint $table) {
            $table->dropColumn('class_secretary_id');
        });
    }
};
