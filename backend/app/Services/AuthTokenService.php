<?php

namespace App\Services;

use App\Exceptions\InvalidRefreshTokenException;
use App\Models\AuthRefreshToken;
use App\Models\AuthSession;
use App\Models\Church;
use App\Models\Scopes\UserTenantScope;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Owns the short-lived access token / rotating refresh token lifecycle.
 *
 * Access credentials remain Sanctum personal access tokens (so every existing
 * authorization middleware, guard and tenant scope keeps working unchanged),
 * but they are now issued with an explicit short expires_at and linked to an
 * auth_sessions row. Refresh credentials are opaque random values; only their
 * SHA-256 hash is stored.
 */
class AuthTokenService
{
    public const ACCESS_TOKEN_NAME = 'auth-token';

    /**
     * Issue a fresh session, access token and refresh token (login path).
     *
     * @param  array{device_name?: string|null, ip_address?: string|null, user_agent?: string|null}  $metadata
     * @return array{
     *     token: string,
     *     token_type: string,
     *     expires_in: int,
     *     expires_at: string,
     *     refresh_token: string,
     *     refresh_expires_at: string,
     *     session_id: int
     * }
     */
    public function createSession(User $user, array $metadata = []): array
    {
        return DB::transaction(function () use ($user, $metadata): array {
            $now = now();
            $accessTtl = $this->accessTtlMinutes();
            $refreshIdle = $this->refreshIdleMinutes();
            $sessionAbsolute = $this->sessionAbsoluteMinutes();

            $absoluteExpiresAt = $now->copy()->addMinutes($sessionAbsolute);
            $idleExpiresAt = $this->minDate($now->copy()->addMinutes($refreshIdle), $absoluteExpiresAt);

            $session = AuthSession::create([
                'user_id' => $user->id,
                'family_id' => $this->uuidV4(),
                'device_name' => $metadata['device_name'] ?? null,
                'ip_address' => $metadata['ip_address'] ?? null,
                'user_agent' => $metadata['user_agent'] ?? null,
                'last_used_at' => $now,
                'idle_expires_at' => $idleExpiresAt,
                'absolute_expires_at' => $absoluteExpiresAt,
            ]);

            $accessExpiresAt = $this->minDate($now->copy()->addMinutes($accessTtl), $absoluteExpiresAt);
            $plainAccessToken = $this->issueAccessToken($user, $session, $accessExpiresAt);

            $refreshRaw = $this->generateRefreshToken();
            $refreshExpiresAt = $this->minDate($now->copy()->addMinutes($refreshIdle), $absoluteExpiresAt);

            AuthRefreshToken::create([
                'auth_session_id' => $session->id,
                'token_hash' => $this->hashToken($refreshRaw),
                'issued_at' => $now,
                'expires_at' => $refreshExpiresAt,
            ]);

            return [
                'token' => $plainAccessToken,
                'token_type' => 'Bearer',
                'expires_in' => (int) $now->diffInSeconds($accessExpiresAt, true),
                'expires_at' => $accessExpiresAt->toIso8601String(),
                'refresh_token' => $refreshRaw,
                'refresh_expires_at' => $refreshExpiresAt->toIso8601String(),
                'session_id' => $session->id,
            ];
        });
    }

