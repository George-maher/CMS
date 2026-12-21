<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserScope;
use App\Models\AssistantAssignment;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Permission;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Phase 6 — regression coverage for
 * `GET /api/v1/users/my-class-servants` (and its `/structure/` alias).
 *
 * The endpoint used to fail with
 *
 *   TypeError: StructureController::{closure}(): Argument #1 ($q) must be of
 *   type Illuminate\Database\Eloquent\Builder, Illuminate\Database\Query\Builder
 *   given
 *
 * because `whereIn($column, Closure)` hands the closure a Query Builder
 * subquery, not an Eloquent Builder. The first test below pins the exact
 * condition that reproduced the 500 (a servant who actually belongs to a
 * class); the response is empty only when the actor has no class, which is why
 * the defect had been invisible.
 *
 * Every other test in this file pins the data scope returned for each role and
 * the tenant boundary, so a fix can never be traded for a widened endpoint.
 */
class MyClassServantsEndpointTest extends TestCase
{
    use RefreshDatabase;

    private Church $churchA;

    private Church $churchB;

    private Stage $stageA1;

    private Stage $stageA2;

    private Stage $stageB1;

    private Classe $classA1;

    private Classe $classA2;

    private Classe $classB1;

    /** @var array<string, User> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->churchA = Church::factory()->create(['name' => 'Church A']);
        $this->churchB = Church::factory()->create(['name' => 'Church B']);

        $this->stageA1 = Stage::factory()->forChurch($this->churchA)->create(['name' => 'Stage A1']);
        $this->stageA2 = Stage::factory()->forChurch($this->churchA)->create(['name' => 'Stage A2']);
        $this->stageB1 = Stage::factory()->forChurch($this->churchB)->create(['name' => 'Stage B1']);

        $this->classA1 = Classe::factory()->forChurch($this->churchA)->create([
            'stage_id' => $this->stageA1->id,
            'name' => 'Class A1',
        ]);
        $this->classA2 = Classe::factory()->forChurch($this->churchA)->create([
            'stage_id' => $this->stageA2->id,
            'name' => 'Class A2',
        ]);
        $this->classB1 = Classe::factory()->forChurch($this->churchB)->create([
            'stage_id' => $this->stageB1->id,
            'name' => 'Class B1',
        ]);

        $this->users['servantA1'] = $this->makeUser(UserRole::Servant, $this->churchA, $this->stageA1, $this->classA1);
        $this->users['servantA1b'] = $this->makeUser(UserRole::Servant, $this->churchA, $this->stageA1, $this->classA1);
        $this->users['servantA2'] = $this->makeUser(UserRole::Servant, $this->churchA, $this->stageA2, $this->classA2);
        $this->users['servantB1'] = $this->makeUser(UserRole::Servant, $this->churchB, $this->stageB1, $this->classB1);
        $this->users['servantNoClass'] = $this->makeUser(UserRole::Servant, $this->churchA, null, null);

        $this->classA1->servants()->attach($this->users['servantA1']->id);
        $this->classA1->servants()->attach($this->users['servantA1b']->id);
        $this->classA2->servants()->attach($this->users['servantA2']->id);
        $this->classB1->servants()->attach($this->users['servantB1']->id);

        $this->users['memberA1'] = $this->makeUser(UserRole::Member, $this->churchA, $this->stageA1, $this->classA1);
        $this->users['memberNoClass'] = $this->makeUser(UserRole::Member, $this->churchA, $this->stageA1, null);
        $this->users['stageAdminA1'] = $this->makeUser(UserRole::StageAdmin, $this->churchA, $this->stageA1, null);
        $this->users['stageSecretaryA1'] = $this->makeUser(UserRole::StageSecretary, $this->churchA, $this->stageA1, null);
        $this->users['stageAdminB1'] = $this->makeUser(UserRole::StageAdmin, $this->churchB, $this->stageB1, null);
        $this->users['adminA'] = $this->makeUser(UserRole::Admin, $this->churchA, null, null);
        $this->users['platformAdmin'] = User::factory()->create([
            'role' => UserRole::PlatformAdmin,
            'church_id' => null,
            'class_id' => null,
            'stage_id' => null,
            'scope' => UserScope::Church->value,
            'application_status' => 'approved',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        // The retired legacy value: a recognised role that grants nothing.
        $this->users['legacyAssistant'] = $this->makeUser(UserRole::AssistantAdmin, $this->churchA, null, null);

        // A properly delegated Assistant General Secretary: church scope, but no
        // class of its own, so this class-scoped endpoint stays empty for them.
        $this->users['agsAssigned'] = $this->makeUser(UserRole::AssistantGeneralSecretary, $this->churchA, null, null);
        AssistantAssignment::create([
            'assistant_user_id' => $this->users['agsAssigned']->id,
            'principal_user_id' => $this->users['adminA']->id,
            'assistant_type' => UserRole::AssistantGeneralSecretary->value,
            'church_id' => $this->churchA->id,
            'stage_id' => null,
            'delegated_permissions' => ['view_users', 'manage_users'],
            'assignment_status' => 'active',
            'assigned_by' => $this->users['adminA']->id,
            'assigned_at' => now(),
        ]);

        $this->users['agsUnassigned'] = $this->makeUser(UserRole::AssistantGeneralSecretary, $this->churchA, null, null);

        // A properly delegated Assistant Stage Admin: stage scope A1.
        $this->users['asaAssigned'] = $this->makeUser(UserRole::AssistantStageAdmin, $this->churchA, $this->stageA1, null);
        AssistantAssignment::create([
            'assistant_user_id' => $this->users['asaAssigned']->id,
            'principal_user_id' => $this->users['stageAdminA1']->id,
            'assistant_type' => UserRole::AssistantStageAdmin->value,
            'church_id' => $this->churchA->id,
            'stage_id' => $this->stageA1->id,
            'delegated_permissions' => ['view_users'],
            'assignment_status' => 'active',
            'assigned_by' => $this->users['stageAdminA1']->id,
            'assigned_at' => now(),
        ]);

        $this->users['asaUnassigned'] = $this->makeUser(UserRole::AssistantStageAdmin, $this->churchA, $this->stageA1, null);

        Permission::clearCache();
    }

    private function makeUser(UserRole $role, ?Church $church, ?Stage $stage, ?Classe $classe): User
    {
        return User::factory()->create([
            'role' => $role,
            'church_id' => $church?->id,
            'stage_id' => $stage?->id,
            'class_id' => $classe?->id,
            'scope' => $role->defaultScope()->value,
            'application_status' => 'approved',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function fetch(User $actor, string $path = '/api/v1/users/my-class-servants'): TestResponse
    {
        return $this->actingAs($actor)
            ->withHeaders(['Accept' => 'application/json'])
            ->getJson($path);
    }

    /**
     * @return array<int, int>
     */
    private function returnedIds(TestResponse $response): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $response->json('data') ?? [];

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * The original defect: a servant who really is in a class hit the typed
     * closure and received HTTP 500. It must now return the roster.
     */
    public function test_servant_with_a_class_gets_the_class_roster_instead_of_http_500(): void
    {
        $response = $this->fetch($this->users['servantA1']);

        $response->assertOk();
        $response->assertJsonPath('success', true);

        $ids = $this->returnedIds($response);
        sort($ids);

        $expected = [$this->users['servantA1']->id, $this->users['servantA1b']->id];
        sort($expected);

        $this->assertSame($expected, $ids);
    }

