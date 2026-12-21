<?php

namespace Tests\Feature;

use App\Support\EnumColumnConstraints;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * `D-5` guard: enum-like columns are constrained in the database.
 *
 * The migration only proves itself the first time it runs on a fresh schema, so
 * these tests check the properties that would otherwise decay silently:
 *
 *   1. every value the enum allows is accepted by the real table;
 *   2. a value outside the domain is rejected (the constraint is installed, not
 *      merely declared);
 *   3. the hardcoded snapshot still matches the PHP enums, so adding an enum
 *      case fails here instead of being silently unenforced;
 *   4. every enum cast in the models is covered, so a new cast cannot be added
 *      without a constraint.
 */
class EnumColumnConstraintTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private int $churchId;

    private int $actorId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->churchId = (int) DB::table('churches')->insertGetId([
            'name' => 'Probe Church',
            'slug' => 'probe-church',
            'priest_name' => 'Probe Priest',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);

        $this->actorId = (int) DB::table('users')->insertGetId([
            'name' => 'Probe Actor',
            'email' => 'probe-actor@example.test',
            'password' => 'secret',
            'church_id' => $this->churchId,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    }

    public function test_the_database_rejects_values_outside_each_column_domain(): void
    {
        $columnsChecked = 0;

        foreach (EnumColumnConstraints::CHECKS as $table => $columns) {
            foreach ($columns as $column => $values) {
                foreach ($values as $value) {
                    try {
                        $this->insert($table, $column, $value);
                    } catch (QueryException $exception) {
                        $this->fail(
                            "{$table}.{$column} rejected its own allowed value '{$value}'. "
                            .$exception->getMessage()
                        );
                    }
                }

                $columnsChecked++;

                try {
                    $this->insert($table, $column, '__not_a_valid_domain_value__');
                } catch (QueryException) {
                    continue;
                }

                $this->fail(
                    "{$table}.{$column} accepted a value outside its domain. "
                    .'The constraint is missing (or was dropped by a later migration).'
                );
            }
        }

        // Positive control: a broken iteration must not pass vacuously.
        $this->assertGreaterThanOrEqual(
            17,
            $columnsChecked,
            'Fewer constrained columns were exercised than the audited minimum.',
        );
    }

    public function test_a_nullable_column_still_accepts_null(): void
    {
        // `category`, `purpose` and `servant_assignment` are nullable; a CHECK
        // that forgot `IS NULL` would break existing rows on insert.
        $nullable = [
            ['feedback', 'category'],
            ['qr_invites', 'purpose'],
            ['qr_invites', 'servant_assignment'],
        ];

        foreach ($nullable as [$table, $column]) {
            $this->insert($table, $column, null);
        }

        $this->addToAssertionCount(1);
    }

    public function test_the_snapshot_matches_the_current_enum_cases(): void
    {
        foreach (EnumColumnConstraints::COLUMN_ENUMS as $table => $columns) {
            foreach ($columns as $column => $enum) {
                $expected = array_map(
                    static fn (BackedEnum $case): string => (string) $case->value,
                    $enum::cases(),
                );
                $actual = EnumColumnConstraints::CHECKS[$table][$column] ?? [];

                sort($expected);
                sort($actual);

                $this->assertSame(
                    $expected,
                    $actual,
                    "{$table}.{$column} no longer matches {$enum}. "
                    .'Update App\\Support\\EnumColumnConstraints::CHECKS and add a migration that '
                    .'re-installs the constraint for databases that already ran it.'
                );
            }
        }
    }

    public function test_the_status_columns_use_the_documented_application_domain(): void
    {
        $this->assertSame(
            EnumColumnConstraints::APPLICATION_STATUS,
            EnumColumnConstraints::CHECKS['users']['application_status'] ?? [],
        );

        $this->assertSame(
            EnumColumnConstraints::APPLICATION_STATUS,
            EnumColumnConstraints::CHECKS['church_applications']['status'] ?? [],
        );
    }

    public function test_every_enum_cast_in_the_models_is_covered(): void
    {
        $expected = $this->enumCasts();

        // Positive control: the model scan must actually find the enum casts.
        $this->assertNotSame([], $expected, 'No enum casts were discovered; the model scan is broken.');

        $covered = EnumColumnConstraints::keys();

        sort($expected);
        sort($covered);

        $this->assertSame(
            [],
            array_values(array_diff($expected, $covered)),
            'These model columns cast to a PHP enum but have no database constraint.',
        );

        // The only constrained columns without an enum cast are the two
        // application-status domains, documented above.
        $this->assertSame(
            ['church_applications.status', 'users.application_status'],
            array_values(array_diff($covered, $expected)),
            'A constrained column was added without a matching enum cast, or is undocumented.',
        );
    }

    private function insert(string $table, string $column, ?string $value): void
    {
        $row = $this->attributesFor($table);
        $row[$column] = $value;

        // Each probe runs in its own savepoint. On PostgreSQL a failed
        // statement aborts the surrounding transaction, so without the
        // savepoint the *next* probe would fail with SQLSTATE[25P02] instead
        // of proving its own constraint. The savepoint keeps the negative
        // probes (which are expected to violate the CHECK) isolated.
        DB::transaction(static function () use ($table, $row): void {
            DB::table($table)->insert($row);
        });
    }

    /**
     * A row that satisfies every NOT NULL column except the one under test.
     *
     * Every unique index is varied with the sequence, and foreign keys point at
     * real parents, so repeated probes cannot collide and no constraint has to
     * be disabled.
     *
     * @return array<string, mixed>
     */
    private function attributesFor(string $table): array
    {
        $n = ++$this->sequence;

        return match ($table) {
            'users' => [
                'name' => 'Probe '.$n,
                'email' => 'probe'.$n.'@example.test',
                'password' => 'secret',
                'church_id' => $this->churchId,
            ],
            'church_applications' => [
                'church_name' => 'Probe Church '.$n,
                'priest_name' => 'Probe Priest '.$n,
            ],
            'events' => [
                'name' => 'Probe Event '.$n,
                'created_by' => $this->actorId,
                'church_id' => $this->churchId,
            ],
            // Unique (event_id, user_id): a fresh event per probe.
            'event_registrations' => [
                'event_id' => $this->newEvent(),
                'user_id' => $this->actorId,
                'qr_token' => 'probe-qr-'.$n,
                'church_id' => $this->churchId,
            ],
            'event_payments' => [
                'registration_id' => $this->newRegistration(),
                'amount' => 1,
                'paid_at' => '2026-01-01 00:00:00',
                'church_id' => $this->churchId,
            ],
            'feedback' => [
                'message' => 'Probe feedback '.$n,
            ],
            'points' => [
                'user_id' => $this->actorId,
                'points' => 1,
            ],
            // Unique token: varied. `type` has no default, so a valid one is
            // supplied and overwritten when `type` is the column under test.
            'qr_invites' => [
                'type' => 'attendance_qr',
                'token' => 'probe-invite-'.$n,
                'created_by' => $this->actorId,
                'expires_at' => '2026-01-01 00:00:00',
            ],
            'profile_update_requests' => [
                'user_id' => $this->actorId,
                'old_values' => '[]',
                'new_values' => '[]',
            ],
            'password_reset_requests' => [
                'user_id' => $this->actorId,
                'email' => 'probe-reset'.$n.'@example.test',
            ],
            default => [],
        };
    }

    private function newEvent(): int
    {
        return (int) DB::table('events')->insertGetId([
            'name' => 'Probe Parent Event '.$this->sequence,
            'created_by' => $this->actorId,
            'church_id' => $this->churchId,
        ]);
    }

    private function newRegistration(): int
    {
        return (int) DB::table('event_registrations')->insertGetId([
            'event_id' => $this->newEvent(),
            'user_id' => $this->actorId,
            'qr_token' => 'probe-parent-qr-'.$this->sequence,
            'church_id' => $this->churchId,
        ]);
    }

    /**
     * Every `table.column` whose model cast is a backed enum.
     *
     * @return array<int, string>
     */
    private function enumCasts(): array
    {
        $keys = [];

        foreach (Finder::create()->files()->in(app_path('Models'))->name('*.php') as $file) {
            $class = 'App\\Models\\'.str_replace(
                ['/', '.php'],
                ['\\', ''],
                $file->getRelativePathname(),
            );

            if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }

            /** @var Model $model */
            $model = new $class;

            foreach ($model->getCasts() as $column => $cast) {
                if (is_string($cast) && enum_exists($cast) && is_subclass_of($cast, BackedEnum::class)) {
                    $keys[] = $model->getTable().'.'.$column;
                }
            }
        }

        return $keys;
    }
}
