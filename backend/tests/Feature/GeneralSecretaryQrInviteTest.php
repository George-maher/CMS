<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\QRInvitePurpose;
use App\Enums\QRInviteType;
use App\Enums\ServantAssignmentScope;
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
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * General Secretary QR invitation policy.
 *
 * Pinned rules
 * ------------
 * 1. Only the General Secretary (`admin`) may create registration QRs: a
 *    stage-only servant QR or a stage-less servant QR. Member and attendance
 *    invitations are refused by the API, not just hidden in the UI.
 *    The retired `assistant_admin` value is recognised but holds no authority
 *    and is refused server-side (asserted explicitly below).
 * 2. A General Secretary servant QR never carries a class. Selecting a stage
 *    makes the invitee a `stage_admin` for exactly that stage; leaving the
 *    stage empty creates an ordinary, stage-less `servant`.
 * 3. Registration derives role, church, stage and class exclusively from the
 *    validated invite row. A tampered `role`, `church_id`, `stage_id`,
 *    `class_id` or `purpose` in the request is ignored.
 * 4. Only an invitation whose persisted `purpose` is `stage_admin_registration`
 *    grants `stage_admin`. A legacy row with `servant_assignment = stage` but a
 *    NULL purpose still creates an ordinary servant.
 * 5. Legacy classless servant invites stay unusable; class-bound Stage Admin
 *    invites and legacy member invites keep working.
 */
class GeneralSecretaryQrInviteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        Permission::clearCache();
        // Functional policy tests issue several invites in one flow; the
        // 3/minute invite limiter is exercised by its own rate-limit tests.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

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

    private function secretary(Church $church, UserRole $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'church_id' => $church->id,
            'application_status' => 'approved',
            'email_verified_at' => now(),
        ]);
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('test', [$user->role->value])->plainTextToken;
    }

    /** @return array<string, string> */
    private function authHeaders(User $user): array
    {
        return ['Authorization' => 'Bearer '.$this->tokenFor($user)];
    }

    /** @return array<string, array{0: UserRole}> */
    public static function generalSecretaryRoleProvider(): array
    {
        // Only the church General Secretary. The legacy `assistant_admin`
        // value is asserted separately as inert.
        return [
            'admin' => [UserRole::Admin],
        ];
    }

    /** @param array<string, mixed> $overrides */
    private function inviteRow(array $overrides): QRInvite
    {
        return QRInvite::create(array_merge([
            'type' => QRInviteType::AdminToServantInvite,
            'token' => Str::random(64),
            'expires_at' => now()->addHours(4),
            'is_single_use' => true,
            'max_uses' => 1,
            'use_count' => 0,
        ], $overrides));
    }

    /** @param array<string, mixed> $overrides */
    private function registerPayload(string $email, string $token, array $overrides = []): array
    {
        return array_merge([
            'name' => 'QR Servant',
            'email' => $email,
            'password' => 'Secretary@1234',
            'password_confirmation' => 'Secretary@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $token,
        ], $overrides);
    }

    // =================================================================
    // Creation
    // =================================================================

    #[DataProvider('generalSecretaryRoleProvider')]
    public function test_general_secretary_creates_stage_only_servant_qr(UserRole $role): void
    {
        $t = $this->tenant($role->value);
        $secretary = $this->secretary($t['church'], $role);

        $response = $this->withHeaders($this->authHeaders($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.invite.type', QRInviteType::AdminToServantInvite->value)
            ->assertJsonPath('data.invite.purpose', QRInvitePurpose::StageAdminRegistration->value)
            ->assertJsonPath('data.invite.target_role', UserRole::StageAdmin->value)
            ->assertJsonPath('data.invite.servant_assignment', ServantAssignmentScope::StageAssignment->value)
            ->assertJsonPath('data.invite.stage.id', $t['stage']->id)
            ->assertJsonPath('data.invite.max_uses', 1)
            ->assertJsonPath('data.invite.is_single_use', true)
            ->assertJsonMissingPath('data.invite.classe');

        $invite = QRInvite::query()->findOrFail($response->json('data.invite.id'));

        $this->assertSame($t['church']->id, (int) $invite->church_id);
        $this->assertSame($t['stage']->id, (int) $invite->stage_id);
        $this->assertNull($invite->class_id);
        $this->assertSame(QRInvitePurpose::StageAdminRegistration, $invite->purpose);
        $this->assertSame(UserRole::StageAdmin, $invite->targetRole());
        $this->assertSame(ServantAssignmentScope::StageAssignment, $invite->servant_assignment);
    }

    public function test_general_secretary_can_create_a_stage_less_servant_qr(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $response = $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
            ])
            ->assertCreated();

        $invite = QRInvite::query()->findOrFail($response->json('data.invite.id'));
        $response->assertJsonPath('data.invite.purpose', QRInvitePurpose::ServantRegistration->value)
            ->assertJsonPath('data.invite.target_role', UserRole::Servant->value)
            ->assertJsonPath('data.invite.servant_assignment', null);
        $this->assertNull($invite->stage_id);
        $this->assertNull($invite->class_id);
        $this->assertSame(QRInvitePurpose::ServantRegistration, $invite->purpose);
        $this->assertSame(UserRole::Servant, $invite->targetRole());
        $this->assertNull($invite->servant_assignment);
    }

    #[DataProvider('generalSecretaryRoleProvider')]
    public function test_general_secretary_cannot_create_a_member_qr(UserRole $role): void
    {
        $t = $this->tenant($role->value);
        $secretary = $this->secretary($t['church'], $role);

        $this->withHeaders($this->authHeaders($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::ServantToMemberInvite->value,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->assertSame(0, QRInvite::query()->count());
    }

    public function test_general_secretary_cannot_create_an_attendance_qr(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AttendanceQR->value,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');
    }

    public function test_legacy_assistant_admin_cannot_create_invites(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::AssistantAdmin);

        $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
            ])
            ->assertStatus(403);

        $this->assertSame(0, QRInvite::query()->count());
    }

    public function test_general_secretary_cannot_supply_role_church_or_assignment(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);
        $token = $this->tokenFor($secretary);

        $forbidden = [
            'role' => UserRole::Member->value,
            'church_id' => Church::factory()->create()->id,
            'servant_assignment' => ServantAssignmentScope::ClassAssignment->value,
            'purpose' => QRInvitePurpose::StageAdminRegistration->value,
        ];

        foreach ($forbidden as $field => $value) {
            $this->withToken($token)
                ->postJson('/api/v1/qr/invites', [
                    'type' => QRInviteType::AdminToServantInvite->value,
                    $field => $value,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $this->assertSame(0, QRInvite::query()->count());
    }

    public function test_general_secretary_cannot_supply_a_class(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'class_id' => $t['classe']->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('class_id');

        $this->assertSame(0, QRInvite::query()->count());
    }

    public function test_general_secretary_cannot_use_a_stage_from_another_church(): void
    {
        $t = $this->tenant();
        $foreign = $this->tenant('Foreign');
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $foreign['stage']->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('stage_id');

        $this->assertSame(0, QRInvite::query()->count());
    }

    public function test_idempotency_key_cannot_replay_a_legacy_member_invite(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);
        $requestId = 'legacy-key-'.Str::random(20);

        // A member invite the secretary created before the restriction existed.
        $legacy = $this->inviteRow([
            'type' => QRInviteType::ServantToMemberInvite,
            'created_by' => $secretary->id,
            'church_id' => $t['church']->id,
            'client_request_id' => $requestId,
        ]);

        $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'client_request_id' => $requestId,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('client_request_id');

        // The old member invite is not returned and no new invite is created.
        $this->assertSame(1, QRInvite::query()->count());
        $this->assertSame($legacy->id, (int) QRInvite::query()->value('id'));
    }

    // =================================================================
    // Registration
    // =================================================================

    public function test_stage_invite_registers_a_stage_admin_for_the_invitation_stage(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $created = $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
            ])
            ->assertCreated();

        $token = QRInvite::query()->findOrFail($created->json('data.invite.id'))->token;

        $this->postJson('/api/v1/auth/register', $this->registerPayload('gs-stage@login.test', $token))
            ->assertCreated()
            ->assertJsonPath('data.user.role', UserRole::StageAdmin->value)
            ->assertJsonPath('data.user.stage.id', $t['stage']->id);

        $user = User::where('email', 'gs-stage@login.test')->firstOrFail();

        $this->assertSame(UserRole::StageAdmin, $user->role);
        $this->assertSame($t['church']->id, (int) $user->church_id);
        $this->assertSame($t['stage']->id, (int) $user->stage_id);
        $this->assertNull($user->class_id);
        $this->assertSame(UserScope::Stage, $user->getScope());
        $this->assertDatabaseMissing('class_servant', ['user_id' => $user->id]);
        $this->assertTrue($user->isStageAdmin());
        $this->assertFalse($user->isServant());
    }

    public function test_stage_less_qr_registers_a_stageless_servant(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $created = $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
            ])
            ->assertCreated();

        $token = QRInvite::query()->findOrFail($created->json('data.invite.id'))->token;

        $this->postJson('/api/v1/auth/register', $this->registerPayload('gs-stageless@login.test', $token))
            ->assertCreated();

        $user = User::where('email', 'gs-stageless@login.test')->firstOrFail();
        $this->assertSame(UserRole::Servant, $user->role);
        $this->assertSame($t['church']->id, (int) $user->church_id);
        $this->assertNull($user->stage_id);
        $this->assertNull($user->class_id);
    }

    public function test_registration_tampering_cannot_escalate_role_or_tenant(): void
    {
        $t = $this->tenant();
        $foreign = $this->tenant('Foreign');
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $created = $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
            ])
            ->assertCreated();

        foreach (['member', 'admin', 'assistant_admin', 'stage_admin', 'platform_admin'] as $role) {
            $email = 'tamper-'.$role.'@login.test';

            // One fresh single-use invite per attempt so each request exercises
            // a real registration instead of a replay rejection.
            $roleCreated = $this->withToken($this->tokenFor($secretary))
                ->postJson('/api/v1/qr/invites', [
                    'type' => QRInviteType::AdminToServantInvite->value,
                    'stage_id' => $t['stage']->id,
                ])
                ->assertCreated();

            $roleToken = QRInvite::query()->findOrFail($roleCreated->json('data.invite.id'))->token;

            $this->postJson('/api/v1/auth/register', $this->registerPayload($email, $roleToken, [
                'role' => $role,
                'church_id' => $foreign['church']->id,
                'stage_id' => $foreign['stage']->id,
                'class_id' => $foreign['classe']->id,
            ]))->assertCreated();

            $user = User::where('email', $email)->firstOrFail();
            // The stage invitation always resolves to Stage Admin for the
            // invited stage; the client can never downgrade or escalate it.
            $this->assertSame(UserRole::StageAdmin, $user->role);
            $this->assertSame($t['church']->id, (int) $user->church_id);
            $this->assertSame($t['stage']->id, (int) $user->stage_id);
            $this->assertNull($user->class_id);
            $this->assertSame(UserScope::Stage, $user->getScope());
        }

        // The original invite remains unused: it was never submitted.
        $this->assertSame(0, QRInvite::query()->findOrFail($created->json('data.invite.id'))->use_count);
    }

    public function test_legacy_stage_assigned_invite_never_grants_stage_admin(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        // A pre-purpose invitation: the structural marker says `stage`, but the
        // explicit purpose is NULL. It must keep its historical servant
        // behaviour and can never be reinterpreted as a promotion.
        $invite = $this->inviteRow([
            'created_by' => $secretary->id,
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
            'servant_assignment' => ServantAssignmentScope::StageAssignment,
            'purpose' => null,
        ]);

        $this->postJson('/api/v1/auth/register', $this->registerPayload('never-stage-admin@login.test', $invite->token))
            ->assertCreated();

        $user = User::where('email', 'never-stage-admin@login.test')->firstOrFail();
        $this->assertSame(UserRole::Servant, $user->role);
        $this->assertFalse($user->isStageAdmin());
        $this->assertSame($t['stage']->id, (int) $user->stage_id);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'role' => UserRole::Servant->value,
        ]);
    }

    public function test_general_secretary_cannot_create_a_multi_use_stage_invite(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
                'max_uses' => 2,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('max_uses');

        $this->assertSame(0, QRInvite::query()->count());
    }

    public function test_stage_invite_is_rejected_when_the_creator_loses_authority(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $created = $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
            ])
            ->assertCreated();

        $invite = QRInvite::query()->findOrFail($created->json('data.invite.id'));

        // The creator is demoted after the QR was generated. The live creator
        // check must invalidate the link instead of minting a Stage Admin.
        $secretary->update(['role' => UserRole::Servant->value]);

        $this->postJson('/api/v1/auth/register', $this->registerPayload('demoted-creator@login.test', $invite->token))
            ->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'demoted-creator@login.test']);
        $this->assertSame(0, $invite->fresh()->use_count);
    }

    public function test_expired_revoked_consumed_and_invalid_tokens_are_rejected(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $expired = $this->inviteRow([
            'created_by' => $secretary->id,
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
            'servant_assignment' => ServantAssignmentScope::StageAssignment,
            'expires_at' => now()->subMinute(),
        ]);
        $revoked = $this->inviteRow([
            'created_by' => $secretary->id,
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
            'servant_assignment' => ServantAssignmentScope::StageAssignment,
            'is_revoked' => true,
        ]);
        $consumed = $this->inviteRow([
            'created_by' => $secretary->id,
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
            'servant_assignment' => ServantAssignmentScope::StageAssignment,
            'use_count' => 1,
            'used_at' => now(),
        ]);

        $tokens = [
            'expired@login.test' => $expired->token,
            'revoked@login.test' => $revoked->token,
            'consumed@login.test' => $consumed->token,
            'invalid@login.test' => Str::random(64),
        ];

        foreach ($tokens as $email => $token) {
            $this->postJson('/api/v1/auth/register', $this->registerPayload($email, $token))
                ->assertStatus(422);

            $this->assertDatabaseMissing('users', ['email' => $email]);
        }
    }

    public function test_single_use_stage_only_qr_cannot_be_replayed(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $created = $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
            ])
            ->assertCreated();

        $invite = QRInvite::query()->findOrFail($created->json('data.invite.id'));

        $this->postJson('/api/v1/auth/register', $this->registerPayload('first-gs@login.test', $invite->token))
            ->assertCreated();

        $this->postJson('/api/v1/auth/register', $this->registerPayload('replay-gs@login.test', $invite->token))
            ->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'replay-gs@login.test']);
        $this->assertSame(1, $invite->fresh()->use_count);
        $this->assertSame(1, User::whereIn('email', ['first-gs@login.test', 'replay-gs@login.test'])->count());
    }

    public function test_cross_church_stage_binding_cannot_be_persisted(): void
    {
        $t = $this->tenant();
        $foreign = $this->tenant('Foreign');
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $this->assertSame($t['church']->id, (int) $secretary->church_id);

        // The composite tenant FK `(church_id, stage_id)` refuses a row that
        // pairs one church with another church's stage. That is the last line
        // of defence for legacy/badly-migrated data, independent of the API.
        $this->expectException(QueryException::class);

        $this->inviteRow([
            'created_by' => $secretary->id,
            'church_id' => $t['church']->id,
            'stage_id' => $foreign['stage']->id,
            'servant_assignment' => ServantAssignmentScope::StageAssignment,
        ]);
    }

    public function test_failed_registration_leaves_no_partial_account_or_consumed_invite(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $invite = $this->inviteRow([
            'created_by' => $secretary->id,
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
            // Ambiguous legacy row: no class and no assignment marker.
        ]);

        $this->postJson('/api/v1/auth/register', $this->registerPayload('partial@login.test', $invite->token))
            ->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'partial@login.test']);
        $this->assertSame(0, $invite->fresh()->use_count);
        $this->assertNull($invite->fresh()->used_at);
    }

    public function test_legacy_classless_servant_invite_is_rejected(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $invite = $this->inviteRow([
            'created_by' => $secretary->id,
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
            // No class and no `servant_assignment`: ambiguous legacy row.
        ]);

        $this->getJson('/api/v1/invite/'.$invite->token)
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.error_code', 'class_required');

        $this->postJson('/api/v1/auth/register', $this->registerPayload('legacy-classless@login.test', $invite->token))
            ->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'legacy-classless@login.test']);
    }

    public function test_legacy_class_bound_servant_invite_still_registers(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $invite = $this->inviteRow([
            'created_by' => $secretary->id,
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
            'class_id' => $t['classe']->id,
        ]);

        $this->postJson('/api/v1/auth/register', $this->registerPayload('legacy-class@login.test', $invite->token))
            ->assertCreated();

        $user = User::where('email', 'legacy-class@login.test')->firstOrFail();
        $this->assertSame(UserRole::Servant, $user->role);
        $this->assertSame($t['classe']->id, (int) $user->class_id);
        $this->assertSame($t['stage']->id, (int) $user->stage_id);
        $this->assertDatabaseHas('class_servant', [
            'class_id' => $t['classe']->id,
            'user_id' => $user->id,
        ]);
    }

    public function test_legacy_member_invite_created_by_the_secretary_is_still_redeemable(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church'], UserRole::Admin);

        $invite = $this->inviteRow([
            'type' => QRInviteType::ServantToMemberInvite,
            'created_by' => $secretary->id,
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
        ]);

        $this->postJson('/api/v1/auth/register', $this->registerPayload('legacy-member@login.test', $invite->token))
            ->assertCreated();

        $user = User::where('email', 'legacy-member@login.test')->firstOrFail();
        $this->assertSame(UserRole::Member, $user->role);
        $this->assertSame($t['church']->id, (int) $user->church_id);
        $this->assertSame($secretary->id, (int) $user->servant_id);
    }

    public function test_stage_admin_class_bound_servant_qr_still_assigns_the_class(): void
    {
        $t = $this->tenant();
        $stageAdmin = User::factory()->create([
            'role' => UserRole::StageAdmin,
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
            'class_id' => null,
            'scope' => UserScope::Stage->value,
            'application_status' => 'approved',
            'email_verified_at' => now(),
        ]);

        $created = $this->withToken($this->tokenFor($stageAdmin))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'class_id' => $t['classe']->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.invite.servant_assignment', ServantAssignmentScope::ClassAssignment->value);

        $invite = QRInvite::query()->findOrFail($created->json('data.invite.id'));

        $this->postJson('/api/v1/auth/register', $this->registerPayload('stage-admin-class@login.test', $invite->token))
            ->assertCreated();

        $user = User::where('email', 'stage-admin-class@login.test')->firstOrFail();
        $this->assertSame(UserRole::Servant, $user->role);
        $this->assertSame($t['classe']->id, (int) $user->class_id);
        $this->assertDatabaseHas('class_servant', [
            'class_id' => $t['classe']->id,
            'user_id' => $user->id,
        ]);
    }
}
