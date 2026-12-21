<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ProfileUpdateRequestStatus;
use App\Enums\RoleChangeReason;
use App\Enums\UserRole;
use App\Enums\UserScope;
use App\Exceptions\RoleChangeDeniedException;
use App\Models\Church;
use App\Models\ChurchApplication;
use App\Models\Classe;
use App\Models\Permission;
use App\Models\ProfileUpdateRequest;
use App\Models\Scopes\UserTenantScope;
use App\Models\Stage;
use App\Models\User;
use App\Services\ChurchApplicationService;
use App\Services\ProfileUpdateRequestService;
use App\Services\RoleAssignmentService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Permanent regression suite for the role-integrity fix.
 *
 * The production bug: a General Secretary (`admin`) was silently rewritten to
 * `servant` after opening an invitation link. Invite acceptance used to
 * overwrite `role`, `scope` and placement unconditionally.
 *
 * These tests pin the authority matrix that replaced that behaviour:
 *
 *   - who may grant which role;
 *   - self-promotion is forbidden outside the single invite onboarding path;
 *   - cross-church and cross-stage assignments are refused;
 *   - a church keeps its last active General Secretary;
 *   - an approved church application durably yields a real `admin`, including
 *     across a fresh login and `/auth/me`.
 */
class RoleIntegrityTest extends TestCase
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

    private function authority(): RoleAssignmentService
    {
        return app(RoleAssignmentService::class);
    }

    private function assertDenied(callable $action, string $code): void
    {
        try {
            $action();
            $this->fail('The role change was expected to be refused with '.$code.'.');
        } catch (RoleChangeDeniedException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }

    public function test_platform_admin_can_assign_a_church_admin(): void
    {
        $t = $this->tenant();
        $platform = $this->makeUser(UserRole::PlatformAdmin, null);
        $member = $this->makeUser(UserRole::Member, $t['church']->id, $t['stage']->id, $t['classe']->id);

        $this->authority()->assign(
            target: $member,
            newRole: UserRole::Admin,
            reason: RoleChangeReason::Promotion,
            actor: $platform,
            placement: ['stage_id' => null, 'class_id' => null],
        );

        $member->refresh();
        $this->assertSame(UserRole::Admin, $member->role);
        $this->assertSame(UserScope::Church, $member->scope);
        $this->assertNull($member->stage_id);
        $this->assertNull($member->class_id);
    }

    public function test_platform_admin_role_can_never_be_assigned(): void
    {
        $t = $this->tenant();
        $platform = $this->makeUser(UserRole::PlatformAdmin, null);
        $member = $this->makeUser(UserRole::Member, $t['church']->id, $t['stage']->id, $t['classe']->id);

        $this->assertDenied(
            fn () => $this->authority()->assign($member, UserRole::PlatformAdmin, RoleChangeReason::Promotion, $platform),
            'ROLE_PLATFORM_ADMIN_IMMUTABLE',
        );
    }

    public function test_general_secretary_can_promote_a_member_to_servant(): void
    {
        $t = $this->tenant();
        $admin = $this->makeUser(UserRole::Admin, $t['church']->id);
        $member = $this->makeUser(UserRole::Member, $t['church']->id, $t['stage']->id, $t['classe']->id);

        $this->authority()->assign(
            target: $member,
            newRole: UserRole::Servant,
            reason: RoleChangeReason::Promotion,
            actor: $admin,
            placement: ['stage_id' => $t['stage']->id, 'class_id' => $t['classe']->id],
        );

        $this->assertSame(UserRole::Servant, $member->fresh()->role);
    }

    public function test_legacy_assistant_admin_cannot_appoint_a_full_church_admin(): void
    {
        $t = $this->tenant();
        // The role value is recognised but no longer confers General Secretary
        // authority: a legacy assistant cannot mint a peer administrator.
        $assistant = $this->makeUser(UserRole::AssistantAdmin, $t['church']->id);
        $member = $this->makeUser(UserRole::Member, $t['church']->id, $t['stage']->id, $t['classe']->id);

        $this->assertDenied(
            fn () => $this->authority()->assign(
                $member,
                UserRole::Admin,
                RoleChangeReason::Promotion,
                $assistant,
                ['stage_id' => null, 'class_id' => null],
            ),
            'ROLE_CHANGE_FORBIDDEN',
        );

        $this->assertSame(UserRole::Member, $member->fresh()->role);
    }

    public function test_stage_admin_can_manage_servants_inside_its_stage(): void
    {
        $t = $this->tenant();
        $stageAdmin = $this->makeUser(UserRole::StageAdmin, $t['church']->id, $t['stage']->id);
        $member = $this->makeUser(UserRole::Member, $t['church']->id, $t['stage']->id, $t['classe']->id);

        $this->authority()->assign(
            target: $member,
            newRole: UserRole::Servant,
            reason: RoleChangeReason::Promotion,
            actor: $stageAdmin,
            placement: ['stage_id' => $t['stage']->id, 'class_id' => $t['classe']->id],
        );

        $this->assertSame(UserRole::Servant, $member->fresh()->role);
    }

    public function test_stage_admin_cannot_grant_stage_leadership(): void
    {
        $t = $this->tenant();
        $stageAdmin = $this->makeUser(UserRole::StageAdmin, $t['church']->id, $t['stage']->id);
        $member = $this->makeUser(UserRole::Member, $t['church']->id, $t['stage']->id, $t['classe']->id);

        $this->assertDenied(
            fn () => $this->authority()->assign(
                $member,
                UserRole::StageAdmin,
                RoleChangeReason::Promotion,
                $stageAdmin,
                ['stage_id' => $t['stage']->id],
            ),
            'ROLE_CHANGE_FORBIDDEN',
        );
    }

    public function test_servant_cannot_grant_roles(): void
    {
        $t = $this->tenant();
        $servant = $this->makeUser(UserRole::Servant, $t['church']->id, $t['stage']->id, $t['classe']->id);
        $member = $this->makeUser(UserRole::Member, $t['church']->id, $t['stage']->id, $t['classe']->id);

        $this->assertDenied(
            fn () => $this->authority()->assign(
                $member,
                UserRole::Servant,
                RoleChangeReason::Promotion,
                $servant,
                ['stage_id' => $t['stage']->id, 'class_id' => $t['classe']->id],
            ),
            'ROLE_CHANGE_FORBIDDEN',
        );
    }

    public function test_a_church_admin_cannot_touch_another_church(): void
    {
        $a = $this->tenant('A');
        $b = $this->tenant('B');
        $adminA = $this->makeUser(UserRole::Admin, $a['church']->id);
        $memberB = $this->makeUser(UserRole::Member, $b['church']->id, $b['stage']->id, $b['classe']->id);

        $this->assertDenied(
            fn () => $this->authority()->assign($memberB, UserRole::Servant, RoleChangeReason::Promotion, $adminA),
            'ROLE_CHANGE_FORBIDDEN',
        );

        $this->assertSame(UserRole::Member, $memberB->fresh()->role);
    }

    public function test_a_stage_admin_cannot_touch_a_sibling_stage(): void
    {
        $t = $this->tenant();
        $sibling = Stage::factory()->forChurch($t['church'])->create(['name' => 'Sibling']);
        $siblingClass = Classe::factory()->forChurch($t['church'])->state(['stage_id' => $sibling->id])->create();

        $stageAdmin = $this->makeUser(UserRole::StageAdmin, $t['church']->id, $t['stage']->id);
        $member = $this->makeUser(UserRole::Member, $t['church']->id, $sibling->id, $siblingClass->id);

        $this->assertDenied(
            fn () => $this->authority()->assign(
                $member,
                UserRole::Servant,
                RoleChangeReason::Promotion,
                $stageAdmin,
                ['stage_id' => $sibling->id, 'class_id' => $siblingClass->id],
            ),
            'ROLE_CHANGE_FORBIDDEN',
        );
    }

    public function test_the_last_general_secretary_of_a_church_cannot_be_demoted(): void
    {
        $t = $this->tenant();
        $platform = $this->makeUser(UserRole::PlatformAdmin, null);
        $soleAdmin = $this->makeUser(UserRole::Admin, $t['church']->id);

        $this->assertDenied(
            fn () => $this->authority()->assign(
                $soleAdmin,
                UserRole::Member,
                RoleChangeReason::Demotion,
                $platform,
                ['stage_id' => null, 'class_id' => null],
            ),
            'ROLE_LAST_GENERAL_SECRETARY',
        );

        $this->assertSame(UserRole::Admin, $soleAdmin->fresh()->role);
    }

    public function test_an_administrator_cannot_change_their_own_role_through_the_user_endpoint(): void
    {
        $t = $this->tenant();
        $admin = $this->makeUser(UserRole::Admin, $t['church']->id);
        $token = $admin->createToken('test', [$admin->role->value])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/v1/users/'.$admin->id, ['role' => UserRole::Member->value])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        $this->assertSame(UserRole::Admin, $admin->fresh()->role);
    }

    public function test_a_profile_update_request_cannot_smuggle_a_role_change(): void
    {
        $t = $this->tenant();
        $admin = $this->makeUser(UserRole::Admin, $t['church']->id);
        $member = $this->makeUser(UserRole::Member, $t['church']->id, $t['stage']->id, $t['classe']->id);

        $originalScope = $member->scope;
        $originalClassId = $member->class_id;

        // A tampered payload (or a future bug that persists extra keys) must
        // never be applied verbatim: approval re-filters to the profile fields.
        $profileRequest = ProfileUpdateRequest::create([
            'user_id' => $member->id,
            'church_id' => $t['church']->id,
            'status' => ProfileUpdateRequestStatus::Pending,
            'old_values' => [
                'name' => $member->name,
                'phone' => $member->phone,
                'email' => $member->email,
                'address' => $member->address,
            ],
            'new_values' => [
                'name' => 'Renamed Member',
                'role' => UserRole::Admin->value,
                'scope' => UserScope::Church->value,
                'church_id' => $t['church']->id,
                'stage_id' => null,
                'class_id' => null,
            ],
        ]);

        app(ProfileUpdateRequestService::class)->approve((int) $profileRequest->id, (int) $admin->id);

        $member->refresh();

        $this->assertSame('Renamed Member', $member->name);
        $this->assertSame(UserRole::Member, $member->role);
        $this->assertSame($originalScope, $member->scope);
        $this->assertSame($originalClassId, $member->class_id);
        $this->assertSame((int) $t['church']->id, (int) $member->church_id);
    }

    public function test_an_approved_church_application_durably_yields_a_general_secretary(): void
    {
        $platform = $this->makeUser(UserRole::PlatformAdmin, null);
        $application = ChurchApplication::factory()->pending()->create([
            'contact_email' => 'founder@login.test',
        ]);

        $applicant = User::withoutGlobalScope(UserTenantScope::class)->create([
            'church_application_id' => $application->id,
            'name' => 'Founding Secretary',
            'email' => 'founder@login.test',
            'password' => Hash::make('Founder@1234'),
            'role' => UserRole::Admin,
            'scope' => UserScope::Self->value,
            'application_status' => 'pending',
            'is_active' => true,
        ]);

        app(ChurchApplicationService::class)->approve($application, $platform);

        $applicant->refresh();
        $this->assertSame(UserRole::Admin, $applicant->role);
        $this->assertSame(UserScope::Church, $applicant->scope);
        $this->assertSame('approved', $applicant->application_status);
        $this->assertNotNull($applicant->church_id);

        // The role must survive the round trip the bug corrupted:
        // approve -> fresh login -> /auth/me.
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'founder@login.test',
            'password' => 'Founder@1234',
        ])->assertOk();

        /** @var string $token */
        $token = $login->json('data.token');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.role', UserRole::Admin->value);
    }
}