    public function test_both_route_aliases_are_served_by_the_same_authorized_scope(): void
    {
        foreach (['/api/v1/users/my-class-servants', '/api/v1/structure/my-class-servants'] as $path) {
            $response = $this->fetch($this->users['servantA1'], $path);
            $response->assertOk();

            $ids = $this->returnedIds($response);
            $this->assertContains($this->users['servantA1']->id, $ids, "alias {$path} lost the class roster");
        }
    }

    public function test_servant_sees_only_their_own_class_and_only_allowlisted_columns(): void
    {
        $response = $this->fetch($this->users['servantA2']);

        $response->assertOk();
        $this->assertSame([$this->users['servantA2']->id], $this->returnedIds($response));

        /** @var array<string, mixed> $row */
        $row = $response->json('data.0');
        $this->assertSame(
            ['id', 'name', 'email', 'phone'],
            array_keys($row),
            'the endpoint must expose only the contact allowlist, never the user row.'
        );
    }

    public function test_servant_without_a_class_gets_an_empty_list(): void
    {
        $response = $this->fetch($this->users['servantNoClass']);

        $response->assertOk();
        $this->assertSame([], $this->returnedIds($response));
    }

    public function test_member_reaches_their_own_class_contacts_only(): void
    {
        $response = $this->fetch($this->users['memberA1']);

        $response->assertOk();

        $ids = $this->returnedIds($response);
        sort($ids);

        $expected = [$this->users['servantA1']->id, $this->users['servantA1b']->id];
        sort($expected);

        $this->assertSame($expected, $ids);
        $this->assertNotContains($this->users['servantA2']->id, $ids);
    }

