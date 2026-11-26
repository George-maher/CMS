<?php

namespace App\Contracts;

use App\Enums\UserRole;
use App\Models\Classe;
use App\Models\QRInvite;
use Illuminate\Validation\ValidationException;

interface QRInviteServiceInterface
{
    /** @param array<string, mixed> $data */
    /** @return array<string, mixed> */
    public function createInvite(array $data, int $creatorId): array;

    /** @return array<string, mixed> */
    public function validateToken(string $token): array;

    /** @return array<string, mixed> */
    public function validateTokenForRegistration(string $token): array;

    /** @return array<string, mixed> */
    public function getInviteDetails(string $token): array;

    /** @return array<string, mixed> */
    public function acceptInvite(string $token, int $userId): array;

    /**
     * Resolve the role an invitation grants from its persisted purpose.
     *
     * @throws ValidationException when the invite cannot grant a role or a
     *                             Stage Admin invitation fails its integrity
     *                             checks (stage, single-use, live creator).
     */
    public function resolveInviteRole(QRInvite $invite, string $field = 'invite_token'): UserRole;

    /**
     * Resolve and validate the class an invitation is bound to.
     *
     * Class-assigned servant invitations must have a class that belongs to the
     * invitation's church and stage. Stage Admin invitations and explicit
     * stage-less servant invitations return null and must never carry a class.
     * Member invitations may legitimately have no class.
     *
     * @throws ValidationException
     */
    public function resolveInviteClass(QRInvite $invite, string $field = 'invite_token'): ?Classe;

    public function findById(int $id): ?QRInvite;

    public function revokeInvite(int $id): bool;

    public function rotateInvite(int $id): QRInvite;

    public function getInviteUrl(string $token): string;

    /** @param array<string, mixed> $filters */
    /** @return array<string, mixed> */
    public function listInvites(int $perPage = 15, array $filters = []): array;
}
