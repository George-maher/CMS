<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Church;
use App\Models\DailyVerse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Security regression tests for VULN-0001, VULN-0002, and VULN-0003.
 */
class SecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    // =========================================================================
    // VULN-0001 — Account enumeration via login timing side-channel
    // =========================================================================

    public function test_login_fails_with_generic_response_for_existing_user_wrong_password(): void
    {
        User::factory()->create([
            'email' => 'existing@test.com',
            'password' => bcrypt('CorrectPass1!'),
            'application_status' => 'approved',
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'existing@test.com',
            'password' => 'WrongPass1!',
        ]);

        $response->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'LOGIN_FAILED')
            ->assertJsonPath('message', __('auth.failed'));

        // No user data leaked
        $response->assertJsonMissingPath('data.user');
        $response->assertJsonMissingPath('data.token');
    }

    public function test_login_fails_with_generic_response_for_non_existing_user(): void
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'nonexistent@test.com',
            'password' => 'AnyPass1!',
        ]);

        $response->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'LOGIN_FAILED')
            ->assertJsonPath('message', __('auth.failed'));

        // No user data leaked
        $response->assertJsonMissingPath('data.user');
        $response->assertJsonMissingPath('data.token');
    }

    public function test_login_failure_responses_are_identical_for_existing_and_non_existing_users(): void
    {
        User::factory()->create([
            'email' => 'real@test.com',
            'password' => bcrypt('CorrectPass1!'),
            'application_status' => 'approved',
        ]);

        $responseExisting = $this->postJson('/api/v1/auth/login', [
            'email' => 'real@test.com',
            'password' => 'WrongPass1!',
        ]);

        $responseNonExisting = $this->postJson('/api/v1/auth/login', [
            'email' => 'fake@test.com',
            'password' => 'WrongPass1!',
        ]);

        // Both must have identical structure and status
        $this->assertEquals($responseExisting->getStatusCode(), $responseNonExisting->getStatusCode());
        $this->assertEquals($responseExisting->json('code'), $responseNonExisting->json('code'));
        $this->assertEquals($responseExisting->json('message'), $responseNonExisting->json('message'));
        $this->assertEquals($responseExisting->json('success'), $responseNonExisting->json('success'));
    }

    // These assertions pin comparable hasher call counts only; they do not
    // measure latency or prove constant-time behavior.
    public function test_login_failure_hash_operation_counts_match_for_nonexistent_account(): void
    {
        Hash::shouldReceive('make')->once()->andReturn('dummy-hash');
        Hash::shouldReceive('check')->twice()->andReturn(false);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'missing-account@test.com',
            'password' => 'WrongPass1!',
        ])->assertStatus(401);
    }

    public function test_login_failure_hash_operation_counts_match_for_existing_account(): void
    {
        User::factory()->create([
            'email' => 'known-account@test.com',
            'password' => bcrypt('CorrectPass1!'),
            'application_status' => 'approved',
        ]);

        Hash::shouldReceive('check')->twice()->andReturn(false);
        Hash::shouldReceive('make')->once()->andReturn('candidate-hash');

        $this->postJson('/api/v1/auth/login', [
            'email' => 'known-account@test.com',
            'password' => 'WrongPass1!',
        ])->assertStatus(401);
    }

    public function test_login_success_behavior_unchanged(): void
    {
        $user = User::factory()->create([
            'email' => 'success@test.com',
            'password' => bcrypt('Test@1234'),
            'application_status' => 'approved',
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'success@test.com',
            'password' => 'Test@1234',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => ['user', 'token', 'token_type'],
            ]);

        $this->assertEquals('success@test.com', $response->json('data.user.email'));
    }

    // =========================================================================
    // VULN-0002 — Missing authentication on GET /api/v1/verses/active
    // =========================================================================

    public function test_anonymous_cannot_access_active_verse(): void
    {
        $response = $this->getJson('/api/v1/verses/active');

        $response->assertStatus(401);
    }

    public function test_authenticated_user_can_access_active_verse(): void
    {
        $church = Church::factory()->create();
        $user = User::factory()->create([
            'role' => UserRole::Member,
            'church_id' => $church->id,
            'application_status' => 'approved',
        ]);

        $verse = DailyVerse::create([
            'verse_text' => 'For God so loved the world.',
            'reference' => 'John 3:16',
            'created_by' => $user->id,
            'is_active' => true,
            'church_id' => $church->id,
        ]);

        $token = $user->createToken('test', ['member'])->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer $token")
            ->getJson('/api/v1/verses/active');

        $response->assertStatus(200);

        $data = $response->json('data');
        $this->assertNotNull($data);
        $this->assertEquals('For God so loved the world.', $data['verse_text']);
        $this->assertEquals('John 3:16', $data['reference']);
    }

    public function test_active_verse_response_does_not_expose_administrative_fields(): void
    {
        $church = Church::factory()->create();
        $user = User::factory()->create([
            'role' => UserRole::Member,
            'church_id' => $church->id,
            'application_status' => 'approved',
        ]);

        DailyVerse::create([
            'verse_text' => 'The Lord is my shepherd.',
            'reference' => 'Psalm 23:1',
            'created_by' => $user->id,
            'is_active' => true,
            'church_id' => $church->id,
        ]);

        $token = $user->createToken('test', ['member'])->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer $token")
            ->getJson('/api/v1/verses/active');

        $response->assertStatus(200);

        $data = $response->json('data');

        // Must NOT contain administrative fields
        $this->assertArrayNotHasKey('created_by', $data);
        $this->assertArrayNotHasKey('creator_name', $data);
        $this->assertArrayNotHasKey('is_active', $data);
        $this->assertArrayNotHasKey('created_at', $data);
        $this->assertArrayNotHasKey('updated_at', $data);
        $this->assertArrayNotHasKey('id', $data);
    }

    public function test_verses_index_still_requires_authentication(): void
    {
        $response = $this->getJson('/api/v1/verses');

        $response->assertStatus(401);
    }

    public function test_verses_show_still_requires_authentication(): void
    {
        $response = $this->getJson('/api/v1/verses/1');

        $response->assertStatus(401);
    }

    // =========================================================================
    // VULN-0003 — cross-tenant exposure on GET /api/v1/churches/active
    //
    // The endpoint returned every active church on the platform (id, name,
    // slug) to ANY authenticated user, including members. It had no consumer:
    // the only frontend caller, `listActiveChurches`, was never imported, and
    // church discovery happens through the application flow instead.
    //
    // It has been removed rather than scoped, because no legitimate flow needs
    // a cross-tenant church directory. This test pins the removal so it
    // cannot be reintroduced as an unauthenticated "convenience" route.
    // =========================================================================

    public function test_active_churches_listing_endpoint_has_been_removed(): void
    {
        $church = Church::factory()->create([
            'is_active' => true,
            'is_suspended' => false,
        ]);

        $user = User::factory()->create([
            'role' => UserRole::Member,
            'church_id' => $church->id,
            'application_status' => 'approved',
        ]);

        $token = $user->createToken('test', ['member'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer $token")
            ->getJson('/api/v1/churches/active')
            ->assertNotFound();

        $this->getJson('/api/v1/churches/active')->assertNotFound();
    }

    public function test_churches_index_still_requires_authentication(): void
    {
        $response = $this->getJson('/api/v1/churches');

        $response->assertStatus(401);
    }

    // =========================================================================
    // Route audit — verify other routes are still protected
    // =========================================================================

    public function test_platform_churches_still_requires_authentication(): void
    {
        $response = $this->getJson('/api/v1/platform/churches');

        $response->assertStatus(401);
    }

    public function test_platform_churches_deleted_history_still_requires_authentication(): void
    {
        $response = $this->getJson('/api/v1/platform/churches/deleted-history');

        $response->assertStatus(401);
    }
}
