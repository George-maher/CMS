<?php

namespace App\Modules\User\Controllers;

use App\Contracts\ScopeResolverInterface;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Classe;
use App\Models\Stage;
use App\Models\User;
use App\Modules\User\Requests\CreateUserRequest;
use App\Modules\User\Requests\RoleRequest;
use App\Modules\User\Requests\UpdateUserRequest;
use App\Modules\User\Services\UserService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserController extends Controller
{
    public function __construct(
        private readonly UserService $userService,
        private readonly ScopeResolverInterface $scopeResolver,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var int|string $perPage */
        $perPage = $request->input('per_page', 15);
        $perPage = (int) $perPage;

        /** @var array<string, mixed> $filters */
        $filters = $request->only(['role', 'class_id', 'search', 'stage_id', 'membership_status', 'is_active', 'unassigned']);

        /** @var User|null $authUser */
        $authUser = $request->user();
        if ($authUser !== null && ! $authUser->isAdmin()) {
            unset($filters['class_id']);
            unset($filters['stage_id']);

            if ($authUser->isStageAdmin()) {
                $filters['class_ids'] = $this->scopeResolver->allowedClassIds($authUser);
                $allowedStageIds = $this->scopeResolver->allowedStageIds($authUser);
                if (count($allowedStageIds) === 1) {
                    // Include stage-scoped users not tied to a class only when
                    // the explicit assignment resolves inside this church.
                    $filters['scope_stage_id'] = $allowedStageIds[0];
                }
            } else {
                // Every other scoped principal (servant, member, ...) is bounded
                // by their own class scope: the list must never fall back to a
                // church-wide directory just because no filter was supplied.
                $allowedClassIds = $this->scopeResolver->allowedClassIds($authUser);
                if ($allowedClassIds !== null) {
                    $filters['class_ids'] = $allowedClassIds;
                }
            }
        }

        $result = $this->userService->listUsers($perPage, $filters);

        return $this->respondWithPayload($result);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        /** @var User|null $authUser */
        $authUser = $request->user();

        if ($authUser !== null && ! $authUser->isPlatformAdmin()) {
            $target = User::byChurch()->find($id);
            if ($target === null) {
                return $this->notFound('User not found.');
            }
            if (! $this->scopeResolver->canAccessUser($authUser, $target)) {
                return $this->forbidden('Forbidden.');
            }
        }

        $user = $this->userService->findById($id);

        if (! $user) {
            return $this->notFound('User not found.');
        }

        return $this->respondWithPayload($user);
    }

    public function store(CreateUserRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();
        $authUser = $request->user();

        if ($authUser !== null && $authUser->isStageAdmin()) {
            /** @var string $role */
            $role = $data['role'] ?? UserRole::Member->value;
            if (! in_array($role, [UserRole::Member->value, UserRole::Servant->value], true)) {
                return $this->forbidden('Forbidden.');
            }
            /** @var int|null $classId */
            $classId = $data['class_id'] ?? null;
            if ($classId === null || ! $this->classWithinScope($authUser, $classId)) {
                return $this->forbidden('Forbidden.');
            }
        }

        if ($authUser !== null && $authUser->isAdmin()) {
            // General Secretary (`admin` / `assistant_admin`): the only account
            // this role may provision directly is a servant. Members, privileged
            // peers and stage admins are refused here rather than merely hidden
            // in the UI — the endpoint is client-reachable, so the UI is not a
            // security boundary.
            if (($data['role'] ?? null) !== UserRole::Servant->value) {
                return $this->forbidden(__('user.general_secretary_servant_only'));
            }

            // Stage assignment and class membership are separate
            // responsibilities. A servant is placed in a stage; joining a class
            // is a later, explicit action performed on the class itself, so the
            // General Secretary flow never accepts `class_id`.
            if (array_key_exists('class_id', $data) && $data['class_id'] !== null) {
                return $this->forbidden(__('user.servant_no_class'));
            }

            // `stage_id` is optional, but when supplied it must resolve inside
            // the actor's own church. `stageWithinScope()` resolves the row
            // through the fail-closed ChurchScope, so a foreign stage is
            // indistinguishable from a missing one and its existence is not
            // disclosed.
            /** @var int|null $servantStageId */
            $servantStageId = isset($data['stage_id']) && is_numeric($data['stage_id']) ? (int) $data['stage_id'] : null;
            if ($servantStageId !== null && ! $this->stageWithinScope($authUser, $servantStageId)) {
                return $this->forbidden(__('user.servant_stage_outside_authority'));
            }
        }

        if ($authUser !== null && ! $authUser->isStageAdmin()) {
            // `class_id` is validated only for structural validity
            // (`exists:classes,id`), which is tenant-blind. Ownership is
            // therefore resolved from the persisted Class row here: a class
            // belonging to another church is refused, so an admin cannot
            // plant a user in a foreign class by passing a foreign id.
            //
            // Stage admins keep the stricter branch above unchanged.
            /** @var int|null $classId */
            $classId = isset($data['class_id']) && is_numeric($data['class_id']) ? (int) $data['class_id'] : null;
            if ($classId !== null && ! $this->classWithinScope($authUser, $classId)) {
                return $this->forbidden('Forbidden.');
            }

            // stage_id validation for all non-stage-admin principals.
            // Assistant Admin (`assistant_admin`) may only create users within
            // its own assigned stage — stage_id is required and must resolve
            // inside the actor's church scope; a null or foreign stage_id is
            // rejected close‑before the service layer so the composite FK
            // `users_church_stage_fk` never sees an inconsistent row.
            if ($authUser->role?->value === UserRole::AssistantAdmin->value) {
                $requestedStageId = isset($data['stage_id']) && is_numeric($data['stage_id']) ? (int) $data['stage_id'] : null;
                if ($requestedStageId === null || ! $this->stageWithinScope($authUser, $requestedStageId)) {
                    return $this->forbidden(__('user.servant_stage_outside_authority'));
                }
            } else {
                // Original check for every other role (Servant, Member,
                // StageSecretary): stage_id is optional but, if supplied,
                // must resolve within scope.
                /** @var int|null $requestedStageId */
                $requestedStageId = isset($data['stage_id']) && is_numeric($data['stage_id']) ? (int) $data['stage_id'] : null;
                if ($requestedStageId !== null && ! $this->stageWithinScope($authUser, $requestedStageId)) {
                    return $this->forbidden('Forbidden.');
                }
            }
        }

        /** @var string $role */
        $role = $data['role'] ?? UserRole::Member->value;
        if ($role === UserRole::StageAdmin->value) {
            /** @var int|null $stageId */
            $stageId = isset($data['stage_id']) && is_numeric($data['stage_id']) ? (int) $data['stage_id'] : null;
            if ($stageId === null || ! $this->stageWithinScope($authUser, $stageId)) {
                return $this->forbidden('Forbidden.');
            }
        }

        $result = $this->userService->create($data, $authUser?->id);

        return $this->respondWithPayload($result, 201);
    }

    public function update(UpdateUserRequest $request, int $id): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();
        $authUser = $request->user();

        if ($authUser !== null && ! $authUser->isPlatformAdmin()) {
            $target = User::byChurch()->find($id);
            if ($target === null) {
                return $this->notFound('User not found.');
            }
            if (! $this->scopeResolver->canAccessUser($authUser, $target)) {
                return $this->forbidden('Forbidden.');
            }
            if ($authUser->isStageAdmin()) {
                /** @var int|null $classId */
                $classId = isset($data['class_id']) && is_numeric($data['class_id']) ? (int) $data['class_id'] : $target->class_id;
                $classe = $classId !== null ? $this->resolveClasse($classId) : null;
                if ($classe === null || ! $this->scopeResolver->canAccessClass($authUser, $classe)) {
                    return $this->forbidden('Forbidden.');
                }
            } elseif (isset($data['class_id']) && is_numeric($data['class_id'])) {
                // `class_id` is validated only for structural validity
                // (`exists:classes,id`), which is tenant-blind. A church-wide
                // admin must not be able to re-home a member into another
                // church's class, which would persist the inconsistent pair
                // church_id = own church + class_id = foreign class. The
                // ownership test mirrors create().
                $classId = (int) $data['class_id'];
                if (! $this->classWithinScope($authUser, $classId)) {
                    return $this->forbidden('Forbidden.');
                }
            }

            /** @var int|null $requestedStageId */
            $requestedStageId = isset($data['stage_id']) && is_numeric($data['stage_id']) ? (int) $data['stage_id'] : null;
            if (($data['role'] ?? null) === UserRole::StageAdmin->value) {
                /** @var int|null $checkStageId */
                $checkStageId = $requestedStageId;
                if ($checkStageId === null && $target->isStageAdmin() && ! array_key_exists('stage_id', $data)) {
                    $checkStageId = $target->stage_id !== null ? (int) $target->stage_id : null;
                }
                if ($checkStageId === null || ! $this->stageWithinScope($authUser, $checkStageId)) {
                    return $this->forbidden('Forbidden.');
                }
            } elseif ($requestedStageId !== null) {
                if (! $this->stageWithinScope($authUser, $requestedStageId)) {
                    return $this->forbidden('Forbidden.');
                }
            }

            // P0 escalation guards (mirror promote() and bulkUpdatePermissions()):
            // privileged-role changes, password resets, and edits to admin-tier
            // targets are church-admin tier only — update() must never bypass the
            // authority rules enforced on the promote()/destroy() endpoints.
            if (($target->isAdmin() || $target->isPlatformAdmin()) && ! $authUser->isAdmin()) {
                return $this->forbidden('Forbidden.');
            }

            if (array_key_exists('role', $data) && ! $authUser->isAdmin()) {
                $requestedRoleValue = is_string($data['role']) ? $data['role'] : null;
                $currentRoleValue = $target->role?->value;
                if (in_array($requestedRoleValue, $this->privilegedRoleValues(), true)
                    || in_array($currentRoleValue, $this->privilegedRoleValues(), true)) {
                    return $this->forbidden('Forbidden.');
                }
            }

            if (array_key_exists('password', $data) && ! $authUser->isAdmin()) {
                return $this->forbidden('Forbidden.');
            }
        }

        if ($authUser === null) {
            return $this->unauthorized('Unauthenticated.');
        }

        // Nobody edits their own role through the user-management endpoint.
        // Self-service promotion is limited to the explicit member -> servant
        // invite onboarding handled by QRInviteService; everything else must be
        // performed by another administrator so a single account can never
        // escalate itself.
        if (array_key_exists('role', $data)
            && is_string($data['role'])
            && $data['role'] !== $authUser->role->value
            && (int) $authUser->id === $id) {
            return $this->validationError(
                __('role.self_change_forbidden'),
                ['role' => [__('role.self_change_forbidden')]],
            );
        }

        $result = $this->userService->update($id, $data, (int) $authUser->id);

        if (! $result) {
            return $this->notFound('User not found.');
        }

        return $this->respondWithPayload($result);
    }

    /**
     * @return array<int, string>
     */
    private function privilegedRoleValues(): array
    {
        return [
            UserRole::Admin->value,
            UserRole::AssistantAdmin->value,
            UserRole::StageAdmin->value,
            UserRole::StageSecretary->value,
        ];
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        /** @var User|null $authUser */
        $authUser = $request->user();
        if ($authUser === null) {
            return $this->unauthorized('Unauthenticated.');
        }
        if (! $authUser->isAdmin() && ! $authUser->isStageAdmin()) {
            return $this->forbidden('Forbidden.');
        }

        $target = User::byChurch()->find($id);
        if ($target === null) {
            return $this->notFound('User not found.');
        }

        if (! $this->scopeResolver->canAccessUser($authUser, $target)) {
            return $this->forbidden('Forbidden.');
        }
        if ($target->isAdmin() || $target->isPlatformAdmin()) {
            return $this->forbidden('Forbidden.');
        }

        $deleted = $this->userService->delete($id);

        if (! $deleted) {
            return $this->notFound('User not found.');
        }

        return $this->success(null, 'User deleted successfully.');
    }

    public function servants(Request $request): JsonResponse
    {
        $authUser = $request->user();
        $churchId = $authUser?->church_id;

        if ($churchId === null) {
            return $this->unauthorized('Unauthenticated.');
        }

        if ($authUser->isStageAdmin()) {
            $stageIds = $this->scopeResolver->allowedStageIds($authUser);
            $classIds = $this->scopeResolver->allowedClassIds($authUser);
            if (count($stageIds) !== 1 || $classIds === null) {
                return $this->success([]);
            }

            $stageId = $stageIds[0];
            $servants = User::query()
                ->where('church_id', $churchId)
                ->where('role', UserRole::Servant)
                ->where(function (Builder $query) use ($stageId, $classIds): void {
                    $query->where('stage_id', $stageId);
                    if ($classIds !== []) {
                        $query->orWhereIn('id', function (\Illuminate\Database\Query\Builder $pivot) use ($classIds): void {
                            $pivot->select('user_id')
                                ->from('class_servant')
                                ->whereIn('class_id', $classIds);
                        });
                    }
                })
                ->orderBy('name')
                ->get();

            return $this->success(UserResource::collection($servants));
        }

        $result = $this->userService->servants($churchId);

        return $this->respondWithPayload($result);
    }

    public function members(Request $request): JsonResponse
    {
        $authUser = $request->user();
        $servantId = $authUser?->id;

        if ($servantId === null) {
            return $this->unauthorized('Unauthenticated.');
        }

        $result = $this->userService->getMembers($servantId);

        return $this->respondWithPayload($result);
    }

    public function servantsMembers(Request $request, int $servantId): JsonResponse
    {
        /** @var User|null $authUser */
        $authUser = $request->user();
        if ($authUser === null) {
            return $this->unauthorized('Unauthenticated.');
        }
        if (! $authUser->isPlatformAdmin()) {
            $servant = User::byChurch()->find($servantId);
            if ($servant === null) {
                return $this->notFound('Servant not found.');
            }
            if (! $this->scopeResolver->canAccessUser($authUser, $servant)) {
                return $this->forbidden('Forbidden.');
            }
        }

        $result = $this->userService->getMembers($servantId);

        return $this->respondWithPayload($result);
    }

    /**
     * Resolve a class model, honoring the church global scope.
     */
    private function resolveClasse(int $classId): ?Classe
    {
        return Classe::query()->where('id', $classId)->first();
    }

    /**
     * Whether a stage admin's requested class falls within their stage.
     */
    private function classWithinScope(User $authUser, int $classId): bool
    {
        $classe = $this->resolveClasse($classId);
        if ($classe === null) {
            return false;
        }

        return $this->scopeResolver->canAccessClass($authUser, $classe);
    }

    /**
     * Whether the acting user may assign the given stage (used for stage_admin).
     */
    private function stageWithinScope(?User $authUser, int $stageId): bool
    {
        if ($authUser === null) {
            return false;
        }
        $stage = Stage::query()->find($stageId);
        if ($stage === null) {
            return false;
        }

        return $this->scopeResolver->canAccessStage($authUser, $stage);
    }

    public function promote(RoleRequest $request, int $id): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();
        /** @var User $authUser */
        $authUser = $request->user();

        /** @var string $newRole */
        $newRole = $data['role'] ?? '';

        $target = User::byChurch()->find($id);
        if ($target === null) {
            return $this->notFound('User not found.');
        }

        if (! $this->scopeResolver->canAccessUser($authUser, $target)) {
            return $this->forbidden('Forbidden.');
        }

        if (in_array($newRole, [UserRole::Admin->value, UserRole::AssistantAdmin->value, UserRole::StageAdmin->value, UserRole::StageSecretary->value], true)) {
            // Only church admins may grant privileged roles.
            if (! $authUser->isAdmin()) {
                return $this->forbidden('Forbidden.');
            }
        }

        /** @var int|null $stageId */
        $stageId = null;
        if ($newRole === UserRole::StageAdmin->value || $newRole === UserRole::StageSecretary->value) {
            /** @var int|null $requestedStageId */
            $requestedStageId = isset($data['stage_id']) && is_numeric($data['stage_id']) ? (int) $data['stage_id'] : null;
            if ($requestedStageId === null || ! $this->stageWithinScope($authUser, $requestedStageId)) {
                return $this->forbidden('Forbidden.');
            }
            $stageId = $requestedStageId;
        }

        /** @var int $authId */
        $authId = $authUser->id;
        $result = $this->userService->promote($id, $authId, $newRole, $stageId);

        return $this->respondWithPayload($result);
    }

    public function demote(Request $request, int $id): JsonResponse
    {
        /** @var User $authUser */
        $authUser = $request->user();

        /** @var string $newRole */
        $newRole = $request->input('role', 'member');

        $target = User::byChurch()->find($id);
        if ($target === null) {
            return $this->notFound('User not found.');
        }

        if (! $this->scopeResolver->canAccessUser($authUser, $target)) {
            return $this->forbidden('Forbidden.');
        }

        // Privileged targets (admin / assistant_admin / stage_admin / platform
        // admin) may only be demoted by church-admin tier — mirrors the
        // update() authority guard; stage admins cannot remove peers.
        $targetIsPrivileged = $target->isAdmin()
            || $target->isAssistantGeneralSecretary()
            || $target->isAssistantStageAdmin()
            || $target->isAssistantAdmin()
            || $target->isStageAdmin()
            || $target->isPlatformAdmin();
        if ($targetIsPrivileged && ! $authUser->isAdmin() && ! $authUser->isPlatformAdmin()) {
            return $this->forbidden('Forbidden.');
        }

        if (! in_array($newRole, [UserRole::Member->value, UserRole::Servant->value], true)) {
            return $this->forbidden('Forbidden.');
        }

        // Stage admins may not demote a member/servant to servant if not in scope;
        // canAccessUser already covers scope. Church admins may demote anyone non-privileged.
        if ($authUser->isStageAdmin() && ! in_array($newRole, [UserRole::Member->value], true)) {
            return $this->forbidden('Forbidden.');
        }

        /** @var int $authId */
        $authId = $authUser->id;
        $result = $this->userService->demoteFromAdmin($id, $authId, $newRole);

        return $this->respondWithPayload($result);
    }

    public function attendanceHistory(Request $request, int $userId): JsonResponse
    {
        /** @var User|null $authUser */
        $authUser = $request->user();
        if ($authUser === null) {
            return $this->unauthorized('Unauthenticated.');
        }
        if (! $authUser->isPlatformAdmin()) {
            $target = User::byChurch()->find($userId);
            if ($target === null) {
                return $this->notFound('User not found.');
            }
            if (! $this->scopeResolver->canAccessUser($authUser, $target)) {
                return $this->forbidden('Forbidden.');
            }
        }

        /** @var int|string $perPage */
        $perPage = $request->input('per_page', 15);
        $perPage = (int) $perPage;
        $result = $this->userService->getAttendanceHistory($userId, $perPage);

        return $this->respondWithPayload($result);
    }

    public function availablePermissions(Request $request, int $userId): JsonResponse
    {
        /** @var User|null $authUser */
        $authUser = $request->user();
        if ($authUser === null) {
            return $this->unauthorized('Unauthenticated.');
        }
        if (! $authUser->isPlatformAdmin()) {
            $target = User::byChurch()->find($userId);
            if ($target === null) {
                return $this->notFound('User not found.');
            }
            if (! $this->scopeResolver->canAccessUser($authUser, $target)) {
                return $this->forbidden('Forbidden.');
            }
        }

        $result = $this->userService->getAvailablePermissions($userId);

        return $this->respondWithPayload($result);
    }

    public function updatePermissions(Request $request, int $userId): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'permissions' => 'required|array',
            'permissions.*' => 'string',
        ]);

        /** @var User $authUser */
        $authUser = $request->user();

        $target = User::byChurch()->find($userId);
        if ($target === null) {
            return $this->notFound('User not found.');
        }
        if (! $this->scopeResolver->canAccessUser($authUser, $target)) {
            return $this->forbidden('Forbidden.');
        }
        if ($target->isAdmin() && ! $authUser->isAdmin()) {
            return $this->forbidden('Forbidden.');
        }

        /** @var array<int, string> $permissions */
        $permissions = $data['permissions'];
        /** @var int $authId */
        $authId = $authUser->id;
        $result = $this->userService->updatePermissions($userId, $permissions, $authId);

        return $this->respondWithPayload($result);
    }

    public function bulkUpdatePermissions(Request $request): JsonResponse
    {
        /** @var array{user_ids: array<int, int>, permissions: array<int, string>} $data */
        $data = $request->validate([
            'user_ids' => 'required|array',
            'user_ids.*' => 'integer|exists:users,id',
            'permissions' => 'required|array',
            'permissions.*' => 'string',
        ]);

        /** @var User $authUser */
        $authUser = $request->user();

        $userIds = array_values(array_unique($data['user_ids']));

        foreach ($userIds as $userId) {
            $target = User::byChurch()->find($userId);
            if ($target === null) {
                return $this->notFound('User not found.');
            }
            if (! $this->scopeResolver->canAccessUser($authUser, $target)) {
                return $this->forbidden('Forbidden.');
            }
            if ($target->isAdmin() && ! $authUser->isAdmin()) {
                return $this->forbidden('Forbidden.');
            }
        }

        /** @var int $authId */
        $authId = $authUser->id;

        $result = $this->userService->bulkUpdatePermissions($userIds, $data['permissions'], $authId);

        return $this->respondWithPayload($result);
    }

    public function regenerateAttendanceToken(Request $request, int $userId): JsonResponse
    {
        /** @var User|null $authUser */
        $authUser = $request->user();
        if ($authUser === null) {
            return $this->unauthorized('Unauthenticated.');
        }

        if (! $authUser->isPlatformAdmin()) {
            $target = User::byChurch()->find($userId);
            if ($target === null) {
                return $this->notFound('User not found.');
            }
            if (! $this->scopeResolver->canAccessUser($authUser, $target)) {
                return $this->forbidden('Forbidden.');
            }
        }

        /** @var int $authId */
        $authId = $authUser->id;

        $result = $this->userService->regenerateAttendanceToken($userId);

        return $this->success(['token' => $result['token'] ?? '']);
    }

    public function regenerateOwnQrToken(Request $request): JsonResponse
    {
        $authUser = $request->user();
        if ($authUser === null) {
            return $this->unauthorized('Unauthenticated.');
        }

        $result = $this->userService->regenerateAttendanceToken((int) $authUser->id);

        return $this->success(['token' => $result['token'] ?? '']);
    }
}
