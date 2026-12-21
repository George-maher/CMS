<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseSafety;

/**
 * Phase 0 — the test-database policy must fail closed.
 *
 * The runtime proof (guard aborts against `church_management`, permits
 * `church_management_test`, and catches a DATABASE_URL redirect) lives in
 * docs/security/PHASE_00_TEST_SAFETY_AND_BASELINE.md. This test locks the
 * decision table itself so the policy cannot be relaxed by accident.
 */
class TestDatabaseGuardTest extends TestCase
{
    #[DataProvider('disposableDatabases')]
    public function test_disposable_databases_are_permitted(string $database): void
    {
        $this->assertTrue(
            DatabaseSafety::permits($database),
            "'{$database}' is disposable and must be permitted."
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function disposableDatabases(): array
    {
        return [
            'developer database with suffix' => ['church_management_test'],
            'ci database' => ['church_test'],
            'sqlite memory' => [':memory:'],
        ];
    }

    #[DataProvider('persistentDatabases')]
    public function test_persistent_databases_are_refused(?string $database): void
    {
        $this->assertFalse(
            DatabaseSafety::permits($database),
            'A persistent database without the `_test` suffix must never be migratable by a test run.'
        );
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function persistentDatabases(): array
    {
        return [
            'developer database' => ['church_management'],
            'production-like name' => ['church_management_prod'],
            'suffix in the middle only' => ['test_church_management'],
            'sqlite file' => ['/var/www/database/database.sqlite'],
            'empty name' => [''],
            'missing name' => [null],
        ];
    }

    public function test_refusal_message_is_actionable_and_free_of_credentials(): void
    {
        $message = DatabaseSafety::refusal('pgsql', 'church_management');

        $this->assertStringContainsString("'church_management'", $message);
        $this->assertStringContainsString('_test', $message);
        $this->assertStringContainsString('DB_DATABASE=church_management_test', $message);
        $this->assertStringNotContainsStringIgnoringCase('password', $message);
    }
}
