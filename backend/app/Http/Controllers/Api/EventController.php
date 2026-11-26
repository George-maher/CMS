<?php

namespace App\Http\Controllers\Api;

use App\Contracts\EventLifecycleServiceInterface;
use App\Contracts\EventServiceInterface;
use App\Contracts\FileUploadServiceInterface;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\EventRequest;
use App\Http\Resources\EventResource;
use App\Models\Classe;
use App\Models\Event;
use App\Models\Stage;
use App\Models\User;
use App\Services\EventAuthorizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class EventController extends Controller
{
    public function __construct(
        private readonly EventServiceInterface $eventService,
        private readonly EventLifecycleServiceInterface $lifecycleService,
        private readonly FileUploadServiceInterface $fileUploadService,
        private readonly EventAuthorizationService $eventAuthorization,
    ) {}

    /*
    | Lifecycle actions — publish / close / reopen / cancel / complete / duplicate
    */

    public function publish(Request $request, int $id): JsonResponse
    {
        return $this->lifecycleResponse($request, $id, fn ($event) => $this->lifecycleService->publish($event), 'Event published.');
    }

    public function closeRegistration(Request $request, int $id): JsonResponse
    {
        return $this->lifecycleResponse($request, $id, fn ($event) => $this->lifecycleService->closeRegistration($event), 'Registration closed.');
    }

    public function reopenRegistration(Request $request, int $id): JsonResponse
    {
        return $this->lifecycleResponse($request, $id, fn ($event) => $this->lifecycleService->reopenRegistration($event), 'Registration reopened.');
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        return $this->lifecycleResponse($request, $id, fn ($event) => $this->lifecycleService->cancel($event), 'Event cancelled.');
    }

    public function complete(Request $request, int $id): JsonResponse
    {
        return $this->lifecycleResponse($request, $id, fn ($event) => $this->lifecycleService->complete($event), 'Event completed.');
    }

    public function duplicate(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var array{data: EventResource}|null $existing */
        $existing = $this->eventService->findById($id);

        if (! $existing) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        /** @var Event $eventModel */
        $eventModel = $existing['data']->resource;

        $this->eventAuthorization->assertCanManageEvent($user, $eventModel);

        /** @var int $creatorId */
        $creatorId = $user->id;

        $result = $this->lifecycleService->duplicate($eventModel, $creatorId);

        return response()->json([
            'message' => 'Event duplicated as draft.',
            'data' => $result['data'],
        ], 201);
    }

    /**
     * @param  callable(Event): Event  $action
     */
    private function lifecycleResponse(Request $request, int $id, callable $action, string $message): JsonResponse
    {
        /** @var Event|null $event */
        $event = Event::query()->find($id);

        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        /** @var User $user */
        $user = $request->user();

        $this->eventAuthorization->assertCanManageEvent($user, $event);

        $updated = $action($event);

        return response()->json([
            'message' => $message,
            'data' => new EventResource($updated),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->eventAuthorization->assertRoleMayUseEvents($user);

        /** @var array<string, mixed> $filters */
        $filters = $request->only(['upcoming', 'active_only', 'class_year_id', 'search', 'class_id']);
        /** @var int $perPage */
        $perPage = $request->integer('per_page', 15);

        $result = $this->eventService->list(
            perPage: $perPage,
            filters: $filters,
            actor: $user,
        );

        return response()->json([
            'data' => $result['data'],
            'meta' => $result['meta'],
        ]);
    }

    public function store(EventRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $this->eventAuthorization->assertCanCreateEvents($user);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        // Ownership is derived from the actor, never from the payload. The
        // request also rejects both keys outright; this is defence in depth.
        unset($data['church_id'], $data['stage_id']);

        $stageId = $this->eventAuthorization->authorizedStageId($user);
        if ($stageId === null) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        /** @var Stage|null $stage */
        $stage = Stage::query()
            ->where('church_id', $user->church_id)
            ->find($stageId);

        if ($stage === null) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        $data['stage_id'] = (int) $stage->id;
        $data['church_id'] = (int) $stage->church_id;

        // A church-wide event is outside a stage actor's authority.
        if (! empty($data['is_all_classes'])) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        // Resolve the audience selector before class validation so `stage`
        // always becomes the authoritative list of classes of the actor's own
        // stage, regardless of any class ids in the payload.
        $data = $this->applyAudienceScope($user, $data, (int) $stage->id);

        if ($request->hasFile('image')) {
            /** @var UploadedFile $imageFile */
            $imageFile = $request->file('image');
            $data['image'] = $this->fileUploadService->uploadEventImage($imageFile);
        } else {
            unset($data['image']);
        }

        if (isset($data['class_id']) && ! isset($data['class_year_id'])) {
            $data['class_year_id'] = $data['class_id'];
        }
        unset($data['class_id']);

        // A class id is validated only for structural validity
        // (`exists:classes,id`), which is global. Ownership is therefore
        // resolved from the persisted Class row, exactly as on update().
        /** @var array<int, int> $requestedClassIds */
        $requestedClassIds = $this->requestedClassIds($data);
        $this->eventAuthorization->assertCanTargetClasses($user, $requestedClassIds);

        // Servants default to a class they serve, but only when that class
        // belongs to the stage that owns the event.
        $defaultClassId = $this->defaultClassIdForActor($user, $stageId);

        if ($user->isServant() && $requestedClassIds === [] && $defaultClassId !== null) {
            $data['class_year_id'] = $defaultClassId;
        }

        /** @var int $creatorId */
        $creatorId = $user->id;
        $result = $this->eventService->create(
            data: $data,
            creatorId: $creatorId,
            creatorRole: $user->role->value,
            // `$user->class_id` only: `users.class_year_id` still references the
            // deprecated `class_years` table (see EventPolicy), so it is not a
            // valid `classes.id` and must not become an event target.
            creatorClassYearId: $user->isServant()
                ? $defaultClassId
                : $user->class_id,
        );

        return response()->json([
            'message' => 'Event created successfully.',
            'data' => $result['data'],
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $result = $this->eventService->findById($id, $user);

        if (! $result) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        /** @var array{data: EventResource, ...} $result */
        /** @var Event $eventModel */
        $eventModel = $result['data']->resource;

        $this->eventAuthorization->assertCanAccess($user, $eventModel);

        if ($user->role === UserRole::Member && ! $eventModel->is_active) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return response()->json($result);
    }

    public function update(EventRequest $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var array{data: EventResource}|null $existing */
        $existing = $this->eventService->findById($id);

        if (! $existing) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        /** @var Event $eventModel */
        $eventModel = $existing['data']->resource;

        $this->eventAuthorization->assertCanUpdateEvents($user, $eventModel);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        // Stage and tenant are immutable through the API: moving an event
        // between stages is exactly the escape hatch this feature closes.
        unset($data['church_id'], $data['stage_id']);

        if (! empty($data['is_all_classes'])) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        // Stage ownership is immutable through the API, so the audience of a
        // stage-wide event is resolved from the event's persisted stage (which
        // `assertCanUpdateEvents` has already proven is the actor's stage).
        $data = $this->applyAudienceScope(
            $user,
            $data,
            $eventModel->stage_id !== null ? (int) $eventModel->stage_id : null,
        );

        if (isset($data['class_id']) && ! isset($data['class_year_id'])) {
            $data['class_year_id'] = $data['class_id'];
        }
        unset($data['class_id']);

        // Tenant + stage boundary for retargeting: the exists:classes rule is
        // global, so without this a foreign-church or foreign-stage class id
        // would be accepted and persisted on the event.
        /** @var array<int, int> $requestedClassIds */
        $requestedClassIds = $this->requestedClassIds($data);
        $this->eventAuthorization->assertCanTargetClasses($user, $requestedClassIds);

        if ($request->hasFile('image')) {
            if ($eventModel->image ?? null) {
                $this->fileUploadService->delete($eventModel->image);
            }
            /** @var UploadedFile $uploadedImage */
            $uploadedImage = $request->file('image');
            $data['image'] = $this->fileUploadService->uploadEventImage($uploadedImage);
        } elseif ($request->boolean('remove_image')) {
            if ($eventModel->image ?? null) {
                $this->fileUploadService->delete($eventModel->image);
            }
            $data['image'] = null;
        }

        unset($data['remove_image']);

        $result = $this->eventService->update($id, $data);

        return response()->json([
            'message' => 'Event updated successfully.',
            'data' => $result['data'],
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var array{data: EventResource}|null $existing */
        $existing = $this->eventService->findById($id);

        if (! $existing) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        /** @var Event $eventModel */
        $eventModel = $existing['data']->resource;

        $this->eventAuthorization->assertCanDeleteEvents($user, $eventModel);

        $this->eventService->delete($id);

        return response()->json([
            'message' => 'Event deleted successfully.',
        ]);
    }

    /**
     * Resolve the `audience_scope` selector into concrete target class ids.
     *
     * `stage` is expanded server-side from the actor's authorized stage, so a
     * manipulated payload cannot target a class outside it. In that mode any
     * client-supplied `class_id` / `target_class_ids` are deliberately ignored.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function applyAudienceScope(User $user, array $data, ?int $stageId): array
    {
        /** @var mixed $scope */
        $scope = $data['audience_scope'] ?? null;
        unset($data['audience_scope']);

        if ($scope !== 'stage') {
            return $data;
        }

        if ($stageId === null || $user->church_id === null) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        /** @var array<int, int> $classIds */
        $classIds = [];

        foreach (Classe::query()
            ->where('church_id', $user->church_id)
            ->where('stage_id', $stageId)
            ->pluck('id')
            ->toArray() as $id) {
            if (is_numeric($id)) {
                $classIds[] = (int) $id;
            }
        }

        if ($classIds === []) {
            throw ValidationException::withMessages([
                'audience_scope' => [__('events.no_classes_in_stage')],
            ]);
        }

        $data['target_class_ids'] = $classIds;
        $data['class_year_id'] = null;
        unset($data['class_id']);

        return $data;
    }

    /**
     * Class ids referenced by a validated event payload.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, int>
     */
    private function requestedClassIds(array $data): array
    {
        /** @var array<int, int> $classIds */
        $classIds = [];

        if (is_numeric($data['class_year_id'] ?? null)) {
            $classIds[] = (int) $data['class_year_id'];
        }

        if (is_array($data['target_class_ids'] ?? null)) {
            foreach ($data['target_class_ids'] as $targetClassId) {
                if (is_numeric($targetClassId)) {
                    $classIds[] = (int) $targetClassId;
                }
            }
        }

        return array_values(array_unique($classIds));
    }

    /**
     * A class the actor serves that also belongs to the authorized stage.
     *
     * Servants may serve classes across stages; defaulting to an arbitrary
     * class would place the event's target outside its owning stage.
     */
    private function defaultClassIdForActor(User $user, int $stageId): ?int
    {
        if (! $user->isServant()) {
            return null;
        }

        /** @var array<int, int> $servantClassIds */
        $servantClassIds = $user->getServantClassIds() ?? [];

        foreach ($servantClassIds as $classId) {
            /** @var Classe|null $classe */
            $classe = Classe::query()->find($classId);

            if ($classe !== null && (int) $classe->stage_id === $stageId) {
                return (int) $classe->id;
            }
        }

        return null;
    }

    /**
     * Events where the authenticated user is the responsible servant.
     */
    public function myAssigned(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $perPage */
        $perPage = $request->integer('per_page', 15);

        // Stage-scoped actors only see their own stage; 0 matches no stage and
        // therefore fails closed when the assignment is missing or invalid.
        $stageId = $this->eventAuthorization->isStageScoped($user)
            ? ($this->eventAuthorization->authorizedStageId($user) ?? 0)
            : null;

        $result = $this->eventService->myAssignedEvents((int) $user->id, $perPage, $stageId);

        return response()->json($result);
    }
}
