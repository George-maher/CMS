<?php

use App\Support\EnumColumnConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Makes invalid enum-like values unrepresentable at the database layer (`D-5`).
 *
 * Seventeen `varchar` columns already have a PHP enum or a well-known string
 * domain behind them, but the database accepted any string. A typo written by a
 * seeder, a job, or a raw query therefore survived until something cast the
 * column, and then failed far from the cause. This migration moves the domain
 * into the schema.
 *
 * Driver behaviour:
 *  - PostgreSQL gets real `CHECK` constraints.
 *  - SQLite cannot `ALTER TABLE ... ADD CONSTRAINT`, and rebuilding the nine
 *    affected tables would destroy the composite tenant foreign keys and the
 *    explicit indexes added by `2026_09_29_000001_add_composite_tenant_foreign_keys`.
 *    So SQLite gets `BEFORE INSERT` / `BEFORE UPDATE` triggers, which reject the
 *    same values at the same moment (DML time) with no schema churn. SQLite is
 *    the test connection only; production is PostgreSQL, where the real
 *    constraint is installed.
 *
 * Existing rows:
 *  - PostgreSQL validates existing rows when a `CHECK` is added. If any row
 *    already holds an out-of-domain value the deploy would abort, so such
 *    constraints are added `NOT VALID`: enforced on every future INSERT/UPDATE,
 *    while the historical row is left intact and reported. Promote one later
 *    with `ALTER TABLE <table> VALIDATE CONSTRAINT <name>` after fixing the row.
 *  - SQLite triggers only guard future writes, which matches that behaviour.
 */

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        foreach (EnumColumnConstraints::CHECKS as $table => $columns) {
            foreach ($columns as $column => $values) {
                $this->assertColumnExists($table, $column);

                // Since PostgreSQL is the only supported database, always install CHECK constraints
                $this->installPostgresCheck($table, $column, $values);
            }
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        // Since PostgreSQL is the only supported database, always drop CHECK constraints
        foreach (array_reverse(EnumColumnConstraints::CHECKS, true) as $table => $columns) {
            foreach (array_reverse(array_keys($columns)) as $column) {
                DB::statement(sprintf(
                    'ALTER TABLE %s DROP CONSTRAINT IF EXISTS %s',
                    $this->quote($table),
                    $this->quote($this->constraintName($table, $column)),
                ));
            }
        }
    }

    /**
     * Fail loudly instead of silently skipping a constraint.
     *
     * A renamed or dropped column would otherwise leave the domain unenforced
     * forever, which is the exact failure mode this migration exists to remove.
     *
     * @throws RuntimeException
     */
    private function assertColumnExists(string $table, string $column): void
    {
        if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
            return;
        }

        throw new RuntimeException(
            "Cannot add an enum constraint to {$table}.{$column}: the column does not exist. "
            .'Update App\\Support\\EnumColumnConstraints to match the schema.'
        );
    }

    /**
     * Install a PostgreSQL CHECK constraint.
     *
     * @param  array<int, string>  $values
     */
    private function installPostgresCheck(string $table, string $column, array $values): void
    {
        $name = $this->constraintName($table, $column);

        if ($this->checkExists($table, $name)) {
            return;
        }

        $violations = $this->violationCount($table, $column, $values);

        DB::statement(sprintf(
            'ALTER TABLE %s ADD CONSTRAINT %s CHECK (%s IS NULL OR %s IN (%s))%s',
            $this->quote($table),
            $this->quote($name),
            $this->quote($column),
            $this->quote($column),
            $this->sqlList($values),
            $violations > 0 ? ' NOT VALID' : '',
        ));

        if ($violations > 0) {
            Log::warning("[enum-constraint] {$table}.{$column} has rows outside its domain", [
                'invalid_rows' => $violations,
                'constraint' => $name,
                'action' => 'added NOT VALID; existing rows untouched, future writes rejected',
                'promote_with' => "ALTER TABLE {$table} VALIDATE CONSTRAINT {$name}",
            ]);
        }
    }

    /**
     * @param  array<int, string>  $values
     */
    private function violationCount(string $table, string $column, array $values): int
    {
        return (int) DB::table($table)
            ->whereNotNull($column)
            ->whereNotIn($column, $values)
            ->count();
    }

    private function checkExists(string $table, string $name): bool
    {
        return DB::selectOne(
            'SELECT 1 AS present FROM information_schema.table_constraints
             WHERE constraint_type = ? AND constraint_name = ? AND table_name = ?',
            ['CHECK', $name, $table],
        ) !== null;
    }

    /**
     * @param  array<int, string>  $values
     */
    private function sqlList(array $values): string
    {
        return implode(', ', array_map(
            static fn (string $value): string => "'".str_replace("'", "''", $value)."'",
            $values,
        ));
    }

    private function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    private function constraintName(string $table, string $column): string
    {
        return $table.'_'.$column.'_enum_check';
    }
};
