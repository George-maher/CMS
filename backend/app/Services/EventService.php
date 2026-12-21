<?php

namespace App\Services;

use App\Contracts\EventRepositoryInterface;
use App\Contracts\EventServiceInterface;
use App\Contracts\NotificationServiceInterface;
use App\Contracts\ScopeResolverInterface;
use App\Enums\EventStatus;
use App\Enums\UserRole;
use App\Http\Resources\EventResource;
use App\Models\Event;
use App\Models\EventBus;
use App\Models\EventRoom;
use App\Models\EventRoomCell;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EventService implements EventServiceInterface
{
    public function __construct(
        private readonly EventRepositoryInterface $eventRepository,
        private readonly NotificationServiceInterface $notificationService,
        private readonly CacheService $cacheService,
        private readonly EventAuthorizationService $eventAuthorization,
        private readonly ScopeResolverInterface $scopeResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: mixed, meta: array<string, mixed>}
     */
    public function list(int $perPage = 15, array $filters = [], ?User $actor = null): array
    {
        $queryFilters = $filters;

        if ($actor !== null) {
            if ($this->eventAuthorization->isReadStageScoped($actor)) {
                // Stage-bound actors see exactly their authorized stage.
                // Legacy rows with a NULL stage are excluded by this filter;
                // they are never guessed into a stage.
                $queryFilters['stage_id'] = $this->eventAuthorization->authorizedStageId($actor) ?? 0;
            } elseif ($actor->isMember()) {
                $queryFilters['active_only'] = true;
                if ($actor->class_id) {
                    $queryFilters['member_class_id'] = $actor->class_id;
                }
            }
        }

        /** @var User|null $authUser */
        $authUser = auth()->user();
        $churchId = $authUser?->church_id;

        return $this->cacheService->rememberEventList(
            $churchId,
            md5(serialize([$perPage, $queryFilters, $actor?->role->value])),
            function () use ($perPage, $queryFilters) {
                $paginator = $this->eventRepository->paginate($perPage, $queryFilters);

                $data = EventResource::collection($paginator->items());

                return [
                    'data' => $data,
                    'meta' => [
                        'current_page' => $paginator->currentPage(),
                        'last_page' => $paginator->lastPage(),
                        'per_page' => $paginator->perPage(),
                        'total' => $paginator->total(),
                    ],
                ];
            }
        );
    }

    /** @return ?array<string, mixed> */
    public function findById(int $id, ?User $actor = null): ?array
    {
        $event = $this->eventRepository->findById($id);

        if (! $event) {
            return null;
        }

        $staffRoles = [UserRole::Admin->value, UserRole::AssistantAdmin->value, UserRole::StageAdmin->value, UserRole::Servant->value];

        if ($actor !== null && in_array($actor->role->value, $staffRoles, true)) {
            $relations = ['targets.classe', 'responsibleServant', 'rooms.cells.accommodation.registration.user'];

            if ($this->eventAuthorization->isStageScoped($actor)) {
                $classIds = $this->scopeResolver->allowedClassIds($actor) ?? [];
                $viewUserIds = $this->audienceQuery($event, $classIds)->pluck('users.id')->all();
                $event->load($relations);
                $views = $event->views()->whereIn('user_id', $viewUserIds)->with('user.classe')->get();
                $event->setRelation('views', $views);
            } else {
                $event->load(['views.user.classe', ...$relations]);
            }
        }

        $resource = new EventResource($event);
        $resource->isDetailView = true;

        return [
            'data' => $resource,
        ];
    }

    /** @param array<string, mixed> $data */
    /** @return array<string, mixed> */
    public function create(array $data, int $creatorId, ?string $creatorRole = null, ?int $creatorClassYearId = null): array
    {
        /** @var array<string, mixed> $data */
        if (! isset($data['type'])) {
            $data['type'] = 'service';
        }

        if ($creatorRole === UserRole::Servant->value && $creatorClassYearId) {
            if (! isset($data['class_year_id']) && ! isset($data['target_class_ids']) && empty($data['is_all_classes'])) {
                $data['class_year_id'] = $creatorClassYearId;
            }
        }

        // Extract bulk configuration before creating event
        /** @var array<int, array{count: int, capacity: int}>|null $roomGroups */
        $roomGroups = $data['room_groups'] ?? null;
        /** @var array<int, array{capacity: int}>|null $busConfig */
        $busConfig = $data['bus_config'] ?? null;
        unset($data['room_groups'], $data['bus_config']);

        /** @var array<string, mixed> $createData */
        $createData = [
            ...$data,
            'created_by' => $creatorId,
        ];

        $createData = $this->normalizeActiveStatus($createData, null);

        $event = DB::transaction(function () use ($createData, $roomGroups, $busConfig) {
            /** @var Event $event */
            $event = $this->eventRepository->create($createData);

            if (! empty($roomGroups)) {
                $this->bulkCreateRooms($event, $roomGroups);
            }

            if (! empty($busConfig)) {
                $this->bulkCreateBuses($event, $busConfig);
            }

            return $event;
        });

        $this->sendEventNotifications($event);

        $this->cacheService->invalidateEvents($event->church_id);

        return [
            'data' => new EventResource($event->load(['creator', 'classe', 'targets.classe', 'responsibleServant'])),
        ];
    }

    /**
     * Bulk-create rooms and cells from room group definitions.
     *
     * @param  array<int, array{count: int, capacity: int}>  $roomGroups
     */
    private function bulkCreateRooms(Event $event, array $roomGroups): void
    {
        $roomNumber = 1;

        foreach ($roomGroups as $group) {
            $count = (int) $group['count'];
            $capacity = (int) $group['capacity'];
            $memberCapacity = $capacity - 1; // 1 cell reserved for servant

            for ($i = 0; $i < $count; $i++) {
                /** @var EventRoom $room */
                $room = EventRoom::create([
                    'event_id' => $event->id,
                    'room_number' => $roomNumber,
                    'capacity' => $capacity,
                    'member_capacity' => max(0, $memberCapacity),
                ]);

                // Create servant-reserved cell (cell_number 1)
                EventRoomCell::create([
                    'room_id' => $room->id,
                    'cell_number' => 1,
                    'type' => 'servant_reserved',
                    'is_available' => false,
                ]);

                // Create member cells
                for ($c = 2; $c <= $capacity; $c++) {
                    EventRoomCell::create([
                        'room_id' => $room->id,
                        'cell_number' => $c,
                        'type' => 'member',
                        'is_available' => true,
                    ]);
                }

                $roomNumber++;
            }
        }
    }

    /**
     * Bulk-create buses from per-bus config.
     *
     * @param  array<int, array{capacity: int}>  $busConfig
     */
    private function bulkCreateBuses(Event $event, array $busConfig): void
    {
        $busNumber = 1;

        foreach ($busConfig as $bus) {
            $capacity = (int) $bus['capacity'];

            if ($capacity > 0) {
                EventBus::create([
                    'event_id' => $event->id,
                    'bus_number' => (string) $busNumber,
                    'capacity' => $capacity,
                ]);

                $busNumber++;
            }
        }
    }

    private function sendEventNotifications(Event $event): void
    {
        $query = User::query()->byChurch()->active()->byRole(UserRole::Member);

        $targetClassIds = $event->targets()->where('is_all_classes', false)->pluck('class_id')->filter()->toArray();
        $hasAllClasses = $event->targets()->where('is_all_classes', true)->exists();

        if ($hasAllClasses) {
            // Send to all active members — no additional class filter needed
        } elseif (! empty($targetClassIds)) {
            $query->whereIn('class_id', $targetClassIds);
        } elseif ($event->class_year_id) {
            $query->where('class_year_id', $event->class_year_id);
        }

        /** @var array<int, int> $targetUserIds */
        $targetUserIds = $query->pluck('id')->values()->toArray();

        if (empty($targetUserIds)) {
            return;
        }

        $churchId = $event->church_id ?? 0;
        $title = 'New Event Available';
        $body = strval($event->name).' — '.($event->event_date ? $event->event_date->format('M j, Y g:i A') : 'Check it out!');

        $this->notificationService->createForEvent(
            targetUserIds: $targetUserIds,
            eventId: $event->id,
            churchId: $churchId,
            title: $title,
            body: $body,
        );
    }

    /** @param array<string, mixed> $data */
    /** @return array<string, mixed> */
    public function update(int $id, array $data): array
    {
        /** @var array<string, mixed> $data */
        /** @var Event|null $current */
        $current = $this->eventRepository->findById($id);

        if (! $current) {
            throw ValidationException::withMessages([
                'event' => ['Event not found.'],
            ]);
        }

        $data = $this->normalizeActiveStatus($data, $current);
        $updated = $this->eventRepository->update($id, $data);

        if (! $updated) {
            throw ValidationException::withMessages([
                'event' => ['Event not found.'],
            ]);
        }

        $event = $this->eventRepository->findById($id);

        if (! $event) {
            throw ValidationException::withMessages([
                'event' => ['Event not found after update.'],
            ]);
        }

        $this->cacheService->invalidateEvents($event->church_id);

        return [
            'data' => new EventResource($event),
        ];
    }

    /**
     * Keep the single user-facing Active state coherent with the internal
     * lifecycle status.
     *
     * Canonical model:
     * - is_active (Active/Inactive) is what the UI shows and controls.
     * - status (draft/open/closed/completed/cancelled) drives registration
     *   gating and stays internal.
     *
     * Rules applied here:
     * - Activating a draft/closed event opens it (publish-on-activate).
     * - Deactivating an open event closes it.
     * - An explicit status in the payload always wins; derived flags are then
     *   recomputed so the two fields can never visibly contradict each other.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeActiveStatus(array $data, ?Event $current): array
    {
        $hasActive = array_key_exists('is_active', $data);
        $hasStatus = array_key_exists('status', $data) && $data['status'] !== null;

        if (! $hasActive && ! $hasStatus) {
            return $data;
        }

        $isActive = $hasActive
            ? in_array($data['is_active'], [true, 1, '1', 'true'], true)
            : ($current->is_active ?? false);

        $status = null;
        if ($hasStatus && is_string($data['status'])) {
            $status = $data['status'];
        }
        if ($status === null) {
            $status = $current->status->value ?? null;
        }

        if ($hasActive && ! $hasStatus && $current !== null) {
            if ($isActive && in_array($status, [EventStatus::Draft->value, EventStatus::Closed->value], true)) {
                $status = EventStatus::Open->value;
            } elseif (! $isActive && $status === EventStatus::Open->value) {
                $status = EventStatus::Closed->value;
            }
        }

        // On creation with no explicit lifecycle, Active means open, Inactive means closed.
        if ($current === null && ! $hasStatus) {
            $status = $isActive ? EventStatus::Open->value : EventStatus::Closed->value;
        }

        if ($status === EventStatus::Open->value) {
            $isActive = true;
        } elseif (in_array($status, [EventStatus::Cancelled->value, EventStatus::Completed->value], true)) {
            $isActive = false;
        }

        if ($hasStatus || $status !== null) {
            $data['status'] = $status;
        }
        $data['is_active'] = $isActive;

        return $data;
    }

    public function delete(int $id): void
    {
        $event = $this->eventRepository->findById($id);
        if (! $event) {
            throw ValidationException::withMessages([
                'event' => ['Event not found.'],
            ]);
        }

        $this->eventRepository->delete($id);

        $this->cacheService->invalidateEvents($event->church_id);
    }

    /** @param array<int>|int|null $servantClassIds */
    /** @return array<string, mixed> */
    public function viewSummary(int $eventId, array|int|null $servantClassIds = null): array
    {
        $event = $this->eventRepository->findById($eventId);

        if (! $event) {
            throw ValidationException::withMessages([
                'event' => ['Event not found.'],
            ]);
        }

        $audience = $this->audienceQuery($event, $servantClassIds);
        $totalTarget = (clone $audience)->count();

        $viewedCount = 0;
        if ($totalTarget > 0) {
            $viewedCount = (clone $audience)
                ->whereIn('users.id', $event->views()->select('user_id'))
                ->count();
        }

        return [
            'event_id' => $eventId,
            'total_views' => $viewedCount,
            'total_target_members' => $totalTarget,
            'view_percentage' => $totalTarget > 0 ? round(($viewedCount / $totalTarget) * 100, 2) : 0,
            'not_viewed_count' => max(0, $totalTarget - $viewedCount),
        ];
    }

    /** @param array<string, mixed> $filters */
    /** @param array<int>|int|null $servantClassIds */
    /** @return Collection<int, User> */
    public function viewedUsers(int $eventId, array $filters = [], array|int|null $servantClassIds = null): Collection
    {
        $event = $this->eventRepository->findById($eventId);

        if (! $event) {
            throw ValidationException::withMessages([
                'event' => ['Event not found.'],
            ]);
        }

        /** @var array<string, mixed> $filters */
        $query = $this->withViewState($this->audienceQuery($event, $servantClassIds, $filters), $eventId)
            ->whereNotNull('event_views.id')
            ->with('classe');

        $users = $query->orderBy('users.name')->get();

        return $users;
    }

    /** @param array<string, mixed> $filters */
    /** @param array<int>|int|null $servantClassIds */
    /** @return Collection<int, User> */
    public function notViewedUsers(int $eventId, array $filters = [], array|int|null $servantClassIds = null): Collection
    {
        $event = $this->eventRepository->findById($eventId);

        if (! $event) {
            throw ValidationException::withMessages([
                'event' => ['Event not found.'],
            ]);
        }

        /** @var array<string, mixed> $filters */
        $query = $this->withViewState($this->audienceQuery($event, $servantClassIds, $filters), $eventId)
            ->whereNull('event_views.id')
            ->with('classe');

        $users = $query->orderBy('users.name')->get();

        return $users;
    }

    /** @param array<string, mixed> $filters */
    /** @param array<int>|int|null $classScope */
    /** @return array<string, mixed> */
    public function recipients(int $eventId, array $filters = [], array|int|null $classScope = null, int $perPage = 20): array
    {
        $event = $this->eventRepository->findById($eventId);

        if (! $event) {
            throw ValidationException::withMessages([
                'event' => ['Event not found.'],
            ]);
        }

        $perPage = max(1, min($perPage, 100));

        /** @var array<string, mixed> $filters */
        $status = is_string($filters['status'] ?? null) ? $filters['status'] : 'all';

        $query = $this->withViewState($this->audienceQuery($event, $classScope, $filters), $eventId)
            ->with('classe');

        if ($status === 'viewed') {
            $query->whereNotNull('event_views.id');
        } elseif ($status === 'not_viewed') {
            $query->whereNull('event_views.id');
        }

        $paginator = $query->orderBy('users.name')->paginate($perPage);

        $items = $paginator->getCollection()->map(function (User $user) {
            $viewedAt = $user->getAttribute('viewed_at');

            return [
                'id' => $user->id,
                'name' => $user->name,
                'member_id' => $user->member_id,
                'classe' => $user->classe ? ['id' => $user->classe->id, 'name' => $user->classe->name] : null,
                'viewed_at' => $viewedAt,
                'has_viewed' => $viewedAt !== null,
            ];
        })->all();

        return [
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => $this->viewSummary($eventId, $classScope),
        ];
    }

    public function trackView(int $eventId, int $userId, ?string $ipAddress = null, ?string $userAgent = null): void
    {
        $event = $this->eventRepository->findById($eventId);

        if (! $event) {
            throw ValidationException::withMessages([
                'event' => ['Event not found.'],
            ]);
        }

        $event->trackView($userId, $ipAddress, $userAgent);
    }

    /**
     * @param  array<mixed>|int|null  $classScope
     */
    private function normalizeClassScope(array|int|null $classScope): ?array
    {
        if ($classScope === null) {
            return null;
        }

        return is_array($classScope) ? $classScope : [$classScope];
    }

    /**
     * @param  array<mixed>|int|null  $classScope
     * @param  array<string, mixed>  $filters
     * @return Builder<User>
     */
    private function audienceQuery(Event $event, array|int|null $classScope, array $filters = []): Builder
    {
        $query = User::query()
            ->byChurch($event->church_id)
            ->byRole(UserRole::Member)
            ->active();

        $targetClassIds = $event->targets()
            ->where('is_all_classes', false)
            ->pluck('class_id')
            ->filter()
            ->map(fn ($id): int => is_numeric($id) ? (int) $id : 0)
            ->values()
            ->all();
        $hasAllClasses = $event->targets()->where('is_all_classes', true)->exists();

        if (! $hasAllClasses) {
            if ($targetClassIds !== []) {
                $query->whereIn('users.class_id', $targetClassIds);
            } elseif ($event->class_year_id !== null) {
                $query->where('users.class_id', (int) $event->class_year_id);
            }
        }

        $classIds = $this->normalizeClassScope($classScope);
        if ($classIds !== null) {
            $query->whereIn('users.class_id', $classIds);
        }

        if (! empty($filters['class_id'])) {
            $query->where('users.class_id', is_numeric($filters['class_id']) ? (int) $filters['class_id'] : 0);
        }

        if (! empty($filters['search'])) {
            $rawSearch = $filters['search'];
            $search = is_string($rawSearch) ? $rawSearch : (is_scalar($rawSearch) ? strval($rawSearch) : '');
            $query->where('users.name', 'like', '%'.$search.'%');
        }

        return $query;
    }

    /**
     * @return Builder<User>
     */
    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    private function withViewState(Builder $query, int $eventId): Builder
    {
        /** @var Builder<User> $result */
        $result = $query
            ->leftJoin('event_views', function (JoinClause $join) use ($eventId): void {
                $join->on('event_views.user_id', '=', 'users.id')
                    ->where('event_views.event_id', '=', $eventId);
            })
            ->select('users.*', 'event_views.viewed_at as viewed_at', 'event_views.id as view_id');

        return $result;
    }

    /**
     * Events where the user is the responsible servant.
     *
     * @return array<string, mixed>
     */
    public function myAssignedEvents(int $userId, int $perPage = 15, ?int $stageId = null): array
    {
        $query = Event::query()
            ->where('responsible_servant_id', $userId)
            ->withCount([
                'registrations as pending_count' => function (Builder $q) {
                    $q->where('status', 'pending');
                },
                'registrations as confirmed_count' => function (Builder $q) {
                    $q->where('status', 'confirmed');
                },
                'registrations as approved_count' => function (Builder $q) {
                    $q->where('status', 'approved');
                },
            ])
            ->with(['rooms.cells' => function (Relation $q) {
                $q->where('type', 'member');
            }])
            ->orderByDesc('event_date');

        if ($stageId !== null) {
            // A servant's assigned events are still bounded by their
            // authorized stage; an event outside it is not theirs to see.
            $query->where('stage_id', $stageId);
        }

        $paginator = $query->paginate($perPage);

        $data = collect($paginator->items())->map(function (Event $event) {
            /** @var array<string, mixed> $resourceData */
            $resourceData = (new EventResource($event))->resolve();

            return array_merge($resourceData, [
                'rooms_count' => $event->totalRooms(),
                'total_capacity' => $event->totalCapacity(),
                'total_member_capacity' => $event->totalMemberCapacity(),
                'pending_count' => $event->pending_count ?? 0,
                'confirmed_count' => $event->confirmed_count ?? 0,
                'approved_count' => $event->approved_count ?? 0,
            ]);
        })->values();

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }
}
