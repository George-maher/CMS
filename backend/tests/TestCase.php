<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\DatabaseSafety;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    /**
     * Disable console output mocking to prevent Mockery from throwing
     * BadMethodCallException when Laravel Prompts fallback callbacks
     * (registered by ConfigurePrompts for unit tests on Windows) invoke
     * $this->output->confirm() -> $this->askQuestion() on the mocked
     * OutputStyle without any expectation being set.
     */
    public $mockConsoleOutput = false;

    /**
     * Refuse to run against a database that is not disposable, before any
     * database-resetting trait can run.
     *
     * The hook is chosen for its position in the framework lifecycle:
     * `InteractsWithTestCaseLifecycle::setUpTheTestEnvironment()` calls
     * `refreshApplication()` and only afterwards `setUpTraits()`, which is what
     * invokes `RefreshDatabase` and `DatabaseMigrations` (and therefore
     * `migrate:fresh`). A check placed in `setUp()` *after* `parent::setUp()`
     * runs too late — the database has already been migrated by then. It is
     * also the first point where the application's real configuration is
     * readable, which matters because container/env values win over
     * `phpunit.xml` unless the XML entry is marked `force="true"`.
     */
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        $this->guardAgainstDestructiveDatabase();
    }

    /**
     * @throws RuntimeException when the resolved database is not disposable.
     */
    private function guardAgainstDestructiveDatabase(): void
    {
        $connectionName = (string) config('database.default');
        $driver = (string) config("database.connections.{$connectionName}.driver");
        $configured = config("database.connections.{$connectionName}.database");
        $configured = is_string($configured) ? $configured : '';

        if (! DatabaseSafety::permits($configured)) {
            throw new RuntimeException(DatabaseSafety::refusal($driver, $configured));
        }

        // The configuration array is not the last word: DatabaseManager merges
        // a connection URL (DATABASE_URL / DB_URL) into the connection config
        // when the connection is resolved, so a URL can redirect the run to a
        // different database than `database.connections.*.database` names. Ask
        // the server which database the connection actually opened.
        try {
            $connection = DB::connection($connectionName);
            $resolved = (string) $connection->getDatabaseName();

            if ($connection->getDriverName() === 'pgsql') {
                $row = $connection->selectOne('select current_database() as name');
                $name = $row === null ? null : (((array) $row)['name'] ?? null);

                if (is_string($name) && $name !== '') {
                    $resolved = $name;
                }
            }
        } catch (Throwable $e) {
            throw new RuntimeException(
                DatabaseSafety::refusal($driver, $configured)
                .' The connection could not be opened to verify it: '.$e->getMessage(),
                0,
                $e,
            );
        }

        if (! DatabaseSafety::permits($resolved)) {
            throw new RuntimeException(DatabaseSafety::refusal($driver, $resolved));
        }
    }

    /**
     * Reset cached auth guards after every simulated request.
     *
     * Sanctum's guard is a RequestGuard that permanently caches the first
     * resolved user ($this->user). The framework only refreshes the request
     * instance between simulated requests (app()->refresh('request', ...)),
     * so without this reset every subsequent request in the same test would
     * inherit the FIRST request's identity regardless of its Bearer token.
     * Production is unaffected — each real request runs in a fresh process.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);

        Auth::shouldUse('sanctum');
        Auth::forgetGuards();

        return $response;
    }
}
