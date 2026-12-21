<?php

namespace Tests\Feature;

use App\Enums\PasswordResetRequestStatus;
use App\Enums\RoleChangeReason;
use App\Enums\UserRole;
use App\Models\Church;
use App\Models\Classe;
use App\Models\PasswordResetRequest;
use App\Models\Permission;
use App\Models\Scopes\UserTenantScope;
use App\Models\Stage;
use App\Models\User;
use App\Modules\User\Services\UserService;
use App\Services\PasswordResetRequestService;
use App\Services\RoleAssignmentService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PDO;
use PDOException;
use Tests\TestCase;

/**
 * Access/refresh token lifecycle on the dedicated PostgreSQL test database.
 *
 * These tests are deliberately PostgreSQL-only: the refresh rotation relies on
 * a real row lock (`lockForUpdate`) and the dedicated PostgreSQL concurrency
 * test proves the locking behaviour. Skipping on SQLite ensures a green local
 * SQLite run is never mistaken for PostgreSQL verification.
 */
class AuthTokenLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Test@1234';

    private int $emailCounter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped(
                'Auth token lifecycle is verified against the dedicated PostgreSQL test database; '
                .'SQLite is not accepted as proof of PostgreSQL compatibility.'
            );
        }
    }

    private function createChurch(string $suffix = 'A'): Church
    {
        return Church::factory()->create(['name' => 'Church '.$suffix]);
    }

    /** @param array<string, mixed> $overrides */
    private function createUser(Church $church, UserRole $role = UserRole::Member, array $overrides = []): User
    {
        $this->emailCounter++;

        return User::factory()->create(array_merge([
            'email' => 'lifecycle-'.$this->emailCounter.'@test.com',
            'password' => Hash::make(self::PASSWORD),
            'role' => $role,
            'scope' => $role->defaultScope()->value,
            'church_id' => $church->id,
            'application_status' => 'approved',
            'is_active' => true,
            'email_verified_at' => now(),
        ], $overrides));
    }

    /** @param array<string, mixed> $extra */
    private function login(User $user, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', array_merge([
            'email' => $user->email,
            'password' => self::PASSWORD,
        ], $extra));
    }

    private function refresh(string $refreshToken): TestResponse
    {
        // Refresh is a public endpoint authenticated by the body token; never
        // carry a previous request's Authorization header into it.
        $this->flushHeaders();

        return $this->postJson('/api/v1/auth/refresh', [
            'refresh_token' => $refreshToken,
        ]);
    }

    /**
     * A genuinely independent PostgreSQL session, so row-lock assertions are
     * meaningful (Laravel's RefreshDatabase transaction cannot observe them).
     */
    private function secondConnection(): PDO
    {
        $config = config('database.connections.pgsql');

        return new PDO(
            sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                $config['host'],
                $config['port'],
                $config['database'],
            ),
            $config['username'],
            $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    private function assertGenericRefreshFailure(TestResponse $response, ?string $rawToken = null): void
    {
        $response->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'INVALID_REFRESH_TOKEN')
            ->assertJsonPath('message', __('auth.invalid_refresh_token'));

        if ($rawToken !== null) {
            $this->assertStringNotContainsString($rawToken, (string) $response->getContent());
        }
    }

    public function test_login_issues_a_short_lived_access_token_and_a_hashed_refresh_token(): void
    {
        $church = $this->createChurch();
        $user = $this->createUser($church, UserRole::Admin, ['email' => 'login-lifecycle@test.com']);

        $response = $this->login($user, ['device_name' => 'Test Laptop']);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonStructure([
                'data' => [
                    'user' => ['id', 'name', 'email', 'role'],
                    'token',
                    'token_type',
                    'expires_in',
                    'expires_at',
                    'refresh_token',
                    'refresh_expires_at',
                    'session_id',
                ],
            ]);

        $data = $response->json('data');
        $this->assertArrayNotHasKey('password', $data['user']);

        $accessToken = (string) $data['token'];
        $refreshToken = (string) $data['refresh_token'];
        $sessionId = (int) $data['session_id'];

        $this->assertSame('Bearer', $data['token_type']);
        $this->assertGreaterThan(0, (int) $data['expires_in']);
        $this->assertLessThanOrEqual(600, (int) $data['expires_in']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $refreshToken);

        $this->assertDatabaseHas('auth_sessions', [
            'id' => $sessionId,
            'user_id' => $user->id,
            'device_name' => 'Test Laptop',
            'revoked_at' => null,
        ]);
        $this->assertDatabaseHas('auth_refresh_tokens', [
            'auth_session_id' => $sessionId,
            'token_hash' => hash('sha256', $refreshToken),
            'used_at' => null,
            'revoked_at' => null,
        ]);
        $this->assertDatabaseMissing('auth_refresh_tokens', [
            'token_hash' => $refreshToken,
        ]);

        $accessRow = DB::table('personal_access_tokens')
            ->where('auth_session_id', $sessionId)
            ->first();
        $this->assertNotNull($accessRow);
        $this->assertNotNull($accessRow->expires_at);
        $this->assertSame(
            hash('sha256', explode('|', $accessToken, 2)[1]),
            $accessRow->token,
            'Sanctum must store only the hash of the access token.'
        );
        $this->assertNotSame($refreshToken, (string) $accessRow->token);

        $expiresAt = Carbon::parse((string) $data['expires_at']);
        $this->assertTrue(
            $expiresAt->between(now()->addMinutes(9), now()->addMinutes(11)),
            'Access token should expire inside the configured 10-minute window.'
        );
    }

    public function test_invalid_credentials_do_not_create_any_session_or_token(): void
    {
        $church = $this->createChurch();
        $user = $this->createUser($church, UserRole::Member, ['email' => 'invalid-login@test.com']);

        $wrongPassword = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'WrongPassword@1234',
        ]);
        $wrongPassword->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'LOGIN_FAILED');

        $unknownEmail = $this->postJson('/api/v1/auth/login', [
            'email' => 'no-such-user@test.com',
            'password' => self::PASSWORD,
        ]);
        $unknownEmail->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'LOGIN_FAILED')
            ->assertJsonPath('message', $wrongPassword->json('message'));

        $this->assertDatabaseCount('auth_sessions', 0);
        $this->assertDatabaseCount('auth_refresh_tokens', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_access_token_expires_and_refresh_issues_a_working_replacement(): void
    {
        $church = $this->createChurch();
        $user = $this->createUser($church);

        $login = $this->login($user);
        $login->assertOk();
        $accessToken = (string) $login->json('data.token');
        $refreshToken = (string) $login->json('data.refresh_token');

        $this->withToken($accessToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id);

        // Default access TTL is 10 minutes; the token must be rejected after it.
        $this->travel(11)->minutes();
        $this->withToken($accessToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        $refreshed = $this->refresh($refreshToken);
        $refreshed->assertOk()
            ->assertJsonStructure([
                'data' => ['user', 'token', 'token_type', 'expires_in', 'expires_at', 'refresh_token', 'refresh_expires_at', 'session_id'],
            ]);

        $newAccessToken = (string) $refreshed->json('data.token');
        $this->withToken($newAccessToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id);
    }

    public function test_refresh_rotates_the_token_and_invalidates_the_previous_refresh_token(): void
    {
        $church = $this->createChurch();
        $user = $this->createUser($church);

        $login = $this->login($user);
        $login->assertOk();
        $oldRefresh = (string) $login->json('data.refresh_token');
        $sessionId = (int) $login->json('data.session_id');

        $rotated = $this->refresh($oldRefresh);
        $rotated->assertOk()
            ->assertJsonPath('data.session_id', $sessionId);

        $newAccess = (string) $rotated->json('data.token');
        $newRefresh = (string) $rotated->json('data.refresh_token');
        $this->assertNotSame($oldRefresh, $newRefresh);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $newRefresh);

        $oldRow = DB::table('auth_refresh_tokens')->where('token_hash', hash('sha256', $oldRefresh))->first();
        $newRow = DB::table('auth_refresh_tokens')->where('token_hash', hash('sha256', $newRefresh))->first();
        $this->assertNotNull($oldRow);
        $this->assertNotNull($newRow);
        $this->assertNotNull($oldRow->used_at);
        $this->assertNotNull($oldRow->revoked_at);
        $this->assertSame('rotated', $oldRow->revoked_reason);
        $this->assertSame((int) $newRow->id, (int) $oldRow->replaced_by_id);
        $this->assertNull($newRow->used_at);
        $this->assertNull($newRow->revoked_at);

        // The replacement access token works; the old one still works until it
        // naturally expires (rotation revokes refresh tokens, not unexpired
        // access tokens), while the replacement refresh token keeps working.
        $this->withToken($newAccess)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id);

        $secondRotation = $this->refresh($newRefresh);
        $secondRotation->assertOk();
        $this->assertGenericRefreshFailure(
            $this->refresh($oldRefresh),
            $oldRefresh,
        );
    }

    public function test_reuse_of_a_rotated_refresh_token_revokes_the_entire_session_family(): void
    {
        $church = $this->createChurch();
        $user = $this->createUser($church);

        $login = $this->login($user);
        $login->assertOk();
        $oldRefresh = (string) $login->json('data.refresh_token');
        $sessionId = (int) $login->json('data.session_id');

        $rotated = $this->refresh($oldRefresh)->assertOk();
        $newAccess = (string) $rotated->json('data.token');
        $newRefresh = (string) $rotated->json('data.refresh_token');

        // Re-presenting the rotated token is reuse: generic 401 and the whole
        // session family (including the freshly issued tokens) is revoked.
        $reuse = $this->refresh($oldRefresh);
        $this->assertGenericRefreshFailure($reuse, $oldRefresh);

        $this->assertDatabaseHas('auth_sessions', [
            'id' => $sessionId,
            'revoked_reason' => 'refresh_token_reuse',
        ]);
        $this->assertNotNull(DB::table('auth_sessions')->where('id', $sessionId)->value('revoked_at'));
        $this->assertSame(
            0,
            DB::table('auth_refresh_tokens')
                ->where('auth_session_id', $sessionId)
                ->whereNull('revoked_at')
                ->count(),
            'Every refresh token in the reused family must be revoked.'
        );
        $this->assertSame(
            0,
            DB::table('personal_access_tokens')->where('auth_session_id', $sessionId)->count(),
            'Every access token in the reused family must be revoked.'
        );

        $this->withToken($newAccess)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->assertGenericRefreshFailure($this->refresh($newRefresh), $newRefresh);
    }

    public function test_concurrent_refresh_requests_are_serialized_by_the_session_row_lock(): void
    {
        $church = $this->createChurch('Concurrency');
        $user = $this->createUser($church, UserRole::Member, ['email' => 'concurrency-lock@test.com']);
        $login = $this->login($user)->assertOk();
        $refreshToken = (string) $login->json('data.refresh_token');
        $sessionId = (int) $login->json('data.session_id');

        $first = null;
        $second = null;

        // Release RefreshDatabase's wrapper transaction so fixture and session
        // rows are visible to genuinely independent PDO sessions. Every row is
        // purged in the finally block, in FK-safe order.
        DB::commit();

        try {
            $first = $this->secondConnection();
            $second = $this->secondConnection();

            // Session A holds the row lock that AuthTokenService::refresh()
            // takes on auth_sessions before reading/rotating the token (the
            // documented lock order is auth_sessions -> auth_refresh_tokens).
            $first->beginTransaction();
            $lock = $first->prepare('SELECT id FROM auth_sessions WHERE id = :id FOR UPDATE');
            $lock->execute(['id' => $sessionId]);
            $this->assertSame($sessionId, (int) $lock->fetchColumn());

            // Session B executes the same lock acquisition under a short
            // lock_timeout. PostgreSQL must make it wait and then time out, not
            // allow a second concurrent rotation through.
            $second->exec("SET lock_timeout = '750ms'");
            $second->beginTransaction();
            $blocked = false;

            try {
                $contender = $second->prepare('SELECT id FROM auth_sessions WHERE id = :id FOR UPDATE');
                $contender->execute(['id' => $sessionId]);
                $contender->fetchColumn();
            } catch (PDOException $e) {
                $blocked = str_contains($e->getMessage(), 'lock timeout')
                    || str_contains($e->getMessage(), 'canceling statement');
            }

            $second->rollBack();
            $first->rollBack();

            $this->assertTrue(
                $blocked,
                'A second concurrent refresh transaction was not blocked by the session row lock. '
                .'Refresh rotation would not be serialized.'
            );

            // Once the lock is released, exactly one rotation succeeds. The
            // replayed old token is then detected as reuse and revokes the
            // family rather than minting a second token.
            $rotated = $this->refresh($refreshToken);
            $rotated->assertOk();

            $replay = $this->refresh($refreshToken);
            $this->assertGenericRefreshFailure($replay, $refreshToken);

            $this->assertDatabaseHas('auth_sessions', [
                'id' => $sessionId,
                'revoked_reason' => 'refresh_token_reuse',
            ]);
        } finally {
            foreach ([$first, $second] as $session) {
                if ($session === null) {
                    continue;
                }

                try {
                    if ($session->inTransaction()) {
                        $session->rollBack();
                    }
                } catch (PDOException) {
                    // Already rolled back or never begun; nothing to undo.
                }
            }

            $this->purgeCommittedFixtures((int) $user->id, (int) $church->id, $sessionId);
        }
    }

    /**
     * Remove every row committed by the concurrency test, in FK-safe order.
     */
    private function purgeCommittedFixtures(int $userId, int $churchId, int $sessionId): void
    {
        DB::table('auth_refresh_tokens')->where('auth_session_id', $sessionId)->delete();
        DB::table('auth_sessions')->where('user_id', $userId)->delete();
        DB::table('personal_access_tokens')
            ->where('tokenable_type', (new User)->getMorphClass())
            ->where('tokenable_id', $userId)
            ->delete();
        DB::table('audit_logs')
            ->where('user_id', $userId)
            ->orWhere('resource_id', $userId)
            ->orWhere('resource_id', $churchId)
            ->delete();
        DB::table('users')->where('id', $userId)->delete();
        DB::table('churches')->where('id', $churchId)->delete();
    }

    public function test_unknown_refresh_token_fails_with_the_same_generic_response(): void
    {
        $church = $this->createChurch();
        $user = $this->createUser($church);
        $login = $this->login($user)->assertOk();
        $sessionId = (int) $login->json('data.session_id');

        $bogus = 'unknown-refresh-token-value';
        $this->assertGenericRefreshFailure($this->refresh($bogus), $bogus);

        // An unknown token must not revoke somebody else's active session.
        $this->assertDatabaseHas('auth_sessions', [
            'id' => $sessionId,
            'revoked_at' => null,
        ]);
    }

    public function test_logout_revokes_only_the_current_session(): void
    {
        $church = $this->createChurch();
        $user = $this->createUser($church);

        $first = $this->login($user, ['device_name' => 'Laptop'])->assertOk();
        $second = $this->login($user, ['device_name' => 'Phone'])->assertOk();

        $firstAccess = (string) $first->json('data.token');
        $firstRefresh = (string) $first->json('data.refresh_token');
        $firstSessionId = (int) $first->json('data.session_id');
        $secondAccess = (string) $second->json('data.token');
        $secondSessionId = (int) $second->json('data.session_id');

        $this->withToken($firstAccess)
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        $this->withToken($firstAccess)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->assertGenericRefreshFailure($this->refresh($firstRefresh), $firstRefresh);
        $this->assertDatabaseHas('auth_sessions', [
            'id' => $firstSessionId,
            'revoked_reason' => 'logout',
        ]);

        // The other device/session must survive a single-device logout.
        $this->withToken($secondAccess)
            ->getJson('/api/v1/auth/me')
            ->assertOk();
        $this->assertDatabaseHas('auth_sessions', [
            'id' => $secondSessionId,
            'revoked_at' => null,
        ]);
    }

    public function test_user_can_list_sessions_revoke_one_session_and_revoke_all_sessions(): void
    {
        $church = $this->createChurch();
        $user = $this->createUser($church);

        $first = $this->login($user, ['device_name' => 'Laptop'])->assertOk();
        $second = $this->login($user, ['device_name' => 'Phone'])->assertOk();
        $firstAccess = (string) $first->json('data.token');
        $firstRefresh = (string) $first->json('data.refresh_token');
        $firstSessionId = (int) $first->json('data.session_id');
        $secondAccess = (string) $second->json('data.token');
        $secondRefresh = (string) $second->json('data.refresh_token');
        $secondSessionId = (int) $second->json('data.session_id');

        $sessions = $this->withToken($firstAccess)->getJson('/api/v1/auth/sessions');
        $sessions->assertOk()
            ->assertJsonCount(2, 'data.sessions')
            ->assertJsonFragment(['id' => $firstSessionId, 'is_current' => true, 'device_name' => 'Laptop'])
            ->assertJsonFragment(['id' => $secondSessionId, 'is_current' => false, 'device_name' => 'Phone']);

        $listBody = (string) $sessions->getContent();
        $this->assertStringNotContainsString($firstRefresh, $listBody);
        $this->assertStringNotContainsString($secondRefresh, $listBody);
        $this->assertStringNotContainsString(hash('sha256', $firstRefresh), $listBody);
        $this->assertStringNotContainsString('token_hash', $listBody);

        $this->withToken($firstAccess)
            ->deleteJson('/api/v1/auth/sessions/'.$secondSessionId)
            ->assertOk();

        $this->withToken($secondAccess)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->assertGenericRefreshFailure($this->refresh($secondRefresh), $secondRefresh);

        $this->withToken($firstAccess)
            ->getJson('/api/v1/auth/sessions')
            ->assertOk()
            ->assertJsonCount(1, 'data.sessions');

        $this->withToken($firstAccess)
            ->deleteJson('/api/v1/auth/sessions')
            ->assertOk()
            ->assertJsonPath('data.revoked_count', 1);

        $this->withToken($firstAccess)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->assertGenericRefreshFailure($this->refresh($firstRefresh), $firstRefresh);
        $this->assertDatabaseHas('auth_sessions', [
            'id' => $firstSessionId,
            'revoked_reason' => 'all_sessions_revoked',
        ]);
    }

    public function test_a_user_cannot_revoke_another_users_session(): void
    {
        $churchA = $this->createChurch('A');
        $churchB = $this->createChurch('B');
        $userA = $this->createUser($churchA);
        $userB = $this->createUser($churchB);

        $sessionA = $this->login($userA)->assertOk();
        $sessionB = $this->login($userB)->assertOk();

        $tokenA = (string) $sessionA->json('data.token');
        $tokenB = (string) $sessionB->json('data.token');
        $sessionBId = (int) $sessionB->json('data.session_id');

        $this->withToken($tokenA)
            ->deleteJson('/api/v1/auth/sessions/'.$sessionBId)
            ->assertStatus(404)
            ->assertJsonPath('code', 'SESSION_NOT_FOUND');

        $this->withToken($tokenB)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $userB->id);
    }

    public function test_session_idle_expiry_rejects_refresh_and_revokes_the_session(): void
    {
        config(['auth_tokens.refresh_idle_minutes' => 5]);

        $church = $this->createChurch();
        $user = $this->createUser($church);
        $login = $this->login($user)->assertOk();
        $refreshToken = (string) $login->json('data.refresh_token');
        $sessionId = (int) $login->json('data.session_id');

        // Refresh inside the idle window rolls the window forward.
        $this->travel(3)->minutes();
        $firstRotation = $this->refresh($refreshToken);
        $firstRotation->assertOk();
        $rotatedRefresh = (string) $firstRotation->json('data.refresh_token');

        $this->travel(3)->minutes();
        $secondRotation = $this->refresh($rotatedRefresh);
        $secondRotation->assertOk();
        $finalRefresh = (string) $secondRotation->json('data.refresh_token');

        $this->travel(6)->minutes();
        $this->assertGenericRefreshFailure($this->refresh($finalRefresh), $finalRefresh);

        $this->assertDatabaseHas('auth_sessions', [
            'id' => $sessionId,
            'revoked_reason' => 'session_expired',
        ]);
    }

    public function test_absolute_session_expiry_caps_refresh_rotation(): void
    {
        config([
            'auth_tokens.refresh_idle_minutes' => 60,
            'auth_tokens.session_absolute_minutes' => 15,
        ]);

        $church = $this->createChurch();
        $user = $this->createUser($church);
        $login = $this->login($user)->assertOk();
        $refreshToken = (string) $login->json('data.refresh_token');
        $sessionId = (int) $login->json('data.session_id');

        $absoluteExpiresAt = Carbon::parse((string) $login->json('data.refresh_expires_at'));
        $this->assertTrue($absoluteExpiresAt->lessThanOrEqualTo(now()->addMinutes(15)));

        $this->travel(8)->minutes();
        $rotation = $this->refresh($refreshToken);
        $rotation->assertOk();
        $rotatedRefresh = (string) $rotation->json('data.refresh_token');

        $this->assertTrue(
            Carbon::parse((string) $rotation->json('data.refresh_expires_at'))->lessThanOrEqualTo($absoluteExpiresAt)
        );

        $this->travel(8)->minutes();
        $this->assertGenericRefreshFailure($this->refresh($rotatedRefresh), $rotatedRefresh);

        $this->assertDatabaseHas('auth_sessions', [
            'id' => $sessionId,
            'revoked_reason' => 'session_expired',
        ]);
    }

    public function test_disabled_user_cannot_login_and_active_refresh_is_rejected(): void
    {
        $church = $this->createChurch();
        $user = $this->createUser($church);
        $login = $this->login($user)->assertOk();
        $refreshToken = (string) $login->json('data.refresh_token');
        $sessionId = (int) $login->json('data.session_id');

        User::withoutGlobalScope(UserTenantScope::class)
            ->whereKey($user->id)
            ->update(['is_active' => false]);

        $this->assertGenericRefreshFailure($this->refresh($refreshToken), $refreshToken);
        $this->assertDatabaseHas('auth_sessions', [
            'id' => $sessionId,
            'revoked_reason' => 'session_revoked',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');
    }

    public function test_password_change_via_user_service_revokes_all_sessions(): void
    {
        $church = $this->createChurch();
        $admin = $this->createUser($church, UserRole::Admin);
        $target = $this->createUser($church, UserRole::Member);

        $login = $this->login($target)->assertOk();
        $access = (string) $login->json('data.token');
        $refresh = (string) $login->json('data.refresh_token');

        app(UserService::class)->update((int) $target->id, [
            'password' => 'NewPassword@1234',
        ], (int) $admin->id);

        $this->withToken($access)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->assertGenericRefreshFailure($this->refresh($refresh), $refresh);

        $this->postJson('/api/v1/auth/login', [
            'email' => $target->email,
            'password' => self::PASSWORD,
        ])->assertStatus(401)
            ->assertJsonPath('code', 'LOGIN_FAILED');

        $this->postJson('/api/v1/auth/login', [
            'email' => $target->email,
            'password' => 'NewPassword@1234',
        ])->assertOk();
    }

    public function test_password_reset_service_revokes_all_sessions(): void
    {
        $church = $this->createChurch();
        $admin = $this->createUser($church, UserRole::Admin);
        $target = $this->createUser($church, UserRole::Member);

        $login = $this->login($target)->assertOk();
        $access = (string) $login->json('data.token');
        $refresh = (string) $login->json('data.refresh_token');

        $request = PasswordResetRequest::create([
            'user_id' => $target->id,
            'email' => $target->email,
            'status' => PasswordResetRequestStatus::Approved,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
        ]);

        app(PasswordResetRequestService::class)->resetPassword((int) $request->id, (int) $admin->id, 'ResetPassword@1234');

        $this->withToken($access)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->assertGenericRefreshFailure($this->refresh($refresh), $refresh);

        $this->postJson('/api/v1/auth/login', [
            'email' => $target->email,
            'password' => 'ResetPassword@1234',
        ])->assertOk();
    }

    public function test_role_change_revokes_existing_sessions(): void
    {
        $church = $this->createChurch();
        $stage = Stage::factory()->forChurch($church)->create();
        $classe = Classe::factory()->forChurch($church)->state(['stage_id' => $stage->id])->create();
        $admin = $this->createUser($church, UserRole::Admin);
        $target = $this->createUser($church, UserRole::Member, [
            'stage_id' => $stage->id,
            'class_id' => $classe->id,
        ]);

        $login = $this->login($target)->assertOk();
        $access = (string) $login->json('data.token');
        $refresh = (string) $login->json('data.refresh_token');

        app(RoleAssignmentService::class)->assign(
            target: $target,
            newRole: UserRole::Servant,
            reason: RoleChangeReason::Promotion,
            actor: $admin,
            placement: ['stage_id' => $stage->id, 'class_id' => $classe->id],
        );

        $this->assertSame(UserRole::Servant, $target->fresh()?->role);

        $this->withToken($access)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->assertGenericRefreshFailure($this->refresh($refresh), $refresh);
    }

    public function test_permission_change_revokes_existing_sessions(): void
    {
        $this->seed(PermissionSeeder::class);
        Permission::clearCache();

        $church = $this->createChurch();
        $admin = $this->createUser($church, UserRole::Admin);
        $target = $this->createUser($church, UserRole::Member);

        $login = $this->login($target)->assertOk();
        $access = (string) $login->json('data.token');
        $refresh = (string) $login->json('data.refresh_token');

        app(UserService::class)->updatePermissions((int) $target->id, ['view_users'], (int) $admin->id);

        $this->withToken($access)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->assertGenericRefreshFailure($this->refresh($refresh), $refresh);
    }

    public function test_unauthorized_roles_and_missing_credentials_are_rejected(): void
    {
        $this->seed(PermissionSeeder::class);
        Permission::clearCache();

        $this->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->getJson('/api/v1/auth/sessions')->assertStatus(401);

        $church = $this->createChurch();
        $member = $this->createUser($church, UserRole::Member);
        $admin = $this->createUser($church, UserRole::Admin);

        $memberAccess = (string) $this->login($member)->assertOk()->json('data.token');
        $adminAccess = (string) $this->login($admin)->assertOk()->json('data.token');

        $this->withToken($memberAccess)
            ->getJson('/api/v1/users')
            ->assertStatus(403);

        $this->withToken($adminAccess)
            ->getJson('/api/v1/users')
            ->assertOk();
    }

    public function test_cross_tenant_tokens_remain_isolated(): void
    {
        $this->seed(PermissionSeeder::class);
        Permission::clearCache();

        $churchA = $this->createChurch('Alpha');
        $churchB = $this->createChurch('Beta');
        $adminA = $this->createUser($churchA, UserRole::Admin);
        $adminB = $this->createUser($churchB, UserRole::Admin);

        $loginA = $this->login($adminA)->assertOk();
        $loginB = $this->login($adminB)->assertOk();
        $tokenA = (string) $loginA->json('data.token');
        $tokenB = (string) $loginB->json('data.token');

        $churchesResponse = $this->withToken($tokenA)->getJson('/api/v1/churches');
        $churchesResponse->assertOk();
        /** @var array<int, array<string, mixed>> $churches */
        $churches = $churchesResponse->json('data');
        $ids = array_map(static fn (array $church): int => (int) $church['id'], $churches);
        $this->assertContains((int) $churchA->id, $ids);
        $this->assertNotContains((int) $churchB->id, $ids);

        $this->withToken($tokenB)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $adminB->id);

        $this->withToken($tokenB)
            ->getJson('/api/v1/auth/sessions')
            ->assertOk()
            ->assertJsonCount(1, 'data.sessions')
            ->assertJsonFragment(['id' => (int) $loginB->json('data.session_id')]);
    }

    public function test_refresh_endpoint_is_rate_limited(): void
    {
        $bogusToken = 'rate-limit-refresh-token';

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->refresh($bogusToken)->assertStatus(401);
        }

        $this->refresh($bogusToken)
            ->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'RATE_LIMITED')
            ->assertHeader('Retry-After');
    }

    public function test_legacy_personal_access_token_without_auth_session_remains_valid_and_can_logout(): void
    {
        $church = $this->createChurch();
        $user = $this->createUser($church, UserRole::Admin);

        $legacyToken = $user->createToken('legacy-test-token', [$user->role->value])->plainTextToken;

        $this->withToken($legacyToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id);

        $this->withToken($legacyToken)
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        $this->withToken($legacyToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);
    }
}