    /**
     * Atomically rotate a refresh token.
     *
     * Lock order is always auth_sessions -> auth_refresh_tokens so two
     * concurrent rotations cannot deadlock. A token that was already used or
     * revoked is treated as reuse: the entire session family is revoked before
     * the generic failure is returned.
     *
     * @param  array{ip_address?: string|null, user_agent?: string|null}  $metadata
     * @return array{
     *     user: User,
     *     token: string,
     *     token_type: string,
     *     expires_in: int,
     *     expires_at: string,
     *     refresh_token: string,
     *     refresh_expires_at: string,
     *     session_id: int
     * }
     */
    public function refresh(string $rawRefreshToken, array $metadata = []): array
    {
        if ($rawRefreshToken === '') {
            throw new InvalidRefreshTokenException;
        }

        $tokenHash = $this->hashToken($rawRefreshToken);

        // Return null for every rejection instead of throwing inside the
        // transaction: an exception would roll back the session/family
        // revocation we just wrote (reuse detection, expiry, disabled user).
        // The single generic exception is thrown only after the transaction
        // has committed.
        $result = DB::transaction(function () use ($tokenHash, $metadata): ?array {
            /** @var AuthRefreshToken|null $probe */
            $probe = AuthRefreshToken::query()->where('token_hash', $tokenHash)->first();
            if ($probe === null) {
                return null;
            }

            /** @var AuthSession|null $session */
            $session = AuthSession::query()
                ->whereKey($probe->auth_session_id)
                ->lockForUpdate()
                ->first();

            /** @var AuthRefreshToken|null $token */
            $token = AuthRefreshToken::query()
                ->where('token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if ($session === null || $token === null) {
                return null;
            }

            $now = now();

            // Re-presentation of a rotated/revoked token is a reuse signal.
            if (
                $token->used_at !== null
                || $token->revoked_at !== null
                || $token->revoked_reason !== null
                || $session->revoked_at !== null
            ) {
                if ($session->revoked_at === null) {
                    $this->revokeSessionRow($session, 'refresh_token_reuse');
                } else {
                    $this->revokeRefreshTokenFamily($session, $session->revoked_reason ?? 'session_revoked');
                    $this->deleteAccessTokensForSession((int) $session->id);
                }

                return null;
            }

            if ($session->absolute_expires_at->lessThanOrEqualTo($now) || $session->idle_expires_at->lessThanOrEqualTo($now)) {
                $this->revokeSessionRow($session, 'session_expired');

                return null;
            }

            if ($token->expires_at->lessThanOrEqualTo($now)) {
                $this->revokeSessionRow($session, 'refresh_token_expired');

                return null;
            }

            /** @var User|null $user */
            $user = User::withoutGlobalScope(UserTenantScope::class)
                ->withTrashed()
                ->find($session->user_id);

            if ($user === null || ! $this->userCanRefresh($user)) {
                $this->revokeSessionRow($session, 'session_revoked');

                return null;
            }

            $accessTtl = $this->accessTtlMinutes();
            $refreshIdle = $this->refreshIdleMinutes();
            $absoluteExpiresAt = $session->absolute_expires_at;

            $accessExpiresAt = $this->minDate($now->copy()->addMinutes($accessTtl), $absoluteExpiresAt);
            $plainAccessToken = $this->issueAccessToken($user, $session, $accessExpiresAt);

            $newRefreshRaw = $this->generateRefreshToken();
            $newRefreshExpiresAt = $this->minDate($now->copy()->addMinutes($refreshIdle), $absoluteExpiresAt);

            $newRefresh = AuthRefreshToken::create([
                'auth_session_id' => $session->id,
                'token_hash' => $this->hashToken($newRefreshRaw),
                'issued_at' => $now,
                'expires_at' => $newRefreshExpiresAt,
            ]);

            $token->forceFill([
                'used_at' => $now,
                'revoked_at' => $now,
                'revoked_reason' => 'rotated',
                'replaced_by_id' => $newRefresh->id,
            ])->save();

            $session->forceFill([
                'last_used_at' => $now,
                'idle_expires_at' => $this->minDate($now->copy()->addMinutes($refreshIdle), $absoluteExpiresAt),
                'ip_address' => $metadata['ip_address'] ?? $session->ip_address,
                'user_agent' => $metadata['user_agent'] ?? $session->user_agent,
            ])->save();

            return [
                'user' => $user,
                'token' => $plainAccessToken,
                'token_type' => 'Bearer',
                'expires_in' => (int) $now->diffInSeconds($accessExpiresAt, true),
                'expires_at' => $accessExpiresAt->toIso8601String(),
                'refresh_token' => $newRefreshRaw,
                'refresh_expires_at' => $newRefreshExpiresAt->toIso8601String(),
                'session_id' => $session->id,
            ];
        });

        if ($result === null) {
            throw new InvalidRefreshTokenException;
        }

        return $result;
    }

    /**
     * Revoke the session or token backing the current request.
     */
    public function revokeCurrentAccessToken(?object $currentToken, string $reason = 'logout'): void
    {
        if (! $currentToken instanceof PersonalAccessToken) {
            return;
        }

        $sessionId = $currentToken->getAttribute('auth_session_id');

        if (is_numeric($sessionId)) {
            $this->revokeSessionById((int) $sessionId, $reason);

            return;
        }

        // Legacy token issued before auth sessions existed: delete it exactly
        // as the previous implementation did.
        $currentToken->delete();
    }

    public function revokeSessionById(int $sessionId, string $reason = 'revoked'): void
    {
        DB::transaction(function () use ($sessionId, $reason): void {
            /** @var AuthSession|null $session */
            $session = AuthSession::query()->whereKey($sessionId)->lockForUpdate()->first();
            if ($session === null) {
                return;
            }

            if ($session->revoked_at === null) {
                $this->revokeSessionRow($session, $reason);
            } else {
                $this->revokeRefreshTokenFamily($session, $session->revoked_reason ?? $reason);
                $this->deleteAccessTokensForSession((int) $session->id);
            }
        });
    }

