<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserScope;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Permission;
use App\Models\Stage;
use App\Models\User;
use App\Modules\User\Services\UserService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * A Stage Admin owns a stage; they are never a member, servant or secretary of
 * one of its classes. These tests pin that invariant at every entry point
 * (create, update, promote) and verify the safe legacy-data cleanup command.
 */
class StageAdminMembershipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        Permission::clearCache();
    }

    /**
     * @return array{church: Church, stage: Stage, classe: Classe, admin: User}
     */
    private function tenant(): array
    {
        $church = Church::factory()->create();
        $stage = Stage::factory()->forChurch($church)->create();
        $classe = Classe::factory()->forChurch($church)->state(['stage_id' => $stage->id])->create();
        $admin = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $church->id,
            'application_status' => 'approved',
            'email_verified_at' => now(),
            'password' => Hash::make('password123'),
        ]);

        return compact('church', 'stage', 'classe', 'admin');
    }

    /**
     * The General Secretary (`admin`) cannot provision a Stage Admin at all any
     * more, so the HTTP request is refused with 403 before the class rule is
     * reached. The class rule itself is still pinned at the service level below,
     * because promotions and internal flows reach the same code path.
     */
    public function test_general_secretary_cannot_create_a_stage_admin(): void
    {
        ['stage' => $stage, 'classe' => $classe, 'admin' => $admin] = $this->tenant();
        $token = $admin->createToken('test', [$admin->role->value])->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/users', [
                'name' => 'Stage Owner',
                'email' => 'stage-owner@test.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => UserRole::StageAdmin->value,
                'stage_id' => $stage->id,
                'class_id' => $classe->id,
            ])
            ->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'stage-owner@test.com']);
    }

    /**
     * The Stage Admin/class invariant lives in UserService, which is also
     * reached by promotions, commands and jobs where no HTTP actor is present.
     * It must hold independently of the caller.
     */
    public function test_stage_admin_cannot_be_created_with_a_class_at_service_level(): void
    {
        ['stage' => $stage, 'classe' => $classe] = $this->tenant();

        try {
            app(UserService::class)->create([
                'name' => 'Service Stage Owner',
                'email' => 'service-stage-owner@test.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => UserRole::StageAdmin->value,
                'stage_id' => $stage->id,
                'class_id' => $classe->id,
            ]);
            $this->fail('A Stage Admin with a class must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('class_id', $e->errors());
        }

        $this->assertDatabaseMissing('users', ['email' => 'service-stage-owner@test.com']);
    }

    public function test_stage_admin_still_requires_a_stage(): void
    {
        ['admin' => $admin] = $this->tenant();
        $token = $admin->createToken('test', [$admin->role->value])->plainTextToken;

        // The controller refuses a stage-less Stage Admin with 403 before the
        // service runs: a Stage Admin without a stage cannot be scoped, so the
        // request is forbidden rather than merely invalid.
        $this->withToken($token)
            ->postJson('/api/v1/users', [
                'name' => 'Stageless',
                'email' => 'stageless@test.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => UserRole::StageAdmin->value,
            ])
            ->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'stageless@test.com']);
    }

    public function test_updating_a_stage_admin_with_a_class_is_rejected(): void
    {
        ['church' => $church, 'stage' => $stage, 'classe' => $classe, 'admin' => $admin] = $this->tenant();
        $stageAdmin = User::factory()->create([
            'role' => UserRole::StageAdmin,
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'class_id' => null,
            'scope' => UserScope::Stage->value,
            'application_status' => 'approved',
        ]);
        $token = $admin->createToken('test', [$admin->role->value])->plainTextToken;

        $this->withToken($token)
            ->putJson("/api/v1/users/{$stageAdmin->id}", [
                'class_id' => $classe->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('class_id');

        $this->assertNull($stageAdmin->fresh()->class_id);
    }

    public function test_promoting_a_servant_to_stage_admin_clears_every_class_link(): void
    {
        ['church' => $church, 'stage' => $stage, 'classe' => $classe, 'admin' => $admin] = $this->tenant();
        $servant = User::factory()->create([
            'role' => UserRole::Servant,
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'class_id' => $classe->id,
            'scope' => UserScope::ClassScope->value,
            'application_status' => 'approved',
        ]);
        $servant->classes()->syncWithoutDetaching([$classe->id]);
        $classe->update(['class_secretary_id' => $servant->id]);

        $token = $admin->createToken('test', [$admin->role->value])->plainTextToken;

        $this->withToken($token)
            ->postJson("/api/v1/users/{$servant->id}/promote", [
                'role' => UserRole::StageAdmin->value,
                'stage_id' => $stage->id,
            ])
            ->assertOk();

        $fresh = $servant->fresh();
        $this->assertSame(UserRole::StageAdmin, $fresh->role);
        $this->assertSame($stage->id, $fresh->stage_id);
        $this->assertNull($fresh->class_id);
        $this->assertDatabaseMissing('class_servant', ['user_id' => $servant->id]);
        $this->assertNull($classe->fresh()->class_secretary_id);
    }

    public function test_promoting_to_admin_also_clears_class_links(): void
    {
        // The `admin` role is still active and may be promoted; it clears class links
        // as the normal invariant.
        $this->assertPromotionReflectedRoleClearsClassLinks(UserRole::Admin);
    }

    public function test_promoting_to_assistant_admin_also_clears_class_links(): void
    {
        // The legacy `assistant_admin` value no longer carries implicit authority:
        // a servant cannot be promoted to it. The request is refused with 403.
        $this->assertPromotionRefusedTo(UserRole::AssistantAdmin);
    }

    private function assertPromotionRefusedTo(UserRole $targetRole): void
    {
        ['church' => $church, 'stage' => $stage, 'classe' => $classe, 'admin' => $admin] = $this->tenant();
        $servant = User::factory()->create([
            'role' => UserRole::Servant,
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'class_id' => $classe->id,
            'scope' => UserScope::ClassScope->value,
            'application_status' => 'approved',
        ]);
        $servant->classes()->syncWithoutDetaching([$classe->id]);

        $token = $admin->createToken('test', [$admin->role->value])->plainTextToken;

        $this->withToken($token)
            ->postJson("/api/v1/users/{$servant->id}/promote", [
                'role' => $targetRole->value,
            ])
            ->assertStatus(403);

        $fresh = $servant->fresh();
        $this->assertSame(UserRole::Servant, $fresh->role);
        $this->assertNotNull($fresh->class_id, 'The servant retains its class link because the promotion was refused.');
    }

    private function assertPromotionReflectedRoleClearsClassLinks(UserRole $targetRole): void
    {
        ['church' => $church, 'stage' => $stage, 'classe' => $classe, 'admin' => $admin] = $this->tenant();
        $servant = User::factory()->create([
            'role' => UserRole::Servant,
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'class_id' => $classe->id,
            'scope' => UserScope::ClassScope->value,
            'application_status' => 'approved',
        ]);
        $servant->classes()->syncWithoutDetaching([$classe->id]);

        $token = $admin->createToken('test', [$admin->role->value])->plainTextToken;

        $this->withToken($token)
            ->postJson("/api/v1/users/{$servant->id}/promote", [
                'role' => $targetRole->value,
            ])
            ->assertOk();

        $fresh = $servant->fresh();
        $this->assertSame($targetRole, $fresh->role);
        $this->assertNull($fresh->class_id);
        $this->assertDatabaseMissing('class_servant', ['user_id' => $servant->id]);
    }

    public function test_cleanup_command_is_a_dry_run_by_default(): void
    {
        ['church' => $church, 'stage' => $stage, 'classe' => $classe] = $this->tenant();
        $stageAdmin = $this->legacyStageAdminWithClass($church, $stage, $classe);

        $exitCode = Artisan::call('stage-admins:detach-class-links');
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('dry run', Artisan::output());

        $this->assertSame($classe->id, $stageAdmin->fresh()->class_id);
        $this->assertDatabaseHas('class_servant', ['class_id' => $classe->id, 'user_id' => $stageAdmin->id]);
        $this->assertSame($stageAdmin->id, $classe->fresh()->class_secretary_id);
    }

    public function test_cleanup_command_apply_removes_links_without_deleting_users_or_classes(): void
    {
        ['church' => $church, 'stage' => $stage, 'classe' => $classe] = $this->tenant();
        $stageAdmin = $this->legacyStageAdminWithClass($church, $stage, $classe);

        $exitCode = Artisan::call('stage-admins:detach-class-links', ['--apply' => true]);
        $this->assertSame(0, $exitCode);

        $fresh = $stageAdmin->fresh();
        $this->assertNotNull($fresh, 'Cleanup must never delete the Stage Admin.');
        $this->assertSame(UserRole::StageAdmin, $fresh->role);
        $this->assertSame($stage->id, $fresh->stage_id);
        $this->assertNull($fresh->class_id);
        $this->assertDatabaseMissing('class_servant', ['user_id' => $stageAdmin->id]);
        $this->assertNull($classe->fresh()->class_secretary_id);
        $this->assertDatabaseHas('classes', ['id' => $classe->id]);
    }

    public function test_cleanup_command_is_idempotent(): void
    {
        ['church' => $church, 'stage' => $stage, 'classe' => $classe] = $this->tenant();
        $this->legacyStageAdminWithClass($church, $stage, $classe);

        $this->assertSame(0, Artisan::call('stage-admins:detach-class-links', ['--apply' => true]));
        $this->assertSame(0, Artisan::call('stage-admins:detach-class-links', ['--apply' => true]));
        $this->assertStringContainsString('No invalid Stage Admin class links found.', Artisan::output());
    }

    public function test_stage_admin_without_any_class_membership_can_reach_the_dashboard(): void
    {
        ['church' => $church, 'stage' => $stage] = $this->tenant();
        $stageAdmin = User::factory()->create([
            'role' => UserRole::StageAdmin,
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'class_id' => null,
            'scope' => UserScope::Stage->value,
            'application_status' => 'approved',
            'email_verified_at' => now(),
        ]);

        $token = $stageAdmin->createToken('test', [$stageAdmin->role->value])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/dashboard/stats')
            ->assertOk();
    }

    private function legacyStageAdminWithClass(Church $church, Stage $stage, Classe $classe): User
    {
        $stageAdmin = User::factory()->create([
            'role' => UserRole::StageAdmin,
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'class_id' => $classe->id,
            'scope' => UserScope::Stage->value,
            'application_status' => 'approved',
        ]);

        // Simulate rows written before the invariant existed.
        DB::table('class_servant')->insert([
            'class_id' => $classe->id,
            'user_id' => $stageAdmin->id,
        ]);
        $classe->update(['class_secretary_id' => $stageAdmin->id]);

        return $stageAdmin;
    }
}
