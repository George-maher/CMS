<?php

namespace App\Services;

use App\Contracts\ScopeResolverInterface;
use App\Enums\UserRole;
use App\Enums\UserScope;
use App\Models\Classe;
use App\Models\Stage;
use App\Models\User;

class ScopeResolver implements ScopeResolverInterface
{
    public function getScope(User $user): UserScope
    {
        $assignment = $user->freshAssistantAssignment();

        if ($assignment !== null) {
            return $assignment->getEffectiveScope();
        }

        // An assistant role without an active assignment is deliberately inert.
        // Falling back to `defaultScope()` would reintroduce the silent grant
        // this architecture removes: an unassigned Assistant General Secretary
        // would otherwise resolve to Church scope.
        if ($user->role->isAssistant()) {
            return UserScope::Self;
        }

        return $user->getScope();
    }

    /**
     * @return array<int, int>
     */
    public function allowedStageIds(User $user): array
    {
        $scope = $this->getScope($user);

        return match ($scope) {
            UserScope::Church => $this->stageIdsForQuery(),
            UserScope::Stage => $this->allowedStageAdminIds($user),
            UserScope::ClassScope => $this->stageIdsOfClasses($this->allowedClassIds($user) ?? []),
            UserScope::Self => $this->stageIdsOfClasses($user->class_id ? [(int) $user->class_id] : []),
        };
    }

    /**
     * @return array<int, int>|null
     */
    public function allowedClassIds(User $user): ?array
    {
        $scope = $this->getScope($user);

        return match ($scope) {
            UserScope::Church => null,
            UserScope::Stage => ($stageId = $this->stageIdForStageScope($user)) !== null
                ? $this->classIdsForStage($stageId)
                : [],
            UserScope::ClassScope => $user->getServantClassIds() ?? [],
            UserScope::Self => $user->class_id ? [(int) $user->class_id] : [],
        };
    }

    public function canAccessStage(User $user, Stage $stage): bool
    {
        if ($user->isPlatformAdmin()) {
            return true;
        }

        if ($user->church_id !== $stage->church_id) {
            return false;
        }

        return in_array((int) $stage->id, $this->allowedStageIds($user), true);
    }

    public function canAccessClass(User $user, Classe $classe): bool
    {
        if ($user->isPlatformAdmin()) {
            return true;
        }

        $allowed = $this->allowedClassIds($user);

        if ($allowed === null) {
            return $classe->church_id === $user->church_id;
        }

        return in_array((int) $classe->id, $allowed, true);
    }

    public function canAccessUser(User $actor, User $target): bool
    {
        if ($actor->isPlatformAdmin()) {
            return true;
        }

        if ($actor->church_id === null || $actor->church_id !== $target->church_id) {
            return false;
        }

        $scope = $this->getScope($actor);

        return match ($scope) {
            UserScope::Church => true,
            UserScope::Stage => in_array($this->userStageId($target) ?? -1, $this->allowedStageIds($actor), true),
            UserScope::ClassScope => $target->class_id !== null
                && in_array((int) $target->class_id, $this->allowedClassIds($actor) ?? [], true),
            UserScope::Self => $actor->id === $target->id,
        };
    }

    public function userStageId(User $user): ?int
    {
        // An explicit assistant assignment wins: it is the only source of
        // delegated authority for an assistant role.
        $assignment = $user->freshAssistantAssignment();

        if ($assignment !== null) {
            if ($assignment->assistant_type === UserRole::AssistantStageAdmin->value) {
                return $assignment->stage_id !== null ? (int) $assignment->stage_id : null;
            }

            // Assistant General Secretary is church-wide; it has no single stage.
            return null;
        }

        if ($user->isStageAdmin()) {
            return $this->stageIdForUser($user);
        }

        if ($user->stage_id) {
            return (int) $user->stage_id;
        }

        if ($user->class_id) {
            $stageId = $user->classe()->value('stage_id');

            return $stageId !== null && is_numeric($stageId) ? (int) $stageId : null;
        }

        return null;
    }

    public function userClassId(User $user): ?int
    {
        return $user->class_id !== null ? (int) $user->class_id : null;
    }

    /** @return array<int, int> */
    private function allowedStageAdminIds(User $user): array
    {
        $stageId = $this->stageIdForStageScope($user);

        return $stageId === null ? [] : [$stageId];
    }

    /**
     * The single stage a Stage-scoped principal may act in.
     *
     * Stage Admins/Secretaries resolve it from their explicit stage link; an
     * Assistant Stage Admin resolves it from the assigned stage. Anything else
     * fails closed.
     */
    private function stageIdForStageScope(User $user): ?int
    {
        if ($user->isStageAdmin()) {
            return $this->stageIdForUser($user);
        }

        $assignment = $user->freshAssistantAssignment();

        if ($assignment !== null
            && $assignment->assistant_type === UserRole::AssistantStageAdmin->value
            && $assignment->stage_id !== null) {
            return (int) $assignment->stage_id;
        }

        return null;
    }

    /**
     * Resolve only an explicit Stage Admin assignment belonging to the
     * authenticated user's church. Invalid and cross-tenant IDs fail closed.
     */
    private function stageIdForUser(User $user): ?int
    {
        if (! $user->isStageAdmin() || $user->church_id === null) {
            return null;
        }

        // Stage Secretaries are linked through `stages.stage_secretary_id` as
        // well as (redundantly) `users.stage_id`. Prefer the explicit user
        // assignment, but fall back to the stage-side link so a secretary whose
        // user row lacks stage_id still resolves its stage.
        $candidateStageId = $user->stage_id;
        if ($candidateStageId === null && $user->isStageSecretary()) {
            $candidateStageId = Stage::query()
                ->where('church_id', $user->church_id)
                ->where('stage_secretary_id', $user->id)
                ->value('id');
        }

        if ($candidateStageId === null) {
            return null;
        }

        $stageId = Stage::query()
            ->where('church_id', $user->church_id)
            ->whereKey($candidateStageId)
            ->value('id');

        return is_numeric($stageId) ? (int) $stageId : null;
    }

    /**
     * Stage ids in the current church scope (global ChurchScope applies).
     *
     * @return array<int, int>
     */
    private function stageIdsForQuery(): array
    {
        $ids = Stage::query()->pluck('id')->toArray();

        /** @var array<int, int> $result */
        $result = [];
        foreach ($ids as $id) {
            if (is_numeric($id)) {
                $result[] = (int) $id;
            }
        }

        return $result;
    }

    /**
     * @return array<int, int>
     */
    private function classIdsForStage(int $stageId): array
    {
        $ids = Classe::query()
            ->where('stage_id', $stageId)
            ->pluck('id')
            ->toArray();

        /** @var array<int, int> $result */
        $result = [];
        foreach ($ids as $id) {
            if (is_numeric($id)) {
                $result[] = (int) $id;
            }
        }

        return $result;
    }

    /**
     * @param  array<int, int>  $classIds
     * @return array<int, int>
     */
    private function stageIdsOfClasses(array $classIds): array
    {
        if ($classIds === []) {
            return [];
        }

        $ids = Classe::query()
            ->whereIn('id', $classIds)
            ->pluck('stage_id')
            ->toArray();

        /** @var array<int, int> $result */
        $result = [];
        foreach ($ids as $id) {
            if (is_numeric($id)) {
                $result[] = (int) $id;
            }
        }

        return array_values(array_unique($result));
    }
}
