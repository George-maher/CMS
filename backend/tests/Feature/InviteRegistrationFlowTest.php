<?php

namespace Tests\Feature;

use App\Contracts\FileUploadServiceInterface;
use App\Enums\QRInviteType;
use App\Enums\UserRole;
use App\Models\Church;
use App\Models\Classe;
use App\Models\QRInvite;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class InviteRegistrationFlowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * End-to-end test: Invite → Register → Login
     *
     * Invitation acceptance is the proof of email ownership for this tenant,
     * so registration completes the account as already verified and the user
     * can log in immediately. No email round-trip is involved.
     */
    public function test_complete_invite_register_login_flow(): void
    {
        // 1. SETUP: Create church and admin who sends invite
        $church = Church::factory()->create();
        $admin = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $church->id,
        ]);

        // 2. CREATE INVITE: Admin creates a member invite
        $invite = QRInvite::create([
            'type' => QRInviteType::ServantToMemberInvite,
            'token' => str_repeat('a', 64),
            'created_by' => $admin->id,
            'church_id' => $church->id,
            'expires_at' => now()->addHours(4),
            'is_single_use' => true,
            'max_uses' => 1,
            'use_count' => 0,
        ]);

        $password = 'Test@1234';
        $email = 'e2eflow@test.com';
        $name = 'E2E Test Member';

        // 3. REGISTER VIA INVITE: User registers using the invite token
        $registerResponse = $this->postJson('/api/v1/auth/register', [
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
        ]);

        $registerResponse->assertStatus(201)
            ->assertJsonStructure([
                'data' => ['user' => ['id', 'name', 'email', 'role']],
                'message',
            ])
            ->assertJsonPath('data.user.role', 'member')
            ->assertJsonMissingPath('data.token'); // Registration doesn't return token

        // Verify user was created with correct data
        $user = User::where('email', $email)->first();
        $this->assertNotNull($user);
        $this->assertEquals($name, $user->name);
        $this->assertEquals($email, $user->email);
        $this->assertEquals(UserRole::Member->value, $user->role->value);
        $this->assertEquals($church->id, $user->church_id);
        $this->assertTrue($user->is_active);
        $this->assertEquals('approved', $user->application_status);

        // 4. INVITATION ACCEPTANCE ESTABLISHES THE VERIFIED EMAIL STATE
        $this->assertNotNull($user->email_verified_at);
        // No pending verification work is left behind.
        $this->assertNull($user->email_verification_token);
        $this->assertNull($user->email_verification_token_expires_at);

        // 5. VERIFY PASSWORD IS CORRECTLY HASHED (not double-hashed)
        $this->assertTrue(Hash::check($password, $user->password));

        // 6. LOGIN IMMEDIATELY AFTER ACCEPTING THE INVITATION
        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => $password,
        ]);

        $loginResponse->assertStatus(200)
            ->assertJsonStructure([
                'data' => ['user', 'token', 'token_type', 'application_status', 'access_state'],
            ])
            ->assertJsonPath('data.user.email', $email)
            ->assertJsonPath('data.user.role', 'member')
            ->assertJsonPath('data.access_state', 'full');

        // 7. VERIFY INVITE WAS CONSUMED
        $invite->refresh();
        $this->assertEquals(1, $invite->use_count);
        $this->assertNotNull($invite->used_at);
        $this->assertEquals($user->id, $invite->used_by);
    }

    /**
     * The login gate is NOT removed: any account whose email is unverified is
     * still refused, with the typed EMAIL_NOT_VERIFIED contract.
     */
    public function test_unverified_account_is_still_refused_at_login(): void
    {
        $church = Church::factory()->create();

        $user = User::factory()->create([
            'email' => 'legacy-unverified@test.com',
            'password' => Hash::make('Test@1234'),
            'application_status' => 'approved',
            'church_id' => $church->id,
            'role' => UserRole::Servant,
            'email_verified_at' => null,
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'legacy-unverified@test.com',
            'password' => 'Test@1234',
        ]);

        $response->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED')
            ->assertJsonPath('message', __('auth.email_not_verified'));

        $this->assertNotNull($user->id);
    }

    /**
     * Test the verify-email endpoint with valid token
     */
    public function test_verify_email_endpoint_with_valid_token(): void
    {
        // Create user with known verification token
        $user = User::factory()->create([
            'email' => 'verify-test@test.com',
            'email_verified_at' => null,
            'email_verification_token' => Hash::make('a'.str_repeat('a', 63)), // raw token = 'a' x 64
            'email_verification_token_expires_at' => now()->addHours(12),
            'password' => Hash::make('Test@1234'),
        ]);

        // Verify with correct token
        $response = $this->postJson('/api/v1/auth/verify-email', [
            'email' => 'verify-test@test.com',
            'token' => 'a'.str_repeat('a', 63), // 64 chars
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('message', 'Email verified successfully. You can now log in.');

        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->email_verification_token);
        $this->assertNull($user->email_verification_token_expires_at);
    }

    /**
     * Test the verify-email endpoint rejects invalid token
     */
    public function test_verify_email_endpoint_rejects_invalid_token(): void
    {
        $user = User::factory()->create([
            'email' => 'verify-invalid@test.com',
            'email_verified_at' => null,
            'email_verification_token' => Hash::make('a'.str_repeat('a', 63)),
            'email_verification_token_expires_at' => now()->addHours(12),
            'password' => Hash::make('Test@1234'),
        ]);

        // Wrong token
        $response = $this->postJson('/api/v1/auth/verify-email', [
            'email' => 'verify-invalid@test.com',
            'token' => 'b'.str_repeat('b', 63), // Different 64-char token
        ]);

        $response->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'VERIFICATION_FAILED')
            ->assertJsonPath('message', 'Invalid or expired verification link.');
    }

    /**
     * Test the verify-email endpoint rejects expired token
     */
    public function test_verify_email_endpoint_rejects_expired_token(): void
    {
        $user = User::factory()->create([
            'email' => 'verify-expired@test.com',
            'email_verified_at' => null,
            'email_verification_token' => Hash::make('a'.str_repeat('a', 63)),
            'email_verification_token_expires_at' => now()->subHour(), // Expired
            'password' => Hash::make('Test@1234'),
        ]);

        $response = $this->postJson('/api/v1/auth/verify-email', [
            'email' => 'verify-expired@test.com',
            'token' => 'a'.str_repeat('a', 63),
        ]);

        $response->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'VERIFICATION_FAILED')
            ->assertJsonPath('message', 'Invalid or expired verification link.');
    }

    /**
     * Test the verify-email endpoint rejects token for wrong email
     */
    public function test_verify_email_endpoint_rejects_wrong_email(): void
    {
        $user = User::factory()->create([
            'email' => 'verify-email@test.com',
            'email_verified_at' => null,
            'email_verification_token' => Hash::make('a'.str_repeat('a', 63)),
            'email_verification_token_expires_at' => now()->addHours(12),
            'password' => Hash::make('Test@1234'),
        ]);

        // Correct token but wrong email
        $response = $this->postJson('/api/v1/auth/verify-email', [
            'email' => 'wrong-email@test.com',
            'token' => 'a'.str_repeat('a', 63),
        ]);

        $response->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'VERIFICATION_FAILED')
            ->assertJsonPath('message', 'Invalid or expired verification link.');
    }

    /**
     * Test that wrong password after verification fails correctly
     */
    public function test_wrong_password_after_verification_fails(): void
    {
        $church = Church::factory()->create();
        $admin = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $church->id,
        ]);

        $invite = QRInvite::create([
            'type' => QRInviteType::ServantToMemberInvite,
            'token' => str_repeat('b', 64),
            'created_by' => $admin->id,
            'church_id' => $church->id,
            'expires_at' => now()->addHours(4),
            'is_single_use' => true,
            'max_uses' => 1,
            'use_count' => 0,
        ]);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Wrong Pass User',
            'email' => 'wrongpass@test.com',
            'password' => 'CorrectPass123',
            'password_confirmation' => 'CorrectPass123',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
        ])->assertStatus(201);

        $user = User::where('email', 'wrongpass@test.com')->first();
        $this->assertNotNull($user->email_verified_at);

        // Try with wrong password
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'wrongpass@test.com',
            'password' => 'WrongPass123',
        ]);

        $response->assertStatus(401)
            ->assertJsonPath('code', 'LOGIN_FAILED')
            ->assertJsonPath('message', __('auth.failed'));
    }

    /**
     * Test invite registration for servant role
     */
    public function test_invite_register_servant_then_login(): void
    {
        $church = Church::factory()->create();
        $stage = Stage::factory()->forChurch($church)->create();
        $classe = Classe::factory()->forChurch($church)->state(['stage_id' => $stage->id])->create();
        $admin = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $church->id,
        ]);

        $invite = QRInvite::create([
            'type' => QRInviteType::AdminToServantInvite,
            'token' => str_repeat('c', 64),
            'created_by' => $admin->id,
            'church_id' => $church->id,
            'stage_id' => $stage->id,
            'class_id' => $classe->id,
            'expires_at' => now()->addHours(4),
            'is_single_use' => true,
            'max_uses' => 1,
            'use_count' => 0,
        ]);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Servant User',
            'email' => 'servant@test.com',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
        ])->assertStatus(201);

        $user = User::where('email', 'servant@test.com')->first();
        $this->assertEquals(UserRole::Servant->value, $user->role->value);
        $this->assertNotNull($user->email_verified_at);
        // The class comes from the invite, and the servant is attached to it.
        $this->assertSame($classe->id, $user->class_id);
        $this->assertSame($stage->id, $user->stage_id);
        $this->assertDatabaseHas('class_servant', [
            'class_id' => $classe->id,
            'user_id' => $user->id,
        ]);

        // Login immediately — no manual verification step required.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'servant@test.com',
            'password' => 'Test@1234',
        ])->assertStatus(200)
            ->assertJsonPath('data.user.role', 'servant');
    }

    /**
     * Resend verification must stay idempotent for an account that is already
     * verified: it must not resurrect a token or silently "unverify" anyone.
     */
    public function test_resend_verification_is_a_noop_for_verified_invited_account(): void
    {
        $church = Church::factory()->create();
        $admin = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $church->id,
        ]);

        $invite = QRInvite::create([
            'type' => QRInviteType::ServantToMemberInvite,
            'token' => str_repeat('d', 64),
            'created_by' => $admin->id,
            'church_id' => $church->id,
            'expires_at' => now()->addHours(4),
            'is_single_use' => true,
            'max_uses' => 1,
            'use_count' => 0,
        ]);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Resend User',
            'email' => 'resend@test.com',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
        ])->assertStatus(201);

        $user = User::where('email', 'resend@test.com')->first();
        $verifiedAt = $user->email_verified_at;

        $response = $this->postJson('/api/v1/auth/resend-verification', [
            'email' => 'resend@test.com',
        ]);

        // The response is intentionally identical for known and unknown
        // addresses so the endpoint cannot be used to enumerate accounts.
        $response->assertStatus(200)
            ->assertJsonPath('message', 'If that email exists in our system, a verification email has been sent.');

        $user->refresh();
        $this->assertNull($user->email_verification_token);
        $this->assertNull($user->email_verification_token_expires_at);
        $this->assertTrue($verifiedAt->equalTo($user->email_verified_at));
    }

    /**
     * Contract guard for the invite registration payload.
     *
     * `RegisterRequest` requires birthday, phone and address. Both frontend
     * entry points (`/invite/:token` and `/register?token=...`) must collect
     * them. This test pins the server side so a future relaxation of the
     * request rules is a deliberate decision rather than an accidental one,
     * and so the UI cannot silently submit an incomplete payload again.
     */
    public function test_registration_requires_birthday_phone_and_address(): void
    {
        $church = Church::factory()->create();
        $admin = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $church->id,
        ]);

        $invite = QRInvite::create([
            'type' => QRInviteType::ServantToMemberInvite,
            'token' => str_repeat('e', 64),
            'created_by' => $admin->id,
            'church_id' => $church->id,
            'expires_at' => now()->addHours(4),
            'is_single_use' => true,
            'max_uses' => 1,
            'use_count' => 0,
        ]);

        $base = [
            'name' => 'Profile Required',
            'email' => 'profile.required@login.test',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
        ];

        foreach (['birthday', 'phone', 'address'] as $field) {
            $payload = $base;
            unset($payload[$field]);

            $this->postJson('/api/v1/auth/register', $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $this->assertDatabaseMissing('users', ['email' => $base['email']]);

        // The invite is still usable: a failed validation must not consume it.
        $this->postJson('/api/v1/auth/register', $base)->assertStatus(201);

        $user = User::where('email', $base['email'])->firstOrFail();
        $this->assertSame($church->id, $user->church_id);
        $this->assertSame('01012345678', $user->phone);
        $this->assertSame('12 Nile Street, Cairo', $user->address);
    }

    /**
     * A member registering through a QR invitation can upload a profile photo.
     * The file must be stored against the created account (never against a
     * client-supplied id) and stay reachable after login.
     */
    public function test_invite_registration_persists_uploaded_avatar(): void
    {
        config(['filesystems.default' => 'local']);
        Storage::fake('public');

        $church = Church::factory()->create();
        $admin = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $church->id,
        ]);

        $invite = $this->createMemberInvite($church, $admin, str_repeat('f', 64));

        $avatar = $this->pngUpload();

        $this->post('/api/v1/auth/register', [
            'name' => 'Photo Member',
            'email' => 'photo.member@login.test',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
            'avatar' => $avatar,
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $user = User::where('email', 'photo.member@login.test')->firstOrFail();

        $this->assertNotNull($user->avatar);
        $this->assertSame($church->id, $user->church_id);
        Storage::disk('public')->assertExists($user->avatar);

        // Persisted for later sessions: the login response resolves the stored
        // key to a browsable URL.
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'photo.member@login.test',
            'password' => 'Test@1234',
        ])->assertStatus(200);

        $avatarUrl = $login->json('data.user.avatar');
        $this->assertIsString($avatarUrl);
        $this->assertStringContainsString($user->avatar, $avatarUrl);
    }

    /**
     * A storage failure must surface as a field-level validation error the
     * client can display, not as an unhandled 500.
     */
    public function test_avatar_upload_failure_returns_a_localized_validation_error(): void
    {
        $church = Church::factory()->create();
        $admin = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $church->id,
        ]);
        $invite = $this->createMemberInvite($church, $admin, str_repeat('g', 64));

        $this->mock(FileUploadServiceInterface::class, function (MockInterface $mock): void {
            $mock->shouldReceive('uploadProfileImage')
                ->once()
                ->andThrow(new RuntimeException('storage unavailable'));
        });

        $response = $this->post('/api/v1/auth/register', [
            'name' => 'Broken Upload',
            'email' => 'broken.upload@login.test',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
            'avatar' => $this->pngUpload(),
        ], ['Accept' => 'application/json']);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['avatar']);

        $this->assertSame(__('auth.avatar_upload_failed'), $response->json('errors.avatar.0'));
        $this->assertDatabaseMissing('users', ['email' => 'broken.upload@login.test']);
    }

    /**
     * The photo is stored before the account is created, so a rejected
     * registration (duplicate email, expired invite, …) must not leave the
     * file orphaned in the profiles bucket.
     */
    public function test_failed_registration_removes_the_uploaded_avatar(): void
    {
        config(['filesystems.default' => 'local']);
        Storage::fake('public');

        $church = Church::factory()->create();
        $admin = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $church->id,
        ]);
        $invite = $this->createMemberInvite($church, $admin, str_repeat('h', 64));

        User::factory()->create([
            'email' => 'taken.member@login.test',
            'church_id' => $church->id,
            'role' => UserRole::Member,
        ]);

        $this->post('/api/v1/auth/register', [
            'name' => 'Duplicate Member',
            'email' => 'taken.member@login.test',
            'password' => 'Test@1234',
            'password_confirmation' => 'Test@1234',
            'birthday' => '1995-05-15',
            'phone' => '01012345678',
            'address' => '12 Nile Street, Cairo',
            'invite_token' => $invite->token,
            'avatar' => $this->pngUpload(),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->assertSame([], Storage::disk('public')->allFiles('profiles'));
        // The registration was rejected: only the pre-existing account remains.
        $this->assertSame(1, User::where('email', 'taken.member@login.test')->count());
    }

    private function createMemberInvite(Church $church, User $admin, string $token): QRInvite
    {
        return QRInvite::create([
            'type' => QRInviteType::ServantToMemberInvite,
            'token' => $token,
            'created_by' => $admin->id,
            'church_id' => $church->id,
            'expires_at' => now()->addHours(4),
            'is_single_use' => true,
            'max_uses' => 1,
            'use_count' => 0,
        ]);
    }

    /**
     * A real 1x1 PNG: the `image` rule needs valid image bytes and the test
     * environment does not enable GD.
     */
    private function pngUpload(string $name = 'avatar.png'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'avatar').'.png';
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=',
            true,
        );
        $this->assertIsString($png);
        file_put_contents($path, $png);

        return new UploadedFile($path, $name, 'image/png', null, true);
    }
}
