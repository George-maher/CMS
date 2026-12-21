<?php

namespace App\Http\Controllers\Api;

use App\Contracts\ClasseServiceInterface;
use App\Contracts\ScopeResolverInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\AssignSecretaryRequest;
use App\Http\Requests\BulkCreateClassesRequest;
use App\Http\Requests\MoveServantRequest;
use App\Http\Requests\StoreClasseRequest;
use App\Http\Requests\UpdateClasseRequest;
use App\Http\Resources\ClasseResource;
use App\Models\Classe;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ClasseController extends Controller
{
    public function __construct(
        private readonly ClasseServiceInterface $classeService,
        private readonly ScopeResolverInterface $scopeResolver,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var string|null $search */
        $search = $request->input('search');
        $result = $this->classeService->all($search);

        /** @var User|null $user */
        $user = $request->user();
        if ($user !== null && ! $user->isAdmin()) {
            $allowed = $this->scopeResolver->allowedClassIds($user);
            if ($allowed !== null && ($result['data'] ?? null) instanceof AnonymousResourceCollection && $result['data']->collection !== null) {
                $result['data']->collection = $result['data']->collection->filter(function (mixed $resource) use ($allowed): bool {
                    if (! $resource instanceof ClasseResource) {
                        return false;
                    }
                    /** @var Classe $classe */
                    $classe = $resource->resource;

                    return in_array($classe->id, $allowed, true);
                })->values();
            }
        }

        return $this->respondWithPayload($result);
    }

    public function store(StoreClasseRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();
        /** @var int|null $stageId */
        $stageId = isset($data['stage_id']) && is_numeric($data['stage_id']) ? (int) $data['stage_id'] : null;

        // The owning Stage is resolved inside the actor's tenant: Stage uses
        // BelongsToChurch, so ChurchScope hides rows belonging to another
        // church. `exists:stages,id` in StoreClasseRequest is a structural
        // check only and is deliberately tenant-blind.
        //
        // Previously the null result fell back to `Stage::class`, which
        // authorized "no stage at all" and then let the service write a row
        // carrying church_id = actor's church with a foreign stage_id. A
        // foreign stage is now reported as 404, exactly like bulkCreate, so
        // existence of another tenant's stage is not disclosed either.
        $stage = Stage::query()->find($stageId ?? 0);
        if ($stage === null) {
            return $this->notFound('Stage not found.');
        }

        // ClassePolicy::create() owns the rule (admin in own church, Stage
        // Admin in own stage). Passing the Stage model alone used to resolve
        // StagePolicy::create(), which is admin-only and wrongly blocked Stage
        // Admins from creating classes in their own stage.
        $this->authorize('create', [Classe::class, $stage]);

        $result = $this->classeService->create($data);

        return $this->created($result['data'], 'Class created successfully.');
    }

    public function bulkCreate(BulkCreateClassesRequest $request, int $id): JsonResponse
    {
        // Stage comes from the URL, never from the payload. Authorization
        // is checked against the resolved Stage model so a Stage Admin
        // cannot create classes in another stage by tampering with input.
        $stage = Stage::query()->find($id);
        if ($stage === null) {
            return $this->notFound('Stage not found.');
        }
        $this->authorize('create', [Classe::class, $stage]);

        $result = $this->classeService->createBulk($stage->id, $request->integer('count'));

        return $this->created($result['data'], 'Classes created successfully.');
    }

    public function show(Request $request, int $id): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if ($user !== null && ! $user->isPlatformAdmin()) {
            $classe = Classe::query()->find($id);
            if ($classe === null) {
                return $this->notFound('Class not found.');
            }
            if (! $this->scopeResolver->canAccessClass($user, $classe)) {
                return $this->forbidden('Forbidden.');
            }
        }

        $result = $this->classeService->findById($id);

        if (! $result) {
            return $this->notFound('Class not found.');
        }

        return $this->respondWithPayload($result);
    }

    public function update(UpdateClasseRequest $request, int $id): JsonResponse
    {
        $classe = Classe::query()->find($id);
        if ($classe === null) {
            return $this->notFound('Class not found.');
        }
        $this->authorize('update', $classe);

        $this->classeService->update($id, $request->validated());

        /** @var array{data: ClasseResource}|null $updated */
        $updated = $this->classeService->findById($id);

        return $this->success($updated['data'] ?? null, 'Class updated successfully.', 200);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $classe = Classe::query()->find($id);
        if ($classe === null) {
            return $this->notFound('Class not found.');
        }
        $this->authorize('delete', $classe);

        $this->classeService->delete($id);

        return $this->success(null, 'Class deleted successfully.');
    }

    public function detail(Request $request, int $id): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if ($user !== null && ! $user->isPlatformAdmin()) {
            $classe = Classe::query()->find($id);
            if ($classe === null) {
                return $this->notFound('Class not found.');
            }
            if (! $this->scopeResolver->canAccessClass($user, $classe)) {
                return $this->forbidden('Forbidden.');
            }
        }

        $result = $this->classeService->getDetail($id);

        return $this->success($result);
    }

    public function assignServant(Request $request, int $id): JsonResponse
    {
        $classe = Classe::query()->find($id);
        if ($classe === null) {
            return $this->notFound('Class not found.');
        }
        $this->authorize('manageServants', $classe);

        $request->validate(['user_id' => 'required|integer|exists:users,id']);

        /** @var int $servantId */
        $servantId = $request->input('user_id');
        $servant = User::byChurch()->find($servantId);
        if (! $servant) {
            return $this->notFound('Servant not found.');
        }

        /** @var User|null $actor */
        $actor = $request->user();
        if ($actor === null || ! $this->scopeResolver->canAccessUser($actor, $servant)) {
            return $this->forbidden('Forbidden.');
        }

        $result = $this->classeService->assignServant(
            classeId: $id,
            servantId: $servantId,
        );

        return $this->success($result['data'], 'Servant assigned to class successfully.', 200);
    }

    public function removeServant(Request $request, int $id): JsonResponse
    {
        $classe = Classe::query()->find($id);
        if ($classe === null) {
            return $this->notFound('Class not found.');
        }
        $this->authorize('manageServants', $classe);

        $request->validate(['user_id' => 'required|integer|exists:users,id']);

        /** @var int $servantId */
        $servantId = $request->input('user_id');
        $result = $this->classeService->removeServant(
            classeId: $id,
            servantId: $servantId,
        );

        return $this->respondWithPayload($result);
    }

    public function updateOrder(Request $request): JsonResponse
    {
        $this->authorize('reorder', Classe::class);

        $request->validate([
            'ordered_ids' => 'required|array',
            'ordered_ids.*' => 'integer|exists:classes,id',
        ]);

        /** @var array<int, int> $orderedIds */
        $orderedIds = [];
        foreach ((array) $request->input('ordered_ids') as $rawId) {
            if (is_int($rawId)) {
                $orderedIds[] = $rawId;
            }
        }
        /** @var User $actor */
        $actor = $request->user();
        $this->classeService->updateOrder($orderedIds, $actor);

        return $this->success(null, 'Class order updated successfully.');
    }

    public function members(Request $request, int $id): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if ($user !== null && ! $user->isPlatformAdmin()) {
            $classe = Classe::query()->find($id);
            if ($classe === null) {
                return $this->notFound('Class not found.');
            }
            if (! $this->scopeResolver->canAccessClass($user, $classe)) {
                return $this->forbidden('Forbidden.');
            }
        }

        $result = $this->classeService->getMembers(
            classeId: $id,
            perPage: $request->integer('per_page', 15),
        );

        return $this->respondWithPayload($result);
    }

    public function servants(Request $request, int $id): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if ($user !== null && ! $user->isPlatformAdmin()) {
            $classe = Classe::query()->find($id);
            if ($classe === null) {
                return $this->notFound('Class not found.');
            }
            if (! $this->scopeResolver->canAccessClass($user, $classe)) {
                return $this->forbidden('Forbidden.');
            }
        }

        $result = $this->classeService->getServants(
            classeId: $id,
            perPage: $request->integer('per_page', 15),
        );

        return $this->respondWithPayload($result);
    }

    public function assignMember(Request $request, int $id): JsonResponse
    {
        $classe = Classe::query()->find($id);
        if ($classe === null) {
            return $this->notFound('Class not found.');
        }
        $this->authorize('manageMembers', $classe);

        $request->validate(['user_id' => 'required|integer|exists:users,id']);

        /** @var int $memberId */
        $memberId = $request->input('user_id');
        $user = User::byChurch()->find($memberId);
        if (! $user) {
            return $this->notFound('User not found.');
        }
        /** @var User|null $actor */
        $actor = $request->user();
        if ($actor === null || ! $this->scopeResolver->canAccessUser($actor, $user)) {
            return $this->forbidden('Forbidden.');
        }

        $result = $this->classeService->assignMember(
            classeId: $id,
            memberId: $memberId,
        );

        return $this->success($result['data'], 'Member assigned to class successfully.', 200);
    }

    public function assignSecretary(AssignSecretaryRequest $request, int $id): JsonResponse
    {
        $classe = Classe::query()->find($id);
        if ($classe === null) {
            return $this->notFound('Class not found.');
        }
        $this->authorize('manageSecretary', $classe);

        $result = $this->classeService->assignSecretary(
            classeId: $id,
            secretaryId: $request->integer('user_id'),
        );

        return $this->success($result['data'], 'Class secretary assigned successfully.', 200);
    }

    public function removeSecretary(Request $request, int $id): JsonResponse
    {
        $classe = Classe::query()->find($id);
        if ($classe === null) {
            return $this->notFound('Class not found.');
        }
        $this->authorize('manageSecretary', $classe);

        return $this->respondWithPayload($this->classeService->removeSecretary($id));
    }

    public function eligibleSecretaries(Request $request, int $id): JsonResponse
    {
        $classe = Classe::query()->find($id);
        if ($classe === null) {
            return $this->notFound('Class not found.');
        }
        $this->authorize('manageSecretary', $classe);

        return $this->respondWithPayload($this->classeService->getEligibleSecretaries($id));
    }

    public function moveServant(MoveServantRequest $request, int $id): JsonResponse
    {
        $to = Classe::query()->find($id);
        if ($to === null) {
            return $this->notFound('Class not found.');
        }

        $from = Classe::query()->find($request->integer('from_class_id'));
        if ($from === null) {
            return $this->notFound('Source class not found.');
        }

        // Both sides of the move must be manageable; the service re-checks
        // this inside the transaction as defense in depth.
        $this->authorize('manageServants', $from);
        $this->authorize('manageServants', $to);

        $result = $this->classeService->moveServant(
            fromClasseId: $from->id,
            toClasseId: $to->id,
            servantId: $request->integer('user_id'),
        );

        return $this->success($result['data'], 'Servant moved successfully.', 200);
    }
}
