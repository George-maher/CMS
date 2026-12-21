<?php

declare(strict_types=1);

namespace Database\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_assignments', function ($table) {
            $table->id();
            $table->unsignedInteger('assistant_user_id');
            $table->unsignedInteger('principal_user_id')->nullable();
            $table->enum('assistant_type', ['assistant_general_secretary', 'assistant_stage_admin']);
            $table->unsignedInteger('church_id')->nullable();
            $table->unsignedInteger('stage_id')->nullable();
            $table->json('delegated_permissions')->nullable();
            $table->enum('assignment_status', ['active', 'revoked', 'expired'])->default('active');
            $table->timestamp('assigned_at')->useCurrent();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedInteger('revoked_by')->nullable();
            $table->unsignedInteger('assigned_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // Foreign keys
            $table->foreign('assistant_user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('principal_user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('church_id')->references('id')->on('churches');
            $table->foreign('stage_id')->references('id')->on('stages');

            // Indexes
            $table->index(['assistant_user_id', 'assistant_type']);
            $table->unique(['assistant_user_id', 'assistant_type']); // One assistant per type per user
        });

        // Add PostgreSQL CHECK constraints
        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            // Assistant general secretary: stage_id must be NULL
            DB::statement("ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_church_secretary_check CHECK (
                (assistant_type = 'assistant_general_secretary' AND stage_id IS NULL) OR
                (assistant_type = 'assistant_stage_admin')
            )");

            // Assistant stage admin: stage_id must be NOT NULL
            DB::statement("ALTER TABLE assistant_assignments ADD CONSTRAINT assistant_assignments_stage_admin_check CHECK (
                (assistant_type = 'assistant_stage_admin' AND stage_id IS NOT NULL) OR
                (assistant_type = 'assistant_general_secretary' AND stage_id IS NULL)
            )");
        }

        Log::info('assistant_assignments table created with PostgreSQL CHECK constraints');
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            try {
                DB::statement('ALTER TABLE assistant_assignments DROP CONSTRAINT IF EXISTS assistant_assignments_church_secretary_check');
                DB::statement('ALTER TABLE assistant_assignments DROP CONSTRAINT IF EXISTS assistant_assignments_stage_admin_check');
            } catch (\Exception $e) {
                // Constraints may not exist if migration was partial
            }
        }

        Schema::dropIfExists('assistant_assignments');
    }
};
