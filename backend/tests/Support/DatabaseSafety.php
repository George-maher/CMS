<?php

namespace Tests\Support;

/**
 * Fail-closed policy for the database a test run is allowed to connect to.
 *
 * `RefreshDatabase` and `DatabaseMigrations` call `migrate:fresh` / `migrate`,
 * which destroy every row and constraint in the connected database. That is
 * fine for a disposable test database and catastrophic for the development or
 * production one, so the decision "may this database be wiped?" is expressed
 * once, here, and consumed by `Tests\TestCase` before any test trait runs.
 *
 * The rule is a naming convention rather than a hard-coded list: the
 * development database (`church_management`), CI (`church_test`) and local
 * PostgreSQL containers all need to work, so the only portable invariant is
 * that a disposable database is explicitly named as such with a `_test`
 * suffix. An in-memory SQLite database is the one safe exception because it
 * cannot outlive the process.
 */
final class DatabaseSafety
{
    /**
     * SQLite's in-memory database: destroyed with the process, never persistent.
     */
    public const MEMORY = ':memory:';

    /**
     * The only suffix accepted for a persistent (file/server) database.
     */
    public const SAFE_SUFFIX = '_test';

    /**
     * Whether a resolved database name is safe to migrate and truncate.
     */
    public static function permits(?string $database): bool
    {
        if (! is_string($database) || $database === '') {
            return false;
        }

        return $database === self::MEMORY
            || str_ends_with($database, self::SAFE_SUFFIX);
    }

    /**
     * The error text shown when a run targets a database it may not destroy.
     *
     * It deliberately names only the database (never the host, user or
     * password) and states the exact command shape that targets the test
     * database, so the failure is actionable without exposing credentials.
     */
    public static function refusal(string $driver, string $database): string
    {
        $shown = $database === '' ? '(empty)' : $database;

        return "Refusing to run tests against '{$shown}' (driver: {$driver}). "
            .'RefreshDatabase and DatabaseMigrations destroy the database they run on, '
            .'so the test database name must end with `'.self::SAFE_SUFFIX.'` '
            .'(or be `'.self::MEMORY.'` for SQLite). '
            .'Target the dedicated test database explicitly, for example: '
            .'`docker exec -e DB_DATABASE=church_management_test church_app php artisan test`.';
    }
}
