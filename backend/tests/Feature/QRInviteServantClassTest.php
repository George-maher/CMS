<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\QRInviteType;
use App\Enums\UserRole;
use App\Enums\UserScope;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Permission;
use App\Models\QRInvite;
use App\Models\Stage;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Class-bound servant QR invites (Stage Admin flow).
 *
 * The browser can never choose or change that class: creation requires it,
 * registration derives it from the invite row, and a legacy classless invite is
 * rejected instead of guessing. General Secretary invites are stage-only and
 * covered by `GeneralSecretaryQrInviteTest`.
 */
class QRInviteServantClassTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        Permission::clearCache();
    }

    /**
     * @return array{church: Church, stage: Stage, classe: Classe, admin: User, token: string}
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
        ]);
        $token = $admin->createToken('test', [$admin->role->value])->plainTextToken;

        return compact('church', 'stage', 'classe', 'admin', 'token');
    }

    /**
     * Stage Admin actor: the only role allowed to create class-bound servant
     * invitations after the General Secretary restriction.
     *
     * @return array{church: Church, stage: Stage, classe: Classe, stageAdmin: User, token: string}
     */
    private function stageAdminTenant(): array
    {
        $church = Church::factory()->create();
        $stage = Stage::factory()->forChurch($church)->create();
        $classe = Classe::factory()->forChurch($church)->state(['stage_id' => $stage->id])->create();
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

        return compact('church', 'stage', 'classe', 'stageAdmin', 'token');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function invite(Church $church, User $creator, array $overrides = []): QRInvite
    {
        return QRInvite::create(array_merge([
            'type' => QRInviteType::AdminToServantInvite,
            'token' => Str::random(64),
            'created_by' => $creator->id,
            'church_id' => $church->id,
            'expires_at' => now()->addHours(4),
            'is_single_use' => true,
            'max_uses' => 1,
            'use_count' => 0,
        ], $overrides));
    }

    public function test_servant_invite_creation_requires_a_class(): void
    {
        $t = $this->stageAdminTenant();

        $this->withToken($t['token'])
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('class_id');
    }

    public function test_servant_invite_creation_stores_the_validated_class_and_stage(): void
    {
        $t = $this->stageAdminTenant();

        $response = $this->withToken($t['token'])
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'class_id' => $t['classe']->id,
            ])
            ->assertCreated();

        $invite = QRInvite::query()->findOrFail($response->json('data.invite.id'));
        $this->assertSame($t['classe']->id, $invite->class_id);
        $this->assertSame($t['stage']->id, $invite->stage_id);
        $this->assertSame('class', $invite->servant_assignment?->value);
    }

    public function test_servant_invite_cannot_name_a_class_from_another_church(): void
    {
        $t = $this->stageAdminTenant();
        $foreignChurch = Church::factory()->create();
        $foreignClass = Classe::factory()->forChurch($foreignChurch)->create();

        $this->withToken($t['token'])
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'class_id' => $foreignClass->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('class_id');
    }

    public function test_stage_admin_cannot_bind_a_servant_invite_to_another_stage(): void
    {
        $church = Church::factory()->create();
        $ownStage = Stage::factory()->forChurch($church)->create();
        $otherStage = Stage::factory()->forChurch($church)->create();
        $foreignClass = Classe::factory()->forChurch($church)->state(['stage_id' => $otherStage->id])->create();

        $stageAdmin = User::factory()->create([
            'role' => UserRole::StageAdmin,
            'church_id' => $church->id,
            'stage_id' => $ownStage->id,
            'class_id' => null,
            'scope' => UserScope::Stage->value,
            'application_status' => 'approved',
        ]);
        $token = $stageAdmin->createToken('test', [$stageAdmin->role->value])->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'class_id' => $foreignClass->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('class_id');
    }

    public function test_registration_derives_the_class_from_the_invite_and_ignores_the_client(): void
    {
        $t = $this->tenant();
        $attackerClass = Classe::factory()->forChurch($t['church'])->state(['stage_id' => $t['stage']->id])->create();
        $invite = $this->invite($t['church'], $t['admin'], [
            'stage_id' => $t['stage']->id,
            'class_id' => $t['classe']->id,
        ]);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Bound Servant',
            'email' => 'bound-servant@test.com',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
            'class_id' => $attackerClass->id,
        ])->assertCreated();

        $user = User::where('email', 'bound-servant@test.com')->firstOrFail();
        $this->assertSame($t['classe']->id, $user->class_id);
        $this->assertSame($t['stage']->id, $user->stage_id);
        $this->assertSame(UserRole::Servant, $user->role);
        $this->assertDatabaseHas('class_servant', [
            'class_id' => $t['classe']->id,
            'user_id' => $user->id,
        ]);
        $this->assertDatabaseMissing('class_servant', [
            'class_id' => $attackerClass->id,
            'user_id' => $user->id,
        ]);
    }

    public function test_legacy_classless_servant_invite_cannot_register(): void
    {
        $t = $this->tenant();
        $invite = $this->invite($t['church'], $t['admin'], [
            'stage_id' => $t['stage']->id,
        ]);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'No Class',
            'email' => 'no-class@test.com',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('invite_token');

        $this->assertDatabaseMissing('users', ['email' => 'no-class@test.com']);
        $this->assertSame(0, $invite->fresh()->use_count);
    }

    public function test_invite_bound_to_a_class_from_another_church_cannot_be_persisted(): void
    {
        $t = $this->tenant();
        $foreignChurch = Church::factory()->create();
        $foreignClass = Classe::factory()->forChurch($foreignChurch)->create();

        // The composite tenant FK (church_id, class_id) refuses the row even
        // when it is written directly, bypassing the API validation layer.
        // That is the last line of defence for legacy/badly-migrated data.
        $this->expectException(QueryException::class);

        $this->invite($t['church'], $t['admin'], [
            'stage_id' => $t['stage']->id,
            'class_id' => $foreignClass->id,
        ]);
    }

    public function test_invite_bound_to_a_class_from_another_stage_is_rejected(): void
    {
        $t = $this->tenant();
        $otherStage = Stage::factory()->forChurch($t['church'])->create();
        $otherClass = Classe::factory()->forChurch($t['church'])->state(['stage_id' => $otherStage->id])->create();

        $invite = $this->invite($t['church'], $t['admin'], [
            'stage_id' => $t['stage']->id,
            'class_id' => $otherClass->id,
        ]);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Foreign Stage',
            'email' => 'foreign-stage@test.com',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
        ])->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'foreign-stage@test.com']);
    }

    public function test_single_use_servant_invite_creates_exactly_one_user_and_one_pivot(): void
    {
        $t = $this->tenant();
        $invite = $this->invite($t['church'], $t['admin'], [
            'stage_id' => $t['stage']->id,
            'class_id' => $t['classe']->id,
        ]);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'First Servant',
            'email' => 'first-servant@test.com',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
        ])->assertCreated();

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Replay Servant',
            'email' => 'replay-servant@test.com',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
        ])->assertStatus(422);

        $user = User::where('email', 'first-servant@test.com')->firstOrFail();
        $this->assertDatabaseMissing('users', ['email' => 'replay-servant@test.com']);
        $this->assertSame(1, $invite->fresh()->use_count);
        // Exactly one pivot row for the invite's class: idempotent attach.
        $this->assertSame(1, DB::table('class_servant')
            ->where('user_id', $user->id)
            ->where('class_id', $t['classe']->id)
            ->count());
        $this->assertSame(1, DB::table('class_servant')->where('user_id', $user->id)->count());
    }

    public function test_servant_invite_details_show_church_and_class_without_a_picker(): void
    {
        $t = $this->tenant();
        $invite = $this->invite($t['church'], $t['admin'], [
            'stage_id' => $t['stage']->id,
            'class_id' => $t['classe']->id,
        ]);

        $this->getJson('/api/v1/invite/'.$invite->token)
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.church_id', $t['church']->id)
            ->assertJsonPath('data.church_name', $t['church']->name)
            ->assertJsonPath('data.class_id', $t['classe']->id)
            ->assertJsonPath('data.class_name', $t['classe']->name)
            ->assertJsonPath('data.classes', [])
            ->assertJsonPath('data.error_code', null);
    }
}
