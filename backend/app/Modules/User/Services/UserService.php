<?php

declare(strict_types=1);

namespace App\Modules\User\Services;

use App\Contracts\AttendanceServiceInterface;
use App\Contracts\ScopeResolverInterface;
use App\Contracts\UserProvisioningServiceInterface;
use App\Contracts\UserRepositoryInterface;
use App\Contracts\UserServiceInterface;
use App\Enums\ProvisioningChannel;
use App\Enums\RoleChangeReason;
use App\Enums\UserRole;
use App\Enums\UserScope;
use App\Http\Resources\UserResource;
use App\Models\Classe;
use App\Models\Stage;
use App\Models\User;
use App\Services\AuthTokenService;
use App\Services\CacheService;
use App\Services\ClassMembershipNormalizer;
use App\Services\RoleAssignmentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class UserService implements UserServiceInterface
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly AttendanceServiceInterface $attendanceService,
        private readonly CacheService $cacheService,
        private readonly AuthTokenService $authTokenService,
        private readonly ScopeResolverInterface $scopeResolver,
        private readonly UserProvisioningServiceInterface $userProvisioning,
        private readonly ClassMembershipNormalizer $classMembershipNormalizer,
        private readonly RoleAssignmentService $roleAssignment,
    ) {}

    /** @param array<string, mixed> $filters */
    public function listUsers(int $perPage = 15, array $filters = []): array
    {
        /** @var LengthAwarePaginator<int, User> $paginator */
        $paginator = $this->userRepository->paginate($perPage, $filters);

        return [
            'data' => UserResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        /** @var User|null $user */
        $user = $this->userRepository->findById($id);

        return $user ? ['data' => new UserResource($user->load(['classe.stage', 'stage', 'servant', 'church']))] : null;
    }

    /** @param array<string, mixed> $data */
    /** @return array<string, mixed> */
    public function create(array $data, ?int $authUserId = null): array
    {
        $emailInput = $data['email'] ?? '';
        $email = is_string($emailInput) ? strtolower(trim($emailInput)) : '';
        /** @var string $password */
        $password = $data['password'] ?? '';

        /** @var User|null $authUser */
        $authUser = $authUserId ? User::find($authUserId) : null;

        if ($authUser !== null && $authUser->isStageAdmin()) {
            /** @var string $role */
            $role = $data['role'] ?? UserRole::Member->value;
            if (! in_array($role, [UserRole::Member->value, UserRole::Servant->value], true)) {
                throw ValidationException::withMessages(['role' => ['Stage admins may only create members or servants.']]);
            }

            /** @var int|null $classId */
            $classId = $data['class_id'] ?? null;
            if ($classId === null) {
                throw ValidationException::withMessages(['class_id' => ['A class within your stage is required.']]);
            }

            /** @var Classe|null $classe */
            $classe = Classe::query()->where('id', $classId)->first();
            if ($classe === null || ! $this->scopeResolver->canAccessClass($authUser, $classe)) {
                throw ValidationException::withMessages(['class_id' => ['The selected class is outside your stage.']]);
            }

            // The stage is always the class's stage — never trust a client-supplied
            // stage_id from a stage admin (it cannot widen beyond the scoped class).
            if ($classe->stage_id !== null) {
                $data['stage_id'] = (int) $classe->stage_id;
            }
        }

        if ($authUser !== null && ! $authUser->isStageAdmin()) {
            // Defense in depth for the class ownership boundary. The Class is
            // resolved from the database and its owning Church derived from the
            // persisted relationship, never from a client-supplied church_id
            // or from the stored `scope` column. Stage admins keep the
            // stricter branch above unchanged.
            /** @var int|null $classId */
            $classId = isset($data['class_id']) && is_numeric($data['class_id']) ? (int) $data['class_id'] : null;
            if ($classId !== null) {
                /** @var Classe|null $classe */
                $classe = Classe::query()->find($classId);
                if ($classe === null || ! $this->scopeResolver->canAccessClass($authUser, $classe)) {
                    throw new AuthorizationException('The selected class is outside your authority.');
                }
            }

            // Defense in depth for the stage ownership boundary, mirroring the
            // controller's stageWithinScope() and the class check below. This service is callable from commands,
            // seeders and jobs where the HTTP middleware never runs, so
            // the stage has to be re-resolved here as well.
            // `Stage::query()` carries the `ChurchScope` global scope, so a
            // stage belonging to another church does not resolve at all.
            /** @var int|null $requestedStageId */
            $requestedStageId = isset($data['stage_id']) && is_numeric($data['stage_id']) ? (int) $data['stage_id'] : null;
            if ($requestedStageId !== null) {
                /** @var Stage|null $stage */
                $stage = Stage::query()->find($requestedStageId);
                if ($stage === null || ! $this->scopeResolver->canAccessStage($authUser, $stage)) {
                    throw new AuthorizationException('The selected stage is outside your authority.');
                }
            }
        }

        // General Secretary (`admin`): mirror the
        // controller's servant-only provisioning rule. This service is callable
        // from commands, seeders and jobs where the HTTP middleware never runs,
        // so the rule is enforced again here instead of relying on the route.
        if ($authUser !== null && $authUser->isAdmin()) {
            /** @var string $requestedRole */
            $requestedRole = $data['role'] ?? UserRole::Member->value;
            if ($requestedRole !== UserRole::Servant->value) {
                throw ValidationException::withMessages([
                    'role' => __(
                        'user.general_secretary_servant_only',
                    ),
                ]);
            }

            // `isset()` is false for a null `class_id`, so this only fires when a
            // class was actually supplied.
            if (isset($data['class_id'])) {
                throw ValidationException::withMessages([
                    'class_id' => [__('user.servant_no_class')],
                ]);
            }
        }

        /** @var array<string, mixed> $data */
        $data['password'] = Hash::make($password);

        /** @var string $role */
        $role = $data['role'] ?? UserRole::Member->value;
        /** @var int|null $stageId */
        $stageId = isset($data['stage_id']) && is_numeric($data['stage_id']) ? (int) $data['stage_id'] : null;
        /** @var int|null $classId */
        $classId = isset($data['class_id']) && is_numeric($data['class_id']) ? (int) $data['class_id'] : null;

        // Stage ownership is an administrative responsibility, not class
        // membership. A Stage Admin must never be created inside a class:
        // otherwise they surface in that class's servant/member lists and need
        // a class to reach a dashboard they already own through stage_id.
        if ($role === UserRole::StageAdmin->value && $classId !== null) {
            throw ValidationException::withMessages([
                'class_id' => [__('user.stage_admin_no_class')],
            ]);
        }

        if ($role !== UserRole::StageAdmin->value && $stageId === null && $classId !== null) {
            $stageId = $this->stageForClass($classId);
        }

        if ($role === UserRole::StageAdmin->value && $stageId === null) {
            throw ValidationException::withMessages(['stage_id' => ['A stage is required for stage admins.']]);
        }

        $data['created_by'] = $authUserId;
        $data['church_id'] = $this->resolveChurchId($data, $authUser);
        $data['application_status'] = 'approved';
        $data['is_active'] = $data['is_active'] ?? true;
        $data['scope'] = $this->deriveScopeValue($role, $stageId);

        $user = $this->userProvisioning->create([
            'name' => $data['name'] ?? '',
            'email' => $email,
            'password' => $data['password'],
            'role' => $role,
            'class_id' => $data['class_id'] ?? null,
            'stage_id' => $stageId,
            'scope' => $this->deriveScopeValue($role, $stageId),
            'phone' => $data['phone'] ?? null,
            'address' => $data['address'] ?? null,
            'birthday' => $data['birthday'] ?? null,
            'member_id' => $data['member_id'] ?? null,
            'member_address' => $data['member_address'] ?? null,
            'church_id' => $data['church_id'],
            'is_active' => $data['is_active'],
            'application_status' => 'approved',
            'created_by' => $authUserId,
            'attendance_qr_token' => User::generateAttendanceQrToken(),
        ], ProvisioningChannel::AdminCreated);

        return [
            'message' => 'User created successfully.',
            'data' => new UserResource($user->load(['classe.stage', 'stage', 'servant', 'church'])),
        ];
    }

    /** @param array<string, mixed> $data */
    /** @return array<string, mixed>|null */
    public function update(int $id, array $data, int $authUserId): ?array
    {
        /** @var User|null $user */
        $user = $this->userRepository->findById($id);

        if (! $user) {
            return null;
        }

        /** @var User|null $authUser */
        $authUser = User::find($authUserId);
        if ($authUser === null) {
            throw ValidationException::withMessages(['user' => ['Forbidden.']]);
        }

        // Defense-in-depth for the controller's P0 escalation guards:
        // privileged-role changes and password resets are church-admin tier
        // only, and admin-tier targets are immutable to lower-tier callers.
        if (! $authUser->isPlatformAdmin()) {
            // Privileged role changes: only admin can change privileged roles
            if (($user->isAdmin() || $user->isPlatformAdmin()) && ! $authUser->isAdmin()) {
                throw ValidationException::withMessages(['user' => ['Forbidden.']]);
            }

            // Assistant types cannot change privileged roles
            if (
                ($user->isAssistantGeneralSecretary() || $user->isAssistantStageAdmin() || $user->isLegacyAssistantAdmin())
                && ! $authUser->isAdmin()
            ) {
                throw ValidationException::withMessages(['user' => ['Forbidden.']]);
            }

            if (array_key_exists('role', $data) && ! $authUser->isAdmin()) {
                $requestedRoleValue = is_string($data['role']) ? $data['role'] : null;
                $currentRoleValue = $user->role?->value;
                if (
                    in_array($requestedRoleValue, $this->privilegedRoleValues(), true)
                    || in_array($currentRoleValue, $this->privilegedRoleValues(), true)
                ) {
                    throw ValidationException::withMessages(['role' => ['Forbidden.']]);
                }
            }

            if (array_key_exists('password', $data) && ! $authUser->isAdmin()) {
                throw ValidationException::withMessages(['password' => ['Forbidden.']]);
            }
        }

        if (isset($data['password'])) {
            /** @var string $password */
            $password = $data['password'];
            $data['password'] = Hash::make($password);
        }

        /** @var string|null $currentRole */
        $currentRole = $user->role->value;
        /** @var string|null $targetRole */
        $targetRole = isset($data['role']) && is_string($data['role']) ? $data['role'] : $currentRole;

        // A role is written only through RoleAssignmentService, which owns the
        // authority matrix, placement derivation, last-General-Secretary guard
        // and `role_changed` audit record. `$data['role']` is removed from the
        // repository payload below so no other column writer can race it.
        $roleChanged = $targetRole !== null && $targetRole !== $currentRole;
        $securitySensitiveChange = $roleChanged
            || array_key_exists('password', $data)
            || array_key_exists('is_active', $data)
            || array_key_exists('email', $data);

        // Same invariant as create(): an administrative role cannot hold a
        // class membership. The explicit 422 makes the ignored input visible
        // instead of silently storing an invalid pair.
        if (in_array($targetRole, [UserRole::StageAdmin->value, UserRole::StageSecretary->value], true)
            && array_key_exists('class_id', $data)
            && $data['class_id'] !== null) {
            throw ValidationException::withMessages([
                'class_id' => [__('user.stage_admin_no_class')],
            ]);
        }

        // Defense in depth for the class ownership boundary. The target Class is
        // resolved from the database and its owning Church derived from the
        // persisted relationship — never from a client-supplied church_id and
        // never from the stored `scope` column. Mirrors create().
        if (array_key_exists('class_id', $data) && isset($data['class_id']) && is_numeric($data['class_id'])) {
            /** @var int $targetClassId */
            $targetClassId = (int) $data['class_id'];
            /** @var Classe|null $targetClass */
            $targetClass = Classe::query()->find($targetClassId);

            if ($targetClass === null || ! $this->scopeResolver->canAccessClass($authUser, $targetClass)) {
                throw ValidationException::withMessages(['class_id' => ['The selected class is outside your authority.']]);
            }
        }

        // Defense in depth for the stage ownership boundary (mirrors the
        // controller's stageWithinScope() and the class check below): a
        // client-supplied stage_id can never move a user into a stage the
        // acting principal does not control — sibling stages and foreign
        // churches are refused here even if a future caller skips the
        // controller guard.
        if (array_key_exists('stage_id', $data) && isset($data['stage_id']) && is_numeric($data['stage_id'])) {
            /** @var int $requestedStageId */
            $requestedStageId = (int) $data['stage_id'];
            /** @var Stage|null $requestedStage */
            $requestedStage = Stage::query()->find($requestedStageId);

            if ($requestedStage === null || ! $this->scopeResolver->canAccessStage($authUser, $requestedStage)) {
                throw ValidationException::withMessages(['stage_id' => ['The selected stage is outside your authority.']]);
            }
        }

        if (array_key_exists('stage_id', $data) || $targetRole !== $currentRole || array_key_exists('class_id', $data)) {
            /** @var int|null $stageId */
            $stageId = array_key_exists('stage_id', $data)
                ? (isset($data['stage_id']) && is_numeric($data['stage_id']) ? (int) $data['stage_id'] : null)
                : (in_array($targetRole, [UserRole::StageAdmin->value, UserRole::StageSecretary->value], true) && ! in_array($currentRole, [UserRole::StageAdmin->value, UserRole::StageSecretary->value], true)
                    ? null
                    : ($user->stage_id !== null ? (int) $user->stage_id : null));

            if (! in_array($targetRole, [UserRole::StageAdmin->value, UserRole::StageSecretary->value], true) && $stageId === null && array_key_exists('class_id', $data)) {
                /** @var int|null $targetClassId */
                $targetClassId = isset($data['class_id']) && is_numeric($data['class_id']) ? (int) $data['class_id'] : null;
                $stageId = $this->stageForClass($targetClassId);
            }

            if (in_array($targetRole, [UserRole::StageAdmin->value, UserRole::StageSecretary->value], true) && $stageId === null) {
                throw ValidationException::withMessages(['stage_id' => ['A stage is required for stage admins.']]);
            }

            $data['stage_id'] = $stageId;
            $data['scope'] = $this->deriveScopeValue($targetRole ?? UserRole::Member->value, $stageId);
        }

        /** @var array<string, mixed> $updateData */
        $updateData = $data;

        // The role is never written through the generic repository path.
        if ($roleChanged) {
            unset($updateData['role'], $updateData['scope']);
        }

        DB::transaction(function () use ($id, $updateData, $targetRole, $user, $authUser, $roleChanged): void {
            if ($roleChanged) {
                $newRole = UserRole::from((string) $targetRole);

                $this->roleAssignment->assign(
                    target: $user,
                    newRole: $newRole,
                    reason: RoleChangeReason::forTransition($user->role, $newRole),
                    actor: $authUser,
                    placement: [
                        'stage_id' => isset($updateData['stage_id']) && is_numeric($updateData['stage_id']) ? (int) $updateData['stage_id'] : null,
                        'class_id' => isset($updateData['class_id']) && is_numeric($updateData['class_id'])
                            ? (int) $updateData['class_id']
                            : ($user->class_id !== null ? (int) $user->class_id : null),
                    ],
                );
            }

            if ($updateData !== []) {
                $this->userRepository->update($id, $updateData);
            }

            // A role change into the administrative tier must not leave the
            // user attached to a class through any of the three legacy paths.
            // `assign()` already normalizes on the transition itself; this also
            // covers edits that keep an administrative role.
            if (in_array($targetRole, [
                UserRole::StageAdmin->value,
                UserRole::StageSecretary->value,
                UserRole::Admin->value,
                UserRole::AssistantGeneralSecretary->value,
                UserRole::AssistantStageAdmin->value,
                UserRole::AssistantAdmin->value,
            ], true)) {
                $user->refresh();
                $this->classMembershipNormalizer->normalize($user);
            }
        });
        $this->cacheService->invalidateUserAuth($id);
        if ($securitySensitiveChange) {
            $this->authTokenService->revokeAllForUser($id, 'security_change');
        }
        $user->refresh();

        return [
            'message' => 'User updated successfully.',
            'data' => new UserResource($user->load(['classe.stage', 'stage', 'servant', 'church'])),
        ];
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

    public function delete(int $id): bool
    {
        /** @var User|null $user */
        $user = $this->userRepository->findById($id);

        if (! $user) {
            return false;
        }

        $this->authTokenService->revokeAllForUser($id, 'user_deleted');
        $deleted = $this->userRepository->delete($id);
        if ($deleted) {
            $this->cacheService->invalidateUserAuth($id);
        }

        return $deleted;
    }

    /** @return array<string, mixed> */
    public function servants(int $churchId): array
    {
        $servants = $this->userRepository->getServantsByChurch($churchId);

        return [
            'data' => UserResource::collection($servants),
        ];
    }

    /** @return array<string, mixed> */
    public function getMembers(int $servantId, ?int $classYearId = null): array
    {
        $members = $this->userRepository->getMembersByServant($servantId);

        return [
            'data' => UserResource::collection($members),
        ];
    }

    /** @return array<string, mixed> */
    public function promote(int $userId, int $authUserId, string $newRole, ?int $stageId = null): array
    {
        /** @var User|null $user */
        $user = $this->userRepository->findById($userId);

        if (! $user) {
            throw ValidationException::withMessages(['user' => ['User not found.']]);
        }

        /** @var User|null $authUser */
        $authUser = User::find($authUserId);
        if ($authUser !== null && ! $this->scopeResolver->canAccessUser($authUser, $user)) {
            throw ValidationException::withMessages(['user' => ['Forbidden.']]);
        }

        // Check if the new role is an assistant type and validate principal assignment
        $newRoleEnum = UserRole::from($newRole);

        if ($newRoleEnum->isAssistantGeneralSecretary()) {
            // Promoting to Assistant General Secretary requires the actor to be
            // a General Secretary (Admin), and the assignment must be to the
            // actor's church. The placement will be derived (stage_id = null,
            // church_id from actor).
            if ($authUser === null || ! $authUser->isAdmin()) {
                throw ValidationException::withMessages(['role' => ['Forbidden.']]);
            }
            // Note: Assistant General Secretary assignment is handled through
            // the assistant assignment model, not through role change alone.
            // This promotion sets the role but the assignment must be created
            // separately via the assistant management API.
        }

        if ($newRoleEnum->isAssistantStageAdmin()) {
            // Promoting to Assistant Stage Admin requires the actor to be
            // a Stage Admin, and a stage must be provided.
            if ($authUser === null || (! $authUser->isStageAdmin() && ! $authUser->isAdmin())) {
                throw ValidationException::withMessages(['role' => ['Forbidden.']]);
            }
            if ($stageId === null) {
                throw ValidationException::withMessages(['stage_id' => ['A stage is required for stage admins.']]);
            }
        }

        // Placement is derived once, here, and handed to the role authority.
        // The explicit stage for stage leadership was already validated against
        // the actor's scope by the controller; church roles have no stage;
        // members lose it; servants inherit their class's stage.
        $placement = match ($newRole) {
            UserRole::StageAdmin->value,
            UserRole::StageSecretary->value => ['stage_id' => $stageId, 'class_id' => null],
            UserRole::Admin->value,
            UserRole::AssistantGeneralSecretary->value => ['stage_id' => null, 'class_id' => null],
            UserRole::AssistantStageAdmin->value => ['stage_id' => $stageId, 'class_id' => null],
            UserRole::Member->value => [
                'stage_id' => null,
                'class_id' => $user->class_id !== null ? (int) $user->class_id : null,
            ],
            default => [
                'stage_id' => $this->stageForClass($user->class_id) ?? ($user->stage_id !== null ? (int) $user->stage_id : null),
                'class_id' => $user->class_id !== null ? (int) $user->class_id : null,
            ],
        };

        $this->roleAssignment->assign(
            target: $user,
            newRole: $newRoleEnum,
            reason: RoleChangeReason::forTransition($user->role, $newRoleEnum),
            actor: $authUser,
            placement: $placement,
        );

        $user->refresh();

        return [
            'message' => 'User promoted successfully.',
            'data' => new UserResource($user->load(['classe.stage', 'stage', 'servant', 'church'])),
        ];
    }

    /** @return array<string, mixed> */
    public function demoteFromAdmin(int $userId, int $authUserId, string $newRole = 'member'): array
    {
        /** @var User|null $user */
        $user = $this->userRepository->findById($userId);

        if (! $user) {
            throw ValidationException::withMessages(['user' => ['User not found.']]);
        }

        /** @var User|null $authUser */
        $authUser = User::find($authUserId);
        if ($authUser === null) {
            throw ValidationException::withMessages(['user' => ['Forbidden.']]);
        }

        if (! $this->scopeResolver->canAccessUser($authUser, $user)) {
            throw ValidationException::withMessages(['user' => ['Forbidden.']]);
        }

        $newRoleEnum = UserRole::from($newRole);

        // Respect the same stage semantics: members lose stage/scope,
        // servants inherit their class's stage (falling back to their current
        // one). The role write itself belongs to RoleAssignmentService, which
        // also refuses to strip a church of its last General Secretary.
        $placement = [
            'stage_id' => $newRole === UserRole::Member->value
                ? null
                : ($this->stageForClass($user->class_id) ?? ($user->stage_id !== null ? (int) $user->stage_id : null)),
            'class_id' => $user->class_id !== null ? (int) $user->class_id : null,
        ];

        $this->roleAssignment->assign(
            target: $user,
            newRole: $newRoleEnum,
            reason: RoleChangeReason::forTransition($user->role, $newRoleEnum),
            actor: $authUser,
            placement: $placement,
        );

        return ['message' => 'User demoted from admin successfully.'];
    }

    /** @return array<string, mixed> */
    public function getAttendanceHistory(int $userId, int $perPage = 15): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->attendanceService->getAttendanceHistory($userId, $perPage);

        return $result;
    }

    /** @return array<string, mixed> */
    public function getAvailablePermissions(int $userId): array
    {
        /** @var User|null $user */
        $user = $this->userRepository->findById($userId);

        if (! $user) {
            throw ValidationException::withMessages(['user' => ['User not found.']]);
        }

        return [
            'data' => $user->getAvailablePermissions(),
        ];
    }

    /** @param array<string, mixed> $permissions */
    /** @return array<string, mixed> */
    public function updatePermissions(int $userId, array $permissions, int $authUserId): array
    {
        /** @var User|null $user */
        $user = $this->userRepository->findById($userId);

        if (! $user) {
            throw ValidationException::withMessages(['user' => ['User not found.']]);
        }

        /** @var User|null $authUser */
        $authUser = User::find($authUserId);
        if ($authUser !== null && ! $this->scopeResolver->canAccessUser($authUser, $user)) {
            throw ValidationException::withMessages(['user' => ['Forbidden.']]);
        }
        // Check if user is an admin or assistant type - only admin can be updated by admin
        if ($user->isAdmin() && $authUser?->isAdmin() !== true) {
            throw ValidationException::withMessages(['user' => ['Forbidden.']]);
        }
        // Assistant types cannot have their permissions updated by non-admin actors
        if (
            ($user->isAssistantGeneralSecretary() || $user->isAssistantStageAdmin() || $user->isLegacyAssistantAdmin())
            && $authUser?->isAdmin() !== true
        ) {
            throw ValidationException::withMessages(['user' => ['Forbidden.']]);
        }

        /** @var array<int, string> $permissionList */
        $permissionList = $permissions;
        $user->syncPermissions($permissionList);
        $this->authTokenService->revokeAllForUser((int) $user->id, 'permissions_changed');

        return ['message' => 'Permissions updated successfully.'];
    }

    /** @return array<string, mixed> */
    public function regenerateAttendanceToken(int $userId): array
    {
        /** @var User|null $user */
        $user = $this->userRepository->findById($userId);

        if (! $user) {
            throw ValidationException::withMessages(['user' => ['User not found.']]);
        }

        $user->forceFill([
            'attendance_qr_token' => User::generateAttendanceQrToken(),
        ])->saveQuietly();

        return ['message' => 'Attendance QR token regenerated successfully.'];
    }

    /**
     * @param  array<int, int>  $userIds
     * @param  array<string>  $permissions
     * @return array<string, mixed>
     */
    public function bulkUpdatePermissions(array $userIds, array $permissions, int $authUserId): array
    {
        /** @var Collection<int, User> $users */
        $users = $this->userRepository->findByIds($userIds);

        /** @var User|null $authUser */
        $authUser = User::find($authUserId);

        $permissionList = array_values(array_filter($permissions, 'is_string'));

        $updated = DB::transaction(function () use ($users, $authUser, $permissionList): int {
            foreach ($users as $user) {
                if ($authUser !== null && ! $this->scopeResolver->canAccessUser($authUser, $user)) {
                    throw ValidationException::withMessages(['user' => ['Forbidden.']]);
                }
                if ($user->isAdmin() && $authUser?->isAdmin() !== true) {
                    throw ValidationException::withMessages(['user' => ['Forbidden.']]);
                }
                // Assistant types cannot have permissions updated by non-admin actors
                if (
                    ($user->isAssistantGeneralSecretary() || $user->isAssistantStageAdmin() || $user->isLegacyAssistantAdmin())
                    && $authUser?->isAdmin() !== true
                ) {
                    throw ValidationException::withMessages(['user' => ['Forbidden.']]);
                }
                $user->syncPermissions($permissionList);
            }

            return $users->count();
        });

        foreach ($users as $user) {
            $this->authTokenService->revokeAllForUser((int) $user->id, 'permissions_changed');
        }

        return ['message' => 'Permissions updated successfully for '.$updated.' users.'];
    }

    /** @param array<string, mixed> $data */
    private function resolveChurchId(array $data, ?User $authUser): ?int
    {
        if ($authUser !== null) {
            return $authUser->church_id;
        }

        $fallback = $data['church_id'] ?? null;

        return is_int($fallback) ? $fallback : null;
    }

    private function stageForClass(?int $classId): ?int
    {
        if ($classId === null) {
            return null;
        }

        $stageValue = Classe::query()->where('id', $classId)->value('stage_id');

        return is_numeric($stageValue) ? (int) $stageValue : null;
    }

    /**
     * Derive the org scope a role should be stored with.
     */
    private function deriveScopeValue(string $role, ?int $stageId): UserScope
    {
        // Single source of truth: the role enum owns the widest scope a role
        // may act with. Assistant roles resolve to Self here; their real scope
        // comes only from an active assistant assignment and is never read
        // from this denormalized annotation.
        return UserRole::tryFrom($role)?->defaultScope() ?? UserScope::Self;
    }
}
