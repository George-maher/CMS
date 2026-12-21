<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Attendance;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Read-authorization regression for the two attendance read endpoints.
 *
 *   GET /api/v1/attendances/history/{userId?}
 *   GET /api/v1/attendances/stats/{userId?}
 *
 * Why this file exists:
 *
 * Both endpoints used to decide authorization with a hand-written if/elseif
 * chain that enumerated roles. It was correct only by accident:
 * User::isStageAdmin() returns true for StageSecretary as well as StageAdmin,
 * so the stage check did run for secretaries. Nothing enforced that coupling.
 * A role added to UserScope but not to the chain — or a future change to
 * isStageAdmin() — would have silently authorised reads across stages.
 *
 * The target id is now resolved by ScopeResolver::canAccessUser() alone, with
 * a denied request falling back to the caller's own id.
 *
 * Every test below either attempts a cross-scope read and asserts that the
 * target owns none of the returned rows, or is the positive control proving
 * the endpoint still serves legitimate data. Without the controls, a test
 * that asserts "no rows" would pass even if the endpoint were broken or
 * blanket-denying.
 */
class AttendanceReadAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Church $church;

    private Church $otherChurch;

    private Stage $stageA;

    private Stage $stageB;

    private Classe $classA;

    private Classe $classB;

    private User $stageSecretaryA;

    private User $stageAdminA;

    private User $servantA;

    private User $memberA;

    private User $memberB;

    private User $memberOtherChurch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->church = Church::factory()->create(['name' => 'Attendance Auth Church']);
        $this->otherChurch = Church::factory()->create(['name' => 'Attendance Auth Other Church']);

        $this->stageA = Stage::factory()->forChurch($this->church)->create(['name' => 'Auth Stage A']);
        $this->stageB = Stage::factory()->forChurch($this->church)->create(['name' => 'Auth Stage B']);

        $this->classA = Classe::factory()->forChurch($this->church)
            ->state(['stage_id' => $this->stageA->id])->create(['name' => 'Auth Class A']);
        $this->classB = Classe::factory()->forChurch($this->church)
            ->state(['stage_id' => $this->stageB->id])->create(['name' => 'Auth Class B']);

        // Principals. The secretary carries an explicit stage_id, which is how
        // ScopeResolver::stageIdForUser() resolves the Stage scope.
        $this->stageSecretaryA = $this->makeUser(UserRole::StageSecretary, $this->church, [
            'stage_id' => $this->stageA->id,
        ]);
        $this->stageAdminA = $this->makeUser(UserRole::StageAdmin, $this->church, [
            'stage_id' => $this->stageA->id,
        ]);
        $this->servantA = $this->makeUser(UserRole::Servant, $this->church, [
            'class_id' => $this->classA->id,
        ]);

        // Members resolve their stage through the class, so stage_id is left
        // null on purpose — that is the path userStageId() walks for them.
        $this->memberA = $this->makeUser(UserRole::Member, $this->church, [
            'class_id' => $this->classA->id,
        ]);
        $this->memberB = $this->makeUser(UserRole::Member, $this->church, [
            'class_id' => $this->classB->id,
        ]);
        $this->memberOtherChurch = $this->makeUser(UserRole::Member, $this->otherChurch);

        // Distinct, non-overlapping attendance so a leak is unambiguous.
        $this->recordAttendance($this->memberA, 1);
        $this->recordAttendance($this->memberB, 3);
    }

    public function test_member_can_read_own_history(): void
    {
        $response = $this->getJson(
            '/api/v1/attendances/history/'.$this->memberA->id,
            $this->headers($this->memberA)
        );

        $response->assertStatus(200);
        $this->assertSame(
            [$this->memberA->id],
            $this->historyUserIds($response->json('data')),
            'A member must still be able to read their own attendance history.'
        );
    }

    public function test_member_cannot_read_another_members_history(): void
    {
        $response = $this->getJson(
            '/api/v1/attendances/history/'.$this->memberB->id,
            $this->headers($this->memberA)
        );

        $response->assertStatus(200);
        $this->assertNotContains(
            $this->memberB->id,
            $this->historyUserIds($response->json('data')),
            'A member read another member\'s attendance history.'
        );
    }

    public function test_stage_secretary_can_read_history_of_member_in_own_stage(): void
    {
        $response = $this->getJson(
            '/api/v1/attendances/history/'.$this->memberA->id,
            $this->headers($this->stageSecretaryA)
        );

        $response->assertStatus(200);
        $this->assertContains(
            $this->memberA->id,
            $this->historyUserIds($response->json('data')),
            'A stage secretary must be able to read attendance for their own stage.'
        );
    }

    public function test_stage_secretary_cannot_read_foreign_stage_member_history(): void
    {
        $response = $this->getJson(
            '/api/v1/attendances/history/'.$this->memberB->id,
            $this->headers($this->stageSecretaryA)
        );

        $response->assertStatus(200);
        $this->assertNotContains(
            $this->memberB->id,
            $this->historyUserIds($response->json('data')),
            'A stage secretary read attendance from another stage.'
        );
    }

    public function test_stage_admin_cannot_read_foreign_stage_member_history(): void
    {
        $response = $this->getJson(
            '/api/v1/attendances/history/'.$this->memberB->id,
            $this->headers($this->stageAdminA)
        );

        $response->assertStatus(200);
        $this->assertNotContains(
            $this->memberB->id,
            $this->historyUserIds($response->json('data')),
            'A stage admin read attendance from another stage.'
        );
    }

    public function test_servant_cannot_read_history_of_member_outside_their_class(): void
    {
        $response = $this->getJson(
            '/api/v1/attendances/history/'.$this->memberB->id,
            $this->headers($this->servantA)
        );

        $response->assertStatus(200);
        $this->assertNotContains(
            $this->memberB->id,
            $this->historyUserIds($response->json('data')),
            'A servant read attendance for a member outside their class.'
        );
    }

    public function test_servant_can_read_history_of_member_in_their_class(): void
    {
        $response = $this->getJson(
            '/api/v1/attendances/history/'.$this->memberA->id,
            $this->headers($this->servantA)
        );

        $response->assertStatus(200);
        $this->assertContains(
            $this->memberA->id,
            $this->historyUserIds($response->json('data')),
            'A servant must be able to read attendance for their own class.'
        );
    }

    public function test_church_admin_cannot_read_history_from_another_church(): void
    {
        $admin = $this->makeUser(UserRole::Admin, $this->church);

        $response = $this->getJson(
            '/api/v1/attendances/history/'.$this->memberOtherChurch->id,
            $this->headers($admin)
        );

        $response->assertStatus(200);
        $this->assertNotContains(
            $this->memberOtherChurch->id,
            $this->historyUserIds($response->json('data')),
            'A church admin read attendance belonging to another church.'
        );
    }

    public function test_church_admin_can_read_history_within_their_church(): void
    {
        $admin = $this->makeUser(UserRole::Admin, $this->church);

        $response = $this->getJson(
            '/api/v1/attendances/history/'.$this->memberB->id,
            $this->headers($admin)
        );

        $response->assertStatus(200);
        $this->assertContains(
            $this->memberB->id,
            $this->historyUserIds($response->json('data')),
            'A church admin must retain church-wide read access.'
        );
    }

    public function test_stage_secretary_stats_do_not_disclose_foreign_stage_member(): void
    {
        $response = $this->getJson(
            '/api/v1/attendances/stats/'.$this->memberB->id,
            $this->headers($this->stageSecretaryA)
        );

        $response->assertStatus(200);
        $this->assertNotSame(
            3,
            $response->json('data.total_attendances'),
            'A stage secretary received another stage member\'s attendance total.'
        );
        $this->assertSame(
            0,
            $response->json('data.total_attendances'),
            'A denied stats request must fall back to the caller\'s own (empty) total.'
        );
    }

    public function test_stage_secretary_stats_are_served_for_own_stage_member(): void
    {
        $response = $this->getJson(
            '/api/v1/attendances/stats/'.$this->memberA->id,
            $this->headers($this->stageSecretaryA)
        );

        $response->assertStatus(200);
        $this->assertSame(
            1,
            $response->json('data.total_attendances'),
            'A stage secretary must receive the correct total for their own stage.'
        );
    }

    /**
     * @return array<string, string>
     */
    private function headers(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('attendance-auth-test')->plainTextToken];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function makeUser(UserRole $role, Church $church, array $extra = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'church_id' => $church->id,
        ], $extra));
    }

    private function recordAttendance(User $member, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            Attendance::create([
                'user_id' => $member->id,
                'recorded_by' => $this->servantA->id,
                'class_year_id' => $member->class_id,
                'attended_at' => now()->subDays($i),
                'method' => 'qr',
                'church_id' => $this->church->id,
            ]);
        }
    }

    /**
     * @return array<int, int>
     */
    private function historyUserIds(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($row): ?int => is_array($row) && isset($row['user']['id']) && is_numeric($row['user']['id'])
                ? (int) $row['user']['id']
                : null,
            $data
        )));
    }
}
