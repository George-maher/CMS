<?php

namespace Tests\Feature;

use App\Enums\QRInviteType;
use App\Enums\UserRole;
use App\Models\Church;
use App\Models\Classe;
use App\Models\QRInvite;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Member self-selection of stage/class during invitation registration.
 *
 * The invitation is the tenant and assignment boundary: the church always
 * comes from the invite row, anything the invite pins is authoritative, and
 * a client-selected stage/class is only accepted when the invitation leaves
 * that decision open. Every id is re-validated server-side.
 */
class MemberStageClassRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function createInvite(Church $church, User $creator, array $overrides = []): QRInvite
    {
        return QRInvite::create(array_merge([
            'type' => QRInviteType::ServantToMemberInvite,
            'token' => str_repeat('m', 64),
            'created_by' => $creator->id,
            'church_id' => $church->id,
            'expires_at' => now()->addHours(4),
            'is_single_use' => true,
            'max_uses' => 1,
            'use_count' => 0,
        ], $overrides));
    }

    private function createAdmin(Church $church): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $church->id,
        ]);
    }

    public function test_member_can_choose_a_stage_and_class_when_the_invite_leaves_them_open(): void
    {
        $church = Church::factory()->create();
        $admin = $this->createAdmin($church);
        $stage = Stage::factory()->forChurch($church)->create();
        $classe = Classe::factory()->forChurch($church)->state(['stage_id' => $stage->id])->create();
        $invite = $this->createInvite($church, $admin);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Choosing Member',
            'email' => 'choosing.member@example.org',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
            'stage_id' => $stage->id,
            'class_id' => $classe->id,
        ])->assertStatus(201);

        $this->assertDatabaseHas('users', [
            'email' => 'choosing.member@example.org',
            'role' => UserRole::Member->value,
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'class_id' => $classe->id,
        ]);
    }

    public function test_registration_succeeds_without_any_class_selection(): void
    {
        $church = Church::factory()->create();
        $admin = $this->createAdmin($church);
        Stage::factory()->forChurch($church)->create();
        $invite = $this->createInvite($church, $admin);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Undecided Member',
            'email' => 'undecided.member@example.org',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
        ])->assertStatus(201);

        $this->assertDatabaseHas('users', [
            'email' => 'undecided.member@example.org',
            'role' => UserRole::Member->value,
            'church_id' => $church->id,
            'stage_id' => null,
            'class_id' => null,
        ]);
    }

    public function test_registration_with_only_a_stage_leaves_the_class_null(): void
    {
        $church = Church::factory()->create();
        $admin = $this->createAdmin($church);
        $stage = Stage::factory()->forChurch($church)->create();
        $invite = $this->createInvite($church, $admin);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Stage Only Member',
            'email' => 'stage.only@example.org',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
            'stage_id' => $stage->id,
        ])->assertStatus(201);

        $this->assertDatabaseHas('users', [
            'email' => 'stage.only@example.org',
            'stage_id' => $stage->id,
            'class_id' => null,
        ]);
    }

    public function test_stage_is_derived_from_the_selected_class_when_no_stage_is_sent(): void
    {
        $church = Church::factory()->create();
        $admin = $this->createAdmin($church);
        $stage = Stage::factory()->forChurch($church)->create();
        $classe = Classe::factory()->forChurch($church)->state(['stage_id' => $stage->id])->create();
        $invite = $this->createInvite($church, $admin);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Class Only Member',
            'email' => 'class.only@example.org',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
            'class_id' => $classe->id,
        ])->assertStatus(201);

        $this->assertDatabaseHas('users', [
            'email' => 'class.only@example.org',
            'stage_id' => $stage->id,
            'class_id' => $classe->id,
        ]);
    }

    public function test_stage_from_another_church_is_rejected(): void
    {
        $church = Church::factory()->create();
        $admin = $this->createAdmin($church);
        $foreignChurch = Church::factory()->create();
        $foreignStage = Stage::factory()->forChurch($foreignChurch)->create();
        $invite = $this->createInvite($church, $admin);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Foreign Stage Member',
            'email' => 'foreign.stage@example.org',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
            'stage_id' => $foreignStage->id,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('stage_id');

        $this->assertDatabaseMissing('users', ['email' => 'foreign.stage@example.org']);
    }

    public function test_class_from_another_church_is_rejected(): void
    {
        $church = Church::factory()->create();
        $admin = $this->createAdmin($church);
        $foreignChurch = Church::factory()->create();
        $foreignStage = Stage::factory()->forChurch($foreignChurch)->create();
        $foreignClass = Classe::factory()
            ->forChurch($foreignChurch)
            ->state(['stage_id' => $foreignStage->id])
            ->create();
        $invite = $this->createInvite($church, $admin);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Foreign Class Member',
            'email' => 'foreign.class@example.org',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
            'class_id' => $foreignClass->id,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('class_id');

        $this->assertDatabaseMissing('users', ['email' => 'foreign.class@example.org']);
    }

    public function test_class_must_belong_to_the_selected_stage(): void
    {
        $church = Church::factory()->create();
        $admin = $this->createAdmin($church);
        $stageA = Stage::factory()->forChurch($church)->create();
        $stageB = Stage::factory()->forChurch($church)->create();
        $classInStageB = Classe::factory()->forChurch($church)->state(['stage_id' => $stageB->id])->create();
        $invite = $this->createInvite($church, $admin);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Mismatched Stage Member',
            'email' => 'mismatched.stage@example.org',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
            'stage_id' => $stageA->id,
            'class_id' => $classInStageB->id,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('class_id');

        $this->assertDatabaseMissing('users', ['email' => 'mismatched.stage@example.org']);
    }

    public function test_nonexistent_stage_and_class_are_rejected(): void
    {
        $church = Church::factory()->create();
        $admin = $this->createAdmin($church);
        $invite = $this->createInvite($church, $admin);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Unknown Stage Member',
            'email' => 'unknown.stage@example.org',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
            'stage_id' => 999999,
            'class_id' => 999999,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['stage_id', 'class_id']);

        $this->assertDatabaseMissing('users', ['email' => 'unknown.stage@example.org']);
    }

    public function test_pinned_stage_cannot_be_overridden_but_a_class_inside_it_is_accepted(): void
    {
        $church = Church::factory()->create();
        $admin = $this->createAdmin($church);
        $pinnedStage = Stage::factory()->forChurch($church)->create();
        $otherStage = Stage::factory()->forChurch($church)->create();
        $pinnedClass = Classe::factory()->forChurch($church)->state(['stage_id' => $pinnedStage->id])->create();
        $otherClass = Classe::factory()->forChurch($church)->state(['stage_id' => $otherStage->id])->create();
        $invite = $this->createInvite($church, $admin, ['stage_id' => $pinnedStage->id]);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Pinned Stage Member',
            'email' => 'pinned.stage@example.org',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
            'stage_id' => $otherStage->id,
            'class_id' => $pinnedClass->id,
        ])->assertStatus(201);

        // The invite's stage wins; the client's stage was ignored.
        $this->assertDatabaseHas('users', [
            'email' => 'pinned.stage@example.org',
            'stage_id' => $pinnedStage->id,
            'class_id' => $pinnedClass->id,
        ]);

        // A class outside the pinned stage is refused even when the client asks
        // for its stage too.
        $secondInvite = $this->createInvite($church, $admin, [
            'token' => str_repeat('n', 64),
            'stage_id' => $pinnedStage->id,
        ]);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Cross Stage Member',
            'email' => 'cross.stage@example.org',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $secondInvite->token,
            'stage_id' => $otherStage->id,
            'class_id' => $otherClass->id,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('class_id');

        $this->assertDatabaseMissing('users', ['email' => 'cross.stage@example.org']);
    }

    public function test_pinned_class_and_stage_ignore_client_overrides(): void
    {
        $church = Church::factory()->create();
        $admin = $this->createAdmin($church);
        $pinnedStage = Stage::factory()->forChurch($church)->create();
        $pinnedClass = Classe::factory()->forChurch($church)->state(['stage_id' => $pinnedStage->id])->create();
        $otherStage = Stage::factory()->forChurch($church)->create();
        $otherClass = Classe::factory()->forChurch($church)->state(['stage_id' => $otherStage->id])->create();
        $invite = $this->createInvite($church, $admin, [
            'stage_id' => $pinnedStage->id,
            'class_id' => $pinnedClass->id,
        ]);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Pinned Class Member',
            'email' => 'pinned.class@example.org',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
            'stage_id' => $otherStage->id,
            'class_id' => $otherClass->id,
        ])->assertStatus(201);

        $this->assertDatabaseHas('users', [
            'email' => 'pinned.class@example.org',
            'church_id' => $church->id,
            'stage_id' => $pinnedStage->id,
            'class_id' => $pinnedClass->id,
        ]);
    }

    public function test_invite_details_expose_only_the_invite_church_stages_and_classes(): void
    {
        $church = Church::factory()->create();
        $admin = $this->createAdmin($church);
        $stage = Stage::factory()->forChurch($church)->create();
        $classe = Classe::factory()->forChurch($church)->state(['stage_id' => $stage->id])->create();

        $foreignChurch = Church::factory()->create();
        $foreignStage = Stage::factory()->forChurch($foreignChurch)->create();
        Classe::factory()->forChurch($foreignChurch)->state(['stage_id' => $foreignStage->id])->create();

        $invite = $this->createInvite($church, $admin);

        $response = $this->getJson('/api/v1/invite/'.$invite->token)
            ->assertStatus(200);

        $stageIds = array_column($response->json('data.stages'), 'id');
        $this->assertContains($stage->id, $stageIds);
        $this->assertNotContains($foreignStage->id, $stageIds);

        $classIds = array_column($response->json('data.classes'), 'id');
        $this->assertContains($classe->id, $classIds);

        // Every offered class carries the stage it belongs to so the UI can
        // build the dependent selector without any extra request.
        $offeredClass = collect($response->json('data.classes'))->firstWhere('id', $classe->id);
        $this->assertSame($stage->id, $offeredClass['stage_id'] ?? null);
    }
}
