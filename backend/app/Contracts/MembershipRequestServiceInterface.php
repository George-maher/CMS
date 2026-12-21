<?php

namespace App\Contracts;

use App\Models\MembershipRequest;

interface MembershipRequestServiceInterface
{
    /**
     * @param  array<string, mixed>  $data
     * @return array{request: mixed, message: string}
     */
    public function submit(array $data, int $churchId): array;

    /** @return array{user: mixed, message: string} */
    public function approve(int $id, int $adminId): array;

    /** @return array{message: string} */
    public function reject(int $id, int $adminId, string $reason): array;

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: mixed, meta: array<string, mixed>}
     */
    public function listRequests(int $churchId, int $perPage = 15, array $filters = []): array;

    public function findById(int $id, int $churchId): ?MembershipRequest;
}
