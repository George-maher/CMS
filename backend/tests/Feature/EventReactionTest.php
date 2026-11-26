<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Event;
use App\Models\EventReaction;
use App\Models\Permission;
use App\Models\Stage;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventReactionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        Permission::clearCache();

        Event::creating(function (Event $event): void {
            if ($event->stage_id !== null || $event->church_id === null) {
                return;
            }

            $stage = Stage::query()->where('church_id', $event->church_id)->first()
                ?? Stage::factory()->create(['church_id' => $event->church_id]);

            $event->stage_id = $stage->id;
        });
    }

    private function churchWithStageAndClass(): array
    {
        $church = Church::factory()->create();
        $stage = Stage::factory()->create(['church_id' => $church->id]);
        $classe = Classe::factory()->create([
            'church_id' => $church->id,
            'stage_id' => $stage->id,
        ]);

        return [$church, $stage, $classe];
    }

    private function makeUser(Church $church, Stage $stage, Classe $classe, UserRole $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'class_id' => $classe->id,
            'application_status' => 'approved',
            'is_active' => true,
        ]);
    }

    private function token(User $user): string
    {
        return $user->createToken('test', [$user->role->value])->plainTextToken;
    }

    private function actAs(User $user): self
    {
        $this->actingAs($user, 'sanctum');

        return $this->withHeader('Authorization', 'Bearer '.$this->token($user));
    }

    public function test_member_can_react_and_reaction_is_tenant_scoped(): void
    {
        [$church, $stage, $classe] = $this->churchWithStageAndClass();
        $member = $this->makeUser($church, $stage, $classe, UserRole::Member);
        $admin = $this->makeUser($church, $stage, $classe, UserRole::StageAdmin);

        $event = Event::factory()->create([
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'created_by' => $admin->id,
        ]);

        $this->actAs($member)
            ->postJson('/api/v1/events/'.$event->id.'/reactions', ['reaction_type' => 'like'])
            ->assertStatus(200);

        $this->assertDatabaseHas('event_reactions', [
            'event_id' => $event->id,
            'user_id' => $member->id,
            'church_id' => $church->id,
            'reaction_type' => 'like',
        ]);

        $this->actAs($admin)
            ->getJson('/api/v1/events/'.$event->id.'/analytics/reactions')
            ->assertStatus(200)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.by_type.like', 1);
    }

    public function test_reacting_twice_updates_without_duplicate(): void
    {
        [$church, $stage, $classe] = $this->churchWithStageAndClass();
        $member = $this->makeUser($church, $stage, $classe, UserRole::Member);

        $event = Event::factory()->create([
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'created_by' => $member->id,
        ]);

        $this->actAs($member)
            ->postJson('/api/v1/events/'.$event->id.'/reactions', ['reaction_type' => 'like'])
            ->assertStatus(200);

        $this->actAs($member)
            ->postJson('/api/v1/events/'.$event->id.'/reactions', ['reaction_type' => 'love'])
            ->assertStatus(200);

        $this->assertSame(1, EventReaction::query()->where('event_id', $event->id)->count());
        $this->assertDatabaseHas('event_reactions', [
            'event_id' => $event->id,
            'user_id' => $member->id,
            'reaction_type' => 'love',
        ]);
    }

    public function test_member_can_unreact(): void
    {
        [$church, $stage, $classe] = $this->churchWithStageAndClass();
        $member = $this->makeUser($church, $stage, $classe, UserRole::Member);

        $event = Event::factory()->create([
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'created_by' => $member->id,
        ]);

        $this->actAs($member)
            ->postJson('/api/v1/events/'.$event->id.'/reactions', ['reaction_type' => 'like'])
            ->assertStatus(200);

        $this->actAs($member)
            ->deleteJson('/api/v1/events/'.$event->id.'/reactions')
            ->assertStatus(200);

        $this->assertDatabaseMissing('event_reactions', [
            'event_id' => $event->id,
            'user_id' => $member->id,
        ]);
    }

    public function test_non_member_cannot_react(): void
    {
        [$church, $stage, $classe] = $this->churchWithStageAndClass();
        $servant = $this->makeUser($church, $stage, $classe, UserRole::Servant);

        $event = Event::factory()->create([
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'created_by' => $servant->id,
        ]);

        $this->actAs($servant)
            ->postJson('/api/v1/events/'.$event->id.'/reactions', ['reaction_type' => 'like'])
            ->assertStatus(403);
    }

    public function test_cross_church_reaction_is_blocked(): void
    {
        [$churchA, $stageA, $classeA] = $this->churchWithStageAndClass();
        [$churchB, $stageB, $classeB] = $this->churchWithStageAndClass();

        $adminA = $this->makeUser($churchA, $stageA, $classeA, UserRole::StageAdmin);
        $memberB = $this->makeUser($churchB, $stageB, $classeB, UserRole::Member);

        $eventA = Event::factory()->create([
            'church_id' => $churchA->id,
            'stage_id' => $stageA->id,
            'created_by' => $adminA->id,
        ]);

        // The event is scoped out of the foreign member's tenant, so the
        // request is treated as "not found" rather than disclosing existence.
        $this->actAs($memberB)
            ->postJson('/api/v1/events/'.$eventA->id.'/reactions', ['reaction_type' => 'like'])
            ->assertStatus(422);
    }

    public function test_analytics_reactions_is_not_reachable_by_members(): void
    {
        [$church, $stage, $classe] = $this->churchWithStageAndClass();
        $member = $this->makeUser($church, $stage, $classe, UserRole::Member);

        $event = Event::factory()->create([
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'created_by' => $member->id,
        ]);

        $this->actAs($member)
            ->getJson('/api/v1/events/'.$event->id.'/analytics/reactions')
            ->assertStatus(403);
    }
}
