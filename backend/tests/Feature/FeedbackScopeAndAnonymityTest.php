<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserScope;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Feedback;
use App\Models\Permission;
use App\Models\Stage;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pins the feedback authorization and anonymity contract.
 *
 *  - Stage Admins review their own stage only, including complaints filed by a
 *    member who registered without a class but whose stage is known.
 *  - Servants review their own classes only and never receive the identity of
 *    an anonymous sender, in any response.
 *  - Classless complaints with no resolvable sender stage stay with the
 *    church-wide admin tier; no scoped role may claim them.
 *  - Cross-church records are indistinguishable from missing ones.
 */
class FeedbackScopeAndAnonymityTest extends TestCase
{
    use RefreshDatabase;

    private Church $church;

    private Church $otherChurch;

    private Stage $stageA;

    private Stage $stageB;

    private Classe $classA;

    private Classe $classB;

    private User $admin;

    private User $stageAdminA;

    private User $servantA;

    private User $memberA;

    private User $memberAUnassigned;

    private User $memberOrphan;

    private User $memberB;

    private Feedback $classBoundAnonymous;

    private Feedback $classlessStageA;

    private Feedback $classlessOrphan;

    private Feedback $stageBAnonymous;

    private Feedback $otherChurchFeedback;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        Permission::clearCache();

        $this->church = Church::factory()->create();
        $this->otherChurch = Church::factory()->create();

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

        $this->memberA = $this->member(['class_id' => $this->classA->id, 'stage_id' => $this->stageA->id]);
        $this->memberAUnassigned = $this->member(['class_id' => null, 'stage_id' => $this->stageA->id]);
        $this->memberOrphan = $this->member(['class_id' => null, 'stage_id' => null]);
        $this->memberB = $this->member(['class_id' => $this->classB->id, 'stage_id' => $this->stageB->id]);

