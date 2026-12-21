<?php

namespace Tests\Feature;

use App\Enums\RoleChangeReason;
use App\Enums\UserRole;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Event;
use App\Models\Stage;
use App\Models\User;
use App\Policies\EventPolicy;
use App\Services\EventAuthorizationService;
use App\Services\RoleAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression suite for the legacy `assistant_admin` event-list exposure.
 *
 * The role-integrity refactor made `assistant_admin` inert: it derives no
 * authority from the role value, cannot hold an `assistant_assignments` row
 * (the table's type enum only admits the two split assistant roles and its
 * validating trigger rejects every other combination), and therefore has no
 * organizational scope.
 *
 * The event API did not follow that model. `EventAuthorizationService` treated
 * only `admin` as the General Secretary tier, so a legacy `assistant_admin`
 * fell through to the church-wide branch of `EventService::list()` and could
 * read every event of its church (including single-event detail through
 * `GET /events/{id}`).
 *
 * These tests pin the corrected, fail-closed behaviour and, at the same time,
 * prove that the roles who legitimately own event reads keep them.
 */
class EventLegacyAssistantAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{church: Church, stage: Stage, classe: Classe} */
    private function tenant(string $suffix = 'A'): array
    {
        $church = Church::factory()->create(['name' => 'Church '.$suffix]);
        $stage = Stage::factory()->forChurch($church)->create(['name' => 'Stage '.$suffix]);
        $classe = Classe::factory()->forChurch($church)
            ->state(['stage_id' => $stage->id])
            ->create(['name' => 'Class '.$suffix]);

        return compact('church', 'stage', 'classe');
    }

    /** @param array<string, mixed> $overrides */
    private function makeUser(UserRole $role, ?int $churchId, ?int $stageId = null, ?int $classId = null, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'church_id' => $churchId,
            'stage_id' => $stageId,
            'class_id' => $classId,
            'scope' => $role->defaultScope()->value,
            'application_status' => 'approved',
            'is_active' => true,
            'email_verified_at' => now(),
        ], $overrides));
    }

    /** @return array<string, string> */
    private function headersFor(User $user): array
    {
        $token = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertStatus(200)->json('data.token');

        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * The exact defect: the actor belongs to the same church as the event, so
     * the tenant scope does not hide it and the legacy church-wide fallback
     * returned it.
     */
    public function test_legacy_assistant_admin_cannot_read_events_of_its_own_church(): void
    {
        $t = $this->tenant();
        $event = Event::factory()->create([
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
        ]);
        $assistant = $this->makeUser(UserRole::AssistantAdmin, $t['church']->id);
        $headers = $this->headersFor($assistant);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events')
            ->assertStatus(403);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events/'.$event->id)
            ->assertStatus(403);
    }

    public function test_legacy_assistant_admin_cannot_use_the_assigned_events_endpoint(): void
    {
        $t = $this->tenant();
        $assistant = $this->makeUser(UserRole::AssistantAdmin, $t['church']->id);

        $this->withHeaders($this->headersFor($assistant))
            ->getJson('/api/v1/events/my-assigned')
            ->assertStatus(403);
    }

    /**
     * The policy is the gate other code paths (and Blade/nav rendering) use,
     * so it must agree with the HTTP layer instead of drifting from it.
     */
    public function test_legacy_assistant_admin_is_denied_by_the_event_policy(): void
    {
        $t = $this->tenant();
        $assistant = $this->makeUser(UserRole::AssistantAdmin, $t['church']->id);

        $authorization = app(EventAuthorizationService::class);

        $this->assertFalse($authorization->canViewAny($assistant));
        $this->assertFalse(app(EventPolicy::class)->viewAny($assistant));
    }

    /**
     * An *assigned* Assistant Stage Admin is a stage-scoped delegate: the role
     * model restricts it to the stage carried by its assignment.
     */
    public function test_assigned_assistant_stage_admin_reads_only_its_stage(): void
    {
        $t = $this->tenant();
        $siblingStage = Stage::factory()->forChurch($t['church'])->create(['name' => 'Sibling Stage']);

        $ownEvent = Event::factory()->create([
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
        ]);
        $siblingEvent = Event::factory()->create([
            'church_id' => $t['church']->id,
            'stage_id' => $siblingStage->id,
        ]);

        $admin = $this->makeUser(UserRole::Admin, $t['church']->id);
        $principal = $this->makeUser(UserRole::StageAdmin, $t['church']->id, $t['stage']->id);
        $assistant = $this->makeUser(UserRole::Member, $t['church']->id, $t['stage']->id, $t['classe']->id);

        app(RoleAssignmentService::class)->assign(
            target: $assistant,
            newRole: UserRole::AssistantStageAdmin,
            reason: RoleChangeReason::Promotion,
            actor: $admin,
            placement: [
                'principal_user_id' => $principal->id,
                'stage_id' => $t['stage']->id,
            ],
        );

        $assistant->refresh();
        $this->assertSame(UserRole::AssistantStageAdmin, $assistant->role);

        $headers = $this->headersFor($assistant);

        $listed = $this->withHeaders($headers)
            ->getJson('/api/v1/events')
            ->assertStatus(200);

        /** @var array<int, array<string, mixed>> $events */
        $events = (array) $listed->json('data');
        $listedIds = array_map(static fn (array $row): int => (int) $row['id'], $events);

        $this->assertContains($ownEvent->id, $listedIds);
        $this->assertNotContains($siblingEvent->id, $listedIds);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events/'.$siblingEvent->id)
            ->assertStatus(403);
    }

    /**
     * Guardrail against over-blocking: a Stage Admin keeps a stage-scoped read
     * of its own stage and stays unable to read a sibling stage or the detail
     * of an event outside it.
     */
    public function test_stage_admin_keeps_stage_scoped_event_reads(): void
    {
        $t = $this->tenant();
        $otherStage = Stage::factory()->forChurch($t['church'])->create(['name' => 'Sibling Stage']);

        $ownEvent = Event::factory()->create([
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
        ]);
        $siblingEvent = Event::factory()->create([
            'church_id' => $t['church']->id,
            'stage_id' => $otherStage->id,
        ]);

        $stageAdmin = $this->makeUser(UserRole::StageAdmin, $t['church']->id, $t['stage']->id);
        $headers = $this->headersFor($stageAdmin);

        $listed = $this->withHeaders($headers)
            ->getJson('/api/v1/events')
            ->assertStatus(200);

        /** @var array<int, array<string, mixed>> $events */
        $events = (array) $listed->json('data');
        $listedIds = array_map(static fn (array $row): int => (int) $row['id'], $events);

        $this->assertContains($ownEvent->id, $listedIds);
        $this->assertNotContains($siblingEvent->id, $listedIds);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events/'.$ownEvent->id)
            ->assertStatus(200);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events/'.$siblingEvent->id)
            ->assertStatus(403);
    }
}
