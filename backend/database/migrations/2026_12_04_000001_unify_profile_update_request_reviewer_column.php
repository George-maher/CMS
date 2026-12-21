<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Align the profile-update-request reviewer column with the rest of the
 * request tables.
 *
 * `profile_update_requests` was created with `reviewer_id`, while
 * `church_applications`, `membership_requests` and `password_reset_requests`
 * all use `reviewed_by`. The service wrote `reviewed_by` into this table, so
 * mass assignment silently dropped the reviewer and no approval was ever
 * attributed to the user who performed it.
 *
 * The rename is metadata-only on PostgreSQL and preserves all existing rows,
 * foreign keys and indexes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('profile_update_requests', 'reviewer_id')
            && ! Schema::hasColumn('profile_update_requests', 'reviewed_by')) {
            Schema::table('profile_update_requests', function (Blueprint $table) {
                $table->renameColumn('reviewer_id', 'reviewed_by');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('profile_update_requests', 'reviewed_by')
            && ! Schema::hasColumn('profile_update_requests', 'reviewer_id')) {
            Schema::table('profile_update_requests', function (Blueprint $table) {
                $table->renameColumn('reviewed_by', 'reviewer_id');
            });
        }
    }
};
