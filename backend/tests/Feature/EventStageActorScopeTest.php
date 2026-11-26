<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Classe;
use App\Models\Event;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventStageActorScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
    }

    /** @return array{church: Church, stage: Stage, classe: Classe} */
    private function tenant(string $suffix): array
    {
        $church = \App\Models\Church::factory()->create(['name' => 'Church '.$suffix]);
        $stage = Stage::factory()->forChurch($church)->create(['name' => 'Stage '.$suffix]);
        $classe = Classe::factory()->forChurch($church)
            ->state(['stage_id' => $stage->id])
            ->create(['name' => 'Class '.$suffix]);

        return [$church, $stage, $classe];
    }

    /** @return array{church: Church, stage: Stage, admin: User} */
    private function stageAdmin(string $churchSuffix, string $stageSuffix): array
    {
        [$church, $stage] = $this->tenant($churchSuffix.'-'.$stageSuffix);
        $admin = User::factory()->create([
            'role' => UserRole::StageAdmin->value,
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'application_status' => 'approved',
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
        ]);

        return [$church, $stage, $admin];
    }

    /** @return array{church: Church, stage: Stage, classe: Classe, servant: User} */
    private function servant(string $churchSuffix, string $stageSuffix, string $classeSuffix): array
    {
        [$church, $stage, $classe] = $this->tenant($churchSuffix.'-'.$stageSuffix);
        $servant = User::factory()->create([
            'role' => UserRole::Servant->value,
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'class_id' => $classe->id,
            'application_status' => 'approved',
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
        ]);

        return [$church, $stage, $classe, $servant];
    }

    /** @return array{church: Church, stage: Stage, classe: Classe, member: User} */
    private function member(string $churchSuffix, string $stageSuffix, string $classeSuffix): array
    {
        [$church, $stage, $classe] = $this->tenant($churchSuffix.'-'.$stageSuffix);
        $m = User::factory()->create([
            'role' => UserRole::Member->value,
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'class_id' => $classe->id,
            'application_status' => 'approved',
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
        ]);

        return [$church, $stage, $classe, $m];
    }

    /** @return array{church: Church, stage: Stage, admin: User, servant: User} */
    private function stageAdminWithServant(string $churchSuffix, string $stageSuffix): array
    {
        [$church, $stage, $admin] = $this->stageAdmin($churchSuffix, $stageSuffix);
        $servant = User::factory()->create([
            'role' => UserRole::Servant->value,
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'class_id' => null,
            'application_status' => 'approved',
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
        ]);

        return [$church, $stage, $admin, $servant];
    }

    /** Helper: login as a user and return auth headers */
    private function authHeaders(User $user): array
    {
        $token = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertStatus(200)->json('data.token');

        return ['Authorization' => 'Bearer '.$token];
    }

    // =================================================================
    // A. Stage Admin: same-stage create/view/edit/delete
    // =================================================================

    public function test_stage_admin_can_create_event_in_own_stage(): void
    {
        [$church, $stage, $admin] = $this->stageAdmin('A', 'A1');

        $this->withHeaders($this->authHeaders($admin))
            ->postJson('/api/v1/events', [
                'name' => 'Own Stage Event',
                'type' => 'service',
                'is_active' => true,
                'class_id' => $admin->class_id,
            ])->assertStatus(201);

        $this->assertDatabaseHas('events', [
            'name' => 'Own Stage Event',
            'church_id' => $church->id,
            'stage_id' => $stage->id,
        ]);
    }

    public function test_stage_admin_can_view_own_stage_events(): void
    {
        [$church, $stage, $admin] = $this->stageAdmin('A', 'A1');
        Event::factory()->create(['church_id' => $church->id, 'stage_id' => $stage->id, 'is_active' => true]);

        $res = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/v1/events');
        $res->assertStatus(200);
        // The actor's own stage events; assert at least the owned one is present.
        $res->assertJsonCount(1, 'data', 'Expected 1 event in own stage');
    }

    public function test_stage_admin_can_update_own_stage_event(): void
    {
        [$church, $stage, $admin] = $this->stageAdmin('A', 'A1');
        $event = Event::factory()->create(['church_id' => $church->id, 'stage_id' => $stage->id, 'is_active' => true]);

        $this->withHeaders($this->authHeaders($admin))
            ->putJson('/api/v1/events/'.$event->id, ['name' => 'Renamed'])
            ->assertStatus(200);

        $this->assertDatabaseHas('events', ['id' => $event->id, 'name' => 'Renamed']);
    }

    public function test_stage_admin_cannot_delete_foreign_stage_event(): void
    {
        [$churchA, $stageA, $adminA] = $this->stageAdmin('A', 'A1');
        [$churchB, $stageB] = $this->tenant('B');
        $event = Event::factory()->create(['church_id' => $churchB->id, 'stage_id' => $stageB->id, 'is_active' => true]);

        $this->withHeaders($this->authHeaders($adminA))
            ->deleteJson('/api/v1/events/'.$event->id)
            ->assertStatus(404);

        $this->assertDatabaseHas('events', ['id' => $event->id, 'church_id' => $churchB->id]);
    }

    // =================================================================
    // B. Servant: stage-wide list, class-bounded create/edit
    // =================================================================

    public function test_servant_can_list_stage_events(): void
    {
        [$church, $stage, $classe, $servant] = $this->servant('A', 'A1', 'A11');
        Event::factory()->create(['church_id' => $church->id, 'stage_id' => $stage->id, 'is_active' => true]);

        $res = $this->withHeaders($this->authHeaders($servant))
            ->getJson('/api/v1/events');
        $res->assertStatus(200);
        // The servant sees their authorized stage's events.
        $res->assertJsonCount(1, 'data', 'Expected 1 event in own stage');
    }

    public function test_servant_can_create_event_targeting_own_class(): void
    {
        [$church, $stage, $classe, $servant] = $this->servant('A', 'A1', 'A11');

        $this->withHeaders($this->authHeaders($servant))
            ->postJson('/api/v1/events', [
                'name' => 'Servant Class Event',
                'type' => 'service',
                'is_active' => true,
                'class_id' => $classe->id,
            ])->assertStatus(201);

        $this->assertDatabaseHas('events', [
            'name' => 'Servant Class Event',
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'class_year_id' => $classe->id,
        ]);
    }

    public function test_servant_can_target_another_class_in_own_stage(): void
    {
        [$church, $stage, $classe, $servant] = $this->servant('A', 'A1', 'A11');
        $otherClasse = Classe::factory()->forChurch($church)
            ->state(['stage_id' => $stage->id])
            ->create(['name' => 'Other Same-Stage Class']);

        $this->withHeaders($this->authHeaders($servant))
            ->postJson('/api/v1/events', [
                'name' => 'Same Stage Audience',
                'type' => 'service',
                'is_active' => true,
                'target_class_ids' => [$otherClasse->id],
            ])->assertStatus(201);

        $eventId = Event::query()->where('name', 'Same Stage Audience')->value('id');
        $this->assertDatabaseHas('event_targets', [
            'event_id' => $eventId,
            'class_id' => $otherClasse->id,
        ]);
    }

    public function test_servant_stage_audience_targets_every_class_in_own_stage(): void
    {
        [$church, $stage, $classe, $servant] = $this->servant('A', 'A1', 'A11');
        $sibling = Classe::factory()->forChurch($church)
            ->state(['stage_id' => $stage->id])
            ->create(['name' => 'Sibling Class']);

        $foreignStage = Stage::factory()->forChurch($church)->create(['name' => 'Foreign Stage']);
        $foreignClasse = Classe::factory()->forChurch($church)
            ->state(['stage_id' => $foreignStage->id])
            ->create(['name' => 'Foreign Stage Class']);

        $this->withHeaders($this->authHeaders($servant))
            ->postJson('/api/v1/events', [
                'name' => 'Stage Wide Event',
                'type' => 'service',
                'is_active' => true,
                'audience_scope' => 'stage',
                // A manipulated payload must be ignored: the server resolves the
                // audience from the actor's own stage, never from these ids.
                'target_class_ids' => [$foreignClasse->id],
            ])->assertStatus(201);

        $eventId = (int) Event::query()->where('name', 'Stage Wide Event')->value('id');

        $this->assertDatabaseHas('event_targets', ['event_id' => $eventId, 'class_id' => $classe->id]);
        $this->assertDatabaseHas('event_targets', ['event_id' => $eventId, 'class_id' => $sibling->id]);
        $this->assertDatabaseMissing('event_targets', ['event_id' => $eventId, 'class_id' => $foreignClasse->id]);
    }

    public function test_servant_cannot_target_a_class_in_another_stage(): void
    {
        [$church, $stage, $classe, $servant] = $this->servant('A', 'A1', 'A11');
        $foreignStage = Stage::factory()->forChurch($church)->create(['name' => 'Other Stage']);
        $foreignClasse = Classe::factory()->forChurch($church)
            ->state(['stage_id' => $foreignStage->id])
            ->create(['name' => 'Other Stage Class']);

        $this->withHeaders($this->authHeaders($servant))
            ->postJson('/api/v1/events', [
                'name' => 'Foreign Stage Audience',
                'type' => 'service',
                'is_active' => true,
                'target_class_ids' => [$foreignClasse->id],
            ])->assertStatus(403);

        $this->assertDatabaseMissing('events', ['name' => 'Foreign Stage Audience']);
    }

    public function test_servant_can_switch_an_event_to_stage_audience(): void
    {
        [$church, $stage, $classe, $servant] = $this->servant('A', 'A1', 'A11');
        $sibling = Classe::factory()->forChurch($church)
            ->state(['stage_id' => $stage->id])
            ->create(['name' => 'Sibling Class']);

        $event = Event::factory()->create([
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'is_active' => true,
            'class_year_id' => $classe->id,
        ]);

        $this->withHeaders($this->authHeaders($servant))
            ->putJson('/api/v1/events/'.$event->id, ['audience_scope' => 'stage'])
            ->assertStatus(200);

        $this->assertDatabaseHas('event_targets', ['event_id' => $event->id, 'class_id' => $classe->id]);
        $this->assertDatabaseHas('event_targets', ['event_id' => $event->id, 'class_id' => $sibling->id]);
    }

    public function test_servant_cannot_update_foreign_stage_event(): void
    {
        [$churchA, $stageA, $adminA, $servant] = $this->stageAdminWithServant('A', 'A1');
        // Create a different stage inside the same church for the "foreign" event
        $foreignStage = Stage::factory()->forChurch($churchA)->create(['name' => 'Foreign Stage']);
        $event = Event::factory()->create([
            'church_id' => $churchA->id,
            'stage_id' => $foreignStage->id,
            'is_active' => true,
        ]);

        $this->withHeaders($this->authHeaders($servant))
            ->putJson('/api/v1/events/'.$event->id, ['name' => 'Hacked'])
            ->assertStatus(403);

        $this->assertDatabaseHas('events', ['id' => $event->id, 'stage_id' => $foreignStage->id]);
    }

    // =================================================================
    // C. Member: preserve existing behavior (no stage restrictions)
    // =================================================================

    public function test_member_can_list_events(): void
    {
        [$church, $stage, $classe, $member] = $this->member('A', 'A1', 'A11');
        Event::factory()->create(['church_id' => $church->id, 'is_active' => true]);

        $this->withHeaders($this->authHeaders($member))
            ->getJson('/api/v1/events')
            ->assertStatus(200);
    }

    public function test_member_cannot_create_event(): void
    {
        [$church, $stage, $classe, $member] = $this->member('A', 'A1', 'A11');

        $this->withHeaders($this->authHeaders($member))
            ->postJson('/api/v1/events', [
                'name' => 'Member Event',
                'type' => 'service',
                'is_active' => true,
            ])->assertStatus(403);
    }

    // =================================================================
    // D. No-stage servant fails closed
    // =================================================================

    public function test_servant_without_stage_fails_closed(): void
    {
        $church = \App\Models\Church::factory()->create();
        $servant = User::factory()->create([
            'role' => UserRole::Servant->value,
            'church_id' => $church->id,
            'stage_id' => null,
            'class_id' => null,
            'application_status' => 'approved',
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
        ]);

        $this->withHeaders($this->authHeaders($servant))
            ->postJson('/api/v1/events', [
                'name' => 'No Stage Event',
                'type' => 'service',
                'is_active' => true,
            ])->assertStatus(403);
    }

    // =================================================================
    // E. Legacy events (stage_id = NULL) are invisible to stage actors
    // =================================================================

    public function test_stage_admin_cannot_see_legacy_events(): void
    {
        [$church, $stage, $admin] = $this->stageAdmin('A', 'A1');
        $legacyEvent = Event::factory()->create([
            'church_id' => $church->id,
            'stage_id' => null,
            'is_active' => true,
        ]);

        $res = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/v1/events');
        $res->assertStatus(200);
        // Legacy events (stage_id = NULL) must not appear in stage actor's list.
        $res->assertJson([]);
    }
}
