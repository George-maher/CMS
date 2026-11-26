<?php

namespace App\Http\Controllers\Api;

use App\Contracts\EventRepositoryInterface;
use App\Contracts\EventServiceInterface;
use App\Contracts\ScopeResolverInterface;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventReaction;
use App\Models\User;
use App\Services\EventAuthorizationService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class EventAnalyticsController extends Controller
{
    public function __construct(
        private readonly EventServiceInterface $eventService,
        private readonly EventRepositoryInterface $eventRepository,
        private readonly ScopeResolverInterface $scopeResolver,
        private readonly EventAuthorizationService $eventAuthorization,
    ) {}

    /**
     * Class scope for the caller: null = church-wide (admin tier), otherwise
     * the ids the caller is authorized for (servant classes / stage classes).
     *
     * @return array<int, int>|null
     */
    private function classScope(User $user): ?array
    {
        if ($user->isAdmin()) {
            return null;
        }

        if ($user->isServant() || $user->isStageAdmin()) {
            return $this->scopeResolver->allowedClassIds($user) ?? [];
        }

        return null;
    }

    public function summary(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        /** @var Event|null $event */
        $event = $this->eventRepository->findById($id);
        if (! $event) {
            throw ValidationException::withMessages(['event' => ['Event not found.']]);
        }
        $this->eventAuthorization->assertCanAccess($user, $event);

        $classScope = $this->classScope($user);
        $summary = $this->eventService->viewSummary($id, $classScope);

        return response()->json(['data' => $summary]);
    }

    public function viewed(Request $request, int $id): JsonResponse
    {
        /** @var array<string, mixed> $filters */
        $filters = $request->only(['class_id', 'search']);
        /** @var User $user */
        $user = $request->user();

        /** @var Event|null $event */
        $event = $this->eventRepository->findById($id);
        if (! $event) {
            throw ValidationException::withMessages(['event' => ['Event not found.']]);
        }
        $this->eventAuthorization->assertCanAccess($user, $event);

        $classScope = $this->classScope($user);
        if ($classScope !== null) {
            // A client-supplied class filter can only narrow within the scope,
            // never widen beyond it.
            if (isset($filters['class_id']) && ! in_array($request->integer('class_id'), $classScope, true)) {
                unset($filters['class_id']);
            }
            if ($classScope === []) {
                return response()->json(['data' => []]);
            }
        }
        /** @var Collection<int, User> $users */
        $users = $this->eventService->viewedUsers($id, $filters, $classScope);

        return response()->json([
            'data' => $users->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'member_id' => $u->member_id,
                'classe' => $u->classe ? [
                    'id' => $u->classe->id,
                    'name' => $u->classe->name,
                ] : null,
                'viewed_at' => $u->viewed_at ?? null,
                'has_viewed' => ($u->viewed_at ?? null) !== null,
            ]),
        ]);
    }

    public function notViewed(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var array<string, mixed> $filters */
        $filters = $request->only(['class_id', 'search']);

        /** @var Event|null $event */
        $event = $this->eventRepository->findById($id);
        if (! $event) {
            throw ValidationException::withMessages(['event' => ['Event not found.']]);
        }
        $this->eventAuthorization->assertCanAccess($user, $event);

        $classScope = $this->classScope($user);
        if ($classScope !== null) {
            if (isset($filters['class_id']) && ! in_array($request->integer('class_id'), $classScope, true)) {
                unset($filters['class_id']);
            }
            if ($classScope === []) {
                return response()->json(['data' => []]);
            }
        }

        /** @var Collection<int, User> $users */
        $users = $this->eventService->notViewedUsers($id, $filters, $classScope);

        return response()->json([
            'data' => $users->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'member_id' => $u->member_id,
                'classe' => $u->classe ? [
                    'id' => $u->classe->id,
                    'name' => $u->classe->name,
                ] : null,
                'viewed_at' => null,
                'has_viewed' => false,
            ]),
        ]);
    }

    public function recipients(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        /** @var Event|null $event */
        $event = $this->eventRepository->findById($id);
        if (! $event) {
            throw ValidationException::withMessages(['event' => ['Event not found.']]);
        }
        $this->eventAuthorization->assertCanAccess($user, $event);

        $classScope = $this->classScope($user);
        /** @var array<string, mixed> $filters */
        $filters = $request->only(['class_id', 'search', 'status']);
        if (isset($filters['class_id']) && $classScope !== null) {
            if (! in_array($request->integer('class_id'), $classScope, true)) {
                unset($filters['class_id']);
            }
        }
        if ($classScope === []) {
            return response()->json(['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 0], 'summary' => $this->eventService->viewSummary($id, $classScope)]);
        }

        $page = max(1, $request->integer('page', 1));
        $perPage = max(1, min($request->integer('per_page', 15), 100));
        $filters['page'] = $page;
        $filters['per_page'] = $perPage;

        $result = $this->eventService->recipients($id, $filters, $classScope, $perPage);

        return response()->json($result);
    }

    public function reactions(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        /** @var Event|null $event */
        $event = $this->eventRepository->findById($id);
        if (! $event) {
            throw ValidationException::withMessages(['event' => ['Event not found.']]);
        }
        $this->eventAuthorization->assertCanAccess($user, $event);

        $allowedClassIds = $this->classScope($user);

        $query = EventReaction::query()->where('event_id', $id)->with('user.classe');

        $reactions = $query->get();

        if ($allowedClassIds !== null) {
            $reactions = $reactions->filter(function (EventReaction $reaction) use ($allowedClassIds) {
                $target = $reaction->user;
                if (! $target) {
                    return false;
                }
                if ($target->class_id === null) {
                    return false;
                }

                return in_array((int) $target->class_id, $allowedClassIds, true);
            })->values();
        }

        $byType = [];
        foreach ($reactions as $reaction) {
            if (! $reaction instanceof EventReaction) {
                continue;
            }
            $type = $reaction->reaction_type;
            $byType[$type] = ($byType[$type] ?? 0) + 1;
        }

        return response()->json([
            'data' => [
                'total' => $reactions->count(),
                'by_type' => $byType,
                'items' => $reactions->map(fn (EventReaction $r) => [
                    'id' => $r->id,
                    'user' => $r->user ? [
                        'id' => $r->user->id,
                        'name' => $r->user->name,
                        'member_id' => $r->user->member_id,
                        'class_year' => $r->user->classe ? [
                            'id' => $r->user->classe->id,
                            'name' => $r->user->classe->name,
                        ] : null,
                    ] : null,
                    'reaction_type' => $r->reaction_type,
                    'reacted_at' => $r->reacted_at,
                ]),
            ],
        ]);
    }

    public function react(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->role !== UserRole::Member) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        /** @var Event|null $event */
        $event = $this->eventRepository->findById($id);
        if (! $event) {
            throw ValidationException::withMessages(['event' => ['Event not found.']]);
        }
        $this->eventAuthorization->assertCanAccess($user, $event);

        $validated = $request->validate([
            'reaction_type' => ['required', 'string', 'max:32'],
        ]);
        $reactionType = '';
        if (is_array($validated) && isset($validated['reaction_type']) && is_string($validated['reaction_type'])) {
            $reactionType = $validated['reaction_type'];
        }

        // The event's tenant is authoritative; the caller's church is only a
        // fallback for legacy rows. `assertCanAccess()` above already proved
        // the two match whenever the event carries a church id.
        EventReaction::updateOrCreate(
            ['event_id' => $id, 'user_id' => $user->id],
            [
                'church_id' => $event->church_id ?? $user->church_id,
                'reaction_type' => $reactionType,
                'reacted_at' => now(),
            ]
        );

        return response()->json(['message' => 'Reaction recorded.']);
    }

    public function unreact(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        EventReaction::query()
            ->where('event_id', $id)
            ->where('user_id', $user->id)
            ->delete();

        return response()->json(['message' => 'Reaction removed.']);
    }

    public function track(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->role !== UserRole::Member) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $event = $this->eventRepository->findById($id);
        if (! $event) {
            throw ValidationException::withMessages(['event' => ['Event not found.']]);
        }

        /** @var int $userId */
        $userId = $user->id;
        $this->eventService->trackView($event->id, $userId, $request->ip(), $request->userAgent());

        return response()->json(['message' => 'View tracked successfully.']);
    }
}
