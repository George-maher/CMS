<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\AuditServiceInterface;
use App\Contracts\ScopeResolverInterface;
use App\Enums\PermissionKey;
use App\Enums\RoleChangeReason;
use App\Enums\UserRole;
use App\Exceptions\RoleChangeDeniedException;
use App\Models\AssistantAssignment;
use App\Models\Classe;
use App\Models\Permission;
use App\Models\Scopes\ChurchScope;
use App\Models\Scopes\UserTenantScope;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The single authority for writing `users.role`.
 *
 * Every mutation now goes through `assign()` or is gated by `assertProvisioningRole()`:
 *
 *   - one explicit authority matrix (who may grant which role);
 *   - self role changes are refused, except the single allow-listed
 *     `member -> servant` invite onboarding;
 *   - `platform_admin` is never assignable through an API and never mutable
 *     by a church-level actor;
 *   - a church can never lose its last active General Secretary;
 *   - placement (stage/class/scope) is derived in exactly one place;
 *   - every accepted change writes an explicit `role_changed` audit record.
 *
 * Refusals throw a typed RoleChangeDeniedException. Because refusals usually
 * happen inside a caller's transaction, the denial is logged (which survives a
 * rollback) rather than written to `audit_logs` (which would be rolled back).
 */
final class RoleAssignmentService
{
    public function __construct(
        private readonly ScopeResolverInterface $scopeResolver,
        private readonly ClassMembershipNormalizer $classMembershipNormalizer,
        private readonly CacheService $cacheService,
        private readonly AuditServiceInterface $auditService,
        private readonly AuthTokenService $authTokenService,
    ) {}

    /**
     * Roles an actor may grant through an explicit role-management action.
     *
     * The General Secretary tier is church-wide, but the legacy
     * `assistant_admin` value is deliberately absent: it grants nothing and
     * must not be mintable again. The two new assistant roles are only
     * grantable together with an explicit assignment (validated in
     * `assertAssistantDelegation()`).
     *
     * @return array<int, UserRole>
     */
    private function grantableRoles(User $actor): array
    {
        if ($actor->isPlatformAdmin() || $actor->isAdmin() || $actor->isActiveAssistantGeneralSecretary()) {
            return [
                UserRole::Admin,
                UserRole::AssistantGeneralSecretary,
                UserRole::AssistantStageAdmin,
                UserRole::StageAdmin,
                UserRole::StageSecretary,
                UserRole::Servant,
                UserRole::Member,
            ];
        }

        if ($actor->isStageAdmin()) {
            // A stage actor can only move people inside its own stage/class;
            // `canAccessUser()` below is what enforces that boundary. A Stage
            // Admin may appoint its own Assistant Stage Admin — the delegation
            // is validated against the principal in
            // `assertAssistantDelegation()`.
            return [UserRole::AssistantStageAdmin, UserRole::Servant, UserRole::Member];
        }

        return [];
    }

    /**
     * Refuse a role assignment that the actor is not allowed to perform.
     *
     * @throws RoleChangeDeniedException
     */
    public function assertCanAssign(
        ?User $actor,
        User $target,
        UserRole $newRole,
        RoleChangeReason $reason,
    ): void {
        if ($newRole === UserRole::PlatformAdmin || $target->role === UserRole::PlatformAdmin) {
            $this->deny(RoleChangeDeniedException::platformAdminImmutable(), $actor, $target, $newRole, $reason);
        }

        if ($actor === null) {
            $this->deny(RoleChangeDeniedException::notAuthorized(), $actor, $target, $newRole, $reason);
        }

        if ($actor->is($target)) {
            // The one self-service transition that exists: a member redeeming
            // a servant invitation. It can only increase authority by one step
            // and can never grant stage or church leadership.
            $isAllowedInviteOnboarding = $reason === RoleChangeReason::InviteAcceptance
                && $target->role === UserRole::Member
                && $newRole === UserRole::Servant;

            if (! $isAllowedInviteOnboarding) {
                $this->deny(RoleChangeDeniedException::selfChange(), $actor, $target, $newRole, $reason);
            }

            return;
        }

        if ($reason === RoleChangeReason::InviteAcceptance) {
            // Invitation redemption is a self-service flow. A third party (or
            // a caller that was not authenticated as the invitee) must never
            // ride it to change someone else's role.
            $this->deny(RoleChangeDeniedException::notAuthorized(), $actor, $target, $newRole, $reason);
        }

        // An assistant delegation is never created by a bare role change: it
        // needs a principal (and a stage for the stage-level type). The
        // placement is validated in `assign()`, which is the only caller that
        // receives it.

        if (! in_array($newRole, $this->grantableRoles($actor), true)) {
            $this->deny(RoleChangeDeniedException::notAuthorized(), $actor, $target, $newRole, $reason);
        }

        if (! $actor->isPlatformAdmin()) {
            $actorChurchId = $actor->church_id;
            if ($actorChurchId !== null && (int) $actorChurchId !== (int) $target->church_id) {
                $this->deny(RoleChangeDeniedException::notAuthorized(), $actor, $target, $newRole, $reason);
            }

            if (! $this->scopeResolver->canAccessUser($actor, $target)) {
                $this->deny(RoleChangeDeniedException::notAuthorized(), $actor, $target, $newRole, $reason);
            }
        }

        $this->assertNotLastGeneralSecretary($target, $newRole, $actor, $reason);
    }

