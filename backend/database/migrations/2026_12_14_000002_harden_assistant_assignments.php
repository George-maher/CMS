<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Harden `assistant_assignments` so the delegation model is safe at the
 * database layer, not only in PHP.
 *
 * The table created by `2026_12_13_000001_create_assistant_assignments_table`
 * allowed states that the architecture forbids:
 *
 *  - `principal_user_id` / `church_id` nullable (an assignment with no
 *    principal, or belonging to no tenant);
 *  - single-column foreign keys only, so principal, assistant and stage could
 *    each belong to a different church;
 *  - `UNIQUE (assistant_user_id, assistant_type)` prevented re-assignment after
 *    a revocation and destroyed the assignment history;
 *  - `active` with a `revoked_at` timestamp (and the reverse) were accepted;
 *  - nothing tied the assistant's role to `assistant_type`, so a member could
 *    be appointed as an assistant.
 *
 * PostgreSQL owns these guarantees (production and the test connection).
 * SQLite is the test-only driver for unrelated suites and does not support the
 * same constructs; it is a documented no-op here, exactly like
 * `2026_12_01_000001_add_enum_check_constraints`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            Log::info('assistant_assignments hardening skipped: only PostgreSQL enforces it');

            return;
        }

        $this->refuseInvalidExistingRows();

        // 1. Align the key columns with the bigint ids they reference.
        $this->dropForeignKey('assistant_assignments_assistant_user_id_foreign');
        $this->dropForeignKey('assistant_assignments_principal_user_id_foreign');
        $this->dropForeignKey('assistant_assignments_church_id_foreign');
        $this->dropForeignKey('assistant_assignments_stage_id_foreign');

        foreach (['assistant_user_id', 'principal_user_id', 'church_id', 'stage_id', 'assigned_by', 'revoked_by'] as $column) {
            DB::statement("ALTER TABLE assistant_assignments ALTER COLUMN {$column} TYPE bigint");
        }

        // 2. A principal and a tenant are mandatory.
        DB::statement('ALTER TABLE assistant_assignments ALTER COLUMN principal_user_id SET NOT NULL');
        DB::statement('ALTER TABLE assistant_assignments ALTER COLUMN church_id SET NOT NULL');

        // 3. One *active* assignment per assistant per type, history preserved.
        DB::statement('ALTER TABLE assistant_assignments DROP CONSTRAINT IF EXISTS assistant_assignments_assistant_user_id_assistant_type_unique');
        DB::statement('DROP INDEX IF EXISTS assistant_assignments_assistant_user_id_assistant_type_unique');
        DB::statement(
            'CREATE UNIQUE INDEX assistant_assignments_one_active_per_type
             ON assistant_assignments (assistant_user_id, assistant_type)
             WHERE assignment_status = \'active\' AND deleted_at IS NULL'
        );

        // 4. Domain checks: type <-> stage, status <-> revoked_at, no self
        //    assignment, delegated permissions must be a JSON array.
        DB::statement('ALTER TABLE assistant_assignments DROP CONSTRAINT IF EXISTS assistant_assignments_church_secretary_check');
        DB::statement('ALTER TABLE assistant_assignments DROP CONSTRAINT IF EXISTS assistant_assignments_stage_admin_check');

        DB::statement(
            "ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_type_stage_check CHECK (
                (assistant_type = 'assistant_stage_admin' AND stage_id IS NOT NULL) OR
                (assistant_type = 'assistant_general_secretary' AND stage_id IS NULL)
            )"
        );

        DB::statement(
            "ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_status_consistency_check CHECK (
                (assignment_status = 'active' AND revoked_at IS NULL) OR
                (assignment_status <> 'active' AND revoked_at IS NOT NULL)
            )"
        );

        DB::statement(
            'ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_no_self_assignment_check
             CHECK (principal_user_id <> assistant_user_id)'
        );

        DB::statement(
            "ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_delegated_permissions_array_check
             CHECK (delegated_permissions IS NULL OR json_typeof(delegated_permissions) = 'array')"
        );

        // 5. Cross-tenant integrity through composite foreign keys.
        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS users_id_church_id_unique ON users (id, church_id)'
        );

        DB::statement(
            'ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_principal_church_fk
             FOREIGN KEY (principal_user_id, church_id) REFERENCES users (id, church_id)'
        );

        DB::statement(
            'ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_assistant_church_fk
             FOREIGN KEY (assistant_user_id, church_id) REFERENCES users (id, church_id)'
        );

        DB::statement(
            'ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_stage_church_fk
             FOREIGN KEY (church_id, stage_id) REFERENCES stages (church_id, id)'
        );

        // Keep cascade semantics for user deletion.
        DB::statement(
            'ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_assistant_user_id_foreign
             FOREIGN KEY (assistant_user_id) REFERENCES users (id) ON DELETE CASCADE'
        );

        DB::statement(
            'ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_principal_user_id_foreign
             FOREIGN KEY (principal_user_id) REFERENCES users (id) ON DELETE CASCADE'
        );

        DB::statement(
            'ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_church_id_foreign
             FOREIGN KEY (church_id) REFERENCES churches (id) ON DELETE CASCADE'
        );

        DB::statement(
            'ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_stage_id_foreign
             FOREIGN KEY (stage_id) REFERENCES stages (id) ON DELETE CASCADE'
        );

        // 6. Role validity cannot be a CHECK (it spans tables), so a trigger
        //    enforces the principal/assistant role contract.
        DB::unprepared($this->validateAssignmentTrigger());

        // 7. A role/church change on a user must not silently invalidate an
        //    active assignment; revoke first, then change.
        DB::unprepared($this->guardUserMutationTrigger());
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP TRIGGER IF EXISTS assistant_assignments_validate_roles_trg ON assistant_assignments');
        DB::statement('DROP FUNCTION IF EXISTS assistant_assignments_validate_roles()');
        DB::statement('DROP TRIGGER IF EXISTS users_guard_active_assignments_trg ON users');
        DB::statement('DROP FUNCTION IF EXISTS users_guard_active_assignments()');

        foreach ([
            'assistant_assignments_principal_church_fk',
            'assistant_assignments_assistant_church_fk',
            'assistant_assignments_stage_church_fk',
            'assistant_assignments_type_stage_check',
            'assistant_assignments_status_consistency_check',
            'assistant_assignments_no_self_assignment_check',
            'assistant_assignments_delegated_permissions_array_check',
        ] as $constraint) {
            DB::statement("ALTER TABLE assistant_assignments DROP CONSTRAINT IF EXISTS {$constraint}");
        }

        DB::statement('DROP INDEX IF EXISTS assistant_assignments_one_active_per_type');
        DB::statement(
            'ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_assistant_user_id_assistant_type_unique
             UNIQUE (assistant_user_id, assistant_type)'
        );

        DB::statement('ALTER TABLE assistant_assignments ALTER COLUMN principal_user_id DROP NOT NULL');
        DB::statement('ALTER TABLE assistant_assignments ALTER COLUMN church_id DROP NOT NULL');

        DB::statement(
            "ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_church_secretary_check CHECK (
                (assistant_type = 'assistant_general_secretary' AND stage_id IS NULL) OR
                (assistant_type = 'assistant_stage_admin')
            )"
        );

        DB::statement(
            "ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_stage_admin_check CHECK (
                (assistant_type = 'assistant_stage_admin' AND stage_id IS NOT NULL) OR
                (assistant_type = 'assistant_general_secretary' AND stage_id IS NULL)
            )"
        );
    }

    /**
     * Fail loudly rather than silently dropping delegation data.
     */
    private function refuseInvalidExistingRows(): void
    {
        $orphans = (int) DB::table('assistant_assignments')
            ->whereNull('principal_user_id')
            ->orWhereNull('church_id')
            ->count();

        if ($orphans > 0) {
            throw new RuntimeException(
                "assistant_assignments has {$orphans} row(s) without a principal or church. "
                .'Resolve them explicitly before applying this migration; the delegation model '
                .'must never guess a principal.'
            );
        }
    }

    private function dropForeignKey(string $name): void
    {
        DB::statement("ALTER TABLE assistant_assignments DROP CONSTRAINT IF EXISTS {$name}");
    }

    private function validateAssignmentTrigger(): string
    {
        return <<<'SQL'
CREATE OR REPLACE FUNCTION assistant_assignments_validate_roles() RETURNS trigger AS $$
DECLARE
    principal_role varchar;
    assistant_role varchar;
    principal_church bigint;
    assistant_church bigint;
BEGIN
    SELECT role, church_id INTO principal_role, principal_church
        FROM users WHERE id = NEW.principal_user_id;
    SELECT role, church_id INTO assistant_role, assistant_church
        FROM users WHERE id = NEW.assistant_user_id;

    IF principal_role IS NULL OR assistant_role IS NULL THEN
        RAISE EXCEPTION 'assistant_assignments: principal or assistant does not exist'
            USING ERRCODE = '23514';
    END IF;

    IF NEW.assistant_type = 'assistant_general_secretary' THEN
        IF principal_role <> 'admin' THEN
            RAISE EXCEPTION 'assistant_assignments: an assistant general secretary must assist an admin, not %', principal_role
                USING ERRCODE = '23514';
        END IF;
        IF assistant_role <> 'assistant_general_secretary' THEN
            RAISE EXCEPTION 'assistant_assignments: assistant role % cannot hold an assistant_general_secretary assignment', assistant_role
                USING ERRCODE = '23514';
        END IF;
    ELSIF NEW.assistant_type = 'assistant_stage_admin' THEN
        IF principal_role <> 'stage_admin' THEN
            RAISE EXCEPTION 'assistant_assignments: an assistant stage admin must assist a stage_admin, not %', principal_role
                USING ERRCODE = '23514';
        END IF;
        IF assistant_role <> 'assistant_stage_admin' THEN
            RAISE EXCEPTION 'assistant_assignments: assistant role % cannot hold an assistant_stage_admin assignment', assistant_role
                USING ERRCODE = '23514';
        END IF;
    END IF;

    IF principal_church IS DISTINCT FROM NEW.church_id THEN
        RAISE EXCEPTION 'assistant_assignments: principal belongs to another church'
            USING ERRCODE = '23514';
    END IF;

    IF assistant_church IS DISTINCT FROM NEW.church_id THEN
        RAISE EXCEPTION 'assistant_assignments: assistant belongs to another church'
            USING ERRCODE = '23514';
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS assistant_assignments_validate_roles_trg ON assistant_assignments;
CREATE TRIGGER assistant_assignments_validate_roles_trg
    BEFORE INSERT OR UPDATE ON assistant_assignments
    FOR EACH ROW EXECUTE FUNCTION assistant_assignments_validate_roles();
SQL;
    }

    private function guardUserMutationTrigger(): string
    {
        // `users.role` is cast to an enum by the application, so a raw change
        // would leave an assignment pointing at a principal who is no longer
        // able to delegate. Revocation must be explicit.
        return <<<'SQL'
CREATE OR REPLACE FUNCTION users_guard_active_assignments() RETURNS trigger AS $$
BEGIN
    IF NEW.role IS DISTINCT FROM OLD.role OR NEW.church_id IS DISTINCT FROM OLD.church_id THEN
        IF EXISTS (
            SELECT 1 FROM assistant_assignments
            WHERE assignment_status = 'active' AND deleted_at IS NULL
              AND (principal_user_id = NEW.id OR assistant_user_id = NEW.id)
        ) THEN
            RAISE EXCEPTION 'users: revoke the active assistant assignment before changing role or church'
                USING ERRCODE = '23514';
        END IF;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS users_guard_active_assignments_trg ON users;
CREATE TRIGGER users_guard_active_assignments_trg
    BEFORE UPDATE ON users
    FOR EACH ROW EXECUTE FUNCTION users_guard_active_assignments();
SQL;
    }
};
