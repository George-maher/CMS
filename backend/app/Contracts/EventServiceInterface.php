<?php

namespace App\Contracts;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

interface EventServiceInterface
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: mixed, meta: array<string, mixed>}
     */
    public function list(int $perPage, array $filters = [], ?User $actor = null): array;

    /** @return array<string, mixed>|null */
    public function findById(int $id, ?User $actor = null): ?array;

    /** @param array<string, mixed> $data */
    /** @return array<string, mixed> */
    public function create(array $data, int $creatorId, ?string $creatorRole = null, ?int $creatorClassYearId = null): array;

    /** @param array<string, mixed> $data */
    /** @return array<string, mixed> */
    public function update(int $id, array $data): array;

    public function delete(int $id): void;

    /** @param array<int, int>|int|null $servantClassIds */
    /** @return array<string, mixed> */
    public function viewSummary(int $eventId, array|int|null $servantClassIds = null): array;

    /** @param array<string, mixed> $filters */
    /** @param array<int, int>|int|null $servantClassIds */
    public function viewedUsers(int $eventId, array $filters = [], array|int|null $servantClassIds = null): Collection;

    /** @param array<string, mixed> $filters */
    /** @param array<int, int>|int|null $servantClassIds */
    public function notViewedUsers(int $eventId, array $filters = [], array|int|null $servantClassIds = null): Collection;

    /** @param array<string, mixed> $filters */
    /** @param array<int, int>|int|null $classScope */
    /** @return array<string, mixed> */
    public function recipients(int $eventId, array $filters = [], array|int|null $classScope = null, int $perPage = 20): array;

    public function trackView(int $eventId, int $userId, ?string $ipAddress = null, ?string $userAgent = null): void;

    /**
     * Events where the user is the responsible servant.
     *
     * @return array<string, mixed>
     */
    public function myAssignedEvents(int $userId, int $perPage = 15, ?int $stageId = null): array;
}
