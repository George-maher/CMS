<?php

namespace Tests\Feature;

use App\Enums\QRInviteType;
use App\Enums\UserRole;
use App\Enums\UserScope;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FullServantFlowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test the complete flow:
     * 1. Create a Church
     * 2. Create Church Admin (General Secretary)
     * 3. Church Admin logs in
     * 4. Church Admin creates a stage-scoped QR invitation
     * 5. The invitee registers as Stage Admin for that stage
     * 6. Stage Admin logs in (invitation acceptance established verification)
     * 7. Stage Admin accesses /me
     * 8. Stage Admin issues a member invitation within their own stage
     */
    public function test_complete_church_admin_to_stage_admin_flow(): void
    {
        // 1. Create a Church
        $church = Church::factory()->create();
        $stage = Stage::factory()->forChurch($church)->create();

        // 2. Create Church Admin for that Church
        $admin = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $church->id,
            'application_status' => 'approved',
            'email_verified_at' => now(),
        ]);

        // 3. Church Admin logs in
        $adminLoginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'password',
        ]);
        $adminLoginResponse->assertStatus(200);
        $adminToken = $adminLoginResponse->json('data.token');
        $this->assertNotNull($adminToken);

        // 4. Church Admin (General Secretary) creates a stage-scoped QR
        //    invitation. Selecting a stage makes the invitee the Stage Admin of
        //    exactly that stage, with no class membership.
        $inviteResponse = $this->withHeader('Authorization', "Bearer $adminToken")
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'stage_id' => $stage->id,
            ]);
        $inviteResponse->assertStatus(201);
        $inviteResponse->assertJsonPath('data.invite.servant_assignment', 'stage');
        $inviteToken = $inviteResponse->json('data.url');
        $this->assertStringContainsString('invite/', $inviteToken);
        // Extract token from URL
        $inviteToken = basename($inviteToken);

        // 5. Stage Admin registers via invitation
        $servantEmail = 'servant@test.com';
        $servantPassword = 'Test@1234';
        $registerResponse = $this->postJson('/api/v1/auth/register', [
            'name' => 'Test Servant',
            'email' => $servantEmail,
            'password' => $servantPassword,
            'password_confirmation' => $servantPassword,
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $inviteToken,
        ]);
        $registerResponse->assertStatus(201);
        $this->assertEquals('stage_admin', $registerResponse->json('data.user.role'));

        // Get the created Stage Admin
        $servant = User::where('email', $servantEmail)->first();
        $this->assertNotNull($servant);
        $this->assertEquals(UserRole::StageAdmin->value, $servant->role->value);
        $this->assertEquals($church->id, $servant->church_id);
        $this->assertTrue($servant->is_active);
        $this->assertEquals('approved', $servant->application_status);
        $this->assertSame($stage->id, (int) $servant->stage_id);
        $this->assertNull($servant->class_id);
        $this->assertSame(UserScope::Stage, $servant->getScope());

        // 6. Invitation acceptance established the verified email state, so
        //    no separate verification round-trip is required.
        $this->assertNotNull($servant->email_verified_at);
        $this->assertNull($servant->email_verification_token);
        $this->assertNull($servant->email_verification_token_expires_at);

        // 7. Servant logs in
        $servantLoginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => $servantEmail,
            'password' => $servantPassword,
        ]);
        if ($servantLoginResponse->status() !== 200) {
            dump($servantLoginResponse->json());
        }
        $servantLoginResponse->assertStatus(200)
            ->assertJsonPath('data.user.role', 'stage_admin')
            ->assertJsonPath('data.access_state', 'full');
        $servantToken = $servantLoginResponse->json('data.token');
        $this->assertNotNull($servantToken);

        // Check the user data structure: the invite assigned the stage but no
        // class, so `classe` is present (frontend contract) and null.
        $userData = $servantLoginResponse->json('data.user');
        $this->assertArrayHasKey('classe', $userData);
        $this->assertNull($userData['classe']);
        $this->assertSame($stage->id, $userData['stage_id']);
        // `stage` is a non-optional key and is eager-loaded at login so the
        // Stage Admin UI can show the assigned stage name.
        $this->assertArrayHasKey('stage', $userData);
        $this->assertSame($stage->id, $userData['stage']['id']);
        // church is a non-optional key in the frontend contract, never dropped
        $this->assertArrayHasKey('church', $userData);
        $this->assertSame($church->id, $userData['church']['id']);
        $this->assertArrayHasKey('created_by', $userData);
        $this->assertSame($admin->id, $userData['created_by']['id']);

        // 8. Stage Admin accesses /me
        $meResponse = $this->withHeader('Authorization', "Bearer $servantToken")
            ->getJson('/api/v1/auth/me');
        $meResponse->assertStatus(200)
            ->assertJsonPath('data.user.role', 'stage_admin')
            ->assertJsonPath('data.user.church_id', $church->id)
            ->assertJsonPath('data.user.church.id', $church->id);

        // 9. Stage Admin can create member invites within their own stage
        $memberInviteResponse = $this->withHeader('Authorization', "Bearer $servantToken")
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::ServantToMemberInvite->value,
            ]);
        $memberInviteResponse->assertStatus(201);

        // 10. A servant from another church cannot be reached with this token.
        //     The isolation is enforced server-side (UserPolicy): the response
        //     is a refusal, never another tenant's data.
        $otherChurch = Church::factory()->create();
        $otherServant = User::factory()->create([
            'role' => UserRole::Servant,
            'church_id' => $otherChurch->id,
            'application_status' => 'approved',
            'email_verified_at' => now(),
        ]);

        // Cross-church users are invisible through the church scope, so the
        // Stage Admin gets a 404 (prevents enumeration) instead of data.
        $this->withHeader('Authorization', "Bearer $servantToken")
            ->getJson("/api/v1/users/{$otherServant->id}")
            ->assertStatus(404);
    }

    /**
     * Test the complete flow with class assignment during registration.
     *
     * Class-bound servant invites are the Stage Admin workflow: only the stage
     * owner may bind a servant QR to one of the stage's classes. The General
     * Secretary flow is stage-only and covered above.
     */
    public function test_complete_flow_with_class_assignment(): void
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

        $adminLoginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => $stageAdmin->email,
            'password' => 'password',
        ]);
        $adminToken = $adminLoginResponse->json('data.token');

        // Create servant invite with class_id
        $inviteResponse = $this->withHeader('Authorization', "Bearer $adminToken")
            ->postJson('/api/v1/qr/invites', [
                'type' => QRInviteType::AdminToServantInvite->value,
                'class_id' => $classe->id,
            ]);
        $inviteResponse->assertStatus(201);
        $inviteResponse->assertJsonPath('data.invite.servant_assignment', 'class');
        $inviteToken = basename($inviteResponse->json('data.url'));

        $servantEmail = 'servant2@test.com';
        $servantPassword = 'Test@1234';
        $registerResponse = $this->postJson('/api/v1/auth/register', [
            'name' => 'Test Servant 2',
            'email' => $servantEmail,
            'password' => $servantPassword,
            'password_confirmation' => $servantPassword,
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $inviteToken,
        ]);
        $registerResponse->assertStatus(201);

        $servant = User::where('email', $servantEmail)->first();
        $this->assertEquals($classe->id, $servant->class_id);
        $this->assertEquals($stage->id, $servant->stage_id);
        $this->assertNotNull($servant->email_verified_at);

        // Login
        $servantLoginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => $servantEmail,
            'password' => $servantPassword,
        ]);
        $servantLoginResponse->assertStatus(200)
            ->assertJsonPath('data.user.role', 'servant')
            ->assertJsonPath('data.user.classe.id', $classe->id);
    }
}
