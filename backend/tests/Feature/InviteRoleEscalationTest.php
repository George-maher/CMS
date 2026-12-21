<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\QRInvitePurpose;
use App\Enums\QRInviteType;
use App\Enums\ServantAssignmentScope;
use App\Enums\UserRole;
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
 * Regression coverage for the invitation role-rewrite that caused the
 * production incident.
 *
 * Invitation acceptance must never rewrite an existing account's role. It may
 * only be used to register a brand-new account; an authenticated invitee is
 * told to ask a General Secretary. The checks happen inside the same database
 * transaction that consumes the invitation, so a refused acceptance leaves the
 * invite unused and the account's tokens intact.
 */
class InviteRoleEscalationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        Permission::clearCache();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    /** @return array{church: Church, stage: Stage, classe: Classe} */
    private function tenant(): array
    {
        $church = Church::factory()->create();
        $stage = Stage::factory()->forChurch($church)->create();
        $classe = Classe::factory()->forChurch($church)->state(['stage_id' => $stage->id])->create();

        return compact('church', 'stage', 'classe');
    }

    /** @param array<string, mixed> $overrides */
    private function makeUser(UserRole $role, Church $church, ?int $stageId = null, ?int $classId = null, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'church_id' => $church->id,
            'stage_id' => $stageId,
            'class_id' => $classId,
            'scope' => $role->defaultScope()->value,
            'application_status' => 'approved',
            'is_active' => true,
            'email_verified_at' => now(),
        ], $overrides));
    }

    /** @param array<string, mixed> $overrides */
    private function invite(Church $church, int $createdBy, array $overrides = []): QRInvite
    {
        return QRInvite::create(array_merge([
            'type' => QRInviteType::AdminToServantInvite,
            'purpose' => QRInvitePurpose::ServantRegistration,
            'token' => Str::random(64),
            'created_by' => $createdBy,
            'church_id' => $church->id,
            'expires_at' => now()->addHours(4),
            'is_single_use' => true,
            'max_uses' => 1,
            'use_count' => 0,
        ], $overrides));
    }

    private function bearer(User $user): string
    {
        return $user->createToken('test', [$user->role->value])->plainTextToken;
    }

    /**
     * Only the church General Secretary. The retired `assistant_admin` value is
     * intentionally excluded: it holds no delegated permission and is refused
     * at the route middleware boundary (403) before any role-rewrite logic can
     * run. That inert behaviour is asserted separately below.
     *
     * @return array<string, array{0: UserRole}>
     */
    public static function generalSecretaryProvider(): array
    {
        return [
            'admin' => [UserRole::Admin],
        ];
    }

    #[DataProvider('generalSecretaryProvider')]
    public function test_a_general_secretary_cannot_be_downgraded_by_accepting_a_servant_invite(UserRole $role): void
    {
        $t = $this->tenant();
        $secretary = $this->makeUser($role, $t['church']);
        $invite = $this->invite($t['church'], $secretary->id, [
            'stage_id' => $t['stage']->id,
            'servant_assignment' => ServantAssignmentScope::StageAssignment,
            'purpose' => QRInvitePurpose::ServantRegistration,
        ]);

        $token = $this->bearer($secretary);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/invite/'.$invite->token.'/accept')
            ->assertStatus(409)
            ->assertJsonPath('code', 'ROLE_INVITE_DOWNGRADE_FORBIDDEN');

        $secretary->refresh();
        $this->assertSame($role, $secretary->role);

        // The invitation was not consumed and the session was not revoked.
        $this->assertDatabaseHas('qr_invites', [
            'id' => $invite->id,
            'use_count' => 0,
            'used_at' => null,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.role', $role->value);
    }

    /**
     * The retired `assistant_admin` role is inert. The accept endpoint requires
     * a delegated permission (`manage_invites` or `record_attendance`) that this
     * role no longer holds, so the request is refused with 403 before any
     * role-rewrite or DB write. This is the hardened contract, not a regression.
     */
    public function test_legacy_assistant_admin_cannot_reach_the_accept_endpoint_at_all(): void
    {
        $t = $this->tenant();
        $legacy = $this->makeUser(UserRole::AssistantAdmin, $t['church']);

        $invite = $this->invite($t['church'], $legacy->id, [
            'stage_id' => $t['stage']->id,
            'servant_assignment' => ServantAssignmentScope::StageAssignment,
            'purpose' => QRInvitePurpose::ServantRegistration,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$this->bearer($legacy))
            ->postJson('/api/v1/invite/'.$invite->token.'/accept')
            ->assertStatus(403);

        $this->assertSame(UserRole::AssistantAdmin, $legacy->fresh()->role);
        $this->assertDatabaseHas('qr_invites', [
            'id' => $invite->id,
            'use_count' => 0,
            'used_at' => null,
        ]);
    }

    public function test_a_servant_cannot_escalate_to_stage_admin_by_accepting_an_invite(): void
    {
        $t = $this->tenant();
        $admin = $this->makeUser(UserRole::Admin, $t['church']);
        $servant = $this->makeUser(UserRole::Servant, $t['church'], $t['stage']->id, $t['classe']->id);

        $invite = $this->invite($t['church'], $admin->id, [
            'purpose' => QRInvitePurpose::StageAdminRegistration,
            'servant_assignment' => ServantAssignmentScope::StageAssignment,
            'stage_id' => $t['stage']->id,
            'class_id' => null,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$this->bearer($servant))
            ->postJson('/api/v1/invite/'.$invite->token.'/accept')
            ->assertStatus(409)
            ->assertJsonPath('code', 'ROLE_INVITE_ELEVATION_FORBIDDEN');

        $this->assertSame(UserRole::Servant, $servant->fresh()->role);
        $this->assertDatabaseHas('qr_invites', ['id' => $invite->id, 'use_count' => 0]);
    }

    public function test_a_stage_admin_cannot_be_downgraded_by_accepting_a_servant_invite(): void
    {
        $t = $this->tenant();
        $stageAdmin = $this->makeUser(UserRole::StageAdmin, $t['church'], $t['stage']->id);
        $invite = $this->invite($t['church'], $stageAdmin->id, [
            'stage_id' => $t['stage']->id,
            'class_id' => $t['classe']->id,
            'servant_assignment' => ServantAssignmentScope::ClassAssignment,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$this->bearer($stageAdmin))
            ->postJson('/api/v1/invite/'.$invite->token.'/accept')
            ->assertStatus(409)
            ->assertJsonPath('code', 'ROLE_INVITE_DOWNGRADE_FORBIDDEN');

        $this->assertSame(UserRole::StageAdmin, $stageAdmin->fresh()->role);
    }

    public function test_a_member_cannot_reach_the_accept_endpoint_at_all(): void
    {
        $t = $this->tenant();
        $admin = $this->makeUser(UserRole::Admin, $t['church']);
        $member = $this->makeUser(UserRole::Member, $t['church'], $t['stage']->id, $t['classe']->id);

        $invite = $this->invite($t['church'], $admin->id, [
            'stage_id' => $t['stage']->id,
            'class_id' => $t['classe']->id,
            'servant_assignment' => ServantAssignmentScope::ClassAssignment,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$this->bearer($member))
            ->postJson('/api/v1/invite/'.$invite->token.'/accept')
            ->assertStatus(403);

        $this->assertSame(UserRole::Member, $member->fresh()->role);
        $this->assertDatabaseHas('qr_invites', ['id' => $invite->id, 'use_count' => 0]);
    }

    public function test_an_unknown_invitee_role_cannot_be_rewritten_by_a_member_invite(): void
    {
        $t = $this->tenant();
        $admin = $this->makeUser(UserRole::Admin, $t['church']);
        $servant = $this->makeUser(UserRole::Servant, $t['church'], $t['stage']->id, $t['classe']->id);

        $invite = $this->invite($t['church'], $admin->id, [
            'type' => QRInviteType::ServantToMemberInvite,
            'purpose' => null,
            'stage_id' => $t['stage']->id,
            'class_id' => $t['classe']->id,
            'servant_assignment' => null,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$this->bearer($servant))
            ->postJson('/api/v1/invite/'.$invite->token.'/accept')
            ->assertStatus(409)
            ->assertJsonPath('code', 'ROLE_INVITE_DOWNGRADE_FORBIDDEN');

        $this->assertSame(UserRole::Servant, $servant->fresh()->role);
    }
}
