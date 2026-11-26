<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserScope;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Permission;
use App\Models\Stage;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pins the unassigned-member lifecycle:
 *
 *  - `GET /users?unassigned=1` narrows the scoped directory, it never widens it;
 *  - a Stage Admin may place a member who already belongs to their stage;
 *  - a member with neither a class nor a stage is only assignable by the
 *    church-wide admin tier, so no scoped role can claim an unanchored user;
 *  - a servant can neither list unassigned members nor assign them.
 */
class UnassignedMemberAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private Church $church;

    private Stage $stageA;

    private Stage $stageB;

    private Classe $classA;

    private Classe $classB;

    private User $admin;

    private User $stageAdminA;

    private User $servantA;

    private User $unassignedStageA;

    private User $unassignedStageB;

    private User $orphan;

    private User $classMemberA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        Permission::clearCache();

        $this->church = Church::factory()->create();
        $this->stageA = Stage::factory()->forChurch($this->church)->create(['name' => 'Stage A']);
        $this->stageB = Stage::factory()->forChurch($this->church)->create(['name' => 'Stage B']);
        $this->classA = Classe::factory()->forChurch($this->church)
            ->state(['stage_id' => $this->stageA->id])->create(['name' => 'Class A']);
        $this->classB = Classe::factory()->forChurch($this->church)
            ->state(['stage_id' => $this->stageB->id])->create(['name' => 'Class B']);

        $this->admin = $this->actor(UserRole::Admin);
        $this->stageAdminA = $this->actor(UserRole::StageAdmin, ['stage_id' => $this->stageA->id]);
        $this->servantA = $this->actor(UserRole::Servant, [
            'stage_id' => $this->stageA->id,
            'class_id' => $this->classA->id,
        ]);
        $this->servantA->classes()->attach($this->classA->id);

        $this->unassignedStageA = $this->actor(UserRole::Member, [
            'class_id' => null,
            'stage_id' => $this->stageA->id,
        ]);
        $this->unassignedStageB = $this->actor(UserRole::Member, [
            'class_id' => null,
            'stage_id' => $this->stageB->id,
        ]);
        $this->orphan = $this->actor(UserRole::Member, [
            'class_id' => null,
            'stage_id' => null,
        ]);
        $this->classMemberA = $this->actor(UserRole::Member, [
            'class_id' => $this->classA->id,
            'stage_id' => $this->stageA->id,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function actor(UserRole $role, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'church_id' => $this->church->id,
            'scope' => match ($role) {
                UserRole::Admin, UserRole::AssistantAdmin => UserScope::Church->value,
                UserRole::StageAdmin => UserScope::Stage->value,
                UserRole::Servant => UserScope::ClassScope->value,
                default => UserScope::Self->value,
            },
            'application_status' => 'approved',
            'is_active' => true,
        ], $attributes));
    }

    /**
     * Authenticate with a real personal access token.
     *
     * `Sanctum::actingAs()` only survives the first request in this
     * application's middleware stack, so multi-request tests must send a real
     * bearer token exactly like a client would.
     */
    private function authAs(User $actor): self
    {
        $token = $actor->createToken('test', [$actor->role->value])->plainTextToken;

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    /**
     * @return array<int, int>
     */
    private function unassignedIds(User $actor): array
    {
        $response = $this->authAs($actor)
            ->getJson('/api/v1/users?role=member&unassigned=1&per_page=50');
        $response->assertOk();

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $response->json('data');

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    public function test_church_admin_sees_every_unassigned_member_of_the_church(): void
    {
        $ids = $this->unassignedIds($this->admin);

        $this->assertContains($this->unassignedStageA->id, $ids);
        $this->assertContains($this->unassignedStageB->id, $ids);
        $this->assertContains($this->orphan->id, $ids);
        $this->assertNotContains($this->classMemberA->id, $ids);
    }

    public function test_stage_admin_only_sees_unassigned_members_already_in_their_stage(): void
    {
        $ids = $this->unassignedIds($this->stageAdminA);

        $this->assertContains($this->unassignedStageA->id, $ids);
        $this->assertNotContains($this->unassignedStageB->id, $ids);
        $this->assertNotContains($this->orphan->id, $ids);
        $this->assertNotContains($this->classMemberA->id, $ids);
    }

    public function test_servant_cannot_list_the_user_directory(): void
    {
        $this->authAs($this->servantA)
            ->getJson('/api/v1/users?role=member&unassigned=1&per_page=50')
            ->assertStatus(403);
    }

    public function test_stage_admin_can_assign_a_member_of_their_stage_to_a_class(): void
    {
        $response = $this->authAs($this->stageAdminA)
            ->postJson('/api/v1/classes/'.$this->classA->id.'/assign-member', [
                'user_id' => $this->unassignedStageA->id,
            ]);

        $response->assertOk();
        $this->assertSame($this->classA->id, $this->unassignedStageA->fresh()->class_id);
        $this->assertSame($this->stageA->id, $this->unassignedStageA->fresh()->stage_id);
    }

    public function test_stage_admin_cannot_claim_a_member_without_a_stage(): void
    {
        $this->authAs($this->stageAdminA)
            ->postJson('/api/v1/classes/'.$this->classA->id.'/assign-member', [
                'user_id' => $this->orphan->id,
            ])->assertStatus(403);

        $this->assertNull($this->orphan->fresh()->class_id);
    }

    public function test_stage_admin_cannot_claim_a_member_of_another_stage(): void
    {
        $this->authAs($this->stageAdminA)
            ->postJson('/api/v1/classes/'.$this->classA->id.'/assign-member', [
                'user_id' => $this->unassignedStageB->id,
            ])->assertStatus(403);

        $this->assertNull($this->unassignedStageB->fresh()->class_id);
    }

    public function test_stage_admin_cannot_move_a_member_into_another_stage_class(): void
    {
        $this->authAs($this->stageAdminA)
            ->postJson('/api/v1/classes/'.$this->classB->id.'/assign-member', [
                'user_id' => $this->unassignedStageA->id,
            ])->assertStatus(403);

        $this->assertNull($this->unassignedStageA->fresh()->class_id);
    }

    public function test_church_admin_can_assign_an_unanchored_member(): void
    {
        $this->authAs($this->admin)
            ->postJson('/api/v1/classes/'.$this->classA->id.'/assign-member', [
                'user_id' => $this->orphan->id,
            ])->assertOk();

        $this->assertSame($this->classA->id, $this->orphan->fresh()->class_id);
        $this->assertSame($this->stageA->id, $this->orphan->fresh()->stage_id);
    }

    public function test_servant_cannot_assign_members(): void
    {
        $this->authAs($this->servantA)
            ->postJson('/api/v1/classes/'.$this->classA->id.'/assign-member', [
                'user_id' => $this->unassignedStageA->id,
            ])->assertStatus(403);

        $this->assertNull($this->unassignedStageA->fresh()->class_id);
    }

    public function test_repeated_assignment_is_idempotent(): void
    {
        $this->authAs($this->stageAdminA)
            ->postJson('/api/v1/classes/'.$this->classA->id.'/assign-member', [
                'user_id' => $this->unassignedStageA->id,
            ])->assertOk();

        $this->authAs($this->stageAdminA)
            ->postJson('/api/v1/classes/'.$this->classA->id.'/assign-member', [
                'user_id' => $this->unassignedStageA->id,
            ])->assertOk();

        $this->assertSame($this->classA->id, $this->unassignedStageA->fresh()->class_id);
        $this->assertSame(
            1,
            User::query()->whereKey($this->unassignedStageA->id)->where('class_id', $this->classA->id)->count()
        );
    }
}
