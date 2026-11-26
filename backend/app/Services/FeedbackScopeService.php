<?php

namespace App\Services;

use App\Contracts\ScopeResolverInterface;
use App\Models\Feedback;
use App\Models\User;

/**
 * Single authorization decision for the feedback review endpoints.
 *
 * Feedback has no `stage_id` column: a record is anchored to the class named by
 * the legacy `class_year_id` column, and its stage is derived from that class.
 * Two consequences drive this service:
 *
 *  - a class-bound record is visible to the reviewers of that class (servants)
 *    or of the stage owning the class (stage admins);
 *  - a record submitted by a member who has no class is invisible to every
 *    class/stage reviewer unless the sender can be resolved to a stage. In that
 *    case only the sender's stage reviewers may read it; church admins keep
 *    church-wide visibility. This is the smallest change that keeps unassigned
 *    members' complaints reviewable without inventing a recipient column.
 *
 * Everything fails closed: a missing stage, a missing class, a sender with no
 * resolvable stage or a cross-church target grants nothing.
 */
class FeedbackScopeService
{
    public function __construct(
        private readonly ScopeResolverInterface $scopeResolver,
    ) {}

    /**
     * Translate the authenticated actor into the scope predicates understood by
     * FeedbackRepository.
     *
     * `class_ids === null` means "no class restriction" (church-wide reviewer);
     * an empty array means "nothing is visible".
     *
     * @return array{deny: bool, class_ids: array<int, int>|null, stage_id: int|null}
     */
    public function resolve(User $actor): array
    {
        if ($actor->isAdmin()) {
            return ['deny' => false, 'class_ids' => null, 'stage_id' => null];
        }

        if ($actor->isStageAdmin()) {
            $stageId = $this->scopeResolver->userStageId($actor);
            if ($stageId === null) {
                return ['deny' => true, 'class_ids' => [], 'stage_id' => null];
            }

            return [
                'deny' => false,
                'class_ids' => $this->scopeResolver->allowedClassIds($actor) ?? [],
                'stage_id' => $stageId,
            ];
        }

        if ($actor->isServant()) {
            $classIds = $this->scopeResolver->allowedClassIds($actor) ?? [];

            return ['deny' => $classIds === [], 'class_ids' => $classIds, 'stage_id' => null];
        }

        return ['deny' => true, 'class_ids' => [], 'stage_id' => null];
    }

    /**
     * Whether a single, already church-scoped record is readable by the actor.
     */
    public function allows(User $actor, Feedback $feedback): bool
    {
        $scope = $this->resolve($actor);
        if ($scope['deny']) {
            return false;
        }

        // Church-wide reviewer: church isolation is enforced by the caller's
        // `byChurch()` lookup, this only rejects an unanchored foreign row.
        if ($scope['class_ids'] === null && $scope['stage_id'] === null) {
            return $feedback->church_id === null || $feedback->church_id === $actor->church_id;
        }

        if ($feedback->class_year_id !== null) {
            return in_array((int) $feedback->class_year_id, $scope['class_ids'] ?? [], true);
        }

        // Classless record: only a stage reviewer may read it, and only when the
        // sender resolves to that same stage. Servants never reach this branch
        // because resolve() gives them a null stage id.
        if ($scope['stage_id'] === null) {
            return false;
        }

        $sender = $feedback->user;
        if ($sender === null) {
            return false;
        }

        return $this->scopeResolver->userStageId($sender) === $scope['stage_id'];
    }
}
