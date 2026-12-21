<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Make the two assistant roles representable in `users.role`.
 *
 * `users.role` was created as `varchar(20)` (`2025_01_01_000002`) and its
 * domain was frozen to the seven legacy values by
 * `2026_12_01_000001_add_enum_check_constraints`. The new
 * `assistant_general_secretary` value is 26 characters long, so before this
 * migration **no** Phase 1 assistant role could be persisted at all: the write
 * failed at the column length or at `users_role_enum_check`.
 *
 * Driver behaviour mirrors `2026_12_01_000001`: PostgreSQL owns the real
 * constraint (production and the test connection), SQLite is not supported for
 * the enum-check layer and is a no-op here. SQLite does not enforce `varchar`
 * lengths, so nothing is lost on that driver.
 *
 * `down()` narrows the column back to 20 characters. PostgreSQL refuses the
 * narrowing while a row still holds `assistant_general_secretary`, which is the
 * correct outcome: silently truncating a role would corrupt authorization. The
 * reversed rows must be converted explicitly before a rollback.
 */
return new class extends Migration
{
    /**
     * Must stay in sync with `App\Support\EnumColumnConstraints::CHECKS`.
     *
     * @var array<int, string>
     */
    private const ROLES = [
        'platform_admin',
        'admin',
        'assistant_general_secretary',
        'assistant_stage_admin',
        'assistant_admin',
        'stage_admin',
        'stage_secretary',
        'servant',
        'member',
    ];

    /**
     * The domain that shipped before the assistant split.
     *
     * @var array<int, string>
     */
    private const LEGACY_ROLES = [
        'platform_admin',
        'admin',
        'assistant_admin',
        'stage_admin',
        'stage_secretary',
        'servant',
        'member',
    ];

    private const CONSTRAINT = 'users_role_enum_check';

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            Log::info('users.role widening skipped: only PostgreSQL installs enum-check constraints');

            return;
        }

        DB::statement('ALTER TABLE users ALTER COLUMN role TYPE varchar(32)');

        $this->replaceCheck(self::ROLES);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $this->replaceCheck(self::LEGACY_ROLES);

        DB::statement('ALTER TABLE users ALTER COLUMN role TYPE varchar(20)');
    }

    /**
     * @param  array<int, string>  $roles
     */
    private function replaceCheck(array $roles): void
    {
        DB::statement(sprintf('ALTER TABLE users DROP CONSTRAINT IF EXISTS %s', self::CONSTRAINT));

        // Rows outside the new domain are left untouched (NOT VALID) instead of
        // aborting the deploy; future writes are still rejected. No such rows
        // can exist today because the previous constraint allowed less.
        $invalid = (int) DB::table('users')
            ->whereNotNull('role')
            ->whereNotIn('role', $roles)
            ->count();

        DB::statement(sprintf(
            'ALTER TABLE users ADD CONSTRAINT %s CHECK (role IS NULL OR role IN (%s))%s',
            self::CONSTRAINT,
            implode(', ', array_map(
                static fn (string $role): string => "'".str_replace("'", "''", $role)."'",
                $roles,
            )),
            $invalid > 0 ? ' NOT VALID' : '',
        ));

        if ($invalid > 0) {
            Log::warning('[role-domain] users.role has rows outside the new domain', [
                'invalid_rows' => $invalid,
                'constraint' => self::CONSTRAINT,
            ]);
        }
    }
};