    /**
     * Revoke one session belonging to the given user. Returns false when the
     * session does not exist or belongs to someone else (never reveals which).
     */
    public function revokeSessionForUser(int $sessionId, User $user, string $reason = 'user_revoked'): bool
    {
        $owned = AuthSession::query()
            ->whereKey($sessionId)
            ->where('user_id', $user->id)
            ->exists();

        if (! $owned) {
            return false;
        }

        $this->revokeSessionById($sessionId, $reason);

        return true;
    }

    /**
     * Revoke every active session and access token for a user.
     */
    public function revokeAllForUser(int $userId, string $reason = 'revoked'): int
    {
        return DB::transaction(function () use ($userId, $reason): int {
            /** @var Collection<int, AuthSession> $sessions */
            $sessions = AuthSession::query()
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->get();

            $revoked = 0;
            foreach ($sessions as $session) {
                if ($session->revoked_at === null) {
                    $this->revokeSessionRow($session, $reason);
                    $revoked++;
                } else {
                    $this->revokeRefreshTokenFamily($session, $session->revoked_reason ?? $reason);
                }
            }

            // Legacy personal access tokens (no auth_session_id) are still
            // credentials and must die with the rest.
            DB::table('personal_access_tokens')
                ->where('tokenable_type', (new User)->getMorphClass())
                ->where('tokenable_id', $userId)
                ->delete();

            return $revoked;
        });
    }

    /**
     * @return Collection<int, AuthSession>
     */
    public function listActiveSessionsForUser(User $user): Collection
    {
        $now = now();

        return AuthSession::query()
            ->where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->where('idle_expires_at', '>', $now)
            ->where('absolute_expires_at', '>', $now)
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get();
    }

    public function currentSessionId(User $user): ?int
    {
        $currentToken = $user->currentAccessToken();
        if (! $currentToken instanceof PersonalAccessToken) {
            return null;
        }

        $sessionId = $currentToken->getAttribute('auth_session_id');

        return is_numeric($sessionId) ? (int) $sessionId : null;
    }

    public function accessTtlMinutes(): int
    {
        return max(1, $this->configInt('access_ttl_minutes', 10));
    }

    public function refreshIdleMinutes(): int
    {
        return max(1, $this->configInt('refresh_idle_minutes', 10080));
    }

    public function sessionAbsoluteMinutes(): int
    {
        return max(1, $this->configInt('session_absolute_minutes', 43200));
    }

    private function configInt(string $key, int $default): int
    {
        $value = config('auth_tokens.'.$key, $default);

        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return $default;
    }

    private function userCanRefresh(User $user): bool
    {
        if ($user->trashed() || $user->is_active === false) {
            return false;
        }

        if ($user->church_id) {
            $church = Church::withTrashed()->whereKey($user->church_id)->first();
            if ($church !== null && ($church->is_suspended || $church->trashed())) {
                return false;
            }
        }

        return true;
    }

    private function issueAccessToken(User $user, AuthSession $session, DateTimeInterface $expiresAt): string
    {
        $newToken = $user->createToken(
            self::ACCESS_TOKEN_NAME,
            [$user->role->value],
            $expiresAt,
        );

        $newToken->accessToken->setAttribute('auth_session_id', $session->id);
        $newToken->accessToken->save();

        return $newToken->plainTextToken;
    }

    private function revokeSessionRow(AuthSession $session, string $reason): void
    {
        $now = now();

        $session->forceFill([
            'revoked_at' => $session->revoked_at ?? $now,
            'revoked_reason' => $session->revoked_reason ?? $reason,
        ])->save();

        $this->revokeRefreshTokenFamily($session, $reason);
        $this->deleteAccessTokensForSession((int) $session->id);
    }

    private function revokeRefreshTokenFamily(AuthSession $session, string $reason): void
    {
        $now = now();

        AuthRefreshToken::query()
            ->where('auth_session_id', $session->id)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => $now,
                'revoked_reason' => $reason,
                'updated_at' => $now,
            ]);
    }

    private function deleteAccessTokensForSession(int $sessionId): void
    {
        DB::table('personal_access_tokens')
            ->where('auth_session_id', $sessionId)
            ->delete();
    }

    private function generateRefreshToken(): string
    {
        $bytes = max(32, $this->configInt('refresh_token_bytes', 32));

        return bin2hex(random_bytes($bytes));
    }

    private function hashToken(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    private function minDate(Carbon $a, Carbon $b): Carbon
    {
        return $a->lessThanOrEqualTo($b) ? $a : $b->copy();
    }

    private function uuidV4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0F) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
