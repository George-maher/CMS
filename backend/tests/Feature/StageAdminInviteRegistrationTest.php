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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * General Secretary stage QR invitation -> Stage Admin.
 *
 * Pinned rules
 * ------------
 * 1. A stage selected by the General Secretary derives the purpose
 *    `stage_admin_registration` on the server; the client never sends it.
 * 2. Registration resolves the role from the persisted purpose only. Client
 *    role/church/stage/class/purpose values are ignored.
 * 3. A stage-less General Secretary invite creates an ordinary servant with no
 *    stage and no class.
 * 4. Legacy rows with `servant_assignment = stage` and a NULL purpose keep
 *    creating ordinary servants and can never be reinterpreted as promotions.
 * 5. A Stage Admin is stage-scoped: own stage/classes only, no stage CRUD, no
 *    church-wide General Secretary features.
 */
class StageAdminInviteRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        Permission::clearCache();
        // Functional flows issue several invites; the limiter has its own tests.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    /** @return array{church: Church, stage: Stage, class: Classe} */
    private function tenant(string $suffix = 'A'): array
    {
        $church = Church::factory()->create(['name' => 'Church '.$suffix]);
        $stage = Stage::factory()->forChurch($church)->create(['name' => 'Stage '.$suffix]);
        $class = Classe::factory()->forChurch($church)
            ->state(['stage_id' => $stage->id])
            ->create(['name' => 'Class '.$suffix]);

        return compact('church', 'stage', 'class');
    }

    private function secretary(Church $church, UserRole $role = UserRole::Admin): User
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
            'name' => 'Stage Admin QR',
            'email' => $email,
            'password' => 'StageAdmin@1234',
            'password_confirmation' => 'StageAdmin@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $token,
        ], $overrides);
    }

    /**
     * Only the church General Secretary may provision a Stage Admin.
     *
     * The retired `assistant_admin` value is intentionally absent: it holds no
     * delegated permission, so it is refused at the middleware boundary (403).
     * That inert behaviour is asserted by
     * `test_legacy_assistant_admin_cannot_issue_a_stage_invite` below instead of
     * being asserted as a working invite creator.
     *
     * @return array<string, array{0: UserRole}>
     */
    public static function generalSecretaryRoleProvider(): array
    {
        return [
            'admin' => [UserRole::Admin],
        ];
    }

    // =================================================================
    // Creation: server-derived purpose and single-use enforcement
    // =================================================================

    #[DataProvider('generalSecretaryRoleProvider')]
    public function test_stage_invite_persists_stage_admin_purpose(UserRole $role): void
    {
        $t = $this->tenant($role->value);
        $secretary = $this->secretary($t['church'], $role);

        $response = $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.invite.purpose', QRInvitePurpose::StageAdminRegistration->value)
            ->assertJsonPath('data.invite.target_role', UserRole::StageAdmin->value)
            ->assertJsonPath('data.invite.servant_assignment', ServantAssignmentScope::StageAssignment->value)
            ->assertJsonPath('data.invite.stage.id', $t['stage']->id)
            ->assertJsonPath('data.invite.max_uses', 1)
            ->assertJsonPath('data.invite.is_single_use', true);

        $invite = QRInvite::query()->findOrFail($response->json('data.invite.id'));

        $this->assertSame($t['church']->id, (int) $invite->church_id);
        $this->assertSame($t['stage']->id, (int) $invite->stage_id);
        $this->assertNull($invite->class_id);
        $this->assertSame(QRInvitePurpose::StageAdminRegistration, $invite->purpose);
        $this->assertSame(UserRole::StageAdmin, $invite->targetRole());
        $this->assertSame($secretary->id, (int) $invite->created_by);
    }

    public function test_stage_less_invite_persists_servant_purpose_without_assignment(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church']);

        $response = $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
            ])
            ->assertCreated()
            ->assertJsonPath('data.invite.purpose', QRInvitePurpose::ServantRegistration->value)
            ->assertJsonPath('data.invite.target_role', UserRole::Servant->value)
            ->assertJsonPath('data.invite.servant_assignment', null);

        $invite = QRInvite::query()->findOrFail($response->json('data.invite.id'));
        $this->assertNull($invite->stage_id);
        $this->assertNull($invite->class_id);
        $this->assertSame(QRInvitePurpose::ServantRegistration, $invite->purpose);
    }

    public function test_client_cannot_supply_purpose_or_assignment(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church']);
        $token = $this->tokenFor($secretary);

        foreach ([
            'purpose' => QRInvitePurpose::StageAdminRegistration->value,
            'servant_assignment' => ServantAssignmentScope::StageAssignment->value,
            'role' => UserRole::Admin->value,
        ] as $field => $value) {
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

    public function test_stage_invite_rejects_multiple_uses(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church']);

        $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
                'max_uses' => 3,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('max_uses');

        $this->assertSame(0, QRInvite::query()->count());
    }

    public function test_stage_invite_rejects_a_stage_from_another_church(): void
    {
        $t = $this->tenant();
        $foreign = $this->tenant('Foreign');
        $secretary = $this->secretary($t['church']);

        $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $foreign['stage']->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('stage_id');

        $this->assertSame(0, QRInvite::query()->count());
    }

    public function test_stage_admin_cannot_mint_a_stage_admin_invite(): void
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

        // A stage admin servant invite is class-bound. Supplying only a stage
        // cannot become a Stage Admin invitation.
        $this->withToken($this->tokenFor($stageAdmin))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('class_id');

        $this->assertSame(0, QRInvite::query()->count());
    }

    // =================================================================
    // Registration role resolution
    // =================================================================

    #[DataProvider('generalSecretaryRoleProvider')]
    public function test_registration_creates_a_stage_admin_for_the_invitation_stage(UserRole $role): void
    {
        $t = $this->tenant($role->value);
        $secretary = $this->secretary($t['church'], $role);

        $created = $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
            ])
            ->assertCreated();

        $token = QRInvite::query()->findOrFail($created->json('data.invite.id'))->token;

        $this->postJson('/api/v1/auth/register', $this->registerPayload('stage-admin@login.test', $token))
            ->assertCreated()
            ->assertJsonPath('data.user.role', UserRole::StageAdmin->value)
            ->assertJsonPath('data.user.stage.id', $t['stage']->id);

        $user = User::where('email', 'stage-admin@login.test')->firstOrFail();
        $this->assertSame(UserRole::StageAdmin, $user->role);
        $this->assertSame($t['church']->id, (int) $user->church_id);
        $this->assertSame($t['stage']->id, (int) $user->stage_id);
        $this->assertNull($user->class_id);
        $this->assertSame(UserScope::Stage, $user->getScope());
        $this->assertTrue($user->isStageAdmin());
        $this->assertDatabaseMissing('class_servant', ['user_id' => $user->id]);
    }

    /**
     * The retired `assistant_admin` role is recognised but inert: no delegated
     * permission means the invite endpoint refuses it before any row is written.
     * This preserves the negative coverage the provider above no longer carries.
     */
    public function test_legacy_assistant_admin_cannot_issue_a_stage_invite(): void
    {
        $t = $this->tenant();
        $legacy = $this->secretary($t['church'], UserRole::AssistantAdmin);

        $this->withToken($this->tokenFor($legacy))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
            ])
            ->assertStatus(403);

        $this->assertSame(0, QRInvite::query()->count());
    }

    public function test_registration_of_a_stage_less_invite_creates_a_plain_servant(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church']);

        $created = $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
            ])
            ->assertCreated();

        $token = QRInvite::query()->findOrFail($created->json('data.invite.id'))->token;

        $this->postJson('/api/v1/auth/register', $this->registerPayload('plain-servant@login.test', $token))
            ->assertCreated()
            ->assertJsonPath('data.user.role', UserRole::Servant->value);

        $user = User::where('email', 'plain-servant@login.test')->firstOrFail();
        $this->assertSame(UserRole::Servant, $user->role);
        $this->assertNull($user->stage_id);
        $this->assertNull($user->class_id);
        $this->assertFalse($user->isStageAdmin());
    }

    public function test_registration_ignores_tampered_role_church_stage_class_and_purpose(): void
    {
        $t = $this->tenant();
        $foreign = $this->tenant('Foreign');
        $secretary = $this->secretary($t['church']);

        $created = $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
            ])
            ->assertCreated();

        $token = QRInvite::query()->findOrFail($created->json('data.invite.id'))->token;

        $this->postJson('/api/v1/auth/register', $this->registerPayload('tampered@login.test', $token, [
            'role' => UserRole::Admin->value,
            'church_id' => $foreign['church']->id,
            'stage_id' => $foreign['stage']->id,
            'class_id' => $foreign['class']->id,
            'purpose' => QRInvitePurpose::ServantRegistration->value,
        ]))->assertCreated();

        $user = User::where('email', 'tampered@login.test')->firstOrFail();
        $this->assertSame(UserRole::StageAdmin, $user->role);
        $this->assertSame($t['church']->id, (int) $user->church_id);
        $this->assertSame($t['stage']->id, (int) $user->stage_id);
        $this->assertNull($user->class_id);
        $this->assertSame(UserScope::Stage, $user->getScope());
    }

    // =================================================================
    // Legacy protection
    // =================================================================

    public function test_legacy_stage_marker_cannot_promote_to_stage_admin(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church']);

        $invite = $this->inviteRow([
            'created_by' => $secretary->id,
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
            'servant_assignment' => ServantAssignmentScope::StageAssignment,
            'purpose' => null,
        ]);

        $this->postJson('/api/v1/auth/register', $this->registerPayload('legacy-stage@login.test', $invite->token))
            ->assertCreated();

        $user = User::where('email', 'legacy-stage@login.test')->firstOrFail();
        $this->assertSame(UserRole::Servant, $user->role);
        $this->assertFalse($user->isStageAdmin());
        $this->assertSame($t['stage']->id, (int) $user->stage_id);
    }

    public function test_legacy_classless_invite_is_still_rejected(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church']);

        $invite = $this->inviteRow([
            'created_by' => $secretary->id,
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
        ]);

        $this->postJson('/api/v1/auth/register', $this->registerPayload('legacy-classless@login.test', $invite->token))
            ->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'legacy-classless@login.test']);
        $this->assertSame(0, $invite->fresh()->use_count);
    }

    // =================================================================
    // Integrity, atomicity, concurrency
    // =================================================================

    public function test_demoted_creator_invalidates_the_invite_before_account_creation(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church']);

        $created = $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
            ])
            ->assertCreated();

        $invite = QRInvite::query()->findOrFail($created->json('data.invite.id'));

        // Authority is checked live at redemption time.
        $secretary->update(['role' => UserRole::Servant->value]);

        $this->getJson('/api/v1/invite/'.$invite->token)
            ->assertOk()
            ->assertJsonPath('data.valid', false);

        $this->postJson('/api/v1/auth/register', $this->registerPayload('demoted@login.test', $invite->token))
            ->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'demoted@login.test']);
        $this->assertSame(0, $invite->fresh()->use_count);
    }

    public function test_failed_registration_rolls_back_the_invite_and_account(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church']);

        User::factory()->create([
            'email' => 'taken@login.test',
            'church_id' => $t['church']->id,
            'application_status' => 'approved',
        ]);

        $created = $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
            ])
            ->assertCreated();

        $invite = QRInvite::query()->findOrFail($created->json('data.invite.id'));

        $this->postJson('/api/v1/auth/register', $this->registerPayload('taken@login.test', $invite->token))
            ->assertStatus(422);

        $this->assertSame(0, $invite->fresh()->use_count);
        $this->assertNull($invite->fresh()->used_at);
        $this->assertSame(1, User::where('email', 'taken@login.test')->count());
    }

    public function test_mark_as_used_rejects_a_stale_concurrent_redemption(): void
    {
        $t = $this->tenant();
        $secretary = $this->secretary($t['church']);
        $user = User::factory()->create([
            'church_id' => $t['church']->id,
            'application_status' => 'approved',
        ]);

        $invite = $this->inviteRow([
            'created_by' => $secretary->id,
            'church_id' => $t['church']->id,
            'stage_id' => $t['stage']->id,
            'purpose' => QRInvitePurpose::StageAdminRegistration,
            'servant_assignment' => ServantAssignmentScope::StageAssignment,
        ]);

        // Two requests read the same state (use_count = 0). The optimistic
        // guard must let exactly one of them consume the invite.
        $first = QRInvite::query()->findOrFail($invite->id);
        $second = QRInvite::query()->findOrFail($invite->id);

        $this->assertTrue($first->markAsUsed($user->id));
        $this->assertFalse($second->markAsUsed($user->id));

        $this->assertSame(1, $invite->fresh()->use_count);
        $this->assertSame($user->id, (int) $invite->fresh()->used_by);
    }

    // =================================================================
    // Post-registration authorization: stage-scoped only
    // =================================================================

    /** @return array{church: Church, ownStage: Stage, otherStage: Stage, ownClass: Classe, otherClass: Classe, stageAdmin: User, token: string} */
    private function registeredStageAdmin(): array
    {
        $t = $this->tenant();
        $otherStage = Stage::factory()->forChurch($t['church'])->create(['name' => 'Other Stage']);
        $otherClass = Classe::factory()->forChurch($t['church'])
            ->state(['stage_id' => $otherStage->id])
            ->create(['name' => 'Other Class']);

        $secretary = $this->secretary($t['church']);
        Permission::clearCache();

        $created = $this->withToken($this->tokenFor($secretary))
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $t['stage']->id,
            ])
            ->assertCreated();

        $invite = QRInvite::query()->findOrFail($created->json('data.invite.id'));

        $this->postJson('/api/v1/auth/register', $this->registerPayload('authorized@login.test', $invite->token))
            ->assertCreated();

        $stageAdmin = User::where('email', 'authorized@login.test')->firstOrFail();

        return [
            'church' => $t['church'],
            'ownStage' => $t['stage'],
            'otherStage' => $otherStage,
            'ownClass' => $t['class'],
            'otherClass' => $otherClass,
            'stageAdmin' => $stageAdmin,
            'token' => $this->tokenFor($stageAdmin),
        ];
    }

    public function test_registered_stage_admin_can_access_own_stage_and_classes_only(): void
    {
        $s = $this->registeredStageAdmin();

        $this->withToken($s['token'])
            ->getJson('/api/v1/stages/'.$s['ownStage']->id)
            ->assertOk();

        $this->withToken($s['token'])
            ->getJson('/api/v1/dashboard/stats')
            ->assertOk();

        $structure = $this->withToken($s['token'])
            ->getJson('/api/v1/structure/classes')
            ->assertOk();

        $stageIds = collect($structure->json('data'))->pluck('id')->all();
        $classIds = collect($structure->json('data'))
            ->flatMap(fn (array $stage) => $stage['classes'] ?? [])
            ->pluck('id')
            ->all();

        $this->assertSame([$s['ownStage']->id], $stageIds);
        $this->assertSame([$s['ownClass']->id], $classIds);
        $this->assertNotContains($s['otherClass']->id, $classIds);

        // Stage Admin manages classes within the assigned stage.
        $this->withToken($s['token'])
            ->postJson('/api/v1/classes', [
                'name' => 'New Own Class',
                'stage_id' => $s['ownStage']->id,
            ])
            ->assertCreated();
    }

    public function test_registered_stage_admin_cannot_reach_other_stages_or_manage_stages(): void
    {
        $s = $this->registeredStageAdmin();

        $this->withToken($s['token'])
            ->getJson('/api/v1/stages/'.$s['otherStage']->id)
            ->assertForbidden();

        $this->withToken($s['token'])
            ->postJson('/api/v1/classes', [
                'name' => 'Stolen Class',
                'stage_id' => $s['otherStage']->id,
            ])
            ->assertForbidden();

        $this->withToken($s['token'])
            ->postJson('/api/v1/stages', ['name' => 'Hijacked'])
            ->assertForbidden();

        $this->withToken($s['token'])
            ->putJson('/api/v1/stages/'.$s['ownStage']->id, ['name' => 'Hijacked'])
            ->assertForbidden();

        $this->withToken($s['token'])
            ->deleteJson('/api/v1/stages/'.$s['ownStage']->id)
            ->assertForbidden();
    }

    public function test_registered_stage_admin_cannot_use_church_wide_general_secretary_features(): void
    {
        $s = $this->registeredStageAdmin();

        // The General Secretary provisions church-wide privileged accounts.
        foreach ([UserRole::Admin, UserRole::AssistantAdmin] as $role) {
            $this->withToken($s['token'])
                ->postJson('/api/v1/users', [
                    'name' => 'Privileged',
                    'email' => strtolower($role->value).'-attempt@login.test',
                    'password' => 'Password@1234',
                    'password_confirmation' => 'Password@1234',
                    'role' => $role->value,
                ])
                ->assertForbidden();
        }

        $member = User::factory()->create([
            'role' => UserRole::Member,
            'church_id' => $s['church']->id,
            'stage_id' => $s['ownStage']->id,
            'class_id' => $s['ownClass']->id,
            'scope' => UserScope::Self->value,
            'application_status' => 'approved',
        ]);
        $otherStageMember = User::factory()->create([
            'role' => UserRole::Member,
            'church_id' => $s['church']->id,
            'stage_id' => $s['otherStage']->id,
            'class_id' => $s['otherClass']->id,
            'scope' => UserScope::Self->value,
            'application_status' => 'approved',
        ]);

        $this->withToken($s['token'])
            ->postJson('/api/v1/users/'.$member->id.'/promote', [
                'role' => UserRole::Admin->value,
            ])
            ->assertForbidden();

        // User listing stays stage-scoped, never church-wide.
        $listing = $this->withToken($s['token'])
            ->getJson('/api/v1/users')
            ->assertOk();

        $emails = collect($listing->json('data'))->pluck('email')->all();
        $this->assertContains($member->email, $emails);
        $this->assertNotContains($otherStageMember->email, $emails);
    }
}
