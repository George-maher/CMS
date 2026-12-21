<?php

use App\Services\TenantConsistencyService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Makes cross-tenant rows unrepresentable at the database layer.
 *
 * Application code already refuses to persist `church_id = A` together with a
 * resource owned by `church_id = B`, and the HTTP regression tests prove it.
 * But "the application checks" is a convention, not a guarantee: a raw insert,
 * a future code path, a queued job, or a service bug can all still create an
 * inconsistent pair. This migration moves that invariant into PostgreSQL.
 *
 * A composite foreign key is required because a single-column FK can only prove
 * that an id exists *somewhere*. `(church_id, stage_id) -> stages(church_id, id)`
 * proves the stage belongs to that specific church.
 *
 * Two SQL semantics are relied upon deliberately:
 *
 *  - MATCH SIMPLE (the default): the constraint is not evaluated when ANY
 *    referencing column is NULL. Every column here is nullable, so a member with
 *    no class is unaffected. This is why `users.class_id = NULL` still works.
 *  - The parent key must be covered by a UNIQUE constraint, hence the
 *    supporting `UNIQUE(church_id, id)` indexes added below.
 *
 * Driver behaviour:
 *  - PostgreSQL adds the constraints with ALTER TABLE.
 *  - SQLite is the test connection only; production is PostgreSQL.
 */

return new class extends Migration
{
    /**
     * Child table => [parent table, child column, constraint name].
     *
     * Every entry constrains `(child.church_id, child.<column>)` to
     * `(parent.church_id, parent.id)`.
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3: string}>
     */
    private const CONSTRAINTS = [
        ['classes', 'stage_id', 'stages', 'classes_church_stage_fk'],
        ['users', 'stage_id', 'stages', 'users_church_stage_fk'],
        ['users', 'class_id', 'classes', 'users_church_class_fk'],
        ['events', 'class_year_id', 'classes', 'events_church_class_fk'],
        ['event_targets', 'class_id', 'classes', 'event_targets_church_class_fk'],
        ['qr_invites', 'stage_id', 'stages', 'qr_invites_church_stage_fk'],
        ['qr_invites', 'class_id', 'classes', 'qr_invites_church_class_fk'],
    ];

    public function up(): void
    {
        $orphaned = $this->guardAgainstUnreviewedCrossTenantRows();

        foreach (self::CONSTRAINTS as [$child, $childColumn, $parent, $name]) {
            if ($this->foreignKeyExists($child, $name)) {
                continue;
            }

            // NOT VALID, and only when it is actually required.
            //
            // PostgreSQL VALIDATES EXISTING ROWS when a constraint is added.
            // An orphaned row — a child pointing at a stage/class that no
            // longer exists — can never satisfy the composite key, so a plain
            // ADD CONSTRAINT aborts the whole deploy. That was found by the
            // production rehearsal, not by the test suite, because no test
            // database contains an orphan at migration time.
            //
            // When orphans exist we therefore add the constraint NOT VALID:
            // PostgreSQL enforces it on every future INSERT and UPDATE
            // immediately, while leaving the pre-existing bad rows untouched.
            // That is the only option that avoids both unacceptable
            // alternatives — deleting the orphan's data, or refusing to deploy.
            //
            // On a healthy database ($orphaned === 0) the constraint is added
            // fully VALIDATED, so the post-migration check reports a clean
            // state rather than seven warnings.
            //
            // Once orphans are resolved, promote with:
            //   ALTER TABLE <child> VALIDATE CONSTRAINT <name>;
            // `tenant:verify-schema` prints that exact statement per
            // constraint that is still NOT VALID.
            DB::statement(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (church_id, %s) REFERENCES %s (church_id, id)%s',
                $child,
                $name,
                $childColumn,
                $parent,
                $orphaned > 0 ? ' NOT VALID' : '',
            ));
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::CONSTRAINTS) as [$child, , , $name]) {
            if (! $this->foreignKeyExists($child, $name)) {
                continue;
            }

            Schema::table($child, function (Blueprint $blueprint) use ($name): void {
                $blueprint->dropForeign($name);
            });
        }
    }

    /**
     * Refuse to proceed while legacy cross-tenant rows exist.
     *
     * @return int Number of orphaned rows found, which decides whether the
     *             constraints can be added VALIDATED or must be NOT VALID.
     *
     * @throws RuntimeException
     */
    private function guardAgainstUnreviewedCrossTenantRows(): int
    {
        $consistency = new TenantConsistencyService;

        $report = $consistency->inspect();

        $offenders = [];
        $orphaned = 0;

        foreach ($report as $relationship) {
            $orphaned += $relationship['orphaned'];

            if ($relationship['mismatched'] > 0 || $relationship['unowned'] > 0) {
                $offenders[] = sprintf(
                    '  %s.%s (parent %s): %d cross-church, %d without a church',
                    $relationship['child'],
                    $relationship['column'],
                    $relationship['parent'],
                    $relationship['mismatched'],
                    $relationship['unowned']
                );
            }
        }

        if ($offenders !== []) {
            throw new RuntimeException(
                'Cannot apply composite tenant foreign keys while legacy cross-tenant rows exist:'."\n".
                implode("\n", $offenders)."\n".
                'Run `php artisan tenant:audit` to review and `--repair` offending rows.'
            );
        }

        // Orphans are left alone on purpose. The constraints are added
        // NOT VALID so they still apply to every future write, which
        // means pre-existing orphans do not have to block a deploy —
        // and must not be "fixed" by deleting or blanking the row,
        // which is the only tenant information such a row still has.
        if ($orphaned > 0) {
            Log::warning('[tenant] orphaned rows found before applying composite foreign keys', [
                'orphaned_rows' => $orphaned,
                'action' => 'constraints added NOT VALID; promoted later with ALTER TABLE VALIDATE CONSTRAINT',
            ]);
        }

        return $orphaned;
    }

    private function foreignKeyExists(string $table, string $name): bool
    {
        return DB::selectOne(
            'SELECT 1 AS present FROM information_schema.table_constraints
             WHERE constraint_type = ? AND constraint_name = ? AND table_name = ?',
            ['FOREIGN KEY', $name, $table],
        ) !== null;
    }
};