        $this->classBoundAnonymous = $this->feedback($this->memberA, $this->classA);
        $this->classlessStageA = $this->feedback($this->memberAUnassigned, null);
        $this->classlessOrphan = $this->feedback($this->memberOrphan, null);
        $this->stageBAnonymous = $this->feedback($this->memberB, $this->classB);
        $this->otherChurchFeedback = Feedback::create([
            'message' => 'Feedback filed in another church.',
            'user_id' => null,
            'is_anonymous' => true,
            'class_year_id' => null,
            'church_id' => $this->otherChurch->id,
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

    /** @param array<string, mixed> $attributes */
    private function member(array $attributes): User
    {
        return $this->actor(UserRole::Member, $attributes);
    }

    private function feedback(User $sender, ?Classe $classe): Feedback
    {
        return Feedback::create([
            'message' => 'Feedback message number '.$sender->id,
            'user_id' => $sender->id,
            'is_anonymous' => true,
            'class_year_id' => $classe?->id,
            'church_id' => $sender->church_id,
        ]);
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
    private function listedIds(User $actor): array
    {
        $response = $this->authAs($actor)->getJson('/api/v1/feedback');
        $response->assertOk();

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $response->json('data');

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    public function test_stage_admin_sees_only_their_stage(): void
    {
        $ids = $this->listedIds($this->stageAdminA);

        $this->assertContains($this->classBoundAnonymous->id, $ids);
        $this->assertContains($this->classlessStageA->id, $ids);
        $this->assertNotContains($this->stageBAnonymous->id, $ids);
        $this->assertNotContains($this->classlessOrphan->id, $ids);
        $this->assertNotContains($this->otherChurchFeedback->id, $ids);
    }

    public function test_stage_admin_can_identify_an_anonymous_sender_within_their_stage(): void
    {
        $response = $this->authAs($this->stageAdminA)
            ->getJson('/api/v1/feedback/'.$this->classBoundAnonymous->id);

        $response->assertOk();
        $response->assertJsonPath('data.sender.id', $this->memberA->id);
        $response->assertJsonPath('data.sender.name', $this->memberA->name);
        $response->assertJsonPath('data.sender.class_name', $this->classA->name);
        // The phone number stays a church-wide admin field.
        $response->assertJsonPath('data.sender.phone', null);
        $response->assertJsonPath('data.is_anonymous_to_servants', true);
    }

    public function test_stage_admin_receives_classless_feedback_of_a_sender_in_their_stage(): void
    {
        $response = $this->authAs($this->stageAdminA)
            ->getJson('/api/v1/feedback/'.$this->classlessStageA->id);

        $response->assertOk();
        $response->assertJsonPath('data.sender.id', $this->memberAUnassigned->id);
        $response->assertJsonPath('data.sender.name', $this->memberAUnassigned->name);
        $response->assertJsonPath('data.sender.class_id', null);
        $response->assertJsonPath('data.sender.stage_name', $this->stageA->name);
    }

    public function test_stage_admin_cannot_read_another_stage_record(): void
    {
        $response = $this->authAs($this->stageAdminA)
            ->getJson('/api/v1/feedback/'.$this->stageBAnonymous->id);

        $response->assertStatus(422);
        $response->assertJsonPath('errors.feedback.0', 'Feedback not found.');
    }

    public function test_stage_admin_cannot_resolve_or_reply_outside_their_stage(): void
    {
        $this->authAs($this->stageAdminA)
            ->patchJson('/api/v1/feedback/'.$this->stageBAnonymous->id.'/resolve')
            ->assertStatus(422);

        $this->authAs($this->stageAdminA)
            ->postJson('/api/v1/feedback/'.$this->stageBAnonymous->id.'/reply', [
                'message' => 'Attempted cross-stage reply.',
            ])->assertStatus(422);
    }

    public function test_stage_admin_can_resolve_and_reply_inside_their_stage(): void
    {
        $this->authAs($this->stageAdminA)
            ->patchJson('/api/v1/feedback/'.$this->classlessStageA->id.'/resolve')
            ->assertOk();

        $this->assertTrue($this->classlessStageA->fresh()?->is_resolved);

        $this->authAs($this->stageAdminA)
            ->postJson('/api/v1/feedback/'.$this->classlessStageA->id.'/reply', [
                'message' => 'We are following up with you.',
            ])->assertOk();
    }

    public function test_servant_sees_only_class_bound_feedback_of_their_own_class(): void
    {
        $ids = $this->listedIds($this->servantA);

        $this->assertContains($this->classBoundAnonymous->id, $ids);
        $this->assertNotContains($this->classlessStageA->id, $ids);
        $this->assertNotContains($this->stageBAnonymous->id, $ids);
        $this->assertNotContains($this->classlessOrphan->id, $ids);
    }

    public function test_servant_never_receives_an_anonymous_sender_identity(): void
    {
        $show = $this->authAs($this->servantA)
            ->getJson('/api/v1/feedback/'.$this->classBoundAnonymous->id);

        $show->assertOk();
        $show->assertJsonPath('data.sender.id', null);
        $show->assertJsonPath('data.sender.name', 'Anonymous Member');
        $show->assertJsonPath('data.sender.phone', null);
        $show->assertJsonPath('data.user', null);
        $show->assertJsonMissingPath('data.is_anonymous_to_servants');

        $raw = (string) $show->getContent();
        $this->assertStringNotContainsString((string) $this->memberA->name, $raw);
        $this->assertStringNotContainsString((string) $this->memberA->phone, $raw);
        $this->assertStringNotContainsString((string) $this->memberA->email, $raw);
    }

    public function test_servant_list_payload_does_not_leak_the_anonymous_sender(): void
    {
        $response = $this->authAs($this->servantA)->getJson('/api/v1/feedback');

        $response->assertOk();
        $raw = (string) $response->getContent();
        $this->assertStringNotContainsString((string) $this->memberA->name, $raw);
        $this->assertStringNotContainsString((string) $this->memberA->phone, $raw);
        $this->assertStringNotContainsString((string) $this->memberA->email, $raw);
    }

    public function test_servant_reply_response_does_not_leak_the_anonymous_sender(): void
    {
        $response = $this->authAs($this->servantA)
            ->postJson('/api/v1/feedback/'.$this->classBoundAnonymous->id.'/reply', [
                'message' => 'We will look into this.',
            ]);

        $response->assertOk();
        $response->assertJsonPath('data.sender.id', null);
        $response->assertJsonPath('data.sender.name', 'Anonymous Member');
        $this->assertStringNotContainsString((string) $this->memberA->name, (string) $response->getContent());
        $this->assertStringNotContainsString((string) $this->memberA->phone, (string) $response->getContent());
    }

    public function test_servant_cannot_reply_outside_their_class(): void
    {
        $this->authAs($this->servantA)
            ->postJson('/api/v1/feedback/'.$this->stageBAnonymous->id.'/reply', [
                'message' => 'Attempted cross-class reply.',
            ])->assertStatus(422);
    }

    public function test_servant_without_a_class_fails_closed(): void
    {
        $classlessServant = $this->actor(UserRole::Servant, [
            'stage_id' => $this->stageA->id,
            'class_id' => null,
        ]);

        $response = $this->authAs($classlessServant)->getJson('/api/v1/feedback');

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
        $response->assertJsonPath('unresolved_count', 0);
    }

    public function test_stage_admin_without_a_resolvable_stage_fails_closed(): void
    {
        $unanchoredAdmin = $this->actor(UserRole::StageAdmin, ['stage_id' => null]);

        $response = $this->authAs($unanchoredAdmin)->getJson('/api/v1/feedback');

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
    }

    public function test_church_admin_is_blocked_from_feedback_management(): void
    {
        // The General Secretary is blocked server-side from feedback management.
        $this->authAs($this->admin)
            ->getJson('/api/v1/feedback')
            ->assertStatus(403);
    }

    public function test_church_admin_cannot_read_another_church_record(): void
    {
        $this->authAs($this->admin)
            ->getJson('/api/v1/feedback/'.$this->otherChurchFeedback->id)
            ->assertStatus(403);
    }

    public function test_unresolved_count_matches_the_visible_scope(): void
    {
        $response = $this->authAs($this->stageAdminA)->getJson('/api/v1/feedback');

        $response->assertOk();
        // class-bound + classless-in-stage; the orphan and the other stage are
        // outside the scope and must not inflate the badge.
        $response->assertJsonPath('unresolved_count', 2);
    }

    public function test_servant_unresolved_count_matches_their_class_only(): void
    {
        $response = $this->authAs($this->servantA)->getJson('/api/v1/feedback');

        $response->assertOk();
        $response->assertJsonPath('unresolved_count', 1);
    }
}
