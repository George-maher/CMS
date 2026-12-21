<?php

namespace App\Contracts;

use App\Models\User;

interface AuthServiceInterface
{
    /** @param array<string, mixed> $credentials */
    /** @param array{device_name?: string|null, ip_address?: string|null, user_agent?: string|null} $metadata */
    /** @return array<string, mixed> */
    public function login(array $credentials, array $metadata = []): array;

    /** @param array<string, mixed> $credentials */
    /** @param array{device_name?: string|null, ip_address?: string|null, user_agent?: string|null} $metadata */
    /** @return array<string, mixed> */
    public function platformLogin(array $credentials, array $metadata = []): array;

    /** @param array{ip_address?: string|null, user_agent?: string|null} $metadata */
    /** @return array<string, mixed> */
    public function refresh(string $refreshToken, array $metadata = []): array;

    public function logout(User $user): void;

    /** @return array<int, array<string, mixed>> */
    public function listSessions(User $user): array;

    public function revokeSession(User $user, int $sessionId): bool;

    public function revokeAllSessions(User $user): int;

    /** @param array<string, mixed> $data */
    /** @return array{user: User, message: string} */
    public function register(array $data): array;

    /** @return array{user: User} */
    public function getAuthenticatedUser(User $user): array;

    /** @param array<string, mixed> $data */
    /** @return array{message: string} */
    public function forgotPassword(array $data): array;
}
