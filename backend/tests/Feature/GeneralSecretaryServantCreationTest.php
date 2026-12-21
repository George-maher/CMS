<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Permission;
use App\Models\Stage;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * General Secretary (`admin`) provisioning policy.
 *
 * Business rules pinned here
 * --------------------------
 * 1. The General Secretary may only create `servant` accounts. Members,
 *    privileged peers and Stage Admins are refused server-side; the UI is not a
 *    security boundary and the endpoint is client-reachable.
 * 2. The church is always derived from the authenticated actor. A client
 *    `church_id` is ignored, never trusted.
 * 3. A servant is assigned to a stage (`users.stage_id`) from the actor's own
 *    church. Stage assignment is separate from class membership: the flow never
 *    accepts `class_id`, and assigning a stage must not create any class link.
 * 4. Only `admin` holds General Secretary authority. The legacy
 *    `assistant_admin` value is still recognised but grants nothing: it can
 *    neither provision accounts nor resolve General Secretary permissions.
 * 5. Stage Admins keep their existing member-creation capability, so the new
 *    rule is not a blanket block.
 */
class GeneralSecretaryServantCreationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Secretary@1234';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        Permission::clearCache();
    }

    /** @return array{0: Church, 1: Stage, 2: Classe} */
    private function tenant(string $suffix): array
    {
        $church = Church::factory()->create(['name' => 'Church '.$suffix]);
        $stage = Stage::factory()->forChurch($church)->create(['name' => 'Stage '.$suffix]);
        $classe = Classe::factory()->forChurch($church)
            ->state(['stage_id' => $stage->id])
            ->create(['name' => 'Class '.$suffix]);

        return [$church, $stage, $classe];
    }

    private function secretary(Church $church, UserRole $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'church_id' => $church->id,
            'application_status' => 'approved',
            'email_verified_at' => now(),
            'password' => Hash::make(self::PASSWORD),
        ]);
    }

    /** @return array<string, string> */
    private function auth(User $user): array
    {
        $token = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])->assertStatus(200)->json('data.token');

        $this->assertIsString($token);

        return ['Authorization' => 'Bearer '.$token];
    }

    /** @return array<string, mixed> */
    private function servantPayload(string $email, ?int $stageId = null): array
    {
        $payload = [
            'name' => 'New Servant',
            'email' => $email,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'role' => UserRole::Servant->value,
        ];

        if ($stageId !== null) {
            $payload['stage_id'] = $stageId;
        }

        return $payload;
    }

    /**
     * Only the church General Secretary. The legacy `assistant_admin` value is
     * not a General Secretary and is asserted separately as inert.
     *
     * @return array<int, UserRole>
     */
    private function generalSecretaryRoles(): array
    {
        return [UserRole::Admin];
    }

    /** @return array<string, mixed> */
    private function legacyAssistantPayload(string $email): array
    {
        return [
            'name' => 'Legacy Assistant',
            'email' => $email,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'role' => UserRole::Servant->value,
        ];
    }

    // =================================================================
    // Servant creation
    // =================================================================

    public function test_general_secretary_can_create_a_servant_in_their_own_stage(): void
    {
        [$churchA, $stageA] = $this->tenant('A');

        foreach ($this->generalSecretaryRoles() as $role) {
            $email = 'servant.'.$role->value.'@login.test';
            $secretary = $this->secretary($churchA, $role);

            $response = $this->withHeaders($this->auth($secretary))
                ->postJson('/api/v1/users', $this->servantPayload($email, $stageA->id));

            $response->assertStatus(201)
                ->assertJsonPath('data.role', UserRole::Servant->value)
                ->assertJsonPath('data.church_id', $churchA->id)
                ->assertJsonPath('data.stage_id', $stageA->id)
                ->assertJsonPath('data.stage.id', $stageA->id)
                ->assertJsonPath('data.class_id', null);

            $servant = User::where('email', $email)->firstOrFail();
            $this->assertSame($churchA->id, $servant->church_id);
            $this->assertSame($stageA->id, $servant->stage_id);
            $this->assertNull($servant->class_id, 'Stage assignment must not create class membership.');
            $this->assertSame($secretary->id, $servant->created_by);
        }
    }

    public function test_servant_can_be_created_without_a_stage(): void
    {
        [$churchA] = $this->tenant('A');

        foreach ($this->generalSecretaryRoles() as $role) {
            $email = 'stageless.'.$role->value.'@login.test';

            $this->withHeaders($this->auth($this->secretary($churchA, $role)))
                ->postJson('/api/v1/users', $this->servantPayload($email))
                ->assertStatus(201)
                ->assertJsonPath('data.stage_id', null)
                ->assertJsonPath('data.class_id', null);

            $this->assertDatabaseHas('users', [
                'email' => $email,
                'role' => UserRole::Servant->value,
                'church_id' => $churchA->id,
                'stage_id' => null,
            ]);
        }
    }

    public function test_client_supplied_church_id_is_ignored_and_actor_church_wins(): void
    {
        [$churchA, $stageA] = $this->tenant('A');
        [$churchB] = $this->tenant('B');

        foreach ($this->generalSecretaryRoles() as $role) {
            $email = 'spoofed.'.$role->value.'@login.test';

            $this->withHeaders($this->auth($this->secretary($churchA, $role)))
                ->postJson('/api/v1/users', $this->servantPayload($email, $stageA->id) + [
                    'church_id' => $churchB->id,
                ])
                ->assertStatus(201)
                ->assertJsonPath('data.church_id', $churchA->id);

            $this->assertDatabaseHas('users', [
                'email' => $email,
                'church_id' => $churchA->id,
                'stage_id' => $stageA->id,
            ]);
        }
    }

    public function test_legacy_assistant_admin_cannot_provision_accounts(): void
    {
        [$churchA] = $this->tenant('A');
        $legacy = $this->secretary($churchA, UserRole::AssistantAdmin);

        // Recognised role value, no authority: the permission gate refuses the
        // request before any validation or write happens.
        $this->withHeaders($this->auth($legacy))
            ->postJson('/api/v1/users', $this->legacyAssistantPayload('legacy.provision@login.test'))
            ->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'legacy.provision@login.test']);

        // The legacy role resolves no permissions at all, while admin does.
        $this->assertSame([], Permission::permissionsForUser($legacy->fresh()));
        $this->assertNotSame([], Permission::permissionsForUser($this->secretary($churchA, UserRole::Admin)));
    }

    // =================================================================
    // Refused targets
    // =================================================================

    public function test_general_secretary_cannot_create_a_member(): void
    {
        [$churchA, , $classA] = $this->tenant('A');

        foreach ($this->generalSecretaryRoles() as $role) {
            $email = 'member.'.$role->value.'@login.test';

            $this->withHeaders($this->auth($this->secretary($churchA, $role)))
                ->postJson('/api/v1/users', [
                    'name' => 'New Member',
                    'email' => $email,
                    'password' => self::PASSWORD,
                    'password_confirmation' => self::PASSWORD,
                    'role' => UserRole::Member->value,
                    'class_id' => $classA->id,
                ])
                ->assertStatus(403);

            $this->assertDatabaseMissing('users', ['email' => $email]);
        }
    }

    public function test_general_secretary_cannot_create_a_privileged_role(): void
    {
        [$churchA, $stageA] = $this->tenant('A');

        // `platform_admin` is not an accepted value on this endpoint at all, so
        // it fails validation before the General Secretary rule is reached. Both
        // outcomes are refusals; neither may write a row.
        $refusedRoles = [
            UserRole::Admin->value => 403,
            UserRole::AssistantAdmin->value => 403,
            UserRole::StageAdmin->value => 403,
            UserRole::PlatformAdmin->value => 422,
        ];

        foreach ($this->generalSecretaryRoles() as $actorRole) {
            foreach ($refusedRoles as $targetRole => $expectedStatus) {
                $email = 'refused.'.$actorRole->value.'.'.$targetRole.'@login.test';

                $this->withHeaders($this->auth($this->secretary($churchA, $actorRole)))
                    ->postJson('/api/v1/users', [
                        'name' => 'Refused Account',
                        'email' => $email,
                        'password' => self::PASSWORD,
                        'password_confirmation' => self::PASSWORD,
                        'role' => $targetRole,
                        'stage_id' => $stageA->id,
                    ])
                    ->assertStatus($expectedStatus);

                $this->assertDatabaseMissing('users', ['email' => $email]);
            }
        }
    }

    public function test_general_secretary_cannot_attach_a_class_to_a_servant(): void
    {
        [$churchA, , $classA] = $this->tenant('A');

        foreach ($this->generalSecretaryRoles() as $role) {
            $email = 'classed.'.$role->value.'@login.test';

            $this->withHeaders($this->auth($this->secretary($churchA, $role)))
                ->postJson('/api/v1/users', $this->servantPayload($email) + [
                    'class_id' => $classA->id,
                ])
                ->assertStatus(403);

            $this->assertDatabaseMissing('users', ['email' => $email]);
        }
    }

    // =================================================================
    // Stage ownership
    // =================================================================

    public function test_general_secretary_cannot_assign_a_stage_from_another_church(): void
    {
        [$churchA] = $this->tenant('A');
        [, $stageB] = $this->tenant('B');

        foreach ($this->generalSecretaryRoles() as $role) {
            $email = 'foreign.stage.'.$role->value.'@login.test';

            $this->withHeaders($this->auth($this->secretary($churchA, $role)))
                ->postJson('/api/v1/users', $this->servantPayload($email, $stageB->id))
                ->assertStatus(403);

            $this->assertDatabaseMissing('users', ['email' => $email]);
        }
    }

    public function test_a_stage_that_does_not_exist_is_a_validation_failure(): void
    {
        [$churchA] = $this->tenant('A');

        $this->withHeaders($this->auth($this->secretary($churchA, UserRole::Admin)))
            ->postJson('/api/v1/users', $this->servantPayload('ghost.stage@login.test', 999_999))
            ->assertStatus(422)
            ->assertJsonValidationErrors('stage_id');

        $this->assertDatabaseMissing('users', ['email' => 'ghost.stage@login.test']);
    }

    // =================================================================
    // Stage change after creation
    // =================================================================

    public function test_assigned_stage_can_be_changed_later(): void
    {
        [$churchA, $stageA] = $this->tenant('A');
        $secondStage = Stage::factory()->forChurch($churchA)->create(['name' => 'Stage A2']);

        $servant = User::factory()->create([
            'role' => UserRole::Servant,
            'church_id' => $churchA->id,
            'stage_id' => $stageA->id,
            'application_status' => 'approved',
            'email_verified_at' => now(),
        ]);

        foreach ($this->generalSecretaryRoles() as $role) {
            $this->withHeaders($this->auth($this->secretary($churchA, $role)))
                ->putJson("/api/v1/users/{$servant->id}", ['stage_id' => $secondStage->id])
                ->assertOk()
                ->assertJsonPath('data.stage_id', $secondStage->id)
                ->assertJsonPath('data.stage.id', $secondStage->id)
                ->assertJsonPath('data.class_id', null);

            $this->assertSame($secondStage->id, $servant->fresh()?->stage_id);
            $this->assertNull($servant->fresh()?->class_id);
        }
    }

    public function test_assigned_stage_can_be_cleared_later(): void
    {
        [$churchA, $stageA] = $this->tenant('A');

        $servant = User::factory()->create([
            'role' => UserRole::Servant,
            'church_id' => $churchA->id,
            'stage_id' => $stageA->id,
            'application_status' => 'approved',
            'email_verified_at' => now(),
        ]);

        $this->withHeaders($this->auth($this->secretary($churchA, UserRole::Admin)))
            ->putJson("/api/v1/users/{$servant->id}", ['stage_id' => null])
            ->assertOk()
            ->assertJsonPath('data.stage_id', null);

        $this->assertNull($servant->fresh()?->stage_id);
    }

    public function test_stage_change_to_another_churchs_stage_is_refused(): void
    {
        [$churchA, $stageA] = $this->tenant('A');
        [, $stageB] = $this->tenant('B');

        $servant = User::factory()->create([
            'role' => UserRole::Servant,
            'church_id' => $churchA->id,
            'stage_id' => $stageA->id,
            'application_status' => 'approved',
            'email_verified_at' => now(),
        ]);

        foreach ($this->generalSecretaryRoles() as $role) {
            $this->withHeaders($this->auth($this->secretary($churchA, $role)))
                ->putJson("/api/v1/users/{$servant->id}", ['stage_id' => $stageB->id])
                ->assertStatus(403);

            $this->assertSame($stageA->id, $servant->fresh()?->stage_id);
        }
    }

    // =================================================================
    // No hidden class membership
    // =================================================================

    public function test_servant_stage_assignment_creates_no_class_link(): void
    {
        [$churchA, $stageA, $classA] = $this->tenant('A');

        $this->withHeaders($this->auth($this->secretary($churchA, UserRole::Admin)))
            ->postJson('/api/v1/users', $this->servantPayload('unattached@login.test', $stageA->id))
            ->assertStatus(201);

        $servant = User::where('email', 'unattached@login.test')->firstOrFail();

        $this->assertNull($servant->class_id);
        $this->assertSame(0, DB::table('class_servant')->where('user_id', $servant->id)->count());
        $this->assertNull($classA->fresh()?->class_secretary_id);
    }

    // =================================================================
    // Stage list is church-scoped
    // =================================================================

    public function test_stage_list_only_contains_the_actors_church(): void
    {
        [$churchA, $stageA] = $this->tenant('A');
        [, $stageB] = $this->tenant('B');

        foreach ($this->generalSecretaryRoles() as $role) {
            $response = $this->withHeaders($this->auth($this->secretary($churchA, $role)))
                ->getJson('/api/v1/stages')
                ->assertOk();

            /** @var array<int, array<string, mixed>> $stages */
            $stages = $response->json('data');
            $ids = array_map(static fn (array $stage): int => (int) $stage['id'], $stages);

            $this->assertContains($stageA->id, $ids);
            $this->assertNotContains($stageB->id, $ids, 'A foreign church stage must never be selectable.');
        }
    }

    // =================================================================
    // Regression: other roles keep their capabilities
    // =================================================================

    public function test_stage_admin_can_still_create_a_member_in_their_stage(): void
    {
        [$churchA, $stageA, $classA] = $this->tenant('A');

        $stageAdmin = User::factory()->create([
            'role' => UserRole::StageAdmin,
            'church_id' => $churchA->id,
            'stage_id' => $stageA->id,
            'application_status' => 'approved',
            'email_verified_at' => now(),
            'password' => Hash::make(self::PASSWORD),
        ]);

        $this->withHeaders($this->auth($stageAdmin))
            ->postJson('/api/v1/users', [
                'name' => 'Stage Member',
                'email' => 'stage.member@login.test',
                'password' => self::PASSWORD,
                'password_confirmation' => self::PASSWORD,
                'role' => UserRole::Member->value,
                'class_id' => $classA->id,
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('users', [
            'email' => 'stage.member@login.test',
            'role' => UserRole::Member->value,
            'church_id' => $churchA->id,
            'class_id' => $classA->id,
        ]);
    }

    // =================================================================
    // Role parity
    // =================================================================

    public function test_admin_and_legacy_assistant_admin_resolve_different_permissions(): void
    {
        [$churchA] = $this->tenant('A');

        $admin = $this->secretary($churchA, UserRole::Admin);
        $legacy = $this->secretary($churchA, UserRole::AssistantAdmin);

        $adminKeys = Permission::permissionsForUser($admin);
        $legacyKeys = Permission::permissionsForUser($legacy);

        sort($adminKeys);

        $this->assertNotSame([], $adminKeys, 'admin must resolve its default permission set.');
        $this->assertSame([], $legacyKeys, 'The retired assistant_admin value must resolve no permissions.');

        // The seeded mapping must not resurrect a legacy grant either: the
        // seeder writes no `role_permission` rows for the retired value.
        $persistedLegacy = DB::table('role_permission')
            ->where('role_name', UserRole::AssistantAdmin->value)
            ->count();
        $this->assertSame(0, $persistedLegacy);

        // And the assignment-driven assistant types are absent from the
        // role-level defaults as well: they can only act through an explicit
        // `assistant_assignments` row.
        $this->assertArrayNotHasKey(UserRole::AssistantGeneralSecretary->value, Permission::defaultRolePermissions());
        $this->assertArrayNotHasKey(UserRole::AssistantStageAdmin->value, Permission::defaultRolePermissions());
        $this->assertArrayNotHasKey(UserRole::AssistantAdmin->value, Permission::defaultRolePermissions());
    }
}