    /**
     * Roles an actor may grant while provisioning a brand-new account.
     *
     * Provisioning is narrower than explicit assignment: an invitation may
     * onboard a stage leader, a servant or a member, but it must never mint a
     * peer church administrator or an assistant. Assistants are appointed
     * explicitly against a principal, never through an invitation.
     *
     * @return array<int, UserRole>
     */
    private function provisionableRoles(User $actor): array
    {
        if ($actor->isPlatformAdmin()) {
            return [
                UserRole::Admin,
                UserRole::StageAdmin,
                UserRole::StageSecretary,
                UserRole::Servant,
                UserRole::Member,
            ];
        }

        if ($actor->isAdmin() || $actor->isActiveAssistantGeneralSecretary()) {
            return [
                UserRole::StageAdmin,
                UserRole::StageSecretary,
                UserRole::Servant,
                UserRole::Member,
            ];
        }

        if ($actor->isStageAdmin()) {
            // Stage leadership may onboard ordinary accounts inside its own
            // stage (a Stage Admin's class-bound servant invite is an existing,
            // supported flow). It may never mint a peer Stage Admin.
            return [UserRole::Servant, UserRole::Member];
        }

        if ($actor->role === UserRole::Servant) {
            return [UserRole::Member];
        }

        return [];
    }

    /**
     * Gate a role that is being granted while a new account is provisioned.
     *
     * Creation paths (invite registration, membership approval) do not change
     * an existing role, so they do not call `assign()`. They must still prove
     * that the actor may grant that role; the invite/application only proves
     * the intended role, not the actor's authority.
     *
     * @throws RoleChangeDeniedException
     */
    public function assertProvisioningRole(User $actor, UserRole $role): void
    {
        if ($role === UserRole::PlatformAdmin) {
            throw RoleChangeDeniedException::platformAdminImmutable();
        }

        if ($role->isAssistant()) {
            // Assistants are appointed against a principal, never minted by an
            // invitation or a membership approval.
            throw RoleChangeDeniedException::notAuthorized();
        }

        if (! in_array($role, $this->provisionableRoles($actor), true)) {
            throw RoleChangeDeniedException::notAuthorized();
        }
    }

    /**
     * Apply a role transition and its placement atomically.
     *
     * @param  array{stage_id?: int|null, class_id?: int|null, servant_id?: int|null, invite_id?: int|null, principal_user_id?: int|null, delegated_permissions?: array<int, string>|null}  $placement
     *
     * @throws RoleChangeDeniedException
     */
    public function assign(
        User $target,
        UserRole $newRole,
        RoleChangeReason $reason,
        ?User $actor,
        array $placement = [],
    ): User {
        $this->assertCanAssign($actor, $target, $newRole, $reason);

        if ($newRole->isAssistant()) {
            $this->assertAssistantDelegation($actor, $target, $newRole, $placement);
        }

        $userId = (int) $target->id;

        $updated = DB::transaction(function () use ($newRole, $reason, $actor, $placement, $userId): User {
            /** @var User|null $locked */
            $locked = User::withoutGlobalScope(UserTenantScope::class)
                ->whereKey($userId)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw (new ModelNotFoundException)->setModel(User::class, [$userId]);
            }

            // Re-check authority on the locked row: the actor's scope and the
            // target's current role must hold at write time, not at the time
            // the caller read them.
            $this->assertCanAssign($actor, $locked, $newRole, $reason);

            if ($newRole->isAssistant()) {
                $this->assertAssistantDelegation($actor, $locked, $newRole, $placement);
            }

            $previousRole = $locked->role;
            $attributes = $this->placementAttributes($locked, $newRole, $placement);

            $oldValues = [
                'role' => $locked->role->value,
                'scope' => $locked->scope?->value,
                'stage_id' => $locked->stage_id,
                'class_id' => $locked->class_id,
                'invite_id' => $locked->invite_id,
            ];

            $locked->forceFill($attributes);

            // Revoke delegations the new role can no longer hold *before* the
            // user row is written: a database trigger rejects a role/church
            // change while an active assignment still references the user.
            $this->revokeInvalidatedAssignments($locked, $previousRole, $newRole, $actor);

            if (! $locked->isDirty() && ! $newRole->isAssistant()) {
                return $locked;
            }

            if ($locked->isDirty()) {
                $locked->save();

                if ($newRole->isStageLeadership() || $newRole->isGeneralSecretary()) {
                    // Entering leadership severs every legacy class link so the
                    // user cannot surface in a class member/servant list.
                    $this->classMembershipNormalizer->normalize($locked);
                }
            }

            if ($newRole->isAssistant()) {
                $this->upsertAssistantAssignment($locked, $newRole, $actor, $placement);
            }

            $changed = $locked->getChanges();

            $this->auditService->log(
                action: 'role_changed',
                resourceType: User::class,
                resourceId: $userId,
                oldValues: $oldValues,
                newValues: [
                    'role' => $newRole->value,
                    'scope' => $newRole->defaultScope()->value,
                    'stage_id' => $locked->stage_id,
                    'class_id' => $locked->class_id,
                    'reason' => $reason->value,
                    'reason_label' => $reason->label(),
                    'actor_id' => $actor?->id,
                    'changed' => array_keys($changed),
                ],
                userId: $actor?->id,
                churchId: $locked->church_id !== null ? (int) $locked->church_id : null,
            );

            return $locked;
        });

