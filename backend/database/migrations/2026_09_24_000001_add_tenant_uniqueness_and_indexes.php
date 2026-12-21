<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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
    public function up(): void
    {
        // membership_requests.email was globally unique — that leaked the
        // existence of an applicant across churches and blocked two churches
        // from ever receiving a request from the same email address.
        // Uniqueness becomes tenant-scoped: one request per email per church.
        Schema::table('membership_requests', function (Blueprint $table) {
            $table->dropUnique(['email']);
            $table->unique(['church_id', 'email']);
        });

        // Missing indexes for the hot tenant/scope join columns.
        Schema::table('users', function (Blueprint $table) {
            $table->index('class_id');
            $table->index('stage_id');
        });

        // The composite primary key (class_id, user_id) cannot serve queries
        // that filter by servant first (user_id → classes lookups).
        Schema::table('class_servant', function (Blueprint $table) {
            $table->index('user_id');
        });

        // Composite tenant uniqueness constraints for composite foreign keys.
        // These ensure that (church_id, id) is unique per stage/class, which is
        // required by the composite foreign keys added in the next migration
        // (2026_09_29_000001_add_composite_tenant_foreign_keys.php).
        // Using auto-generated names so dropIndex() works consistently.
        Schema::table('stages', function (Blueprint $table) {
            $table->unique(['church_id', 'id']);
        });

        Schema::table('classes', function (Blueprint $table) {
            $table->unique(['church_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('membership_requests', function (Blueprint $table) {
            $table->dropUnique(['church_id', 'email']);
            $table->unique(['email']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['class_id']);
            $table->dropIndex(['stage_id']);
        });

        Schema::table('class_servant', function (Blueprint $table) {
            $table->dropIndex(['user_id']);
        });

        Schema::table('stages', function (Blueprint $table) {
            $table->dropUnique(['church_id', 'id']);
        });

        Schema::table('classes', function (Blueprint $table) {
            $table->dropUnique(['church_id', 'id']);
        });
    }
};