    public function test_member_without_a_class_gets_an_empty_list(): void
    {
        $response = $this->fetch($this->users['memberNoClass']);

        $response->assertOk();
        $this->assertSame([], $this->returnedIds($response));
    }

    public function test_stage_admin_is_confined_to_their_own_stage(): void
    {
        $response = $this->fetch($this->users['stageAdminA1']);

        $response->assertOk();

        $ids = $this->returnedIds($response);
        sort($ids);

        $expected = [$this->users['servantA1']->id, $this->users['servantA1b']->id];
        sort($expected);

        $this->assertSame($expected, $ids, 'stage admin must see every servant of its stage, and nothing else.');
        $this->assertNotContains($this->users['servantA2']->id, $ids, 'another stage of the same church is out of scope.');
        $this->assertNotContains($this->users['servantB1']->id, $ids, 'another church is out of scope.');
    }

    public function test_stage_secretary_has_the_same_stage_bound_scope(): void
    {
        $response = $this->fetch($this->users['stageSecretaryA1']);

        $response->assertOk();

        $ids = $this->returnedIds($response);
        $this->assertContains($this->users['servantA1']->id, $ids);
        $this->assertNotContains($this->users['servantA2']->id, $ids);
        $this->assertNotContains($this->users['servantB1']->id, $ids);
    }

    public function test_stage_admin_of_another_church_never_receives_foreign_servants(): void
    {
        $response = $this->fetch($this->users['stageAdminB1']);

        $response->assertOk();
        $this->assertSame([$this->users['servantB1']->id], $this->returnedIds($response));

        $this->assertNotContains($this->users['servantA1']->id, $this->returnedIds($response));
        $this->assertNotContains($this->users['servantA1b']->id, $this->returnedIds($response));
    }

    public function test_legacy_assistant_admin_is_inert_and_receives_nothing(): void
    {
        $response = $this->fetch($this->users['legacyAssistant']);

        $response->assertOk();
        $this->assertSame([], $this->returnedIds($response));
    }

    public function test_assigned_and_unassigned_assistants_do_not_gain_a_class_roster(): void
    {
        foreach (['agsAssigned', 'agsUnassigned', 'asaAssigned', 'asaUnassigned'] as $key) {
            $response = $this->fetch($this->users[$key]);

            $response->assertOk();
            $this->assertSame(
                [],
                $this->returnedIds($response),
                "{$key} must not inherit a class roster from this endpoint."
            );
        }
    }

    public function test_general_secretary_and_platform_admin_receive_no_class_roster(): void
    {
        foreach (['adminA', 'platformAdmin'] as $key) {
            $response = $this->fetch($this->users[$key]);

            $response->assertOk();
            $this->assertSame([], $this->returnedIds($response));
        }
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->withHeaders(['Accept' => 'application/json'])
            ->getJson('/api/v1/users/my-class-servants')
            ->assertStatus(401);
    }

    public function test_pending_user_is_blocked_by_the_approval_gate(): void
    {
        $pending = $this->makeUser(UserRole::Servant, $this->churchA, $this->stageA1, $this->classA1);
        $pending->update(['application_status' => 'pending']);

        $this->fetch($pending)->assertStatus(403)->assertJsonPath('code', 'APPLICATION_PENDING');
    }
}