        $this->cacheService->invalidateUserAuth($userId);
        $this->authTokenService->revokeAllForUser($userId, 'role_changed');

        return $updated->refresh();
    }

    /**
     * Prove that an assistant role is granted together with a valid delegation.
     *
     * This is what makes `assistant_general_secretary` / `assistant_stage_admin`
     * different from the retired `assistant_admin` value: the role never exists
     * without a principal, a tenant and (for the stage-level type) a stage.
     *
     * @param  array{stage_id?: int|null, class_id?: int|null, principal_user_id?: int|null, delegated_permissions?: array<int, string>|null}  $placement
     *
     * @throws RoleChangeDeniedException
     */
    private function assertAssistantDelegation(?User $actor, User $target, UserRole $newRole, array $placement): void
    {
        if (! $newRole->isAssistant()) {
            return;
        }

        // The retired value can never be minted again; assistants are the only
        // roles that carry a delegation.
        if ($newRole === UserRole::AssistantAdmin) {
            throw RoleChangeDeniedException::notAuthorized();
        }

        if ($target->church_id === null) {
            throw RoleChangeDeniedException::placementInvalid();
        }

        $principalId = $placement['principal_user_id'] ?? null;
        if (! is_numeric($principalId)) {
            throw RoleChangeDeniedException::placementInvalid();
        }

        /** @var User|null $principal */
        $principal = User::withoutGlobalScopes()->find((int) $principalId);
        if ($principal === null) {
            throw RoleChangeDeniedException::placementInvalid();
        }

        if ((int) $principal->church_id !== (int) $target->church_id) {
            throw RoleChangeDeniedException::notAuthorized();
        }

        // An assistant can never appoint itself.
        if ((int) $principal->id === (int) $target->id) {
            throw RoleChangeDeniedException::placementInvalid();
        }

        $expectedPrincipalRole = $newRole === UserRole::AssistantGeneralSecretary
            ? UserRole::Admin
            : UserRole::StageAdmin;

        if ($principal->role !== $expectedPrincipalRole) {
            throw RoleChangeDeniedException::placementInvalid();
        }

        // Only the principal itself may appoint its assistant. A church Admin
        // may appoint on a principal's behalf; a Platform Admin may always.
        if ($actor !== null && ! $actor->isPlatformAdmin() && (int) $actor->id !== (int) $principal->id) {
            $isSameChurchAdmin = $actor->isAdmin()
                && (int) $actor->church_id === (int) $target->church_id;

            if (! $isSameChurchAdmin) {
                throw RoleChangeDeniedException::notAuthorized();
            }
        }

        if ($newRole === UserRole::AssistantStageAdmin) {
            $stageId = $placement['stage_id'] ?? null;
            if (! is_numeric($stageId)) {
                throw RoleChangeDeniedException::stageRequired();
            }

            // The assistant stage admin is bound to the principal's own stage.
            if ((int) $stageId !== (int) $principal->stage_id) {
                throw RoleChangeDeniedException::placementInvalid();
            }

            /** @var Stage|null $stage */
            $stage = Stage::withoutGlobalScopes()->find((int) $stageId);
            if ($stage === null || (int) $stage->church_id !== (int) $target->church_id) {
                throw RoleChangeDeniedException::placementInvalid();
            }
        } elseif (($placement['stage_id'] ?? null) !== null) {
            // The church-wide assistant type cannot hold a stage.
            throw RoleChangeDeniedException::placementInvalid();
        }

        $this->assertDelegatedPermissions($principal, $newRole, $placement['delegated_permissions'] ?? []);
    }

    /**
     * @param  array<int, string>|null  $delegated
     *
     * @throws RoleChangeDeniedException
     */
    private function assertDelegatedPermissions(User $principal, UserRole $newRole, mixed $delegated): void
    {
        if ($delegated === null) {
            return;
        }

        if (! is_array($delegated)) {
            throw RoleChangeDeniedException::placementInvalid();
        }

        $ceiling = Permission::delegablePermissionKeys($newRole);

        foreach ($delegated as $key) {
            if (! is_string($key) || PermissionKey::tryFrom($key) === null) {
                throw RoleChangeDeniedException::placementInvalid();
            }

            if (! in_array($key, $ceiling, true)) {
                throw RoleChangeDeniedException::placementInvalid();
            }

            // The assistant can never exceed the principal that appointed it.
            if (! Permission::userHasPermission($principal, $key)) {
                throw RoleChangeDeniedException::placementInvalid();
            }
        }
    }

    /**
     * Write the delegation row atomically with the role change.
     *
     * @param  array{stage_id?: int|null, principal_user_id?: int|null, delegated_permissions?: array<int, string>|null}  $placement
     */
    private function upsertAssistantAssignment(User $assistant, UserRole $role, ?User $actor, array $placement): void
    {
        $principalId = $placement['principal_user_id'] ?? null;
        $stageId = $role === UserRole::AssistantStageAdmin ? ($placement['stage_id'] ?? null) : null;

        if (! is_numeric($principalId)) {
            throw RoleChangeDeniedException::placementInvalid();
        }

        if ($role === UserRole::AssistantStageAdmin && ! is_numeric($stageId)) {
            throw RoleChangeDeniedException::stageRequired();
        }

        $delegated = $placement['delegated_permissions'] ?? [];
        $delegated = is_array($delegated)
            ? array_values(array_unique(array_filter($delegated, static fn (mixed $key): bool => is_string($key))))
            : [];

        $existing = AssistantAssignment::query()
            ->where('assistant_user_id', $assistant->id)
            ->where('assistant_type', $role->value)
            ->where('assignment_status', 'active')
            ->first();

        $attributes = [
            'principal_user_id' => (int) $principalId,
            'assistant_type' => $role->value,
            'church_id' => (int) $assistant->church_id,
            'stage_id' => $stageId !== null ? (int) $stageId : null,
            'delegated_permissions' => $delegated,
            'assigned_by' => $actor?->id,
        ];

        if ($existing !== null) {
            $existing->fill($attributes)->save();

            return;
        }

        AssistantAssignment::create($attributes + [
            'assistant_user_id' => $assistant->id,
            'assignment_status' => 'active',
        ]);
    }

    /**
     * Revoke delegations that the new role can no longer hold.
     *
     * Runs before the `users` row is updated because
     * `users_guard_active_assignments_trg` refuses a role/church change while
     * an active assignment still points at the user.
     */
    private function revokeInvalidatedAssignments(User $user, UserRole $previousRole, UserRole $newRole, ?User $actor): void
    {
        if ($previousRole === $newRole) {
            return;
        }

        $now = now();
        $revocation = [
            'assignment_status' => 'revoked',
            'revoked_at' => $now,
            'revoked_by' => $actor?->id,
        ];

        // As assistant: any delegation that does not match the new role.
        $asAssistant = AssistantAssignment::query()
            ->where('assistant_user_id', $user->id)
            ->where('assignment_status', 'active');

        if ($newRole->isAssistant()) {
            $asAssistant->where('assistant_type', '!=', $newRole->value);
        }

        $asAssistant->update($revocation);

        // As principal: losing the principal role invalidates every delegation
        // the user handed out.
        if (! $this->canBePrincipal($newRole)) {
            AssistantAssignment::query()
                ->where('principal_user_id', $user->id)
                ->where('assignment_status', 'active')
                ->update($revocation);
        }
    }

    private function canBePrincipal(UserRole $role): bool
    {
        return $role === UserRole::Admin || $role === UserRole::StageAdmin;
    }

    /**
     * Build the persisted attribute set for a role transition.
     *
     * Placement is validated against the target's own tenant: a class or stage
     * from another church (or a stage that does not own the class) is refused
     * instead of silently persisted.
     *
     * @param  array{stage_id?: int|null, class_id?: int|null, servant_id?: int|null, invite_id?: int|null}  $placement
     * @return array<string, mixed>
     *
     * @throws RoleChangeDeniedException
     */
    private function placementAttributes(User $target, UserRole $newRole, array $placement): array
    {
        $stageId = array_key_exists('stage_id', $placement) ? $placement['stage_id'] : null;
        $classId = array_key_exists('class_id', $placement) ? $placement['class_id'] : null;

        if ($classId !== null) {
            /** @var Classe|null $classe */
            $classe = Classe::withoutGlobalScope(ChurchScope::class)->whereKey($classId)->first();

            if ($classe === null
                || (int) $classe->church_id !== (int) $target->church_id
                || ($stageId !== null && (int) $classe->stage_id !== $stageId)) {
                Log::warning('Role placement rejected', [
                    'user_id' => $target->id,
                    'role' => $newRole->value,
                    'stage_id' => $stageId,
                    'class_id' => $classId,
                ]);

                throw RoleChangeDeniedException::placementInvalid();
            }
        }

        if ($newRole->isStageLeadership()) {
            if ($stageId === null) {
                throw RoleChangeDeniedException::stageRequired();
            }

            /** @var Stage|null $stage */
            $stage = Stage::withoutGlobalScope(ChurchScope::class)->whereKey($stageId)->first();

            if ($stage === null || (int) $stage->church_id !== (int) $target->church_id) {
                throw RoleChangeDeniedException::placementInvalid();
            }
        }

        $attributes = [
            'role' => $newRole,
            'scope' => $newRole->defaultScope(),
        ];

        if ($newRole->isStageLeadership()) {
            $attributes['stage_id'] = $stageId;
            $attributes['class_id'] = null;
        } elseif ($newRole->isAssistant()) {
            // An assistant never belongs to a class/servant list; the stage-
            // level type carries the stage it was delegated.
            $attributes['stage_id'] = $newRole === UserRole::AssistantStageAdmin ? $stageId : null;
            $attributes['class_id'] = null;
        } elseif ($newRole->isGeneralSecretary() || $newRole === UserRole::PlatformAdmin) {
            $attributes['stage_id'] = null;
            $attributes['class_id'] = null;
        } else {
            // Servant / member: only change placement the caller explicitly
            // supplied, so a role change never silently moves a member out of
            // their class.
            if (array_key_exists('stage_id', $placement)) {
                $attributes['stage_id'] = $stageId;
            }
            if (array_key_exists('class_id', $placement)) {
                $attributes['class_id'] = $classId;
            }
        }

        if (array_key_exists('servant_id', $placement)) {
            $attributes['servant_id'] = $placement['servant_id'];
        }

        if (array_key_exists('invite_id', $placement)) {
            $attributes['invite_id'] = $placement['invite_id'];
        }

        return $attributes;
    }

    /**
     * A church must always keep at least one active General Secretary;
     * otherwise nobody can administer it any more.
     *
     * @throws RoleChangeDeniedException
     */
    private function assertNotLastGeneralSecretary(
        User $target,
        UserRole $newRole,
        ?User $actor,
        RoleChangeReason $reason,
    ): void {
        if (! $target->role->isGeneralSecretary() || $newRole->isGeneralSecretary()) {
            return;
        }

        if ($target->church_id === null) {
            return;
        }

        $remaining = User::withoutGlobalScope(UserTenantScope::class)
            ->where('church_id', (int) $target->church_id)
            ->whereKeyNot($target->getKey())
            ->where('role', UserRole::Admin->value)
            ->where('is_active', true)
            ->count();

        if ($remaining === 0) {
            $this->deny(RoleChangeDeniedException::lastGeneralSecretary(), $actor, $target, $newRole, $reason);
        }
    }

    /**
     * Log a refusal and throw. Logging (not an audit row) is deliberate: the
     * refusal usually happens inside a caller's transaction, so a database
     * write would be rolled back with it.
     *
     * @throws RoleChangeDeniedException
     */
    private function deny(
        RoleChangeDeniedException $exception,
        ?User $actor,
        User $target,
        UserRole $newRole,
        RoleChangeReason $reason,
    ): never {
        Log::warning('Role change denied', [
            'reason' => $reason->value,
            'actor_id' => $actor?->id,
            'actor_role' => $actor?->role->value,
            'target_id' => $target->id,
            'target_role' => $target->role->value,
            'requested_role' => $newRole->value,
            'church_id' => $target->church_id,
            'code' => $exception->errorCode,
        ]);

        throw $exception;
    }
}
